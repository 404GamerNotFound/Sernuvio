<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AdminNetworks;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\LoginGuard;
use Sernuvio\Core\Response;
use Sernuvio\Core\ServerProtect;
use Sernuvio\Core\View;

/** Gesperrte Adressen, Sperrregeln und Sicherheitsupdates (`/settings/protection`, nur Administratoren). */
final class ProtectController
{
    private const BACK = '/settings/protection';

    public function show(array $params = []): void
    {
        $stand = null;
        $fehler = '';
        try {
            $stand = ServerProtect::status();
        } catch (RuntimeException $e) {
            $fehler = $e->getMessage();
        }
        View::render('settings/protection', [
            'title' => t('protect.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('protect.title')]],
            'state' => $stand,
            'error' => $fehler,
            'clientIp' => LoginGuard::clientIp(),
        ]);
    }

    public function saveBans(array $params = []): void
    {
        $netze = AdminNetworks::parse(Input::raw('ignore'));
        if ($netze['invalid'] !== []) {
            Flash::set('error', t('security.networks_invalid', ['entries' => implode(', ', $netze['invalid'])]));
            Response::redirect(self::BACK);
        }
        $this->attempt(static function () use ($netze): string {
            ServerProtect::saveBans(Input::text('bantime'), Input::text('findtime'), Input::int('maxretry'), $netze['networks']);
            AuditLog::record('protect_changed', 'fail2ban', Input::text('bantime') . ' ' . Input::text('findtime') . ' '
                . Input::int('maxretry') . ' ' . implode(' ', $netze['networks']));

            return t('protect.saved');
        });
    }

    public function unban(array $params = []): void
    {
        $this->attempt(static function (): string {
            $ip = Input::text('ip');
            ServerProtect::unban($ip);
            AuditLog::record('protect_unban', $ip);

            return t('protect.unbanned', ['ip' => $ip]);
        });
    }

    public function updates(array $params = []): void
    {
        $an = Input::bool('enabled');
        if (!$an && !Auth::confirmPassword(Input::raw('current_password'))) {
            Flash::set('error', t('flash.account_current_wrong'));
            Response::redirect(self::BACK);
        }
        $this->attempt(static function () use ($an): string {
            ServerProtect::setUpdates($an);
            AuditLog::record('protect_changed', 'updates', $an ? 'on' : 'off');

            return t($an ? 'protect.updates_now_on' : 'protect.updates_now_off');
        });
    }

    /** @param callable(): string $vorgang liefert die Erfolgsmeldung */
    private function attempt(callable $vorgang): never
    {
        try {
            Flash::set('success', $vorgang());
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect(self::BACK);
    }
}
