<?php

declare(strict_types=1);

namespace App\Model;

use App\Database\Db;

final class PushSubscriptionRepository
{
	public function __construct(
		private readonly Db $db,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function findAll(): array
	{
		return $this->db->fetchAll('SELECT * FROM push_subscription ORDER BY id');
	}

	/** @param array{endpoint: string, p256dh: string, auth: string} $data */
	public function save(array $data): void
	{
		$this->db->execute(
			'INSERT INTO push_subscription (endpoint, p256dh, auth, created_at)
				VALUES (?, ?, ?, ?)
				ON CONFLICT (endpoint) DO UPDATE SET p256dh = excluded.p256dh, auth = excluded.auth',
			[$data['endpoint'], $data['p256dh'], $data['auth'], date(DATE_ATOM)],
		);
	}

	public function deleteByEndpoint(string $endpoint): void
	{
		$this->db->execute('DELETE FROM push_subscription WHERE endpoint = ?', [$endpoint]);
	}

	public function exists(string $endpoint): bool
	{
		return $this->db->fetchField('SELECT 1 FROM push_subscription WHERE endpoint = ?', [$endpoint]) !== null;
	}

	public function count(): int
	{
		return (int) $this->db->fetchField('SELECT COUNT(*) FROM push_subscription');
	}

	public function deleteOldest(int $count): void
	{
		if ($count <= 0) {
			return;
		}

		$this->db->execute(
			'DELETE FROM push_subscription WHERE id IN (
				SELECT id FROM push_subscription ORDER BY id ASC LIMIT ?
			)',
			[$count],
		);
	}
}
