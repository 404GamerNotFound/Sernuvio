<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Aufträge als Dateien: ablegen, auflisten, Zustand und Protokoll lesen.
 *
 * **Das Verfahren.** Ein Auftrag ist eine JSON-Datei mit einer Kennung aus
 * Zeitstempel und Zufall; der Arbeiter legt daneben leere Marken ab —
 * `<id>.running`, `<id>.done`, `<id>.failed` —, und das Protokoll heißt
 * `<id>.log`. Ein Zustand ergibt sich daraus, welche Marken es gibt, nicht
 * aus einem Eintrag in der Datenbank. Das ist Absicht: der Arbeiter läuft
 * als anderes Konto und soll keinen Schreibzugriff auf die Datenbank
 * brauchen.
 *
 * **Warum die Kennung mit dem Zeitstempel beginnt:** so sortiert `rsort()`
 * über die Dateinamen die Aufträge nach Alter, ohne jede Datei zu öffnen.
 *
 * **Warum ein hängengebliebener Auftrag als gescheitert gilt.** Wird ein
 * Arbeiter abgeschossen, bleibt `.running` liegen und es käme nie eine
 * Marke dazu. Ohne die Frist stünde die Oberfläche für immer auf „läuft",
 * und ein neuer Auftrag ließe sich nie anstoßen.
 *
 * Im Auftrag steht nur, *was* zu tun ist und *wofür* — nie Zugangsdaten und
 * nie ein Pfad, den sich der Arbeiter auch selbst herleiten kann. Die Datei
 * liegt im Dateisystem; was darin steht, ist so gut geschützt wie ihr
 * Verzeichnis.
 */
trait JobFiles
{
    /** Wo die Aufträge liegen. Jede Klasse hat ihr eigenes Verzeichnis. */
    abstract protected function jobsDir(): string;

    /** Ab wann ein begonnener Auftrag als gescheitert gilt. */
    abstract protected function staleAfter(): int;

    /**
     * Einen Auftrag ablegen und seine Kennung zurückgeben.
     *
     * @param array<string, mixed> $daten was den Auftrag ausmacht
     */
    protected function writeJob(array $daten): string
    {
        $directory = $this->jobsDir();

        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException(t('msg.auftragsordner_konnte_nicht_angelegt_werde', ['v1' => $directory]));
        }

        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $job = ['id' => $id, 'created_at' => gmdate('c')] + $daten;
        $path = $directory . '/' . $id . '.json';

        if (file_put_contents($path, json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new RuntimeException(t('msg.auftrag_konnte_nicht_geschrieben_werden_2'));
        }

        chmod($path, 0640);

        return $id;
    }

    /**
     * Aufträge, neueste zuerst, gefiltert durch den Aufrufer.
     *
     * @param callable(array<string, mixed>): bool $passt
     * @return list<array<string, mixed>>
     */
    protected function jobList(callable $passt, int $limit): array
    {
        $directory = $this->jobsDir();
        $files = glob($directory . '/*.json') ?: [];
        rsort($files, SORT_STRING);

        $jobs = [];

        foreach ($files as $file) {
            if (count($jobs) >= $limit) {
                break;
            }

            $data = json_decode((string) file_get_contents($file), true);

            if (!is_array($data) || !$passt($data)) {
                continue;
            }

            $id = (string) ($data['id'] ?? basename($file, '.json'));
            $data['status'] = $this->jobStatus($directory, $id);
            $data['log'] = $this->jobLog($directory, $id);
            $jobs[] = $data;
        }

        return $jobs;
    }

    /** Alle Aufträge samt Protokoll löschen, bei denen $feld diesen Wert hat. */
    public function jobForget(string $feld, int|string $wert): void
    {
        foreach (glob($this->jobsDir() . '/*.json') ?: [] as $file) {
            $data = json_decode((string) @file_get_contents($file), true);
            if (is_array($data) && ($data[$feld] ?? null) === $wert) {
                array_map('unlink', array_filter(glob(substr($file, 0, -4) . '*') ?: [], 'is_file'));
            }
        }
    }

    /**
     * Läuft oder wartet noch etwas?
     *
     * @param callable(array<string, mixed>): bool $passt
     */
    protected function jobUnfinished(callable $passt): bool
    {
        foreach ($this->jobList($passt, 3) as $job) {
            if (in_array($job['status'], [self::JOB_PENDING, self::JOB_RUNNING], true)) {
                return true;
            }
        }

        return false;
    }

    protected function jobStatus(string $directory, string $id): string
    {
        foreach ([self::JOB_DONE, self::JOB_FAILED] as $status) {
            if (is_file($directory . '/' . $id . '.' . $status)) {
                return $status;
            }
        }

        $running = $directory . '/' . $id . '.' . self::JOB_RUNNING;

        if (is_file($running)) {
            return time() - (int) filemtime($running) > $this->staleAfter()
                ? self::JOB_FAILED
                : self::JOB_RUNNING;
        }

        $job = $directory . '/' . $id . '.json';

        if (is_file($job) && time() - (int) filemtime($job) > $this->staleAfter()) {
            return self::JOB_FAILED;
        }

        return self::JOB_PENDING;
    }

    /**
     * Das Protokoll, hinten abgeschnitten.
     *
     * Erst das echte Protokoll des Arbeiters, sonst das des Starts — darin
     * steht, warum er gar nicht erst angelaufen ist.
     */
    protected function jobLog(string $directory, string $id): string
    {
        $base = $directory . '/' . $id;
        $path = is_file($base . '.log') ? $base . '.log' : $base . '.launch.log';

        return is_file($path) ? mb_substr((string) file_get_contents($path), -4000) : '';
    }
}
