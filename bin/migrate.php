<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\Migrator;

$arguments = array_slice($argv, 1);
if ($arguments !== [] && $arguments !== ['--status']) {
    fwrite(STDERR, "Aufruf: php bin/migrate.php [--status]\n");
    exit(2);
}

App::init(dirname(__DIR__));
$migrator = new Migrator(dirname(__DIR__) . '/database/migrations');

if ($arguments === ['--status']) {
    $config = (array) App::config('database', []);
    $dsn = (string) ($config['dsn'] ?? '');
    if (str_starts_with($dsn, 'sqlite:') && !is_file(substr($dsn, strlen('sqlite:')))) {
        fwrite(STDERR, "Die SQLite-Datenbank wurde noch nicht angelegt.\n");
        exit(1);
    }

    $options = str_starts_with($dsn, 'sqlite:')
        ? [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]
        : [];
    try {
        $connection = new PDO($dsn, $config['user'] ?? null, $config['password'] ?? null, $options);
        $pending = $migrator->pending($connection);
    } catch (PDOException) {
        fwrite(STDERR, "Datenbankstatus konnte nicht gelesen werden.\n");
        exit(1);
    }

    echo $pending === [] ? "Die Datenbank ist aktuell.\n" : "Offen: " . implode(', ', $pending) . "\n";
    exit(0);
}

$applied = $migrator->run();

if ($applied === []) {
    echo "Die Datenbank ist aktuell.\n";
    exit(0);
}

foreach ($applied as $name) {
    echo "Angewendet: $name\n";
}
