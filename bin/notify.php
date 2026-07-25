<?php

declare(strict_types=1);

use App\Bootstrap;
use App\Notification\NotificationDispatcher;
use Tracy\ILogger;

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

try {
	$container = Bootstrap::boot()->createContainer();
	$logger = $container->getByType(ILogger::class);

	$lockPath = Bootstrap::resolveDatabasePath() . '.lock';
	error_clear_last();
	$lock = @fopen($lockPath, 'c');
	if ($lock === false) {
		$error = error_get_last();
		$logger->log(
			sprintf(
				'Nelze otevřít soubor zámku %s (%s) — notifikace se neposílají.',
				$lockPath,
				$error !== null ? $error['message'] : 'neznámá chyba',
			),
			ILogger::ERROR,
		);
		exit(1);
	}

	if (!flock($lock, LOCK_EX | LOCK_NB)) {
		$logger->log('Souběžný běh bin/notify.php již probíhá, tento se přeskakuje.', ILogger::INFO);
		exit(0);
	}

	$dispatcher = $container->getByType(NotificationDispatcher::class);
	$summary = $dispatcher->dispatch();
} catch (Throwable $e) {
	fwrite(STDERR, 'Odesílání notifikací selhalo: ' . $e->getMessage() . PHP_EOL);
	exit(1);
}

echo sprintf(
	'Naplánováno: %d, odesláno: %d, už odesláno dřív: %d, nikdo nepřihlášen: %d, nedoručeno: %d, selhalo: %d,'
		. ' nedoručené odběry: %d, neplatné datum splatnosti: %d.' . PHP_EOL,
	$summary->planned,
	$summary->sent,
	$summary->alreadySent,
	$summary->noSubscribers,
	$summary->notDelivered,
	$summary->failed,
	$summary->undeliveredSubscriptions,
	$summary->invalidDueDates,
);

$hasProblems = $summary->notDelivered > 0 || $summary->failed > 0 || $summary->invalidDueDates > 0;

exit($hasProblems ? 1 : 0);
