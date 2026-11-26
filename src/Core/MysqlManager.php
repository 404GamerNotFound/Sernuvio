<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Legt MySQL-Datenbanken und zugehörige Benutzer an.
 *
 * Grundsatz: Ein Benutzer bekommt Rechte ausschließlich auf die eine Datenbank,
 * für die er angelegt wurde. Es gibt keine Rechte auf *.* und keine Rechte auf
 * fremde Datenbanken.
 *
 * MySQL erlaubt in GRANT und CREATE USER keine Platzhalter, deshalb müssen
 * Namen direkt in die Anweisung geschrieben werden. Jeder Name läuft vorher
 * durch isValidName() beziehungsweise quoteIdentifier().
 */
final class MysqlManager
{
    private ?PDO $connection = null;

    public static function isEnabled(): bool
    {
        return (bool) App::config('mysql.enabled', false);
    }

    /** Erlaubte Namen für Datenbanken und Benutzer, ohne Präfix. */
    public static function isValidName(string $name): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{1,24}$/', $name) === 1;
    }

    public static function prefix(): string
    {
        return (string) App::config('mysql.prefix', 'sv_');
    }

    public static function userHost(): string
    {
        $host = (string) App::config('mysql.user_host', 'localhost');

        return preg_match('/^[a-z0-9._%-]{1,60}$/i', $host) === 1 ? $host : 'localhost';
    }

    public function host(): string
    {
        return (string) App::config('mysql.host', '127.0.0.1');
    }

    public function port(): int
    {
        return (int) App::config('mysql.port', 3306);
    }

    /** Vollständiger Name inklusive Präfix. */
    public function fullName(string $name): string
    {
        if (!self::isValidName($name)) {
            throw new RuntimeException('Ungültiger Name: ' . $name);
        }

        return self::prefix() . $name;
    }

    public function connection(): PDO
    {
        if ($this->connection !== null) {
            return $this->connection;
        }

        if (!self::isEnabled()) {
            throw new RuntimeException('Die Datenbankverwaltung ist abgeschaltet (mysql.enabled).');
        }

        $password = (string) App::config('mysql.admin_password', '');
        if ($password === '') {
            throw new RuntimeException('Es ist kein Passwort für das MySQL-Konto hinterlegt (install.sh oder SERNUVIO_MYSQL_PASSWORD).');
        }

        try {
            return $this->connection = $this->connectAs((string) App::config('mysql.admin_user', 'sernuvio'), $password);
        } catch (PDOException $exception) {
            throw new RuntimeException('Keine Verbindung zum MySQL-Server: ' . $exception->getMessage(), 0, $exception);
        }
    }

    private function connectAs(string $user, string $password): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $this->host(), $this->port());

        return new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    }

    /** Erreichbarkeit prüfen, ohne eine Ausnahme nach außen zu geben. */
    public function check(): ?string
    {
        try {
            $this->connection()->query('SELECT 1');

            return null;
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }
    }

    /** Prüft mit dem tatsächlichen SQL-Konto, das phpMyAdmin verwenden würde. */
    public function canManageOnly(array $user, string $password, string $database): bool
    {
        if ($user['username'] === App::config('mysql.admin_user') || $password === '') {
            return false;
        }
        $identifier = $this->quoteIdentifier($database);
        $scope = str_replace('_', '\\_', $identifier);

        try {
            $connection = $this->connectAs((string) $user['username'], $password);
            if ($connection->query('SELECT CURRENT_USER()')->fetchColumn() !== $user['username'] . '@' . $user['host']) {
                return false;
            }
            $connection->exec('USE ' . $identifier);
            $scoped = false;
            foreach ($connection->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
                if (preg_match('/\bWITH\s+GRANT\s+OPTION\b/i', $grant)) {
                    return false;
                }
                if (str_starts_with($grant, 'GRANT USAGE ON *.* TO ')) {
                    continue;
                }
                if (!preg_match('/^GRANT [A-Z_, ]+ ON ' . preg_quote($scope, '/') . '\.\* TO /', $grant)) {
                    return false;
                }
                $scoped = true;
            }

            return $scoped;
        } catch (PDOException) {
            return false;
        }
    }

    /** Gibt es die Datenbank im MySQL-Server wirklich? */
    public function databaseExists(string $fullName): bool
    {
        $statement = $this->connection()->prepare(
            'SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?'
        );
        $statement->execute([$fullName]);

        return $statement->fetchColumn() !== false;
    }

    public function userExists(string $fullName, string $host): bool
    {
        $statement = $this->connection()->prepare('SELECT 1 FROM mysql.user WHERE User = ? AND Host = ?');
        $statement->execute([$fullName, $host]);

        return $statement->fetchColumn() !== false;
    }

    public function createDatabase(string $fullName): void
    {
        $this->connection()->exec(
            'CREATE DATABASE ' . $this->quoteIdentifier($fullName)
            . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );
    }

    public function dropDatabase(string $fullName): void
    {
        $this->connection()->exec('DROP DATABASE IF EXISTS ' . $this->quoteIdentifier($fullName));
    }

    /**
     * Legt einen Benutzer an und gibt ihm Rechte ausschließlich auf die
     * angegebene Datenbank.
     */
    public function createUser(string $fullUser, string $host, string $password, string $fullDatabase): void
    {
        $pdo = $this->connection();

        // Passwort als Literal einsetzen; MySQL nimmt in CREATE USER keine Platzhalter.
        $pdo->exec(sprintf(
            'CREATE USER %s@%s IDENTIFIED BY %s',
            $pdo->quote($fullUser),
            $pdo->quote($host),
            $pdo->quote($password)
        ));

        try {
            $this->grant($fullUser, $host, $fullDatabase);
        } catch (\Throwable $error) {
            $this->dropUser($fullUser, $host);
            throw $error;
        }
    }

    /** Rechte auf genau eine Datenbank. Niemals auf *.*. */
    public function grant(string $fullUser, string $host, string $fullDatabase): void
    {
        $pdo = $this->connection();
        // MySQL and MariaDB treat underscores in database-level grants as wildcards.
        $database = str_replace('_', '\\_', $this->quoteIdentifier($fullDatabase));
        $pdo->exec(sprintf(
            'GRANT ALL PRIVILEGES ON %s.* TO %s@%s',
            $database,
            $pdo->quote($fullUser),
            $pdo->quote($host)
        ));
        $pdo->exec('FLUSH PRIVILEGES');
    }

    public function setPassword(string $fullUser, string $host, string $password): void
    {
        $pdo = $this->connection();
        $pdo->exec(sprintf(
            'ALTER USER %s@%s IDENTIFIED BY %s',
            $pdo->quote($fullUser),
            $pdo->quote($host),
            $pdo->quote($password)
        ));
    }

    public function dropUser(string $fullUser, string $host): void
    {
        $pdo = $this->connection();
        $pdo->exec(sprintf('DROP USER IF EXISTS %s@%s', $pdo->quote($fullUser), $pdo->quote($host)));
        $pdo->exec('FLUSH PRIVILEGES');
    }

    /** Größe einer Datenbank in Byte, oder null wenn unbekannt. */
    /**
     * Alles, was die Seite über mehrere Datenbanken wissen will, in zwei
     * Abfragen statt in zwei je Datenbank.
     *
     * information_schema ist nicht umsonst: eine Abfrage über TABLES muss die
     * Tabellen der Schemata anfassen. Einmal für alle zu fragen kostet etwa
     * so viel wie einmal für eine — und die Tabellenzahl und der Zeichensatz
     * fallen dabei ohne Aufpreis mit an.
     *
     * @param list<string> $names
     * @return array<string, array{exists: bool, size: int|null, tables: int, charset: string, collation: string}>
     */
    public function overview(array $names): array
    {
        $namen = array_values(array_unique(array_filter($names, static fn (string $n): bool => $n !== '')));
        if ($namen === []) {
            return [];
        }

        $platzhalter = implode(',', array_fill(0, count($namen), '?'));
        $ergebnis = [];

        $schemata = $this->connection()->prepare(
            'SELECT SCHEMA_NAME, DEFAULT_CHARACTER_SET_NAME, DEFAULT_COLLATION_NAME
             FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN (' . $platzhalter . ')'
        );
        $schemata->execute($namen);

        foreach ($schemata->fetchAll() as $zeile) {
            $ergebnis[(string) $zeile['SCHEMA_NAME']] = [
                'exists' => true,
                'size' => null,
                'tables' => 0,
                'charset' => (string) ($zeile['DEFAULT_CHARACTER_SET_NAME'] ?? ''),
                'collation' => (string) ($zeile['DEFAULT_COLLATION_NAME'] ?? ''),
            ];
        }

        $tabellen = $this->connection()->prepare(
            'SELECT TABLE_SCHEMA, SUM(data_length + index_length) AS groesse, COUNT(*) AS anzahl
             FROM information_schema.TABLES WHERE TABLE_SCHEMA IN (' . $platzhalter . ')
             GROUP BY TABLE_SCHEMA'
        );
        $tabellen->execute($namen);

        foreach ($tabellen->fetchAll() as $zeile) {
            $name = (string) $zeile['TABLE_SCHEMA'];
            if (!isset($ergebnis[$name])) {
                continue;
            }
            $ergebnis[$name]['size'] = $zeile['groesse'] === null ? 0 : (int) $zeile['groesse'];
            $ergebnis[$name]['tables'] = (int) $zeile['anzahl'];
        }

        // Eine leere Datenbank kommt in TABLES nicht vor, hat aber eine Größe: null.
        foreach ($ergebnis as $name => $werte) {
            if ($werte['size'] === null) {
                $ergebnis[$name]['size'] = 0;
            }
        }

        foreach ($namen as $name) {
            $ergebnis[$name] ??= ['exists' => false, 'size' => null, 'tables' => 0, 'charset' => '', 'collation' => ''];
        }

        return $ergebnis;
    }

    public function size(string $fullName): ?int
    {
        $statement = $this->connection()->prepare(
            'SELECT SUM(data_length + index_length) AS groesse FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?'
        );
        $statement->execute([$fullName]);
        $value = $statement->fetchColumn();

        return $value === false || $value === null ? null : (int) $value;
    }

    /** Rechte eines Benutzers, zur Anzeige und zum Nachweis der Beschränkung. @return list<string> */
    public function grantsFor(string $fullUser, string $host, ?string $password = null): array
    {
        $pdo = $this->connection();
        $sql = sprintf('SHOW GRANTS FOR %s@%s', $pdo->quote($fullUser), $pdo->quote($host));

        try {
            return $this->ohneHash($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
        } catch (PDOException) {
            if ($password === null) {
                return [];
            }

            // Restricted management accounts cannot inspect another account's grants.
            try {
                $website = $this->connectAs($fullUser, $password);
                if ($website->query('SELECT CURRENT_USER()')->fetchColumn() === $fullUser . '@' . $host) {
                    return $this->ohneHash($website->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN));
                }
            } catch (PDOException) {
                // The website user may connect only from a different host.
            }

            return [];
        }
    }

    /**
     * SHOW GRANTS hängt an die USAGE-Zeile den Passwort-Hash des Kontos.
     * Der gehört nicht in die Oberfläche: er sagt nichts über die Rechte
     * und wandert sonst in jeden Screenshot und jede Zwischenablage.
     *
     * @param list<mixed> $zeilen
     * @return list<string>
     */
    private function ohneHash(array $zeilen): array
    {
        return array_map(static function (mixed $zeile): string {
            $text = (string) $zeile;
            $gekuerzt = preg_replace('/\\s+IDENTIFIED BY.*$/i', '', $text);

            return $gekuerzt === null ? $text : $gekuerzt;
        }, $zeilen);
    }

    public function generatePassword(int $length = 20): string
    {
        $alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $password = '';
        for ($i = 0; $i < $length; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password;
    }

    /**
     * Bezeichner für MySQL einfassen. Zusätzlich zur Prüfung in isValidName()
     * und damit die letzte Schranke vor der Anweisung.
     */
    private function quoteIdentifier(string $identifier): string
    {
        if (!self::isValidIdentifier($identifier)) {
            throw new RuntimeException('Ungültiger Bezeichner: ' . $identifier);
        }

        return '`' . $identifier . '`';
    }

    public static function isValidIdentifier(string $identifier): bool
    {
        return preg_match('/^[A-Za-z0-9_]{1,64}$/D', $identifier) === 1;
    }
}
