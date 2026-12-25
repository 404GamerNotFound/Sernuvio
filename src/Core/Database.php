<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use PDO;
use RuntimeException;

final class Database
{
    /** @var array<string, mixed>|null */
    private static ?array $settings = null;
    private static ?PDO $pdo = null;

    /** @param array<string, mixed> $settings */
    public static function configure(array $settings): void
    {
        self::$settings = $settings;
        self::$pdo = null;
    }

    /** Gibt es die Datenbank schon? Verbinden legte eine fehlende SQLite-Datei an. */
    public static function exists(): bool
    {
        $dsn = (string) (self::$settings['dsn'] ?? '');

        return str_starts_with($dsn, 'sqlite:') ? is_file(substr($dsn, strlen('sqlite:'))) : $dsn !== '';
    }

    public static function connection(): PDO
    {
        if (self::$pdo === null) {
            $settings = self::$settings ?? throw new RuntimeException('Datenbank ist nicht konfiguriert.');
            $dsn = (string) ($settings['dsn'] ?? '');
            $isSqlite = str_starts_with($dsn, 'sqlite:');

            if ($isSqlite) {
                $dir = dirname(substr($dsn, strlen('sqlite:')));
                if (!is_dir($dir)) {
                    mkdir($dir, 0750, true);
                }
            }

            $pdo = new PDO($dsn, $settings['user'] ?? null, $settings['password'] ?? null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);

            if ($isSqlite) {
                $pdo->exec('PRAGMA foreign_keys = ON');

                // Sernuvio schreibt aus mehreren Prozessen gleichzeitig: der
                // Webserver, der Planer, die abgekoppelten Arbeiter für
                // Sicherungen, Git und Vorschaubilder. Ohne WAL sperrt jeder
                // Schreibvorgang die ganze Datei, und ohne busy_timeout gibt
                // SQLite sofort auf ("database is locked") statt zu warten.
                $pdo->exec('PRAGMA journal_mode = WAL');
                $pdo->exec('PRAGMA busy_timeout = ' . max(1000, (int) ($settings['busy_timeout'] ?? 5000)));

                // Mit WAL ist NORMAL die übliche Wahl: ein Absturz des Rechners
                // kann die letzten Transaktionen kosten, die Datei bleibt heil.
                $pdo->exec('PRAGMA synchronous = NORMAL');

                self::tighten(substr($dsn, strlen('sqlite:')));
            }

            self::$pdo = $pdo;
        }

        return self::$pdo;
    }

    /**
     * Die Datenbankdatei enger stellen.
     *
     * In ihr stehen die Passwort-Hashes aller Konten und die verschlüsselten
     * Zugangsdaten. SQLite legt sie mit der Maske des Prozesses an, also
     * üblicherweise für alle lesbar. Der übergeordnete Ordner ist zwar 0750,
     * aber der Schutz soll nicht an einer einzigen Verzeichnisrechte-Zeile
     * hängen: ein versehentliches chmod am Ordner legte sonst alles offen.
     *
     * Angefasst wird nur, was dem eigenen Benutzer gehört und wirklich zu
     * offen steht — sonst würde bei jedem Verbindungsaufbau ein chmod laufen.
     */
    private static function tighten(string $file): void
    {
        $eigeneUid = function_exists('posix_geteuid') ? posix_geteuid() : null;

        // Die Begleitdateien von WAL enthalten dieselben Daten.
        foreach ([$file, $file . '-wal', $file . '-shm'] as $pfad) {
            if (!is_file($pfad)) {
                continue;
            }

            $stat = @stat($pfad);

            // 0027: alles für andere, dazu Schreibrecht für die Gruppe
            if ($stat === false || ($stat['mode'] & 0027) === 0) {
                continue;
            }

            if ($eigeneUid !== null && $stat['uid'] !== $eigeneUid) {
                continue;
            }

            @chmod($pfad, 0640);
        }
    }
}
