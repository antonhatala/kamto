<?php

declare(strict_types=1);

namespace App\Notification;

final class Reminder
{
	public function __construct(
		public readonly int $serviceId,
		public readonly string $serviceName,
		public readonly int $periodYear,
		public readonly int $periodMonth,
		public readonly ReminderKind $kind,
		public readonly int $amount,
		public readonly string $dueDate,
	) {
	}
}
