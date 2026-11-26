<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\Auth;
use Sernuvio\Core\MonitorManager;
use Sernuvio\Core\ServerOverview;
use Sernuvio\Core\View;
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
            'serverOverview' => $isAdmin && MonitorManager::isEnabled() ? ServerOverview::current() : null,
        ]);
    }
}
