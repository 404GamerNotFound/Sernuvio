<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\Auth;
use Sernuvio\Core\ClusterLogin;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\Role;
use Sernuvio\Core\Security;
use Sernuvio\Core\View;

final class ClusterLoginController
{
    public const AUTHORIZE_PATH = '/cluster-login/authorize';
    private const REQUEST = 'cluster_login_request';
    private const AUTHORIZATION = 'cluster_login_authorization';

    public function start(array $params = []): void
    {
        header('Cache-Control: no-store');
        $settings = ClusterLogin::settings();
        if (!ClusterLogin::canReceive() || Auth::check()) {
            Response::redirect('/login');
        }
        $nonce = bin2hex(random_bytes(32));
        $_SESSION[self::REQUEST] = ['nonce' => $nonce, 'expires' => time() + ClusterLogin::REQUEST_SECONDS];
        $query = http_build_query(['target' => $settings['origin'], 'challenge' => $nonce], '', '&', PHP_QUERY_RFC3986);

        $this->handoff($settings['issuer'] . self::AUTHORIZE_PATH . '?' . $query);
    }

    public function authorize(array $params = []): void
    {
        header('Cache-Control: no-store');
        $settings = $this->issuer();
        $target = Input::query('target');
        $challenge = Input::query('challenge');
        if ($target !== '' || $challenge !== '') {
            if ($settings === null || !in_array($target, $settings['targets'], true)
                || !ClusterLogin::nonceIsValid($challenge)) {
                $this->render('error');
                return;
            }
            $_SESSION[self::AUTHORIZATION] = [
                'target' => $target, 'nonce' => $challenge, 'expires' => time() + ClusterLogin::REQUEST_SECONDS,
            ];
        }
        $pending = self::pending(self::AUTHORIZATION);
        if ($settings === null || $pending === null || !in_array($pending['target'], $settings['targets'], true)) {
            $this->render('error');
            return;
        }
        $user = Auth::user();
        if ($user === null) {
            Response::redirect('/login');
        }
        if ($user['role'] !== Role::CLUSTER_ADMIN || !isset($user['id'])) {
            unset($_SESSION[self::AUTHORIZATION]);
            $this->render('role');
            return;
        }

        $this->render('confirm', $pending['target'], $pending['nonce']);
    }

    public function approve(array $params = []): void
    {
        header('Cache-Control: no-store');
        $settings = $this->issuer();
        $user = Auth::user();
        $pending = self::pending(self::AUTHORIZATION);
        unset($_SESSION[self::AUTHORIZATION]);
        $token = $settings === null || $user === null || $pending === null
            || $pending['target'] !== Input::raw('target')
            || !hash_equals($pending['nonce'], Input::raw('challenge')) ? null
            : ClusterLogin::issue($settings, $pending['target'], $pending['nonce'], $user, time());
        if ($token === null) {
            $this->render('error');
            return;
        }

        // The signed assertion stays out of server request URLs and access logs.
        $this->handoff($pending['target'] . '/cluster-login/complete#' . $token);
    }

    public function callback(array $params = []): void
    {
        header('Cache-Control: no-store');
        if (Auth::check()) {
            Response::redirect('/');
        }
        $this->render(ClusterLogin::canReceive() && self::pending(self::REQUEST) !== null ? 'complete' : 'error');
    }

    public function complete(array $params = []): void
    {
        header('Cache-Control: no-store');
        $settings = ClusterLogin::settings();
        $pending = self::pending(self::REQUEST);
        unset($_SESSION[self::REQUEST]);
        $token = Input::raw('assertion');
        if (Auth::check()) {
            Response::redirect('/');
        }
        if (!ClusterLogin::canReceive() || $pending === null
            || ClusterLogin::verify($settings, $token, time(), $pending['nonce']) === null) {
            $this->render('error');
            return;
        }
        Auth::loginCluster($token);
        Response::redirect('/');
    }

    public static function resumeAfterLogin(): bool
    {
        return self::pending(self::AUTHORIZATION) !== null && ClusterLogin::canIssue();
    }

    private static function pending(string $key): ?array
    {
        $pending = $_SESSION[$key] ?? null;

        return is_array($pending) && $pending['expires'] > time() ? $pending : null;
    }

    private function issuer(): ?array
    {
        return Security::isHttps() && Security::cookieSecure() && ClusterLogin::canIssue() ? ClusterLogin::settings() : null;
    }

    private function handoff(string $destination): void
    {
        // Keep both form submissions same-origin under the panel's CSP.
        // The rendered page then performs a top-level navigation to the configured panel.
        header('Referrer-Policy: no-referrer');
        $this->render('handoff', destination: $destination);
    }

    private function render(string $step, string $target = '', string $challenge = '', string $destination = ''): void
    {
        if ($step === 'error' || $step === 'role') {
            http_response_code($step === 'error' ? 400 : 403);
        }
        View::render('auth/cluster-login', [
            'title' => t('cluster_login.title'), 'step' => $step, 'target' => $target, 'challenge' => $challenge,
            'destination' => $destination,
        ], 'layout-plain');
    }
}
