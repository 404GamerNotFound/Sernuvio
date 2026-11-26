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

    public const ACTIONS = ['issue', 'renew'];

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
     *     days_left: ?int, issuer: ?string, checked_at: ?string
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
                static fn (string $d): bool => Hosting::isValidHostname($d)
            )),
            'expires_at' => (string) $data['expires_at'],
            'days_left' => $daysLeft,
            'issuer' => isset($data['issuer']) ? (string) $data['issuer'] : null,
            'checked_at' => isset($data['checked_at']) ? (string) $data['checked_at'] : null,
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
            if (!in_array($name, $status['domains'], true)) {
                return false;
            }
        }

        return $needed !== [];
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
            throw new RuntimeException('Unbekannte Aktion: ' . $action);
        }

        if (!Hosting::isValidHostname($domain)) {
            throw new RuntimeException('Ungültige Domain: ' . $domain);
        }

        foreach ($aliases as $alias) {
            if (!Hosting::isValidHostname($alias)) {
                throw new RuntimeException('Ungültiger Hostname: ' . $alias);
            }
        }

        if ($action === 'issue') {
            if (!Hosting::isValidPath($webroot)) {
                throw new RuntimeException('Ungültiges Dokumentenverzeichnis: ' . $webroot);
            }

            if (!is_dir($webroot)) {
                throw new RuntimeException('Das Dokumentenverzeichnis gibt es nicht: ' . $webroot);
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

    /** Stößt den Helfer an. Er läuft im Hintergrund weiter. */
    public function startWorker(string $jobId): void
    {
        $command = trim((string) App::config('ssl.command', ''));
        if ($command === '' || preg_match('/^\d{8}-\d{6}-[a-f0-9]{6}$/D', $jobId) !== 1) {
            throw new RuntimeException('Kein Befehl konfiguriert (ssl.command).');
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
            static fn (array $job): bool => (string) ($job['domain'] ?? '') === $domain,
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
