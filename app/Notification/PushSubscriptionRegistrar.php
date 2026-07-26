<?php

declare(strict_types=1);

namespace App\Notification;

use App\Model\PushSubscriptionRepository;

final class PushSubscriptionRegistrar
{
	public const int MaxSubscriptions = 10;

	public function __construct(
		private readonly PushSubscriptionRepository $subscriptions,
	) {
	}

	public function subscribe(string $endpoint, string $p256dh, string $auth): bool
	{
		if (
			!PushSubscriptionValidator::isValidEndpoint($endpoint)
			|| !PushSubscriptionValidator::isValidKeyPair($p256dh, $auth)
		) {
			return false;
		}

		$isNew = !$this->subscriptions->exists($endpoint);

		$this->subscriptions->save([
			'endpoint' => $endpoint,
			'p256dh' => $p256dh,
			'auth' => $auth,
		]);

		if ($isNew) {
			$overflow = $this->subscriptions->count() - self::MaxSubscriptions;
			if ($overflow > 0) {
				$this->subscriptions->deleteOldest($overflow);
			}
		}

		return true;
	}

	public function unsubscribe(string $endpoint): void
	{
		$this->subscriptions->deleteByEndpoint($endpoint);
	}
}
