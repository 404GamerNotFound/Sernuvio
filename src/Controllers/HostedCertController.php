<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AcmeCheck;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\HostedCertificates;
use Sernuvio\Core\HostedSite;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Der SSL-Reiter für Webseiten auf einem Hosting-Knoten.
 *
 * Dieselbe Vorlage wie lokal (ssl/panel.php), dieselben Schritte — nur dass
 * jeder Knopf zu einem signierten Auftrag an den Knoten wird. Das Hauptpanel
 * hält keinen eigenen Zertifikatsstand: es fragt bei jedem Aufruf nach. Einzig
 * websites.ssl_enabled wird nachgezogen, damit Liste und Kopfzeile auf https
 * verlinken.
 */
final class HostedCertController
{
    /** Ergebnis der letzten HTTP-Prüfung, so lange gilt es in der Sitzung. */
    private const CHECK_TTL = 900;

    /** Darf der Reiter erscheinen? Nur für aktive Webseiten auf einem eingerichteten Knoten. */
    public static function available(array $site): bool
    {
        return $site['hosting_server_id'] !== null && $site['status'] === 'active'
            && HostedSite::validKey($site['hosting_key'] ?? null)
            && isset(ClusterHosting::nodes()[(int) $site['hosting_server_id']])
            && FeatureAccess::onWebsite($site, 'tls');
    }

    /**
     * Stand für die Detailseite. Kurze Geduld: ein abgeschalteter Knoten soll
     * die Seite nicht eine halbe Minute aufhalten.
     *
     * @return array{ssl: ?array<string, mixed>, sslError: ?string, sslReadonly: bool}
     */
    public static function panel(array $site): array
    {
        try {
            $ssl = HostedCertificates::normalize(ClusterHosting::request($site, 'cert-status', [], 3, 12));
            self::syncFlag($site, $ssl);
            $ssl['checks'] = self::rememberedChecks($site, $ssl['needed']);

            return ['ssl' => $ssl, 'sslError' => null, 'sslReadonly' => !FeatureAccess::canOperate($site, 'tls')];
        } catch (RuntimeException $error) {
            return ['ssl' => null, 'sslError' => $error->getMessage(), 'sslReadonly' => true];
        }
    }

    public function check(array $params = []): void
    {
        $this->run($params, function (array $site): void {
            $ssl = $this->send($site, 'cert-check');
            if (!AcmeCheck::passed($ssl['checks'] ?? [])) {
                Flash::set('error', t('cert.check_failed'));
            }
        });
    }

    public function prepare(array $params = []): void
    {
        $this->run($params, function (array $site): void {
            $this->send($site, 'cert-prepare');
            Flash::set('success', t('cert.http_prepared'));
        });
    }

    public function request(array $params = []): void
    {
        $this->run($params, function (array $site): void {
            $ssl = $this->send($site, 'cert-request', ['email' => Input::text('email')]);
            if (!AcmeCheck::passed($ssl['checks'] ?? [])) {
                Flash::set('error', t('cert.check_failed'));
                return;
            }
            AuditLog::record('certificate_requested', (string) $site['domain']);
            Flash::set('success', t('flash.cert_requested'));
        });
    }

    public function renew(array $params = []): void
    {
        $this->run($params, function (array $site): void {
            $this->send($site, 'cert-renew');
            Flash::set('success', t('flash.cert_renewing'));
        });
    }

    public function activate(array $params = []): void
    {
        $this->run($params, function (array $site): void {
            $ssl = $this->send($site, 'cert-activate');
            Flash::set($ssl['ssl_enabled'] ? 'success' : 'error', t($ssl['ssl_enabled'] ? 'flash.cert_activated' : 'flash.vhost_failed'));
        });
    }

    /** @param callable(array<string, mixed>): void $action */
    private function run(array $params, callable $action): void
    {
        $lock = ClusterHosting::lock();
        $site = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        // Nicht vorhanden und nicht erlaubt sehen gleich aus
        if ($site === null || !self::available($site) || !FeatureAccess::canOperate($site, 'tls')) {
            http_response_code(404);
            View::render('error', ['title' => t('error.title', ['code' => 404]), 'code' => 404,
                'message' => t('flash.website_not_found')]);
            return;
        }
        try {
            $action($site);
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
        }
        unset($lock);
        Response::redirect('/websites/' . (int) $site['id'] . '?tab=ssl');
    }

    /** @return array<string, mixed> */
    private function send(array $site, string $operation, array $arguments = []): array
    {
        $ssl = HostedCertificates::normalize(ClusterHosting::request($site, $operation, $arguments));
        self::syncFlag($site, $ssl);
        if ($ssl['checks'] !== null) {
            $_SESSION['hosted_acme_check'] = [
                'website_id' => (int) $site['id'], 'names' => $ssl['needed'],
                'checked_at' => time(), 'checks' => $ssl['checks'],
            ];
        }

        return $ssl;
    }

    /** @return list<array<string, mixed>> */
    private static function rememberedChecks(array $site, array $needed): array
    {
        $check = $_SESSION['hosted_acme_check'] ?? [];

        return is_array($check) && ($check['website_id'] ?? null) === (int) $site['id']
            && ($check['names'] ?? null) === $needed && (int) ($check['checked_at'] ?? 0) >= time() - self::CHECK_TTL
            && is_array($check['checks'] ?? null) ? $check['checks'] : [];
    }

    /** Der Knoten ist maßgeblich. Nachgezogen wird nur das Einschalten; ausgeschaltet wird dort nie über diesen Weg. */
    private static function syncFlag(array $site, array $ssl): void
    {
        if ($ssl['ssl_enabled'] && !(bool) $site['ssl_enabled']) {
            (new WebsiteRepository())->setSslEnabled((int) $site['id']);
        }
    }
}
