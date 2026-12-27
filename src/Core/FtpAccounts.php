<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\CredentialRepository;

/**
 * FTP- und SFTP-Zugänge, die Sernuvio selbst anlegt. Den Dienst (ProFTPD) und seine Kontendatei verwaltet der
 * root-Helfer sernuvio-ftp; er bekommt immer die ganze Liste und leitet Benutzer und Ordner selbst ab.
 */
final class FtpAccounts
{
    public const HELPER = '/usr/local/sbin/sernuvio-ftp';
    private const SETTINGS = '/etc/sernuvio/ftp.ini';
    public const ERRORS = ['busy', 'not_installed', 'request', 'root', 'settings', 'start', 'write'];
    public const SFTP_PORT = 2222;
    /** In panel_settings: Prüfsumme der zuletzt übergebenen Liste */
    private const APPLIED = 'ftp_accounts_applied';

    public static function installed(): bool
    {
        return is_executable(self::HELPER);
    }

    /** Ist der Dienst eingerichtet? */
    public static function ready(): bool
    {
        return self::installed() && is_file(self::SETTINGS);
    }

    public static function count(): int
    {
        return count((new CredentialRepository())->managed());
    }

    /** @return array{installed: bool, running: bool, fingerprint: string, setup: array{state: string, error: string}} */
    public static function status(): array
    {
        $r = self::call(['action' => 'status']);

        return ['installed' => ($r['installed'] ?? false) === true, 'running' => ($r['running'] ?? false) === true, 'fingerprint' => (string) ($r['fingerprint'] ?? ''),
            'setup' => ['state' => (string) ($r['setup']['state'] ?? ''), 'error' => (string) ($r['setup']['error'] ?? '')]];
    }

    public static function setup(): void
    {
        self::call(['action' => 'setup']);
        AuditLog::record('ftp_setup');
    }

    public static function validName(string $name): bool
    {
        return preg_match('/^[a-z0-9]([a-z0-9._-]{0,30}[a-z0-9])?$/D', $name) === 1;
    }

    /** Unterordner der Webseite, leer = alles. null: ungültig. */
    public static function path(string $eingabe): ?string
    {
        $pfad = trim($eingabe, "/ \t");

        return preg_match('#^([A-Za-z0-9_][A-Za-z0-9._-]*(/[A-Za-z0-9_][A-Za-z0-9._-]*){0,9})?$#D', $pfad) === 1 && strlen($pfad) <= 200 ? $pfad : null;
    }

    /**
     * Die Liste für den Helfer. Rein, für Tests.
     *
     * @param list<array<string, mixed>> $zeilen aus CredentialRepository::managed()
     * @return list<array{name: string, id: int, domain: string, root: string, sub: string, hash: string}>
     */
    public static function accounts(array $zeilen): array
    {
        $aus = [];
        foreach ($zeilen as $z) {
            // Eine gesperrte Webseite sperrt auch ihre Zugänge
            if ($z['website_status'] === 'active' && $z['hosting_server_id'] === null) {
                $aus[] = ['name' => (string) $z['username'], 'id' => (int) $z['website_id'], 'domain' => (string) $z['website_domain'],
                    'origin' => (string) ($z['origin_domain'] ?? '') !== '' ? (string) $z['origin_domain'] : (string) $z['website_domain'], 'root' => rtrim((string) $z['website_document_root'], '/'),
                    'sub' => (string) $z['path'], 'hash' => (string) $z['secret_hash']];
            }
        }

        return $aus;
    }

    /** @return array<string, string> Zugänge, die der Helfer ausgelassen hat, mit Grund */
    public static function sync(): array
    {
        $liste = self::accounts((new CredentialRepository())->managed());
        $r = self::call(['action' => 'apply', 'accounts' => $liste]);
        SecuritySettings::save([self::APPLIED => self::checksum($liste)]);

        return array_map(strval(...), (array) ($r['skipped'] ?? []));
    }

    /** @param list<array<string, mixed>> $liste */
    private static function checksum(array $liste): string
    {
        return hash('sha256', json_encode($liste, JSON_THROW_ON_ERROR));
    }

    /** Planer: gesperrte, gelöschte und umgezogene Webseiten nachziehen. */
    public static function tick(): void
    {
        if (self::ready() && SecuritySettings::get(self::APPLIED) !== self::checksum(self::accounts((new CredentialRepository())->managed()))) {
            self::sync();
        }
    }

    /** @param array<string, mixed> $website @return int Kennung des Zugangs */
    public static function create(array $website, string $name, string $path, string $password): int
    {
        self::ready() || throw new RuntimeException(t('ftp.error.not_installed'));
        $host = Hosting::accessHost() ?? throw new RuntimeException(t('credentials.host_unavailable'));
        $name = strtolower(trim($name));
        $pfad = self::path($path);
        if (!self::validName($name)) {
            throw new RuntimeException(t('ftp.invalid_name'));
        }
        if ($pfad === null) {
            throw new RuntimeException(t('ftp.invalid_path'));
        }
        self::checkPassword($password);
        $grund = PlanManager::withQuota($website, 'credentials');
        if ($grund !== '') {
            throw new RuntimeException($grund);
        }
        $login = $name . '@' . $website['domain'];
        $repo = new CredentialRepository();
        if ($repo->findManaged($login) !== null) {
            throw new RuntimeException(t('ftp.exists', ['name' => $login]));
        }
        $id = $repo->createManaged((int) $website['id'], $host, $login, Crypto::encrypt($password), MailManager::hashPassword($password), $pfad);
        try {
            if (isset(self::sync()[$login])) {
                throw new RuntimeException(t('ftp.path_missing'));
            }
        } catch (RuntimeException $e) {
            $repo->delete($id);
            throw $e;
        }
        AuditLog::record('access_created', $login, 'FTP/SFTP');

        return $id;
    }

    /** @param array<string, mixed> $credential */
    public static function setPassword(array $credential, string $password): void
    {
        self::checkPassword($password);
        (new CredentialRepository())->setManagedPassword((int) $credential['id'], Crypto::encrypt($password), MailManager::hashPassword($password));
        self::sync();
        AuditLog::record('access_password', (string) $credential['username'], 'FTP/SFTP');
    }

    /** @param array<string, mixed> $credential */
    public static function delete(array $credential): void
    {
        (new CredentialRepository())->delete((int) $credential['id']);
        AuditLog::record('access_deleted', (string) $credential['username'], 'FTP/SFTP');
        // Ist der Dienst weg, gibt es nichts abzugleichen
        self::ready() && self::sync();
    }

    private static function checkPassword(string $password): void
    {
        if (!MailManager::validPassword($password)) {
            throw new RuntimeException(t('ftp.invalid_password', ['min' => (string) MailManager::MIN_PASSWORD]));
        }
    }

    /** @param array<string, mixed> $auftrag @return array<string, mixed> */
    private static function call(array $auftrag): array
    {
        return RootHelper::call(self::HELPER, $auftrag, 'ftp', self::ERRORS);
    }
}
