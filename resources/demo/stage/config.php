<?php
declare(strict_types=1);

/** Einstellungen der Bühne: die Vorgaben des Panels, dazu nur, was die Demo anders braucht. */
return array_replace_recursive(require __DIR__ . '/app.original.php', [
    'url' => 'https://' . DEMO_HOST,
    'secret' => 'public-demo-key-with-invented-data-only-0000',
    'usage_report' => ['enabled' => false],
    'database' => ['dsn' => 'sqlite:' . DEMO_DATABASE],
    'billing' => ['enabled' => true],
    'auth' => ['cookie_secure' => false],
    'mysql' => ['enabled' => true, 'admin_user' => 'sernuvio', 'admin_password' => 'demo'],
]);
