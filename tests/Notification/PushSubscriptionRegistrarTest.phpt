<?php

declare(strict_types=1);

use App\Model\PushSubscriptionRepository;
use App\Notification\PushSubscriptionRegistrar;
use Base64Url\Base64Url;
use Tester\Assert;
use Tests\Helpers\TestDatabase;

require __DIR__ . '/../bootstrap.php';

function validP256dh(): string
{
	return Base64Url::encode("\x04" . random_bytes(64));
}

function validAuth(): string
{
	return Base64Url::encode(random_bytes(16));
}

$repo = new PushSubscriptionRepository(TestDatabase::create());
$registrar = new PushSubscriptionRegistrar($repo);

Assert::false($registrar->subscribe('http://fcm.googleapis.com/fcm/send/a', validP256dh(), validAuth()));
Assert::false($registrar->subscribe('https://evil.example.com/collect', validP256dh(), validAuth()));
Assert::false($registrar->subscribe('https://fcm.googleapis.com/fcm/send/a', 'not-a-valid-key', validAuth()));
Assert::false($registrar->subscribe('https://fcm.googleapis.com/fcm/send/a', validP256dh(), 'not-a-valid-key'));
Assert::same([], $repo->findAll());

Assert::true($registrar->subscribe('https://fcm.googleapis.com/fcm/send/a', validP256dh(), validAuth()));
Assert::count(1, $repo->findAll());

$rotatedP256dh = validP256dh();
$rotatedAuth = validAuth();
Assert::true($registrar->subscribe('https://fcm.googleapis.com/fcm/send/a', $rotatedP256dh, $rotatedAuth));
$all = $repo->findAll();
Assert::count(1, $all, 'opakovaný subscribe stejného endpointu je idempotentní, jen otočí klíče');
Assert::same($rotatedP256dh, $all[0]['p256dh']);
Assert::same($rotatedAuth, $all[0]['auth']);

for ($i = 2; $i <= PushSubscriptionRegistrar::MaxSubscriptions; $i++) {
	Assert::true($registrar->subscribe("https://fcm.googleapis.com/fcm/send/{$i}", validP256dh(), validAuth()));
}
Assert::same(PushSubscriptionRegistrar::MaxSubscriptions, $repo->count());

Assert::true($registrar->subscribe('https://fcm.googleapis.com/fcm/send/overflow', validP256dh(), validAuth()));
Assert::same(
	PushSubscriptionRegistrar::MaxSubscriptions,
	$repo->count(),
	'strop odběrů se nesmí překročit, nejstarší odběr se uklidí',
);
Assert::false($repo->exists('https://fcm.googleapis.com/fcm/send/a'), 'nejstarší odběr byl uklizen');
Assert::true($repo->exists('https://fcm.googleapis.com/fcm/send/overflow'), 'nově přidaný odběr zůstává');

$registrar->unsubscribe('https://fcm.googleapis.com/fcm/send/overflow');
Assert::false($repo->exists('https://fcm.googleapis.com/fcm/send/overflow'));
Assert::same(PushSubscriptionRegistrar::MaxSubscriptions - 1, $repo->count());

$registrar->unsubscribe('https://fcm.googleapis.com/fcm/send/does-not-exist');
Assert::same(PushSubscriptionRegistrar::MaxSubscriptions - 1, $repo->count(), 'unsubscribe neexistujícího odběru je no-op');
