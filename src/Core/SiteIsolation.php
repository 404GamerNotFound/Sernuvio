<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use FilesystemIterator;
use RuntimeException;
use Sernuvio\Repositories\CronRepository;
use Sernuvio\Repositories\GitRepository;
use Sernuvio\Repositories\WebsiteMirrorRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Sernuvio\Repositories\WebsiteServerRepository;
use Sernuvio\Repositories\WebsiteSyncRepository;
use Throwable;

final class SiteIsolation
{
    private const BASE = '/var/lib/sernuvio';

    /** Das Verzeichnis der Webseite, wie es im Chroot heißt. */
    public const CHROOT_SITE = '/site';
    private const HELPER = '/usr/local/sbin/sernuvio-site-isolation';

    public static function account(array $site): string
    {
        return 'svs_' . substr(hash('sha256', $site['id'] . ':' . self::origin($site)), 0, 20);
    }

    public static function root(array $site): string
    {
        return self::BASE . '/site-jails/' . self::account($site) . '/site';
    }

    /** Der Name, aus dem sich Konto, Ordner und Dienste ableiten. Er bleibt, wenn die Domain später geändert wird. */
    public static function origin(array $site): string
    {
        return (string) ($site['origin_domain'] ?? '') !== '' ? (string) $site['origin_domain'] : (string) $site['domain'];
    }

    public static function isPath(string $path): bool
    {
        return (bool) preg_match('#^/var/lib/sernuvio/site-jails/svs_[a-f0-9]{20}/site(?:/|$)#D', $path);
    }

    public static function isReserved(string $path): bool
    {
        $canonical = realpath($path);
        $base = self::BASE . '/site-jails';

        return $canonical === $base || str_starts_with((string) $canonical, $base . '/')
            || rtrim($path, '/') === $base || str_starts_with($path, $base . '/');
    }

    public static function enabled(array $site): bool
    {
        return (int) ($site['id'] ?? 0) > 0 && self::root($site) === $site['document_root'];
    }

    /**
     * Der Pfad, wie ihn *dieser* Betrachter sieht.
     *
     * Für eine isolierte Webseite ist das nicht derselbe wie auf dem Wirt.
     * Die sshd-Regel setzt `ChrootDirectory` auf das Jail, also landet der
     * Kunde beim Verbinden in dessen Wurzel und sieht sein Verzeichnis als
     * `/site` — `/var/lib/sernuvio/site-jails/svs_…/site` gibt es in seiner
     * Sitzung nicht. Zeigte das Panel ihm den Pfad des Wirts, würde jeder,
     * der ihn in seinen FTP-Client oder in eine Konfigurationsdatei kopiert,
     * ins Leere laufen — und das Panel hätte ihm den Fehler gezeigt.
     *
     * Ein Geheimnis ist der Pfad des Wirts nicht: das Konto `svs_…` ist
     * zugleich der SFTP-Benutzername, und die Grenze hängt am Chroot und an
     * den Rechten, nicht an Unkenntnis. Es geht um Brauchbarkeit, nicht um
     * Geheimhaltung. Administratoren arbeiten auf dem Wirt und bekommen
     * deshalb weiterhin den vollen Pfad.
     *
     * Ohne Isolation ist der Pfad des Wirts auch der des Kunden; dann ändert
     * sich hier nichts.
     *
     * @param array<string, mixed> $site
     */
    public static function displayRoot(array $site): string
    {
        $wirt = (string) ($site['document_root'] ?? '');

        // `enabled()` leitet das Konto aus Kennung **und** Domain ab. Fehlt
        // die Domain im übergebenen Datensatz, ist die Frage nicht
        // beantwortbar — dann lieber den Pfad des Wirts zeigen als eine
        // Warnung zu erzeugen und beiläufig „nicht isoliert" zu behaupten.
        if ($wirt === '' || (string) ($site['domain'] ?? '') === ''
            || Auth::isAdmin() || !self::enabled($site)) {
            return $wirt;
        }

        return self::CHROOT_SITE;
    }

    /**
     * Ist der angezeigte Pfad ein anderer als der auf dem Wirt?
     *
     * Die Oberfläche hängt daran einen Satz, damit niemand rätselt, warum
     * dort `/site` steht und nicht das, was er im Dateimanager sieht.
     *
     * @param array<string, mixed> $site
     */
    public static function pathIsChrooted(array $site): bool
    {
        $wirt = (string) ($site['document_root'] ?? '');

        return $wirt !== '' && self::displayRoot($site) !== $wirt;
    }

    public static function available(): bool
    {
        return is_readable('/etc/sernuvio/site-isolation.ini') && is_executable(self::HELPER);
    }

    public static function acmeRoot(array $site): string
    {
        return self::BASE . '/site-acme/' . self::account($site);
    }

    public static function socket(array $site): string
    {
        return '/run/sernuvio-' . self::account($site) . '/php.sock';
    }

    public static function cmsRoot(array $site): string
    {
        return self::BASE . '/site-cms/' . self::account($site);
    }

    public static function keys(array $site): array
    {
        $lines = @file(self::BASE . '/site-auth/' . self::account($site) . '/authorized_keys', FILE_IGNORE_NEW_LINES);
        $keys = [];
        foreach ($lines ?: [] as $line) {
            if (!str_starts_with($line, 'restrict ssh-ed25519 ')) {
                continue;
            }
            $key = substr($line, strlen('restrict ssh-ed25519 '));
            $hash = hash('sha256', (string) base64_decode($key, true), true);
            $keys[$key] = 'SHA256:' . rtrim(base64_encode($hash), '=');
        }

        return $keys;
    }

    public static function key(string $input): string
    {
        if (!preg_match('/^ssh-ed25519[ \t]+([A-Za-z0-9+\/]{68})(?:[ \t]+[^\r\n]*)?$/D', trim($input), $match)) {
            throw new RuntimeException(t('isolation.invalid_key'));
        }
        $decoded = base64_decode($match[1], true);
        if ($decoded === false || !str_starts_with($decoded, pack('N', 11) . 'ssh-ed25519' . pack('N', 32))) {
            throw new RuntimeException(t('isolation.invalid_key'));
        }

        return $match[1];
    }

    public function enable(array $site): void
    {
        if (self::enabled($site)) {
            return;
        }
        if (!self::available()) {
            throw new RuntimeException(t('isolation.unavailable'));
        }
        $id = (int) $site['id'];
        if (!(bool) $site['vhost_managed'] || $site['status'] !== 'suspended') {
            throw new RuntimeException(t('isolation.suspend_first'));
        }
        if ((new WebsiteServerRepository())->forWebsite($id) !== []
            || (new WebsiteSyncRepository())->forWebsite($id) !== []
            || (new WebsiteMirrorRepository())->byWebsite($id) !== null) {
            throw new RuntimeException(t('isolation.local_only'));
        }
        if ((new GitRepository())->forWebsite($id) !== null) {
            throw new RuntimeException(t('isolation.disconnect_git'));
        }
        if (WebsiteSqlite::info((string) $site['domain']) !== null) {
            throw new RuntimeException(t('sqlite.legacy_isolation'));
        }
        foreach ((new CronRepository())->forWebsite($id) as $task) {
            if ($task['type'] === 'script' && ((bool) $task['enabled'] || !empty($task['running_since']))) {
                throw new RuntimeException(t('isolation.script'));
            }
        }

        $source = realpath((string) $site['document_root']);
        $root = self::root($site);
        if ($source === false || !is_dir($source) || self::isReserved($source)
            || !str_starts_with($source, '/')
            || str_starts_with($root . '/', rtrim($source, '/') . '/')) {
            throw new RuntimeException(t('isolation.copy_failed'));
        }

        $version = Hosting::phpVersion((string) $site['php_version']);
        $vhosts = new VhostManager();
        $vhosts->write($site);
        $this->apply($vhosts);

        $this->run($site, 'prepare', ['version' => $version]);
        $entries = new FilesystemIterator($root);
        if ($entries->valid()) {
            throw new RuntimeException(t('isolation.target_occupied'));
        }

        $staged = $site;
        $staged['document_root'] = $root;
        $staged['php_version'] = $version;
        $sqliteSwitched = false;
        try {
            $this->copyTree($source, $root);
            $vhosts->write($staged);
            $this->apply($vhosts);
            $sqliteSwitched = true;
            $this->run($site, 'sqlite-prepare', ['isolated' => true]);
            (new WebsiteRepository())->activateIsolation($id, (string) $site['document_root'], $root, $version);
        } catch (Throwable $error) {
            $backups = new BackupManager();
            foreach (new FilesystemIterator($root) as $entry) {
                $backups->removeTree($entry->getPathname());
            }
            try {
                try {
                    if ($sqliteSwitched) {
                        $this->run($site, 'sqlite-prepare', ['isolated' => false]);
                    }
                } finally {
                    $vhosts->write($site);
                    $this->apply($vhosts);
                }
            } catch (Throwable $rollbackError) {
                throw new RuntimeException($error->getMessage() . "\n" . $rollbackError->getMessage(), 0, $error);
            }

            throw $error;
        }
    }

    public function run(array $site, string $action, array $extra = []): void
    {
        $request = ['action' => $action, 'id' => (int) $site['id'], 'domain' => self::origin($site)] + $extra;
        // Großzügige Frist: beim Umstellen setzt der Helfer Besitz und Rechte
        // für das ganze Verzeichnis, und das dauert bei vielen Dateien.
        $ergebnis = ProcessRunner::helper(self::HELPER, $request, 1800, t('isolation.unavailable'));
        if ($ergebnis['code'] === -1) {
            throw new RuntimeException(t('isolation.unavailable'));
        }
        if ($ergebnis['code'] !== 0) {
            throw new RuntimeException(t('isolation.operation_failed') . ' ' . $ergebnis['output']);
        }
    }

    private function copyTree(string $source, string $target): void
    {
        foreach (new FilesystemIterator($source) as $entry) {
            $destination = $target . '/' . $entry->getFilename();
            if ($entry->isLink()) {
                throw new RuntimeException(t('isolation.symlink', ['name' => $entry->getFilename()]));
            }
            if ($entry->isDir()) {
                if (!mkdir($destination, 02770)) {
                    throw new RuntimeException(t('isolation.copy_failed'));
                }
                $this->copyTree($entry->getPathname(), $destination);
            } elseif (!$entry->isFile() || !copy($entry->getPathname(), $destination) || !chmod($destination, 0660)) {
                throw new RuntimeException(t('isolation.copy_failed'));
            }
        }
    }

    private function apply(VhostManager $vhosts): void
    {
        $result = $vhosts->apply();
        if (!$result['ok']) {
            throw new RuntimeException(t('isolation.operation_failed') . ' ' . $result['output']);
        }
    }
}
