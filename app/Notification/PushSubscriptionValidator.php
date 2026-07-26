<?php

declare(strict_types=1);

namespace App\Notification;

use Base64Url\Base64Url;
use InvalidArgumentException;

final class PushSubscriptionValidator
{
	private const int P256dhLength = 65;
	private const int AuthSecretLength = 16;
	private const string UncompressedEcPointPrefix = "\x04";

	private const int MaxEndpointLength = 2048;
	private const int AllowedPort = 443;
	private const string KeyAlphabetPattern = '#^[A-Za-z0-9_-]+={0,2}\z#';

	/** @var list<string> */
	private const array AllowedHosts = [
		'fcm.googleapis.com',
		'updates.push.services.mozilla.com',
	];

	/** @var list<string> */
	private const array AllowedHostSuffixes = [
		'.push.apple.com',
		'.notify.windows.com',
	];

	public static function isValidEndpoint(string $endpoint): bool
	{
		if ($endpoint === '' || strlen($endpoint) > self::MaxEndpointLength) {
			return false;
		}

		if (preg_match('/[\x00-\x1f\x7f]/', $endpoint) === 1) {
			return false;
		}

		$parts = parse_url($endpoint);
		if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https') {
			return false;
		}

		if (isset($parts['user']) || isset($parts['pass'])) {
			return false;
		}

		if (isset($parts['port']) && $parts['port'] !== self::AllowedPort) {
			return false;
		}

		$host = $parts['host'] ?? null;
		if (!is_string($host) || $host === '') {
			return false;
		}

		$host = strtolower($host);

		if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
			return false;
		}

		if (in_array($host, self::AllowedHosts, true)) {
			return true;
		}

		foreach (self::AllowedHostSuffixes as $suffix) {
			if (str_ends_with($host, $suffix) && strlen($host) > strlen($suffix)) {
				return true;
			}
		}

		return false;
	}

	public static function isValidKeyPair(string $p256dh, string $auth): bool
	{
		$decodedP256dh = self::decode($p256dh, self::P256dhLength);

		return $decodedP256dh !== null
			&& $decodedP256dh[0] === self::UncompressedEcPointPrefix
			&& self::decode($auth, self::AuthSecretLength) !== null;
	}

	private static function decode(string $value, int $expectedBytes): ?string
	{
		if (preg_match(self::KeyAlphabetPattern, $value) !== 1) {
			return null;
		}

		try {
			$decoded = Base64Url::decode($value);
		} catch (InvalidArgumentException) {
			return null;
		}

		return strlen($decoded) === $expectedBytes ? $decoded : null;
	}
}
