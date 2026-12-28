<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\PostgresRepository;
use Throwable;

/**
 * PostgreSQL je Webseite: eine Datenbank und eine gleichnamige Rolle, der sie gehört. Sonst darf niemand hinein.
 *
 * Bedient wird der Server über `psql`, damit das PHP der Oberfläche keine weitere Erweiterung braucht. Verwaltet wird mit
 * einer Rolle, die Datenbanken und Rollen anlegen darf, aber kein Superuser ist: Der könnte Programme starten. Abzüge
 * macht und spielt immer die Rolle der Datenbank ein, nie die Verwaltung.
 */
final class Postgres
{
    private const FILE = '/etc/sernuvio/postgres.json';
    public const PREFIX = 'sv_';

    /** @return array{host: string, port: int, user: string, password: string}|null null: auf diesem Server nicht eingerichtet */
    private static function config(): ?array
    {
        $c = json_decode((string) @file_get_contents(getenv('SERNUVIO_POSTGRES_FILE') ?: self::FILE), true);

        return is_array($c) && ($c['password'] ?? '') !== '' ? ['host' => (string) ($c['host'] ?? '127.0.0.1'), 'port' => (int) ($c['port'] ?? 5432),
            'user' => (string) ($c['user'] ?? 'sernuvio'), 'password' => (string) $c['password']] : null;
    }

    public static function enabled(): bool
    {
        return self::config() !== null;
    }

    /** @return array{host: string, port: int} */
    public static function server(): array
    {
        $c = self::config() ?? ['host' => '127.0.0.1', 'port' => 5432];

        return ['host' => $c['host'], 'port' => $c['port']];
    }

    /** Vollständiger Name aus der Eingabe. Danach enthält er nur noch Buchstaben, Ziffern und Unterstriche. */
    public static function name(string $eingabe): string
    {
        $eingabe = strtolower(trim($eingabe));
        if (!MysqlManager::isValidName($eingabe)) {
            throw new RuntimeException(t('flash.db_name_invalid'));
        }

        return self::PREFIX . $eingabe;
    }

    /** @return list<list<string>> */
    private static function sql(string $sql, string $datenbank = 'postgres'): array
    {
        $c = self::config() ?? throw new RuntimeException(t('pg.not_set_up'));
        // Steht irgendwo ein ungeprüfter Name, soll psql ihn nicht als eigenen Befehl lesen
        str_contains($sql, '\\') && throw new RuntimeException(t('flash.db_name_invalid'));
        $r = ProcessRunner::run(['psql', '-X', '-A', '-t', '-q', '-F', "\t", '-v', 'ON_ERROR_STOP=1', '-h', $c['host'], '-p', (string) $c['port'], '-U', $c['user'], '-d', $datenbank],
            null, self::env($c['password']), 60, 1048576, t('pg.not_set_up'), $sql);
        if ($r['code'] !== 0) {
            throw new RuntimeException('PostgreSQL: ' . mb_substr(trim(mb_scrub($r['output'])), 0, 400));
        }

        return array_map(static fn (string $z): array => explode("\t", $z), array_values(array_filter(explode("\n", $r['output']), static fn (string $z): bool => $z !== '')));
    }

    /** @return array<string, string> */
    private static function env(string $kennwort): array
    {
        return ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C.UTF-8', 'PGPASSWORD' => $kennwort, 'PGCONNECT_TIMEOUT' => '10', 'PGCLIENTENCODING' => 'UTF8', 'HOME' => '/nonexistent'];
    }

    /** Antwortet der Server? null: ja, sonst der Grund. */
    public static function problem(): ?string
    {
        try {
            self::sql('SELECT 1;');

            return null;
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }

    private static function password(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function create(int $websiteId, string $eingabe): string
    {
        $name = self::name($eingabe);
        if (self::sql("SELECT 1 FROM pg_database WHERE datname = '$name' UNION SELECT 1 FROM pg_roles WHERE rolname = '$name';") !== []) {
            throw new RuntimeException(t('flash.db_exists', ['name' => $name]));
        }
        $kennwort = self::password();
        self::build($name, $kennwort, static fn () => (new PostgresRepository())->create($websiteId, $name, Crypto::encrypt($kennwort)));
        AuditLog::record('database_created', $name, 'PostgreSQL');

        return $name;
    }

    /** Nach einer Wiederherstellung des Servers: Rolle mit dem alten Kennwort, Datenbank und Inhalt. @param array<string, mixed> $db */
    public static function recreate(array $db, string $datei): void
    {
        $name = self::checked($db);
        if (self::sql("SELECT 1 FROM pg_database WHERE datname = '$name';") !== []) {
            return;
        }
        $kennwort = self::secret($db);
        preg_match('/^[0-9a-f]{32}$/D', $kennwort) === 1 || throw new RuntimeException(t('pg.not_set_up'));
        self::build($name, $kennwort, static fn () => self::import($db, $datei));
    }

    /** @param callable(): void $danach scheitert es, verschwindet alles wieder */
    private static function build(string $name, string $kennwort, callable $danach): void
    {
        self::sql("CREATE ROLE $name LOGIN NOSUPERUSER NOCREATEDB NOCREATEROLE CONNECTION LIMIT 50 PASSWORD '$kennwort';");
        try {
            // Mitglied sein, um eine Datenbank für sie anlegen zu dürfen
            self::sql("GRANT $name TO CURRENT_USER;");
            self::sql("CREATE DATABASE $name OWNER $name TEMPLATE template0 ENCODING 'UTF8';");
            self::sql("REVOKE ALL ON DATABASE $name FROM PUBLIC;");
            $danach();
        } catch (Throwable $e) {
            self::dropOnServer($name);
            throw $e;
        }
    }

    private static function dropOnServer(string $name): void
    {
        self::sql("DROP DATABASE IF EXISTS $name WITH (FORCE);");
        self::sql("DROP ROLE IF EXISTS $name;");
    }

    /** @param array<string, mixed> $db Zeile aus site_postgres */
    public static function drop(array $db): void
    {
        self::dropOnServer(self::checked($db));
        (new PostgresRepository())->delete((int) $db['id']);
        AuditLog::record('database_deleted', (string) $db['name'], 'PostgreSQL');
    }

    /** @param array<string, mixed> $db */
    public static function newPassword(array $db): void
    {
        $name = self::checked($db);
        $kennwort = self::password();
        self::sql("ALTER ROLE $name PASSWORD '$kennwort';");
        (new PostgresRepository())->setSecret((int) $db['id'], Crypto::encrypt($kennwort));
    }

    /** @param array<string, mixed> $db */
    private static function checked(array $db): string
    {
        $name = (string) $db['name'];

        return preg_match('/^sv_[a-z][a-z0-9_]{1,24}$/D', $name) === 1 ? $name : throw new RuntimeException(t('flash.db_name_invalid'));
    }

    /** @return array<string, int> Name => Größe in Bytes. Wirft nie. */
    public static function sizes(): array
    {
        if (!self::enabled()) {
            return [];
        }
        try {
            return array_column(array_map(static fn (array $z): array => [$z[0], (int) ($z[1] ?? 0)],
                self::sql("SELECT datname, pg_database_size(datname) FROM pg_database WHERE datname LIKE 'sv!_%' ESCAPE '!';")), 1, 0);
        } catch (RuntimeException) {
            return [];
        }
    }

    /** Abzug als SQL-Datei. @param array<string, mixed> $db */
    public static function dump(array $db, string $datei): void
    {
        $c = self::server();
        $name = self::checked($db);
        $r = ProcessRunner::run(['pg_dump', '--no-password', '--no-owner', '--no-privileges', '--clean', '--if-exists', '-h', $c['host'], '-p', (string) $c['port'], '-U', $name, '-f', $datei, $name],
            null, self::env(self::secret($db)), 3600, 65536, t('pg.not_set_up'));
        if ($r['code'] !== 0) {
            throw new RuntimeException($name . ': ' . mb_substr(trim(mb_scrub($r['output'])), 0, 400));
        }
        @chmod($datei, 0600);
    }

    /** @param array<string, mixed> $db */
    public static function secret(array $db): string
    {
        return Crypto::decrypt((string) ((new PostgresRepository())->find((int) $db['id'])['secret'] ?? ''));
    }

    /**
     * SQL-Datei einspielen, als Rolle der Datenbank.
     *
     * Die Datei kann vom Kunden stammen, und psql kennt Befehle, die Programme starten (\!). Deshalb beginnt die Eingabe mit
     * \restrict und einem zufälligen Wort: Danach nimmt psql bis zum passenden \unrestrict keinen eigenen Befehl mehr an.
     * Ein älteres psql kennt das nicht und bricht sofort ab. Die Klammer, die pg_dump selbst mitbringt, fällt vorher weg.
     *
     * @param array<string, mixed> $db
     */
    public static function import(array $db, string $datei): void
    {
        $name = self::checked($db);
        $c = self::server();
        $neu = tempnam(sys_get_temp_dir(), 'svpg');
        try {
            self::guard($datei, $neu, bin2hex(random_bytes(24)));
            $r = ProcessRunner::run(['psql', '-X', '-q', '-w', '-v', 'ON_ERROR_STOP=1', '--single-transaction', '-h', $c['host'], '-p', (string) $c['port'], '-U', $name, '-d', $name, '-f', $neu],
                null, ['PSQLRC' => '/dev/null'] + self::env(self::secret($db)), 3600, 65536, t('pg.not_set_up'));
        } finally {
            @unlink($neu);
        }
        if ($r['code'] !== 0) {
            $text = trim(str_replace($neu . ':', '', mb_scrub($r['output'])));
            throw new RuntimeException(str_contains($text, 'invalid command \\restrict') ? t('pg.psql_too_old') : mb_substr($text, 0, 600));
        }
    }

    /** Schreibt die gesicherte Fassung einer SQL-Datei. Für Tests öffentlich. */
    public static function guard(string $datei, string $ziel, string $wort): void
    {
        $ein = fopen($datei, 'rb') ?: throw new RuntimeException(t('db.import_upload_failed'));
        $aus = fopen($ziel, 'wb') ?: throw new RuntimeException($ziel);
        if (fread($ein, 5) === 'PGDMP') {
            throw new RuntimeException(t('pg.plain_only'));
        }
        rewind($ein);
        fwrite($aus, '\\restrict ' . $wort . "\n");
        $mitgebracht = null;
        $kopf = true;
        while (($zeile = fgets($ein, 1048576)) !== false) {
            if ($kopf) {
                if ($mitgebracht === null && preg_match('/^\\\\restrict ([A-Za-z0-9]+)\s*$/D', $zeile, $t) === 1) {
                    $mitgebracht = $t[1];
                    continue;
                }
                $kopf = trim($zeile) === '' || str_starts_with($zeile, '--');
            }
            // Das passende Ende von pg_dump. Stünde es in Daten, wäre es dort nur eine Zeile Text weniger, nie ein Befehl
            if ($mitgebracht !== null && rtrim($zeile) === '\\unrestrict ' . $mitgebracht) {
                continue;
            }
            fwrite($aus, $zeile);
        }
        fclose($ein);
        fclose($aus);
        @chmod($ziel, 0600);
    }
}
