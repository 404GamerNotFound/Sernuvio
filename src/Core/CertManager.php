<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Zertifikate von Let's Encrypt.
 *
 * Sernuvio ruft certbot nie selbst auf und liest /etc/letsencrypt auch nicht:
 * das Verzeichnis gehört root. Stattdessen legt es Aufträge ab und liest die
 * Statusdateien, die der Helfer daneben schreibt.
 */
final class CertManager
{
    use JobFiles;

    public const JOB_PENDING = 'pending';
    public const JOB_RUNNING = 'running';
    public const JOB_DONE = 'done';
    public const JOB_FAILED = 'failed';

    public const ACTIONS = ['issue', 'renew', 'wildcard'];

    /** Hängt ein Auftrag länger, gilt er als fehlgeschlagen. */
    private const STALE_AFTER_SECONDS = 900;

    public static function isEnabled(): bool
    {
        return (bool) App::config('ssl.enabled', false);
    }

    public function jobsDir(): string
    {
        return rtrim((string) App::config('ssl.jobs_dir', ''), '/');
    }

    public function statusDir(): string
    {
        return rtrim((string) App::config('ssl.status_dir', ''), '/');
    }

    public function warnDays(): int
    {
        return max(1, (int) App::config('ssl.warn_days', 21));
    }

    /**
     * Zustand des Zertifikats einer Domain.
     *
     * @return array{
     *     state: string, domains: list<string>, expires_at: ?string,
     *     days_left: ?int, issuer: ?string, checked_at: ?string, source: string
     * }
     */
    public function status(string $domain): array
    {
        $leer = [
            'state' => 'none',
            'domains' => [],
            'expires_at' => null,
            'days_left' => null,
            'issuer' => null,
            'checked_at' => null,
            'source' => '',
        ];

        if (!Hosting::isValidHostname($domain)) {
            return $leer;
        }

        $file = $this->statusDir() . '/' . $domain . '.json';
        if (!is_file($file)) {
            return $leer;
        }

        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || !isset($data['expires_at'])) {
            return $leer;
        }

        $expires = strtotime((string) $data['expires_at']);
        if ($expires === false) {
            return $leer;
        }

        $daysLeft = (int) floor(($expires - time()) / 86400);

        return [
            'state' => $this->stateFor($daysLeft),
            'domains' => array_values(array_filter(
                array_map('strval', (array) ($data['domains'] ?? [])),
                static fn (string $d): bool => Hosting::isValidHostname(str_starts_with($d, '*.') ? substr($d, 2) : $d)
            )),
            'expires_at' => (string) $data['expires_at'],
            'days_left' => $daysLeft,
            'issuer' => isset($data['issuer']) ? (string) $data['issuer'] : null,
            'checked_at' => isset($data['checked_at']) ? (string) $data['checked_at'] : null,
            'source' => ($data['source'] ?? '') === 'custom' ? 'custom' : 'letsencrypt',
        ];
    }

    private function stateFor(int $daysLeft): string
    {
        if ($daysLeft < 0) {
            return 'expired';
        }

        return $daysLeft <= $this->warnDays() ? 'expiring' : 'valid';
    }

    /**
     * Deckt das Zertifikat alle Namen der Webseite ab?
     * @param list<string> $needed
     */
    public function covers(array $status, array $needed): bool
    {
        foreach ($needed as $name) {
            if (!self::nameCovered($name, $status['domains'])) {
                return false;
            }
        }

        return $needed !== [];
    }

    /**
     * Deckt einer der Zertifikatsnamen den Hostnamen ab? Ein Wildcard deckt genau eine Ebene:
     * *.example.com deckt www.example.com, aber weder example.com noch a.b.example.com.
     *
     * @param list<string> $zertifikat
     */
    public static function nameCovered(string $name, array $zertifikat): bool
    {
        $name = strtolower($name);
        foreach ($zertifikat as $eintrag) {
            $eintrag = strtolower($eintrag);
            if ($eintrag === $name) {
                return true;
            }
            if (str_starts_with($eintrag, '*.')) {
                $punkt = strpos($name, '.');
                if ($punkt !== false && $punkt > 0 && substr($name, $punkt + 1) === substr($eintrag, 2)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Zeigt die öffentliche Delegation (NS-Einträge der Zone) auf einen der eigenen Nameserver?
     * Ohne das fragt Let's Encrypt einen fremden Server und findet den Prüfeintrag nie.
     *
     * @param list<string> $ns      gefundene NS-Ziele
     * @param list<string> $eigene  eigene Nameserver
     */
    public static function delegatedTo(array $ns, array $eigene): bool
    {
        $norm = static fn (string $n): string => strtolower(rtrim(trim($n), '.'));
        $eigene = array_map($norm, $eigene);
        foreach ($ns as $eintrag) {
            if (in_array($norm($eintrag), $eigene, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Namen für ein Wildcard-Zertifikat: die Domain, *.domain und alle weiteren Hostnamen,
     * die der Wildcard nicht abdeckt (andere Domains, tiefere Ebenen).
     *
     * @param list<string> $aliases
     * @return array{wildcard: list<string>, extra: list<string>}
     */
    public static function wildcardNames(string $domain, array $aliases): array
    {
        $basis = [$domain, '*.' . $domain];
        $extra = [];
        foreach ($aliases as $alias) {
            $alias = strtolower($alias);
            if (!self::nameCovered($alias, $basis) && !in_array($alias, $extra, true)) {
                $extra[] = $alias;
            }
        }

        return ['wildcard' => $basis, 'extra' => $extra];
    }

    /**
     * Legt einen Auftrag an. Er enthält nur Auswahlwerte; den certbot-Aufruf
     * baut der Helfer selbst aus seiner eigenen Konfiguration.
     *
     * @param list<string> $aliases
     */
    public function createJob(string $action, string $domain, array $aliases, string $webroot, string $email = ''): string
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new RuntimeException(t('msg.unbekannte_aktion', ['v1' => $action]));
        }

        if (!Hosting::isValidHostname($domain)) {
            throw new RuntimeException(t('msg.ungueltige_domain', ['v1' => $domain]));
        }
        // Das eigene hat Vorrang; eines von Let's Encrypt daneben würde nie benutzt
        if ($this->status($domain)['source'] === 'custom') {
            throw new RuntimeException(t('cert_own.active'));
        }

        foreach ($aliases as $alias) {
            if (!Hosting::isValidHostname($alias)) {
                throw new RuntimeException(t('msg.ungueltiger_hostname', ['v1' => $alias]));
            }
        }

        if ($action === 'wildcard' && $email !== ''
            && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw new RuntimeException(t('cert.invalid_email'));
        }

        if ($action === 'issue') {
            if (!Hosting::isValidPath($webroot)) {
                throw new RuntimeException(t('msg.ungueltiges_dokumentenverzeichnis', ['v1' => $webroot]));
            }

            if (!is_dir($webroot)) {
                throw new RuntimeException(t('msg.das_dokumentenverzeichnis_gibt_es_nicht', ['v1' => $webroot]));
            }
            if ($email !== '' && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
                throw new RuntimeException(t('cert.invalid_email'));
            }
        }

        return $this->writeJob([
            'action' => $action,
            'domain' => $domain,
            'aliases' => array_values(array_unique($aliases)),
            'webroot' => $webroot,
            'email' => $email,
        ]);
    }

    /**
     * Lässt den Helfer die Prüfdatei der HTTP-Prüfung als root anlegen oder entfernen, und
     * wartet darauf. Nötig, wenn die Oberfläche im Dokumentenverzeichnis nicht schreiben darf:
     * certbot darf es, die Prüfung soll dasselbe Ergebnis haben.
     */
    public function probeFile(string $action, string $domain, string $webroot, string $token, string $value = ''): void
    {
        if (!in_array($action, ['probe', 'unprobe'], true) || !Hosting::isValidHostname($domain)
            || !Hosting::isValidPath($webroot) || preg_match('/^sernuvio-[a-f0-9]{36}$/D', $token) !== 1) {
            throw new RuntimeException(t('msg.ungueltige_pruefdatei'));
        }
        $command = trim((string) App::config('ssl.command', ''));
        if ($command === '') {
            throw new RuntimeException(t('msg.kein_befehl_konfiguriert_ssl_command'));
        }

        $this->runNow(['action' => $action, 'domain' => $domain, 'aliases' => [], 'webroot' => $webroot, 'token' => $token, 'value' => $value]);
    }

    /** Eigenes Zertifikat an den Helfer geben. @param string $pem geprüft von CustomCertificate */
    public function storeCustom(string $domain, string $pem): void
    {
        $name = 'upload-' . bin2hex(random_bytes(16)) . '.pem';
        $datei = $this->jobsDir() . '/' . $name;
        is_dir($this->jobsDir()) || @mkdir($this->jobsDir(), 0750, true);
        // Erst die Rechte, dann der Schlüssel
        if (!@touch($datei) || !chmod($datei, 0600) || file_put_contents($datei, $pem) !== strlen($pem)) {
            @unlink($datei);
            throw new RuntimeException(t('msg.auftrag_konnte_nicht_geschrieben_werden_2'));
        }
        try {
            $this->runNow(['action' => 'upload', 'domain' => $domain, 'aliases' => [], 'file' => $name]);
        } finally {
            @unlink($datei);
        }
    }

    public function removeCustom(string $domain): void
    {
        $this->runNow(['action' => 'remove', 'domain' => $domain, 'aliases' => []]);
    }

    /** Nach dem Löschen der Webseite: Zertifikat samt Erneuerung und alle Aufträge entfernen. */
    public function forgetDomain(string $domain): void
    {
        $this->runNow(['action' => 'forget', 'domain' => $domain, 'aliases' => []]);
        $this->jobForget('domain', $domain);
    }

    /** Auftrag anlegen und auf sein Ende warten. @param array<string, mixed> $auftrag */
    private function runNow(array $auftrag): void
    {
        if (!Hosting::isValidHostname((string) $auftrag['domain'])) {
            throw new RuntimeException(t('msg.ungueltige_domain', ['v1' => $auftrag['domain']]));
        }
        $id = $this->writeJob($auftrag);
        $base = $this->jobsDir() . '/' . $id;

        // Wie jeder Auftrag im Hintergrund gestartet, dann auf die Marke gewartet. Nicht
        // abbrechen: arbeitet der Helfer dabei einen echten Zertifikatsauftrag ab, darf
        // certbot nicht mittendrin enden.
        $this->startWorker($id);
        $ende = microtime(true) + 20;
        while (microtime(true) < $ende) {
            clearstatcache();
            if (is_file($base . '.done')) {
                return;
            }
            if (is_file($base . '.failed')) {
                break;
            }
            $start = is_readable($base . '.launch.log') ? (string) file_get_contents($base . '.launch.log') : '';
            // Ein anderer Lauf hält die Sperre und sieht diesen Auftrag nicht mehr
            if (str_contains($start, 'läuft bereits')) {
                @unlink($base . '.json');
                throw new RuntimeException(t('cert.check_busy'));
            }
            usleep(150000);
        }

        if (!is_file($base . '.failed') && !is_file($base . '.done')) {
            @unlink($base . '.json');
            throw new RuntimeException(t('cert.check_busy'));
        }
        $protokoll = is_readable($base . '.log') ? trim((string) file_get_contents($base . '.log')) : '';
        $start = is_readable($base . '.launch.log') ? trim((string) file_get_contents($base . '.launch.log')) : '';
        // Der Grund steht in der letzten Zeile des Auftragsprotokolls, sonst in der Startausgabe
        $zeilen = array_values(array_filter(explode("\n", $protokoll !== '' ? $protokoll : $start)));
        throw new RuntimeException($zeilen === [] ? t('cert.worker_failed') : (string) end($zeilen));
    }

    /** Stößt den Helfer an. Er läuft im Hintergrund weiter. */
    public function startWorker(string $jobId): void
    {
        $command = trim((string) App::config('ssl.command', ''));
        if ($command === '' || preg_match('/^\d{8}-\d{6}-[a-f0-9]{6}$/D', $jobId) !== 1) {
            throw new RuntimeException(t('msg.kein_befehl_konfiguriert_ssl_command'));
        }

        $base = $this->jobsDir() . '/' . $jobId;
        $launchLog = escapeshellarg($base . '.launch.log');
        $failed = escapeshellarg($base . '.failed');
        $handled = escapeshellarg($base . '.running');
        $done = escapeshellarg($base . '.done');
        $handle = popen('( ' . $command . ' >> ' . $launchLog . ' 2>&1 || '
            . ' { [ -e ' . $handled . ' ] || [ -e ' . $done . ' ] || touch ' . $failed . '; } ) &', 'r');
        if ($handle === false || pclose($handle) !== 0) {
            touch($base . '.failed');
            throw new RuntimeException(t('cert.worker_failed'));
        }
    }

    /**
     * Aufträge einer Domain, neueste zuerst.
     * @return list<array<string, mixed>>
     */
    public function jobs(string $domain, int $limit = 5): array
    {
        return $this->jobList(
            // Prüfdateien der HTTP-Prüfung sind keine Zertifikatsaufträge
            static fn (array $job): bool => (string) ($job['domain'] ?? '') === $domain
                && !in_array($job['action'] ?? '', ['probe', 'unprobe', 'upload', 'remove'], true),
            $limit
        );
    }

    public function hasUnfinishedJob(string $domain): bool
    {
        return $this->jobUnfinished(
            static fn (array $job): bool => (string) ($job['domain'] ?? '') === $domain
        );
    }

    protected function staleAfter(): int
    {
        return self::STALE_AFTER_SECONDS;
    }
}
