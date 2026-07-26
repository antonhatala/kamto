<?php

declare(strict_types=1);

namespace App\Notification;

final class VapidPublicKey
{
	public function __construct(
		public readonly string $value,
	) {
	}
}
