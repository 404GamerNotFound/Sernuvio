<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Pakete des Servers aktualisieren.
 *
 * Die Anwendung ruft weder apt noch dnf selbst auf. Sie legt einen Auftrag
 * ab und stößt den Helfer an, der als root läuft und keine Argumente nimmt.
 * Im Auftrag steht, was zu tun ist, nie ein Paketname oder Befehl. Nur beim
 * Einrichten der Spieleserver kommen Hostnamen und eine E-Mail dazu; der
 * Helfer prüft sie selbst noch einmal.
 *
 * Abgekoppelt läuft das, weil ein Upgrade Minuten dauert und dabei Dienste
 * neu startet — unter anderem PHP-FPM. Liefe es im Request, träfe es den
 * Prozess, der gerade auf das Ergebnis wartet.
 */
final class UpdateManager
{
    public const ACTION_CHECK = 'check';
    public const ACTION_UPGRADE = 'upgrade';
    /** Das Panel selbst auf die neueste Version von sernuvio.de bringen. */
    public const ACTION_PANEL = 'panel';
    /** Spieleserver einrichten (GameSetup). Nicht in ACTIONS: Was dort steht, nimmt ein Hosting-Server auch vom Hauptserver an. */
    public const ACTION_GAMES = 'games';
    /** Virtuelle Maschinen einrichten (VmManager), aus demselben Grund nicht in ACTIONS. */
    public const ACTION_VMS = 'vms';
    public const ACTION_STEAM = 'steam';
    public const ACTION_TOOLS = 'tools';
    /** Eggs in Pterodactyl importieren oder löschen (GameEggs), aus demselben Grund nicht in ACTIONS. */
    public const ACTION_EGGS = 'eggs';
    public const ACTIONS = [self::ACTION_CHECK, self::ACTION_UPGRADE, self::ACTION_PANEL];

    /** Kein Auftrag, sondern die Bitte an einen Hosting-Server, seinen Durchgang abzubrechen. */
    public const CANCEL = 'cancel';

    public const JOB_PENDING = 'pending';
    public const JOB_RUNNING = 'running';
    public const JOB_DONE = 'done';
    public const JOB_FAILED = 'failed';

    /** Ab wann ein begonnener Auftrag als verloren gilt. Ein Upgrade darf lange dauern. */
    private const STALE_AFTER_SECONDS = 7200;

    /** Hält der Helfer, solange er arbeitet */
    private const LOCK_FILE = '/run/sernuvio-update.lock';

    public static function isEnabled(): bool
    {
        return (bool) App::config('update.enabled', false);
    }

    /**
     * Kann der Helfer überhaupt angestoßen werden?
     *
     * Das ist die Frage, an der diese Funktion bisher stumm gescheitert ist.
     * Der Arbeiter wird mit popen im Hintergrund gestartet; sagt sudo nein,
     * verschwindet die Meldung, der Auftrag bleibt liegen, und nach einer
     * Viertelstunde steht in der Liste „Fehlgeschlagen" — ohne Protokoll und
     * ohne Grund. Wer das sieht, sucht den Fehler bei apt. Er liegt aber
     * meistens daran, dass der Helfer gar nicht installiert ist: ein Update
     * der Anwendung per FTP bringt /usr/local/sbin nicht mit, das tut nur
     * install.sh.
     *
     * Geprüft wird ohne Nebenwirkung: Datei da, gehört root, und sudo würde
     * sie zulassen. `sudo -n -l` fragt nur nach, es führt nichts aus.
     *
     * @return array{ok: bool, reason: string, hint: string}
     */
    public function readiness(): array
    {
        $befehl = trim((string) App::config('update.command', ''));
        if ($befehl === '') {
            return ['ok' => false, 'reason' => t('update.not_ready_command'),
                'hint' => t('update.not_ready_command_hint')];
        }

        $helfer = $this->helperPath($befehl);
        if ($helfer === null) {
            // Ein eigener Befehl, den wir nicht auseinandernehmen können.
            // Dann hat jemand bewusst etwas anderes eingetragen.
            return ['ok' => true, 'reason' => '', 'hint' => ''];
        }

        if (!is_file($helfer)) {
            return ['ok' => false, 'reason' => t('update.not_ready_missing', ['path' => $helfer]),
                'hint' => t('update.not_ready_missing_hint')];
        }

        if (function_exists('fileowner') && @fileowner($helfer) !== 0) {
            return ['ok' => false, 'reason' => t('update.not_ready_owner', ['path' => $helfer]),
                'hint' => t('update.not_ready_owner_hint')];
        }

        if (!is_executable($helfer)) {
            return ['ok' => false, 'reason' => t('update.not_ready_exec', ['path' => $helfer]),
                'hint' => t('update.not_ready_owner_hint')];
        }

        if (!$this->sudoAllows($helfer)) {
            return ['ok' => false, 'reason' => t('update.not_ready_sudo', ['path' => $helfer]),
                'hint' => t('update.not_ready_sudo_hint')];
        }

        // Beide Seiten müssen denselben Auftragsordner meinen. Tun sie es
        // nicht, legt die Oberfläche Aufträge ab, die der Helfer nie findet —
        // und meldet „jobs_dir fehlt" mit einem Pfad, den im Panel niemand
        // kennt. Das passiert, wenn install.sh eine bestehende update.conf
        // stehen lässt, während das Projekt woanders liegt.
        $eigener = $this->jobsDir();
        $fremder = $this->helperJobsDir();
        if ($fremder !== null && $fremder !== $eigener) {
            return ['ok' => false,
                'reason' => t('update.not_ready_jobsdir', ['panel' => $eigener, 'helper' => $fremder]),
                'hint' => t('update.not_ready_jobsdir_hint')];
        }

        return ['ok' => true, 'reason' => '', 'hint' => ''];
    }

    /**
     * Welchen Auftragsordner der Helfer laut /etc/sernuvio/update.conf nimmt.
     *
     * null, wenn die Datei nicht lesbar ist oder nichts dazu sagt — dann
     * lässt sich nichts vergleichen, und geraten wird hier nicht.
     */
    private function helperJobsDir(): ?string
    {
        $roh = @file_get_contents('/etc/sernuvio/update.conf');
        if (!is_string($roh)) {
            return null;
        }

        if (preg_match('/^[ \t]*jobs_dir[ \t]*=[ \t]*(\S+)[ \t]*$/m', $roh, $treffer) !== 1) {
            return null;
        }

        return self::normalizePath(rtrim($treffer[1], '/'));
    }

    /** Hat root Panel-Updates in /etc/sernuvio/update.conf abgeschaltet, versucht die Automatik es gar nicht erst. */
    public static function panelUpdateAllowed(): bool
    {
        return preg_match('/^[ \t]*allow_panel_update[ \t]*=[ \t]*"?(0|no|off|false)\b/mi', (string) @file_get_contents('/etc/sernuvio/update.conf')) !== 1;
    }

    /** Der Pfad des Helfers aus update.command, oder null bei einem fremden Befehl. */
    private function helperPath(string $befehl): ?string
    {
        if (preg_match('~(/[A-Za-z0-9._/-]*sernuvio-update)~', $befehl, $treffer) !== 1) {
            return null;
        }

        return $treffer[1];
    }

    /**
     * Würde sudo diesen Helfer ohne Passwort zulassen?
     *
     * `-l` listet nur auf. Bleibt die Regel aus, antwortet sudo mit einem
     * Rückgabewert ungleich null, statt nach einem Passwort zu fragen — dafür
     * sorgt `-n`.
     */
    private function sudoAllows(string $helfer): bool
    {
        if (!function_exists('proc_open')) {
            return true;
        }

        $process = @proc_open(
            'sudo -n -l ' . escapeshellarg($helfer),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL' => 'C']
        );

        if (!is_resource($process)) {
            return true;
        }

        foreach ($pipes as $pipe) {
            @stream_get_contents($pipe);
            @fclose($pipe);
        }

        return proc_close($process) === 0;
    }

    public function jobsDir(): string
    {
        $directory = (string) App::config('update.jobs_dir', '');
        $directory = $directory !== '' ? rtrim($directory, '/') : App::root() . '/storage/update-jobs';

        // Aufgeräumt, weil dieser Pfad mit dem aus /etc/sernuvio/update.conf
        // verglichen wird. Die Vorgabe kommt als config/../storage/... aus der
        // Konfiguration; zeichenweise verglichen wäre das nie dasselbe wie der
        // Pfad, den der Helfer kennt — und die Oberfläche meldete einen
        // Unterschied, den es gar nicht gibt.
        return self::normalizePath($directory);
    }

    /**
     * Einen Pfad auflösen, auch wenn es ihn noch nicht gibt.
     *
     * realpath() kann das nicht: es gibt false zurück, solange das Verzeichnis
     * fehlt — und genau dann wird hier verglichen.
     */
    public static function normalizePath(string $pfad): string
    {
        $echt = realpath($pfad);
        if (is_string($echt)) {
            return $echt;
        }

        $teile = [];
        foreach (explode('/', $pfad) as $stueck) {
            if ($stueck === '' || $stueck === '.') {
                continue;
            }
            if ($stueck === '..') {
                array_pop($teile);

                continue;
            }
            $teile[] = $stueck;
        }

        return ($pfad !== '' && $pfad[0] === '/' ? '/' : '') . implode('/', $teile);
    }

    /**
     * Was beim letzten Nachsehen anstand.
     *
     * @return array{checked_at: string, pending: list<array{name: string, from: string, to: string}>,
     *               reboot_required: bool, last_upgrade_at: string, last_upgrade_ok: bool|null}
     */
    public function status(): array
    {
        $roh = @file_get_contents($this->jobsDir() . '/status.json');
        $daten = is_string($roh) ? json_decode($roh, true) : null;
        $daten = is_array($daten) ? $daten : [];

        $offen = [];
        foreach (is_array($daten['pending'] ?? null) ? $daten['pending'] : [] as $paket) {
            if (!is_array($paket) || !is_string($paket['name'] ?? null)) {
                continue;
            }
            $offen[] = [
                'name' => (string) $paket['name'],
                'from' => (string) ($paket['from'] ?? ''),
                'to' => (string) ($paket['to'] ?? ''),
            ];
        }

        return [
            'checked_at' => (string) ($daten['checked_at'] ?? ''),
            'pending' => $offen,
            'reboot_required' => (bool) ($daten['reboot_required'] ?? false),
            'last_upgrade_at' => (string) ($daten['last_upgrade_at'] ?? ''),
            'last_upgrade_ok' => isset($daten['last_upgrade_ok']) ? (bool) $daten['last_upgrade_ok'] : null,
        ];
    }

    /** Läuft gerade ein Auftrag oder wartet einer? */
    public function busy(): bool
    {
        foreach ($this->jobs(5) as $job) {
            if (in_array((string) $job['status'], [self::JOB_PENDING, self::JOB_RUNNING], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Legt einen Auftrag an und liefert seine Kennung.
     *
     * @param array<string, string> $data nur für ACTION_GAMES, ACTION_VMS und ACTION_EGGS
     */
    public function createJob(string $action, array $data = []): string
    {
        if (!in_array($action, self::ACTIONS, true) && !(in_array($action, [self::ACTION_GAMES, self::ACTION_VMS, self::ACTION_EGGS, self::ACTION_STEAM, self::ACTION_TOOLS], true) && $data !== [])) {
            throw new RuntimeException(t('msg.unbekannte_aktion', ['v1' => $action]));
        }

        $bereit = $this->readiness();
        if (!$bereit['ok']) {
            // Lieber hier abbrechen als einen Auftrag anlegen, der nie
            // aufgegriffen wird und dann als „Fehlgeschlagen" dasteht.
            throw new RuntimeException($bereit['reason']);
        }

        if ($this->busy()) {
            throw new RuntimeException(t('msg.es_laeuft_schon_eine_aktualisierung'));
        }

        $directory = $this->jobsDir();
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException(t('msg.auftragsordner_konnte_nicht_angelegt_werde', ['v1' => $directory]));
        }

        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $inhalt = json_encode(
            ['id' => $id, 'created_at' => gmdate('c'), 'action' => $action] + $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        );

        $pfad = $directory . '/' . $id . '.json';
        if (file_put_contents($pfad, (string) $inhalt, LOCK_EX) === false) {
            throw new RuntimeException(t('msg.auftrag_konnte_nicht_geschrieben_werden', ['v1' => $pfad]));
        }

        chmod($pfad, 0640);

        $this->prune();

        return $id;
    }

    /**
     * Den laufenden oder wartenden Durchgang abbrechen. Wartet er noch, ist er sofort weg. Läuft er, beendet ihn der
     * Helfer; ein zweiter, gleich mit gestarteter hilft nach, falls der erste nicht mehr reagiert.
     *
     * @return bool war überhaupt etwas abzubrechen?
     */
    public function cancel(): bool
    {
        $gefunden = $laeuft = false;
        foreach ($this->jobs(20) as $job) {
            $basis = $this->jobsDir() . '/' . $job['id'];
            if ($job['status'] === self::JOB_PENDING) {
                file_put_contents($basis . '.log', t('update.cancelled') . "\n", FILE_APPEND | LOCK_EX);
                touch($basis . '.' . self::JOB_FAILED);
                $gefunden = true;
            } elseif ($job['status'] === self::JOB_RUNNING) {
                if (!touch($basis . '.cancel')) {
                    throw new RuntimeException(t('msg.auftrag_konnte_nicht_geschrieben_werden', ['v1' => $basis . '.cancel']));
                }
                $gefunden = $laeuft = true;
            }
        }
        if ($laeuft) {
            $this->startWorker();
        }

        return $gefunden;
    }

    /**
     * Alte Durchgänge wegräumen.
     *
     * Bei einem täglichen Zeitplan kämen sonst dreihundertfünfundsechzig
     * Auftragssätze im Jahr zusammen, jeder mit einem Protokoll von bis zu
     * einem Viertelmegabyte. Behalten wird, was man sich ansehen würde.
     */
    public function prune(): void
    {
        $behalten = max(1, (int) App::config('update.keep_runs', 20));
        $directory = $this->jobsDir();

        $dateien = glob($directory . '/*.json') ?: [];
        $ids = [];
        foreach ($dateien as $datei) {
            $name = basename($datei, '.json');
            if ($name !== 'status' && preg_match('/^[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$/D', $name) === 1) {
                $ids[] = $name;
            }
        }

        rsort($ids, SORT_STRING);

        foreach (array_slice($ids, $behalten) as $alt) {
            foreach (['.json', '.log', '.done', '.failed', '.running', '.cancel'] as $endung) {
                @unlink($directory . '/' . $alt . $endung);
            }
        }
    }

    /**
     * Den Arbeiter anstoßen. Er läuft im Hintergrund weiter.
     *
     * Die Ausgabe landet im Protokoll des Auftrags, nicht in /dev/null. Das
     * ist der Unterschied zwischen „Fehlgeschlagen" ohne jede Spur und einer
     * Zeile, die sagt, was los war — etwa die Absage von sudo. Der Helfer
     * schreibt dieselbe Datei neu, sobald er wirklich losläuft; verloren geht
     * also nur, was ohnehin niemand braucht.
     */
    public function startWorker(string $jobId = ''): void
    {
        $befehl = trim((string) App::config('update.command', ''));
        if ($befehl === '') {
            throw new RuntimeException(t('msg.kein_befehl_konfiguriert_update_command'));
        }

        $ziel = '/dev/null';
        if (preg_match('/^[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$/D', $jobId) === 1) {
            $ziel = $this->jobsDir() . '/' . $jobId . '.log';
        }

        $handle = popen($befehl . ' >> ' . escapeshellarg($ziel) . ' 2>&1 &', 'r');
        if ($handle !== false) {
            pclose($handle);
        }
    }

    /**
     * Aufträge, neueste zuerst.
     *
     * @return list<array{id: string, action: string, created_at: string, status: string, cancelling: bool, log: string, data: array<string, mixed>}>
     */
    public function jobs(int $limit = 10): array
    {
        $directory = $this->jobsDir();
        $dateien = glob($directory . '/*.json') ?: [];
        rsort($dateien, SORT_STRING);

        $jobs = [];
        foreach ($dateien as $datei) {
            if (basename($datei) === 'status.json') {
                continue;
            }
            if (count($jobs) >= $limit) {
                break;
            }

            $id = basename($datei, '.json');
            $roh = @file_get_contents($datei);
            $auftrag = is_string($roh) ? json_decode($roh, true) : null;
            if (!is_array($auftrag)) {
                continue;
            }

            $jobs[] = [
                'id' => $id,
                'action' => (string) ($auftrag['action'] ?? ''),
                'created_at' => (string) ($auftrag['created_at'] ?? ''),
                'status' => $this->jobStatus($directory, $id),
                // Hat es nach drei Minuten nicht geklappt, lässt es sich noch einmal versuchen
                'cancelling' => time() - (int) @filemtime($directory . '/' . $id . '.cancel') < 180,
                'log' => $this->jobLog($directory, $id),
                'data' => array_diff_key($auftrag, ['id' => 1, 'action' => 1, 'created_at' => 1]),
            ];
        }

        return $jobs;
    }

    private function jobStatus(string $directory, string $id): string
    {
        foreach ([self::JOB_DONE, self::JOB_FAILED] as $status) {
            if (is_file($directory . '/' . $id . '.' . $status)) {
                return $status;
            }
        }

        $laufend = $directory . '/' . $id . '.' . self::JOB_RUNNING;
        if (is_file($laufend)) {
            return ProcessRunner::lockFree(self::LOCK_FILE) || time() - (int) filemtime($laufend) > self::STALE_AFTER_SECONDS
                ? self::JOB_FAILED
                : self::JOB_RUNNING;
        }

        // Ein Auftrag, den niemand aufgegriffen hat, wartet nicht ewig. Der
        // Helfer wird vom Request angestoßen; kommt er nicht, fehlt die
        // sudo-Regel oder der Helfer selbst.
        $auftrag = $directory . '/' . $id . '.json';
        if (is_file($auftrag) && time() - (int) filemtime($auftrag) > 900) {
            return self::JOB_FAILED;
        }

        return self::JOB_PENDING;
    }

    private function jobLog(string $directory, string $id): string
    {
        $pfad = $directory . '/' . $id . '.log';
        if (!is_file($pfad)) {
            return '';
        }

        $inhalt = (string) @file_get_contents($pfad);
        $abgebrochen = is_file($directory . '/' . $id . '.' . self::JOB_RUNNING) && $this->jobStatus($directory, $id) === self::JOB_FAILED;

        return $inhalt . ($abgebrochen ? "\n" . t('update.interrupted') : '');
    }

    // --- Zeitplan ----------------------------------------------------------

    /**
     * Steht eine geplante Aktualisierung an?
     *
     * Geprüft wird gegen den Zeitpunkt der letzten geplanten Auslösung, nicht
     * gegen die der letzten überhaupt: wer zwischendurch von Hand
     * aktualisiert, soll den Zeitplan damit nicht verschieben.
     */
    public function scheduleDue(\DateTimeImmutable $now): bool
    {
        $plan = (string) App::config('update.schedule', '');
        if (!in_array($plan, ['daily', 'weekly'], true)) {
            return false;
        }

        $stunde = max(0, min(23, (int) App::config('update.schedule_hour', 4)));
        if ((int) $now->format('G') !== $stunde) {
            return false;
        }

        if ($plan === 'weekly') {
            $tag = max(1, min(7, (int) App::config('update.schedule_weekday', 7)));
            if ((int) $now->format('N') !== $tag) {
                return false;
            }
        }

        $letzte = (int) @file_get_contents($this->stampPath());

        // Innerhalb derselben Stunde nicht noch einmal: der Planer läuft
        // jede Minute, und sonst stünden sechzig Aufträge in der Reihe.
        return $letzte + 3600 <= $now->getTimestamp();
    }

    public function rememberSchedule(\DateTimeImmutable $now): void
    {
        $directory = $this->jobsDir();
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            return;
        }

        @file_put_contents($this->stampPath(), (string) $now->getTimestamp(), LOCK_EX);
    }

    private function stampPath(): string
    {
        return $this->jobsDir() . '/last-scheduled';
    }
}
