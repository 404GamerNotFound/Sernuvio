<?php
declare(strict_types=1);

/**
 * Rolle eines Benutzers ändern. Rettungsanker, falls kein Administrator mehr übrig ist.
 * Aufruf: php bin/set-role.php <email> <admin|user>
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterLogin;
use Sernuvio\Core\Database;
use Sernuvio\Core\Role;

if ($argc !== 3) {
    fwrite(STDERR, "Verwendung: php bin/set-role.php <email> <admin|user|cluster_admin>\n");
    exit(1);
}

[, $email, $role] = $argv;

if (!Role::isValid($role)) {
    fwrite(STDERR, "Unbekannte Rolle: $role (erlaubt: admin, user, cluster_admin)\n");
    exit(1);
}

App::init(dirname(__DIR__));
if ($role === Role::CLUSTER_ADMIN && !ClusterLogin::canIssue()) {
    fwrite(STDERR, "Die Rolle Cluster-Admin kann nur auf dem Anmeldepanel eingerichtet werden.\n");
    exit(1);
}

$statement = Database::connection()->prepare('UPDATE users SET role = ? WHERE email = ?');
$statement->execute([$role, $email]);

if ($statement->rowCount() === 0) {
    fwrite(STDERR, "Kein Benutzer mit dieser E-Mail-Adresse: $email\n");
    exit(1);
}

echo "$email hat jetzt die Rolle $role.\n";
