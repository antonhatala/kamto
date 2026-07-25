<?php

declare(strict_types=1);

use App\Model\NotificationLogRepository;
use App\Model\ServiceRepository;
use Tester\Assert;
use Tests\Helpers\FakeClock;
use Tests\Helpers\TestDatabase;

require __DIR__ . '/../bootstrap.php';

$db = TestDatabase::create();
$services = new ServiceRepository($db);

$serviceId = $services->insert([
	'name' => 'Internet',
	'amount' => 60000,
	'period' => 'monthly',
	'due_day' => 12,
]);
$otherServiceId = $services->insert([
	'name' => 'Elektřina',
	'amount' => 250000,
	'period' => 'monthly',
	'due_day' => 10,
]);

$clock1 = new FakeClock(new DateTimeImmutable('2026-07-23T10:00:00+02:00'));
$log1 = new NotificationLogRepository($db, $clock1);

Assert::false($log1->wasSent($serviceId, 2026, 7));

Assert::true($log1->markSent($serviceId, 2026, 7));
Assert::true($log1->wasSent($serviceId, 2026, 7));
Assert::false($log1->wasSent($serviceId, 2026, 8));
Assert::false($log1->wasSent($otherServiceId, 2026, 7));

$row = $db->fetch(
	'SELECT * FROM notification_log WHERE service_id = ? AND period_year = ? AND period_month = ?',
	[$serviceId, 2026, 7],
);
Assert::same($clock1->now()->format(DATE_ATOM), $row['sent_at']);

$clock2 = new FakeClock(new DateTimeImmutable('2026-07-24T12:00:00+02:00'));
$log2 = new NotificationLogRepository($db, $clock2);
Assert::false($log2->markSent($serviceId, 2026, 7));

$rowAfterSecondMark = $db->fetch(
	'SELECT * FROM notification_log WHERE service_id = ? AND period_year = ? AND period_month = ?',
	[$serviceId, 2026, 7],
);
Assert::same($row['sent_at'], $rowAfterSecondMark['sent_at']);
Assert::count(1, $db->fetchAll('SELECT * FROM notification_log WHERE service_id = ?', [$serviceId]));

Assert::true($log1->markSent($otherServiceId, 2026, 7));
Assert::count(2, $db->fetchAll('SELECT * FROM notification_log', []));

$services->delete($serviceId);
Assert::false($log1->wasSent($serviceId, 2026, 7));
Assert::count(1, $db->fetchAll('SELECT * FROM notification_log', []));
Assert::true($log1->wasSent($otherServiceId, 2026, 7));
