<?php

declare(strict_types=1);

namespace Newlandpe\BlockBuilder;

use pocketmine\block\Block;

/** Build plan validated against the contract (see README.md). */
final class BuildPlan{
	private const LIMIT = 30_000_000;

	/** @var list<array{op: string, block: Block, stairs: ?Block[], axis: string, from: int[], to: int[], at: list<int[]>}> */
	private array $ops = [];
	/** @var int[] */
	private array $origin = [0, 64, 0];
	/** @var int[] */
	private array $min = [PHP_INT_MAX, PHP_INT_MAX, PHP_INT_MAX];
	/** @var int[] */
	private array $max = [PHP_INT_MIN, PHP_INT_MIN, PHP_INT_MIN];
	private int $volume = 0;

	public static function fromJson(string $json, BlockResolver $resolver, int $maxBlocks) : self{
		try{
			$data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
		}catch(\JsonException $e){
			throw new PlanException("validation.invalid_json", ["reason" => $e->getMessage()]);
		}
		if(!is_array($data) || !isset($data["ops"]) || !is_array($data["ops"]) || !array_is_list($data["ops"]) || $data["ops"] === []){
			throw new PlanException("validation.root_invalid");
		}
		$plan = new self();
		if(isset($data["origin"])){
			$plan->origin = self::point($data["origin"], "origin");
		}
		foreach($data["ops"] as $i => $op){
			$plan->add($op, $resolver, "ops[$i]");
			if($plan->volume > $maxBlocks){
				throw new PlanException("validation.block_limit", ["path" => "ops[$i]", "max" => $maxBlocks]);
			}
		}
		return $plan;
	}

	/** @return int[] */
	private static function point(mixed $value, string $path) : array{
		if(!is_array($value) || !array_is_list($value) || count($value) !== 3){
			throw new PlanException("validation.point_shape", ["path" => $path]);
		}
		foreach($value as $n){
			if(!is_int($n) || abs($n) > self::LIMIT){
				throw new PlanException("validation.coordinates_range", ["path" => $path]);
			}
		}
		return $value;
	}

	private function add(mixed $op, BlockResolver $resolver, string $path) : void{
		if(!is_array($op) || !is_string($op["op"] ?? null) || !is_string($op["b"] ?? null)){
			throw new PlanException("validation.operation_fields", ["path" => $path]);
		}
		$type = $op["op"];
		if(!in_array($type, ["box", "walls", "set", "gable", "roof"], true)){
			throw new PlanException("validation.unknown_operation", ["path" => $path, "operation" => $type]);
		}
		$meta = $op["meta"] ?? [];
		if(!is_array($meta)){
			throw new PlanException("validation.meta_object", ["path" => $path]);
		}
		$entry = ["op" => $type, "block" => $resolver->resolve($op["b"], $meta, $path), "stairs" => null, "axis" => "z", "from" => [], "to" => [], "at" => []];

		if($type === "set"){
			if(!is_array($op["at"] ?? null) || !array_is_list($op["at"])){
				throw new PlanException("validation.points_array", ["path" => $path]);
			}
			foreach($op["at"] as $j => $p){
				$entry["at"][] = $p = self::point($p, "$path.at[$j]");
				$this->grow($p, $p);
			}
			$this->volume += count($entry["at"]);
		}else{
			$a = self::point($op["from"] ?? null, "$path.from");
			$c = self::point($op["to"] ?? null, "$path.to");
			$from = $entry["from"] = array_map(min(...), $a, $c);
			$to = $entry["to"] = array_map(max(...), $a, $c);
			$this->grow($from, $to);
			//Upper-bound estimate; floating-point values avoid integer overflow.
			$volume = (float) ($to[0] - $from[0] + 1) * ($to[1] - $from[1] + 1) * ($to[2] - $from[2] + 1);
			$this->volume += (int) min($volume, self::LIMIT);

			if($type === "gable" || $type === "roof"){
				$entry["axis"] = $op["axis"] ?? "z";
				if($entry["axis"] !== "x" && $entry["axis"] !== "z"){
					throw new PlanException("validation.axis_values", ["path" => $path]);
				}
			}
			if($type === "roof"){
				if(!is_string($op["stairs"] ?? null)){
					throw new PlanException("validation.stairs_block", ["path" => $path]);
				}
				//The left/near and right/far slope sides face inward toward the roof.
				$sides = $entry["axis"] === "z" ? ["east", "west"] : ["south", "north"];
				$entry["stairs"] = array_map(fn(string $f) => $resolver->resolve($op["stairs"], ["facing" => $f], "$path.stairs"), $sides);
			}
		}
		$this->ops[] = $entry;
	}

	/**
	 * @param int[] $from
	 * @param int[] $to
	 */
	private function grow(array $from, array $to) : void{
		$this->min = array_map(min(...), $this->min, $from);
		$this->max = array_map(max(...), $this->max, $to);
	}

	/** @return int[] */
	public function getOrigin() : array{ return $this->origin; }
	/** @return int[] */
	public function getMin() : array{ return $this->min; }
	/** @return int[] */
	public function getMax() : array{ return $this->max; }
	public function getVolume() : int{ return $this->volume; }
	public function getBoundingVolume() : int{
		$dimensions = array_map(fn(int $min, int $max) => $max - $min + 1, $this->min, $this->max);
		return (int) min((float) $dimensions[0] * $dimensions[1] * $dimensions[2], self::LIMIT);
	}

	/**
	 * Relative block positions in operation order.
	 * @return \Generator<int, array{int, int, int, Block}>
	 */
	public function blocks() : \Generator{
		foreach($this->ops as $op){
			$b = $op["block"];
			if($op["op"] === "set"){
				foreach($op["at"] as [$x, $y, $z]){
					yield [$x, $y, $z, $b];
				}
				continue;
			}
			[$x0, $y0, $z0] = $op["from"];
			[$x1, $y1, $z1] = $op["to"];
			if($op["op"] === "box" || $op["op"] === "walls"){
				$walls = $op["op"] === "walls";
				for($y = $y0; $y <= $y1; ++$y){
					for($x = $x0; $x <= $x1; ++$x){
						for($z = $z0; $z <= $z1; ++$z){
							if(!$walls || $x === $x0 || $x === $x1 || $z === $z0 || $z === $z1){
								yield [$x, $y, $z, $b];
							}
						}
					}
				}
				continue;
			}
			//For gable and roof, "u" runs across the ridge and "v" runs along it.
			$alongZ = $op["axis"] === "z";
			[$u0, $u1, $v0, $v1] = $alongZ ? [$x0, $x1, $z0, $z1] : [$z0, $z1, $x0, $x1];
			$pos = fn(int $u, int $y, int $v) : array => $alongZ ? [$u, $y, $v] : [$v, $y, $u];
			for($i = 0; $i <= $y1 - $y0 && $u0 + $i <= $u1 - $i; ++$i){
				$a = $u0 + $i;
				$c = $u1 - $i;
				for($v = $v0; $v <= $v1; ++$v){
					if($op["op"] === "gable"){
						for($u = $a; $u <= $c; ++$u){
							yield [...$pos($u, $y0 + $i, $v), $b];
						}
					}elseif($a === $c){
						yield [...$pos($a, $y0 + $i, $v), $b];
					}else{
						yield [...$pos($a, $y0 + $i, $v), $op["stairs"][0]];
						yield [...$pos($c, $y0 + $i, $v), $op["stairs"][1]];
					}
				}
			}
		}
	}
}
