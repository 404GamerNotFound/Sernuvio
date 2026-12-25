<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PageCache;
use Sernuvio\Core\Response;
use Sernuvio\Core\VhostManager;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Seiten-Cache einer Webseite: an/aus, Gültigkeit, leeren. Die Karte steht
 * im Reiter Einstellungen; jede Änderung schreibt den vHost neu.
 */
final class PageCacheController
{
    public function save(array $params = []): void
    {
        $website = $this->website($params);

        try {
            PageCache::save($website, Input::bool('enabled'), (int) Input::text('minutes'));
            AuditLog::record('cache_settings', (string) $website['domain'], Input::bool('enabled') ? 'on' : 'off');
            if (VhostManager::refreshWithFlash($website)) {
                Flash::set('success', t('cache.saved'));
            }
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }

        Response::redirect($this->back($website));
    }

    public function purge(array $params = []): void
    {
        $website = $this->website($params);
        PageCache::purge($website);
        AuditLog::record('cache_purge', (string) $website['domain']);
        if (VhostManager::refreshWithFlash($website)) {
            Flash::set('success', t('cache.purged'));
        }

        Response::redirect($this->back($website));
    }

    /** @return array<string, mixed> */
    private function website(array $params): array
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        // allowedOnWebsite prüft über FeatureAccess::canOperate auch, dass die Webseite dem Konto gehört
        if ($website === null || !PageCache::allowedOnWebsite($website)) {
            Flash::set('error', t('cache.not_allowed'));
            Response::redirect('/websites');
        }

        return $website;
    }

    private function back(array $website): string
    {
        return '/websites/' . (int) $website['id'] . '?tab=settings#sv-cache';
    }
}
