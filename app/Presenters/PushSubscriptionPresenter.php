<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Notification\PushSubscriptionRegistrar;
use Nette\Application\Attributes\Requires;
use Nette\Http\IResponse;

final class PushSubscriptionPresenter extends SecuredPresenter
{
	public function __construct(
		private readonly PushSubscriptionRegistrar $registrar,
	) {
	}

	public function renderDefault(): void
	{
		$this->error('Nenalezeno.');
	}

	#[Requires(methods: 'POST', sameOrigin: true)]
	public function handleSubscribe(): void
	{
		$endpoint = $this->postField('endpoint');
		$p256dh = $this->postField('p256dh');
		$auth = $this->postField('auth');

		if ($endpoint === null || $p256dh === null || $auth === null) {
			$this->error('Neplatný požadavek.', IResponse::S400_BadRequest);
		}

		if (!$this->registrar->subscribe($endpoint, $p256dh, $auth)) {
			$this->error('Neplatný odběr.', IResponse::S400_BadRequest);
		}

		$this->respondNoContent();
	}

	#[Requires(methods: 'POST', sameOrigin: true)]
	public function handleUnsubscribe(): void
	{
		$endpoint = $this->postField('endpoint');
		if ($endpoint === null) {
			$this->error('Neplatný požadavek.', IResponse::S400_BadRequest);
		}

		$this->registrar->unsubscribe($endpoint);
		$this->respondNoContent();
	}

	public function detectedCsrf(): never
	{
		$this->error('Neplatný požadavek.', IResponse::S403_Forbidden);
	}

	protected function rejectUnauthenticated(): never
	{
		$this->error('Neautorizováno.', IResponse::S401_Unauthorized);
	}

	private function postField(string $key): ?string
	{
		$value = $this->getHttpRequest()->getPost($key);

		return is_string($value) && $value !== '' ? $value : null;
	}

	private function respondNoContent(): void
	{
		$this->getHttpResponse()->setCode(IResponse::S204_NoContent);
		$this->terminate();
	}
}
