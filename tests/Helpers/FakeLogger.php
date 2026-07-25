<?php

declare(strict_types=1);

namespace Tests\Helpers;

use Tracy\ILogger;

final class FakeLogger implements ILogger
{
	/** @var list<array{value: mixed, level: string}> */
	public array $entries = [];

	public function log(mixed $value, string $level = self::INFO): void
	{
		$this->entries[] = ['value' => $value, 'level' => $level];
	}
}
