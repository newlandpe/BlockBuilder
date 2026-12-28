<?php

declare(strict_types=1);

namespace Newlandpe\BlockBuilder;

use pocketmine\block\Block;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\block\Wall;
use pocketmine\block\utils\HorizontalConnectable;
use pocketmine\block\VanillaBlocks;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\TaskHandler;
use pocketmine\world\ChunkLoader;
use pocketmine\world\World;
use Newlandpe\BlockBuilder\i18n\PrefixedTranslator;
use Newlandpe\Language\PluginTranslator;
use Newlandpe\Language\TranslatorInterface;
use Symfony\Component\Filesystem\Path;

final class Main extends PluginBase{
	private ?TaskHandler $job = null;
	private bool $busy = false;
	private int $jobId = 0;
	private ?ChunkLoader $loader = null;
	private ?World $jobWorld = null;
	private TranslatorInterface $translator;
	/** @var array<int, true> */
	private array $chunks = [];
	/** @var ?array{world: string, blocks: array<int, int|Block>} */
	private ?array $undo = null;

	protected function onEnable() : void{
		$this->saveDefaultConfig();
		$this->saveResource("languages/en_US.yml");
		$this->saveResource("languages/uk_UA.yml");
		$this->translator = new PrefixedTranslator(PluginTranslator::fromDirectory($this, $this->getDataFolder() . "languages", null, "en_US"));
		$command = $this->getCommand("bb");
		$command?->setDescription($this->translator->translate("en_US", "commands.description"));
		$command?->setUsage($this->translator->translate("en_US", "commands.usage"));
		@mkdir($this->buildsDir(), 0777, true);
	}

	protected function onDisable() : void{
		$this->release();
	}

	private function buildsDir() : string{
		return Path::join($this->getDataFolder(), "builds");
	}

	public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
		$action = strtolower((string) array_shift($args));
		try{
			switch($action){
				case "list":
					$files = array_map(basename(...), glob($this->buildsDir() . "/*.json") ?: []);
					$sender->sendMessage($files === [] ? $this->tr($sender, "messages.list_empty", ["path" => $this->buildsDir()]) : $this->tr($sender, "messages.list_files", ["files" => implode(", ", $files)]));
					return true;
				case "cancel":
					$sender->sendMessage($this->tr($sender, $this->busy ? "messages.cancel_stopped" : "messages.cancel_idle"));
					$this->job?->cancel();
					$this->release();
					return true;
				case "undo":
					$this->startUndo($sender);
					return true;
				case "check":
				case "build":
				case "here":
					if($args === []){
						return false;
					}
					$this->startBuild($sender, $action, $args);
					return true;
				default:
					return false;
			}
		}catch(PlanException $e){
			$sender->sendMessage($this->tr($sender, $e->getKey(), $e->getArgs()));
			return true;
		}
	}

	/** @param list<string> $args */
	private function startBuild(CommandSender $sender, string $action, array $args) : void{
		$name = array_shift($args);
		if(preg_match('/^[\w\-.]+$/u', $name) !== 1){
			throw new PlanException("errors.filename");
		}
		if(!str_ends_with($name, ".json")){
			$name .= ".json";
		}
		$file = Path::join($this->buildsDir(), $name);
		if(!is_file($file)){
			throw new PlanException("errors.file_missing", ["file" => $name]);
		}
		if(filesize($file) > (int) $this->getConfig()->get("max-file-size", 8388608)){
			throw new PlanException("errors.file_too_large");
		}

		$this->reloadConfig();
		$resolver = new BlockResolver((array) $this->getConfig()->get("aliases", []));
		$maxBlocks = (int) $this->getConfig()->get("max-blocks", 2000000);
		$plan = BuildPlan::fromJson((string) file_get_contents($file), $resolver, $maxBlocks);
		if($plan->getBoundingVolume() > $maxBlocks){
			throw new PlanException("validation.block_limit", ["path" => "bounding area", "max" => $maxBlocks]);
		}
		foreach($resolver->getWarnings() as [$key, $args]){
			$sender->sendMessage($this->tr($sender, $key, $args));
		}
		if($action === "check"){
			$sender->sendMessage($this->tr($sender, "messages.file_valid", ["count" => $plan->getVolume()]));
			return;
		}
		$this->assertIdle();

		$world = $sender instanceof Player ? $sender->getWorld() : $this->getServer()->getWorldManager()->getDefaultWorld();
		if($action === "here"){
			if(!$sender instanceof Player){
				throw new PlanException("messages.here_player_only");
			}
			$p = $sender->getPosition();
			$origin = [$p->getFloorX(), $p->getFloorY() - 1, $p->getFloorZ()];
		}elseif(count($args) >= 3){
			$origin = [];
			foreach(array_slice($args, 0, 3) as $value){
				$origin[] = preg_match('/^-?\d{1,8}$/', $value) === 1 ? (int) $value : throw new PlanException("errors.coordinates_integer");
			}
			if(isset($args[3])){
				$world = $this->getServer()->getWorldManager()->getWorldByName($args[3]) ?? throw new PlanException("errors.world_not_loaded", ["world" => $args[3]]);
			}
		}else{
			$origin = $plan->getOrigin();
		}
		if($world === null){
			throw new PlanException("errors.no_loaded_world");
		}

		$min = array_map(fn(int $a, int $b) => $a + $b, $plan->getMin(), $origin);
		$max = array_map(fn(int $a, int $b) => $a + $b, $plan->getMax(), $origin);
		if($min[1] < $world->getMinY() || $max[1] >= $world->getMaxY()){
			throw new PlanException("errors.world_height", ["min" => $min[1], "max" => $max[1]]);
		}
		$chunks = [];
		for($cx = $min[0] >> 4; $cx <= $max[0] >> 4; ++$cx){
			for($cz = $min[2] >> 4; $cz <= $max[2] >> 4; ++$cz){
				$chunks[] = [$cx, $cz];
				if(count($chunks) > 4096){
					throw new PlanException("errors.too_many_chunks");
				}
			}
		}

		$this->undo = ["world" => $world->getFolderName(), "blocks" => []];
		$this->prepare($sender, $world, $chunks, function() use ($world, $plan, $origin) : \Generator{
			[$minX, $minY, $minZ] = $plan->getMin();
			[$maxX, $maxY, $maxZ] = $plan->getMax();
			$air = VanillaBlocks::AIR();
			for($y = $minY; $y <= $maxY; ++$y){
				for($x = $minX; $x <= $maxX; ++$x){
					for($z = $minZ; $z <= $maxZ; ++$z){
						$this->place($world, $x + $origin[0], $y + $origin[1], $z + $origin[2], $air);
						yield;
					}
				}
			}
			foreach($plan->blocks() as [$x, $y, $z, $block]){
				$this->place($world, $x + $origin[0], $y + $origin[1], $z + $origin[2], $block);
				yield;
			}
			foreach($plan->blocks() as [$x, $y, $z, $block]){
				$placed = $world->getBlockAt($x + $origin[0], $y + $origin[1], $z + $origin[2]);
				if($placed instanceof HorizontalConnectable || $placed instanceof Wall){
					$placed->onNearbyBlockChange();
					yield;
				}
			}
		});
	}

	private function place(World $world, int $x, int $y, int $z, Block $block) : void{
		$this->ensureLoaded($world, $x, $z);
		$old = $world->getBlockAt($x, $y, $z, false, false);
		$hasTile = $world->getTileAt($x, $y, $z) !== null;
		// Skip empty-to-empty writes; always write blocks with tile data.
		if(!$hasTile && $old->getStateId() === $block->getStateId() && !($block instanceof \pocketmine\block\BaseSign)){
			return;
		}
		$this->undo["blocks"][World::blockHash($x, $y, $z)] ??= $hasTile ? clone $old : $old->getStateId();
		$world->setBlockAt($x, $y, $z, clone $block, false);
	}

	private function startUndo(CommandSender $sender) : void{
		$this->assertIdle();
		if($this->undo === null || $this->undo["blocks"] === []){
			throw new PlanException("errors.nothing_to_undo");
		}
		$world = $this->getServer()->getWorldManager()->getWorldByName($this->undo["world"]) ?? throw new PlanException("errors.world_not_loaded", ["world" => $this->undo["world"]]);
		$blocks = $this->undo["blocks"];
		$chunks = [];
		foreach($blocks as $hash => $_){
			World::getBlockXYZ($hash, $x, $y, $z);
			$chunks[World::chunkHash($x >> 4, $z >> 4)] = [$x >> 4, $z >> 4];
		}
		$this->prepare($sender, $world, array_values($chunks), function() use ($world, $blocks) : \Generator{
			foreach($blocks as $hash => $old){
				World::getBlockXYZ($hash, $x, $y, $z);
				$this->ensureLoaded($world, $x, $z);
				$world->setBlockAt($x, $y, $z, is_int($old) ? RuntimeBlockStateRegistry::getInstance()->fromStateId($old) : $old, false);
				yield;
			}
			$this->undo = null;
		});
	}

	private function assertIdle() : void{
		if($this->busy){
			throw new PlanException("errors.already_building");
		}
	}

	private function ensureLoaded(World $world, int $x, int $z) : void{
		if(!$world->isLoaded() || $world->loadChunk($x >> 4, $z >> 4) === null){
			throw new PlanException("errors.chunk_load_failed");
		}
	}

	/**
	 * Generates and holds the required chunks, then runs the steps across ticks.
	 * @param list<int[]>              $chunks
	 * @param \Closure() : \Generator $steps
	 */
	private function prepare(CommandSender $sender, World $world, array $chunks, \Closure $steps) : void{
		$this->busy = true;
		$id = ++$this->jobId;
		$this->jobWorld = $world;
		$this->loader = new class implements ChunkLoader{};
		$left = count($chunks);
		$sender->sendMessage($this->tr($sender, "messages.preparing_chunks", ["count" => $left]));

		foreach($chunks as [$cx, $cz]){
			$this->chunks[World::chunkHash($cx, $cz)] = true;
			$world->registerChunkLoader($this->loader, $cx, $cz);
			$world->orderChunkPopulation($cx, $cz, $this->loader)->onCompletion(
				function() use (&$left, $id, $sender, $steps) : void{
					if(--$left > 0 || !$this->busy || $id !== $this->jobId){
						return;
					}
					$perTick = max(1, (int) $this->getConfig()->get("blocks-per-tick", 4000));
					$this->job = $this->getScheduler()->scheduleRepeatingTask(new BuildTask($steps(), $perTick, function(?\Throwable $e) use ($sender) : void{
						$this->release();
						if($e !== null){
							$this->getLogger()->logException($e);
							$sender->sendMessage($this->tr($sender, "messages.build_error", ["error" => $e->getMessage()]));
						}else{
							$sender->sendMessage($this->tr($sender, "messages.build_done"));
						}
					}), 1);
				},
				function() use ($id, $sender) : void{
					if($this->busy && $id === $this->jobId){
						$this->release();
						$sender->sendMessage($this->tr($sender, "messages.chunk_generation_failed"));
					}
				}
			);
		}
	}

	private function release() : void{
		if($this->loader !== null && $this->jobWorld !== null && $this->jobWorld->isLoaded()){
			foreach($this->chunks as $hash => $_){
				World::getXZ($hash, $cx, $cz);
				$this->jobWorld->unregisterChunkLoader($this->loader, $cx, $cz);
			}
		}
		$this->chunks = [];
		$this->loader = null;
		$this->jobWorld = null;
		$this->job = null;
		$this->busy = false;
	}

	/** @param array<string, scalar> $args */
	private function tr(CommandSender $sender, string $key, array $args = []) : string{
		return $this->translator->translateFor($sender, $key, $args);
	}
}
