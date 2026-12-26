<?php
declare(strict_types=1);

namespace Sernuvio\Plugin;

use RuntimeException;

/**
 * Ein Plugin lehnt einen Vorgang ab, etwa in „website.creating“. Die Meldung sieht der Benutzer.
 * Jede andere Ausnahme aus einem Plugin wird protokolliert und hält das Panel nicht auf.
 */
final class Refused extends RuntimeException
{
}
