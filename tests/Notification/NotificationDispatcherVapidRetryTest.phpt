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
use App\Notification\WebPushSender;
use Base64Url\Base64Url;
use Minishlink\WebPush\VAPID;
use Nyholm\Psr7\Response;
use Tester\Assert;
use Tests\Helpers\FakeClock;
use Tests\Helpers\FakeHttpClient;
use Tests\Helpers\FakeLogger;
use Tests\Helpers\TestDatabase;

require __DIR__ . '/../bootstrap.php';

function vapidDispatcher(Db $db, FakeClock $clock, NotificationSender $sender, FakeLogger $logger): NotificationDispatcher
{
	return new NotificationDispatcher(
		$clock,
		new NotificationPlanner(new ServiceRepository($db), new PaymentRepository($db)),
		$sender,
		new NotificationLogRepository($db, $clock),
		new PushSubscriptionRepository($db),
		$logger,
	);
}

function vapidKey(): string
{
	return VAPID::createVapidKeys()['publicKey'];
}

function vapidAuth(): string
{
	return Base64Url::encode(random_bytes(16));
}

$clock = new FakeClock(new DateTimeImmutable('2026-07-15T08:00:00', new DateTimeZone('Europe/Prague')));

$db = TestDatabase::create();
$services = new ServiceRepository($db);
$rentId = $services->insert(['name' => 'Nájem', 'amount' => 1500000, 'period' => 'monthly', 'due_day' => 15]);
$internetId = $services->insert(['name' => 'Internet', 'amount' => 60000, 'period' => 'monthly', 'due_day' => 15]);
$netflixId = $services->insert(['name' => 'Netflix', 'amount' => 24900, 'period' => 'monthly', 'due_day' => 15]);
$subs = new PushSubscriptionRepository($db);
$subs->save(['endpoint' => 'https://fcm.googleapis.com/telefon', 'p256dh' => vapidKey(), 'auth' => vapidAuth()]);

$brokenLogger = new FakeLogger();
$brokenVapid = new WebPushSender($subs, new FakeLogger(), $clock, '', '', '', new FakeHttpClient([]));
$brokenSummary = vapidDispatcher($db, $clock, $brokenVapid, $brokenLogger)->dispatch();

Assert::same(3, $brokenSummary->planned);
Assert::same(0, $brokenSummary->sent);
Assert::same(3, $brokenSummary->failed, 'izolace: dávka nespadla po 1. VapidNotConfiguredException');
Assert::count(3, $brokenLogger->entries);
foreach ($brokenLogger->entries as $entry) {
	Assert::same(Tracy\ILogger::ERROR, $entry['level']);
	Assert::type('string', $entry['value'], 'do logu jde jen getMessage(), ne objekt výjimky');
	Assert::true(str_contains((string) $entry['value'], 'VAPID'));
}
Assert::same(
	[],
	$db->fetchAll('SELECT * FROM notification_log', []),
	'NAPRAVA: 100% selhani se neclaimuje, notification_log zustava prazdny',
);

$vapid = VAPID::createVapidKeys();
$http = new FakeHttpClient([201, 201, 201]);
$goodSender = new WebPushSender($subs, new FakeLogger(), $clock, $vapid['publicKey'], $vapid['privateKey'], 'mailto:a@b.cz', $http);
$logger2 = new FakeLogger();
$summary2 = vapidDispatcher($db, $clock, $goodSender, $logger2)->dispatch();
Assert::same(3, $summary2->sent, 'NAPRAVA: druhy beh po opravene konfiguraci skutecne posle vsechny 3 upominky');
Assert::same(0, $summary2->alreadySent);
Assert::count(3, $http->requests, 'zadna upominka nebyla drive zaclaimovana, sender se zavolal pro vsechny');
Assert::count(3, $db->fetchAll('SELECT * FROM notification_log', []));

$db2 = TestDatabase::create();
$svc2 = new ServiceRepository($db2);
$svc2->insert(['name' => 'Služba', 'amount' => 10000, 'period' => 'monthly', 'due_day' => 15]);
$subs2 = new PushSubscriptionRepository($db2);
$order = ['ok-201', 'gone-404', 'gone-410', 'err-500', 'rate-429', 'big-413', 'forb-403'];
foreach ($order as $name) {
	$subs2->save(['endpoint' => 'https://fcm.googleapis.com/' . $name, 'p256dh' => vapidKey(), 'auth' => vapidAuth()]);
}
$http2 = new FakeHttpClient([201, 404, 410, new Response(500), 429, 413, 403]);
$sender2 = new WebPushSender($subs2, new FakeLogger(), $clock, $vapid['publicKey'], $vapid['privateKey'], 'mailto:a@b.cz', $http2);
$summary3 = vapidDispatcher($db2, $clock, $sender2, new FakeLogger())->dispatch();

Assert::same(1, $summary3->sent, 'delivered > 0 => sent, i kdyz 6 ze 7 odberu selhalo');
Assert::same(0, $summary3->failed);
Assert::same(6, $summary3->undeliveredSubscriptions, 'castecne selhani je videt v souhrnu, ne jen tise ztraceno');
$left = array_column($subs2->findAll(), 'endpoint');
Assert::same([
	'https://fcm.googleapis.com/ok-201',
	'https://fcm.googleapis.com/err-500',
	'https://fcm.googleapis.com/rate-429',
	'https://fcm.googleapis.com/big-413',
	'https://fcm.googleapis.com/forb-403',
], $left, '404/410 smazany, 500/429/413/403 zustaly');

$db3 = TestDatabase::create();
$svc3 = new ServiceRepository($db3);
$svc3->insert(['name' => 'A', 'amount' => 1, 'period' => 'monthly', 'due_day' => 15]);
$svc3->insert(['name' => 'B', 'amount' => 2, 'period' => 'monthly', 'due_day' => 15]);
$subs3 = new PushSubscriptionRepository($db3);
$subs3->save(['endpoint' => 'https://fcm.googleapis.com/dead', 'p256dh' => vapidKey(), 'auth' => vapidAuth()]);
$http3 = new FakeHttpClient([410]);
$logger3 = new FakeLogger();
$sender3 = new WebPushSender($subs3, $logger3, $clock, $vapid['publicKey'], $vapid['privateKey'], 'mailto:a@b.cz', $http3);
$summary4 = vapidDispatcher($db3, $clock, $sender3, $logger3)->dispatch();

Assert::same(2, $summary4->planned);
Assert::same(0, $summary4->sent);
Assert::same(1, $summary4->notDelivered, '1. upominka: jediny odber vyexpiroval (410)');
Assert::same(1, $summary4->noSubscribers, '2. upominka: mezitim vyprazdnena tabulka odberu -> nothingToSend');
Assert::same([], $subs3->findAll());
Assert::same(
	[],
	$db3->fetchAll('SELECT * FROM notification_log', []),
	'NAPRAVA: ani jedna upominka neni zaclaimovana, obe se pri pristim behu zkusi znovu',
);
Assert::count(1, $logger3->entries, 'jen sender sam zaloguje odmitnuty 410, nothingToSend nema co logovat');
Assert::same(1, count($http3->requests));

$db4 = TestDatabase::create();
$svc4 = new ServiceRepository($db4);
$slidingId = $svc4->insert(['name' => 'Kdykoliv', 'amount' => 5000, 'period' => 'monthly', 'due_day' => 1, 'is_sliding' => 1]);
$db4->execute(
	'INSERT INTO payment (service_id, period_year, period_month, due_date, paid_date, amount, created_at)
		VALUES (?, ?, ?, ?, NULL, ?, ?)',
	[$slidingId, 2026, 7, '2026-07-31', 5000, date(DATE_ATOM)],
);
$subs4 = new PushSubscriptionRepository($db4);
$subs4->save(['endpoint' => 'https://fcm.googleapis.com/x', 'p256dh' => vapidKey(), 'auth' => vapidAuth()]);

$slidingClock = new FakeClock(new DateTimeImmutable('2026-07-28T08:00:00', new DateTimeZone('Europe/Prague')));
$http4 = new FakeHttpClient([201]);
$sender4 = new WebPushSender($subs4, new FakeLogger(), $slidingClock, $vapid['publicKey'], $vapid['privateKey'], 'mailto:a@b.cz', $http4);
$summary5 = vapidDispatcher($db4, $slidingClock, $sender4, new FakeLogger())->dispatch();
Assert::same(1, $summary5->planned, 'sanity: sliding upominka EOM-3');
Assert::same(1, $summary5->sent);
