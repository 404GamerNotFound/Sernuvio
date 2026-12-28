<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * HTTPS von selbst: Sobald alle Namen einer Webseite zu diesem Server führen, wird das Zertifikat angefordert und
 * HTTPS eingeschaltet. Der Planer ruft tick() jede Minute.
 *
 * Es sind dieselben Schritte wie hinter den Knöpfen im Reiter SSL (CertActions). An Let's Encrypt geht erst etwas,
 * wenn die eigene Prüfung bestanden ist, und nach jedem Fehlschlag wächst der Abstand: Dort sind nur fünf
 * gescheiterte Versuche je Name und Stunde erlaubt.
 *
 * Der Stand steht als „grund|name|adresse“ in websites.auto_ssl_note und wird erst beim Anzeigen übersetzt.
 */
final class AutoCertificate
{
    private const PER_TICK = 5;
    private const REQUESTED = 'requested';

    public static function isEnabled(): bool
    {
        return CertManager::isEnabled() && (bool) App::config('ssl.auto', true);
    }

    /** Sekunden bis zum nächsten Versuch. $issued: Let's Encrypt war beteiligt. */
    public static function delay(int $tries, bool $issued): int
    {
        $stufe = min(max($tries, 1), 10) - 1;

        return $issued ? min(86400, 3600 * 2 ** $stufe) : min(21600, 300 * 2 ** $stufe);
    }

    /** Der Grund aus einer gescheiterten Prüfung. @param list<array<string, mixed>> $checks */
    public static function reason(array $checks): string
    {
        foreach ($checks as $check) {
            if (in_array($check['status'], ['ok', 'ok_redirect'], true)) {
                continue;
            }
            $grund = in_array($check['status'], ['dns', 'private', 'timeout'], true) ? $check['status'] : 'elsewhere';

            return $grund . '|' . $check['host'] . '|' . $check['address'];
        }

        return 'timeout||';
    }

    /** Der gespeicherte Stand in Worten, leer ohne Stand. */
    public static function describe(string $note): string
    {
        [$grund, $name, $adresse] = array_pad(explode('|', $note, 3), 3, '');
        if (!in_array($grund, [self::REQUESTED, 'dns', 'private', 'timeout', 'elsewhere', 'refused', 'vhost', 'setup'], true)) {
            return '';
        }

        // Eine Fehlermeldung darf selbst einen senkrechten Strich enthalten
        $name = $grund === 'setup' ? substr($note, 6) : $name;

        return t('autossl.' . $grund, ['host' => $name, 'address' => $adresse]);
    }

    public static function tick(int $now): void
    {
        if (!self::isEnabled()) {
            return;
        }
        $repository = new WebsiteRepository();
        foreach ($repository->autoSslDue($now, self::PER_TICK) as $site) {
            $versuche = (int) $site['auto_ssl_tries'];
            try {
                [$warten, $versuche, $note] = self::step($site, $versuche);
            } catch (Throwable $fehler) {
                error_log('HTTPS für ' . $site['domain'] . ': ' . $fehler->getMessage());
                $versuche++;
                [$warten, $note] = [self::delay($versuche, true), 'setup|' . mb_substr($fehler->getMessage(), 0, 240)];
            }
            $repository->autoSslResult((int) $site['id'], $now + $warten, $versuche, $note);
        }
    }

    /** @param array<string, mixed> $site @return array{0: int, 1: int, 2: string} Wartezeit, Versuche, Stand */
    private static function step(array $site, int $versuche): array
    {
        $note = (string) $site['auto_ssl_note'];
        if (CmsInstaller::busy((int) $site['id'])) {
            return [60, $versuche, $note];
        }
        $manager = new CertManager();
        $domain = (string) $site['domain'];
        $status = $manager->status($domain);
        if (in_array($status['state'], ['valid', 'expiring'], true) && $manager->covers($status, AcmeCheck::names($site))) {
            if ((bool) $site['ssl_enabled']) {
                return [21600, 0, ''];
            }
            $sperre = CmsInstaller::lockWebsite((int) $site['id']);
            try {
                $ok = CertActions::activate($site, $manager)['ok'];
            } finally {
                unset($sperre);
            }
            if ($ok) {
                AuditLog::record('https_enabled', $domain, 'scheduler');

                return [21600, 0, ''];
            }

            return [self::delay($versuche + 1, true), $versuche + 1, 'vhost'];
        }
        // Ein eigenes Zertifikat ersetzt nur, wer es hochgeladen hat
        if ($status['source'] === 'custom') {
            return [21600, 0, ''];
        }
        if ($manager->hasUnfinishedJob($domain)) {
            return [60, $versuche, $note];
        }
        // Angefordert, fertig, und trotzdem kein Zertifikat: Let's Encrypt hat abgelehnt
        if ($note === self::REQUESTED) {
            return [self::delay($versuche + 1, true), $versuche + 1, 'refused'];
        }
        $ergebnis = CertActions::request($site, $manager);
        if ($ergebnis['started']) {
            return [30, $versuche, self::REQUESTED];
        }

        return [self::delay($versuche + 1, false), $versuche + 1, self::reason($ergebnis['checks'])];
    }
}
