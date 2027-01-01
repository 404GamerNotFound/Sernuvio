<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\Alerts;
use Sernuvio\Core\Auth;
use Sernuvio\Core\MalwareScan;
use Sernuvio\Core\MonitorManager;
use Sernuvio\Core\ResourceFlow;
use Sernuvio\Core\ScreenshotManager;
use Sernuvio\Core\SecurityAudit;
use Sernuvio\Core\ServerOverview;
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

        $overview = $isAdmin && MonitorManager::isEnabled() ? ServerOverview::current() : null;
        $recent = $visibleWebsites;
        usort($recent, static fn (array $a, array $b): int => [$b['created_at'], $b['id']] <=> [$a['created_at'], $a['id']]);
        $recent = array_slice($recent, 0, 5);
        $shots = ScreenshotManager::isEnabled() ? new ScreenshotManager() : null;
        foreach ($recent as &$website) {
            $website['has_screenshot'] = $shots !== null && $shots->exists((int) $website['id']);
        }
        unset($website);

        View::render('dashboard', [
            'title' => t('dashboard.title'),
            'breadcrumb' => [],
            'websites' => $recent,
            'websiteCount' => count($visibleWebsites),
            'credentialCount' => $isAdmin ? $credentials->count() : $credentials->countForUser($userId),
            'userCount' => $isAdmin ? (new UserRepository())->count() : null,
            'sslCount' => count(array_filter($visibleWebsites, static fn (array $w): bool => (bool) $w['ssl_enabled'])),
            'alerts' => Alerts::collect($visibleWebsites, $isAdmin, $userId),
            'care' => self::care($visibleWebsites, $isAdmin),
            'serverOverview' => $overview,
            'flow' => $isAdmin ? ($overview === null ? [] : ResourceFlow::views($overview['servers'][0]['values']))
                : ResourceFlow::own(array_values(array_filter($visibleWebsites, static fn (array $w): bool => (int) ($w['owner_id'] ?? 0) === $userId))),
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
