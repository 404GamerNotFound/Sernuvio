<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Version des Programmcodes. Sie steht hier und nicht in config/app.php, weil ein
 * Update die Konfiguration nicht anfasst. Beim Bauen eines Releases auf GitHub setzt
 * .github/workflows/release.yml die Zahl aus dem Tag ein.
 */
final class Version
{
    public const NUMBER = '0.15.0';

    /** Steht neben der Version. Leer, sobald Sernuvio keine Beta mehr ist. */
    public const STAGE = 'Beta';
}
