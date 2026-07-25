<?php

declare(strict_types=1);

namespace App\Notification;

final class SendResult
{
	/** @param list<string> $expiredEndpoints */
	public function __construct(
		public readonly int $delivered,
		public readonly int $failed,
		public readonly array $expiredEndpoints,
	) {
	}

	public static function nothingToSend(): self
	{
		return new self(0, 0, []);
	}

	public static function attemptFailed(int $subscriptionCount): self
	{
		return new self(0, max($subscriptionCount, 1), []);
	}
}
