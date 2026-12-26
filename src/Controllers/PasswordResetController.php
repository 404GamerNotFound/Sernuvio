<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\Input;
use Sernuvio\Core\PasswordReset;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;

/** Die Seiten zum Zurücksetzen des Passworts. Alle ohne Anmeldung erreichbar. */
final class PasswordResetController
{
    public function forgot(array $params = []): void
    {
        $this->renderForgot();
    }

    public function sendLink(array $params = []): void
    {
        PasswordReset::requestLater(Input::text('email'));

        // Immer dieselbe Antwort, damit sich vorhandene Konten nicht erkennen lassen.
        $this->renderForgot(t('reset.sent'));
    }

    public function reset(array $params = []): void
    {
        $token = (string) ($_GET['token'] ?? '');
        if (PasswordReset::verify($token) === null) {
            $this->renderReset(null, '', false);
        }

        $this->renderReset($token, '', true);
    }

    public function save(array $params = []): void
    {
        $token = Input::raw('token');
        $konto = PasswordReset::verify($token);
        if ($konto === null) {
            $this->renderReset(null, '', false);
        }

        $neu = Input::raw('new_password');
        $wiederholung = Input::raw('new_password_confirm');
        $problem = AccountController::checkPassword($neu, $wiederholung, (string) $konto['email']);
        if ($problem !== '') {
            $this->renderReset($token, $problem, true);
        }

        if (!PasswordReset::complete($token, password_hash($neu, PASSWORD_DEFAULT))) {
            $this->renderReset(null, '', false);
        }

        $this->renderReset(null, '', false, true);
    }

    private function renderForgot(?string $meldung = null): void
    {
        View::render('auth/forgot', [
            'title' => t('reset.title'),
            'message' => $meldung,
        ], 'layout-plain');
    }

    /** @param ?string $token null, wenn kein gültiger Link vorliegt */
    private function renderReset(?string $token, string $fehler, bool $gueltig, bool $fertig = false): never
    {
        View::render('auth/reset', [
            'title' => t('reset.title'),
            'token' => $token ?? '',
            'error' => $fehler,
            'valid' => $gueltig,
            'done' => $fertig,
            'minLength' => AccountController::minLength(),
        ], 'layout-plain');

        exit;
    }
}
