<?php

declare(strict_types=1);

namespace App\Notification;

use App\Model\NotificationLogRepository;
use App\Model\PushSubscriptionRepository;
use App\Support\Clock;
use Throwable;
use Tracy\ILogger;

final class NotificationDispatcher
{
	public function __construct(
		private readonly Clock $clock,
		private readonly NotificationPlanner $planner,
		private readonly NotificationSender $sender,
		private readonly NotificationLogRepository $log,
		private readonly PushSubscriptionRepository $subscriptions,
		private readonly ILogger $logger,
	) {
	}

	public function dispatch(): DispatchSummary
	{
		$plan = $this->planner->plan($this->clock->now());

		if ($plan->invalidDueDateServiceIds !== []) {
			$this->logger->log(
				sprintf(
					'Plánování upomínek přeskočilo služby s neparsovatelným datem splatnosti: #%s.',
					implode(', #', $plan->invalidDueDateServiceIds),
				),
				ILogger::ERROR,
			);
		}

		$sent = 0;
		$alreadySent = 0;
		$noSubscribers = 0;
		$notDelivered = 0;
		$failed = 0;
		$undeliveredSubscriptions = 0;

		foreach ($plan->reminders as $reminder) {
			try {
				if ($this->log->wasSent($reminder->serviceId, $reminder->periodYear, $reminder->periodMonth)) {
					$alreadySent++;

					continue;
				}

				$result = $this->sender->sendReminder($reminder);
				$undeliveredSubscriptions += $result->failed;

				foreach ($result->expiredEndpoints as $endpoint) {
					$this->subscriptions->deleteByEndpoint($endpoint);
				}

				if ($result->delivered > 0) {
					$this->log->markSent($reminder->serviceId, $reminder->periodYear, $reminder->periodMonth);
					$sent++;

					continue;
				}

				if ($result->failed === 0) {
					$noSubscribers++;

					continue;
				}

				$notDelivered++;
			} catch (Throwable $e) {
				$failed++;
				$this->logger->log(
					sprintf(
						'Zpracování upomínky pro službu #%d (%s), období %d/%d, selhalo: %s',
						$reminder->serviceId,
						$reminder->serviceName,
						$reminder->periodMonth,
						$reminder->periodYear,
						$e->getMessage(),
					),
					ILogger::ERROR,
				);
			}
		}

		return new DispatchSummary(
			count($plan->reminders),
			$sent,
			$alreadySent,
			$noSubscribers,
			$notDelivered,
			$failed,
			$undeliveredSubscriptions,
			count($plan->invalidDueDateServiceIds),
		);
	}
}
