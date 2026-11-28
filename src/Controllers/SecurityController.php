<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\AdminNetworks;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\LoginGuard;
use Sernuvio\Core\Response;
use Sernuvio\Core\Role;
use Sernuvio\Core\SecuritySettings;
use Sernuvio\Core\View;
use Sernuvio\Repositories\TwoFactorRepository;
use Sernuvio\Repositories\UserRepository;

/**
 * Sicherheit der Oberfläche: aus welchen Netzen Administratoren arbeiten dürfen,
 * Pflicht zur Zwei-Faktor-Anmeldung und Sicherheitsmeldungen.
 */
final class SecurityController
{
    public const PATH = '/settings/system/security';

    public function show(array $params = []): void
    {
        $ohne = [];
        $zweiFaktor = new TwoFactorRepository();
        foreach ((new UserRepository())->all() as $konto) {
            if (Role::isAdmin((string) $konto['role']) && !$zweiFaktor->enabled((int) $konto['id'])) {
                $ohne[] = (string) $konto['email'];
            }
        }

        View::render('settings/security', [
            'title' => t('security.title'),
            'breadcrumb' => [
                ['label' => t('nav.settings'), 'url' => '/settings/system'],
                ['label' => t('security.title')],
            ],
            'networks' => implode("\n", SecuritySettings::adminNetworks()),
            'require2fa' => SecuritySettings::requireAdmin2fa(),
            'alerts' => SecuritySettings::alertsEnabled(),
            'threshold' => SecuritySettings::loginAlertThreshold(),
            'clientIp' => LoginGuard::clientIp(),
            'adminsWithout2fa' => $ohne,
        ]);
    }

    public function save(array $params = []): void
    {
        $eingabe = AdminNetworks::parse(Input::raw('admin_networks'));
        if ($eingabe['invalid'] !== []) {
            Flash::set('error', t('security.networks_invalid', ['entries' => implode(', ', $eingabe['invalid'])]));
            Response::redirect(self::PATH);
        }

        // Wer speichert, muss danach noch hineinkommen. Sonst ist der letzte
        // Klick auf "Speichern" zugleich die eigene Aussperrung.
        $ip = LoginGuard::clientIp();
        $netze = $eingabe['networks'];
        if ($netze !== [] && !AdminNetworks::isLoopback($ip) && !AdminNetworks::contains($ip, $netze)) {
            Flash::set('error', t('security.self_lockout', ['ip' => $ip]));
            Response::redirect(self::PATH);
        }

        $pflicht = Input::bool('require_admin_2fa');
        $id = Auth::id();
        if ($pflicht && $id !== null && !(new TwoFactorRepository())->enabled($id)) {
            Flash::set('error', t('security.2fa_self_first'));
            Response::redirect(self::PATH);
        }

        $schwelle = max(5, min(100000, Input::int('login_alert_threshold') ?: SecuritySettings::LOGIN_ALERT_DEFAULT));
        SecuritySettings::save([
            SecuritySettings::ADMIN_NETWORKS => implode("\n", $netze),
            SecuritySettings::REQUIRE_ADMIN_2FA => $pflicht ? '1' : '0',
            SecuritySettings::ALERTS => Input::bool('security_alerts') ? '1' : '0',
            SecuritySettings::LOGIN_ALERT => (string) $schwelle,
        ]);
        AuditLog::record('security_changed', '', implode(' ', $netze) . ($pflicht ? ' 2fa' : ''));

        Flash::set('success', t('security.saved'));
        Response::redirect(self::PATH);
    }
}
