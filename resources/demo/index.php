<?php
declare(strict_types=1);

// Standalone entry point. Never include the real panel's bootstrap or router.
require dirname(__DIR__) . '/DemoPanel.php';
DemoPanel::serve(dirname(__DIR__));
