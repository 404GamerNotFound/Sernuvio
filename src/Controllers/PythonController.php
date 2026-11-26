<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\PythonManager;

/**
 * Python-Pakete an einer Webseite.
 *
 * Alles Gemeinsame steht in PackageController. pip kennt keine
 * Entwicklungsabhängigkeiten wie Composer, also bleibt hier nichts übrig als
 * die Zuordnung.
 */
final class PythonController extends PackageController
{
    protected static function manager(): string
    {
        return PythonManager::class;
    }

    protected static function name(): string
    {
        return 'python';
    }
}
