<?php
declare(strict_types=1);

/**
 * Sernuvio: richtet Matomo ohne den Installationsassistenten im Browser ein.
 *
 * Matomo hat keinen Befehl dafür. Dieses Skript macht dasselbe wie die Schritte des
 * Assistenten (plugins/Installation/Controller.php: tablesCreation, setupSuperUser,
 * finished), nur ohne Formulare. Aufgerufen von deploy/analytics.sh als Benutzer von
 * Matomo, die Angaben kommen als JSON über stdin, die Antwort als JSON über stdout:
 *
 *   {"matomo_dir": "...", "user_path": "...", "db": {"host","port","user","password","name"},
 *    "trusted_hosts": ["..."], "admin": {"login","password","email"},
 *    "import_login": "sernuvio-import"}
 *
 * Antwort: {"ok": true, "token": "<superuser>", "import_token": "<import>"}
 *
 * Ist Matomo schon eingerichtet (Konfiguration ohne installation_in_progress), legt das
 * Skript nur fehlende Schlüssel an und meldet "installed": true. Es überschreibt nichts.
 */

$fail = static function (string $message): never {
    fwrite(STDOUT, json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_SLASHES) . "\n");
    exit(1);
};

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$in = json_decode((string) stream_get_contents(STDIN), true);
if (!is_array($in)) {
    $fail('Keine Angaben über stdin.');
}
$root = rtrim((string) ($in['matomo_dir'] ?? ''), '/');
$userPath = rtrim((string) ($in['user_path'] ?? ''), '/');
if (!is_file($root . '/core/bootstrap.php') || !is_dir($userPath . '/config')) {
    $fail('Matomo- oder Datenverzeichnis fehlt.');
}
$db = (array) ($in['db'] ?? []);
$admin = (array) ($in['admin'] ?? []);
$importLogin = (string) ($in['import_login'] ?? 'sernuvio-import');
$hosts = array_values(array_filter(array_map('strval', (array) ($in['trusted_hosts'] ?? []))));
if (preg_match('/^[a-zA-Z0-9_.@-]{3,100}$/', (string) ($admin['login'] ?? '')) !== 1
    || preg_match('/^[a-zA-Z0-9_.@-]{3,100}$/', $importLogin) !== 1) {
    $fail('Ungültiger Benutzername.');
}

define('PIWIK_DOCUMENT_ROOT', $root);
define('PIWIK_INCLUDE_PATH', $root);
define('PIWIK_USER_PATH', $userPath);
define('PIWIK_ENABLE_DISPATCH', false);
define('PIWIK_ENABLE_ERROR_HANDLER', false);
define('PIWIK_ENABLE_SESSION_START', false);
require_once $root . '/core/bootstrap.php';

use Piwik\Access;
use Piwik\Config;
use Piwik\Container\StaticContainer;
use Piwik\DbHelper;
use Piwik\FrontController;
use Piwik\Plugins\UsersManager\API as UsersApi;
use Piwik\Plugins\UsersManager\Model as UsersModel;
use Piwik\Plugins\UsersManager\UserUpdater;
use Piwik\Updater;
use Piwik\Version;

$configFile = $userPath . '/config/config.ini.php';
$neu = !is_file($configFile);

try {
    if ($neu) {
        // Wie createConfigFile() im Assistenten, mit festen Werten statt Formular
        $salt = bin2hex(random_bytes(16));
        $zeilen = [
            '; <?php exit; ?> DO NOT REMOVE THIS LINE',
            '; Von Sernuvio geschrieben (deploy/matomo-install.php)',
            '[database]',
            'host = "' . addslashes((string) ($db['host'] ?? 'localhost')) . '"',
            'port = ' . (int) ($db['port'] ?? 3306),
            'username = "' . addslashes((string) ($db['user'] ?? '')) . '"',
            'password = "' . addslashes((string) ($db['password'] ?? '')) . '"',
            'dbname = "' . addslashes((string) ($db['name'] ?? '')) . '"',
            'tables_prefix = "matomo_"',
            'adapter = "PDO\\MYSQL"',
            'charset = "utf8mb4"',
            'collation = "utf8mb4_general_ci"',
            '',
            '[General]',
            'salt = "' . $salt . '"',
            'installation_in_progress = 1',
            // Hinter der Oberfläche über https, auch wenn PHP davon nichts mitbekommt
            'assume_secure_protocol = 1',
            // Berichte entstehen im Zeitplan (core:archive), nicht beim Aufruf im Browser
            'enable_browser_archiving_triggering = 0',
            'browser_archiving_disabled_enforce = 1',
            // Den Code verwaltet Sernuvio; aus der Oberfläche heraus wird nichts aktualisiert oder nachinstalliert
            'enable_auto_update = 0',
            'enable_plugins_admin = 0',
            'enable_marketplace = 0',
        ];
        foreach ($hosts as $host) {
            $zeilen[] = 'trusted_hosts[] = "' . addslashes($host) . '"';
        }
        if (file_put_contents($configFile, implode("\n", $zeilen) . "\n", LOCK_EX) === false) {
            $fail('Konfiguration ließ sich nicht schreiben: ' . $configFile);
        }
        chmod($configFile, 0640);
    }

    $environment = new \Piwik\Application\Environment(null);
    $environment->init();
    \Piwik\Db::createDatabaseObject();

    $config = Config::getInstance();
    if (!empty($config->General['installation_in_progress'])) {
        // tablesCreation(): vor allem anderen, was schon Tabellen erwartet
        if (DbHelper::getTablesInstalled() === []) {
            DbHelper::createTables();
            DbHelper::createAnonymousUser();
            DbHelper::recordInstallVersion();
            Access::doAsSuperUser(static function (): void {
                $updater = new Updater();
                $komponenten = $updater->getComponentUpdates();
                if (!empty($komponenten)) {
                    $updater->updateComponents($komponenten);
                }
            });
            Updater::recordComponentSuccessfullyUpdated('core', Version::VERSION);
        }
    }
    FrontController::getInstance()->init();

    $ergebnis = Access::doAsSuperUser(static function () use ($admin, $importLogin): array {
        $api = UsersApi::getInstance();
        $model = new UsersModel();

        // setupSuperUser(): nur, wenn es noch keinen gibt
        if ($api->getUsersHavingSuperUserAccess() === []) {
            $api->addUser((string) $admin['login'], (string) $admin['password'], (string) $admin['email']);
            (new UserUpdater())->setSuperUserAccessWithoutCurrentPassword((string) $admin['login'], true);
        }
        $superuser = (string) ($api->getUsersHavingSuperUserAccess()[0]['login'] ?? $admin['login']);

        // Konto für den Import: kein Superuser, Schreibrecht bekommt es je Webseite von Sernuvio
        if (!$api->userExists($importLogin)) {
            $api->addUser($importLogin, bin2hex(random_bytes(24)), $importLogin . '@sernuvio.invalid');
        }

        $schluessel = static function (string $login, string $beschreibung) use ($model): string {
            $token = $model->generateRandomTokenAuth();
            // addTokenAuth() hasht selbst; gespeichert wird nur der Hash, der Schlüssel verlässt dieses Skript einmal
            $model->addTokenAuth($login, $token, $beschreibung, \Piwik\Date::now()->getDatetime());

            return $token;
        };

        return [
            'token' => $schluessel($superuser, 'Sernuvio panel'),
            'import_token' => $schluessel($importLogin, 'Sernuvio log import'),
        ];
    });

    // Datenschutz: IP-Adressen um zwei Bytes kürzen, bevor sie gespeichert werden
    Access::doAsSuperUser(static function (): void {
        \Piwik\Plugins\PrivacyManager\API::getInstance()->setAnonymizeIpSettings(true, 2, false);
    });

    // finished(): Einrichtung abschließen
    $config = Config::getInstance();
    if (!empty($config->General['installation_in_progress'])) {
        unset($config->General['installation_in_progress'], $config->General['installation_first_accessed']);
        $config->forceSave();
    }

    fwrite(STDOUT, json_encode(['ok' => true, 'installed' => !$neu] + $ergebnis, JSON_UNESCAPED_SLASHES) . "\n");
} catch (\Throwable $fehler) {
    $fail(get_class($fehler) . ': ' . $fehler->getMessage());
}
