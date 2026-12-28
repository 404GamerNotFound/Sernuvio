<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\CredentialRepository;
use Sernuvio\Repositories\CronRepository;
use Sernuvio\Repositories\GitRepository;
use Sernuvio\Repositories\WebsiteMirrorRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Sernuvio\Repositories\WebsiteServerRepository;
use Sernuvio\Repositories\WebsiteSyncRepository;
use RuntimeException;
use Throwable;

/**
 * Die Domain einer Webseite ändern.
 *
 * Systemkonto, Dienste und Datenbanken bleiben, sie hängen an SiteIsolation::origin(). Umbenannt wird der Ordner
 * <vhost_root>/<domain>, neu geschrieben die Webserver-Konfiguration. Bis die neue Domain ausgeliefert wird, führt
 * jeder Fehler zum alten Stand zurück. HTTPS braucht danach ein neues Zertifikat und ist so lange aus.
 */
final class WebsiteRename
{
    /** Der Datensatz nach der Änderung. Rein, für Tests. @param array<string, mixed> $site @return array<string, mixed> */
    public static function renamed(array $site, string $new, bool $keepAlias): array
    {
        $old = (string) $site['domain'];
        $aliases = array_values(array_diff(Hosting::parseAliases((string) $site['aliases'], $old), [$new, $old]));
        if ($keepAlias) {
            $aliases[] = $old;
        }
        $vorher = GitManager::websiteDir($old) . '/';
        $wurzel = (string) $site['document_root'];
        $site['origin_domain'] = SiteIsolation::origin($site);
        $site['domain'] = $new;
        $site['aliases'] = implode(' ', $aliases);
        $site['ssl_enabled'] = 0;
        if (str_starts_with($wurzel . '/', $vorher)) {
            $site['document_root'] = rtrim(GitManager::websiteDir($new) . '/' . substr($wurzel . '/', strlen($vorher)), '/');
        }

        return $site;
    }

    /** @return list<string> Hinweise, was noch zu tun ist */
    public static function run(array $site, string $new, bool $keepAlias): array
    {
        $id = (int) $site['id'];
        $old = (string) $site['domain'];
        $new = strtolower(trim($new));
        $namen = Hosting::parseAliases((string) $site['aliases'], $old);
        if (!Hosting::isValidHostname($new) || $new === $old) {
            throw new RuntimeException(t('flash.website_invalid'));
        }
        // Ein weiterer Name derselben Webseite darf zu ihrer Domain werden
        in_array($new, $namen, true) || HostedSite::assertDomainAvailable($new);
        if ((int) $site['vhost_managed'] !== 1 || trim((string) App::config('hosting.apply_command', '')) === '') {
            throw new RuntimeException(t('rename.external'));
        }
        if ((new WebsiteServerRepository())->forWebsite($id) !== [] || (new WebsiteSyncRepository())->forWebsite($id) !== []
            || (new WebsiteMirrorRepository())->byWebsite($id) !== null || WebsiteSqlite::info($old) !== null) {
            throw new RuntimeException(t('rename.synced'));
        }
        if (CmsInstaller::busy($id)) {
            throw new RuntimeException(t('cms.working'));
        }
        if (BackupManager::isEnabled() && (new BackupManager())->isRunning($id)) {
            throw new RuntimeException(t('websites.delete_backup_running'));
        }

        $neu = self::renamed($site, $new, $keepAlias);
        $von = GitManager::websiteDir($old);
        $nach = GitManager::websiteDir($new);
        // Liegt eine andere Webseite im selben Ordner, nähme die Umbenennung ihr die Dateien
        foreach ((new WebsiteRepository())->all() as $andere) {
            if ((int) $andere['id'] !== $id && str_starts_with((string) $andere['document_root'] . '/', $von . '/')) {
                throw new RuntimeException(t('rename.shared_folder', ['domain' => (string) $andere['domain']]));
            }
        }
        $ordner = is_dir($von) && !is_link($von);
        if ($ordner && file_exists($nach) && !@rmdir($nach)) {
            throw new RuntimeException(t('rename.folder_exists', ['path' => $nach]));
        }

        $vhosts = new VhostManager();
        $pool = FpmPool::enabled($site);
        $zurueck = static function () use ($vhosts, $site, $old, $new, $von, $nach, $ordner, $pool): void {
            try {
                $ordner && is_dir($nach) && !file_exists($von) && @rename($nach, $von);
                $pool && FpmPool::apply($site);
                $vhosts->remove($new);
                $vhosts->write($site);
                $vhosts->apply();
            } catch (Throwable $e) {
                error_log('Sernuvio: Domain ' . $old . ' ließ sich nicht zurückstellen: ' . $e->getMessage());
            }
        };
        if ($ordner && !@rename($von, $nach)) {
            throw new RuntimeException(t('rename.folder_failed', ['path' => $von]));
        }
        try {
            $fehler = $pool ? FpmPool::apply($neu) : null;
            if ($fehler !== null) {
                throw new RuntimeException($fehler);
            }
            $vhosts->remove($old);
            $vhosts->write($neu);
            $lauf = $vhosts->apply();
            if (!$lauf['ok']) {
                throw new RuntimeException(t('hosting.webserver_failed') . ' ' . mb_substr($lauf['output'], 0, 800));
            }
            (new WebsiteRepository())->rename($id, $neu);
        } catch (Throwable $error) {
            $zurueck();
            throw new RuntimeException($error->getMessage(), 0, $error);
        }

        // Ab hier gilt die neue Domain. Was jetzt scheitert, steht als Hinweis da
        $rest = [];
        foreach ([
            t('credentials.title') => static fn () => (new CredentialRepository())->renameDomain($id, $old, $new),
            t('website.tab_cron') => static fn () => (new CronRepository())->renameDomain($id, $old, $new),
            'Git' => static fn () => (new GitRepository())->moveTarget($id, $von, $nach),
            t('website.tab_ssl') => static fn () => CertManager::isEnabled() ? (new CertManager())->forgetDomain($old) : null,
            t('mail.setup') => static fn () => MailSetup::refresh(),
            // Die Protokolle der alten Domain bekäme sonst, wer sie später neu anlegt
            t('logs.title') => static fn () => LogManager::isEnabled() ? WebsiteRemoval::purge($old, false, '') : null,
            'WordPress' => static function () use ($neu, $old, $new): void {
                if (WordPress::available() && WordPress::detect($neu) !== null) {
                    WordPress::queueAsSystem($neu, 'wp-search-replace', [], ['from' => $old, 'to' => $new]);
                }
            },
        ] as $was => $schritt) {
            try {
                $schritt();
            } catch (Throwable $e) {
                $rest[] = t('rename.left', ['what' => (string) $was, 'message' => mb_substr(trim($e->getMessage()), 0, 400)]);
            }
        }
        AnalyticsImport::forget($old);
        if ((int) $site['ssl_enabled'] === 1) {
            (new WebsiteRepository())->setAutoSsl($id, true);
            $rest[] = t(AutoCertificate::isEnabled() ? 'rename.certificate_auto' : 'rename.certificate');
        }
        $rest[] = t('rename.check');

        return $rest;
    }
}
