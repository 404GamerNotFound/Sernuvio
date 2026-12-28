<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Zertifikate für Webseiten auf einem Hosting-Knoten.
 *
 * Zwei Seiten in einer Klasse. Auf dem **Knoten** laufen die Methoden mit der
 * lokalen Webseite: sie tun dasselbe wie der CertController, nur ohne
 * Oberfläche — prüfen, Auftrag ablegen, HTTPS scharf schalten. certbot, der
 * Helfer und die Statusdateien bleiben dort, wo die Webseite liegt; deshalb
 * erneuert certbot auf dem Knoten auch ohne Zutun des Hauptservers.
 *
 * Auf dem **Hauptserver** bringt normalize() die Antwort des Knotens in genau
 * die Form, die die Vorlage ssl/panel.php erwartet. Der Knoten ist über den
 * festgehaltenen TLS-Schlüssel vertrauenswürdig, aber eine Vorlage soll nicht
 * an einem fehlenden Feld oder einem falschen Typ zerbrechen, wenn Haupt- und
 * Knotenstand nach einem halben Rollout auseinanderliegen.
 */
final class HostedCertificates
{
    /** So viel Protokoll je Auftrag reist mit; der Rest bleibt auf dem Knoten. */
    public const LOG_LIMIT = 6000;

    public const OPERATIONS = ['cert-status', 'cert-check', 'cert-prepare', 'cert-request', 'cert-renew', 'cert-activate'];

    // --- Knoten ---------------------------------------------------------

    /** @return array<string, mixed> */
    public static function perform(array $site, string $operation, array $input): array
    {
        if (!CertManager::isEnabled()) {
            throw new RuntimeException(t('cert.disabled'));
        }
        if ($site['status'] !== 'active') {
            throw new RuntimeException(t('hosting.feature_pending'));
        }
        $checks = null;

        switch ($operation) {
            case 'cert-status':
                break;
            case 'cert-check':
                $checks = (new AcmeCheck())->run($site);
                break;
            case 'cert-prepare':
                self::prepare($site);
                break;
            case 'cert-request':
                $checks = self::request($site, is_string($input['email'] ?? null) ? trim($input['email']) : '');
                break;
            case 'cert-renew':
                self::renew($site);
                break;
            case 'cert-activate':
                self::activate($site);
                $site = (new WebsiteRepository())->find((int) $site['id']) ?? $site;
                break;
            default:
                throw new RuntimeException(t('hosting.invalid_request'));
        }

        return self::snapshot($site, $checks);
    }

    /** Was die Oberfläche des Hauptservers für den SSL-Reiter braucht. @return array<string, mixed> */
    public static function snapshot(array $site, ?array $checks = null): array
    {
        $manager = new CertManager();
        $domain = (string) $site['domain'];
        $needed = AcmeCheck::names($site);
        $status = $manager->status($domain);
        $webroot = AcmeCheck::webroot($site);
        $jobs = [];
        foreach ($manager->jobs($domain) as $job) {
            $log = (string) ($job['log'] ?? '');
            $jobs[] = [
                'id' => (string) ($job['id'] ?? ''),
                'action' => (string) ($job['action'] ?? ''),
                'status' => (string) ($job['status'] ?? ''),
                'created_at' => (string) ($job['created_at'] ?? ''),
                // Das Ende: dort steht, warum certbot aufgegeben hat
                'log' => strlen($log) > self::LOG_LIMIT ? '…' . substr($log, -self::LOG_LIMIT) : $log,
            ];
        }
        $vhosts = new VhostManager();
        try {
            $vhostCurrent = $vhosts->status($site) === VhostManager::STATUS_CURRENT;
        } catch (Throwable) {
            $vhostCurrent = false;
        }

        return [
            'cert' => $status,
            'needed' => $needed,
            'covers' => $manager->covers($status, $needed),
            'jobs' => $jobs,
            'busy' => $manager->hasUnfinishedJob($domain),
            'root_allowed' => AcmeCheck::rootAllowed($webroot),
            'document_root_exists' => is_dir((string) $site['document_root']),
            'vhost_managed' => (bool) $site['vhost_managed'],
            'vhost_ready' => (bool) $site['vhost_managed'] && $vhostCurrent,
            'ssl_enabled' => (bool) $site['ssl_enabled'],
            'document_root' => (string) $site['document_root'],
            'checks' => $checks,
        ];
    }

    /** Den Server-Block ohne SSL neu ablegen, damit der Prüfpfad erreichbar ist. */
    private static function prepare(array $site): void
    {
        if (!(bool) $site['vhost_managed'] || (bool) $site['ssl_enabled']) {
            throw new RuntimeException(t('cert.prepare_unavailable'));
        }
        $vhosts = new VhostManager();
        $vhosts->write($site);
        if (!$vhosts->apply()['ok']) {
            throw new RuntimeException(t('flash.vhost_failed'));
        }
    }

    /** @return list<array<string, mixed>> das Ergebnis der Prüfung, auch wenn sie scheitert */
    private static function request(array $site, string $email): array
    {
        $manager = new CertManager();
        $domain = (string) $site['domain'];
        if ($manager->hasUnfinishedJob($domain)) {
            throw new RuntimeException(t('cert.job_exists'));
        }
        $checks = (new AcmeCheck())->run($site);
        if (!AcmeCheck::passed($checks)) {
            return $checks;
        }
        $job = $manager->createJob('issue', $domain, Hosting::parseAliases((string) $site['aliases'], $domain),
            AcmeCheck::webroot($site), $email);
        $manager->startWorker($job);

        return $checks;
    }

    private static function renew(array $site): void
    {
        $manager = new CertManager();
        $domain = (string) $site['domain'];
        if ($manager->status($domain)['state'] === 'none') {
            throw new RuntimeException(t('flash.cert_not_usable'));
        }
        if ($manager->hasUnfinishedJob($domain)) {
            throw new RuntimeException(t('cert.job_exists'));
        }
        $manager->startWorker($manager->createJob('renew', $domain, [], ''));
    }

    /** Wie CertController::activate: erst anwenden, dann speichern, sonst zurück. */
    private static function activate(array $site): void
    {
        $manager = new CertManager();
        $domain = (string) $site['domain'];
        $status = $manager->status($domain);
        if (!(bool) $site['vhost_managed'] || !in_array($status['state'], ['valid', 'expiring'], true)
            || !$manager->covers($status, AcmeCheck::names($site))) {
            throw new RuntimeException(t('flash.cert_not_usable'));
        }
        if ((bool) $site['ssl_enabled']) {
            return;
        }

        $vhosts = new VhostManager();
        $file = $vhosts->stagedPath($domain);
        $previous = is_file($file) ? file_get_contents($file) : null;
        $applied = false;
        $saved = false;
        try {
            $vhosts->write(array_replace($site, ['ssl_enabled' => true]));
            $applied = $vhosts->apply()['ok'];
            if (!$applied) {
                throw new RuntimeException(t('flash.vhost_failed'));
            }
            (new WebsiteRepository())->setSslEnabled((int) $site['id']);
            $saved = true;
            WordPress::useHttps($site);
        } finally {
            if (!$saved) {
                if (is_string($previous)) {
                    file_put_contents($file, $previous, LOCK_EX);
                } else {
                    $vhosts->remove($domain);
                }
                if ($applied) {
                    $vhosts->apply();
                }
            }
        }
    }

    // --- Hauptserver ----------------------------------------------------

    /**
     * Die Antwort des Knotens in feste Form bringen.
     *
     * @return array{cert: array<string, mixed>, needed: list<string>, covers: bool, jobs: list<array<string, string>>,
     *     busy: bool, root_allowed: bool, document_root_exists: bool, vhost_managed: bool, vhost_ready: bool,
     *     ssl_enabled: bool, document_root: string, checks: ?list<array<string, mixed>>}
     */
    public static function normalize(array $data): array
    {
        $cert = is_array($data['cert'] ?? null) ? $data['cert'] : [];
        $state = in_array($cert['state'] ?? null, ['none', 'valid', 'expiring', 'expired'], true) ? $cert['state'] : 'none';
        $strings = static fn (mixed $list): array => is_array($list)
            ? array_values(array_filter($list, 'is_string')) : [];
        $optional = static fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;

        $jobs = [];
        foreach (is_array($data['jobs'] ?? null) ? $data['jobs'] : [] as $job) {
            if (!is_array($job)) {
                continue;
            }
            $jobs[] = [
                // Wird zur Element-Kennung im HTML: nur, was dort harmlos ist
                'id' => preg_replace('/[^A-Za-z0-9-]/', '', (string) ($job['id'] ?? '')),
                'action' => in_array($job['action'] ?? null, CertManager::ACTIONS, true) ? $job['action'] : 'issue',
                'status' => in_array($job['status'] ?? null, [CertManager::JOB_PENDING, CertManager::JOB_RUNNING,
                    CertManager::JOB_DONE, CertManager::JOB_FAILED], true) ? $job['status'] : CertManager::JOB_PENDING,
                'created_at' => is_string($job['created_at'] ?? null) ? $job['created_at'] : '',
                'log' => is_string($job['log'] ?? null) ? $job['log'] : '',
            ];
        }

        $checks = null;
        if (is_array($data['checks'] ?? null)) {
            $checks = [];
            foreach ($data['checks'] as $check) {
                if (!is_array($check) || !is_string($check['host'] ?? null)) {
                    continue;
                }
                $checks[] = [
                    'host' => $check['host'],
                    'address' => is_string($check['address'] ?? null) ? $check['address'] : '',
                    'status' => is_string($check['status'] ?? null) ? $check['status'] : 'connection',
                    'code' => is_int($check['code'] ?? null) ? $check['code'] : 0,
                    'location' => is_string($check['location'] ?? null) ? $check['location'] : '',
                    'reason' => is_string($check['reason'] ?? null) ? $check['reason'] : '',
                ];
            }
        }

        return [
            'cert' => [
                'state' => $state,
                'domains' => $strings($cert['domains'] ?? null),
                'expires_at' => $state === 'none' ? null : $optional($cert['expires_at'] ?? null),
                'days_left' => is_int($cert['days_left'] ?? null) ? $cert['days_left'] : null,
                'issuer' => $optional($cert['issuer'] ?? null),
                'checked_at' => $optional($cert['checked_at'] ?? null),
            ],
            'needed' => $strings($data['needed'] ?? null),
            'covers' => ($data['covers'] ?? false) === true,
            'jobs' => $jobs,
            'busy' => ($data['busy'] ?? false) === true,
            'root_allowed' => ($data['root_allowed'] ?? false) === true,
            'document_root_exists' => ($data['document_root_exists'] ?? false) === true,
            'vhost_managed' => ($data['vhost_managed'] ?? false) === true,
            'vhost_ready' => ($data['vhost_ready'] ?? false) === true,
            'ssl_enabled' => ($data['ssl_enabled'] ?? false) === true,
            'document_root' => is_string($data['document_root'] ?? null) ? $data['document_root'] : '',
            'checks' => $checks,
        ];
    }
}
