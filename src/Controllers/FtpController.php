<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Auth;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\FtpAccounts;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Repositories\CredentialRepository;
use Sernuvio\Repositories\WebsiteRepository;

/** FTP- und SFTP-Zugänge einer Webseite, für Administratoren und Besitzer mit der Funktion „credentials“. */
final class FtpController
{
    public function setup(array $params = []): void
    {
        try {
            FtpAccounts::setup();
            Flash::set('success', t('ftp.setup_started'));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect('/credentials');
    }

    public function store(array $params = []): void
    {
        $this->attempt($params, static function (array $website): string {
            FtpAccounts::create($website, Input::text('name'), Input::text('path'), Input::raw('password'));

            return t('ftp.created');
        });
    }

    public function password(array $params = []): void
    {
        $this->attempt($params, static function (array $website) use ($params): string {
            FtpAccounts::setPassword(self::account($website, $params), Input::raw('password'));

            return t('ftp.password_saved');
        });
    }

    public function destroy(array $params = []): void
    {
        $this->attempt($params, static function (array $website) use ($params): string {
            FtpAccounts::delete(self::account($website, $params));

            return t('flash.credential_deleted');
        });
    }

    /** @return array<string, mixed> */
    private static function account(array $website, array $params): array
    {
        $zugang = (new CredentialRepository())->find((int) ($params['account'] ?? 0));
        if ($zugang === null || (int) $zugang['managed'] !== 1 || (int) $zugang['website_id'] !== (int) $website['id']) {
            throw new RuntimeException(t('flash.credential_not_found'));
        }

        return $zugang;
    }

    /** @param callable(array<string, mixed>): string $vorgang liefert die Erfolgsmeldung */
    private function attempt(array $params, callable $vorgang): never
    {
        $id = (int) ($params['id'] ?? 0);
        $website = Auth::isAdmin() ? (new WebsiteRepository())->find($id) : (new WebsiteRepository())->findForUser($id, (int) Auth::id());
        if ($website === null || $website['hosting_server_id'] !== null || !FeatureAccess::canOperate($website, 'credentials')) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }
        try {
            Flash::set('success', $vorgang($website));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect('/websites/' . $id . '?tab=access');
    }
}
