<?php

declare(strict_types=1);

use App\Database\PdoSqliteDb;
use Tester\Assert;
use Tests\Helpers\TestDatabase;

require __DIR__ . '/../bootstrap.php';

function notifyCliDb(): string
{
	$path = tempnam(sys_get_temp_dir(), 'kamto-cli-test-');
	if ($path === false) {
		throw new RuntimeException('Nelze vytvořit dočasný soubor pro test DB.');
	}

	$db = new PdoSqliteDb($path);
	$files = glob(TestDatabase::migrationsDir() . '/*.sql') ?: [];
	sort($files, SORT_STRING);
	foreach ($files as $file) {
		$db->executeScript((string) file_get_contents($file));
	}

	return $path;
}

/**
 * @param array<string, string> $envOverrides
 * @return array{exitCode: int, stdout: string, stderr: string}
 */
function runNotifyCli(string $dbPath, array $envOverrides): array
{
	$env = getenv();
	$env = array_merge(is_array($env) ? $env : [], [
		'DATABASE_DRIVER' => 'pdo-sqlite',
		'DATABASE_PATH' => $dbPath,
		'DATABASE_URL' => '',
		'DATABASE_TOKEN' => '',
		'VAPID_PUBLIC_KEY' => '',
		'VAPID_PRIVATE_KEY' => '',
		'VAPID_SUBJECT' => '',
	], $envOverrides);

	$descriptorSpec = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
	$process = proc_open(
		[PHP_BINARY, __DIR__ . '/../../bin/notify.php'],
		$descriptorSpec,
		$pipes,
		dirname(__DIR__, 2),
		$env,
	);
	if ($process === false) {
		throw new RuntimeException('Nelze spustit bin/notify.php.');
	}

	$stdout = (string) stream_get_contents($pipes[1]);
	$stderr = (string) stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$exitCode = proc_close($process);

	return ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
}

function insertDueService(string $dbPath, string $name): void
{
	$db = new PdoSqliteDb($dbPath);
	$now = new DateTimeImmutable('now', new DateTimeZone('Europe/Prague'));
	$db->execute(
		'INSERT INTO service (name, amount, period, due_day, is_sliding, is_archived, created_at) VALUES (?, ?, ?, ?, 0, 0, ?)',
		[$name . ' (dnes)', 12345, 'monthly', (int) $now->format('j'), date(DATE_ATOM)],
	);
	$db->execute(
		'INSERT INTO service (name, amount, period, due_day, is_sliding, is_archived, created_at) VALUES (?, ?, ?, ?, 0, 0, ?)',
		[$name . ' (zítra)', 12345, 'monthly', (int) $now->modify('+1 day')->format('j'), date(DATE_ATOM)],
	);
}

function insertSubscription(string $dbPath, string $endpoint): void
{
	$db = new PdoSqliteDb($dbPath);
	$db->execute(
		'INSERT INTO push_subscription (endpoint, p256dh, auth, created_at) VALUES (?, ?, ?, ?)',
		[$endpoint, 'fake-key', 'fake-auth', date(DATE_ATOM)],
	);
}

$emptyDb = notifyCliDb();
$emptyRun = runNotifyCli($emptyDb, ['APP_ENV' => 'production']);
Assert::same(0, $emptyRun['exitCode']);
Assert::true(str_contains($emptyRun['stdout'], 'Naplánováno: 0'));

$devRun = runNotifyCli($emptyDb, ['APP_ENV' => 'development']);
Assert::same(0, $devRun['exitCode'], 'dev mod (Tracy strictMode) nesmí shodit CLI bez upomínek');
Assert::true(str_contains($devRun['stdout'], 'Naplánováno: 0'));

$freshDeployDb = notifyCliDb();
insertDueService($freshDeployDb, 'Čerstvé nasazení');
$freshDeployRun = runNotifyCli($freshDeployDb, ['APP_ENV' => 'production']);
Assert::same(
	0,
	$freshDeployRun['exitCode'],
	'stav čerstvého nasazení (splatná upomínka, ale subscribe endpointy jsou až Inc 6, takže nula odběrů) nesmí být exit 1',
);
Assert::true(str_contains($freshDeployRun['stdout'], 'Naplánováno: 1,'), 'právě jedna ze dvou naseedovaných služeb (dnes/zítra) je vždy splatná');
Assert::true(str_contains($freshDeployRun['stdout'], 'nikdo nepřihlášen: 1,'));
Assert::true(str_contains($freshDeployRun['stdout'], 'selhalo: 0,'));

$brokenDb = notifyCliDb();
insertDueService($brokenDb, 'CLI test');
insertSubscription($brokenDb, 'https://push.example.com/cli-test');

$failingRun = runNotifyCli($brokenDb, ['APP_ENV' => 'production']);
Assert::same(1, $failingRun['exitCode'], 'chybějící VAPID s existujícím odběrem -> něco selhalo -> nenulový exit kód');
Assert::true(str_contains($failingRun['stdout'], 'selhalo: 1,'));

$stillFailingRun = runNotifyCli($brokenDb, ['APP_ENV' => 'production']);
Assert::same(1, $stillFailingRun['exitCode'], 'nic se neclaimovalo, takže se to zkusí znovu a znovu selže');
Assert::true(str_contains($stillFailingRun['stdout'], 'selhalo: 1,'));

unlink($emptyDb);
unlink($freshDeployDb);
unlink($brokenDb);
