<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Der Anmeldedienst einer Webseite.
 *
 * Eine Webseite, die über Sernuvio läuft, kann ihre Besucher mit dem
 * Sernuvio-Konto anmelden lassen. Sernuvio ist dabei die Anmeldestelle, die
 * Webseite der Anwender.
 *
 * Gesprochen wird OpenID Connect im Code-Ablauf mit PKCE. Das ist nicht das
 * kürzeste Verfahren, aber das einzige, für das die üblichen Anwendungen
 * fertige Anschlüsse haben. Abweichungen von der üblichen Auslegung, jede mit
 * Absicht:
 *
 *   - PKCE ist Pflicht, und nur S256. "plain" ist kein Schutz.
 *   - Die Rücksprungadresse muss zeichengleich hinterlegt sein.
 *   - Das Zugriffsmerkmal ist ein Zufallswert aus der Datenbank, kein in sich
 *     prüfbares Merkmal: nur so lässt sich eine Anmeldung zurücknehmen.
 *   - Signiert wird mit RS256. Das Panel kann Ed25519 (siehe ClusterLogin und
 *     die Verbund-Anmeldung), aber die Anschlüsse der Webanwendungen können
 *     es meist nicht.
 */
final class WebsiteLogin
{
    /** Lebensdauer des Codes aus dem Rücksprung. Er wechselt nur den Browser. */
    public const CODE_SECONDS = 60;

    /** Lebensdauer des Zugriffsmerkmals für die Kontoangaben. */
    public const TOKEN_SECONDS = 3600;

    /** Lebensdauer des Anmeldescheins, den die Webseite prüft. */
    public const ID_TOKEN_SECONDS = 300;

    public const SCOPES = ['openid', 'profile', 'email'];

    private const KEY_BITS = 2048;
    private const KEY_DIR = 'login-server';
    private const KEY_FILE = 'key.pem';

    public static function isEnabled(): bool
    {
        return (bool) App::config('login_server.enabled', true);
    }

    /**
     * Die Adresse, unter der dieses Panel als Anmeldestelle auftritt.
     *
     * Sie steht in jedem Anmeldeschein und in der Beschreibung des Dienstes.
     * Die Anwender merken sie sich und vergleichen sie; sie darf also nicht
     * mit der Anfrage schwanken. Ohne Eintrag in der Konfiguration wird sie
     * aus der Anfrage gebildet — das ist richtig, solange das Panel unter
     * einer Adresse erreichbar ist, und der Grund, warum der Eintrag
     * existiert, sobald es mehrere sind.
     */
    public static function issuer(): string
    {
        $konfiguriert = (string) App::config('login_server.issuer', '');
        if ($konfiguriert !== '') {
            return rtrim($konfiguriert, '/');
        }

        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $schema = Security::isHttps() ? 'https' : 'http';

        return $schema . '://' . $host;
    }

    /** Sernuvio stellt nur über TLS aus: der Code und das Geheimnis gehen sonst im Klartext. */
    public static function canIssue(): bool
    {
        return self::isEnabled() && (Security::isHttps() || (bool) App::config('login_server.allow_plain', false));
    }

    // --- Anwender ----------------------------------------------------------

    public static function newClientId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function newSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hashSecret(string $secret): string
    {
        return password_hash($secret, PASSWORD_DEFAULT);
    }

    /**
     * Prüft das Geheimnis einer Webseite.
     *
     * Ohne Treffer wird trotzdem ein Hash gerechnet. Sonst antwortet die
     * Anmeldestelle auf eine unbekannte Kennung messbar schneller als auf
     * eine bekannte mit falschem Geheimnis, und damit verrät die Laufzeit,
     * welche Kennungen es gibt.
     */
    public static function verifySecret(?string $hash, string $secret): bool
    {
        if ($hash === null) {
            password_verify($secret, '$2y$10$' . str_repeat('x', 53));

            return false;
        }

        return password_verify($secret, $hash);
    }

    /**
     * Das neue Geheimnis für die eine Anzeige vormerken.
     *
     * Aufbewahrt wird es nur bis zur nächsten Seite, und nur in der Sitzung
     * dessen, der es ausgestellt hat. In der Datenbank steht es nur als Hash:
     * wer es verpasst, lässt ein neues ausstellen. Das ist unbequem und
     * richtig — ein Geheimnis, das sich jederzeit wieder anzeigen lässt, ist
     * ab der ersten Anzeige so gut geschützt wie die Oberfläche selbst.
     */
    public static function showSecretOnce(int $clientId, string $secret): void
    {
        $_SESSION['login_server_secret'] = ['client' => $clientId, 'secret' => $secret];
    }

    /** Das vorgemerkte Geheimnis abholen. Es ist danach fort. */
    public static function takeSecret(int $clientId): string
    {
        $vorgemerkt = $_SESSION['login_server_secret'] ?? null;
        unset($_SESSION['login_server_secret']);

        return is_array($vorgemerkt) && (int) ($vorgemerkt['client'] ?? 0) === $clientId
            ? (string) $vorgemerkt['secret'] : '';
    }

    /**
     * Eine Rücksprungadresse, wie sie hinterlegt werden darf.
     *
     * Verschlüsselt, mit Pfad, ohne Fragment und ohne Anmeldeteil. Im
     * Klartext nur die Adressen des eigenen Rechners: beim Einrichten einer
     * Anwendung, die noch gar nicht erreichbar ist, ist das der einzige
     * gangbare Weg, und über das Netz geht dabei nichts.
     */
    public static function isValidRedirectUri(string $uri): bool
    {
        // Das Rautezeichen wird hier auf der Zeichenkette geprüft, nicht am
        // Ergebnis von parse_url(): ein leeres Fragment ("…/zurueck#") taucht
        // dort gar nicht auf, gehört in eine hinterlegte Adresse aber nicht
        // hinein — verglichen wird später zeichengenau.
        if ($uri === '' || strlen($uri) > 500 || str_contains($uri, '#')
            || preg_match('/[\s\x00-\x1f\x7f]/', $uri) === 1) {
            return false;
        }

        $teile = parse_url($uri);

        // Jede Bedingung einzeln: isset() mit mehreren Argumenten verknüpft
        // mit UND, und eine Adresse mit Anmeldeteil käme sonst durch, solange
        // sie nicht auch ein Fragment hat.
        if (!is_array($teile) || !isset($teile['scheme'], $teile['host'])
            || isset($teile['fragment']) || isset($teile['user']) || isset($teile['pass'])) {
            return false;
        }

        $schema = strtolower((string) $teile['scheme']);
        $host = strtolower((string) $teile['host']);
        $eigenerRechner = in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);

        if ($schema === 'https') {
            return $eigenerRechner || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
                || Hosting::isValidHostname($host);
        }

        return $schema === 'http' && $eigenerRechner;
    }

    /**
     * Die Eingabe aus dem Formular in eine Liste bringen: je Zeile eine
     * Adresse, ohne Leerzeilen und ohne Wiederholungen.
     *
     * @return list<string>
     */
    public static function parseRedirectUris(string $input): array
    {
        $zeilen = preg_split('/\R/', $input) ?: [];
        $adressen = [];

        foreach ($zeilen as $zeile) {
            $zeile = trim($zeile);
            if ($zeile !== '' && !in_array($zeile, $adressen, true)) {
                $adressen[] = $zeile;
            }
        }

        return $adressen;
    }

    /**
     * Darf diese Rücksprungadresse benutzt werden?
     *
     * Zeichengleich und nichts anderes. Ein Präfixvergleich würde
     * "https://beispiel.de/zurück" auch für "https://beispiel.de/zurück.
     * fremder-host" gelten lassen, und dort landete dann der Code.
     *
     * @param array<string, mixed> $client
     */
    public static function allowsRedirect(array $client, string $uri): bool
    {
        foreach (self::parseRedirectUris((string) ($client['redirect_uris'] ?? '')) as $erlaubt) {
            if (hash_equals($erlaubt, $uri)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Darf sich dieses Konto an dieser Webseite anmelden?
     *
     * @param array<string, mixed> $client
     * @param array<string, mixed> $user
     * @param list<int> $members Konten der namentlichen Freigabe
     */
    public static function mayLogin(array $client, array $user, array $members): bool
    {
        if ((int) ($client['enabled'] ?? 0) !== 1) {
            return false;
        }

        return match ((string) ($client['access'] ?? 'admins')) {
            'all' => true,
            'admins' => Role::isAdmin((string) ($user['role'] ?? '')),
            'list' => in_array((int) ($user['id'] ?? 0), $members, true),
            default => false,
        };
    }

    // --- Anfragewerte ------------------------------------------------------

    /**
     * Die angefragten Bereiche, auf das Bekannte eingeschränkt.
     *
     * Unbekannte werden weggelassen, nicht abgelehnt: so lässt sich ein
     * Anschluss anbinden, der von Haus aus mehr anfragt, als hier zu holen
     * ist. "openid" ist immer dabei, sonst wäre es keine Anmeldung.
     *
     * @return list<string>
     */
    public static function scopes(string $requested): array
    {
        $gewuenscht = preg_split('/\s+/', trim($requested)) ?: [];
        $bereiche = ['openid'];

        foreach ($gewuenscht as $bereich) {
            if (in_array($bereich, self::SCOPES, true) && !in_array($bereich, $bereiche, true)) {
                $bereiche[] = $bereich;
            }
        }

        return $bereiche;
    }

    /** Der Prüfwert aus PKCE, wie er ankommen muss: 43 bis 128 Zeichen aus dem Base64url-Alphabet. */
    public static function isValidChallenge(string $challenge): bool
    {
        return preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $challenge) === 1;
    }

    /**
     * Gehört dieser Nachweis zum Prüfwert?
     *
     * Gerechnet wird S256, also der Hash des Nachweises. "plain" gibt es
     * nicht: dort wäre der Prüfwert der Nachweis, und wer die Anfrage
     * mitlesen kann, hätte beides.
     */
    public static function matchesChallenge(string $verifier, string $challenge): bool
    {
        if (!self::isValidChallenge($verifier)) {
            return false;
        }

        return hash_equals($challenge, self::base64UrlEncode(hash('sha256', $verifier, true)));
    }

    /** Ein Wert, der nur als Hash aufbewahrt wird: Code und Zugriffsmerkmal. */
    public static function newToken(): string
    {
        return self::base64UrlEncode(random_bytes(32));
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    // --- Anmeldeschein -----------------------------------------------------

    /**
     * Die Angaben zum Konto, die die Webseite erfährt.
     *
     * "sub" ist die Kennung des Kontos im Panel und bleibt, auch wenn Name
     * oder E-Mail wechseln. Daran hängt die Webseite ihren Benutzer auf.
     *
     * "email_verified" fehlt mit Absicht: Sernuvio prüft keine E-Mail-
     * Adressen. Das Merkmal auf true zu setzen wäre eine Behauptung, auf
     * false zu setzen lässt manche Anwendung die Anmeldung ablehnen. Wer
     * nichts weiß, sagt nichts.
     *
     * @param array<string, mixed> $user
     * @param list<string> $scopes
     * @return array<string, mixed>
     */
    public static function claims(array $user, array $scopes): array
    {
        $angaben = ['sub' => (string) (int) $user['id']];

        if (in_array('profile', $scopes, true)) {
            $angaben['name'] = (string) ($user['name'] ?? '');
            $angaben['preferred_username'] = (string) ($user['email'] ?? '');
            $angaben['sernuvio_role'] = (string) ($user['role'] ?? '');
        }

        if (in_array('email', $scopes, true)) {
            $angaben['email'] = (string) ($user['email'] ?? '');
        }

        return $angaben;
    }

    /**
     * Einen Anmeldeschein ausstellen und signieren.
     *
     * @param array<string, mixed> $claims
     */
    public static function signJwt(array $claims): string
    {
        $kopf = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => self::keyId()];
        $teile = self::base64UrlEncode(self::json($kopf)) . '.' . self::base64UrlEncode(self::json($claims));

        $signatur = '';
        if (openssl_sign($teile, $signatur, self::privateKey(), OPENSSL_ALGO_SHA256) !== true) {
            throw new RuntimeException('Der Anmeldeschein konnte nicht signiert werden.');
        }

        return $teile . '.' . self::base64UrlEncode($signatur);
    }

    /**
     * Der öffentliche Schlüssel in der Form, in der die Anwendungen ihn
     * abholen (JWKS).
     *
     * @return array<string, mixed>
     */
    public static function jwks(): array
    {
        $details = openssl_pkey_get_details(self::privateKey());
        if ($details === false || !isset($details['rsa']['n'], $details['rsa']['e'])) {
            throw new RuntimeException('Der Schlüssel des Anmeldedienstes ist unlesbar.');
        }

        return ['keys' => [[
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => self::keyId(),
            'n' => self::base64UrlEncode((string) $details['rsa']['n']),
            'e' => self::base64UrlEncode((string) $details['rsa']['e']),
        ]]];
    }

    /**
     * Die Beschreibung des Dienstes, die die Anwendungen selbst abrufen.
     *
     * @return array<string, mixed>
     */
    public static function discovery(): array
    {
        $herkunft = self::issuer();

        return [
            'issuer' => $herkunft,
            'authorization_endpoint' => $herkunft . '/oauth/authorize',
            'token_endpoint' => $herkunft . '/oauth/token',
            'userinfo_endpoint' => $herkunft . '/oauth/userinfo',
            'jwks_uri' => $herkunft . '/oauth/jwks',
            'scopes_supported' => self::SCOPES,
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code'],
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_post', 'client_secret_basic'],
            'code_challenge_methods_supported' => ['S256'],
            'claims_supported' => ['sub', 'name', 'preferred_username', 'email', 'sernuvio_role'],
        ];
    }

    // --- Schlüssel ---------------------------------------------------------

    public static function keyPath(): string
    {
        return App::root() . '/storage/' . self::KEY_DIR . '/' . self::KEY_FILE;
    }

    public static function hasKey(): bool
    {
        return is_file(self::keyPath());
    }

    /** Die Kennung des Schlüssels. Sie steht im Anmeldeschein und im JWKS. */
    public static function keyId(): string
    {
        $details = openssl_pkey_get_details(self::privateKey());
        $oeffentlich = is_array($details) ? (string) ($details['key'] ?? '') : '';

        return substr(hash('sha256', $oeffentlich), 0, 32);
    }

    /**
     * Der private Schlüssel, bei Bedarf einmalig erzeugt.
     *
     * Erzeugt wird unter einer Sperre, und danach wird noch einmal gelesen.
     * Ohne das könnten zwei gleichzeitige Anfragen je einen Schlüssel
     * anlegen; der zweite überschreibt den ersten, und jeder bis dahin
     * ausgestellte Anmeldeschein ließe sich mit dem veröffentlichten
     * Schlüssel nicht mehr prüfen.
     *
     * @return \OpenSSLAsymmetricKey
     */
    public static function privateKey(): object
    {
        static $schluessel = null;
        if ($schluessel !== null) {
            return $schluessel;
        }

        $pfad = self::keyPath();
        $gelesen = self::readKey($pfad);
        if ($gelesen !== null) {
            return $schluessel = $gelesen;
        }

        $ordner = dirname($pfad);
        if (!is_dir($ordner) && !@mkdir($ordner, 0700, true) && !is_dir($ordner)) {
            throw new RuntimeException('Der Ordner für den Schlüssel des Anmeldedienstes fehlt: ' . $ordner);
        }
        @chmod($ordner, 0700);

        $sperre = @fopen($pfad . '.lock', 'c');
        if ($sperre === false) {
            throw new RuntimeException('Der Schlüssel des Anmeldedienstes lässt sich nicht anlegen.');
        }

        try {
            flock($sperre, LOCK_EX);

            $gelesen = self::readKey($pfad);
            if ($gelesen !== null) {
                return $schluessel = $gelesen;
            }

            $neu = openssl_pkey_new([
                'private_key_bits' => self::KEY_BITS,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
            ]);
            $pem = '';
            if ($neu === false || openssl_pkey_export($neu, $pem) !== true) {
                throw new RuntimeException('Der Schlüssel des Anmeldedienstes konnte nicht erzeugt werden.');
            }

            // Erst daneben schreiben, dann umbenennen: so gibt es nie eine
            // halb geschriebene Schlüsseldatei, die beim Lesen Unsinn ergibt.
            $vorlaeufig = $pfad . '.' . bin2hex(random_bytes(6));
            if (@file_put_contents($vorlaeufig, $pem) === false) {
                throw new RuntimeException('Der Schlüssel des Anmeldedienstes ließ sich nicht ablegen.');
            }
            @chmod($vorlaeufig, 0600);
            if (!@rename($vorlaeufig, $pfad)) {
                @unlink($vorlaeufig);
                throw new RuntimeException('Der Schlüssel des Anmeldedienstes ließ sich nicht ablegen.');
            }

            return $schluessel = $neu;
        } finally {
            flock($sperre, LOCK_UN);
            fclose($sperre);
        }
    }

    /** @return \OpenSSLAsymmetricKey|null */
    private static function readKey(string $pfad): ?object
    {
        if (!is_file($pfad)) {
            return null;
        }

        $pem = @file_get_contents($pfad);
        $schluessel = is_string($pem) && $pem !== '' ? openssl_pkey_get_private($pem) : false;

        return $schluessel === false ? null : $schluessel;
    }

    // --- Kleinteile --------------------------------------------------------

    public static function base64UrlEncode(string $roh): string
    {
        return rtrim(strtr(base64_encode($roh), '+/', '-_'), '=');
    }

    /** @param array<string, mixed> $daten */
    private static function json(array $daten): string
    {
        return (string) json_encode($daten, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
