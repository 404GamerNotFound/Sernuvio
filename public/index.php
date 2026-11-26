<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\PhpMyAdmin;
use Sernuvio\Core\Security;
use Sernuvio\Core\View;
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
if (str_starts_with($path, PhpMyAdmin::PREFIX)) {
    $entry = PhpMyAdmin::serve(dirname(__DIR__), $path);
    if ($entry !== null) {
        require $entry;
    }
    return;
}

$router = App::http(dirname(__DIR__));
$router->dispatch($_SERVER['REQUEST_METHOD'] ?? 'GET', $uri);
