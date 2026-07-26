<?php

declare(strict_types=1);

use App\Model\PushSubscriptionRepository;
use Tester\Assert;
use Tests\Helpers\TestDatabase;

require __DIR__ . '/../bootstrap.php';

$repo = new PushSubscriptionRepository(TestDatabase::create());

Assert::same([], $repo->findAll());

$repo->save([
	'endpoint' => 'https://push.example.com/abc',
	'p256dh' => 'key-1',
	'auth' => 'auth-1',
]);

$all = $repo->findAll();
Assert::count(1, $all);
Assert::same('https://push.example.com/abc', $all[0]['endpoint']);
Assert::same('key-1', $all[0]['p256dh']);
Assert::same('auth-1', $all[0]['auth']);
Assert::truthy($all[0]['created_at']);

$firstId = $all[0]['id'];
$firstCreatedAt = $all[0]['created_at'];

$repo->save([
	'endpoint' => 'https://push.example.com/abc',
	'p256dh' => 'key-2',
	'auth' => 'auth-2',
]);

$updated = $repo->findAll();
Assert::count(1, $updated);
Assert::same($firstId, $updated[0]['id']);
Assert::same($firstCreatedAt, $updated[0]['created_at']);
Assert::same('key-2', $updated[0]['p256dh']);
Assert::same('auth-2', $updated[0]['auth']);

$repo->save([
	'endpoint' => 'https://push.example.com/xyz',
	'p256dh' => 'key-3',
	'auth' => 'auth-3',
]);
Assert::count(2, $repo->findAll());

$repo->deleteByEndpoint('https://push.example.com/abc');
$remaining = $repo->findAll();
Assert::count(1, $remaining);
Assert::same('https://push.example.com/xyz', $remaining[0]['endpoint']);

$repo->deleteByEndpoint('https://push.example.com/does-not-exist');
Assert::count(1, $repo->findAll());

Assert::true($repo->exists('https://push.example.com/xyz'));
Assert::false($repo->exists('https://push.example.com/does-not-exist'));
Assert::same(1, $repo->count());

$freshRepo = new PushSubscriptionRepository(TestDatabase::create());
Assert::same(0, $freshRepo->count());

$freshRepo->save(['endpoint' => 'https://push.example.com/1', 'p256dh' => 'key-1', 'auth' => 'auth-1']);
$freshRepo->save(['endpoint' => 'https://push.example.com/2', 'p256dh' => 'key-2', 'auth' => 'auth-2']);
$freshRepo->save(['endpoint' => 'https://push.example.com/3', 'p256dh' => 'key-3', 'auth' => 'auth-3']);
$freshRepo->save(['endpoint' => 'https://push.example.com/4', 'p256dh' => 'key-4', 'auth' => 'auth-4']);
Assert::same(4, $freshRepo->count());

$freshRepo->deleteOldest(0);
Assert::same(4, $freshRepo->count(), 'deleteOldest(0) je no-op');

$freshRepo->deleteOldest(-1);
Assert::same(4, $freshRepo->count(), 'záporné n je no-op, ne chyba');

$freshRepo->deleteOldest(2);
Assert::same(2, $freshRepo->count());
Assert::false($freshRepo->exists('https://push.example.com/1'), 'nejstarší (nejnižší id) je pryč');
Assert::false($freshRepo->exists('https://push.example.com/2'), 'druhý nejstarší je pryč');
Assert::true($freshRepo->exists('https://push.example.com/3'), 'novější zůstávají');
Assert::true($freshRepo->exists('https://push.example.com/4'), 'nejnovější zůstává');

$freshRepo->deleteOldest(10);
Assert::same(0, $freshRepo->count(), 'požadavek na víc řádků, než tabulka má, smaže vše bez chyby');
