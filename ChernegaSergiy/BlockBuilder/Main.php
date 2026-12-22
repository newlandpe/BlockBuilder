<?php

declare(strict_types=1);

namespace ChernegaSergiy\BlockBuilder;

use pocketmine\block\Block;
use pocketmine\block\RuntimeBlockStateRegistry;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\TaskHandler;
use pocketmine\world\ChunkLoader;
use pocketmine\world\World;
use Symfony\Component\Filesystem\Path;

final class Main extends PluginBase{
	private ?TaskHandler $job = null;
	private bool $busy = false;
	private int $jobId = 0;
	private ?ChunkLoader $loader = null;
	private ?World $jobWorld = null;
	/** @var array<int, true> */
	private array $chunks = [];
	/** @var ?array{world: string, blocks: array<int, int|Block>} */
	private ?array $undo = null;

	protected function onEnable() : void{
		$this->saveDefaultConfig();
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
					$sender->sendMessage($files === [] ? "Покладіть JSON у " . $this->buildsDir() : implode(", ", $files));
					return true;
				case "cancel":
					$sender->sendMessage($this->busy ? "Зупинено. /bb undo поверне змінене" : "Зараз нічого не будується");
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
			$sender->sendMessage("§c" . $e->getMessage());
			return true;
		}
	}

	/** @param list<string> $args */
	private function startBuild(CommandSender $sender, string $action, array $args) : void{
		$name = array_shift($args);
		if(preg_match('/^[\w\-.]+$/u', $name) !== 1){
			throw new PlanException("Вкажіть лише назву файлу з теки builds");
		}
		if(!str_ends_with($name, ".json")){
			$name .= ".json";
		}
		$file = Path::join($this->buildsDir(), $name);
		if(!is_file($file)){
			throw new PlanException("Файл $name не знайдено");
		}
		if(filesize($file) > (int) $this->getConfig()->get("max-file-size", 8388608)){
			throw new PlanException("Файл завеликий (див. max-file-size)");
		}

		$this->reloadConfig();
		$resolver = new BlockResolver((array) $this->getConfig()->get("aliases", []));
		$plan = BuildPlan::fromJson((string) file_get_contents($file), $resolver, (int) $this->getConfig()->get("max-blocks", 2000000));
		foreach($resolver->getWarnings() as $warning){
			$sender->sendMessage("§e$warning");
		}
		if($action === "check"){
			$sender->sendMessage("Файл коректний, позицій: до {$plan->getVolume()}");
			return;
		}
		$this->assertIdle();

		$world = $sender instanceof Player ? $sender->getWorld() : $this->getServer()->getWorldManager()->getDefaultWorld();
		if($action === "here"){
			if(!$sender instanceof Player){
				throw new PlanException("/bb here доступна лише в грі");
			}
			$p = $sender->getPosition();
			$origin = [$p->getFloorX(), $p->getFloorY() - 1, $p->getFloorZ()];
		}elseif(count($args) >= 3){
			$origin = [];
			foreach(array_slice($args, 0, 3) as $value){
				$origin[] = preg_match('/^-?\d{1,8}$/', $value) === 1 ? (int) $value : throw new PlanException("Координати мають бути цілими числами");
			}
			if(isset($args[3])){
				$world = $this->getServer()->getWorldManager()->getWorldByName($args[3]) ?? throw new PlanException("Світ {$args[3]} не завантажений");
			}
		}else{
			$origin = $plan->getOrigin();
		}
		if($world === null){
			throw new PlanException("Немає завантаженого світу");
		}

		$min = array_map(fn(int $a, int $b) => $a + $b, $plan->getMin(), $origin);
		$max = array_map(fn(int $a, int $b) => $a + $b, $plan->getMax(), $origin);
		if($min[1] < $world->getMinY() || $max[1] >= $world->getMaxY()){
			throw new PlanException("Споруда виходить за висоту світу (y від {$min[1]} до {$max[1]})");
		}
		$chunks = [];
		for($cx = $min[0] >> 4; $cx <= $max[0] >> 4; ++$cx){
			for($cz = $min[2] >> 4; $cz <= $max[2] >> 4; ++$cz){
				$chunks[] = [$cx, $cz];
				if(count($chunks) > 4096){
					throw new PlanException("Споруда займає понад 4096 чанків");
				}
			}
		}

		$this->undo = ["world" => $world->getFolderName(), "blocks" => []];
		$this->prepare($sender, $world, $chunks, function() use ($world, $plan, $origin) : \Generator{
			foreach($plan->blocks() as [$x, $y, $z, $block]){
				$this->place($world, $x + $origin[0], $y + $origin[1], $z + $origin[2], $block);
				yield;
			}
		});
	}

	private function place(World $world, int $x, int $y, int $z, Block $block) : void{
		$this->ensureLoaded($world, $x, $z);
		$old = $world->getBlockAt($x, $y, $z, false, false);
		$hasTile = $world->getTileAt($x, $y, $z) !== null;
		//порожнє на порожнє не чіпаємо, блоки з tile-даними записуємо завжди
		if(!$hasTile && $old->getStateId() === $block->getStateId() && !($block instanceof \pocketmine\block\BaseSign)){
			return;
		}
		$this->undo["blocks"][World::blockHash($x, $y, $z)] ??= $hasTile ? clone $old : $old->getStateId();
		$world->setBlockAt($x, $y, $z, clone $block, false);
	}

	private function startUndo(CommandSender $sender) : void{
		$this->assertIdle();
		if($this->undo === null || $this->undo["blocks"] === []){
			throw new PlanException("Нічого скасовувати");
		}
		$world = $this->getServer()->getWorldManager()->getWorldByName($this->undo["world"]) ?? throw new PlanException("Світ не завантажений");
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
			throw new PlanException("Уже триває будівництво (/bb cancel)");
		}
	}

	private function ensureLoaded(World $world, int $x, int $z) : void{
		if(!$world->isLoaded() || $world->loadChunk($x >> 4, $z >> 4) === null){
			throw new PlanException("Не вдалося завантажити чанк");
		}
	}

	/**
	 * Генерує та утримує потрібні чанки, а потім запускає кроки по тіках.
	 * @param list<int[]>              $chunks
	 * @param \Closure() : \Generator $steps
	 */
	private function prepare(CommandSender $sender, World $world, array $chunks, \Closure $steps) : void{
		$this->busy = true;
		$id = ++$this->jobId;
		$this->jobWorld = $world;
		$this->loader = new class implements ChunkLoader{};
		$left = count($chunks);
		$sender->sendMessage("Готую чанки: $left");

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
							$sender->sendMessage("§cПомилка: {$e->getMessage()}");
						}else{
							$sender->sendMessage("§aГотово!");
						}
					}), 1);
				},
				function() use ($id, $sender) : void{
					if($this->busy && $id === $this->jobId){
						$this->release();
						$sender->sendMessage("§cНе вдалося згенерувати чанки");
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
}
