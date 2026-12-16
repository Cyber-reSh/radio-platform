<?php

declare(strict_types=1);

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

// Testdatenbank (Name mit Endung _test) frisch aus den Migrationen aufbauen. Gegen echtes PostgreSQL, nie gegen eine Attrappe.
if (($_SERVER['SKIP_DB_RESET'] ?? '') !== '1') {
    $console = escapeshellarg(PHP_BINARY).' '.escapeshellarg(dirname(__DIR__).'/bin/console');
    foreach ([
        'doctrine:database:drop --force --if-exists --env=test',
        'doctrine:database:create --env=test',
        'doctrine:migrations:migrate --no-interaction --env=test',
    ] as $command) {
        exec($console.' '.$command.' 2>&1', $output, $code);
        if ($code !== 0) {
            fwrite(STDERR, "Die Testdatenbank ließ sich nicht vorbereiten ({$command}):\n".implode("\n", $output)."\nLäuft PostgreSQL? docker compose -f ../deploy/dev/compose.yaml up -d\n");
            exit(1);
        }
        $output = [];
    }
}
