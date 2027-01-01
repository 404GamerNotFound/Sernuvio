<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterLogin;
use Sernuvio\Core\Role;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Core\Translator;

if ($argc < 4 || $argc > 6) {
    fwrite(STDERR, Translator::cli('Usage: php bin/create-user.php <email> <name> <password|-> [admin|user|cluster_admin] [username]', 'Verwendung: php bin/create-user.php <email> <name> <passwort|-> [admin|user|cluster_admin] [benutzername]') . "\n");
    exit(1);
}

[, $email, $name, $password] = $argv;
// Mit „-“ über stdin: Argumente stehen in der Prozessliste, sichtbar für jeden auf dem Server
if ($password === '-') {
    $password = rtrim((string) fgets(STDIN), "\r\n");
}
$role = $argv[4] ?? Role::ADMIN;

if (!Role::isValid($role)) {
    fwrite(STDERR, Translator::cli('Unknown role: ', 'Unbekannte Rolle: ') . $role . " (admin, user, cluster_admin)\n");
    exit(1);
}

$username = strtolower($argv[5] ?? '');
if ($username !== '' && UserRepository::usernameProblem($username) !== '') {
    fwrite(STDERR, Translator::cli('The username needs 3 to 32 characters: letters, digits, dot, hyphen and underscore.', 'Der Benutzername braucht 3 bis 32 Zeichen: Buchstaben, Ziffern, Punkt, Binde- und Unterstrich.') . "\n");
    exit(1);
}

if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, Translator::cli('Not a valid e-mail address: ', 'Keine gültige E-Mail-Adresse: ') . $email . "\n");
    exit(1);
}

if (strlen($password) < 8) {
    fwrite(STDERR, Translator::cli('The password needs at least 8 characters.', 'Das Passwort muss mindestens 8 Zeichen lang sein.') . "\n");
    exit(1);
}

App::init(dirname(__DIR__));
if ($role === Role::CLUSTER_ADMIN && (!ClusterLogin::canIssue() || strlen($email) > 254
    || preg_match('/^[^\p{Cc}]{1,80}$/uD', $name) !== 1
    || \Sernuvio\Controllers\AccountController::checkPassword($password, $password, $email) !== '')) {
    fwrite(STDERR, Translator::cli('A cluster admin needs the login panel and valid account data.', 'Für einen Cluster-Admin sind das Anmeldepanel und gültige Kontodaten erforderlich.') . "\n");
    exit(1);
}

try {
    $id = (new UserRepository())->create($email, $name, password_hash($password, PASSWORD_DEFAULT), $role);
} catch (DomainException) {
    fwrite(STDERR, Translator::cli('This e-mail address is already in use.', 'Diese E-Mail-Adresse ist bereits vergeben.') . "\n");
    exit(1);
}
if ($username !== '' && !(new UserRepository())->updateUsername($id, $username)) {
    fwrite(STDERR, Translator::cli('This username is already in use; the account was created without it.', 'Dieser Benutzername ist schon vergeben; das Konto entstand ohne ihn.') . "\n");
}
echo Translator::cli("User #$id ($role) has been created.", "Benutzer #$id ($role) wurde angelegt."), "\n";
