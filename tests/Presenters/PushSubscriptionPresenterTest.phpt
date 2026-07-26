<?php

declare(strict_types=1);

use App\Model\PushSubscriptionRepository;
use App\Notification\PushSubscriptionRegistrar;
use App\Presenters\PushSubscriptionPresenter;
use App\Presenters\SecuredPresenter;
use Nette\Application\Attributes\Requires;
use Nette\Application\BadRequestException;
use Nette\Http\IResponse;
use Nette\Http\Request;
use Nette\Http\Response;
use Nette\Http\UrlScript;
use Tester\Assert;
use Tests\Helpers\TestDatabase;

require __DIR__ . '/../bootstrap.php';

$reflection = new ReflectionClass(PushSubscriptionPresenter::class);

Assert::true(
	$reflection->isSubclassOf(SecuredPresenter::class),
	'endpointy musí ležet za login guardem (SecuredPresenter::startup() ověří přihlášení dřív, než se signál vykoná)',
);

foreach (['handleSubscribe', 'handleUnsubscribe'] as $signal) {
	$method = $reflection->getMethod($signal);
	$attributes = $method->getAttributes(Requires::class);

	Assert::count(1, $attributes, "{$signal} musí nést #[Requires(methods: 'POST', sameOrigin: true)]");

	/** @var Requires $requires */
	$requires = $attributes[0]->newInstance();
	Assert::same(['POST'], $requires->methods, "{$signal} smí přijímat jen POST");
	Assert::true($requires->sameOrigin, "{$signal} musí mít explicitní sameOrigin: true (i když je to pro handle* metody Nette default)");
}

Assert::true($reflection->hasMethod('renderDefault'), 'bez renderDefault() spadne request bez signálu na chybějící šabloně');

foreach (['rejectUnauthenticated', 'detectedCsrf'] as $overriddenMethod) {
	Assert::same(
		PushSubscriptionPresenter::class,
		$reflection->getMethod($overriddenMethod)->getDeclaringClass()->getName(),
		"{$overriddenMethod} musí být přepsaná přímo v PushSubscriptionPresenter — hasMethod() by zůstalo zelené i po smazání zděděné verze z SecuredPresenter/Nette\\Presenter",
	);
}

function newPresenter(): PushSubscriptionPresenter
{
	$registrar = new PushSubscriptionRegistrar(new PushSubscriptionRepository(TestDatabase::create()));
	$presenter = new PushSubscriptionPresenter($registrar);
	$presenter->injectPrimary(
		new Request(new UrlScript('https://kamto.test/')),
		new Response(),
	);

	return $presenter;
}

Assert::exception(
	static fn() => newPresenter()->detectedCsrf(),
	BadRequestException::class,
	null,
	IResponse::S403_Forbidden,
);
