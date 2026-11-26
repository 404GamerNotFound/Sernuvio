<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\ErrorPageManager;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\ProtectionManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\RoutingManager;
use Sernuvio\Core\VhostManager;
use Sernuvio\Repositories\ProtectionRepository;
use Sernuvio\Repositories\RoutingRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Weiterleitungen und Hotlink-Schutz einer Webseite.
 *
 * Nur für Administratoren (die Route trägt das): jede Änderung schreibt die
 * Webserver-Konfiguration neu. Ist die Webseite nicht verwaltet, wird nur
 * gespeichert; angewendet wird dann von Hand über den Webserver-Reiter.
 */
final class RoutingController
{
    public function storeRedirect(array $params = []): void
    {
        $website = $this->website($params);
        $id = (int) $website['id'];
        $back = $this->back($id);

        $pfad = ProtectionManager::normalize(Input::text('source_path'));
        $ziel = trim(Input::text('target_url'));
        $code = Input::int('status_code');

        if (!RoutingManager::isValidSourcePath($pfad)) {
            Flash::set('error', t('flash.redirect_invalid_path'));
            Response::redirect($back);
        }

        if (!RoutingManager::isValidTarget($ziel)) {
            Flash::set('error', t('flash.redirect_invalid_target'));
            Response::redirect($back);
        }

        if (!RoutingManager::isValidStatus($code)) {
            Flash::set('error', t('flash.redirect_invalid_status'));
            Response::redirect($back);
        }

        $repository = new RoutingRepository();

        if (count($repository->redirects($id)) >= RoutingManager::MAX_REDIRECTS) {
            Flash::set('error', t('flash.redirect_limit', ['count' => RoutingManager::MAX_REDIRECTS]));
            Response::redirect($back);
        }

        if ($repository->redirectExists($id, $pfad)) {
            Flash::set('error', t('flash.redirect_exists'));
            Response::redirect($back);
        }

        $geschuetzt = array_map(
            static fn (array $dir): string => (string) $dir['path'],
            (new ProtectionRepository())->forWebsite($id)
        );

        if (RoutingManager::overlapsProtection($pfad, $geschuetzt)) {
            Flash::set('error', t('flash.redirect_protected_conflict'));
            Response::redirect($back);
        }

        $repository->createRedirect($id, $pfad, $ziel, $code);

        Flash::set('success', t('flash.redirect_created', ['path' => $pfad]));
        $this->refresh($website);
        Response::redirect($back);
    }

    public function destroyRedirect(array $params = []): void
    {
        $website = $this->website($params);
        $id = (int) $website['id'];
        $repository = new RoutingRepository();
        $zeile = $repository->findRedirect((int) ($params['redirect'] ?? 0));

        if ($zeile === null || (int) $zeile['website_id'] !== $id) {
            Flash::set('error', t('flash.redirect_missing'));
            Response::redirect($this->back($id));
        }

        $repository->deleteRedirect((int) $zeile['id']);

        Flash::set('success', t('flash.redirect_deleted', ['path' => (string) $zeile['source_path']]));
        $this->refresh($website);
        Response::redirect($this->back($id));
    }

    public function saveHotlink(array $params = []): void
    {
        $website = $this->website($params);
        $id = (int) $website['id'];
        $back = $this->back($id);

        $hosts = RoutingManager::parseHosts(Input::text('allowed_hosts'));

        if ($hosts === null) {
            Flash::set('error', t('flash.hotlink_invalid_hosts', ['count' => RoutingManager::MAX_HOTLINK_HOSTS]));
            Response::redirect($back);
        }

        (new RoutingRepository())->saveHotlink($id, Input::bool('enabled'), implode(' ', $hosts));

        Flash::set('success', t('flash.hotlink_saved'));
        $this->refresh($website);
        Response::redirect($back);
    }

    /** Eigene Fehlerseite für 404 oder 503 speichern. */
    public function saveErrorPage(array $params = []): void
    {
        $website = $this->website($params);
        $id = (int) $website['id'];
        $back = $this->back($id);
        $code = (int) ($params['code'] ?? 0);

        if (!ErrorPageManager::isValidCode($code)) {
            Flash::set('error', t('flash.error_page_invalid_code'));
            Response::redirect($back);
        }

        $html = trim(Input::raw('html'));

        if ($html === '') {
            Flash::set('error', t('flash.error_page_empty'));
            Response::redirect($back);
        }

        if (strlen($html) > ErrorPageManager::MAX_BYTES) {
            Flash::set('error', t('flash.error_page_too_large', ['count' => ErrorPageManager::MAX_BYTES]));
            Response::redirect($back);
        }

        try {
            ErrorPageManager::write((string) $website['domain'], $code, $html);
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
            Response::redirect($back);
        }

        (new RoutingRepository())->saveErrorPage($id, $code, $html);

        Flash::set('success', t('flash.error_page_saved', ['code' => $code]));
        $this->refresh($website);
        Response::redirect($back);
    }

    /** Eigene Fehlerseite entfernen; es gilt dann wieder die Standardseite des Webservers. */
    public function deleteErrorPage(array $params = []): void
    {
        $website = $this->website($params);
        $id = (int) $website['id'];
        $code = (int) ($params['code'] ?? 0);

        if (!ErrorPageManager::isValidCode($code)) {
            Flash::set('error', t('flash.error_page_invalid_code'));
            Response::redirect($this->back($id));
        }

        (new RoutingRepository())->deleteErrorPage($id, $code);
        ErrorPageManager::remove((string) $website['domain'], $code);

        Flash::set('success', t('flash.error_page_removed', ['code' => $code]));
        $this->refresh($website);
        Response::redirect($this->back($id));
    }

    /** @return array<string, mixed> */
    private function website(array $params): array
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        if ($website === null) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        return $website;
    }

    private function back(int $id): string
    {
        return '/websites/' . $id . '?tab=webserver#sv-webserver';
    }

    /**
     * Konfiguration neu erzeugen und anwenden. Nicht verwaltete Webseiten
     * bekommen keine Datei: deren Konfiguration bleibt eine Vorschau.
     *
     * @param array<string, mixed> $website
     */
    private function refresh(array $website): void
    {
        if (!(bool) $website['vhost_managed']) {
            return;
        }

        try {
            $vhost = new VhostManager();
            $vhost->write($website);
            $ergebnis = $vhost->apply();

            if (!$ergebnis['ok']) {
                Flash::set('error', t('flash.vhost_failed'));

                if ($ergebnis['output'] !== '') {
                    Flash::set('output', mb_substr($ergebnis['output'], 0, 2000));
                }
            }
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
    }
}
