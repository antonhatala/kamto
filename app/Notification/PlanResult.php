<?php

declare(strict_types=1);

namespace App\Notification;

final class PlanResult
{
	/**
	 * @param list<Reminder> $reminders
	 * @param list<int> $invalidDueDateServiceIds
	 */
	public function __construct(
		public readonly array $reminders,
		public readonly array $invalidDueDateServiceIds,
	) {
	}
}
