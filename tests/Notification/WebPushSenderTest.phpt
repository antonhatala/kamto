<?php

declare(strict_types=1);

use App\Model\PushSubscriptionRepository;
use App\Notification\Reminder;
use App\Notification\ReminderKind;
use App\Notification\SendResult;
use App\Notification\VapidNotConfiguredException;
use App\Notification\WebPushSender;
use Base64Url\Base64Url;
use Minishlink\WebPush\VAPID;
use Nyholm\Psr7\Response;
use Tester\Assert;
use Tests\Helpers\FakeClock;
use Tests\Helpers\FakeHttpClient;
use Tests\Helpers\FakeLogger;
use Tests\Helpers\FakeTransportException;
use Tests\Helpers\TestDatabase;

require __DIR__ . '/../bootstrap.php';

function randomAuthSecret(): string
{
	return Base64Url::encode(random_bytes(16));
}

function validP256dh(): string
{
	return VAPID::createVapidKeys()['publicKey'];
}

function invalidEcPointP256dh(): string
{
	return Base64Url::encode("\x00" . random_bytes(64));
}

$dueReminder = new Reminder(1, 'Internet', 2026, 7, ReminderKind::Due, 60000, '2026-07-15');
$vapid = VAPID::createVapidKeys();
$clock = new FakeClock(new DateTimeImmutable('2026-07-15T08:00:00', new DateTimeZone('Europe/Prague')));

function repoWithOneSubscription(): PushSubscriptionRepository
{
	$repo = new PushSubscriptionRepository(TestDatabase::create());
	$repo->save(['endpoint' => 'https://push.example.com/existing', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);

	return $repo;
}

$missingKeysCases = [
	['', '', ''],
	[' ', $vapid['privateKey'], 'mailto:kamto@example.com'],
	[$vapid['publicKey'], "\n", 'mailto:kamto@example.com'],
	[$vapid['publicKey'], $vapid['privateKey'], '   '],
];
foreach ($missingKeysCases as [$public, $private, $subject]) {
	$sender = new WebPushSender(
		repoWithOneSubscription(),
		new FakeLogger(),
		$clock,
		$public,
		$private,
		$subject,
		new FakeHttpClient([]),
	);
	Assert::exception(
		static fn() => $sender->sendReminder($dueReminder),
		VapidNotConfiguredException::class,
	);
}

$invalidSubjectSender = new WebPushSender(
	repoWithOneSubscription(),
	new FakeLogger(),
	$clock,
	$vapid['publicKey'],
	$vapid['privateKey'],
	'not-a-valid-subject',
	new FakeHttpClient([]),
);
Assert::exception(
	static fn() => $invalidSubjectSender->sendReminder($dueReminder),
	VapidNotConfiguredException::class,
);

$invalidKeySender = new WebPushSender(
	repoWithOneSubscription(),
	new FakeLogger(),
	$clock,
	'not-a-valid-key-material',
	$vapid['privateKey'],
	'mailto:kamto@example.com',
	new FakeHttpClient([]),
);
try {
	$invalidKeySender->sendReminder($dueReminder);
	Assert::fail('Expected VapidNotConfiguredException.');
} catch (VapidNotConfiguredException $e) {
	Assert::notSame(null, $e->getPrevious());
}

$emptyRepo = new PushSubscriptionRepository(TestDatabase::create());
$emptySender = new WebPushSender(
	$emptyRepo,
	new FakeLogger(),
	$clock,
	$vapid['publicKey'],
	$vapid['privateKey'],
	'mailto:kamto@example.com',
	new FakeHttpClient([]),
);
$emptyResult = $emptySender->sendReminder($dueReminder);
Assert::equal(SendResult::nothingToSend(), $emptyResult);
Assert::same(0, $emptyResult->delivered);
Assert::same(0, $emptyResult->failed);
Assert::same([], $emptyResult->expiredEndpoints);

$emptyBrokenVapidRepo = new PushSubscriptionRepository(TestDatabase::create());
$emptyBrokenVapidSender = new WebPushSender(
	$emptyBrokenVapidRepo,
	new FakeLogger(),
	$clock,
	'',
	'',
	'',
	new FakeHttpClient([]),
);
$emptyBrokenVapidResult = $emptyBrokenVapidSender->sendReminder($dueReminder);
Assert::equal(
	SendResult::nothingToSend(),
	$emptyBrokenVapidResult,
	'bez odběrů je "není komu poslat" platný stav bez ohledu na VAPID konfiguraci — nekontroluje se dřív, než se ví, jestli je vůbec co posílat',
);

$oversizedRepo = new PushSubscriptionRepository(TestDatabase::create());
$oversizedRepo->save(['endpoint' => 'https://push.example.com/oversized', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$oversizedRepo->save(['endpoint' => 'https://push.example.com/oversized-2', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$oversizedLogger = new FakeLogger();
$oversizedSender = new WebPushSender(
	$oversizedRepo,
	$oversizedLogger,
	$clock,
	$vapid['publicKey'],
	$vapid['privateKey'],
	'mailto:kamto@example.com',
	new FakeHttpClient([]),
);
$oversizedReminder = new Reminder(2, str_repeat('X', 5000), 2026, 7, ReminderKind::Due, 60000, '2026-07-15');
$oversizedResult = $oversizedSender->sendReminder($oversizedReminder);
Assert::same(0, $oversizedResult->delivered);
Assert::same(2, $oversizedResult->failed);
Assert::same([], $oversizedResult->expiredEndpoints);
Assert::count(1, $oversizedLogger->entries);
Assert::same(Tracy\ILogger::ERROR, $oversizedLogger->entries[0]['level']);

$repo = new PushSubscriptionRepository(TestDatabase::create());
$logger = new FakeLogger();

$repo->save(['endpoint' => 'https://push.example.com/ok-1', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$repo->save(['endpoint' => 'https://push.example.com/gone-404', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$repo->save(['endpoint' => 'https://push.example.com/gone-410', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$repo->save(['endpoint' => 'https://push.example.com/server-error', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$repo->save(['endpoint' => 'https://push.example.com/rate-limited', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$repo->save(['endpoint' => 'https://push.example.com/too-large', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$repo->save(['endpoint' => 'https://push.example.com/forbidden', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$repo->save(['endpoint' => 'https://push.example.com/redirect', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$repo->save(['endpoint' => 'https://push.example.com/bad-ec-point', 'p256dh' => invalidEcPointP256dh(), 'auth' => randomAuthSecret()]);
$repo->save(['endpoint' => 'https://push.example.com/too-short-key', 'p256dh' => 'not-a-valid-key', 'auth' => randomAuthSecret()]);
$repo->save(['endpoint' => 'https://push.example.com/whitespace-auth', 'p256dh' => validP256dh(), 'auth' => ' ']);
$repo->save(['endpoint' => 'http://push.example.com/insecure', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$repo->save(['endpoint' => 'https://push.example.com/network-error', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$repo->save(['endpoint' => 'https://push.example.com/ok-2', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);

$httpClient = new FakeHttpClient([
	201,
	404,
	410,
	new Response(500, [], 'Internal server error detail'),
	429,
	413,
	new Response(403, [], 'MismatchSenderId'),
	301,
	new FakeTransportException('Host "127.0.0.1" is blocked for "https://push.example.com/network-error"'),
	201,
]);
$sender = new WebPushSender(
	$repo,
	$logger,
	$clock,
	$vapid['publicKey'],
	$vapid['privateKey'],
	'mailto:kamto@example.com',
	$httpClient,
);

$result = $sender->sendReminder($dueReminder);

Assert::type(SendResult::class, $result);
Assert::same(2, $result->delivered);
Assert::same(12, $result->failed);
Assert::same(
	['https://push.example.com/gone-404', 'https://push.example.com/gone-410'],
	$result->expiredEndpoints,
);
Assert::false(in_array('https://push.example.com/rate-limited', $result->expiredEndpoints, true));
Assert::false(in_array('https://push.example.com/too-large', $result->expiredEndpoints, true));
Assert::false(in_array('https://push.example.com/forbidden', $result->expiredEndpoints, true));
Assert::false(in_array('https://push.example.com/redirect', $result->expiredEndpoints, true));
Assert::count(10, $httpClient->requests);

$errorEntries = array_values(array_filter(
	$logger->entries,
	static fn(array $entry): bool => $entry['level'] === Tracy\ILogger::ERROR,
));
Assert::count(4, $errorEntries);

$warningEntries = array_values(array_filter(
	$logger->entries,
	static fn(array $entry): bool => $entry['level'] === Tracy\ILogger::WARNING,
));
Assert::count(8, $warningEntries);

foreach ($logger->entries as $entry) {
	Assert::false(str_contains((string) $entry['value'], 'push.example.com/'));
}

$warningMessages = array_map(static fn(array $entry): string => (string) $entry['value'], $warningEntries);
Assert::true((bool) array_filter($warningMessages, static fn(string $m): bool => str_contains($m, 'HTTP 500') && str_contains($m, 'Internal server error detail')));
Assert::true((bool) array_filter($warningMessages, static fn(string $m): bool => str_contains($m, 'HTTP 403') && str_contains($m, 'MismatchSenderId')));
Assert::true((bool) array_filter($warningMessages, static fn(string $m): bool => str_contains($m, 'HTTP 301')));
$networkErrorMessage = current(array_filter($warningMessages, static fn(string $m): bool => str_contains($m, 'HTTP ?')));
Assert::truthy($networkErrorMessage);
Assert::false(str_contains($networkErrorMessage, 'https://push.example.com/network-error'));
Assert::true(str_contains($networkErrorMessage, 'is blocked for'));

$caseRepo = new PushSubscriptionRepository(TestDatabase::create());
$caseRepo->save(['endpoint' => 'https://PUSH.example.invalid/fcm/send/SECRETTOKEN4', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$caseLogger = new FakeLogger();
$caseSender = new WebPushSender(
	$caseRepo,
	$caseLogger,
	$clock,
	$vapid['publicKey'],
	$vapid['privateKey'],
	'mailto:kamto@example.com',
	new FakeHttpClient([
		new FakeTransportException('Host is blocked for "https://push.example.invalid/fcm/send/SECRETTOKEN4"'),
	]),
);
$caseSender->sendReminder($dueReminder);
Assert::count(1, $caseLogger->entries);
$caseMessage = (string) $caseLogger->entries[0]['value'];
Assert::false(str_contains($caseMessage, 'SECRETTOKEN4'));
Assert::false(str_contains(strtolower($caseMessage), '/fcm/send/'));

$tokenOnlyRepo = new PushSubscriptionRepository(TestDatabase::create());
$tokenOnlyRepo->save(['endpoint' => 'https://push.example.com/fcm/send/ANOTHERTOKEN9', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$tokenOnlyLogger = new FakeLogger();
$tokenOnlySender = new WebPushSender(
	$tokenOnlyRepo,
	$tokenOnlyLogger,
	$clock,
	$vapid['publicKey'],
	$vapid['privateKey'],
	'mailto:kamto@example.com',
	new FakeHttpClient([
		new Response(403, [], 'Registration token ANOTHERTOKEN9 is not registered'),
	]),
);
$tokenOnlySender->sendReminder($dueReminder);
Assert::count(1, $tokenOnlyLogger->entries);
Assert::false(str_contains((string) $tokenOnlyLogger->entries[0]['value'], 'ANOTHERTOKEN9'));

$firstRequest = $httpClient->requests[0];
Assert::same('aes128gcm', $firstRequest->getHeaderLine('Content-Encoding'));
Assert::false($firstRequest->hasHeader('Topic'));
Assert::same('86400', $firstRequest->getHeaderLine('TTL'));
$body = (string) $firstRequest->getBody();
Assert::false(str_contains($body, 'Internet'));
Assert::false(str_contains($body, '600'));

$slidingRepo = new PushSubscriptionRepository(TestDatabase::create());
$slidingRepo->save(['endpoint' => 'https://push.example.com/sliding', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$slidingClock = new FakeClock(new DateTimeImmutable('2026-01-28T00:00:00', new DateTimeZone('Europe/Prague')));
$slidingHttpClient = new FakeHttpClient([201]);
$slidingSender = new WebPushSender(
	$slidingRepo,
	new FakeLogger(),
	$slidingClock,
	$vapid['publicKey'],
	$vapid['privateKey'],
	'mailto:kamto@example.com',
	$slidingHttpClient,
);
$slidingReminder = new Reminder(3, 'Kdykoliv v měsíci', 2026, 1, ReminderKind::Sliding, 15000, '2026-01-31');
$slidingSender->sendReminder($slidingReminder);
$expectedTtl = (new DateTimeImmutable('2026-01-31 23:59:59', new DateTimeZone('Europe/Prague')))->getTimestamp()
	- (new DateTimeImmutable('2026-01-28T00:00:00', new DateTimeZone('Europe/Prague')))->getTimestamp();
Assert::same((string) $expectedTtl, $slidingHttpClient->requests[0]->getHeaderLine('TTL'));

$slidingFloorRepo = new PushSubscriptionRepository(TestDatabase::create());
$slidingFloorRepo->save(['endpoint' => 'https://push.example.com/sliding-floor', 'p256dh' => validP256dh(), 'auth' => randomAuthSecret()]);
$slidingFloorClock = new FakeClock(new DateTimeImmutable('2026-01-31T23:00:00', new DateTimeZone('Europe/Prague')));
$slidingFloorHttpClient = new FakeHttpClient([201]);
$slidingFloorSender = new WebPushSender(
	$slidingFloorRepo,
	new FakeLogger(),
	$slidingFloorClock,
	$vapid['publicKey'],
	$vapid['privateKey'],
	'mailto:kamto@example.com',
	$slidingFloorHttpClient,
);
$slidingFloorSender->sendReminder($slidingReminder);
Assert::same('86400', $slidingFloorHttpClient->requests[0]->getHeaderLine('TTL'));
