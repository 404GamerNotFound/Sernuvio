<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\ComposerManager;
use Sernuvio\Core\Input;

/**
 * Composer an einer Webseite.
 *
 * Alles Gemeinsame steht in PackageController; hier steht, was Composer
 * eigen ist — und das ist ein Feld: Pakete nur für die Entwicklung.
 */
final class ComposerController extends PackageController
{
    protected static function manager(): string
    {
        return ComposerManager::class;
    }

    protected static function name(): string
    {
        return 'composer';
    }

    /** @return array<string, mixed> */
    protected static function extra(): array
    {
        return ['dev' => Input::text('dev') === '1'];
    }
}
