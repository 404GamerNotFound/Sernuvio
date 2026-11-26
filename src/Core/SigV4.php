<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;

/**
 * Signatur Version 4 für S3-kompatible Speicher.
 *
 * Nur das, was Sernuvio braucht: Anfragen ohne Abfrageparameter, mit festem Payload-Hash
 * oder UNSIGNED-PAYLOAD. Der Aufbau folgt der Beschreibung von AWS. Ob er stimmt, prüft
 * der Test in tests/run.php gegen das dort veröffentlichte Beispiel.
 */
final class SigV4
{
    /**
     * Die Kopfzeilen der Anfrage, einschließlich Authorization. Namen klein geschrieben.
     *
     * @param array<string, string> $extra zusätzliche Kopfzeilen, die mit signiert werden
     * @return array<string, string>
     */
    public static function sign(
        string $method,
        string $host,
        string $path,
        string $query,
        string $region,
        string $keyId,
        string $secret,
        string $payloadHash,
        DateTimeImmutable $now,
        array $extra = []
    ): array {
        $amzDate = $now->format('Ymd\THis\Z');
        $datum = $now->format('Ymd');

        $kopf = array_change_key_case($extra, CASE_LOWER);
        $kopf['host'] = $host;
        $kopf['x-amz-content-sha256'] = $payloadHash;
        $kopf['x-amz-date'] = $amzDate;
        ksort($kopf);

        $kanonisch = '';
        foreach ($kopf as $feld => $wert) {
            $kanonisch .= $feld . ':' . trim($wert) . "\n";
        }
        $signiert = implode(';', array_keys($kopf));

        $anfrage = implode("\n", [$method, $path, $query, $kanonisch, $signiert, $payloadHash]);
        $bereich = $datum . '/' . $region . '/s3/aws4_request';
        $zeichenkette = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $bereich . "\n" . hash('sha256', $anfrage);

        $schluessel = hash_hmac('sha256', 'aws4_request',
            hash_hmac('sha256', 's3',
                hash_hmac('sha256', $region,
                    hash_hmac('sha256', $datum, 'AWS4' . $secret, true), true), true), true);

        $kopf['authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $keyId . '/' . $bereich
            . ', SignedHeaders=' . $signiert . ', Signature=' . hash_hmac('sha256', $zeichenkette, $schluessel);

        return $kopf;
    }

    /** Pfad mit je Segment kodiertem Namen, so wie ihn Server und Signatur übereinstimmend erwarten. */
    public static function encodePath(string $pfad): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $pfad)));
    }
}
