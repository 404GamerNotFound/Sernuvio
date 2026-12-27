<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use OpenSSLAsymmetricKey;
use RuntimeException;

/** Prüft ein selbst mitgebrachtes Zertifikat, bevor es an den root-Helfer geht. Der prüft dasselbe noch einmal. */
final class CustomCertificate
{
    public const MAX_BYTES = 65536;

    /**
     * @param string $certs Zertifikat und Zwischenzertifikate als PEM, Reihenfolge egal
     * @param list<string> $needed Hostnamen der Webseite
     * @return array{pem: string, names: list<string>, missing: list<string>, chain: bool} pem: Schlüssel, Zertifikat, Kette
     */
    public static function check(string $certs, string $key, array $needed, int $now): array
    {
        if (strlen($certs) + strlen($key) > self::MAX_BYTES) {
            throw new RuntimeException(t('cert_own.error_size'));
        }
        // Mancher fügt beides in ein Feld ein
        $alles = str_replace("\r\n", "\n", $certs . "\n" . $key);
        if (str_contains($alles, 'ENCRYPTED')) {
            throw new RuntimeException(t('cert_own.error_encrypted'));
        }
        $schluessel = preg_match('/-----BEGIN ((?:RSA |EC )?PRIVATE KEY)-----.+?-----END \1-----/s', $alles, $m) === 1 ? @openssl_pkey_get_private($m[0]) : false;
        if (!$schluessel instanceof OpenSSLAsymmetricKey) {
            throw new RuntimeException(t('cert_own.error_key'));
        }
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $alles, $m);
        $eigenes = null;
        $kette = [];
        foreach (array_slice($m[0], 0, 10) as $pem) {
            $x509 = @openssl_x509_read($pem);
            if ($x509 === false) {
                throw new RuntimeException(t('cert_own.error_cert'));
            }
            openssl_x509_export($x509, $sauber);
            if ($eigenes === null && openssl_x509_check_private_key($x509, $schluessel)) {
                $eigenes = $x509;
                array_unshift($kette, $sauber);
            } else {
                $kette[] = $sauber;
            }
        }
        if ($kette === []) {
            throw new RuntimeException(t('cert_own.error_cert'));
        }
        if ($eigenes === null) {
            throw new RuntimeException(t('cert_own.error_match'));
        }
        $daten = openssl_x509_parse($eigenes) ?: [];
        if (($daten['validTo_time_t'] ?? 0) <= $now) {
            throw new RuntimeException(t('cert_own.error_expired'));
        }
        if (($daten['validFrom_time_t'] ?? 0) > $now) {
            throw new RuntimeException(t('cert_own.error_not_yet'));
        }
        $namen = self::names($daten);
        $fehlt = array_values(array_filter($needed, static fn (string $n): bool => !CertManager::nameCovered($n, $namen)));
        if ($needed !== [] && in_array($needed[0], $fehlt, true)) {
            throw new RuntimeException(t('cert_own.error_name', ['domain' => $needed[0], 'names' => $namen === [] ? '–' : implode(', ', $namen)]));
        }
        openssl_pkey_export($schluessel, $privat);

        return ['pem' => $privat . implode('', $kette), 'names' => $namen, 'missing' => $fehlt,
            // Selbst ausgestellte brauchen keine Kette
            'chain' => count($kette) > 1 || ($daten['issuer'] ?? 1) === ($daten['subject'] ?? 2)];
    }

    /** @param array<string, mixed> $daten aus openssl_x509_parse() @return list<string> Hostnamen aus dem Zertifikat */
    private static function names(array $daten): array
    {
        $aus = [];
        foreach (explode(',', (string) ($daten['extensions']['subjectAltName'] ?? '')) as $eintrag) {
            $eintrag = strtolower(trim($eintrag));
            // Der Name im Feld CN zählt für Browser seit Jahren nicht mehr
            if (str_starts_with($eintrag, 'dns:')) {
                $aus[] = substr($eintrag, 4);
            }
        }

        return $aus;
    }
}
