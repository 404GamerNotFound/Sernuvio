<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\App;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Csrf;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Core\WebsiteLogin;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteLoginRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Die Anmeldestelle, mit der sich Webseiten verbinden (OpenID Connect).
 *
 * Hier reden nicht Menschen mit Sernuvio, sondern Webseiten — bis auf einen
 * Schritt: die Zustimmung. Deshalb steht die Bedienoberfläche des Dienstes
 * nicht hier, sondern im WebsiteLoginController.
 *
 * Bei Fehlern gilt die Regel des Verfahrens: solange Webseite und
 * Rücksprungadresse nicht geprüft sind, wird nichts weitergeleitet, sondern
 * eine Seite angezeigt. Eine Weiterleitung an eine ungeprüfte Adresse wäre
 * genau der Weg, auf dem eine fremde Seite den Dienst als Sprungbrett
 * benutzt.
 */
final class OpenIdController
{
    public const AUTHORIZE_PATH = '/oauth/authorize';
    private const PENDING = 'openid_request';

    /** Die Beschreibung des Dienstes. Hier holen die Anwendungen alles Weitere. */
    public function discovery(array $params = []): void
    {
        if (!WebsiteLogin::isEnabled()) {
            $this->json(['error' => 'not_found'], 404);

            return;
        }

        $this->json(WebsiteLogin::discovery());
    }

    /** Der öffentliche Schlüssel, mit dem die Anmeldescheine geprüft werden. */
    public function jwks(array $params = []): void
    {
        if (!WebsiteLogin::isEnabled()) {
            $this->json(['error' => 'not_found'], 404);

            return;
        }

        try {
            $this->json(WebsiteLogin::jwks());
        } catch (Throwable) {
            $this->json(['error' => 'server_error'], 500);
        }
    }

    /**
     * Der Einstieg: die Webseite schickt den Besucher hierher.
     *
     * Die Route verlangt keine Anmeldung, obwohl sie eine braucht. Sie merkt
     * sich die Anfrage erst und schickt dann zur Anmeldung — sonst wäre die
     * Anfrage nach dem Anmelden verloren und der Besucher landete auf der
     * Übersicht des Panels statt wieder auf seiner Webseite.
     */
    public function authorize(array $params = []): void
    {
        header('Cache-Control: no-store');

        $anfrage = $this->readRequest();
        if ($anfrage === null) {
            return;
        }

        // Die geprüfte Anfrage bleibt in der Sitzung — vor der Anmeldung, um
        // sie nicht zu verlieren, und danach, weil die Zustimmung sie von
        // dort nimmt. Über versteckte Formularfelder geführt, könnte der
        // Besucher zwischen Frage und Zustimmung etwas anderes einsetzen als
        // das, was ihm angezeigt wurde.
        $_SESSION[self::PENDING] = $anfrage + ['expires' => time() + 600];

        if (!Auth::check()) {
            Response::redirect('/login');
        }

        $repository = new WebsiteLoginRepository();
        $client = $repository->findByClientId($anfrage['client_id']);
        $user = Auth::real(); // Nie das Konto, in dem gerade gearbeitet wird: Mit „nur ansehen“ käme man sonst als dessen Besitzer in die Webseite
        if ($client === null || $user === null) {
            $this->page('error');

            return;
        }

        $clientRowId = (int) $client['id'];

        if (!WebsiteLogin::mayLogin($client, $user, $repository->members($clientRowId))) {
            $this->page('denied', $this->websiteName($client));

            return;
        }

        $scopes = WebsiteLogin::scopes($anfrage['scope']);

        if ($repository->hasConsent($clientRowId, (int) $user['id'], implode(' ', $scopes))) {
            $this->issueCode($anfrage, $client, $user, $scopes);
        }

        $this->page('confirm', $this->websiteName($client), $scopes);
    }

    /** Die Zustimmung des Besuchers. Von hier geht es zurück zur Webseite. */
    public function approve(array $params = []): void
    {
        header('Cache-Control: no-store');

        $anfrage = self::resumeAfterLogin() ? $_SESSION[self::PENDING] : null;
        if (!is_array($anfrage)) {
            $this->page('expired');

            return;
        }

        $repository = new WebsiteLoginRepository();
        $client = $repository->findByClientId((string) $anfrage['client_id']);
        $user = Auth::real(); // Nie das Konto, in dem gerade gearbeitet wird: Mit „nur ansehen“ käme man sonst als dessen Besitzer in die Webseite

        if ($client === null || $user === null || !WebsiteLogin::canIssue()
            || !WebsiteLogin::isValidChallenge((string) $anfrage['challenge'])
            || !WebsiteLogin::allowsRedirect($client, (string) $anfrage['redirect_uri'])) {
            $this->page('error');

            return;
        }

        if (!WebsiteLogin::mayLogin($client, $user, $repository->members((int) $client['id']))) {
            $this->page('denied', $this->websiteName($client));

            return;
        }

        $scopes = WebsiteLogin::scopes($anfrage['scope']);
        $repository->rememberConsent((int) $client['id'], (int) $user['id'], implode(' ', $scopes));

        $this->issueCode($anfrage, $client, $user, $scopes);
    }

    /**
     * Code gegen Anmeldeschein und Zugriffsmerkmal tauschen.
     *
     * Hier ruft der Server der Webseite, nicht der Browser. Deshalb gibt es
     * kein Sitzungsmerkmal gegen fremde Formulare (CSRF): ausgewiesen wird
     * sich mit der Kennung und dem Geheimnis der Webseite.
     */
    public function token(array $params = []): void
    {
        header('Cache-Control: no-store');

        if (!WebsiteLogin::canIssue()) {
            $this->json(['error' => 'invalid_request', 'error_description' => 'TLS required'], 400);

            return;
        }

        [$clientId, $secret] = $this->clientCredentials();
        $repository = new WebsiteLoginRepository();
        $client = $clientId === '' ? null : $repository->findByClientId($clientId);

        if (!WebsiteLogin::verifySecret($client === null ? null : (string) $client['secret_hash'], $secret)
            || $client === null || (int) $client['enabled'] !== 1) {
            $this->json(['error' => 'invalid_client'], 401);

            return;
        }

        if (Input::text('grant_type') !== 'authorization_code') {
            $this->json(['error' => 'unsupported_grant_type'], 400);

            return;
        }

        $code = Input::raw('code');
        $eintrag = $code === '' ? null : $repository->claimCode(WebsiteLogin::hashToken($code));

        // Der Code gilt nur für die Webseite, die ihn bekommen hat, nur mit
        // derselben Rücksprungadresse, nur mit dem passenden Nachweis und nur
        // solange das Konto unverändert ist.
        if ($eintrag === null
            || (int) $eintrag['client_id'] !== (int) $client['id']
            || strtotime((string) $eintrag['expires_at'] . ' UTC') < time()
            || !hash_equals((string) $eintrag['redirect_uri'], Input::raw('redirect_uri'))
            || !WebsiteLogin::matchesChallenge(Input::raw('code_verifier'), (string) $eintrag['challenge'])) {
            $this->json(['error' => 'invalid_grant'], 400);

            return;
        }

        $user = (new UserRepository())->find((int) $eintrag['user_id']);
        if ($user === null || $user['suspended_at'] !== null || (int) $user['session_version'] !== (int) $eintrag['user_version']) {
            $this->json(['error' => 'invalid_grant'], 400);

            return;
        }

        $scopes = WebsiteLogin::scopes((string) $eintrag['scope']);
        $jetzt = time();
        $merkmal = WebsiteLogin::newToken();

        $repository->purgeExpired();
        $repository->createToken(
            WebsiteLogin::hashToken($merkmal),
            (int) $client['id'],
            (int) $user['id'],
            $scopes,
            (int) $user['session_version'],
            $jetzt + WebsiteLogin::TOKEN_SECONDS
        );

        $angaben = WebsiteLogin::claims($user, $scopes) + [
            'iss' => WebsiteLogin::issuer(),
            'aud' => (string) $client['client_id'],
            'iat' => $jetzt,
            'exp' => $jetzt + WebsiteLogin::ID_TOKEN_SECONDS,
            // Kein auth_time: Wann sich der Benutzer angemeldet hat, ist hier nicht bekannt
        ];
        if ((string) $eintrag['nonce'] !== '') {
            $angaben['nonce'] = (string) $eintrag['nonce'];
        }

        try {
            $schein = WebsiteLogin::signJwt($angaben);
        } catch (Throwable) {
            $this->json(['error' => 'server_error'], 500);

            return;
        }

        $this->json([
            'access_token' => $merkmal,
            'token_type' => 'Bearer',
            'expires_in' => WebsiteLogin::TOKEN_SECONDS,
            'id_token' => $schein,
            'scope' => implode(' ', $scopes),
        ]);
    }

    /**
     * Die Angaben zum angemeldeten Konto.
     *
     * Geprüft wird nicht nur das Merkmal, sondern auch, ob das Konto noch da
     * und unverändert ist. Ein gelöschtes Konto und ein gewechseltes Passwort
     * beenden die Anmeldung damit sofort, nicht erst nach einer Stunde.
     */
    public function userinfo(array $params = []): void
    {
        header('Cache-Control: no-store');

        $merkmal = $this->bearerToken();
        if ($merkmal === '') {
            header('WWW-Authenticate: Bearer realm="Sernuvio"');
            $this->json(['error' => 'invalid_token'], 401);

            return;
        }

        $repository = new WebsiteLoginRepository();
        $eintrag = $repository->findToken(WebsiteLogin::hashToken($merkmal));
        $user = $eintrag === null ? null : (new UserRepository())->find((int) $eintrag['user_id']);

        if ($eintrag === null || $user === null || $user['suspended_at'] !== null || (int) $eintrag['enabled'] !== 1
            || (int) $user['session_version'] !== (int) $eintrag['user_version']) {
            header('WWW-Authenticate: Bearer realm="Sernuvio", error="invalid_token"');
            $this->json(['error' => 'invalid_token'], 401);

            return;
        }

        $this->json(WebsiteLogin::claims($user, WebsiteLogin::scopes((string) $eintrag['scope'])));
    }

    /** Nach dem Anmelden zurück zur wartenden Anfrage der Webseite. */
    public static function resumeAfterLogin(): bool
    {
        $wartend = $_SESSION[self::PENDING] ?? null;

        return is_array($wartend) && (int) ($wartend['expires'] ?? 0) > time();
    }

    // --- Innereien ---------------------------------------------------------

    /**
     * Die Anfrage der Webseite lesen und prüfen — aus der Adresse oder aus
     * der wartenden Anfrage in der Sitzung.
     *
     * Liefert null, wenn schon geantwortet wurde.
     *
     * @return array<string, string>|null
     */
    private function readRequest(): ?array
    {
        $aus = Input::query('client_id') !== '' ? [
            'client_id' => Input::query('client_id'),
            'redirect_uri' => (string) ($_GET['redirect_uri'] ?? ''),
            'state' => (string) ($_GET['state'] ?? ''),
            'scope' => Input::query('scope'),
            'nonce' => Input::query('nonce'),
            'challenge' => Input::query('code_challenge'),
            'method' => Input::query('code_challenge_method'),
            'response_type' => Input::query('response_type'),
        ] : null;

        if ($aus === null) {
            $wartend = self::resumeAfterLogin() ? $_SESSION[self::PENDING] : null;
            if (!is_array($wartend)) {
                $this->page('error');

                return null;
            }
            $aus = $wartend;
        }

        $client = (new WebsiteLoginRepository())->findByClientId((string) $aus['client_id']);

        // Erst Webseite und Rücksprungadresse. Bis die stimmen, wird nichts
        // weitergeleitet — auch kein Fehler.
        if (!WebsiteLogin::canIssue() || $client === null
            || !WebsiteLogin::allowsRedirect($client, (string) $aus['redirect_uri'])) {
            $this->page('error');

            return null;
        }

        // Ab hier darf der Fehler zurück an die Webseite: sie ist bekannt,
        // und ihr Anschluss kann damit etwas anfangen.
        if ((string) ($aus['response_type'] ?? 'code') !== 'code') {
            $this->handBack($client, (string) $aus['redirect_uri'], [
                'error' => 'unsupported_response_type',
                'state' => (string) $aus['state'],
            ]);
        }

        if (strtoupper((string) ($aus['method'] ?? 'S256')) !== 'S256'
            || !WebsiteLogin::isValidChallenge((string) $aus['challenge'])) {
            $this->handBack($client, (string) $aus['redirect_uri'], [
                'error' => 'invalid_request',
                'error_description' => 'code_challenge_method=S256 required',
                'state' => (string) $aus['state'],
            ]);
        }

        return [
            'client_id' => (string) $aus['client_id'],
            'redirect_uri' => (string) $aus['redirect_uri'],
            'state' => (string) $aus['state'],
            'scope' => (string) $aus['scope'],
            'nonce' => (string) $aus['nonce'],
            'challenge' => (string) $aus['challenge'],
        ];
    }

    /**
     * Code ausstellen und zurück zur Webseite. Beendet die Ausführung.
     *
     * @param array<string, string> $anfrage
     * @param array<string, mixed> $client
     * @param array<string, mixed> $user
     * @param list<string> $scopes
     */
    private function issueCode(array $anfrage, array $client, array $user, array $scopes): never
    {
        unset($_SESSION[self::PENDING]);

        $repository = new WebsiteLoginRepository();
        $code = WebsiteLogin::newToken();

        $repository->purgeExpired();
        $repository->createCode(
            WebsiteLogin::hashToken($code),
            (int) $client['id'],
            (int) $user['id'],
            $anfrage['redirect_uri'],
            $anfrage['challenge'],
            $anfrage['nonce'],
            $scopes,
            (int) $user['session_version'],
            time() + WebsiteLogin::CODE_SECONDS
        );

        $this->handBack($client, $anfrage['redirect_uri'], [
            'code' => $code,
            'state' => $anfrage['state'],
        ]);
    }

    /**
     * Zurück zur Webseite.
     *
     * Die Adresse wird hier noch einmal gegen die hinterlegten geprüft, auch
     * wenn der Aufrufer das schon getan hat. Response::redirect() leitet
     * ausschließlich innerhalb des Panels weiter; dies ist die einzige
     * Stelle, die nach draußen leitet, und sie soll ihre Bedingung selbst
     * tragen statt sich auf den Aufrufer zu verlassen.
     *
     * @param array<string, mixed> $client
     * @param array<string, string> $werte
     */
    private function handBack(array $client, string $redirectUri, array $werte): never
    {
        if (!WebsiteLogin::allowsRedirect($client, $redirectUri)) {
            $this->page('error');
            exit;
        }

        $werte = array_filter($werte, static fn (string $wert): bool => $wert !== '');
        $trenner = str_contains($redirectUri, '?') ? '&' : '?';

        header('Cache-Control: no-store');
        header('Location: ' . $redirectUri . $trenner . http_build_query($werte, '', '&', PHP_QUERY_RFC3986));
        exit;
    }

    /** Kennung und Geheimnis der Webseite, aus dem Formular oder aus der Kopfzeile. */
    private function clientCredentials(): array
    {
        $kopf = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');

        if (stripos($kopf, 'Basic ') === 0) {
            $roh = base64_decode(substr($kopf, 6), true);
            if (is_string($roh) && str_contains($roh, ':')) {
                [$kennung, $geheimnis] = explode(':', $roh, 2);

                // In der Kopfzeile stehen beide Teile prozentkodiert.
                return [urldecode($kennung), urldecode($geheimnis)];
            }
        }

        return [Input::text('client_id'), Input::raw('client_secret')];
    }

    private function bearerToken(): string
    {
        $kopf = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');

        return stripos($kopf, 'Bearer ') === 0 ? trim(substr($kopf, 7)) : '';
    }

    /** @param array<string, mixed> $daten */
    private function json(array $daten, int $code = 200): void
    {
        // Über Response::json auch mit Cache-Control: no-store — für Token-Antworten
        // schreibt RFC 6749 (5.1) das vor; vorher fehlte es.
        Response::json($daten, $code);
    }

    /** @param array<string, mixed> $client */
    private function websiteName(array $client): string
    {
        $website = (new WebsiteRepository())->find((int) $client['website_id']);

        return $website === null ? '' : (string) $website['domain'];
    }

    /** @param list<string> $scopes */
    private function page(string $step, string $website = '', array $scopes = []): void
    {
        if ($step !== 'confirm') {
            http_response_code($step === 'denied' ? 403 : 400);
        }

        View::render('auth/openid', [
            'title' => t('openid.title'),
            'step' => $step,
            'website' => $website,
            'scopes' => $scopes,
            'token' => Csrf::token(),
            'support' => (string) App::config('login_server.support', ''),
        ], 'layout-plain');
    }
}
