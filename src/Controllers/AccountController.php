<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\App;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Crypto;
use Sernuvio\Core\Input;
use Sernuvio\Core\Totp;
use Sernuvio\Core\Response;
use Sernuvio\Core\Role;
use Sernuvio\Core\SecuritySettings;
use Sernuvio\Core\View;
use Sernuvio\Repositories\SessionRepository;
use Sernuvio\Repositories\TwoFactorRepository;
use Sernuvio\Repositories\UserRepository;

/**
 * Das eigene Konto: Name ändern, Passwort ändern.
 *
 * Bis hierher gab es dafür nur die Kommandozeile — wer sein Passwort wechseln
 * wollte, brauchte einen Zugang zum Server.
 */
final class AccountController
{
    public function show(array $params = []): void
    {
        $user = Auth::user();
        if ($user === null) {
            Response::redirect('/login');
        }

        View::render('account/index', [
            'title' => t('account.title'),
            'breadcrumb' => [['label' => t('account.title')]],
            'user' => $user,
            'minLength' => self::minLength(),
            'sessions' => isset($user['id']) ? (new SessionRepository())->forUser((int) $user['id']) : [],
            'currentHash' => Auth::sessionHash(),
            'twoFactorEnabled' => isset($user['id']) && (new TwoFactorRepository())->enabled((int) $user['id']),
            'totpSetup' => self::groupedSecret($_SESSION['totp_setup'] ?? null),
            // Die Wiederherstellungscodes gibt es nur einmal zu sehen.
            'recoveryCodes' => $this->pullRecoveryCodes(),
        ]);
    }

    /** Ein neues Geheimnis für die Einrichtung erzeugen. Eingeschaltet wird erst nach der Bestätigung. */
    public function twoFactorStart(array $params = []): void
    {
        $user = self::ownAccount();
        if (!(new TwoFactorRepository())->enabled((int) $user['id'])) {
            $_SESSION['totp_setup'] = Totp::generateSecret();
        }

        Response::redirect('/account');
    }

    /** Den ersten Code aus der App prüfen; erst dann ist die Anmeldung mit Code aktiv. */
    public function twoFactorEnable(array $params = []): void
    {
        $user = self::ownAccount();
        $geheimnis = $_SESSION['totp_setup'] ?? null;
        if (!is_string($geheimnis) || $geheimnis === '') {
            Response::redirect('/account');
        }

        $code = (string) preg_replace('/\s/', '', Input::text('code'));
        $schritt = Totp::match($geheimnis, $code, 0);
        if ($schritt === null) {
            Flash::set('error', t('flash.twofa_code_wrong'));
            Response::redirect('/account');
        }

        $repository = new TwoFactorRepository();
        $repository->enable((int) $user['id'], Crypto::encrypt($geheimnis), $schritt);

        $codes = [];
        $hashes = [];
        for ($i = 0; $i < 8; $i++) {
            $code = self::recoveryCode();
            $codes[] = $code;
            $hashes[] = hash('sha256', self::normalizeRecoveryCode($code));
        }
        $repository->replaceRecoveryCodes((int) $user['id'], $hashes);

        unset($_SESSION['totp_setup']);
        $_SESSION['totp_codes'] = $codes;
        Flash::set('success', t('flash.twofa_enabled'));
        Response::redirect('/account');
    }

    /** Ausschalten. Dafür braucht es das aktuelle Passwort. */
    public function twoFactorDisable(array $params = []): void
    {
        $user = self::ownAccount();

        $voll = (new UserRepository())->findWithHash((int) $user['id']);
        if ($voll === null || !password_verify(Input::raw('current_password'), (string) $voll['password_hash'])) {
            Flash::set('error', t('flash.account_current_wrong'));
            Response::redirect('/account');
        }

        if (SecuritySettings::requireAdmin2fa() && Role::isAdmin((string) $user['role'])) {
            Flash::set('error', t('security.2fa_cannot_disable'));
            Response::redirect('/account');
        }

        (new TwoFactorRepository())->disable((int) $user['id']);
        Flash::set('success', t('flash.twofa_disabled'));
        Response::redirect('/account');
    }

    /** @return list<string> */
    private function pullRecoveryCodes(): array
    {
        $codes = $_SESSION['totp_codes'] ?? [];
        unset($_SESSION['totp_codes']);

        return is_array($codes) ? array_values(array_filter($codes, 'is_string')) : [];
    }

    private static function groupedSecret(mixed $geheimnis): ?string
    {
        return is_string($geheimnis) && $geheimnis !== ''
            ? implode(' ', str_split($geheimnis, 4))
            : null;
    }

    /** Ein Wiederherstellungscode: zehn Zeichen ohne verwechselbare, in zwei Hälften geteilt. */
    private static function recoveryCode(): string
    {
        $zeichen = 'abcdefghjkmnpqrstuvwxyz23456789';
        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= $zeichen[random_int(0, strlen($zeichen) - 1)];
        }

        return substr($code, 0, 5) . '-' . substr($code, 5);
    }

    /** Groß- und Kleinschreibung, Bindestriche und Leerzeichen spielen beim Eingeben keine Rolle. */
    public static function normalizeRecoveryCode(string $code): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    /** Die Anmeldeadresse ändern. Das aktuelle Passwort muss stimmen. */
    public function updateEmail(array $params = []): void
    {
        $user = self::ownAccount();

        $voll = (new UserRepository())->findWithHash((int) $user['id']);
        if ($voll === null || !password_verify(Input::raw('current_password'), (string) $voll['password_hash'])) {
            Flash::set('error', t('flash.account_current_wrong'));
            Response::redirect('/account');
        }

        $neu = Input::text('email');
        if ($neu === '' || mb_strlen($neu) > 190 || filter_var($neu, FILTER_VALIDATE_EMAIL) === false) {
            Flash::set('error', t('flash.account_email_invalid'));
            Response::redirect('/account');
        }

        if (!(new UserRepository())->updateEmail((int) $user['id'], $neu)) {
            Flash::set('error', t('flash.account_email_taken'));
            Response::redirect('/account');
        }

        Flash::set('success', t('flash.account_email_saved'));
        Response::redirect('/account');
    }

    /** Eine andere angemeldete Sitzung desselben Kontos beenden. */
    public function revokeSession(array $params = []): void
    {
        $user = self::ownAccount();
        $hash = (string) ($params['session'] ?? '');

        if (preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
            Flash::set('error', t('flash.session_not_found'));
            Response::redirect('/account');
        }
        $current = Auth::sessionHash();
        if ($current !== null && hash_equals($current, $hash)) {
            Flash::set('error', t('flash.session_is_current'));
            Response::redirect('/account');
        }

        $ok = (new SessionRepository())->delete((int) $user['id'], $hash);
        Flash::set($ok ? 'success' : 'error', t($ok ? 'flash.session_ended' : 'flash.session_not_found'));
        Response::redirect('/account');
    }

    /** Alle anderen Sitzungen des Kontos beenden. Diese bleibt angemeldet. */
    public function revokeOthers(array $params = []): void
    {
        $user = self::ownAccount();
        (new SessionRepository())->deleteOthers((int) $user['id'], Auth::sessionHash() ?? '');

        Flash::set('success', t('flash.sessions_others_ended'));
        Response::redirect('/account');
    }

    /** Das eigene Konto mit Kennung, sonst zurück zur Anmeldung oder zum Konto. */
    private static function ownAccount(): array
    {
        $user = Auth::user();
        if ($user === null) {
            Response::redirect('/login');
        }
        if (!isset($user['id'])) {
            Response::redirect('/account');
        }

        return $user;
    }

    /** Name ändern. Die E-Mail bleibt, sie ist die Kennung für die Anmeldung. */
    public function updateProfile(array $params = []): void
    {
        $user = Auth::user();
        if ($user === null) {
            Response::redirect('/login');
        }

        if (!isset($user['id'])) {
            Response::redirect('/account');
        }
        $name = trim(Input::text('name'));

        if ($name === '' || mb_strlen($name) > 80) {
            Flash::set('error', t('flash.account_name_invalid'));
            Response::redirect('/account');
        }

        (new UserRepository())->updateName((int) $user['id'], $name);
        Flash::set('success', t('flash.account_saved'));
        Response::redirect('/account');
    }

    /** Eigenes Passwort ändern. Das alte muss mit. */
    public function updatePassword(array $params = []): void
    {
        $user = Auth::user();
        if ($user === null) {
            Response::redirect('/login');
        }
        if (!isset($user['id'])) {
            Response::redirect('/account');
        }

        $aktuell = Input::raw('current_password');
        $neu = Input::raw('new_password');
        $wiederholung = Input::raw('new_password_confirm');

        $repository = new UserRepository();

        // Der angemeldete Benutzer kommt ohne Passwort-Hash; für die Prüfung
        // wird er noch einmal vollständig geladen.
        $voll = $repository->findWithHash((int) $user['id']);

        if ($voll === null || !password_verify($aktuell, (string) $voll['password_hash'])) {
            Flash::set('error', t('flash.account_current_wrong'));
            Response::redirect('/account');
        }

        $problem = self::checkPassword($neu, $wiederholung, (string) $user['email']);
        if ($problem !== '') {
            Flash::set('error', $problem);
            Response::redirect('/account');
        }

        $repository->updatePassword((int) $user['id'], password_hash($neu, PASSWORD_DEFAULT));

        // Die Sitzung bekommt eine neue Kennung, und der neue Stand der
        // Sitzungszählung wird übernommen: diese Sitzung läuft weiter, jede
        // andere desselben Kontos ist damit hinfällig. Wer das alte Passwort
        // kannte und irgendwo eine Sitzung offen hat, ist draußen.
        session_regenerate_id(true);
        Auth::refreshSessionVersion();
        (new SessionRepository())->deleteOthers((int) $user['id'], Auth::sessionHash() ?? '');

        Flash::set('success', t('flash.account_password_changed'));
        Response::redirect('/account');
    }

    /** Mindestlänge aus der Konfiguration, nie unter acht Zeichen. */
    public static function minLength(): int
    {
        return max(8, (int) App::config('auth.min_password_length', 10));
    }

    /**
     * Prüft ein neues Passwort. Leere Rückgabe heißt: in Ordnung.
     * Bewusst wenige Regeln — Länge trägt mehr als erzwungene Sonderzeichen.
     */
    public static function checkPassword(string $neu, string $wiederholung, string $email): string
    {
        if ($neu !== $wiederholung) {
            return t('flash.account_password_mismatch');
        }

        if (mb_strlen($neu) < self::minLength()) {
            return t('flash.account_password_short', ['count' => self::minLength()]);
        }

        if (mb_strlen($neu) > 200) {
            return t('flash.account_password_long');
        }

        if ($email !== '' && mb_strtolower($neu) === mb_strtolower($email)) {
            return t('flash.account_password_email');
        }

        return '';
    }
}
