<?php

declare(strict_types=1);

use App\Database\Db;
use App\Model\NotificationLogRepository;
use App\Model\PaymentRepository;
use App\Model\PushSubscriptionRepository;
use App\Model\ServiceRepository;
use App\Notification\DispatchSummary;
use App\Notification\NotificationDispatcher;
use App\Notification\NotificationPlanner;
use App\Notification\SendResult;
use Tester\Assert;
use Tests\Helpers\FakeClock;
use Tests\Helpers\FakeLogger;
use Tests\Helpers\FakeSender;
use Tests\Helpers\TestDatabase;

require __DIR__ . '/../bootstrap.php';

function buildDispatcher(
	Db $db,
	FakeClock $clock,
	FakeSender $sender,
	FakeLogger $logger,
): NotificationDispatcher {
	return new NotificationDispatcher(
		$clock,
		new NotificationPlanner(new ServiceRepository($db), new PaymentRepository($db)),
		$sender,
		new NotificationLogRepository($db, $clock),
		new PushSubscriptionRepository($db),
		$logger,
	);
}

$today = new DateTimeImmutable('2026-07-15T08:00:00', new DateTimeZone('Europe/Prague'));

$db = TestDatabase::create();
$services = new ServiceRepository($db);
$serviceId = $services->insert([
	'name' => 'Internet',
	'amount' => 60000,
	'period' => 'monthly',
	'due_day' => 15,
]);

$clock = new FakeClock($today);

$noSubscribersSender = new FakeSender([SendResult::nothingToSend()]);
$noSubscribersLogger = new FakeLogger();
$noSubscribersSummary = buildDispatcher($db, $clock, $noSubscribersSender, $noSubscribersLogger)->dispatch();

Assert::type(DispatchSummary::class, $noSubscribersSummary);
Assert::same(1, $noSubscribersSummary->planned);
Assert::same(0, $noSubscribersSummary->sent);
Assert::same(0, $noSubscribersSummary->alreadySent);
Assert::same(1, $noSubscribersSummary->noSubscribers);
Assert::same(0, $noSubscribersSummary->notDelivered);
Assert::same(0, $noSubscribersSummary->failed);
Assert::count(1, $noSubscribersSender->calls, 'bez pre-checku se sender vola vzdy, i bez existujicich odberu');
Assert::same([], $noSubscribersLogger->entries);
Assert::same([], $db->fetchAll('SELECT * FROM notification_log', []), 'nothingToSend se neclaimuje');

$noReminderClock = new FakeClock(new DateTimeImmutable('2026-11-11T08:00:00', new DateTimeZone('Europe/Prague')));
$noReminderSender = new FakeSender([]);
$noReminderSummary = buildDispatcher($db, $noReminderClock, $noReminderSender, new FakeLogger())->dispatch();
Assert::same(0, $noReminderSummary->planned);
Assert::same(0, $noReminderSummary->sent);
Assert::same(0, $noReminderSummary->alreadySent);
Assert::same(0, $noReminderSummary->noSubscribers);
Assert::same([], $noReminderSender->calls, 'zadna naplanovana upominka = sender se vubec nevola');

$successSender = new FakeSender([new SendResult(2, 0, [])]);
$successLogger = new FakeLogger();
$successSummary = buildDispatcher($db, $clock, $successSender, $successLogger)->dispatch();

Assert::same(1, $successSummary->planned);
Assert::same(1, $successSummary->sent);
Assert::same(0, $successSummary->alreadySent);
Assert::count(1, $successSender->calls);
Assert::same($serviceId, $successSender->calls[0]->serviceId);
Assert::same([], $successLogger->entries);

$notificationLog = new NotificationLogRepository($db, $clock);
Assert::true($notificationLog->wasSent($serviceId, 2026, 7));

$repeatSender = new FakeSender([]);
$repeatSummary = buildDispatcher($db, $clock, $repeatSender, new FakeLogger())->dispatch();

Assert::same(1, $repeatSummary->planned);
Assert::same(0, $repeatSummary->sent);
Assert::same(1, $repeatSummary->alreadySent);
Assert::same(0, $repeatSummary->noSubscribers);
Assert::same(0, $repeatSummary->failed);
Assert::same([], $repeatSender->calls, 'jiz odeslano - sender se pro tuto periodu uz nevola');

$expiringDb = TestDatabase::create();
$expiringServices = new ServiceRepository($expiringDb);
$expiringServiceId = $expiringServices->insert([
	'name' => 'Elektřina',
	'amount' => 250000,
	'period' => 'monthly',
	'due_day' => 15,
]);
$expiringSubscriptions = new PushSubscriptionRepository($expiringDb);
$expiringSubscriptions->save(['endpoint' => 'https://push.example.com/gone', 'p256dh' => 'key', 'auth' => 'auth']);
$expiringSubscriptions->save(['endpoint' => 'https://push.example.com/stays', 'p256dh' => 'key', 'auth' => 'auth']);

$expiringSender = new FakeSender([new SendResult(1, 1, ['https://push.example.com/gone'])]);
$expiringSummary = buildDispatcher($expiringDb, $clock, $expiringSender, new FakeLogger())->dispatch();

Assert::same(1, $expiringSummary->sent);
Assert::same(0, $expiringSummary->failed);
Assert::same(1, $expiringSummary->undeliveredSubscriptions, 'castecne selhani se promita do souhrnu i pri delivered > 0');
$remaining = array_column($expiringSubscriptions->findAll(), 'endpoint');
Assert::same(['https://push.example.com/stays'], $remaining);

$expiringNotificationLog = new NotificationLogRepository($expiringDb, $clock);
Assert::true($expiringNotificationLog->wasSent($expiringServiceId, 2026, 7));

$isolationDb = TestDatabase::create();
$isolationServices = new ServiceRepository($isolationDb);
$throwingId = $isolationServices->insert([
	'name' => 'Selhávající',
	'amount' => 10000,
	'period' => 'monthly',
	'due_day' => 15,
]);
$okId = $isolationServices->insert([
	'name' => 'V pořádku',
	'amount' => 20000,
	'period' => 'monthly',
	'due_day' => 15,
]);
$isolationSubscriptions = new PushSubscriptionRepository($isolationDb);
$isolationSubscriptions->save(['endpoint' => 'https://push.example.com/x', 'p256dh' => 'key', 'auth' => 'auth']);

$throwingSender = new FakeSender([
	new RuntimeException('VAPID klíče nejsou nakonfigurované.'),
	new SendResult(1, 0, []),
]);
$throwingLogger = new FakeLogger();
$throwingSummary = buildDispatcher($isolationDb, $clock, $throwingSender, $throwingLogger)->dispatch();

Assert::same(2, $throwingSummary->planned);
Assert::same(1, $throwingSummary->sent);
Assert::same(1, $throwingSummary->failed);
Assert::count(2, $throwingSender->calls, 'jedna vyjimka nezastavi zpracovani zbylych upominek');
Assert::count(1, $throwingLogger->entries);
Assert::same(Tracy\ILogger::ERROR, $throwingLogger->entries[0]['level']);
Assert::true(str_contains((string) $throwingLogger->entries[0]['value'], 'VAPID klíče nejsou nakonfigurované.'));

$isolationNotificationLog = new NotificationLogRepository($isolationDb, $clock);
Assert::false($isolationNotificationLog->wasSent($throwingId, 2026, 7), 'selhana upominka se neclaimuje - muze se zkusit znovu');
Assert::true($isolationNotificationLog->wasSent($okId, 2026, 7));

$retrySender = new FakeSender([new SendResult(1, 0, [])]);
$retrySummary = buildDispatcher($isolationDb, $clock, $retrySender, new FakeLogger())->dispatch();
Assert::same(2, $retrySummary->planned, 'planner nezna notification_log, vraci pro dnesek stale obe sluzby');
Assert::same(1, $retrySummary->alreadySent, 'jiz odeslana sluzba se preskoci bez volani senderu');
Assert::same(1, $retrySummary->sent, 'NAPRAVA: po oprave se drive selhana upominka skutecne posle');
Assert::count(1, $retrySender->calls, 'sender se vola jen pro drive selhanou sluzbu');
Assert::true($isolationNotificationLog->wasSent($throwingId, 2026, 7));

$attemptFailedDb = TestDatabase::create();
$attemptFailedServices = new ServiceRepository($attemptFailedDb);
$attemptFailedId = $attemptFailedServices->insert([
	'name' => 'Payload moc velký',
	'amount' => 30000,
	'period' => 'monthly',
	'due_day' => 15,
]);
$attemptFailedSubscriptions = new PushSubscriptionRepository($attemptFailedDb);
$attemptFailedSubscriptions->save(['endpoint' => 'https://push.example.com/y', 'p256dh' => 'key', 'auth' => 'auth']);

$attemptFailedSender = new FakeSender([SendResult::attemptFailed(1)]);
$attemptFailedLogger = new FakeLogger();
$attemptFailedSummary = buildDispatcher($attemptFailedDb, $clock, $attemptFailedSender, $attemptFailedLogger)->dispatch();

Assert::same(0, $attemptFailedSummary->sent);
Assert::same(0, $attemptFailedSummary->alreadySent);
Assert::same(0, $attemptFailedSummary->noSubscribers);
Assert::same(1, $attemptFailedSummary->notDelivered);
Assert::same(0, $attemptFailedSummary->failed, 'attemptFailed neni vyjimka, jde do notDelivered');
Assert::same(1, $attemptFailedSummary->undeliveredSubscriptions);
Assert::same(
	[],
	$attemptFailedLogger->entries,
	'sender uz sam zaloguje pricinu (napr. payload limit) - dispatcher neduplikuje log',
);

$attemptFailedNotificationLog = new NotificationLogRepository($attemptFailedDb, $clock);
Assert::false(
	$attemptFailedNotificationLog->wasSent($attemptFailedId, 2026, 7),
	'notDelivered se neclaimuje - dalsi beh to zkusi znovu',
);
