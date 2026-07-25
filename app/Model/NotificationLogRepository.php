<?php

declare(strict_types=1);

namespace App\Model;

use App\Database\Db;
use App\Support\Clock;

final class NotificationLogRepository
{
	public function __construct(
		private readonly Db $db,
		private readonly Clock $clock,
	) {
	}

	public function wasSent(int $serviceId, int $year, int $month): bool
	{
		return $this->db->fetch(
			'SELECT id FROM notification_log WHERE service_id = ? AND period_year = ? AND period_month = ?',
			[$serviceId, $year, $month],
		) !== null;
	}

	public function markSent(int $serviceId, int $year, int $month): bool
	{
		$affected = $this->db->execute(
			'INSERT INTO notification_log (service_id, period_year, period_month, sent_at)
				VALUES (?, ?, ?, ?)
				ON CONFLICT (service_id, period_year, period_month) DO NOTHING',
			[$serviceId, $year, $month, $this->clock->now()->format(DATE_ATOM)],
		);

		return $affected > 0;
	}
}
