<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Wendet die SQL-Dateien aus database/migrations in alphabetischer Reihenfolge an
 * und merkt sich in der Tabelle "migrations", welche davon schon gelaufen sind.
 */
final class Migrator
{
    /** @var list<string>|null */
    private static ?array $pendingCache = null;

    public function __construct(private readonly string $directory, private readonly string $prefix = '')
    {
    }

    /**
     * Offene Migrationen der laufenden Anwendung. Wird einmal pro Request
     * ermittelt und dient der Warnung in der Oberfläche.
     *
     * @return list<string>
     */
    public static function pendingForApp(): array
    {
        if (self::$pendingCache !== null) {
            return self::$pendingCache;
        }

        try {
            return self::$pendingCache = (new self(App::root() . '/database/migrations'))->pending();
        } catch (Throwable) {
            // Keine Datenbank erreichbar: dann gibt es hier nichts zu melden
            return self::$pendingCache = [];
        }
    }

    /**
     * Führt alle noch offenen Migrationen aus.
     * @return list<string> Namen der angewendeten Dateien
     */
    public function run(): array
    {
        $pdo = Database::connection();
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS migrations (
                name TEXT PRIMARY KEY,
                applied_at TEXT NOT NULL
            )'
        );

        $applied = [];
        foreach ($this->pending() as $name) {
            $file = $this->directory . '/' . substr($name, strlen($this->prefix));
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new RuntimeException('Migration konnte nicht gelesen werden: ' . $file);
            }

            // SQLite kann DDL nicht immer zurückrollen; eine Transaktion pro Datei
            // sorgt dafür, dass eine Migration zumindest nicht halb vermerkt wird.
            $pdo->beginTransaction();
            try {
                $pdo->exec($sql);
                $statement = $pdo->prepare('INSERT INTO migrations (name, applied_at) VALUES (?, ?)');
                $statement->execute([$name, gmdate('Y-m-d H:i:s')]);
                $pdo->commit();
            } catch (Throwable $exception) {
                $pdo->rollBack();
                throw new RuntimeException(
                    'Migration ' . $name . ' fehlgeschlagen: ' . $exception->getMessage(),
                    0,
                    $exception
                );
            }

            $applied[] = $name;
        }

        self::$pendingCache = null;

        return $applied;
    }

    /**
     * Namen der Migrationen, die noch nicht angewendet wurden.
     * @return list<string>
     */
    public function pending(?PDO $connection = null): array
    {
        $done = [];
        try {
            $done = ($connection ?? Database::connection())
                ->query('SELECT name FROM migrations')
                ->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException) {
            // Die Tabelle gibt es noch nicht: dann steht alles aus
        }

        $files = glob($this->directory . '/*.sql') ?: [];
        sort($files, SORT_STRING);

        $pending = [];
        foreach ($files as $file) {
            $name = $this->prefix . basename($file);
            if (!in_array($name, $done, true)) {
                $pending[] = $name;
            }
        }

        return $pending;
    }
}
