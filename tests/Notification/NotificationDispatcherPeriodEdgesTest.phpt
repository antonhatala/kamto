<?php

declare(strict_types=1);

use App\Database\Db;
use App\Model\NotificationLogRepository;
use App\Model\PaymentRepository;
use App\Model\PushSubscriptionRepository;
use App\Model\ServiceRepository;
use App\Notification\NotificationDispatcher;
use App\Notification\NotificationPlanner;
use App\Notification\NotificationSender;
use App\Notification\SendResult;
use Tester\Assert;
use Tests\Helpers\FakeClock;
use Tests\Helpers\FakeLogger;
use Tests\Helpers\FakeSender;
use Tests\Helpers\TestDatabase;

require __DIR__ . '/../bootstrap.php';

function edgeDisp(Db $db, string $now, NotificationSender $sender, FakeLogger $logger): NotificationDispatcher
{
	$clock = new FakeClock(new DateTimeImmutable($now, new DateTimeZone('Europe/Prague')));

	return new NotificationDispatcher(
		$clock,
		new NotificationPlanner(new ServiceRepository($db), new PaymentRepository($db)),
		$sender,
		new NotificationLogRepository($db, $clock),
		new PushSubscriptionRepository($db),
		$logger,
	);
}

function edgeDb(): Db
{
	$db = TestDatabase::create();
	(new PushSubscriptionRepository($db))->save(['endpoint' => 'https://push.example.com/a', 'p256dh' => 'k', 'auth' => 'a']);

	return $db;
}

$db = edgeDb();
$id = (new ServiceRepository($db))->insert(['name' => 'Den31', 'amount' => 1000, 'period' => 'monthly', 'due_day' => 31]);
$s = new FakeSender([new SendResult(1, 0, [])]);
$sum = edgeDisp($db, '2026-04-30T09:00:00', $s, new FakeLogger())->dispatch();
Assert::same(1, $sum->sent, '31. v dubnu -> upominka 30.4.');
Assert::same('2026-04-30', $s->calls[0]->dueDate);
$row = $db->fetch('SELECT * FROM notification_log WHERE service_id = ?', [$id]);
Assert::same(2026, (int) $row['period_year']);
Assert::same(4, (int) $row['period_month']);

$s2 = new FakeSender([]);
$repeat = edgeDisp($db, '2026-04-30T23:59:00', $s2, new FakeLogger())->dispatch();
Assert::same(1, $repeat->alreadySent, '30.4. druhy beh -> jiz odeslano');
Assert::same([], $s2->calls);
$s3 = new FakeSender([new SendResult(1, 0, [])]);
Assert::same(1, edgeDisp($db, '2026-05-31T09:00:00', $s3, new FakeLogger())->dispatch()->sent, 'kveten je nova perioda');
Assert::count(2, $db->fetchAll('SELECT * FROM notification_log', []));

$db2 = edgeDb();
(new ServiceRepository($db2))->insert(['name' => 'Unor29', 'amount' => 1000, 'period' => 'monthly', 'due_day' => 29]);
$sA = new FakeSender([new SendResult(1, 0, [])]);
Assert::same(1, edgeDisp($db2, '2027-02-28T09:00:00', $sA, new FakeLogger())->dispatch()->sent, '2027 neprestupny -> 28.2.');
Assert::same('2027-02-28', $sA->calls[0]->dueDate);
$sB = new FakeSender([new SendResult(1, 0, [])]);
Assert::same(1, edgeDisp($db2, '2028-02-29T09:00:00', $sB, new FakeLogger())->dispatch()->sent, '2028 prestupny -> 29.2.');
Assert::same('2028-02-29', $sB->calls[0]->dueDate);

$db3 = edgeDb();
$yid = (new ServiceRepository($db3))->insert(['name' => 'Rocni', 'amount' => 500000, 'period' => 'yearly', 'due_day' => 31, 'due_month' => 12]);
$sC = new FakeSender([new SendResult(1, 0, [])]);
$sumC = edgeDisp($db3, '2026-12-31T23:30:00', $sC, new FakeLogger())->dispatch();
Assert::same(1, $sumC->sent);
$rowC = $db3->fetch('SELECT * FROM notification_log WHERE service_id = ?', [$yid]);
Assert::same(2026, (int) $rowC['period_year']);
Assert::same(12, (int) $rowC['period_month']);
$sD = new FakeSender([]);
Assert::same(0, edgeDisp($db3, '2027-01-31T09:00:00', $sD, new FakeLogger())->dispatch()->planned, 'v lednu rocni sluzba nema upominku');
$sE = new FakeSender([new SendResult(1, 0, [])]);
Assert::same(1, edgeDisp($db3, '2027-12-31T09:00:00', $sE, new FakeLogger())->dispatch()->sent, 'dalsi rok = nova perioda');
Assert::count(2, $db3->fetchAll('SELECT * FROM notification_log', []));

$db4 = edgeDb();
(new ServiceRepository($db4))->insert(['name' => 'Sliding', 'amount' => 1000, 'period' => 'monthly', 'due_day' => 1, 'is_sliding' => 1]);
$sF = new FakeSender([new SendResult(1, 0, [])]);
$sumF = edgeDisp($db4, '2026-12-28T09:00:00', $sF, new FakeLogger())->dispatch();
Assert::same(1, $sumF->sent);
Assert::same('2026-12-31', $sF->calls[0]->dueDate);
Assert::same(12, (int) $db4->fetch('SELECT * FROM notification_log', [])['period_month']);

$db5 = edgeDb();
$svc5 = new ServiceRepository($db5);
$aid = $svc5->insert(['name' => 'Archiv', 'amount' => 1000, 'period' => 'monthly', 'due_day' => 15]);
$svc5->archive($aid);
$sG = new FakeSender([]);
Assert::same(0, edgeDisp($db5, '2026-07-15T09:00:00', $sG, new FakeLogger())->dispatch()->planned);
Assert::same([], $db5->fetchAll('SELECT * FROM notification_log', []));

$svc5->reactivate($aid);
$sH = new FakeSender([new SendResult(1, 0, [])]);
Assert::same(1, edgeDisp($db5, '2026-07-15T09:00:00', $sH, new FakeLogger())->dispatch()->sent);

$db6 = edgeDb();
$svc6 = new ServiceRepository($db6);
$pid = $svc6->insert(['name' => 'Zaplaceno', 'amount' => 1000, 'period' => 'monthly', 'due_day' => 15]);
$db6->execute(
	'INSERT INTO payment (service_id, period_year, period_month, due_date, paid_date, amount, created_at)
		VALUES (?, ?, ?, ?, ?, ?, ?)',
	[$pid, 2026, 7, '2026-07-15', '2026-07-10', 1000, date(DATE_ATOM)],
);
$sI = new FakeSender([]);
Assert::same(0, edgeDisp($db6, '2026-07-15T09:00:00', $sI, new FakeLogger())->dispatch()->planned);
Assert::same([], $db6->fetchAll('SELECT * FROM notification_log', []));

$db7 = edgeDb();
$svc7 = new ServiceRepository($db7);
$oldId = $svc7->insert(['name' => 'Recreated', 'amount' => 1000, 'period' => 'monthly', 'due_day' => 15]);
$sJ = new FakeSender([new SendResult(1, 0, [])]);
Assert::same(1, edgeDisp($db7, '2026-07-15T09:00:00', $sJ, new FakeLogger())->dispatch()->sent);
$svc7->delete($oldId);
Assert::same([], $db7->fetchAll('SELECT * FROM notification_log', []), 'CASCADE smazal log');
$svc7->insert(['name' => 'Recreated', 'amount' => 1000, 'period' => 'monthly', 'due_day' => 15]);
$sK = new FakeSender([new SendResult(1, 0, [])]);
Assert::same(1, edgeDisp($db7, '2026-07-15T09:00:00', $sK, new FakeLogger())->dispatch()->sent, 'znovuvytvorena sluzba dostane upominku znovu');
