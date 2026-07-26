<?php

declare(strict_types=1);

use App\Model\PushSubscriptionRepository;
use App\Notification\PushSubscriptionRegistrar;
use App\Presenters\PushSubscriptionPresenter;
use Base64Url\Base64Url;
use Nette\Application\AbortException;
use Nette\Application\BadRequestException;
use Nette\Http\IResponse;
use Nette\Http\Request;
use Nette\Http\Response;
use Nette\Http\UrlScript;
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

/**
 * @param array<string, string> $post
 * @return array{PushSubscriptionPresenter, PushSubscriptionRepository}
 */
function createPresenter(array $post): array
{
	$repository = new PushSubscriptionRepository(TestDatabase::create());
	$registrar = new PushSubscriptionRegistrar($repository);

	$presenter = new PushSubscriptionPresenter($registrar);
	$presenter->injectPrimary(
		new Request(new UrlScript('https://kamto.test/'), post: $post, method: 'POST'),
		new Response(),
	);

	return [$presenter, $repository];
}

[$presenter, $repository] = createPresenter([
	'p256dh' => validP256dh(),
	'auth' => validAuth(),
]);

Assert::exception(
	static fn() => $presenter->handleSubscribe(),
	BadRequestException::class,
	null,
	IResponse::S400_BadRequest,
);
Assert::same([], $repository->findAll(), 'chybějící endpoint se nesmí uložit');

[$presenter, $repository] = createPresenter([
	'endpoint' => 'https://evil.example.com/collect',
	'p256dh' => validP256dh(),
	'auth' => validAuth(),
]);

Assert::exception(
	static fn() => $presenter->handleSubscribe(),
	BadRequestException::class,
	null,
	IResponse::S400_BadRequest,
);
Assert::same([], $repository->findAll(), 'endpoint mimo allowlist hostů se nesmí uložit');

[$presenter, $repository] = createPresenter([
	'endpoint' => 'https://fcm.googleapis.com/fcm/send/a',
	'p256dh' => 'not-a-valid-key',
	'auth' => validAuth(),
]);

Assert::exception(
	static fn() => $presenter->handleSubscribe(),
	BadRequestException::class,
	null,
	IResponse::S400_BadRequest,
);
Assert::same([], $repository->findAll(), 'neplatný klíč se nesmí uložit');

[$presenter, $repository] = createPresenter([
	'endpoint' => 'https://fcm.googleapis.com/fcm/send/a',
	'p256dh' => validP256dh(),
	'auth' => validAuth(),
]);

Assert::exception(
	static fn() => $presenter->handleSubscribe(),
	AbortException::class,
);
Assert::count(1, $repository->findAll(), 'platný odběr se uloží a odpověď se ukončí bez renderu');
Assert::same(IResponse::S204_NoContent, $presenter->getHttpResponse()->getCode());

[$presenter, $repository] = createPresenter([
	'endpoint' => 'https://fcm.googleapis.com/fcm/send/existing',
]);
$repository->save(['endpoint' => 'https://fcm.googleapis.com/fcm/send/existing', 'p256dh' => validP256dh(), 'auth' => validAuth()]);

Assert::exception(
	static fn() => $presenter->handleUnsubscribe(),
	AbortException::class,
);
Assert::same([], $repository->findAll());

[$presenter, $repository] = createPresenter([
	'endpoint' => 'https://fcm.googleapis.com/fcm/send/does-not-exist',
]);

Assert::exception(
	static fn() => $presenter->handleUnsubscribe(),
	AbortException::class,
);
Assert::same(IResponse::S204_NoContent, $presenter->getHttpResponse()->getCode(), 'unsubscribe neexistujícího odběru je no-op, ne chyba');

[$presenter] = createPresenter([]);

Assert::exception(
	static fn() => $presenter->handleUnsubscribe(),
	BadRequestException::class,
	null,
	IResponse::S400_BadRequest,
);
