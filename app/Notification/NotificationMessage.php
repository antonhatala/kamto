<?php

declare(strict_types=1);

namespace App\Notification;

use App\Support\DueDateCalculator;
use App\Support\Money;
use JsonException;

final class NotificationMessage
{
	private const string TargetUrl = '/';

	private function __construct(
		public readonly string $title,
		public readonly string $body,
		public readonly string $url,
	) {
	}

	public static function fromReminder(Reminder $reminder): self
	{
		$amount = Money::formatCzk($reminder->amount);

		return match ($reminder->kind) {
			ReminderKind::Due => new self(
				'Splatnost dnes',
				sprintf('%s · %s', $reminder->serviceName, $amount),
				self::TargetUrl,
			),
			ReminderKind::Sliding => new self(
				'Zaplaťte do konce měsíce',
				sprintf('%s · %s · do %s', $reminder->serviceName, $amount, self::formatDueDate($reminder->dueDate)),
				self::TargetUrl,
			),
		};
	}

	/** @throws JsonException */
	public function toPayload(): string
	{
		return json_encode(
			['title' => $this->title, 'body' => $this->body, 'url' => $this->url],
			JSON_THROW_ON_ERROR,
		);
	}

	private static function formatDueDate(string $dueDate): string
	{
		return DueDateCalculator::parse($dueDate)->format("j.\u{a0}n.\u{a0}Y");
	}
}
