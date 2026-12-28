<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\MemberRepository;
use Sernuvio\Repositories\SessionRepository;
use Sernuvio\Repositories\UserRepository;

final class Auth
{
    /** @var array<string, mixed>|null */
    private static ?array $user = null;

    /** @var array<string, mixed>|null Wer wirklich angemeldet ist */
    private static ?array $real = null;

    /** @var array{user: array<string, mixed>, level: string}|false|null false = noch nicht nachgesehen */
    private static array|false|null $acting = false;

    private static bool $own = false;

    /** Schlüssel in der Sitzung für das Token dieser Anmeldung. */
    private const ROW = 'session_row';

    /**
     * Fester bcrypt-Wert ohne zugehöriges Passwort (Kosten 12 wie PHP 8.4). Gegen ihn wird
     * geprüft, wenn es das Konto nicht gibt: sonst antwortet die Anmeldung für unbekannte
     * E-Mail-Adressen messbar schneller, und vorhandene Konten ließen sich an der Laufzeit
     * erkennen — trotz gleicher Meldung.
     */
    private const TIMING_DUMMY_HASH = '$2y$12$/H.aQC1M1dus9yOyGefwE.pyOVCNaaxl6seiPzD9ApyHNfcC70ZVa';

    /**
     * Passwort eines Kontos prüfen, mit gleicher Laufzeit für fehlende Konten.
     *
     * @param array<string, mixed>|null $user Zeile mit password_hash (findByEmail/findWithHash)
     */
    public static function passwordMatches(?array $user, string $password): bool
    {
        if ($user === null || !is_string($user['password_hash'] ?? null) || $user['password_hash'] === '') {
            password_verify($password, self::TIMING_DUMMY_HASH);

            return false;
        }

        return password_verify($password, $user['password_hash']);
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function id(): ?int
    {
        $user = self::user();

        return isset($user['id']) ? (int) $user['id'] : null;
    }

    /**
     * Das Konto, für das gerade gearbeitet wird: das eigene oder das eines Kunden (siehe actFor). Alle Rechte und
     * Eigentumsfragen laufen hierüber. Wer wirklich angemeldet ist, sagt real().
     *
     * @return array<string, mixed>|null
     */
    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user;
        }
        $real = self::real();
        $acting = self::$own ? null : self::acting();

        return self::$user = $acting === null ? $real : $acting['user'];
    }

    /**
     * Darf die angemeldete Person in diesem Konto arbeiten, und wie weit?
     * admin: Administrator · manage: Wiederverkäufer oder Zugang zum Verwalten · read: nur ansehen
     *
     * @param array<string, mixed> $ziel
     */
    public static function mayActFor(array $ziel): ?string
    {
        $real = self::real();
        if (($ziel['suspended_at'] ?? null) !== null && ($real === null || !(Role::isAdmin((string) $real['role']) || (int) ($ziel['reseller_id'] ?? 0) === (int) ($real['id'] ?? 0)))) {
            return null;
        }
        if ($real === null || ($ziel['role'] ?? '') !== Role::USER || (int) $ziel['id'] === (int) ($real['id'] ?? 0)) {
            return null;
        }
        if (Role::isAdmin((string) $real['role'])) {
            return 'admin';
        }
        if ((int) ($real['reseller'] ?? 0) === 1 && (int) ($ziel['reseller_id'] ?? 0) === (int) $real['id']) {
            return 'manage';
        }
        $stufe = (new MemberRepository())->level((int) $ziel['id'], (int) $real['id']);

        return in_array($stufe, ['manage', 'read'], true) ? $stufe : null;
    }

    /** @return array{user: array<string, mixed>, level: string}|null */
    public static function acting(): ?array
    {
        if (self::$acting !== false) {
            return self::$acting;
        }
        self::$acting = null;
        $real = self::real();
        // Ohne Sitzung (API, Planer) handelt niemand für andere
        if ($real === null || !isset($_SESSION) || (!isset($_SESSION['user_id']) && !isset($_SESSION['cluster_login_token']))) {
            return null;
        }
        if (!isset($_SESSION['acting_for']) && (int) ($real['member_only'] ?? 0) === 1) {
            // Diese Anmeldung gibt es nur wegen eines fremden Kontos: gleich dorthin
            $_SESSION['acting_for'] = (int) ((new MemberRepository())->accountsFor((int) $real['id'])[0]['id'] ?? 0);
        }
        $id = (int) ($_SESSION['acting_for'] ?? 0);
        $ziel = $id > 0 ? (new UserRepository())->find($id) : null;
        $stufe = $ziel === null ? null : self::mayActFor($ziel);
        if ($id > 0 && $stufe === null) {
            unset($_SESSION['acting_for'], $_SESSION['website_nav']);
        }

        return self::$acting = $stufe === null ? null : ['user' => $ziel, 'level' => $stufe];
    }

    /** In ein anderes Konto wechseln, 0 = zurück ins eigene. Die Berechtigung prüft acting() bei jeder Anfrage. */
    public static function actFor(int $userId): void
    {
        $_SESSION['acting_for'] = $userId;
        unset($_SESSION['website_nav']);
        self::$user = null;
        self::$acting = false;
    }

    /** Für diese Anfrage gilt das eigene Konto, auch wenn jemand für einen Kunden arbeitet (Mein Konto, Anmeldedienst). */
    public static function useOwn(bool $own): void
    {
        self::$own = $own;
        self::$user = null;
    }

    private static function forgetCache(): void
    {
        self::$user = null;
        self::$real = null;
        self::$acting = false;
    }

    /**
     * Der angemeldete Benutzer, frisch aus der Datenbank geladen und für die
     * Dauer des Requests gemerkt. Liefert null, wenn das Konto inzwischen
     * gelöscht wurde; dann wird die Session verworfen.
     * @return array<string, mixed>|null
     */
    public static function real(): ?array
    {
        if (self::$real !== null) {
            return self::$real;
        }

        $id = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
        if ($id === 0) {
            $token = $_SESSION['cluster_login_token'] ?? null;
            $settings = is_string($token) && Security::isHttps() && Security::cookieSecure()
                ? ClusterLogin::settings() : null;
            $user = $settings === null ? null : ClusterLogin::verify($settings, $token, time());
            if ($user !== null && !self::networkAllows($user)) {
                $user = null;
            }
            if ($user === null) {
                unset($_SESSION['cluster_login_token']);
            }

            return self::$real = $user;
        }

        $user = (new UserRepository())->find($id);
        if ($user === null) {
            self::forget();

            return null;
        }

        // Ein gesperrtes Konto (Customers::suspend) ist sofort abgemeldet
        if ($user['suspended_at'] !== null) {
            self::forget();

            return null;
        }

        // Stand der Sitzungszählung des Kontos. Nach einem Passwortwechsel
        // steht sie weiter, und jede Sitzung mit dem alten Stand ist hinfällig
        // — auch eine, die jemand anderes offen hat. Fehlt der Stand in der
        // Sitzung, stammt sie aus der Zeit vor dieser Prüfung und gilt
        // deshalb ebenfalls nicht mehr.
        if (!isset($_SESSION['user_version'])
            || (int) $_SESSION['user_version'] !== (int) $user['session_version']) {
            self::forget();

            return null;
        }

        // Die Anmeldung muss noch eingetragen sein. Fehlt der Eintrag, wurde
        // die Sitzung beendet, auch wenn PHP sie noch kennt.
        $hash = self::sessionHash();
        // Ablauf: nach auth.session_idle_minutes ohne Aktivität oder auth.session_max_days
        // nach der Anmeldung (0 schaltet die jeweilige Grenze ab)
        $leerlauf = max(0, (int) App::config('auth.session_idle_minutes', 720)) * 60;
        $hoechstens = max(0, (int) App::config('auth.session_max_days', 14)) * 86400;
        if ($hash === null || !(new SessionRepository())->touch($id, $hash, $leerlauf, $hoechstens)) {
            self::forget();

            return null;
        }

        // Administratoren nur aus den erlaubten Netzen. Wechselt ein Admin in ein
        // fremdes Netz, endet seine Anmeldung dort; eine gestohlene Sitzung nützt
        // von außen nichts.
        if (!self::networkAllows($user)) {
            self::forget();

            return null;
        }

        return self::$real = $user;
    }

    /**
     * Für diese eine Anfrage als dieses Konto handeln, ohne Sitzung: die
     * REST-API (ApiController) nach geprüftem Zugangsschlüssel. Alle Prüfungen,
     * die über Auth::user(), Auth::id() und Auth::isAdmin() laufen — Repositories,
     * FeatureAccess, CustomerAccess —, gelten damit unverändert.
     *
     * @param array<string, mixed> $user
     */
    public static function actAs(array $user): void
    {
        self::$user = $user;
        self::$real = $user;
        self::$acting = null;
    }

    /** @param array<string, mixed> $user */
    public static function networkAllows(array $user): bool
    {
        return !Role::isAdmin((string) ($user['role'] ?? ''))
            || SecuritySettings::adminIpAllowed(LoginGuard::clientIp());
    }

    /** Die Sitzung verliert ihre Anmeldung, die Sprachwahl darf bleiben. */
    private static function forget(): void
    {
        unset($_SESSION['user_id'], $_SESSION['user_version'], $_SESSION['acting_for']);
        self::forgetCache();
    }

    public static function isAdmin(): bool
    {
        $user = self::user();

        return $user !== null && Role::isAdmin((string) $user['role']);
    }

    public static function login(int $userId): void
    {
        session_regenerate_id(true);
        unset($_SESSION['cluster_login_token'], $_SESSION['cluster_login_request'], $_SESSION['acting_for'], $_SESSION['website_nav']);
        self::closeRow();
        $_SESSION['user_id'] = $userId;
        (new UserRepository())->rememberLocale($userId, Translator::locale());
        $_SESSION['user_version'] = (new UserRepository())->sessionVersion($userId);

        $token = bin2hex(random_bytes(16));
        $_SESSION[self::ROW] = $token;
        (new SessionRepository())->open(
            $userId,
            SessionRepository::hash($token),
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
        );
        self::forgetCache();
    }

    /** Hash des Tokens dieser Anmeldung, oder null, wenn die Sitzung keines trägt. */
    public static function sessionHash(): ?string
    {
        $token = $_SESSION[self::ROW] ?? null;

        return is_string($token) && $token !== '' ? SessionRepository::hash($token) : null;
    }

    /** Den Eintrag dieser Anmeldung entfernen. */
    private static function closeRow(): void
    {
        $id = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
        $hash = self::sessionHash();
        if ($id > 0 && $hash !== null) {
            (new SessionRepository())->delete($id, $hash);
        }
    }

    /**
     * Nach einem Wechsel des eigenen Passworts: den neuen Stand in die eigene
     * Sitzung übernehmen. Alle anderen Sitzungen desselben Kontos bleiben auf
     * dem alten Stand und sind damit hinfällig.
     */
    public static function refreshSessionVersion(): void
    {
        $id = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;

        if ($id === 0) {
            return;
        }

        $_SESSION['user_version'] = (new UserRepository())->sessionVersion($id);
        self::forgetCache();
    }

    public static function loginCluster(string $token): void
    {
        self::closeRow();
        unset($_SESSION['user_id'], $_SESSION['user_version'], $_SESSION[self::ROW], $_SESSION['acting_for']);
        self::forgetCache();
        session_regenerate_id(true);
        $_SESSION['cluster_login_token'] = $token;
    }

    public static function logout(): void
    {
        self::closeRow();
        self::forgetCache();
        $locale = $_SESSION['_locale'] ?? null;
        $_SESSION = [];
        // Die Sprachwahl überlebt das Abmelden, damit die Login-Seite passend erscheint.
        if (is_string($locale)) {
            $_SESSION['_locale'] = $locale;
        }
        session_regenerate_id(true);
    }

    /** Eigenes Passwort noch einmal abfragen, bevor ein Schutz gelockert wird. */
    public static function confirmPassword(string $password): bool
    {
        // Immer das Kennwort der angemeldeten Person, nie das des Kunden
        $id = isset(self::real()['id']) ? (int) self::real()['id'] : null;
        $konto = $id === null ? null : (new UserRepository())->findWithHash($id);

        return $konto !== null && password_verify($password, (string) $konto['password_hash']);
    }
}
