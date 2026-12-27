<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Payments\Http;
use Sernuvio\Repositories\NotificationRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Benachrichtigungen per E-Mail.
 *
 * Zwei Auslöser:
 *  - Server-Schwellwerte (CPU, Arbeitsspeicher, Platte) aus der Leistungsanzeige
 *  - fehlgeschlagene geplante Aufgaben
 *
 * Eine Meldung geht nur beim Wechsel: über den Schwellwert hinaus, und wenn
 * der Wert wieder darunter liegt, eine Entwarnung. Der Zustand steht in
 * notification_state. Ist der Versand selbst gescheitert, bleibt der Zustand
 * unverändert, damit der nächste Takt es erneut versucht.
 */
final class NotificationManager
{
    private const METRICS = [
        'cpu' => ['key' => 'cpu_percent', 'label' => 'notifications.metric_cpu'],
        'memory' => ['key' => 'memory_percent', 'label' => 'notifications.metric_memory'],
        'disk' => ['key' => 'disk_percent', 'label' => 'notifications.metric_disk'],
    ];

    public function __construct(private readonly NotificationRepository $repository = new NotificationRepository())
    {
    }

    /**
     * Einstellungen mit Typen. Das Kennwort kommt nie hierher, nur ob es gesetzt ist.
     *
     * @return array{enabled: bool, smtp_host: string, smtp_port: int, smtp_encryption: string,
     *     smtp_user: string, password_set: bool, from_address: string, to_address: string,
     *     cpu_percent: int, memory_percent: int, disk_percent: int, notify_failed_tasks: bool,
     *     webhook_url: string}
     */
    public function settings(): array
    {
        $r = $this->repository->settings();

        return [
            'enabled' => (bool) ($r['enabled'] ?? 0),
            'smtp_host' => (string) ($r['smtp_host'] ?? ''),
            'smtp_port' => (int) ($r['smtp_port'] ?? 587),
            'smtp_encryption' => (string) ($r['smtp_encryption'] ?? 'starttls'),
            'smtp_user' => (string) ($r['smtp_user'] ?? ''),
            'password_set' => (string) ($r['smtp_password'] ?? '') !== '',
            'from_address' => (string) ($r['from_address'] ?? ''),
            'to_address' => (string) ($r['to_address'] ?? ''),
            'cpu_percent' => (int) ($r['cpu_percent'] ?? 90),
            'memory_percent' => (int) ($r['memory_percent'] ?? 90),
            'disk_percent' => (int) ($r['disk_percent'] ?? 90),
            'notify_failed_tasks' => (bool) ($r['notify_failed_tasks'] ?? 1),
            'webhook_url' => (string) ($r['webhook_url'] ?? ''),
        ];
    }

    /**
     * Speichert die Einstellungen. Ein leeres Kennwortfeld lässt das bisherige
     * Kennwort unverändert, damit man es beim Ändern der Adresse nicht neu eingeben muss.
     *
     * @param array<string, mixed> $input bereits geprüft, siehe NotificationController
     */
    public function save(array $input): void
    {
        $bisher = $this->repository->settings();
        $kennwort = (string) ($bisher['smtp_password'] ?? '');

        if ((string) $input['smtp_password'] !== '') {
            $kennwort = Crypto::encrypt((string) $input['smtp_password']);
        }

        $this->repository->saveSettings([
            'enabled' => $input['enabled'] ? 1 : 0,
            'smtp_host' => $input['smtp_host'],
            'smtp_port' => $input['smtp_port'],
            'smtp_encryption' => $input['smtp_encryption'],
            'smtp_user' => $input['smtp_user'],
            'smtp_password' => $kennwort,
            'from_address' => $input['from_address'],
            'to_address' => $input['to_address'],
            'cpu_percent' => $input['cpu_percent'],
            'memory_percent' => $input['memory_percent'],
            'disk_percent' => $input['disk_percent'],
            'notify_failed_tasks' => $input['notify_failed_tasks'] ? 1 : 0,
            'webhook_url' => $input['webhook_url'],
            'updated_at' => CronManager::stamp(),
        ]);
    }

    /**
     * Prüft die Messung des Servers gegen die Schwellwerte. Aufruf nach jeder Messung.
     *
     * @param array<string, mixed> $sample Zeile aus MonitorManager::sample()
     */
    public function checkServer(array $sample): void
    {
        $einstellungen = $this->settings();
        if (!$einstellungen['enabled']) {
            return;
        }

        $werte = [
            'cpu' => isset($sample['cpu_percent']) ? (float) $sample['cpu_percent'] : null,
            'memory' => $this->percent($sample['mem_used'] ?? null, $sample['mem_total'] ?? null),
            'disk' => $this->percent($sample['disk_used'] ?? null, $sample['disk_total'] ?? null),
        ];

        $host = gethostname() ?: 'localhost';

        foreach (self::METRICS as $name => $metric) {
            $wert = $werte[$name];
            if ($wert === null) {
                continue; // Auf diesem System nicht messbar: nichts melden, nichts ändern
            }

            $schwelle = (int) $einstellungen[$metric['key']];
            $params = [
                'metric' => t($metric['label']),
                'value' => (string) round($wert, 1),
                'threshold' => (string) $schwelle,
                'host' => $host,
            ];

            $this->transition(
                'server.' . $name,
                $wert >= $schwelle,
                [t('notifications.subject_alert', $params), t('notifications.body_alert', $params)],
                [t('notifications.subject_recovery', $params), t('notifications.body_recovery', $params)]
            );
        }
    }

    /**
     * Ergebnis eines Laufs einer geplanten Aufgabe. Eine Meldung je Fehlerserie,
     * die Entwarnung kommt still: sie bringt keine Information, die nicht schon
     * im Verlauf steht.
     */
    public function taskFinished(int $taskId, string $name, string $domain, string $status, string $output): void
    {
        $einstellungen = $this->settings();
        if (!$einstellungen['enabled'] || !$einstellungen['notify_failed_tasks']) {
            return;
        }

        $fehlgeschlagen = in_array($status, [CronManager::STATUS_FAILED, CronManager::STATUS_TIMEOUT], true);
        $params = [
            'task' => $name,
            'domain' => $domain,
            'status' => $status,
            'output' => mb_substr(trim($output), 0, 500),
            'host' => gethostname() ?: 'localhost',
        ];

        $this->transition(
            'task.' . $taskId,
            $fehlgeschlagen,
            [t('notifications.subject_task_failed', $params), t('notifications.body_task_failed', $params)],
            null
        );
    }

    /**
     * Ergebnis einer WordPress-Aktualisierung. Gemeldet wird ein Fehlschlag
     * oder eine Rückrolle, einmal je Serie; ein gelungener Lauf beendet sie still.
     */
    public function wordpressUpdate(string $domain, int $websiteId, int $exit, bool $rolledBack): void
    {
        if (!$this->settings()['enabled']) {
            return;
        }
        $params = ['domain' => $domain, 'host' => gethostname() ?: 'localhost'];
        $schluessel = $rolledBack ? 'rolled_back' : 'wp_failed';
        $this->transition('wordpress.' . $websiteId, $exit !== 0,
            [t('notifications.subject_' . $schluessel, $params), t('notifications.body_' . $schluessel, $params)], null);
    }

    /**
     * Ergebnis einer Schadcode-Suche: eine Meldung, sobald etwas gefunden
     * wird, Entwarnung, wenn eine spätere Suche nichts mehr findet.
     */
    public function malwareFindings(string $domain, int $websiteId, int $count, int $high): void
    {
        if (!$this->settings()['enabled']) {
            return;
        }
        $params = ['domain' => $domain, 'count' => (string) $count, 'high' => (string) $high,
            'host' => gethostname() ?: 'localhost'];
        $this->transition('malware.' . $websiteId, $count > 0,
            [t('notifications.subject_malware', $params), t('notifications.body_malware', $params)],
            [t('notifications.subject_malware_clean', $params), t('notifications.body_malware_clean', $params)]);
    }

    /**
     * Erreichbarkeit einer Webseite (UptimeMonitor): Meldung beim Ausfall,
     * Entwarnung, sobald sie wieder antwortet. Der Wächter ruft nur beim Wechsel.
     */
    public function uptime(string $domain, int $websiteId, bool $down, string $detail): void
    {
        if (!$this->settings()['enabled']) {
            return;
        }
        $params = ['domain' => $domain, 'detail' => $detail, 'host' => gethostname() ?: 'localhost'];
        $this->transition('uptime.' . $websiteId, $down,
            [t('notifications.subject_uptime_down', $params), t('notifications.body_uptime_down', $params)],
            [t('notifications.subject_uptime_up', $params), t('notifications.body_uptime_up', $params)]);
    }

    /**
     * Ergebnis eines automatischen Panel-Updates. Jeder Lauf ist ein eigenes Ereignis (höchstens drei je
     * Version), deshalb ohne gemerkten Zustand. $detail: Grund oder Hosting-Server, die nicht mitgemacht haben.
     */
    public function panelUpdate(bool $ok, string $version, string $detail): void
    {
        if (!$this->settings()['enabled']) {
            return;
        }
        $art = $ok ? ($detail === '' ? 'updated' : 'updated_partly') : 'failed';
        $params = ['version' => $version, 'host' => gethostname() ?: 'localhost', 'detail' => $detail];
        try {
            $this->deliver(t('notifications.subject_panel_' . $art, $params), t('notifications.body_panel_' . $art, $params));
        } catch (Throwable $fehler) {
            error_log('Benachrichtigung zum Panel-Update: ' . $fehler->getMessage());
        }
    }

    /** Postfächer, die in der letzten Stunde ihr Sendelimit erreicht haben. Eine Meldung je Serie. @param list<string> $adressen */
    public function mailLimit(array $adressen): void
    {
        if (!$this->settings()['enabled']) {
            return;
        }
        $params = ['host' => gethostname() ?: 'localhost', 'accounts' => implode(', ', array_slice($adressen, 0, 10))];
        $this->transition('mail.limit', $adressen !== [], [t('notifications.subject_mail_limit', $params), t('notifications.body_mail_limit', $params)], null);
    }

    /** Sicherung des ganzen Servers: eine Meldung je Serie, Entwarnung beim nächsten Erfolg. */
    public function serverBackup(bool $problem, string $detail): void
    {
        if (!$this->settings()['enabled']) {
            return;
        }
        $params = ['host' => gethostname() ?: 'localhost', 'detail' => mb_substr($detail, 0, 500)];
        $this->transition('server.backup', $problem,
            [t('notifications.subject_server_backup', $params), t('notifications.body_server_backup', $params)],
            [t('notifications.subject_server_backup_ok', $params), t('notifications.body_server_backup_ok', $params)]);
    }

    /** Eigene Meldung eines Plugins auf allen eingerichteten Wegen. */
    public function custom(string $subject, string $body): void
    {
        $this->deliver($subject, $body);
    }

    /** Testmail mit den gespeicherten Einstellungen. Wirft bei Fehlern. */
    public function sendTest(): void
    {
        $this->deliver(
            t('notifications.subject_test'),
            t('notifications.body_test', ['host' => gethostname() ?: 'localhost'])
        );
    }

    /** Meldet einmal, wenn die Traffic-Grenze einer Webseite erreicht ist. Still beim Zurücksetzen. */
    public function trafficState(string $domain, bool $ueber): void
    {
        if (!$this->settings()['enabled']) {
            return;
        }

        $this->transition(
            'traffic.' . $domain,
            $ueber,
            [t('notifications.subject_traffic', ['domain' => $domain]), t('notifications.body_traffic', ['domain' => $domain])],
            null
        );
    }

    /**
     * Zertifikate der Webseiten: meldet, wenn eines bald abläuft oder schon
     * abgelaufen ist, und gibt Entwarnung, sobald es wieder gültig ist. Eine
     * Meldung je Wechsel; was dazwischen passiert, meldet nicht jeder Takt.
     */
    public function checkCertificates(): void
    {
        if (!$this->settings()['enabled']) {
            return;
        }

        $zertifikate = new CertManager();
        foreach ((new WebsiteRepository())->all() as $website) {
            if (!(bool) $website['ssl_enabled']) {
                continue;
            }

            $domain = (string) $website['domain'];
            $status = $zertifikate->status($domain);
            $zustand = (string) $status['state'];

            // Kein Zertifikat oder ein Zustand, den diese Prüfung nicht kennt: nichts ändern.
            if (!in_array($zustand, ['valid', 'expiring', 'expired'], true)) {
                continue;
            }

            $abgelaufen = $zustand === 'expired';
            $params = [
                'domain' => $domain,
                'days' => (string) max(0, (int) ($status['days_left'] ?? 0)),
                'expires' => (string) ($status['expires_at'] ?? ''),
            ];

            // Zwei Zustände, je eigener Zustandsschlüssel: „läuft ab“ und „abgelaufen“.
            // Der Übergang auf „abgelaufen“ meldet sich über den zweiten Schlüssel, auch
            // wenn vorher schon „läuft ab“ gemeldet war. Die erste Meldung bleibt stumm,
            // sobald das Zertifikat abgelaufen ist, damit es nicht doppelt kommt.
            $this->transition(
                'cert.' . $domain,
                $zustand !== 'valid',
                $abgelaufen ? null : [t('notifications.subject_cert', $params), t('notifications.body_cert', $params)],
                [t('notifications.subject_cert_ok', $params), t('notifications.body_cert_ok', $params)]
            );

            $this->transition(
                'cert.expired.' . $domain,
                $abgelaufen,
                [t('notifications.subject_cert_expired', $params), t('notifications.body_cert_expired', $params)],
                null
            );
        }
    }

    /**
     * Sicherheitsmeldungen: ein neues Administratorkonto, gleich auf welchem Weg
     * es entstand (Oberfläche, bin/create-user.php, bin/set-role.php), und eine
     * Häufung fehlgeschlagener Anmeldungen in der letzten Stunde.
     */
    public function checkSecurity(): void
    {
        if (!$this->settings()['enabled'] || !SecuritySettings::alertsEnabled()) {
            return;
        }
        $host = gethostname() ?: 'localhost';

        $admins = [];
        foreach ((new UserRepository())->all() as $konto) {
            if (Role::isAdmin((string) $konto['role'])) {
                $admins[(int) $konto['id']] = (string) $konto['email'];
            }
        }
        ksort($admins);
        $jetzt = implode(',', array_keys($admins));
        $bekannt = SecuritySettings::get(SecuritySettings::KNOWN_ADMINS);

        if ($bekannt !== $jetzt) {
            // Beim ersten Lauf gibt es nichts zu vergleichen: still übernehmen.
            $neu = $bekannt === '' ? [] : array_diff(array_keys($admins), array_map('intval', explode(',', $bekannt)));
            $gemeldet = true;
            if ($neu !== []) {
                $params = ['accounts' => implode(', ', array_map(static fn (int $id): string => $admins[$id], $neu)),
                    'host' => $host];
                try {
                    $this->deliver(t('notifications.subject_new_admin', $params), t('notifications.body_new_admin', $params));
                } catch (Throwable $fehler) {
                    // Liste bleibt alt, der nächste Takt versucht es erneut
                    error_log('Benachrichtigung neuer Administrator: ' . $fehler->getMessage());
                    $gemeldet = false;
                }
            }
            if ($gemeldet) {
                SecuritySettings::save([SecuritySettings::KNOWN_ADMINS => $jetzt]);
            }
        }

        $versuche = LoginGuard::recentFailures(3600);
        $schwelle = SecuritySettings::loginAlertThreshold();
        $quellen = implode(', ', array_map(
            static fn (array $q): string => ($q['ip'] !== '' ? $q['ip'] : '?') . ' (' . $q['count'] . ')',
            $versuche['top']
        ));
        $params = ['count' => (string) $versuche['count'], 'threshold' => (string) $schwelle,
            'sources' => $quellen !== '' ? $quellen : '–', 'host' => $host];
        $this->transition(
            'security.logins',
            $versuche['count'] >= $schwelle,
            [t('notifications.subject_logins', $params), t('notifications.body_logins', $params)],
            null
        );

        // Ein eingespieltes Kernel- oder Bibliotheksupdate schützt erst nach dem Neustart.
        // Neu gestartet wird nie von selbst, also muss es jemand erfahren. Eine Meldung je Anlass.
        $this->transition(
            'server.reboot',
            is_dir('/etc/apt') ? is_file('/run/reboot-required') : (new UpdateManager())->status()['reboot_required'],
            [t('notifications.subject_reboot', ['host' => $host]), t('notifications.body_reboot', ['host' => $host])],
            null
        );
    }

    /**
     * Meldet nur den Wechsel. $overMessage null heißt: beim Überschreiten still übernehmen,
     * die Meldung kommt dann von einem anderen Schlüssel. $recoveryMessage null heißt still bei der Entwarnung.
     *
     * @param ?array{0: string, 1: string} $overMessage [Betreff, Text] beim Überschreiten
     * @param ?array{0: string, 1: string} $recoveryMessage [Betreff, Text] bei der Entwarnung
     */
    private function transition(string $key, bool $over, ?array $overMessage, ?array $recoveryMessage): void
    {
        $state = $this->repository->state($key);
        $aktiv = (bool) ($state['active'] ?? false);

        if ($over === $aktiv) {
            return;
        }

        if ($over && $overMessage === null) {
            $this->repository->setState($key, true, null);

            return;
        }

        if (!$over && $recoveryMessage === null) {
            $this->repository->setState($key, false, null);

            return;
        }

        [$subject, $body] = $over ? $overMessage : $recoveryMessage;

        try {
            $this->deliver($subject, $body);
        } catch (Throwable $fehler) {
            // Zustand bleibt, damit der nächste Takt es erneut versucht
            error_log('Benachrichtigung ' . $key . ': ' . $fehler->getMessage());

            return;
        }

        $this->repository->setState($key, $over, CronManager::stamp());
    }

    /**
     * Schickt eine Meldung an alle eingerichteten Wege: E-Mail, wenn Server und
     * Adressen eingetragen sind, und der Webhook, wenn eine Adresse gesetzt ist.
     * Schlägt einer fehl, wirft es; der Zustand bleibt dann unverändert.
     */
    private function deliver(string $subject, string $body): void
    {
        $einstellungen = $this->repository->settings();
        $host = trim((string) $einstellungen['smtp_host']);
        $absender = trim((string) $einstellungen['from_address']);
        $empfaenger = trim((string) $einstellungen['to_address']);
        $webhook = trim((string) ($einstellungen['webhook_url'] ?? ''));
        $mail = $host !== '' && $absender !== '' && $empfaenger !== '';

        ['subject' => $subject, 'body' => $body] = Plugins::filter('notification', ['subject' => $subject, 'body' => $body]) + ['subject' => $subject, 'body' => $body];
        $plugins = Plugins::notify($subject, $body);
        if (!$mail && $webhook === '') {
            if ($plugins > 0) {
                return;
            }
            throw new RuntimeException(t('notifications.error_addresses'));
        }

        if ($mail) {
            $kennwort = (string) $einstellungen['smtp_password'];

            Mailer::send([
                'host' => $host,
                'port' => (int) $einstellungen['smtp_port'],
                'encryption' => (string) $einstellungen['smtp_encryption'],
                'user' => (string) $einstellungen['smtp_user'],
                'password' => $kennwort === '' ? '' : Crypto::decrypt($kennwort),
                'from' => $absender,
            ], $empfaenger, $subject, $body);
        }

        if ($webhook !== '') {
            $this->postWebhook($webhook, $subject, $body);
        }
    }

    /**
     * Die Meldung als JSON an den Webhook. Die Felder subject und text passen zu
     * eingehenden Webhooks wie Slack; andere Dienste brauchen ein eigenes Format.
     */
    /**
     * Prüft die Webhook-Adresse. Liefert null, wenn sie passt, sonst den Übersetzungsschlüssel.
     * Telegram braucht den Bot-Pfad /bot<Token>/sendMessage und die Chat-Nummer als ?chat_id=.
     */
    public static function webhookProblem(string $url): ?string
    {
        if ($url === '') {
            return null;
        }

        if (!str_starts_with($url, 'https://')
            || filter_var($url, FILTER_VALIDATE_URL) === false
            || preg_match('/\s/', $url) === 1) {
            return 'notifications.error_webhook';
        }

        if (strtolower((string) parse_url($url, PHP_URL_HOST)) === 'api.telegram.org') {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $abfrage);
            $pfad = (string) parse_url($url, PHP_URL_PATH);
            $chat = (string) ($abfrage['chat_id'] ?? '');

            if (preg_match('#^/bot[^/]+/sendMessage$#', $pfad) !== 1 || $chat === '') {
                return 'notifications.error_telegram';
            }
        }

        return null;
    }

    /**
     * Die Nutzlast für eine Adresse. Discord erwartet „content“ (höchstens 2000 Zeichen),
     * alle anderen bekommen subject, text, host und time.
     *
     * @return array<string, string>
     */
    public static function payload(string $url, string $subject, string $body, string $host, string $zeit): array
    {
        $hostname = strtolower((string) parse_url($url, PHP_URL_HOST));
        $discord = $hostname === 'discord.com' || str_ends_with($hostname, '.discord.com')
            || $hostname === 'discordapp.com' || str_ends_with($hostname, '.discordapp.com');

        if ($discord) {
            return ['content' => mb_substr($subject . "\n\n" . $body, 0, 2000)];
        }

        if ($hostname === 'api.telegram.org') {
            parse_str((string) parse_url($url, PHP_URL_QUERY), $abfrage);

            return [
                'chat_id' => (string) ($abfrage['chat_id'] ?? ''),
                'text' => mb_substr($subject . "\n\n" . $body, 0, 4096),
            ];
        }

        return ['subject' => $subject, 'text' => $body, 'host' => $host, 'time' => $zeit];
    }

    private function postWebhook(string $url, string $subject, string $body): void
    {
        $nutzlast = (string) json_encode(
            self::payload($url, $subject, $body, gethostname() ?: 'localhost', CronManager::stamp()),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        try {
            $antwort = Http::post($url, $nutzlast, ['Content-Type' => 'application/json']);
        } catch (Throwable) {
            throw new RuntimeException(t('notifications.webhook_failed', ['status' => '0']));
        }

        $status = (int) $antwort['status'];
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException(t('notifications.webhook_failed', ['status' => (string) $status]));
        }
    }

    private function percent(mixed $used, mixed $total): ?float
    {
        if (!is_numeric($used) || !is_numeric($total) || (float) $total <= 0) {
            return null;
        }

        return (float) $used / (float) $total * 100;
    }
}
