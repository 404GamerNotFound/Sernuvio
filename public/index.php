<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\ClusterJoin;
use Sernuvio\Core\PhpMyAdmin;
use Sernuvio\Core\Security;
use Sernuvio\Core\View;
use Sernuvio\Controllers\ApiController;
use Sernuvio\Controllers\ClusterJoinController;
use Sernuvio\Controllers\HostingNodeController;

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = (string) parse_url($uri, PHP_URL_PATH);
App::init(dirname(__DIR__));
if (ClusterHosting::isWorker()) {
    Security::sendHeaders();
    if ($path === ClusterHosting::PATH) {
        (new HostingNodeController())->receive();
    } elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
        header('Cache-Control: no-store');
        View::render('auth/hosting-worker', ['title' => t('hosting.central_login'),
            'primary' => ClusterHosting::primaryOrigin()], 'layout-plain');
    } else {
        http_response_code(403);
    }
    return;
}
// Ein neuer Server meldet sich: Er weist sich mit dem Code aus, nicht mit einer Anmeldung
if ($path === ClusterJoin::PATH) {
    Security::sendHeaders();
    (new ClusterJoinController())->receive();
    return;
}
// REST-API: ohne Sitzung, ohne Cookies, ohne den Router der Oberfläche
if ($path === ApiController::PREFIX || str_starts_with($path, ApiController::PREFIX . '/')) {
    (new ApiController())->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path);
    return;
}
if (str_starts_with($path, PhpMyAdmin::PREFIX)) {
    $entry = PhpMyAdmin::serve(dirname(__DIR__), $path);
    if ($entry !== null) {
        require $entry;
    }
    return;
}

$router = App::http(dirname(__DIR__));
$router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $uri);
