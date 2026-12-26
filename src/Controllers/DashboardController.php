<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\Alerts;
use Sernuvio\Core\Auth;
use Sernuvio\Core\MalwareScan;
use Sernuvio\Core\MonitorManager;
use Sernuvio\Core\SecurityAudit;
use Sernuvio\Core\ServerOverview;
use Sernuvio\Core\UsageReport;
use Sernuvio\Core\View;
use Sernuvio\Core\WordPress;
use Sernuvio\Repositories\CredentialRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;

final class DashboardController
{
    public function index(array $params = []): void
    {
        $websites = new WebsiteRepository();
        $credentials = new CredentialRepository();
        $userId = (int) Auth::id();
        $isAdmin = Auth::isAdmin();

        $visibleWebsites = $isAdmin ? $websites->all() : $websites->allForUser($userId);

        View::render('dashboard', [
            'title' => t('dashboard.title'),
            'breadcrumb' => [],
            'websites' => $visibleWebsites,
            'websiteCount' => count($visibleWebsites),
            'credentialCount' => $isAdmin ? $credentials->count() : $credentials->countForUser($userId),
            'userCount' => $isAdmin ? (new UserRepository())->count() : null,
            'sslCount' => count(array_filter($visibleWebsites, static fn (array $w): bool => (bool) $w['ssl_enabled'])),
            'alerts' => Alerts::collect($visibleWebsites, $isAdmin, $userId),
            'usageNotice' => $isAdmin && UsageReport::notice(time()),
            'care' => self::care($visibleWebsites, $isAdmin),
            'serverOverview' => $isAdmin && MonitorManager::isEnabled() ? ServerOverview::current() : null,
        ]);
    }

    /**
     * Pflege auf einen Blick: offene WordPress-Aktualisierungen, Schadcode-Funde
     * und — für Administratoren — die Ampel der Sicherheitsprüfung. Nur aus
     * gespeicherten Ständen; die Firewall wird hier nicht abgefragt.
     *
     * @param list<array<string, mixed>> $webseiten
     * @return array{wp_sites: int, wp_updates: int, malware: int, lights: ?array<string, int>}
     */
    private static function care(array $webseiten, bool $isAdmin): array
    {
        $eigene = $isAdmin ? $webseiten : array_values(array_filter($webseiten,
            static fn (array $w): bool => (int) ($w['owner_id'] ?? 0) === (int) Auth::id()));
        $wp = WordPress::overview($eigene);
        $funde = 0;
        foreach ($eigene as $w) {
            if (MalwareScan::allowedOnWebsite($w)) {
                $funde += MalwareScan::brief($w)['findings'] > 0 ? 1 : 0;
            }
        }

        return [
            'wp_sites' => count($wp),
            'wp_updates' => array_sum(array_map(static fn (array $e): int => (int) $e['summary']['updates'], $wp)),
            'malware' => $funde,
            'lights' => $isAdmin ? SecurityAudit::run(false)['counts'] : null,
        ];
    }
}
