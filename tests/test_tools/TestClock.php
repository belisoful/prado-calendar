<?php

/** A clock that shows the time a test gives it. */
class TestClock implements Prado\Util\Clock\IClock
{
	public function __construct(public int $time)
	{
	}

	public function now(): DateTimeImmutable
	{
		return new DateTimeImmutable('@' . $this->time);
	}

	public function time(): int
	{
		return $this->time;
	}

	public function microtime(): float
	{
		return $this->time;
	}

	public function timezone(): DateTimeZone
	{
		return new DateTimeZone('UTC');
	}

	public function sleep(float|int $seconds): void
	{
	}
}
