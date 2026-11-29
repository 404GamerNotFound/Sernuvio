<?php

/**
 * Sernuvio: Anmeldung in Matomo über das Panel.
 *
 * Sernuvio stellt ein signiertes, einmal gültiges Ticket aus (Controller::sso). Benutzer, die so
 * angelegt wurden, haben kein bekanntes Passwort; ihr Konto gehört Sernuvio. Das Anmeldeformular von
 * Matomo leitet zum Panel weiter, der lokale Zugang bleibt über "&local=1" erreichbar.
 */

namespace Piwik\Plugins\SernuvioLogin;

use Piwik\Common;
use Piwik\Config;
use Piwik\Option;
use Piwik\Piwik;
use Piwik\Session;

class SernuvioLogin extends \Piwik\Plugin
{
    public const OPTION_LOGIN = 'SernuvioLogin_login_';
    public const OPTION_UID = 'SernuvioLogin_uid_';
    public const OPTION_NONCE = 'SernuvioLogin_nonce_';

    public function registerEvents()
    {
        return [
            'Controller.Login.' => 'toPanel',
            'Controller.Login.index' => 'toPanel',
            'Controller.Login.login' => 'toPanel',
            'Login.userRequiresPasswordConfirmation' => 'skipPasswordConfirmation',
        ];
    }

    /** @return array<string, string> */
    public static function settings(): array
    {
        $abschnitt = Config::getInstance()->SernuvioLogin;

        return is_array($abschnitt) ? $abschnitt : [];
    }

    public static function isManaged(string $login): bool
    {
        return $login !== '' && Option::get(self::OPTION_LOGIN . $login) !== false;
    }

    /**
     * Anmeldeformular → Panel. Nur bei GET ohne Anmeldung; das Formular selbst (POST) und
     * "local=1" bleiben für den Notfallzugang des lokalen Administrators.
     */
    public function toPanel(&$parameters = null): void
    {
        $panel = (string) (self::settings()['panel_login'] ?? '');
        if (
            $panel === '' || !str_starts_with($panel, '/') || str_starts_with($panel, '//')
            || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'
            || Common::getRequestVar('local', 0, 'int') === 1
            || Common::isXmlHttpRequest()
            || !Piwik::isUserIsAnonymous()
        ) {
            return;
        }

        // Zurück dorthin, wo die Anmeldung verlangt wurde (nur innerhalb von Matomo)
        $ziel = '';
        $abfrage = (string) ($_SERVER['QUERY_STRING'] ?? '');
        parse_str($abfrage, $werte);
        if ($abfrage !== '' && ($werte['module'] ?? '') !== 'Login' && ($werte['module'] ?? '') !== 'SernuvioLogin') {
            $ziel = 'index.php?' . $abfrage;
        }

        self::redirect($panel . ($ziel !== '' ? '?ziel=' . rawurlencode($ziel) : ''));
    }

    public static function redirect(string $ort): never
    {
        Session::close();
        Common::sendResponseCode(302);
        Common::sendHeader('Location: ' . $ort);
        exit;
    }

    /** Von Sernuvio verwaltete Konten haben kein Passwort, das sie bestätigen könnten. */
    public function skipPasswordConfirmation(&$requiresPasswordConfirmation, $login): void
    {
        if (self::isManaged((string) $login)) {
            $requiresPasswordConfirmation = false;
        }
    }
}
