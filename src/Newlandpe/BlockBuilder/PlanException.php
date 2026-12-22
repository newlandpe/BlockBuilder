<?php

declare(strict_types=1);

namespace Newlandpe\BlockBuilder;

final class PlanException extends \RuntimeException{
	/** @param array<string, scalar> $args */
	public function __construct(private string $key, private array $args = []){
		parent::__construct($key);
	}

	public function getKey() : string{ return $this->key; }

	/** @return array<string, scalar> */
	public function getArgs() : array{ return $this->args; }
}
