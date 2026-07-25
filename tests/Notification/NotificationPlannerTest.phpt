<?php

declare(strict_types=1);

use App\Model\PaymentRepository;
use App\Model\ServiceRepository;
use App\Notification\NotificationPlanner;
use App\Notification\Reminder;
use App\Notification\ReminderKind;
use Tester\Assert;
use Tests\Helpers\TestDatabase;

require __DIR__ . '/../bootstrap.php';

$db = TestDatabase::create();
$services = new ServiceRepository($db);
$payments = new PaymentRepository($db);
$planner = new NotificationPlanner($services, $payments);

/**
 * @param list<Reminder> $reminders
 * @return list<int>
 */
function serviceIds(array $reminders): array
{
	return array_map(static fn(Reminder $r): int => $r->serviceId, $reminders);
}

$firesAt = static function (DateTimeImmutable $today, int $serviceId) use ($planner): bool {
	return in_array($serviceId, serviceIds($planner->plan($today)->reminders), true);
};
$fires = static function (string $date, int $serviceId) use ($firesAt): bool {
	return $firesAt(new DateTimeImmutable($date), $serviceId);
};
$reminderFor = static function (string $date, int $serviceId) use ($planner): Reminder {
	foreach ($planner->plan(new DateTimeImmutable($date))->reminders as $reminder) {
		if ($reminder->serviceId === $serviceId) {
			return $reminder;
		}
	}

	throw new RuntimeException("Reminder pro službu {$serviceId} dne {$date} nebyl nalezen.");
};

$sweep = static function (int $serviceId, string $from, string $to) use ($firesAt): array {
	$hits = [];
	$day = new DateTimeImmutable($from);
	$end = new DateTimeImmutable($to);
	while ($day <= $end) {
		if ($firesAt($day, $serviceId)) {
			$hits[] = $day->format('Y-m-d');
		}
		$day = $day->modify('+1 day');
	}

	return $hits;
};

Assert::same([], serviceIds($planner->plan(new DateTimeImmutable('2026-07-15'))->reminders));

$internetId = $services->insert([
	'name' => 'Internet',
	'amount' => 60000,
	'period' => 'monthly',
	'due_day' => 15,
]);

Assert::false($fires('2026-07-14', $internetId));
Assert::false($fires('2026-07-16', $internetId));
Assert::true($fires('2026-07-15', $internetId));

Assert::count(1, $planner->plan(new DateTimeImmutable('2026-07-15'))->reminders);
$onDue = $reminderFor('2026-07-15', $internetId);
Assert::same('Internet', $onDue->serviceName);
Assert::same(2026, $onDue->periodYear);
Assert::same(7, $onDue->periodMonth);
Assert::same(ReminderKind::Due, $onDue->kind);
Assert::same(60000, $onDue->amount);
Assert::same('2026-07-15', $onDue->dueDate);

$payments->insert([
	'service_id' => $internetId,
	'period_year' => 2026,
	'period_month' => 7,
	'due_date' => '2026-07-15',
	'paid_date' => '2026-07-10',
	'amount' => 60000,
]);
Assert::false($fires('2026-07-15', $internetId));

$electricityId = $services->insert([
	'name' => 'Elektřina',
	'amount' => 250000,
	'period' => 'monthly',
	'due_day' => 20,
]);
$payments->insert([
	'service_id' => $electricityId,
	'period_year' => 2026,
	'period_month' => 7,
	'due_date' => '2026-07-20',
	'skipped_at' => '2026-07-01',
	'amount' => 250000,
]);
Assert::false($fires('2026-07-20', $electricityId));

$unsettledId = $services->insert([
	'name' => 'Vrácené přeskočení',
	'amount' => 20000,
	'period' => 'monthly',
	'due_day' => 5,
]);
$payments->insert([
	'service_id' => $unsettledId,
	'period_year' => 2026,
	'period_month' => 9,
	'due_date' => '2026-09-05',
	'amount' => 21000,
]);
Assert::true($fires('2026-09-05', $unsettledId));
$unsettledReminder = $reminderFor('2026-09-05', $unsettledId);
Assert::same(21000, $unsettledReminder->amount);
Assert::same(ReminderKind::Due, $unsettledReminder->kind);
Assert::same('2026-09-05', $unsettledReminder->dueDate);

$domainId = $services->insert([
	'name' => 'Doména',
	'amount' => 30000,
	'period' => 'yearly',
	'due_day' => 10,
	'due_month' => 3,
]);
Assert::false($fires('2026-07-10', $domainId));
Assert::false($fires('2026-03-09', $domainId));
Assert::false($fires('2026-03-11', $domainId));
Assert::true($fires('2026-03-10', $domainId));
$yearlyDue = $reminderFor('2026-03-10', $domainId);
Assert::same(2026, $yearlyDue->periodYear);
Assert::same(3, $yearlyDue->periodMonth);
Assert::same(ReminderKind::Due, $yearlyDue->kind);
Assert::same('2026-03-10', $yearlyDue->dueDate);

$clampedId = $services->insert([
	'name' => 'Pojištění',
	'amount' => 12000,
	'period' => 'monthly',
	'due_day' => 31,
]);
Assert::false($fires('2026-02-27', $clampedId));
Assert::true($fires('2026-02-28', $clampedId));
Assert::false($fires('2026-04-29', $clampedId));
Assert::true($fires('2026-04-30', $clampedId));
Assert::false($fires('2026-07-30', $clampedId));
Assert::true($fires('2026-07-31', $clampedId));

$leap29Id = $services->insert([
	'name' => 'Předplatné 29',
	'amount' => 5000,
	'period' => 'monthly',
	'due_day' => 29,
]);
Assert::false($fires('2026-02-27', $leap29Id));
Assert::true($fires('2026-02-28', $leap29Id));
Assert::true($fires('2024-02-29', $leap29Id));
Assert::false($fires('2024-02-28', $leap29Id));

$slidingId = $services->insert([
	'name' => 'Kdykoliv v měsíci',
	'amount' => 15000,
	'period' => 'monthly',
	'due_day' => 1,
	'is_sliding' => 1,
]);

Assert::false($fires('2026-01-27', $slidingId));
Assert::false($fires('2026-01-29', $slidingId));
Assert::true($fires('2026-01-28', $slidingId));
$slidingItem = $reminderFor('2026-01-28', $slidingId);
Assert::same(ReminderKind::Sliding, $slidingItem->kind);
Assert::same(2026, $slidingItem->periodYear);
Assert::same(1, $slidingItem->periodMonth);
Assert::same(15000, $slidingItem->amount);
Assert::same('2026-01-31', $slidingItem->dueDate);

Assert::false($fires('2026-04-26', $slidingId));
Assert::false($fires('2026-04-28', $slidingId));
Assert::true($fires('2026-04-27', $slidingId));

Assert::false($fires('2026-02-24', $slidingId));
Assert::false($fires('2026-02-26', $slidingId));
Assert::true($fires('2026-02-25', $slidingId));

Assert::false($fires('2024-02-25', $slidingId));
Assert::false($fires('2024-02-27', $slidingId));
Assert::true($fires('2024-02-26', $slidingId));

$payments->insert([
	'service_id' => $slidingId,
	'period_year' => 2026,
	'period_month' => 1,
	'due_date' => '2026-01-31',
	'paid_date' => '2026-01-05',
	'amount' => 15000,
]);
Assert::false($fires('2026-01-28', $slidingId));

$payments->insert([
	'service_id' => $slidingId,
	'period_year' => 2026,
	'period_month' => 2,
	'due_date' => '2026-02-28',
	'skipped_at' => '2026-02-01',
	'amount' => 15000,
]);
Assert::false($fires('2026-02-25', $slidingId));

$archivedId = $services->insert([
	'name' => 'Zrušené předplatné',
	'amount' => 19900,
	'period' => 'monthly',
	'due_day' => 15,
]);
$services->archive($archivedId);
Assert::false($fires('2026-08-15', $archivedId));

$reactivatedId = $services->insert([
	'name' => 'Znovu aktivní',
	'amount' => 10000,
	'period' => 'monthly',
	'due_day' => 18,
]);
$services->archive($reactivatedId);
Assert::false($fires('2026-09-18', $reactivatedId));
$services->reactivate($reactivatedId);
Assert::true($fires('2026-09-18', $reactivatedId));

Assert::true($firesAt(
	new DateTimeImmutable('2026-03-27T23:30:00', new DateTimeZone('UTC')),
	$slidingId,
));
Assert::true($firesAt(
	new DateTimeImmutable('2026-10-27T23:30:00', new DateTimeZone('UTC')),
	$slidingId,
));

$decemberId = $services->insert([
	'name' => 'Roční prosinec',
	'amount' => 80000,
	'period' => 'yearly',
	'due_day' => 31,
	'due_month' => 12,
]);
Assert::true($fires('2026-12-31', $decemberId));
Assert::false($fires('2027-01-31', $decemberId));
Assert::false($fires('2026-01-31', $decemberId));

$januaryId = $services->insert([
	'name' => 'Roční leden',
	'amount' => 90000,
	'period' => 'yearly',
	'due_day' => 15,
	'due_month' => 1,
]);
Assert::true($fires('2027-01-15', $januaryId));
Assert::false($fires('2026-12-15', $januaryId));

$yearlyClampFebId = $services->insert([
	'name' => 'Roční klamp únor',
	'amount' => 25000,
	'period' => 'yearly',
	'due_day' => 31,
	'due_month' => 2,
]);
Assert::false($fires('2026-02-27', $yearlyClampFebId));
Assert::true($fires('2026-02-28', $yearlyClampFebId));
Assert::true($fires('2024-02-29', $yearlyClampFebId));

$conflictId = $services->insert([
	'name' => 'Rozpor konfigurace',
	'amount' => 45000,
	'period' => 'monthly',
	'due_day' => 15,
]);
$payments->insert([
	'service_id' => $conflictId,
	'period_year' => 2026,
	'period_month' => 7,
	'due_date' => '2026-07-15',
	'amount' => 45000,
]);
$conflictService = $services->find($conflictId);
Assert::notSame(null, $conflictService);
$services->update($conflictId, [
	'name' => (string) $conflictService['name'],
	'amount' => (int) $conflictService['amount'],
	'period' => (string) $conflictService['period'],
	'due_day' => 25,
	'due_month' => $conflictService['due_month'] !== null ? (int) $conflictService['due_month'] : null,
	'category_id' => $conflictService['category_id'] !== null ? (int) $conflictService['category_id'] : null,
	'is_sliding' => (int) $conflictService['is_sliding'],
]);
Assert::true($fires('2026-07-15', $conflictId));
Assert::false($fires('2026-07-25', $conflictId));

$multiFirstId = $services->insert([
	'name' => 'Souběh A',
	'amount' => 10000,
	'period' => 'monthly',
	'due_day' => 22,
]);
$multiSecondId = $services->insert([
	'name' => 'Souběh B',
	'amount' => 20000,
	'period' => 'monthly',
	'due_day' => 22,
]);
$multiYearlyId = $services->insert([
	'name' => 'Souběh C',
	'amount' => 30000,
	'period' => 'yearly',
	'due_day' => 22,
	'due_month' => 5,
]);
$multiDay = serviceIds($planner->plan(new DateTimeImmutable('2026-05-22'))->reminders);
Assert::same([$multiFirstId, $multiSecondId, $multiYearlyId], $multiDay);
Assert::count(3, array_unique($multiDay));

Assert::same([], serviceIds($planner->plan(new DateTimeImmutable('2026-11-11'))->reminders));

$yearlySnapshotId = $services->insert([
	'name' => 'Roční se snapshotem',
	'amount' => 40000,
	'period' => 'yearly',
	'due_day' => 10,
	'due_month' => 6,
]);
$payments->insert([
	'service_id' => $yearlySnapshotId,
	'period_year' => 2026,
	'period_month' => 6,
	'due_date' => '2026-06-20',
	'amount' => 42000,
]);
Assert::false($fires('2026-06-10', $yearlySnapshotId));
Assert::true($fires('2026-06-20', $yearlySnapshotId));
$yearlySnapshotReminder = $reminderFor('2026-06-20', $yearlySnapshotId);
Assert::same(42000, $yearlySnapshotReminder->amount);
Assert::same('2026-06-20', $yearlySnapshotReminder->dueDate);

$slidingSnapshotId = $services->insert([
	'name' => 'Klouzavá se snapshotem',
	'amount' => 8000,
	'period' => 'monthly',
	'due_day' => 1,
	'is_sliding' => 1,
]);
$payments->insert([
	'service_id' => $slidingSnapshotId,
	'period_year' => 2026,
	'period_month' => 3,
	'due_date' => '2026-03-31',
	'amount' => 8500,
]);
Assert::true($fires('2026-03-28', $slidingSnapshotId));
$slidingSnapshotReminder = $reminderFor('2026-03-28', $slidingSnapshotId);
Assert::same(8500, $slidingSnapshotReminder->amount);
Assert::same('2026-03-31', $slidingSnapshotReminder->dueDate);
Assert::same(ReminderKind::Sliding, $slidingSnapshotReminder->kind);

$noDueMonthId = $services->insert([
	'name' => 'Roční bez měsíce',
	'amount' => 10000,
	'period' => 'yearly',
	'due_day' => 15,
]);
$neighbourId = $services->insert([
	'name' => 'Soused',
	'amount' => 5000,
	'period' => 'monthly',
	'due_day' => 15,
]);
Assert::false($fires('2026-06-15', $noDueMonthId));
Assert::true($fires('2026-06-15', $neighbourId));

$yearSweepId = $services->insert([
	'name' => 'Celoroční sweep',
	'amount' => 10000,
	'period' => 'monthly',
	'due_day' => 15,
]);
$yearSweepHits = $sweep($yearSweepId, '2026-01-01', '2026-12-31');
Assert::count(12, $yearSweepHits);
Assert::same(
	array_map(static fn(int $m): string => sprintf('2026-%02d-15', $m), range(1, 12)),
	$yearSweepHits,
);

$slidingSweepId = $services->insert([
	'name' => 'Klouzavá sweep',
	'amount' => 5000,
	'period' => 'monthly',
	'due_day' => 1,
	'is_sliding' => 1,
]);
$slidingSweepHits = $sweep($slidingSweepId, '2026-01-01', '2026-12-31');
Assert::count(12, $slidingSweepHits);
Assert::same(
	[
		'2026-01-28', '2026-02-25', '2026-03-28', '2026-04-27',
		'2026-05-28', '2026-06-27', '2026-07-28', '2026-08-28',
		'2026-09-27', '2026-10-28', '2026-11-27', '2026-12-28',
	],
	$slidingSweepHits,
);

$invalidDueDateId = $services->insert([
	'name' => 'Rozbitá klouzavá',
	'amount' => 2000,
	'period' => 'monthly',
	'due_day' => 1,
	'is_sliding' => 1,
]);
$payments->insert([
	'service_id' => $invalidDueDateId,
	'period_year' => 2026,
	'period_month' => 7,
	'due_date' => 'neplatné-datum',
	'amount' => 2000,
]);
$invalidFixedDueDateId = $services->insert([
	'name' => 'Rozbitá pevný den',
	'amount' => 3000,
	'period' => 'monthly',
	'due_day' => 15,
]);
$payments->insert([
	'service_id' => $invalidFixedDueDateId,
	'period_year' => 2026,
	'period_month' => 7,
	'due_date' => 'tomorrow',
	'amount' => 3000,
]);
$healthyNeighbourId = $services->insert([
	'name' => 'Zdravý soused',
	'amount' => 1000,
	'period' => 'monthly',
	'due_day' => 15,
]);

Assert::false($fires('2026-07-15', $invalidDueDateId), 'neparsovatelné due_date se nikdy nenaplánuje jako upomínka (klouzavá)');
Assert::false($fires('2026-07-15', $invalidFixedDueDateId), 'neparsovatelné due_date se nikdy nenaplánuje jako upomínka (pevný den, vč. relativního "tomorrow")');
Assert::true($fires('2026-07-15', $healthyNeighbourId), 'zdravý soused vedle rozbitých položek dostane upomínku');

$brokenPlan = $planner->plan(new DateTimeImmutable('2026-07-15'));
Assert::count(
	2,
	$brokenPlan->invalidDueDateServiceIds,
	'poškozený payment je vázaný na období 2026-07, napočte se pro kterýkoli den v tomto měsíci — pro obě periody (klouzavou i pevný den)',
);
Assert::true(in_array($invalidDueDateId, $brokenPlan->invalidDueDateServiceIds, true));
Assert::true(in_array($invalidFixedDueDateId, $brokenPlan->invalidDueDateServiceIds, true), 'detekce už není slepá pro službu s pevným dnem splatnosti');
Assert::same([], $planner->plan(new DateTimeImmutable('2026-08-16'))->invalidDueDateServiceIds, 'jiné období už poškozené payment řádky vůbec nenajde');

$crlfId = $services->insert([
	'name' => "Falešný\r\nřádek",
	'amount' => 500,
	'period' => 'monthly',
	'due_day' => 15,
]);
$crlfReminder = $reminderFor('2026-07-15', $crlfId);
Assert::false(str_contains($crlfReminder->serviceName, "\r"));
Assert::false(str_contains($crlfReminder->serviceName, "\n"));
Assert::same('Falešný  řádek', $crlfReminder->serviceName);
