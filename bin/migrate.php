<?php

declare(strict_types=1);

use App\Bootstrap;
use App\Database\Db;
use App\Database\MigrationRunner;

if (PHP_SAPI !== 'cli') {
	http_response_code(403);
	exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

try {
	$container = Bootstrap::boot()->createContainer();
	$db = $container->getByType(Db::class);

	$runner = new MigrationRunner($db, __DIR__ . '/../migrations');
	$applied = $runner->run();
} catch (Throwable $e) {
	fwrite(STDERR, 'Migrace selhala: ' . $e->getMessage() . PHP_EOL);
	exit(1);
}

if ($applied === []) {
	echo 'Žádné nové migrace.' . PHP_EOL;
	exit(0);
}

foreach ($applied as $version) {
	echo "Aplikováno: {$version}" . PHP_EOL;
}

exit(0);
