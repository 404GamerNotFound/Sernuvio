<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Customers;
use Sernuvio\Core\Input;
use Sernuvio\Core\LoginGuard;
use Sernuvio\Core\Response;
use Sernuvio\Core\SecondFactor;
use Sernuvio\Core\View;
use Sernuvio\Repositories\UserRepository;

final class AuthController
{
    private const PENDING = '2fa_pending';
    private const PENDING_SECONDS = 300;

    public function showLogin(array $params = []): void
    {
        if (Auth::check()) {
            Response::redirect('/');
        }

        $this->renderLogin();
    }

    public function login(array $params = []): void
    {
        $email = Input::text('email');
        $password = Input::raw('password');

        // Gezählt wird immer auf die E-Mail-Adresse des Kontos. Sonst gäbe es mit Adresse und Benutzername doppelt so viele Versuche.
        $user = (new UserRepository())->findByLogin($email);
        $konto = (string) ($user['email'] ?? $email);

        // Zuerst die Sperre: ohne das ließe sich das Passwort beliebig oft raten.
        $gesperrt = LoginGuard::lockedFor($konto);
        if ($gesperrt !== null) {
            http_response_code(429);
            $this->renderLogin($email, t('auth.locked', ['minutes' => (int) ceil($gesperrt / 60)]));

            return;
        }

        if (!Auth::passwordMatches($user, $password)) {
            LoginGuard::recordFailure($konto);
            AuditLog::record('login_failed', $email);

            // Gleiche Meldung für falsche E-Mail und falsches Passwort, damit sich
            // keine vorhandenen Konten erraten lassen.
            http_response_code(401);
            $this->renderLogin($email, t('auth.invalid'));

            return;
        }

        // Administratoren nur aus den erlaubten Netzen. Gezählt wird wie ein
        // Fehlversuch, damit Fail2ban auch hier greift.
        if (!Auth::networkAllows($user)) {
            LoginGuard::recordFailure($konto);
            AuditLog::record('login_blocked_network', $email);
            http_response_code(403);
            $this->renderLogin($email, t('auth.admin_network'));

            return;
        }

        if (($user['suspended_at'] ?? null) !== null) {
            http_response_code(403);
            $this->renderLogin($email, t('auth.suspended'));

            return;
        }

        // Mit Zwei-Faktor-Anmeldung folgt erst die Abfrage des Codes. Angemeldet
        // ist das Konto erst danach.
        if (SecondFactor::required((int) $user['id'])) {
            $_SESSION[self::PENDING] = ['user_id' => (int) $user['id'], 'email' => $konto, 'at' => time()];
            Response::redirect('/login/2fa');
        }

        LoginGuard::clear($konto);
        $this->finishLogin((int) $user['id']);
    }

    /** Die Abfrage des zweiten Faktors. Ohne laufende Anmeldung geht es zurück zur Anmeldung. */
    public function showSecondFactor(array $params = []): void
    {
        if ($this->pending() === null) {
            Response::redirect('/login');
        }

        $this->renderSecondFactor();
    }

    public function verifySecondFactor(array $params = []): void
    {
        $wartend = $this->pending();
        if ($wartend === null) {
            Response::redirect('/login');
        }
        $email = (string) $wartend['email'];
        $userId = (int) $wartend['user_id'];

        $gesperrt = LoginGuard::lockedFor($email);
        if ($gesperrt !== null) {
            http_response_code(429);
            $this->renderSecondFactor(t('auth.locked', ['minutes' => (int) ceil($gesperrt / 60)]));

            return;
        }

        $gueltig = SecondFactor::verify($userId, Input::text('code'));

        if (!$gueltig) {
            LoginGuard::recordFailure($email);
            http_response_code(401);
            $this->renderSecondFactor(t('auth.second_factor_invalid'));

            return;
        }

        unset($_SESSION[self::PENDING]);
        LoginGuard::clear($email);
        $this->finishLogin($userId);
    }

    /** Die noch gültige Anmeldung, die auf den zweiten Faktor wartet, oder null. */
    private function pending(): ?array
    {
        $wartend = $_SESSION[self::PENDING] ?? null;
        if (!is_array($wartend) || time() - (int) ($wartend['at'] ?? 0) > self::PENDING_SECONDS) {
            unset($_SESSION[self::PENDING]);

            return null;
        }

        return $wartend;
    }

    /** Anmeldung über einen einmaligen Link (Customers::loginLink). */
    public function link(array $params = []): void
    {
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        $user = Customers::redeem((string) ($_GET['token'] ?? ''));
        if ($user === null) {
            http_response_code(403);
            $this->renderLogin('', t('auth.link_invalid'));

            return;
        }
        $this->finishLogin((int) $user['id']);
    }

    private function finishLogin(int $userId): void
    {
        Auth::login($userId);
        $konto = (new UserRepository())->find($userId) ?? [];
        AuditLog::record('login_ok', (string) ($konto['email'] ?? ''), '', $konto);
        if (ClusterLoginController::resumeAfterLogin()) {
            Response::redirect(ClusterLoginController::AUTHORIZE_PATH);
        }

        // Wer über den Anmeldedienst einer Webseite hierher kam, soll dorthin
        // zurück und nicht auf der Übersicht des Panels landen.
        if (OpenIdController::resumeAfterLogin()) {
            Response::redirect(OpenIdController::AUTHORIZE_PATH);
        }

        Response::redirect('/');
    }

    private function renderSecondFactor(?string $error = null): void
    {
        View::render('auth/second-factor', ['title' => t('login.twofa_title'), 'error' => $error], 'layout-plain');
    }

    public function logout(array $params = []): void
    {
        Auth::logout();
        Response::redirect('/login');
    }

    private function renderLogin(string $email = '', ?string $error = null): void
    {
        View::render(
            'auth/login',
            ['title' => t('auth.title'), 'error' => $error, 'email' => $email],
            'layout-plain'
        );
    }
}
