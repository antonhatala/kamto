<?php

declare(strict_types=1);

namespace App\Notification;

final class DispatchSummary
{
	public function __construct(
		public readonly int $planned,
		public readonly int $sent,
		public readonly int $alreadySent,
		public readonly int $noSubscribers,
		public readonly int $notDelivered,
		public readonly int $failed,
		public readonly int $undeliveredSubscriptions,
		public readonly int $invalidDueDates,
	) {
	}
}
