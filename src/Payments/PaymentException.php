<?php
declare(strict_types=1);

namespace Sernuvio\Payments;

use RuntimeException;

/**
 * Etwas am Zahlungsvorgang ging schief.
 *
 * Die Meldung landet in der Oberfläche, also steht hier nie eine Zeichenkette
 * vom Anbieter, die ein Geheimnis enthalten könnte.
 */
final class PaymentException extends RuntimeException
{
}
