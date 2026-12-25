<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\UptimeRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Erreichbarkeits-Wächter: ruft alle fünf Minuten jede aktive Webseite über
 * ihre öffentliche Adresse ab (DNS wie ein Besucher, Zertifikat wird geprüft)
 * und merkt sich Status, Antwortzeit und Stundenwerte.
 *
 * Ausgefallen heißt: keine Antwort, Zertifikatsfehler oder Status ab 500.
 * 401/403/404 sind eine Antwort des Servers und gelten als erreichbar.
 * Gemeldet wird erst nach zwei Fehlschlägen hintereinander (ein einzelner
 * Aussetzer meldet nichts), die Entwarnung beim ersten Erfolg.
 */
final class UptimeMonitor
{
    public const FAILS_TO_ALERT = 2;
    private const TIMEOUT = 15;
    private const PARALLEL = 20;
    private const KEEP_DAYS = 31;

    public static function isEnabled(): bool
    {
        return function_exists('curl_multi_init') && (bool) App::config('uptime.enabled', true);
    }

    /**
     * Neuer Zustand aus altem Zustand und Ergebnis.
     *
     * @return array{state: string, fails: int, event: ?string} event: down | up | null
     */
    public static function evaluate(string $state, int $fails, bool $ok): array
    {
        if ($ok) {
            return ['state' => 'up', 'fails' => 0, 'event' => $state === 'down' ? 'up' : null];
        }
        $fails++;
        if ($fails >= self::FAILS_TO_ALERT && $state !== 'down') {
            return ['state' => 'down', 'fails' => $fails, 'event' => 'down'];
        }

        return ['state' => $state === 'down' ? 'down' : ($state === 'unknown' ? 'unknown' : 'up'), 'fails' => $fails, 'event' => null];
    }

    /** Ist eine Antwort mit diesem Status „erreichbar“? */
    public static function okStatus(int $status): bool
    {
        return $status >= 100 && $status < 500;
    }

    /** @param array<string, mixed> $website */
    public static function url(array $website): string
    {
        return ((bool) ($website['ssl_enabled'] ?? false) ? 'https' : 'http') . '://' . $website['domain'] . '/';
    }

    /**
     * Alle fälligen Webseiten prüfen. Gibt die Zahl der Prüfungen zurück.
     */
    public function run(?NotificationManager $meldungen = null): int
    {
        if (!self::isEnabled()) {
            return 0;
        }
        $repo = new UptimeRepository();
        $staende = $repo->allStates();
        $ziele = [];
        foreach ((new WebsiteRepository())->all() as $website) {
            $id = (int) $website['id'];
            if ((string) ($website['status'] ?? 'active') !== 'active' || (int) ($staende[$id]['enabled'] ?? 1) !== 1
                || !Hosting::isValidHostname((string) $website['domain'])) {
                continue;
            }
            $ziele[$id] = $website;
        }
        if ($ziele === []) {
            return 0;
        }

        $ergebnisse = $this->fetchAll($ziele);
        $jetzt = gmdate('Y-m-d H:i:s');
        $stunde = gmdate('Y-m-d H');
        $meldungen ??= new NotificationManager();

        foreach ($ergebnisse as $id => $ergebnis) {
            $alt = $staende[$id] ?? [];
            $neu = self::evaluate((string) ($alt['state'] ?? 'unknown'), (int) ($alt['fails'] ?? 0), $ergebnis['ok']);
            $seit = $neu['state'] === 'down' ? ((string) ($alt['down_since'] ?? '') !== '' ? (string) $alt['down_since'] : $jetzt) : null;
            $repo->saveState($id, $neu['state'], $neu['fails'], $ergebnis['status'], $ergebnis['ms'], $ergebnis['error'], $seit, $jetzt);
            $repo->addSample($id, $stunde, $ergebnis['ok'], $ergebnis['ms']);
            if ($neu['event'] !== null) {
                try {
                    $meldungen->uptime((string) $ziele[$id]['domain'], $id, $neu['event'] === 'down',
                        $ergebnis['error'] !== '' ? $ergebnis['error'] : 'HTTP ' . $ergebnis['status']);
                } catch (Throwable $fehler) {
                    error_log('Erreichbarkeit melden: ' . $fehler->getMessage());
                }
            }
        }
        $repo->prune(gmdate('Y-m-d H', time() - self::KEEP_DAYS * 86400));

        return count($ergebnisse);
    }

    /**
     * Parallel abrufen.
     *
     * @param array<int, array<string, mixed>> $ziele
     * @return array<int, array{ok: bool, status: int, ms: int, error: string}>
     */
    private function fetchAll(array $ziele): array
    {
        $ergebnisse = [];
        foreach (array_chunk($ziele, self::PARALLEL, true) as $gruppe) {
            $multi = curl_multi_init();
            $griffe = [];
            foreach ($gruppe as $id => $website) {
                $curl = curl_init(self::url($website));
                curl_setopt_array($curl, [
                    CURLOPT_RETURNTRANSFER => false,
                    CURLOPT_WRITEFUNCTION => static fn ($c, string $daten): int => strlen($daten),
                    // Keiner Umleitung folgen: eine 3xx-Antwort zählt schon als erreichbar
                    // (okStatus). Die Seite gehört dem Kunden; folgte der Abruf, ließe sich
                    // über Umleitungen auf 127.0.0.1 oder interne Netze und die Fehlermeldung
                    // („Connection refused“ oder Zeitüberschreitung) das interne Netz abtasten.
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_CONNECTTIMEOUT => 10,
                    CURLOPT_TIMEOUT => self::TIMEOUT,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_USERAGENT => 'Sernuvio-Uptime/1.0',
                    CURLOPT_ENCODING => '',
                ]);
                curl_multi_add_handle($multi, $curl);
                $griffe[$id] = $curl;
            }
            // Ergebniscode je Abruf: bei curl_multi liefert curl_error() oft nichts
            $codes = [];
            do {
                $status = curl_multi_exec($multi, $laufend);
                while (($info = curl_multi_info_read($multi)) !== false) {
                    $codes[(int) spl_object_id($info['handle'])] = (int) $info['result'];
                }
                if ($laufend) {
                    curl_multi_select($multi, 1.0);
                }
            } while ($laufend && $status === CURLM_OK);
            while (($info = curl_multi_info_read($multi)) !== false) {
                $codes[(int) spl_object_id($info['handle'])] = (int) $info['result'];
            }

            foreach ($griffe as $id => $curl) {
                $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                $ergebnis = $codes[spl_object_id($curl)] ?? CURLE_OK;
                $fehler = $ergebnis !== CURLE_OK ? curl_strerror($ergebnis) : curl_error($curl);
                if ($fehler === '' && $code === 0) {
                    $fehler = 'Keine Antwort';
                }
                $ms = (int) round((float) curl_getinfo($curl, CURLINFO_TOTAL_TIME) * 1000);
                $ok = $fehler === '' && self::okStatus($code);
                $ergebnisse[$id] = ['ok' => $ok, 'status' => $code, 'ms' => $ms,
                    'error' => $fehler !== '' ? mb_substr($fehler, 0, 200) : ''];
                curl_multi_remove_handle($multi, $curl);
                curl_close($curl);
            }
            curl_multi_close($multi);
        }

        return $ergebnisse;
    }

    /**
     * Anzeige für eine Webseite: Zustand, letzte Prüfung und Verfügbarkeit.
     *
     * @param array<string, mixed> $website
     * @return array<string, mixed>
     */
    public static function summary(array $website): array
    {
        $id = (int) $website['id'];
        try {
            $repo = new UptimeRepository();
            $stand = $repo->forWebsite($id) ?? [];
            $werte = [];
            foreach (['day' => 24, 'week' => 24 * 7, 'month' => 24 * 30] as $name => $stunden) {
                $summe = $repo->totals($id, gmdate('Y-m-d H', time() - $stunden * 3600));
                $werte[$name] = $summe['checks'] > 0 ? round($summe['ok'] / $summe['checks'] * 100, 2) : null;
                if ($name === 'day') {
                    $werte['avg_ms'] = $summe['ok'] > 0 ? (int) round($summe['ms_sum'] / $summe['ok']) : null;
                }
            }
        } catch (Throwable) {
            return ['available' => false];
        }

        return [
            'available' => self::isEnabled(),
            'enabled' => (int) ($stand['enabled'] ?? 1) === 1,
            'state' => (string) ($stand['state'] ?? 'unknown'),
            'last_check' => (string) ($stand['last_check'] ?? ''),
            'last_status' => (int) ($stand['last_status'] ?? 0),
            'last_ms' => (int) ($stand['last_ms'] ?? 0),
            'last_error' => (string) ($stand['last_error'] ?? ''),
            'down_since' => (string) ($stand['down_since'] ?? ''),
            'url' => self::url($website),
        ] + $werte;
    }
}
