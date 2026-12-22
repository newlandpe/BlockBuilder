<?php

declare(strict_types=1);

namespace ChernegaSergiy\BlockBuilder;

use pocketmine\scheduler\Task;

/** Виконує генератор порціями, щоб сервер не зависав. */
final class BuildTask extends Task{
	public function __construct(
		private \Generator $steps,
		private int $perTick,
		private \Closure $onFinish
	){}

	public function onRun() : void{
		try{
			for($i = 0; $i < $this->perTick && $this->steps->valid(); ++$i){
				$this->steps->next();
			}
			if($this->steps->valid()){
				return;
			}
			($this->onFinish)(null);
		}catch(\Throwable $e){
			($this->onFinish)($e);
		}
		$this->getHandler()?->cancel();
	}
}
