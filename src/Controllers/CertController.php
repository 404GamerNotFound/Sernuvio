<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\AcmeCheck;
use Sernuvio\Core\CertActions;
use Sernuvio\Core\CertManager;
use Sernuvio\Core\CustomerAccess;
use Sernuvio\Core\DnsRecords;
use Sernuvio\Core\DnsTemplates;
use Sernuvio\Core\PowerDns;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Core\VhostManager;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/** Zertifikate anfordern, erneuern und danach HTTPS scharf schalten. */
final class CertController
{
    public function request(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        $back = self::back($website);

        try {
            $ergebnis = CertActions::request($website, $manager, Input::text('email'));
            self::rememberChecks($ergebnis['website'], $ergebnis['checks']);
            CertActions::flash($ergebnis['messages']);
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect($back);
    }

    /**
     * Wildcard-Zertifikat (*.domain) per DNS-01 über den eigenen PowerDNS.
     * Voraussetzungen: Die Zone liegt auf diesem Server, gehört dem Konto, und die Domain
     * ist öffentlich an diesen Server delegiert. Der Helfer setzt den Prüfeintrag selbst.
     */
    public function requestWildcard(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        $domain = (string) $website['domain'];
        $back = self::back($website);

        try {
            if ($manager->hasUnfinishedJob($domain)) {
                throw new RuntimeException(t('cert.job_exists'));
            }
            $api = PowerDns::fromConfig();
            if ($api === null) {
                throw new RuntimeException(t('cert.wildcard_no_dns'));
            }
            $zonen = $api->zones();
            $zone = DnsRecords::zoneFor($domain, $zonen);
            if ($zone === null || !CustomerAccess::ownsZone($zone)) {
                throw new RuntimeException(t('cert.wildcard_no_zone', ['domain' => $domain]));
            }

            // Weitere Hostnamen, die *.domain nicht abdeckt, brauchen ebenfalls eine eigene Zone hier
            $namen = CertManager::wildcardNames($domain, Hosting::parseAliases((string) $website['aliases'], $domain));
            foreach ($namen['extra'] as $extra) {
                $extraZone = DnsRecords::zoneFor($extra, $zonen);
                if ($extraZone === null || !CustomerAccess::ownsZone($extraZone)) {
                    throw new RuntimeException(t('cert.wildcard_extra_zone', ['name' => $extra]));
                }
            }

            // Öffentliche Delegation prüfen, wenn die eigenen Nameserver bekannt sind
            $eigene = DnsTemplates::defaults((array) \Sernuvio\Core\App::config('dns', []), DnsTemplates::detected())['nameservers'];
            if ($eigene !== []) {
                $ns = [];
                foreach (@dns_get_record(rtrim($zone, '.'), DNS_NS) ?: [] as $eintrag) {
                    $ns[] = (string) ($eintrag['target'] ?? '');
                }
                if (!CertManager::delegatedTo($ns, $eigene)) {
                    throw new RuntimeException(t('cert.wildcard_not_delegated', [
                        'zone' => rtrim($zone, '.'),
                        'found' => $ns === [] ? '–' : implode(', ', $ns),
                        'own' => implode(', ', array_map(static fn (string $n): string => rtrim($n, '.'), $eigene)),
                    ]));
                }
            }

            $job = $manager->createJob('wildcard', $domain, $namen['extra'], '', Input::text('email'));
            $manager->startWorker($job);
            AuditLog::record('certificate_requested', '*.' . $domain);
            Flash::set('success', t('cert.wildcard_requested'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect($back);
    }

    public function check(array $params = []): void
    {
        [$website] = $this->open($params);
        if ($website === null) {
            return;
        }

        try {
            $checks = $this->checkWebsite($website);
            if (!AcmeCheck::passed($checks)) {
                [$neu, $hinweis] = CertActions::takeOver($website);
                if ($hinweis !== null) {
                    Flash::set('info', $hinweis);
                }
                if ($neu !== null) {
                    $this->checkWebsite($neu);
                }
            }
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }
        Response::redirect(self::back($website));
    }

    private function checkWebsite(array $website): array
    {
        unset($_SESSION['acme_check']);
        $checks = (new AcmeCheck())->run($website);
        self::rememberChecks($website, $checks);

        return $checks;
    }

    /** Ergebnis der Prüfung für die Anzeige im Reiter. */
    private static function rememberChecks(array $website, array $checks): void
    {
        $_SESSION['acme_check'] = [
            'website_id' => (int) $website['id'], 'root' => AcmeCheck::webroot($website),
            'names' => AcmeCheck::names($website), 'checked_at' => time(), 'checks' => $checks,
        ];
    }

    public function prepare(array $params = []): void
    {
        [$website] = $this->open($params);
        if ($website === null) {
            return;
        }
        if (!(bool) $website['vhost_managed'] || (bool) $website['ssl_enabled'] || $website['status'] !== 'active') {
            Flash::set('error', t('cert.prepare_unavailable'));
            Response::redirect(self::back($website));
        }

        try {
            $manager = new VhostManager();
            $manager->write($website);
            $result = $manager->apply();
            Flash::set($result['ok'] ? 'success' : 'error', t($result['ok'] ? 'cert.http_prepared' : 'flash.vhost_failed'));
            if ($result['output'] !== '') {
                Flash::set('output', mb_substr($result['output'], 0, 2000));
            }
        } catch (Throwable $exception) {
            Flash::set('error', $exception->getMessage());
        }
        Response::redirect(self::back($website));
    }

    public function renew(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        $back = self::back($website);

        try {
            if ($manager->hasUnfinishedJob((string) $website['domain'])) {
                throw new RuntimeException(t('cert.job_exists'));
            }
            $job = $manager->createJob('renew', (string) $website['domain'], [], '');
            $manager->startWorker($job);
            Flash::set('success', t('flash.cert_renewing'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect($back);
    }

    /**
     * Schaltet SSL ein, legt die Webserver-Konfiguration neu ab und wendet sie an.
     * Der letzte Schritt des Ablaufs, bewusst als ein Knopf statt automatisch.
     */
    public function activate(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        CertActions::flash(CertActions::activate($website, $manager)['messages']);
        Response::redirect(self::back($website));
    }

    private static function back(array $website): string
    {
        return '/websites/' . (int) $website['id'] . '?tab=ssl#sv-ssl';
    }

    /**
     * @return array{0: array<string, mixed>|null, 1: CertManager|null}
     */
    private function open(array $params): array
    {
        if (!CertManager::isEnabled()) {
            http_response_code(404);
            View::render('error', [
                'title' => t('error.title', ['code' => 404]),
                'code' => 404,
                'message' => t('cert.disabled'),
            ]);

            return [null, null];
        }

        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        // Nicht vorhanden und nicht erlaubt sehen gleich aus: sonst verriete
        // diese Seite, welche Webseiten es sonst noch gibt.
        if ($website === null || !FeatureAccess::canOperate($website, 'tls')) {
            http_response_code(404);
            View::render('error', [
                'title' => t('error.title', ['code' => 404]),
                'code' => 404,
                'message' => t('flash.website_not_found'),
            ]);

            return [null, null];
        }

        return [$website, new CertManager()];
    }
}
