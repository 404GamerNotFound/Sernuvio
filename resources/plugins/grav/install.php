<?php
declare(strict_types=1);

// Läuft im PHP der Webseite. „php“ meldet eine fehlende Voraussetzung, alles andere „Einrichtung fehlgeschlagen“.
return static function (array $data, string $root): void {
    foreach (['curl', 'ctype', 'dom', 'gd', 'json', 'mbstring', 'openssl', 'session', 'simplexml', 'xml', 'zip'] as $extension) {
        if (!extension_loaded($extension)) {
            throw new RuntimeException('php');
        }
    }
    foreach (['cache', 'logs', 'tmp', 'user/data'] as $ordner) {
        if (!is_dir($root . '/' . $ordner) && !mkdir($root . '/' . $ordner, 0775, true)) {
            throw new RuntimeException('setup');
        }
    }
    if (!is_file($root . '/user/accounts/' . strtolower((string) $data['username']) . '.yaml')) {
        throw new RuntimeException('setup');
    }
};
