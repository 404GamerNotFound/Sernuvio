<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/** Ein Auftrag an einen Hosting-Server kam nicht durch, und woran es lag. */
final class NodeError extends RuntimeException
{
    /** Sein TLS-Schlüssel ist ein anderer als der bestätigte. */
    public const CERTIFICATE = 'certificate';
    /** Keine Verbindung über die private Adresse. */
    public const UNREACHABLE = 'unreachable';
    /** Verbunden, aber keine Antwort in der Frist. */
    public const TIMEOUT = 'timeout';
    /** Er weist die Unterschrift oder die Absenderadresse ab. */
    public const REFUSED = 'refused';
    /** Er hat den Auftrag verstanden, aber nicht ausgeführt; die Meldung kommt von ihm. */
    public const ANSWERED = 'answered';
    /** Alles andere, etwa eine Fehlerseite statt einer Antwort. */
    public const OTHER = 'other';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    /**
     * @param int $curl Fehlernummer von curl, 0 wenn eine Antwort kam
     * @param bool $connected ob die Verbindung zustande kam
     */
    public static function classify(int $curl, int $status, mixed $answer, bool $connected = false): string
    {
        return match (true) {
            $curl === CURLE_SSL_PINNEDPUBKEYNOTMATCH => self::CERTIFICATE,
            $curl === CURLE_OPERATION_TIMEDOUT && $connected => self::TIMEOUT,
            in_array($curl, [CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT], true) => self::UNREACHABLE,
            $status === 403 => self::REFUSED,
            $curl === 0 && is_array($answer) && is_string($answer['message'] ?? null) && $answer['message'] !== '' => self::ANSWERED,
            default => self::OTHER,
        };
    }
}
