<?php

declare(strict_types=1);

namespace Newlandpe\BlockBuilder;

use pocketmine\block\BaseSign;
use pocketmine\block\Block;
use pocketmine\block\Door;
use pocketmine\block\Lantern;
use pocketmine\block\Leaves;
use pocketmine\block\Slab;
use pocketmine\block\Stair;
use pocketmine\block\Trapdoor;
use pocketmine\block\utils\DyeColor;
use pocketmine\block\utils\SignText;
use pocketmine\block\utils\SlabType;
use pocketmine\block\VanillaBlocks;
use pocketmine\block\utils\Ageable;
use pocketmine\item\StringToItemParser;
use pocketmine\math\Axis;
use pocketmine\math\Facing;

/** Converts a block name and JSON metadata into a PocketMine-MP block. */
final class BlockResolver{
	private const FACINGS = [
		"north" => Facing::NORTH, "south" => Facing::SOUTH, "east" => Facing::EAST,
		"west" => Facing::WEST, "up" => Facing::UP, "down" => Facing::DOWN
	];
	private const AXES = ["x" => Axis::X, "y" => Axis::Y, "z" => Axis::Z];

	/** @var array<string, array{string, array<string, scalar>}> */
	private array $warnings = [];

	/** @param array<string, string> $aliases */
	public function __construct(private array $aliases){}

	/** @return list<array{string, array<string, scalar>}> */
	public function getWarnings() : array{
		return array_values($this->warnings);
	}

	/** @param array<string, mixed> $meta */
	public function resolve(string $name, array $meta, string $path) : Block{
		$name = preg_replace('/^minecraft:/', "", strtolower(trim($name))) ?? "";
		if(isset($this->aliases[$name])){
			$this->addWarning("warnings.alias_replaced", ["name" => $name, "alias" => $this->aliases[$name]]);
			$name = $this->aliases[$name];
		}
		$block = $this->byName($name) ?? throw new PlanException("validation.unknown_block", ["path" => $path, "name" => $name]);
		foreach($meta as $key => $value){
			$this->apply($block, (string) $key, $value, "$path.meta.$key");
		}
		return $block;
	}

	private function byName(string $name) : ?Block{
		if($name === "air"){
			return VanillaBlocks::AIR();
		}
		if($name === "wheat"){
			return VanillaBlocks::WHEAT();
		}
		//Sign items only create standing signs, so resolve wall signs directly.
		if(str_ends_with($name, "_wall_sign")){
			$method = strtoupper($name);
			return is_callable([VanillaBlocks::class, $method]) && preg_match('/^\w+$/', $name) === 1 ? VanillaBlocks::$method() : null;
		}
		$block = StringToItemParser::getInstance()->parse($name)?->getBlock();
		if($block !== null && $block->getTypeId() !== VanillaBlocks::AIR()->getTypeId()){
			return $block;
		}
		if(str_starts_with($name, "potted_")){
			$plant = $this->byName(substr($name, 7));
			$pot = VanillaBlocks::FLOWER_POT();
			return $plant !== null && $pot->canAddPlant($plant) ? $pot->setPlant($plant) : null;
		}
		//Colored blocks whose PocketMine names differ from their Java names.
		if(preg_match('/^(\w+?)_(wall_banner|terracotta)$/', $name, $m) === 1){
			foreach(DyeColor::cases() as $color){
				if(strtolower($color->name) === $m[1]){
					return ($m[2] === "wall_banner" ? VanillaBlocks::WALL_BANNER() : VanillaBlocks::STAINED_CLAY())->setColor($color);
				}
			}
		}
		return null;
	}

	private function apply(Block $block, string $key, mixed $value, string $path) : void{
		$bool = fn() : bool => is_bool($value) ? $value : throw new PlanException("validation.boolean_value", ["path" => $path]);
		$oneOf = fn(array $map) : mixed => is_string($value) && array_key_exists($value, $map) ?
			$map[$value] : throw new PlanException("validation.allowed_values", ["path" => $path, "values" => implode(", ", array_keys($map))]);

		try{
			if($key === "facing" && method_exists($block, "setFacing")){
				$block->setFacing($oneOf(self::FACINGS));
			}elseif($key === "axis" && method_exists($block, "setAxis")){
				$block->setAxis($oneOf(self::AXES));
			}elseif($key === "half" && $block instanceof Door){
				$block->setTop($oneOf(["lower" => false, "upper" => true]));
			}elseif($key === "half" && $block instanceof Stair){
				$block->setUpsideDown($oneOf(["bottom" => false, "top" => true]));
			}elseif($key === "half" && $block instanceof Trapdoor){
				$block->setTop($oneOf(["bottom" => false, "top" => true]));
			}elseif($key === "open" && method_exists($block, "setOpen")){
				$block->setOpen($bool());
			}elseif($key === "type" && $block instanceof Slab){
				$block->setSlabType($oneOf(["bottom" => SlabType::BOTTOM, "top" => SlabType::TOP, "double" => SlabType::DOUBLE]));
			}elseif($key === "hanging" && $block instanceof Lantern){
				$block->setHanging($bool());
			}elseif($key === "persistent" && $block instanceof Leaves){
				$block->setNoDecay($bool());
			}elseif($key === "age" && $block instanceof Ageable){
				if(!is_int($value)){
					throw new PlanException("validation.allowed_values", ["path" => $path, "values" => "0.." . $block->getMaxAge()]);
				}
				$block->setAge($value);
			}elseif($key === "text" && $block instanceof BaseSign){
				if(!is_array($value) || count($value) > 4 || array_filter($value, fn($l) => !is_string($l) || str_contains($l, "\n")) !== []){
					throw new PlanException("validation.sign_text", ["path" => $path]);
				}
				$block->setText(new SignText(array_values($value)));
			}else{
				$this->addWarning("warnings.unsupported_meta", ["block" => $block->getName(), "key" => $key]);
			}
		}catch(\InvalidArgumentException $e){
			throw new PlanException("validation.invalid_value", ["path" => $path, "reason" => $e->getMessage()]);
		}
	}

	/** @param array<string, scalar> $args */
	private function addWarning(string $key, array $args) : void{
		$this->warnings[serialize([$key, $args])] = [$key, $args];
	}
}
