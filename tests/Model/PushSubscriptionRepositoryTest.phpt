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
