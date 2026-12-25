<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\SshGuard;
use Sernuvio\Core\View;
use Sernuvio\Repositories\CredentialRepository;
use Sernuvio\Repositories\WebsiteRepository;

/** SSH-Zugang des Servers (`/settings/system/ssh`, nur Administratoren). */
final class SshController
{
    private const BACK = '/settings/system/ssh';

    public function show(array $params = []): void
    {
        $stand = null;
        $fehler = '';
        try {
            $stand = SshGuard::call('status');
        } catch (RuntimeException $e) {
            $fehler = $e->getMessage();
        }
        $schluessel = null;
        // Während einer Probe lädt die Seite alle zehn Sekunden neu; dann ohne die Liste
        if ($stand !== null && $stand['probe'] === '') {
            try {
                $schluessel = SshGuard::keys();
            } catch (RuntimeException) {
                // Die Karte entfällt, der Rest der Seite bleibt benutzbar
            }
        }
        View::render('settings/ssh', [
            'keyList' => $schluessel,
            'title' => t('ssh.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('ssh.title')]],
            'state' => $stand,
            'error' => $fehler,
            'affected' => SshGuard::affectedAccounts((new CredentialRepository())->all(), (new WebsiteRepository())->all()),
        ]);
    }

    public function update(array $params = []): void
    {
        $aktion = Input::text('action');
        if ($aktion === 'close' && Input::bool('include_sftp')) {
            $aktion = 'close-sftp';
        }
        if (in_array($aktion, SshGuard::LOOSENING, true) && !Auth::confirmPassword(Input::raw('current_password'))) {
            Flash::set('error', t('flash.account_current_wrong'));
            Response::redirect(self::BACK);
        }
        try {
            $stand = SshGuard::call($aktion);
            AuditLog::record('ssh_changed', '', $aktion);
            Flash::set('success', t($stand['probe'] !== '' ? 'ssh.probe_started' : 'ssh.done.' . $aktion));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect(self::BACK);
    }

    public function removeKey(array $params = []): void
    {
        [$konto, $kennung] = explode(':', Input::text('key') . ':');
        if (!Auth::confirmPassword(Input::raw('current_password'))) {
            Flash::set('error', t('flash.account_current_wrong'));
            Response::redirect(self::BACK);
        }
        try {
            SshGuard::removeKey($konto, $kennung);
            AuditLog::record('ssh_key_removed', $konto, $kennung);
            Flash::set('success', t('ssh.key_removed'));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect(self::BACK);
    }
}
