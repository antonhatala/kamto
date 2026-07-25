<?php

declare(strict_types=1);

namespace Tests\Helpers;

use App\Notification\NotificationSender;
use App\Notification\Reminder;
use App\Notification\SendResult;
use RuntimeException;
use Throwable;

final class FakeSender implements NotificationSender
{
	private int $index = 0;

	/** @var list<Reminder> */
	public array $calls = [];

	/** @param list<SendResult|Throwable> $results */
	public function __construct(
		private readonly array $results,
	) {
	}

	public function sendReminder(Reminder $reminder): SendResult
	{
		$this->calls[] = $reminder;

		if (!array_key_exists($this->index, $this->results)) {
			throw new RuntimeException('FakeSender: no result configured for call #' . $this->index);
		}

		$result = $this->results[$this->index++];

		if ($result instanceof Throwable) {
			throw $result;
		}

		return $result;
	}
}
