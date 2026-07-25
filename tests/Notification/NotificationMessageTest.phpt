<?php

declare(strict_types=1);

use App\Notification\NotificationMessage;
use App\Notification\Reminder;
use App\Notification\ReminderKind;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';

$due = new Reminder(1, 'Internet', 2026, 7, ReminderKind::Due, 60050, '2026-07-15');
$dueMessage = NotificationMessage::fromReminder($due);
Assert::same('Splatnost dnes', $dueMessage->title);
Assert::same("Internet · 600,50\u{a0}Kč", $dueMessage->body);
Assert::same('/', $dueMessage->url);
Assert::same(
	['title' => 'Splatnost dnes', 'body' => "Internet · 600,50\u{a0}Kč", 'url' => '/'],
	json_decode($dueMessage->toPayload(), true, flags: JSON_THROW_ON_ERROR),
);

$sliding = new Reminder(2, 'Kdykoliv v měsíci', 2026, 1, ReminderKind::Sliding, 15000, '2026-01-31');
$slidingMessage = NotificationMessage::fromReminder($sliding);
Assert::same('Zaplaťte do konce měsíce', $slidingMessage->title);
Assert::same("Kdykoliv v měsíci · 150\u{a0}Kč · do 31.\u{a0}1.\u{a0}2026", $slidingMessage->body);
Assert::same('/', $slidingMessage->url);

$wholeCrowns = new Reminder(3, 'Nájem', 2026, 7, ReminderKind::Due, 1500000, '2026-07-01');
Assert::same("Nájem · 15\u{a0}000\u{a0}Kč", NotificationMessage::fromReminder($wholeCrowns)->body);

Assert::exception(
	static fn() => NotificationMessage::fromReminder(
		new Reminder(4, 'Rozbité datum', 2026, 1, ReminderKind::Sliding, 1000, 'not-a-date'),
	),
	Throwable::class,
);

Assert::exception(
	static fn() => NotificationMessage::fromReminder(
		new Reminder(5, 'Prázdné datum', 2026, 1, ReminderKind::Sliding, 1000, ''),
	),
	Throwable::class,
);

Assert::exception(
	static fn() => NotificationMessage::fromReminder(
		new Reminder(6, 'Přetečení dne', 2026, 2, ReminderKind::Sliding, 1000, '2026-02-30'),
	),
	Throwable::class,
);

$leapYear = new Reminder(7, 'Přestupný rok', 2024, 2, ReminderKind::Sliding, 2000, '2024-02-29');
Assert::same(
	"Přestupný rok · 20\u{a0}Kč · do 29.\u{a0}2.\u{a0}2024",
	NotificationMessage::fromReminder($leapYear)->body,
);
