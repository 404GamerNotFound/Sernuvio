<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\BackupRepository;
use Sernuvio\Repositories\CronRepository;
use Sernuvio\Repositories\SteamRepository;
use Sernuvio\Repositories\UptimeRepository;
use Throwable;

/**
 * Was gerade Aufmerksamkeit braucht, auf einen Blick: Übersicht, REST-API
 * (`GET /alerts`) und die Mitteilungen der iOS-App.
 *
 * Nur gespeicherte Stände, keine neue Messung und kein Netz: Die App fragt das
 * regelmäßig im Hintergrund ab. Empfehlungen zur Einrichtung gehören nicht
 * hierher (dafür SecurityAudit), sondern nur, was heute kaputt ist oder bald wird.
 *
 * `key` bleibt gleich, solange dasselbe Problem besteht. Daran erkennt die App,
 * was sie schon gemeldet hat.
 */
final class Alerts
{
    private const RANK = ['high' => 0, 'medium' => 1, 'low' => 2];

    /**
     * @param list<array<string, mixed>> $websites was das Konto sehen darf
     * @return list<array{key: string, level: string, title: string, detail: string, website_id: ?int, path: string}>
     */
    public static function collect(array $websites, bool $admin, int $userId): array
    {
        $aus = $admin && MonitorManager::isEnabled() ? self::server() : [];
        // Kommt die neue Version nachts von selbst, gibt es nichts zu tun
        if ($admin && ($neu = PanelUpdate::status())['available'] && PanelUpdate::autoInfo(time())['at'] === 0) {
            $aus[] = self::alert('panel-update:' . $neu['latest'], 'low', t('panel_update.alert', ['version' => $neu['latest']]), '', '/settings/update');
        }
        foreach ($admin ? ClusterOverview::failing(time()) : [] as $id => $name) {
            $aus[] = self::alert('server:' . $id, 'medium', t('alerts.server', ['name' => $name]), '', '/servers');
        }
        $eigene = [];
        foreach ($websites as $w) {
            // Ein zugewiesener Zugang macht noch nicht zuständig
            if ($w['status'] === 'active' && ($admin || (int) ($w['owner_id'] ?? 0) === $userId)) {
                $eigene[(int) $w['id']] = $w;
            }
        }

        foreach ([self::uptime(...), self::certificates(...), self::malware(...), self::jobs(...)] as $quelle) {
            try {
                $aus = [...$aus, ...$quelle($eigene)];
            } catch (Throwable $fehler) {
                // Eine fehlende Tabelle vor der Migration darf die Übersicht nicht kosten
                error_log('Hinweise: ' . $fehler->getMessage());
            }
        }
        foreach ($admin ? [] : CustomerNotices::current($userId, array_values($eigene)) as $anlass) {
            $aus[] = self::alert('quota:' . $anlass['key'], $anlass['stage'] === 2 ? 'high' : 'medium', CustomerNotices::text($anlass), '',
                $anlass['website'] === null ? '/websites' : '/websites/' . $anlass['website'], $anlass['website']);
        }
        $aus = [...$aus, ...Plugins::alerts(array_values($eigene), $admin)];
        usort($aus, static fn (array $a, array $b): int => self::RANK[$a['level']] <=> self::RANK[$b['level']]);

        return $aus;
    }

    /** @return array{key: string, level: string, title: string, detail: string, website_id: ?int, path: string} */
    private static function alert(string $key, string $level, string $title, string $detail, string $path, ?int $website = null): array
    {
        return ['key' => $key, 'level' => $level, 'title' => $title, 'detail' => $detail, 'website_id' => $website, 'path' => $path];
    }

    /** @return list<array<string, mixed>> */
    private static function server(): array
    {
        $aus = [];
        if (SystemMetrics::available()) {
            foreach ((new MonitorManager())->services() as $dienst) {
                // Ein Datenbankserver ist nicht Pflicht und würde ohne Installation dauernd gemeldet
                if (!$dienst['running'] && $dienst['id'] !== 'mysql') {
                    $aus[] = self::alert('service:' . $dienst['id'], 'high', t('alerts.service', ['name' => $dienst['name']]), '', '/settings/system');
                }
            }
        }
        $platte = (new SystemMetrics())->disk('/');
        if ($platte !== null && $platte['total'] > 0) {
            $prozent = (int) floor(100 * $platte['used'] / $platte['total']);
            if ($prozent >= 90) {
                $aus[] = self::alert('disk', $prozent >= 95 ? 'high' : 'medium', t('alerts.disk', ['percent' => $prozent]),
                    t('alerts.disk_free', ['free' => bytes_text((int) $platte['free'])]), '/settings/system');
            }
        }

        // Ist der Speicher der Maschinen voll, bleiben alle gleichzeitig stehen
        $voll = VmManager::ready() ? VmManager::poolPercent() : 0;
        if ($voll >= 85) {
            $aus[] = self::alert('vm-pool', $voll >= 95 ? 'high' : 'medium', t('alerts.vm_pool', ['percent' => $voll]), '', '/vms');
        }

        foreach (array_keys(MailManager::blocked(MailManager::sending(), time() - 86400)) as $adresse) {
            $web = str_starts_with((string) $adresse, 'web:');
            $wer = $web ? MailManager::senderName((string) $adresse, (new \Sernuvio\Repositories\WebsiteRepository())->all()) : (string) $adresse;
            $aus[] = self::alert('mail-limit:' . $adresse, 'medium', t($web ? 'alerts.mail_web_limit' : 'alerts.mail_limit', ['address' => $wer]),
                t($web ? 'alerts.mail_web_limit_detail' : 'alerts.mail_limit_detail'), '/mail');
        }

        $sicherung = ServerBackup::lastStatus();
        if ($sicherung !== null && $sicherung['configured']) {
            $was = ServerBackup::problem($sicherung, time());
            if ($was !== '') {
                $aus[] = self::alert('server-backup', 'high', t('alerts.server_backup_' . $was), mb_substr($sicherung['run']['error'], 0, 200), '/settings/server-backup');
            } elseif (!ServerBackup::recoverySaved($sicherung)) {
                // Ohne diese Datei ist die Sicherung nach einem Plattenausfall wertlos
                $aus[] = self::alert('server-backup-recovery', 'medium', t('alerts.server_backup_recovery'), '', '/settings/server-backup');
            }
        }

        // „failed“ heißt: fünfmal hintereinander abgestürzt, danach versucht es systemd nicht mehr
        foreach (array_keys(SteamManager::lastStates(), 'failed', true) as $id) {
            $server = (new SteamRepository())->find((int) $id);
            if ($server !== null) {
                $aus[] = self::alert('steam:' . $id, 'high', t('alerts.steam', ['name' => (string) $server['name']]), '', '/steam/' . $id);
            }
        }

        return $aus;
    }

    /** @param array<int, array<string, mixed>> $websites @return list<array<string, mixed>> */
    private static function uptime(array $websites): array
    {
        $aus = [];
        foreach ((new UptimeRepository())->allStates() as $id => $stand) {
            if (isset($websites[$id]) && $stand['state'] === 'down' && (int) $stand['enabled'] === 1) {
                $aus[] = self::alert('down:' . $id, 'high', t('alerts.down', ['domain' => (string) $websites[$id]['domain']]),
                    (string) $stand['last_error'], '/websites/' . $id, $id);
            }
        }

        return $aus;
    }

    /** @param array<int, array<string, mixed>> $websites @return list<array<string, mixed>> */
    private static function certificates(array $websites): array
    {
        $aus = [];
        $manager = new CertManager();
        foreach ($websites as $id => $w) {
            if (!(bool) $w['ssl_enabled'] || HostedSite::validKey($w['hosting_key'] ?? null)) {
                continue;
            }
            $stand = $manager->status((string) $w['domain']);
            if ($stand['state'] === 'expired') {
                $aus[] = self::alert('cert-expired:' . $id, 'high', t('alerts.cert_expired', ['domain' => (string) $w['domain']]), '', '/websites/' . $id, $id);
            } elseif ($stand['state'] === 'expiring') {
                $aus[] = self::alert('cert:' . $id, 'medium', t('alerts.cert_expiring', ['domain' => (string) $w['domain'],
                    'days' => max(0, (int) $stand['days_left'])]), '', '/websites/' . $id, $id);
            }
        }

        return $aus;
    }

    /** @param array<int, array<string, mixed>> $websites @return list<array<string, mixed>> */
    private static function malware(array $websites): array
    {
        $aus = [];
        foreach ($websites as $id => $w) {
            $stand = MalwareScan::brief($w);
            if ($stand['findings'] > 0) {
                $aus[] = self::alert('malware:' . $id, $stand['high'] > 0 ? 'high' : 'medium',
                    t('alerts.malware', ['domain' => (string) $w['domain'], 'count' => $stand['findings']]), '', '/websites/' . $id . '/malware', $id);
            }
        }

        return $aus;
    }

    /** @param array<int, array<string, mixed>> $websites @return list<array<string, mixed>> */
    private static function jobs(array $websites): array
    {
        $aus = [];
        foreach ((new BackupRepository())->lastFailed() as $z) {
            $id = (int) $z['website_id'];
            if (isset($websites[$id])) {
                $aus[] = self::alert('backup:' . $id, 'medium', t('alerts.backup', ['domain' => (string) $websites[$id]['domain']]),
                    mb_substr((string) $z['message'], 0, 200), '/websites/' . $id . '?tab=backups', $id);
            }
        }
        foreach ((new CronRepository())->failing() as $z) {
            $id = (int) $z['website_id'];
            if (isset($websites[$id])) {
                $aus[] = self::alert('cron:' . (int) $z['id'], 'medium', t('alerts.cron', ['name' => (string) $z['name']]),
                    (string) $websites[$id]['domain'], '/websites/' . $id . '?tab=cron', $id);
            }
        }

        return $aus;
    }
}
