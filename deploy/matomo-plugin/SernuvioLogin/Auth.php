<?php

namespace Piwik\Plugins\SernuvioLogin;

use Piwik\AuthResult;
use Piwik\Plugins\UsersManager\Model as UsersModel;

/**
 * Meldet genau den Benutzer an, für den Controller::sso ein gültiges Ticket geprüft hat.
 * Wird nur dort benutzt, nie als allgemeine Anmeldung registriert.
 */
class Auth implements \Piwik\Auth
{
    private ?string $token = null;

    public function __construct(private string $login)
    {
    }

    public function getName()
    {
        return 'SernuvioLogin';
    }

    public function setTokenAuth(#[\SensitiveParameter] $token_auth)
    {
        $this->token = $token_auth;
    }

    public function getLogin()
    {
        return $this->login;
    }

    public function getTokenAuthSecret()
    {
        return $this->token;
    }

    public function setLogin($login)
    {
        // fest auf den geprüften Benutzer
    }

    public function setPassword(#[\SensitiveParameter] $password)
    {
    }

    public function setPasswordHash(#[\SensitiveParameter] $passwordHash)
    {
    }

    public function authenticate()
    {
        $model = new UsersModel();
        $user = $model->getUser($this->login);
        if (empty($user['login'])) {
            return new AuthResult(AuthResult::FAILURE, $this->login, null);
        }
        // Zufälliger Schlüssel für die Sitzung, wie bei der Anmeldung mit Passwort
        $this->token = $model->generateRandomTokenAuth();
        $code = (int) $user['superuser_access'] ? AuthResult::SUCCESS_SUPERUSER_AUTH_CODE : AuthResult::SUCCESS;

        return new AuthResult($code, $user['login'], $this->token);
    }
}
