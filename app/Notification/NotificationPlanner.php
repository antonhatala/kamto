<?php

declare(strict_types=1);

namespace App\Notification;

use App\Model\PaymentRepository;
use App\Model\ServiceRepository;
use App\Support\DueDateCalculator;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final class NotificationPlanner
{
	private const int SlidingLeadDays = 3;

	public function __construct(
		private readonly ServiceRepository $serviceRepository,
		private readonly PaymentRepository $paymentRepository,
	) {
	}

	public function plan(DateTimeImmutable $today): PlanResult
	{
		$today = $today->setTimezone(new DateTimeZone('Europe/Prague'));
		$todayDate = $today->format('Y-m-d');
		$year = (int) $today->format('Y');
		$month = (int) $today->format('n');

		/** @var array<int, array<string, mixed>> $paymentsByServiceId */
		$paymentsByServiceId = [];
		foreach ($this->paymentRepository->findByPeriod($year, $month) as $payment) {
			$paymentsByServiceId[(int) $payment['service_id']] = $payment;
		}

		$reminders = [];
		$invalidDueDateServiceIds = [];
		foreach ($this->serviceRepository->findAll() as $service) {
			if ($service['period'] === 'yearly' && (int) $service['due_month'] !== $month) {
				continue;
			}

			$payment = $paymentsByServiceId[(int) $service['id']] ?? null;
			if (self::isSettled($payment)) {
				continue;
			}

			$isSliding = (int) ($service['is_sliding'] ?? 0) === 1;
			if ($payment !== null) {
				$dueDate = (string) $payment['due_date'];
				$amount = (int) $payment['amount'];
			} else {
				$dueDay = $isSliding ? DueDateCalculator::LastDayOfMonth : (int) $service['due_day'];
				$dueDate = DueDateCalculator::calculate($dueDay, $year, $month);
				$amount = (int) $service['amount'];
			}

			try {
				$due = DueDateCalculator::parse($dueDate);
			} catch (InvalidArgumentException) {
				$invalidDueDateServiceIds[] = (int) $service['id'];

				continue;
			}

			$reminderDate = $isSliding
				? $due->modify('-' . self::SlidingLeadDays . ' days')->format('Y-m-d')
				: $due->format('Y-m-d');

			if ($reminderDate !== $todayDate) {
				continue;
			}

			$reminders[] = new Reminder(
				(int) $service['id'],
				self::sanitizeName((string) $service['name']),
				$year,
				$month,
				$isSliding ? ReminderKind::Sliding : ReminderKind::Due,
				$amount,
				$dueDate,
			);
		}

		return new PlanResult($reminders, $invalidDueDateServiceIds);
	}

	/** @param array<string, mixed>|null $payment */
	private static function isSettled(?array $payment): bool
	{
		return $payment !== null && ($payment['paid_date'] !== null || $payment['skipped_at'] !== null);
	}

	private static function sanitizeName(string $name): string
	{
		return strtr($name, ["\r" => ' ', "\n" => ' ']);
	}
}
