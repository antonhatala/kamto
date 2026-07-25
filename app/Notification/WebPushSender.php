<?php

declare(strict_types=1);

namespace App\Notification;

use App\Model\PushSubscriptionRepository;
use App\Support\Clock;
use App\Support\DueDateCalculator;
use Base64Url\Base64Url;
use ErrorException;
use InvalidArgumentException;
use Minishlink\WebPush\Encryption;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\VAPID;
use Minishlink\WebPush\WebPush;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Client\ClientInterface;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Psr18Client;
use Throwable;
use Tracy\ILogger;

final class WebPushSender implements NotificationSender
{
	private const int OneDaySeconds = 86400;
	private const int LogExcerptLength = 200;
	private const int P256dhLength = 65;
	private const int AuthSecretLength = 16;

	/** @var array{max_redirects: int, timeout: int, max_duration: int} */
	private const array HttpClientOptions = [
		'max_redirects' => 0,
		'timeout' => 10,
		'max_duration' => 15,
	];

	private ?WebPush $webPush = null;

	public function __construct(
		private readonly PushSubscriptionRepository $subscriptions,
		private readonly ILogger $logger,
		private readonly Clock $clock,
		private readonly string $vapidPublicKey,
		private readonly string $vapidPrivateKey,
		private readonly string $vapidSubject,
		private readonly ?ClientInterface $httpClient = null,
	) {
	}

	public function sendReminder(Reminder $reminder): SendResult
	{
		$rows = $this->subscriptions->findAll();
		if ($rows === []) {
			return SendResult::nothingToSend();
		}

		$webPush = $this->createWebPush();

		try {
			$payload = NotificationMessage::fromReminder($reminder)->toPayload();
			$ttl = $this->ttlSeconds($reminder);
		} catch (Throwable $e) {
			$this->logger->log(
				sprintf(
					'Notifikaci pro službu #%d (%s) se nepodařilo sestavit: %s',
					$reminder->serviceId,
					$reminder->serviceName,
					$e->getMessage(),
				),
				ILogger::ERROR,
			);

			return SendResult::attemptFailed(count($rows));
		}

		if (strlen($payload) > Encryption::MAX_PAYLOAD_LENGTH) {
			$this->logger->log(
				sprintf(
					'Notifikace pro službu #%d (%s) přesahuje limit payloadu (%d > %d B), neodesláno.',
					$reminder->serviceId,
					$reminder->serviceName,
					strlen($payload),
					Encryption::MAX_PAYLOAD_LENGTH,
				),
				ILogger::ERROR,
			);

			return SendResult::attemptFailed(count($rows));
		}

		$delivered = 0;
		$failed = 0;
		$expiredEndpoints = [];

		foreach ($rows as $row) {
			$endpoint = (string) $row['endpoint'];
			$p256dh = (string) $row['p256dh'];
			$auth = (string) $row['auth'];
			$label = self::describeSubscription($row);

			if (
				!str_starts_with($endpoint, 'https://')
				|| !self::hasDecodedLength($p256dh, self::P256dhLength)
				|| !self::hasDecodedLength($auth, self::AuthSecretLength)
			) {
				$failed++;
				$this->logger->log(
					sprintf('Odběr %s má neplatný endpoint nebo šifrovací klíč, přeskočeno.', $label),
					ILogger::ERROR,
				);

				continue;
			}

			try {
				$subscription = Subscription::create([
					'endpoint' => $endpoint,
					'keys' => [
						'p256dh' => $p256dh,
						'auth' => $auth,
					],
					'contentEncoding' => 'aes128gcm',
				]);
				$report = $webPush->sendOneNotification($subscription, $payload, ['TTL' => $ttl]);
			} catch (Throwable $e) {
				$failed++;
				$this->logger->log(
					sprintf(
						'Odeslání push notifikace na %s selhalo: %s',
						$label,
						self::redactEndpoint($e->getMessage(), $endpoint, $label),
					),
					ILogger::ERROR,
				);

				continue;
			}

			$statusCode = $report->getResponse()?->getStatusCode();
			$isDelivered = $report->isSuccess() && $statusCode !== null && $statusCode < 300;

			if ($isDelivered) {
				$delivered++;

				continue;
			}

			$failed++;
			if ($report->isSubscriptionExpired()) {
				$expiredEndpoints[] = $endpoint;
			}

			$this->logger->log(
				sprintf(
					'Push notifikace na %s odmítnuta (HTTP %s): %s',
					$label,
					$statusCode !== null ? (string) $statusCode : '?',
					self::redactEndpoint(self::describeRejection($report->getReason(), $report->getResponseContent()), $endpoint, $label),
				),
				ILogger::WARNING,
			);
		}

		return new SendResult($delivered, $failed, $expiredEndpoints);
	}

	private static function describeRejection(string $reason, ?string $responseBody): string
	{
		if ($responseBody === null || $responseBody === '') {
			return $reason;
		}

		return sprintf('%s — %s', $reason, substr($responseBody, 0, self::LogExcerptLength));
	}

	private static function redactEndpoint(string $message, string $endpoint, string $label): string
	{
		if ($endpoint === '') {
			return $message;
		}

		$path = parse_url($endpoint, PHP_URL_PATH);
		$token = is_string($path) ? basename($path) : '';
		$needles = $token === '' ? [$endpoint] : [$endpoint, $token];

		return str_ireplace($needles, $label, $message);
	}

	private static function hasDecodedLength(string $value, int $expectedBytes): bool
	{
		try {
			return strlen(Base64Url::decode($value)) === $expectedBytes;
		} catch (InvalidArgumentException) {
			return false;
		}
	}

	private function ttlSeconds(Reminder $reminder): int
	{
		if ($reminder->kind === ReminderKind::Due) {
			return self::OneDaySeconds;
		}

		$due = DueDateCalculator::parse($reminder->dueDate)->setTime(23, 59, 59);
		$remaining = $due->getTimestamp() - $this->clock->now()->getTimestamp();

		return max(self::OneDaySeconds, $remaining);
	}

	/** @param array<string, mixed> $row */
	private static function describeSubscription(array $row): string
	{
		$host = parse_url((string) $row['endpoint'], PHP_URL_HOST);

		return sprintf('#%d (%s)', (int) ($row['id'] ?? 0), is_string($host) ? $host : '?');
	}

	private function createWebPush(): WebPush
	{
		if ($this->webPush !== null) {
			return $this->webPush;
		}

		$publicKey = trim($this->vapidPublicKey);
		$privateKey = trim($this->vapidPrivateKey);
		$subject = trim($this->vapidSubject);

		if ($publicKey === '' || $privateKey === '' || $subject === '') {
			throw new VapidNotConfiguredException(
				'VAPID klíče nejsou nakonfigurované (VAPID_PUBLIC_KEY/VAPID_PRIVATE_KEY/VAPID_SUBJECT) — push notifikaci nelze odeslat.',
			);
		}

		if (!str_starts_with($subject, 'mailto:') && !str_starts_with($subject, 'https:')) {
			throw new VapidNotConfiguredException(
				'VAPID_SUBJECT musí být "mailto:" adresa nebo "https:" URL (RFC 8292) — push služby by jinak notifikace odmítaly.',
			);
		}

		$vapidAuth = ['subject' => $subject, 'publicKey' => $publicKey, 'privateKey' => $privateKey];

		try {
			VAPID::validate($vapidAuth);
		} catch (ErrorException $e) {
			throw new VapidNotConfiguredException(
				'VAPID klíče nejsou platné: ' . $e->getMessage(),
				previous: $e,
			);
		}

		$psr17Factory = new Psr17Factory();

		$this->webPush = new WebPush(
			auth: ['VAPID' => $vapidAuth],
			client: $this->httpClient ?? new Psr18Client(
				(new NoPrivateNetworkHttpClient(HttpClient::create(self::HttpClientOptions)))
					->withOptions(self::HttpClientOptions),
				$psr17Factory,
				$psr17Factory,
			),
			requestFactory: $psr17Factory,
			streamFactory: $psr17Factory,
		);

		return $this->webPush;
	}
}
