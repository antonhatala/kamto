<?php

declare(strict_types=1);

use App\Notification\PushSubscriptionValidator;
use Base64Url\Base64Url;
use Tester\Assert;

require __DIR__ . '/../bootstrap.php';

function validP256dh(): string
{
	return Base64Url::encode("\x04" . random_bytes(64));
}

function validAuth(): string
{
	return Base64Url::encode(random_bytes(16));
}

Assert::true(PushSubscriptionValidator::isValidEndpoint('https://fcm.googleapis.com/fcm/send/abc'));
Assert::true(PushSubscriptionValidator::isValidEndpoint('https://updates.push.services.mozilla.com/wpush/v2/xyz'));
Assert::true(PushSubscriptionValidator::isValidEndpoint('https://web.push.apple.com/QQ'));
Assert::true(PushSubscriptionValidator::isValidEndpoint('https://wns2-abc123.notify.windows.com/w/'));
Assert::true(PushSubscriptionValidator::isValidEndpoint('https://FCM.GOOGLEAPIS.COM/fcm/send/abc'));
Assert::true(PushSubscriptionValidator::isValidEndpoint('https://fcm.googleapis.com:443/fcm/send/abc'), 'explicitní standardní port 443 je v pořádku');

Assert::false(PushSubscriptionValidator::isValidEndpoint(''));
Assert::false(PushSubscriptionValidator::isValidEndpoint('http://fcm.googleapis.com/fcm/send/abc'));
Assert::false(PushSubscriptionValidator::isValidEndpoint('ftp://fcm.googleapis.com/fcm/send/abc'));
Assert::false(PushSubscriptionValidator::isValidEndpoint('https://evil.example.com/collect'));
Assert::false(PushSubscriptionValidator::isValidEndpoint('https://push.apple.com/QQ'));
Assert::false(PushSubscriptionValidator::isValidEndpoint('https://notify.windows.com/w/'));
Assert::false(PushSubscriptionValidator::isValidEndpoint('https://fcm.googleapis.com.evil.com/fcm/send/abc'));
Assert::false(PushSubscriptionValidator::isValidEndpoint('https://fcm.googleapis.com@evil.com/fcm/send/abc'));
Assert::false(PushSubscriptionValidator::isValidEndpoint('not-a-url'));
Assert::false(PushSubscriptionValidator::isValidEndpoint('https:///fcm/send/abc'));

Assert::false(PushSubscriptionValidator::isValidEndpoint('https://192.168.1.10/fcm/send/abc'));
Assert::false(PushSubscriptionValidator::isValidEndpoint('https://8.8.8.8/fcm/send/abc'));
Assert::false(PushSubscriptionValidator::isValidEndpoint('https://[::1]/fcm/send/abc'));
Assert::false(PushSubscriptionValidator::isValidEndpoint('https://169.254.169.254/latest/meta-data'));

Assert::false(PushSubscriptionValidator::isValidEndpoint('https://fcm.googleapis.com/' . str_repeat('a', 2048)));
Assert::true(PushSubscriptionValidator::isValidEndpoint('https://fcm.googleapis.com/' . str_repeat('a', 2048 - strlen('https://fcm.googleapis.com/'))));

Assert::false(PushSubscriptionValidator::isValidEndpoint("https://fcm.googleapis.com/fcm/send/a\nb"), 'LF v endpointu se odmítá');
Assert::false(PushSubscriptionValidator::isValidEndpoint("https://fcm.googleapis.com/fcm/send/a\rb"), 'CR v endpointu se odmítá');
Assert::false(PushSubscriptionValidator::isValidEndpoint("https://fcm.googleapis.com/fcm/send/a\tb"), 'tab v endpointu se odmítá');
Assert::false(PushSubscriptionValidator::isValidEndpoint("https://fcm.googleapis.com/fcm/send/a\0b"), 'null byte v endpointu se odmítá');

Assert::false(PushSubscriptionValidator::isValidEndpoint('https://user:pass@fcm.googleapis.com/fcm/send/abc'), 'userinfo v URL se odmítá');
Assert::false(PushSubscriptionValidator::isValidEndpoint('https://user@fcm.googleapis.com/fcm/send/abc'), 'jen username v URL se odmítá');
Assert::false(PushSubscriptionValidator::isValidEndpoint('https://fcm.googleapis.com:22/fcm/send/abc'), 'jiný port než 443 se odmítá');
Assert::false(PushSubscriptionValidator::isValidEndpoint('https://fcm.googleapis.com:8443/fcm/send/abc'));

Assert::true(PushSubscriptionValidator::isValidKeyPair(validP256dh(), validAuth()));

Assert::false(PushSubscriptionValidator::isValidKeyPair(Base64Url::encode("\x04" . random_bytes(63)), validAuth()), 'p256dh o 64 B místo 65 B');
Assert::false(PushSubscriptionValidator::isValidKeyPair(validP256dh(), Base64Url::encode(random_bytes(15))), 'auth o 15 B místo 16 B');
Assert::false(PushSubscriptionValidator::isValidKeyPair('', validAuth()));
Assert::false(PushSubscriptionValidator::isValidKeyPair(validP256dh(), ' '));
Assert::false(PushSubscriptionValidator::isValidKeyPair('not valid base64url!!', validAuth()));

Assert::false(
	PushSubscriptionValidator::isValidKeyPair(Base64Url::encode("\x00" . random_bytes(64)), validAuth()),
	'p256dh správné délky, ale bez prefixu 0x04 (RFC 8291 nekomprimovaný bod), je neplatný',
);
Assert::false(
	PushSubscriptionValidator::isValidKeyPair(Base64Url::encode("\x02" . random_bytes(64)), validAuth()),
	'prefix 0x02 (komprimovaný bod) se také odmítá — podporujeme jen nekomprimovaný formát',
);

$stdBase64P256dh = '+' . substr(validP256dh(), 1);
Assert::false(
	PushSubscriptionValidator::isValidKeyPair($stdBase64P256dh, validAuth()),
	'standardní base64 "+" se neváže na base64url abecedu, i kdyby dekódovaná délka seděla',
);
$slashP256dh = substr(validP256dh(), 0, -1) . '/';
Assert::false(
	PushSubscriptionValidator::isValidKeyPair($slashP256dh, validAuth()),
	'standardní base64 "/" se neváže na base64url abecedu',
);

$paddedP256dh = Base64Url::encode("\x04" . random_bytes(64), usePadding: true);
$paddedAuth = Base64Url::encode(random_bytes(16), usePadding: true);
Assert::true(
	PushSubscriptionValidator::isValidKeyPair($paddedP256dh, $paddedAuth),
	'padding "=" (1-2 znaky) musí projít — reálný ruční base64url převod v JS (btoa+replace) padding nechává, jinak by žádný subscribe nikdy neprošel',
);
Assert::true(str_ends_with($paddedP256dh, '='), 'sanity: p256dh (65 B) se skutečně paddne na jedno "="');
Assert::true(str_ends_with($paddedAuth, '=='), 'sanity: auth (16 B) se skutečně paddne na dvě "=="');

Assert::false(
	PushSubscriptionValidator::isValidKeyPair(validP256dh(), validAuth() . '==='),
	'tři a více "=" jsou nesmyslný padding, ne legitimní 1-2 znaky',
);

Assert::false(PushSubscriptionValidator::isValidKeyPair(validP256dh(), Base64Url::encode(random_bytes(16)) . ' '), 'mezera na konci klíče se odmítá');
Assert::false(PushSubscriptionValidator::isValidKeyPair(validP256dh(), Base64Url::encode(random_bytes(16)) . "\n"), 'koncový newline se odmítá (past: PCRE "$" matchuje i před koncovým "\n", proto "\\z")');
Assert::false(PushSubscriptionValidator::isValidKeyPair(validP256dh(), "\n" . Base64Url::encode(random_bytes(16))), 'úvodní newline se odmítá');
