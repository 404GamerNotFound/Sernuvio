<?php

namespace Piwik\Plugins\SernuvioLogin;

use Exception;
use Piwik\Access;
use Piwik\Date;
use Piwik\Option;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Session\SessionInitializer;

class Controller extends \Piwik\Plugin\Controller
{
    /** Höchstalter eines Tickets in Sekunden (Sernuvio stellt sie mit 60 s aus). */
    private const MAX_AGE = 120;

    /**
     * index.php?module=SernuvioLogin&action=sso&ticket=…
     * Ticket: base64url(JSON) "." hex(HMAC-SHA256(base64url(JSON), secret))
     * JSON: uid, user, admin, sites, lang, exp, nonce, ziel
     */
    public function sso()
    {
        $daten = self::verify((string) ($_GET['ticket'] ?? ''));
        $login = Access::doAsSuperUser(static fn (): string => self::provision($daten));

        (new SessionInitializer())->initSession(new Auth($login));

        $ziel = (string) ($daten['ziel'] ?? '');
        if (!preg_match('#^index\.php\?[^\s\\\\]*$#', $ziel) || str_contains($ziel, 'module=Login')) {
            $ziel = 'index.php?module=CoreHome&action=index&period=day&date=yesterday'
                . (!empty($daten['sites']) ? '&idSite=' . (int) $daten['sites'][0] : '');
        }
        SernuvioLogin::redirect($ziel);
    }

    /**
     * Ziel nach dem Abmelden ([General] login_logout_url): zurück ins Panel. Ohne das schickte
     * Matomo zur Anmeldung, die sofort wieder über Sernuvio anmelden würde.
     */
    public function loggedOut()
    {
        SernuvioLogin::redirect('/');
    }

    /** @return array<string, mixed> */
    public static function verify(string $ticket): array
    {
        $geheim = (string) (SernuvioLogin::settings()['secret'] ?? '');
        if (strlen($geheim) < 32) {
            throw new Exception('Sernuvio login is not configured.');
        }
        $teile = explode('.', $ticket);
        if (count($teile) !== 2 || !hash_equals(hash_hmac('sha256', $teile[0], $geheim), $teile[1])) {
            throw new Exception('Invalid Sernuvio login ticket.');
        }
        $daten = json_decode((string) base64_decode(strtr($teile[0], '-_', '+/'), true), true);
        $jetzt = time();
        if (
            !is_array($daten) || !is_int($daten['exp'] ?? null) || $daten['exp'] < $jetzt
            || $daten['exp'] > $jetzt + self::MAX_AGE
            || !is_string($daten['nonce'] ?? null) || !preg_match('/^[a-f0-9]{32}$/', $daten['nonce'])
            || !is_int($daten['uid'] ?? null) || $daten['uid'] <= 0 || !is_string($daten['user'] ?? null)
        ) {
            throw new Exception('The Sernuvio login ticket has expired. Please open Matomo from the panel again.');
        }

        // Einmal gültig: Nonce merken, abgelaufene aufräumen
        $schluessel = SernuvioLogin::OPTION_NONCE . $daten['nonce'];
        if (Option::get($schluessel) !== false) {
            throw new Exception('This Sernuvio login ticket was already used.');
        }
        Option::set($schluessel, (string) $daten['exp']);
        foreach (Option::getLike(SernuvioLogin::OPTION_NONCE . '%') as $name => $ablauf) {
            if ((int) $ablauf < $jetzt) {
                Option::delete($name);
            }
        }

        return $daten;
    }

    /**
     * Legt den Benutzer an oder gleicht ihn ab: Superuser für Administratoren von Sernuvio, sonst
     * Ansicht genau der Seiten aus dem Ticket. Gibt den Matomo-Login zurück.
     *
     * @param array<string, mixed> $daten
     */
    public static function provision(array $daten): string
    {
        $model = new UsersModel();
        $uid = (int) $daten['uid'];

        $login = Option::get(SernuvioLogin::OPTION_UID . $uid);
        if (!is_string($login) || $login === '' || empty($model->getUser($login)['login'])) {
            $login = self::freeLogin($model, (string) $daten['user'], $uid);
            // Kein bekanntes Passwort, keine echte Adresse: Zurücksetzen per E-Mail führt ins Leere
            $model->addUser(
                $login,
                (new \Piwik\Auth\Password())->hash(md5(random_bytes(32))),
                'sv' . $uid . '.' . bin2hex(random_bytes(4)) . '@sernuvio.invalid',
                Date::now()->getDatetime()
            );
            Option::set(SernuvioLogin::OPTION_UID . $uid, $login);
            Option::set(SernuvioLogin::OPTION_LOGIN . $login, (string) $uid);
        }

        $admin = !empty($daten['admin']);
        $model->setSuperUserAccess($login, $admin);
        $model->deleteUserAccess($login);
        $seiten = array_values(array_unique(array_filter(array_map('intval', (array) ($daten['sites'] ?? [])), static fn (int $id): bool => $id > 0)));
        if (!$admin && $seiten !== []) {
            $model->addUserAccess($login, 'view', $seiten);
        }

        $sprache = (string) ($daten['lang'] ?? '');
        if (preg_match('/^[a-z]{2}$/', $sprache)) {
            try {
                (new \Piwik\Plugins\LanguagesManager\Model())->setLanguageForUser($login, $sprache);
            } catch (\Throwable) {
                // Sprache ist Komfort
            }
        }

        return $login;
    }

    /** Sernuvio-Benutzername, sonst mit Zusatz; nie ein Konto, das nicht Sernuvio gehört. */
    private static function freeLogin(UsersModel $model, string $name, int $uid): string
    {
        $basis = preg_replace('/[^A-Za-z0-9_.@+-]/', '-', $name) ?? '';
        $basis = substr(trim($basis, '-'), 0, 80);
        if (strlen($basis) < 2 || in_array(strtolower($basis), ['anonymous', 'admin', 'sernuvio-import'], true)) {
            $basis = 'sernuvio-' . $uid;
        }
        foreach ([$basis, $basis . '-sernuvio', $basis . '-sernuvio-' . $uid] as $kandidat) {
            if (empty($model->getUser($kandidat)['login'])) {
                return $kandidat;
            }
        }

        throw new Exception('No free Matomo login for this Sernuvio user.');
    }
}
