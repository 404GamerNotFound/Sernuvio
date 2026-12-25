<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\ProtectionRepository;
use Sernuvio\Repositories\RoutingRepository;

/**
 * Weiterleitungen, Hotlink-Schutz und eigene Fehlerseiten für Webseiten auf
 * einem Hosting-Knoten. Dieselben Prüfungen wie im RoutingController; jede
 * Änderung schreibt den Server-Block des Knotens neu (HostedProtection::applyVhost).
 * Wie lokal nur für Administratoren — das prüft der Hauptserver.
 */
final class HostedRouting
{
    public const OPERATIONS = ['routing-status', 'routing-redirect-add', 'routing-redirect-delete',
        'routing-hotlink', 'routing-error-page', 'routing-error-page-delete'];

    // --- Knoten ---------------------------------------------------------

    /** @return array<string, mixed> */
    public static function perform(array $site, string $operation, array $input): array
    {
        if ($site['status'] !== 'active') {
            throw new RuntimeException(t('hosting.feature_pending'));
        }
        $id = (int) $site['id'];
        $repository = new RoutingRepository();
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';

        switch ($operation) {
            case 'routing-status':
                return self::status($site);
            case 'routing-redirect-add':
                $path = ProtectionManager::normalize($text('source_path'));
                $target = trim($text('target_url'));
                $code = is_int($input['status_code'] ?? null) ? $input['status_code'] : 0;
                if (!RoutingManager::isValidSourcePath($path)) {
                    throw new RuntimeException(t('flash.redirect_invalid_path'));
                }
                if (!RoutingManager::isValidTarget($target)) {
                    throw new RuntimeException(t('flash.redirect_invalid_target'));
                }
                if (!RoutingManager::isValidStatus($code)) {
                    throw new RuntimeException(t('flash.redirect_invalid_status'));
                }
                if (count($repository->redirects($id)) >= RoutingManager::MAX_REDIRECTS) {
                    throw new RuntimeException(t('flash.redirect_limit', ['count' => RoutingManager::MAX_REDIRECTS]));
                }
                if ($repository->redirectExists($id, $path)) {
                    throw new RuntimeException(t('flash.redirect_exists'));
                }
                $protected = array_map(static fn (array $dir): string => (string) $dir['path'],
                    (new ProtectionRepository())->forWebsite($id));
                if (RoutingManager::overlapsProtection($path, $protected)) {
                    throw new RuntimeException(t('flash.redirect_protected_conflict'));
                }
                $repository->createRedirect($id, $path, $target, $code);
                break;
            case 'routing-redirect-delete':
                $row = is_int($input['redirect'] ?? null) ? $repository->findRedirect($input['redirect']) : null;
                if ($row === null || (int) $row['website_id'] !== $id) {
                    throw new RuntimeException(t('flash.redirect_missing'));
                }
                $repository->deleteRedirect((int) $row['id']);
                break;
            case 'routing-hotlink':
                $hosts = RoutingManager::parseHosts($text('allowed_hosts'));
                if ($hosts === null) {
                    throw new RuntimeException(t('flash.hotlink_invalid_hosts', ['count' => RoutingManager::MAX_HOTLINK_HOSTS]));
                }
                $repository->saveHotlink($id, ($input['enabled'] ?? false) === true, implode(' ', $hosts));
                break;
            case 'routing-error-page':
                $code = is_int($input['code'] ?? null) ? $input['code'] : 0;
                $html = trim($text('html'));
                if (!ErrorPageManager::isValidCode($code)) {
                    throw new RuntimeException(t('flash.error_page_invalid_code'));
                }
                if ($html === '') {
                    throw new RuntimeException(t('flash.error_page_empty'));
                }
                if (strlen($html) > ErrorPageManager::MAX_BYTES) {
                    throw new RuntimeException(t('flash.error_page_too_large', ['count' => ErrorPageManager::MAX_BYTES]));
                }
                ErrorPageManager::write((string) $site['domain'], $code, $html);
                $repository->saveErrorPage($id, $code, $html);
                break;
            case 'routing-error-page-delete':
                $code = is_int($input['code'] ?? null) ? $input['code'] : 0;
                if (!ErrorPageManager::isValidCode($code)) {
                    throw new RuntimeException(t('flash.error_page_invalid_code'));
                }
                $repository->deleteErrorPage($id, $code);
                ErrorPageManager::remove((string) $site['domain'], $code);
                break;
            default:
                throw new RuntimeException(t('hosting.invalid_request'));
        }

        return self::status($site) + ['warning' => HostedProtection::applyVhost($site)];
    }

    /** Stand mit festen Typen: je nach Datenbanktreiber kämen Zahlen sonst als Text. @return array<string, mixed> */
    private static function status(array $site): array
    {
        $panel = (new RoutingManager())->panel($site);
        $panel['redirects'] = array_map(static fn (array $row): array => ['id' => (int) $row['id'],
            'source_path' => (string) $row['source_path'], 'target_url' => (string) $row['target_url'],
            'status_code' => (int) $row['status_code']], $panel['redirects']);

        return $panel;
    }

    // --- Hauptserver ----------------------------------------------------

    /** Für routing/panel.php. @return array<string, mixed> */
    public static function normalize(array $data): array
    {
        $redirects = [];
        foreach (is_array($data['redirects'] ?? null) ? $data['redirects'] : [] as $row) {
            if (is_array($row) && is_int($row['id'] ?? null)) {
                $redirects[] = ['id' => $row['id'],
                    'source_path' => is_string($row['source_path'] ?? null) ? $row['source_path'] : '',
                    'target_url' => is_string($row['target_url'] ?? null) ? $row['target_url'] : '',
                    'status_code' => is_int($row['status_code'] ?? null) ? $row['status_code'] : 301];
            }
        }
        $hotlink = is_array($data['hotlink'] ?? null) ? $data['hotlink'] : [];
        $pages = is_array($data['errorPages'] ?? null) ? $data['errorPages'] : [];
        $page = static fn (mixed $html): ?string => is_string($html) ? $html : null;

        return [
            'managed' => ($data['managed'] ?? false) === true,
            'redirects' => $redirects,
            'hotlink' => ['enabled' => ($hotlink['enabled'] ?? false) === true,
                'hosts' => is_string($hotlink['hosts'] ?? null) ? $hotlink['hosts'] : ''],
            // JSON macht aus den Schlüsseln 404 und 503 Zeichenketten
            'errorPages' => [404 => $page($pages['404'] ?? $pages[404] ?? null), 503 => $page($pages['503'] ?? $pages[503] ?? null)],
            'limit' => is_int($data['limit'] ?? null) ? $data['limit'] : RoutingManager::MAX_REDIRECTS,
        ];
    }
}
