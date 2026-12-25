<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterLogin;
use Sernuvio\Core\Role;
use Sernuvio\Repositories\UserRepository;

if ($argc < 4 || $argc > 5) {
    fwrite(STDERR, "Verwendung: php bin/create-user.php <email> <name> <passwort|-> [admin|user|cluster_admin]\n");
    exit(1);
}

[, $email, $name, $password] = $argv;
// Mit „-“ über stdin: Argumente stehen in der Prozessliste, sichtbar für jeden auf dem Server
if ($password === '-') {
    $password = rtrim((string) fgets(STDIN), "\r\n");
}
$role = $argv[4] ?? Role::ADMIN;

if (!Role::isValid($role)) {
    fwrite(STDERR, "Unbekannte Rolle: $role (erlaubt: admin, user, cluster_admin)\n");
    exit(1);
}

if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Keine gültige E-Mail-Adresse: $email\n");
    exit(1);
}

if (strlen($password) < 8) {
    fwrite(STDERR, "Das Passwort muss mindestens 8 Zeichen lang sein.\n");
    exit(1);
}

App::init(dirname(__DIR__));
if ($role === Role::CLUSTER_ADMIN && (!ClusterLogin::canIssue() || strlen($email) > 254
    || preg_match('/^[^\p{Cc}]{1,80}$/uD', $name) !== 1
    || \Sernuvio\Controllers\AccountController::checkPassword($password, $password, $email) !== '')) {
    fwrite(STDERR, "Für einen Cluster-Admin sind das Anmeldepanel und gültige Kontodaten erforderlich.\n");
    exit(1);
}

try {
    $id = (new UserRepository())->create($email, $name, password_hash($password, PASSWORD_DEFAULT), $role);
} catch (DomainException) {
    fwrite(STDERR, "Diese E-Mail-Adresse ist bereits vergeben.\n");
    exit(1);
}
echo "Benutzer #$id ($role) wurde angelegt.\n";
