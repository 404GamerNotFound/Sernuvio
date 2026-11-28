<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\SessionRepository;
use Sernuvio\Repositories\UserRepository;

final class Auth
{
    /** @var array<string, mixed>|null */
    private static ?array $user = null;

    /** Schlüssel in der Sitzung für das Token dieser Anmeldung. */
    private const ROW = 'session_row';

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
     * Der angemeldete Benutzer, frisch aus der Datenbank geladen und für die
     * Dauer des Requests gemerkt. Liefert null, wenn das Konto inzwischen
     * gelöscht wurde; dann wird die Session verworfen.
     * @return array<string, mixed>|null
     */
    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user;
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

            return self::$user = $user;
        }

        $user = (new UserRepository())->find($id);
        if ($user === null) {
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
        if ($hash === null || !(new SessionRepository())->touch($id, $hash)) {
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

        return self::$user = $user;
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
        unset($_SESSION['user_id'], $_SESSION['user_version']);
        self::$user = null;
    }

    public static function isAdmin(): bool
    {
        $user = self::user();

        return $user !== null && Role::isAdmin((string) $user['role']);
    }

    public static function login(int $userId): void
    {
        session_regenerate_id(true);
        unset($_SESSION['cluster_login_token'], $_SESSION['cluster_login_request']);
        self::closeRow();
        $_SESSION['user_id'] = $userId;
        $_SESSION['user_version'] = (new UserRepository())->sessionVersion($userId);

        $token = bin2hex(random_bytes(16));
        $_SESSION[self::ROW] = $token;
        (new SessionRepository())->open(
            $userId,
            SessionRepository::hash($token),
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')
        );
        self::$user = null;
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
        self::$user = null;
    }

    public static function loginCluster(string $token): void
    {
        self::closeRow();
        unset($_SESSION['user_id'], $_SESSION['user_version'], $_SESSION[self::ROW]);
        self::$user = null;
        session_regenerate_id(true);
        $_SESSION['cluster_login_token'] = $token;
    }

    public static function logout(): void
    {
        self::closeRow();
        self::$user = null;
        $locale = $_SESSION['_locale'] ?? null;
        $_SESSION = [];
        // Die Sprachwahl überlebt das Abmelden, damit die Login-Seite passend erscheint.
        if (is_string($locale)) {
            $_SESSION['_locale'] = $locale;
        }
        session_regenerate_id(true);
    }
}
