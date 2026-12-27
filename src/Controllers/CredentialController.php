<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\App;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Crypto;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\FtpAccounts;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\Input;
use Sernuvio\Core\PlanManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\AccessRepository;
use Sernuvio\Repositories\CredentialRepository;
use Sernuvio\Repositories\WebsiteRepository;

final class CredentialController
{
    public const TYPES = ['ftp', 'ssh'];
    private const DEFAULT_PORTS = ['ftp' => 21, 'ssh' => 22];

    public function index(array $params = []): void
    {
        $repository = new CredentialRepository();
        $ftp = null;
        if (Auth::isAdmin() && FtpAccounts::installed()) {
            try {
                $ftp = FtpAccounts::status() + ['message' => ''];
            } catch (RuntimeException $e) {
                $ftp = ['installed' => false, 'running' => false, 'fingerprint' => '', 'setup' => ['state' => '', 'error' => ''], 'message' => $e->getMessage()];
            }
        }

        View::render('credentials/index', [
            'ftp' => $ftp,
            'title' => t('credentials.title'),
            'breadcrumb' => [['label' => t('credentials.title')]],
            'credentials' => Auth::isAdmin()
                ? $repository->all()
                : $repository->allForUser((int) Auth::id()),
            'websites' => Auth::isAdmin() ? (new WebsiteRepository())->all() : [],
            'types' => self::TYPES,
            'selectedWebsite' => 0,
        ]);
    }

    public function store(array $params = []): void
    {
        $websiteId = Input::int('website_id');
        $type = Input::text('type');
        $host = Hosting::accessHost();
        $username = Input::text('username');
        $password = Input::raw('password');
        $port = (int) App::config('hosting.' . $type . '_port', self::DEFAULT_PORTS[$type] ?? 0);

        // Nach dem Speichern dorthin zurück, wo das Formular stand
        $back = Input::text('return_to') === 'website' ? '/websites/' . $websiteId : '/credentials';

        if ($host === null) {
            Flash::set('error', t('credentials.host_unavailable'));
            Response::redirect($back);
        }

        $website = (new WebsiteRepository())->find($websiteId);
        $valid = in_array($type, self::TYPES, true)
            && $username !== ''
            && $password !== ''
            && $port >= 1 && $port <= 65535
            && $website !== null;

        if (!$valid) {
            Flash::set('error', t('flash.credential_invalid'));
            Response::redirect($back);
        }

        $quote = PlanManager::withQuota($website, 'credentials');

        if ($quote !== '') {
            Flash::set('error', $quote);
            Response::redirect($back);
        }

        (new CredentialRepository())->create(
            $websiteId,
            $type,
            $host,
            $port,
            $username,
            Crypto::encrypt($password)
        );

        AuditLog::record('access_created', $username, $type . ', Webseite ' . $websiteId);
        Flash::set('success', t('flash.credential_saved'));
        Response::redirect($back);
    }

    /**
     * Zeigt das entschlüsselte Passwort eines Zugangs einmalig an.
     * Bewusst per POST, damit die Seite nicht als Link weitergegeben oder
     * im Verlauf zwischengespeichert wird.
     */
    public function reveal(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $credential = (new CredentialRepository())->find($id);

        if ($credential === null || !$this->mayUse($credential)) {
            http_response_code(404);
            View::render('error', [
                'title' => t('error.title', ['code' => 404]),
                'code' => 404,
                'message' => t('flash.credential_not_found'),
            ]);

            return;
        }

        $encrypted = (new CredentialRepository())->findSecret($id) ?? '';

        header('Cache-Control: no-store, max-age=0');
        View::render('credentials/reveal', [
            'title' => t('credentials.connection_info'),
            'breadcrumb' => [
                ['label' => t('credentials.title'), 'url' => '/credentials'],
                ['label' => t('credentials.connection_info')],
            ],
            'credential' => $credential,
            'password' => Crypto::decrypt($encrypted),
        ]);
    }

    /**
     * Ändert Benutzer und Port eines Zugangs. Typ und Host bleiben, wie sie sind.
     * Ein leeres Passwortfeld lässt das bisherige Passwort unverändert.
     */
    public function update(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $repository = new CredentialRepository();
        $credential = $repository->find($id);

        $back = Input::text('return_to') === 'website' && $credential !== null
            ? '/websites/' . (int) $credential['website_id']
            : '/credentials';

        // Bei eigenen Zugängen hängen Name und Port am FTP-Dienst; ihr Passwort ändert FtpController
        if ($credential === null || (int) $credential['managed'] === 1) {
            Flash::set('error', t('flash.credential_not_found'));
            Response::redirect($back);
        }

        $username = Input::text('username');
        $port = Input::int('port');
        $password = Input::raw('password');

        if ($username === '' || $port < 1 || $port > 65535) {
            Flash::set('error', t('flash.credential_invalid'));
            Response::redirect($back);
        }

        $repository->update(
            $id,
            $username,
            $port,
            $password === '' ? null : Crypto::encrypt($password)
        );

        Flash::set('success', t('flash.credential_updated'));
        Response::redirect($back);
    }

    public function destroy(array $params = []): void
    {
        $credential = (new CredentialRepository())->find((int) ($params['id'] ?? 0));
        $back = Input::text('return_to') === 'website' && $credential !== null
            ? '/websites/' . (int) $credential['website_id']
            : '/credentials';

        if ($credential !== null && (int) $credential['managed'] === 1) {
            try {
                FtpAccounts::delete($credential);
                Flash::set('success', t('flash.credential_deleted'));
            } catch (RuntimeException $e) {
                Flash::set('error', $e->getMessage());
            }
            Response::redirect($back);
        }
        $deleted = $credential !== null && (new CredentialRepository())->delete((int) $credential['id']);
        if ($deleted) {
            AuditLog::record('access_deleted', (string) ($credential['username'] ?? ''), (string) ($credential['type'] ?? ''));
        }
        Flash::set(
            $deleted ? 'success' : 'error',
            t($deleted ? 'flash.credential_deleted' : 'flash.credential_not_found')
        );
        Response::redirect($back);
    }

    /** Administratoren dürfen jeden Zugang einsehen, Besitzer die selbst angelegten, alle anderen nur zugewiesene. @param array<string, mixed> $credential */
    private function mayUse(array $credential): bool
    {
        if (Auth::isAdmin() || (new AccessRepository())->has((int) Auth::id(), (int) $credential['id'])) {
            return true;
        }
        $website = (int) $credential['managed'] === 1 ? (new WebsiteRepository())->findForUser((int) $credential['website_id'], (int) Auth::id()) : null;

        return $website !== null && FeatureAccess::canOperate($website, 'credentials');
    }
}
