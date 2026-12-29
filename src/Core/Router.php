<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Controllers\ComposerController;
use Sernuvio\Controllers\HostedBackupController;
use Sernuvio\Controllers\HostedCertController;
use Sernuvio\Controllers\HostedCronController;
use Sernuvio\Controllers\HostedGitController;
use Sernuvio\Controllers\HostedLogController;
use Sernuvio\Controllers\HostedRulesController;
use Sernuvio\Controllers\HostedWebsiteController;
use Sernuvio\Controllers\NodeAppController;
use Sernuvio\Controllers\PythonController;
use Sernuvio\Controllers\SubdomainController;
use Sernuvio\Controllers\WebsiteController;
use Sernuvio\Controllers\WebsiteMoveController;
use Sernuvio\Repositories\TwoFactorRepository;
use Sernuvio\Repositories\WebsiteRepository;

final class Router
{
    /**
     * @var list<array{
     *     method: string, regex: string, handler: array{0: class-string, 1: string}|\Closure,
     *     auth: bool, admin: bool, csrf: bool
     * }>
     */
    private array $routes = [];

    /** @param array{0: class-string, 1: string}|\Closure $handler Closure nur für Seiten der Plugins */
    public function get(string $path, array|\Closure $handler, bool $auth = true, bool $admin = false): void
    {
        $this->add('GET', $path, $handler, $auth, $admin);
    }

    /**
     * @param array{0: class-string, 1: string} $handler
     * @param bool $csrf Sitzungsmerkmal gegen fremde Formulare verlangen.
     *                   Nur dort abschalten, wo kein Browser ruft und sich
     *                   der Aufrufer anders ausweist — siehe /oauth/token.
     */
    public function post(string $path, array|\Closure $handler, bool $auth = true, bool $admin = false, bool $csrf = true): void
    {
        $this->add('POST', $path, $handler, $auth, $admin, $csrf);
    }

    /** @param array{0: class-string, 1: string} $handler */
    private function add(string $method, string $path, array|\Closure $handler, bool $auth, bool $admin, bool $csrf = true): void
    {
        // "{id}" wird zu einer benannten Regex-Gruppe
        $regex = (string) preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $path);

        $this->routes[] = [
            'method' => $method,
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
            'auth' => $auth,
            'admin' => $admin,
            'csrf' => $csrf,
        ];
    }

    /** @param bool $csrf nur die App-Brücke schaltet das ab: sie kommt mit einem Schlüssel statt mit einem Cookie */
    public function dispatch(string $method, string $uri, bool $csrf = true): void
    {
        $path = '/' . trim((string) (parse_url($uri, PHP_URL_PATH) ?? '/'), '/');
        $pathFound = false;
        Auth::useOwn(preg_match('#^/(?:account|oauth|logout|acting)(?:/|$)#', $path) === 1);

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }
            $pathFound = true;

            if ($route['method'] !== $method) {
                continue;
            }

            if ($csrf && $method === 'POST' && $route['csrf'] && !Csrf::verify($_POST['_token'] ?? null)) {
                $this->fail(419, 'error.419');
                return;
            }

            if ($route['auth'] && !Auth::check()) {
                Response::redirect('/login');
            }

            if ($route['admin'] && !Auth::isAdmin()) {
                $this->fail(403, 'error.403');
                return;
            }

            if ($route['auth'] && ($grund = self::actingProblem($method, $path)) !== '') {
                $this->fail(403, $grund);
                return;
            }

            if ($route['auth'] && self::secondFactorMissing($path)) {
                Flash::set('error', t('security.2fa_required_flash'));
                Response::redirect('/account#sv-2fa');
            }

            if ($method === 'POST' && $route['auth'] && !License::permits($path)) {
                Flash::set('error', t(Auth::isAdmin() ? 'license.locked' : 'license.locked_customer'));
                Response::redirect(Auth::isAdmin() ? '/settings/license' : '/');
            }

            $params = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
            // Während eines Umzugs ginge jede Änderung verloren
            if ($method === 'POST' && str_starts_with($path, '/websites/') && isset($params['id']) && WebsiteMove::running((int) $params['id'])) {
                Flash::set('error', t('move.running'));
                Response::redirect('/websites/' . (int) $params['id']);
            }
            [$class, $action] = $route['handler'] instanceof \Closure ? ['', ''] : $route['handler'];
            if (!in_array($class, [HostedWebsiteController::class, HostedCertController::class,
                    HostedBackupController::class, HostedCronController::class, HostedLogController::class,
                    HostedRulesController::class, HostedGitController::class, SubdomainController::class, WebsiteMoveController::class], true)
                && !($class === WebsiteController::class && in_array($action, ['show', 'retryCms', 'destroy'], true))
                && str_starts_with($path, '/websites/') && isset($params['id'])) {
                $website = (new WebsiteRepository())->find((int) $params['id']);
                if ($website !== null && HostedSite::needsRemoteView($website)
                    && !(in_array($class, [ComposerController::class, PythonController::class, NodeAppController::class], true)
                        && ComposerManager::isRemote($website) && $website['status'] === 'active')) {
                    $this->fail(404, 'error.404');
                    return;
                }
            }
            $class === '' ? ($route['handler'])($params) : (new $class())->$action($params);

            return;
        }

        $this->fail($pathFound ? 405 : 404, $pathFound ? 'error.405' : 'error.404');
    }

    /**
     * Was im Konto eines anderen nicht geht: Rechnungen, Zugänge und Kunden gehören dem Besitzer, in Matomo bliebe eine
     * Anmeldung als er zurück. Wer nur ansehen darf, ändert nichts.
     */
    private static function actingProblem(string $method, string $path): string
    {
        $acting = Auth::acting();
        if ($acting === null || preg_match('#^/(?:account|oauth|logout|acting|language)(?:/|$)#', $path) === 1) {
            return '';
        }
        if (preg_match('#^/analytics-login(?:/|$)#', $path) === 1
            || ($acting['level'] !== 'admin' && preg_match('#^/(?:billing|team|customers)(?:/|$)#', $path) === 1)) {
            return 'acting.not_here';
        }

        return $acting['level'] === 'read' && $method !== 'GET' ? 'acting.read_only' : '';
    }

    /** Gibt es diese Adresse in der Oberfläche? Für die Prüfung der App-Brücke. */
    public function knows(string $method, string $path): bool
    {
        foreach ($this->routes as $route) {
            if ($route['method'] === $method && preg_match($route['regex'], $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ist die Zwei-Faktor-Anmeldung für Administratoren Pflicht, kommt ein Admin
     * ohne sie nur noch auf sein Konto, um sie einzurichten, und zur Abmeldung.
     */
    private static function secondFactorMissing(string $path): bool
    {
        if ($path === '/account' || str_starts_with($path, '/account/') || $path === '/logout') {
            return false;
        }

        return self::lacksSecondFactor(Auth::real());
    }

    /**
     * Auch für die REST-API: Dort gälte die Pflicht sonst nicht.
     *
     * @param array<string, mixed>|null $user
     */
    public static function lacksSecondFactor(?array $user): bool
    {
        // Über die Cluster-Anmeldung gibt es kein lokales Konto; geprüft hat das Anmeldepanel.
        return isset($user['id']) && SecuritySettings::requireAdmin2fa() && Role::isAdmin((string) ($user['role'] ?? ''))
            && !(new TwoFactorRepository())->enabled((int) $user['id']);
    }

    /** @param string $messageKey Übersetzungsschlüssel der Fehlermeldung */
    private function fail(int $code, string $messageKey): void
    {
        http_response_code($code);
        View::render(
            'error',
            [
                'title' => t('error.title', ['code' => $code]),
                'code' => $code,
                'message' => t($messageKey),
            ],
            Auth::check() ? 'layout' : 'layout-plain'
        );
    }
}
