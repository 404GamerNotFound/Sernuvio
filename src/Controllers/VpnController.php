<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AdminVpn;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\SecuritySettings;
use Sernuvio\Core\View;

/** Eigene Geräte in das VPN des Verbunds aufnehmen (`/settings/system/vpn`, nur Administratoren). */
final class VpnController
{
    private const BACK = '/settings/system/vpn';

    public function show(array $params = []): void
    {
        $stand = null;
        $fehler = '';
        try {
            $stand = AdminVpn::status();
        } catch (RuntimeException $e) {
            $fehler = $e->getMessage();
        }
        $this->render($stand, $fehler);
    }

    public function add(array $params = []): void
    {
        $name = Input::text('name');
        $endpunkt = strtolower(Input::text('endpoint'));
        $schluessel = Input::text('public_key');
        if (!Auth::confirmPassword(Input::raw('current_password'))) {
            $this->back(t('flash.account_current_wrong'));
        }
        if ($name === '' || mb_strlen($name) > 60) {
            $this->back(t('vpn.name_invalid'));
        }
        if (!AdminVpn::validEndpoint($endpunkt)) {
            $this->back(t('vpn.endpoint_invalid'));
        }
        if ($schluessel !== '' && preg_match('~^[A-Za-z0-9+/]{42}[AEIMQUYcgkosw048]=$~D', $schluessel) !== 1) {
            $this->back(t('vpn.key_invalid'));
        }
        $konto = Auth::user() ?? [];
        // Angemeldet über den Verbund: hier gibt es kein Konto, dem das Gerät gehören könnte
        if ((int) ($konto['id'] ?? 0) < 1) {
            $this->back(t('vpn.no_account'));
        }
        try {
            $neu = AdminVpn::add($name, ['id' => (int) $konto['id'], 'name' => mb_substr((string) $konto['name'], 0, 60)], $endpunkt, $schluessel);
        } catch (RuntimeException $e) {
            $this->back($e->getMessage());
        }
        AuditLog::record('vpn_added', $name);
        // Kein Umweg über eine Weiterleitung: Der private Schlüssel soll in keiner Sitzung liegen
        header('Cache-Control: no-store');
        $this->render($neu['state'], '', ['name' => $name, 'config' => $neu['config'], 'own_key' => $schluessel !== '']);
    }

    public function remove(array $params): void
    {
        $id = (string) ($params['device'] ?? '');
        try {
            $name = array_column(AdminVpn::status()['devices'], 'name', 'id')[$id] ?? $id;
            AdminVpn::remove($id);
            AuditLog::record('vpn_removed', $name);
            Flash::set('success', t('vpn.removed', ['name' => $name]));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect(self::BACK);
    }

    /** @param ?array<string, mixed> $stand @param ?array{name: string, config: string, own_key: bool} $neu */
    private function render(?array $stand, string $fehler, ?array $neu = null): void
    {
        View::render('settings/vpn', [
            'title' => t('vpn.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('vpn.title')]],
            'state' => $stand,
            'error' => $fehler,
            'servers' => AdminVpn::servers(),
            'endpoint' => AdminVpn::endpoint(),
            'adminNetworks' => SecuritySettings::adminNetworks(),
            'created' => $neu,
        ]);
    }

    private function back(string $fehler): never
    {
        Flash::set('error', $fehler);
        Response::redirect(self::BACK);
    }
}
