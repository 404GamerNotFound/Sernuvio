<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Auth;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\HostedProtection;
use Sernuvio\Core\HostedRouting;
use Sernuvio\Core\HostedSite;
use Sernuvio\Core\Input;
use Sernuvio\Core\ProtectionManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Regeln im Server-Block einer Webseite auf einem Hosting-Knoten:
 * geschützte Verzeichnisse (Reiter „Schutz“, Recht `protection` wie lokal)
 * und Weiterleitungen samt Hotlink-Schutz und Fehlerseiten (eigener Reiter,
 * wie lokal nur für Administratoren).
 */
final class HostedRulesController
{
    public static function protectionAvailable(array $site): bool
    {
        return ProtectionManager::isEnabled() && self::remote($site) && FeatureAccess::onWebsite($site, 'protection');
    }

    public static function routingAvailable(array $site): bool
    {
        return self::remote($site) && Auth::isAdmin();
    }

    /** @return array{protected: ?array<string, mixed>, protectedError: ?string, protectedReadonly: bool} */
    public static function protectionPanel(array $site): array
    {
        try {
            return ['protected' => HostedProtection::normalize(ClusterHosting::request($site, 'protect-status', [], 3, 12)),
                'protectedError' => null, 'protectedReadonly' => !FeatureAccess::canOperate($site, 'protection')];
        } catch (RuntimeException $error) {
            return ['protected' => null, 'protectedError' => $error->getMessage(), 'protectedReadonly' => true];
        }
    }

    /** @return array{routing: ?array<string, mixed>, routingError: ?string} */
    public static function routingPanel(array $site): array
    {
        try {
            return ['routing' => HostedRouting::normalize(ClusterHosting::request($site, 'routing-status', [], 3, 12)),
                'routingError' => null];
        } catch (RuntimeException $error) {
            return ['routing' => null, 'routingError' => $error->getMessage()];
        }
    }

    // --- Geschützte Verzeichnisse --------------------------------------

    public function protectStore(array $params = []): void
    {
        $this->protection($params, 'protect-store', static fn (): array => ['path' => Input::text('path'),
            'realm' => Input::text('realm'), 'username' => Input::text('username'), 'password' => Input::raw('password')],
            'flash.protection_created', ['path' => ProtectionManager::normalize(Input::text('path'))]);
    }

    public function protectRealm(array $params = []): void
    {
        $this->protection($params, 'protect-realm', static fn (): array => ['dir' => (int) ($params['dir'] ?? 0),
            'realm' => Input::text('realm')], 'flash.protection_updated');
    }

    public function protectDelete(array $params = []): void
    {
        $this->protection($params, 'protect-delete', static fn (): array => ['dir' => (int) ($params['dir'] ?? 0)],
            'flash.protection_updated');
    }

    public function protectUserAdd(array $params = []): void
    {
        $this->protection($params, 'protect-user-add', static fn (): array => ['dir' => (int) ($params['dir'] ?? 0),
            'username' => Input::text('username'), 'password' => Input::raw('password')],
            'flash.protection_user_added', ['name' => Input::text('username')]);
    }

    public function protectUserPassword(array $params = []): void
    {
        $this->protection($params, 'protect-user-password', static fn (): array => ['dir' => (int) ($params['dir'] ?? 0),
            'user' => (int) ($params['user'] ?? 0), 'password' => Input::raw('password')], 'flash.protection_updated');
    }

    public function protectUserDelete(array $params = []): void
    {
        $this->protection($params, 'protect-user-delete', static fn (): array => ['dir' => (int) ($params['dir'] ?? 0),
            'user' => (int) ($params['user'] ?? 0)], 'flash.protection_updated');
    }

    // --- Weiterleitungen, Hotlink-Schutz, Fehlerseiten ------------------

    public function redirectStore(array $params = []): void
    {
        $this->routing($params, 'routing-redirect-add', static fn (): array => ['source_path' => Input::text('source_path'),
            'target_url' => Input::text('target_url'), 'status_code' => Input::int('status_code')],
            'flash.redirect_created', ['path' => ProtectionManager::normalize(Input::text('source_path'))]);
    }

    public function redirectDelete(array $params = []): void
    {
        $this->routing($params, 'routing-redirect-delete', static fn (): array => ['redirect' => (int) ($params['redirect'] ?? 0)],
            'flash.protection_updated');
    }

    public function hotlink(array $params = []): void
    {
        $this->routing($params, 'routing-hotlink', static fn (): array => ['enabled' => Input::bool('enabled'),
            'allowed_hosts' => Input::text('allowed_hosts')], 'flash.hotlink_saved');
    }

    public function errorPage(array $params = []): void
    {
        $code = (int) ($params['code'] ?? 0);
        $this->routing($params, 'routing-error-page', static fn (): array => ['code' => $code, 'html' => Input::raw('html')],
            'flash.error_page_saved', ['code' => $code]);
    }

    public function errorPageDelete(array $params = []): void
    {
        $code = (int) ($params['code'] ?? 0);
        $this->routing($params, 'routing-error-page-delete', static fn (): array => ['code' => $code],
            'flash.error_page_removed', ['code' => $code]);
    }

    // --- Innereien ------------------------------------------------------

    private static function remote(array $site): bool
    {
        return $site['hosting_server_id'] !== null && $site['status'] === 'active'
            && HostedSite::validKey($site['hosting_key'] ?? null)
            && isset(ClusterHosting::nodes()[(int) $site['hosting_server_id']]);
    }

    /** @param callable(): array<string, mixed> $arguments */
    private function protection(array $params, string $operation, callable $arguments, string $success, array $replace = []): void
    {
        $this->send($params, $operation, $arguments, $success, $replace, 'protected',
            static fn (array $site): bool => self::protectionAvailable($site) && FeatureAccess::canOperate($site, 'protection'));
    }

    /** @param callable(): array<string, mixed> $arguments */
    private function routing(array $params, string $operation, callable $arguments, string $success, array $replace = []): void
    {
        $this->send($params, $operation, $arguments, $success, $replace, 'routing',
            static fn (array $site): bool => self::routingAvailable($site));
    }

    /**
     * @param callable(): array<string, mixed> $arguments
     * @param callable(array<string, mixed>): bool $allowed
     */
    private function send(array $params, string $operation, callable $arguments, string $success, array $replace,
        string $tab, callable $allowed): void
    {
        $lock = ClusterHosting::lock();
        $site = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        if ($site === null || !$allowed($site)) {
            http_response_code(404);
            View::render('error', ['title' => t('error.title', ['code' => 404]), 'code' => 404,
                'message' => t('flash.website_not_found')]);
            return;
        }
        try {
            $result = ClusterHosting::request($site, $operation, $arguments());
            Flash::set('success', t($success, $replace));
            if (is_string($result['notice'] ?? null) && $result['notice'] !== '') {
                Flash::set('success', $result['notice']);
            }
            // Gespeichert, aber der Webserver hat die neue Konfiguration nicht genommen
            if (is_string($result['warning'] ?? null) && $result['warning'] !== '') {
                Flash::set('error', $result['warning']);
            }
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
        }
        unset($lock);
        Response::redirect('/websites/' . (int) $site['id'] . '?tab=' . $tab);
    }
}
