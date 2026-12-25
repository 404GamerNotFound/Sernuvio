<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Zustand des Servers, gelesen aus /proc.
 *
 * Keine fremden Programme, kein sudo: alles, was hier gebraucht wird, steht in
 * Dateien, die jeder Benutzer lesen darf. Auf Systemen ohne /proc (etwa macOS
 * in der Entwicklung) liefern die Methoden null statt zu scheitern — die
 * Oberfläche zeigt dann „nicht messbar" an und nicht eine erfundene Zahl.
 *
 * Zwei Werte brauchen einen Vergleich über die Zeit: CPU-Auslastung und
 * Netzdurchsatz. Beide gibt es in zwei Ausführungen:
 *
 *   instant()  misst in diesem Prozess über ein kurzes Fenster — für die
 *              Momentaufnahme in der Oberfläche
 *   sinceLast() vergleicht mit der letzten gespeicherten Messung — für den
 *              Verlauf, den der Planer schreibt
 */
final class SystemMetrics
{
    /** Schnittstellen, die nie zählen: Loopback und virtuelle Geräte. */
    private const IGNORE = ['lo'];
    private const IGNORE_PREFIX = ['veth', 'docker', 'br-', 'virbr', 'tap', 'tun'];

    public function __construct(private readonly string $stateDir = '')
    {
    }

    public static function available(): bool
    {
        return is_readable('/proc/stat') && is_readable('/proc/meminfo');
    }

    // --- Einzelwerte -------------------------------------------------------

    /** @return ?array{load1: float, load5: float, load15: float, cores: int} */
    public function load(): ?array
    {
        $zeile = $this->readFile('/proc/loadavg');
        if ($zeile === null) {
            return null;
        }

        $teile = preg_split('/\s+/', trim($zeile)) ?: [];
        if (count($teile) < 3) {
            return null;
        }

        return [
            'load1' => (float) $teile[0],
            'load5' => (float) $teile[1],
            'load15' => (float) $teile[2],
            'cores' => $this->cores(),
        ];
    }

    public function cores(): int
    {
        $inhalt = $this->readFile('/proc/cpuinfo');

        if ($inhalt !== null) {
            $anzahl = preg_match_all('/^processor\s*:/m', $inhalt);
            if ($anzahl > 0) {
                return $anzahl;
            }
        }

        return 1;
    }

    /**
     * Arbeitsspeicher in Bytes. „used" ist belegt ohne Puffer und Cache: das
     * ist, was wirklich fehlt. MemAvailable schätzt der Kernel selbst und
     * trifft es besser als jede eigene Rechnung.
     *
     * @return ?array{total: int, used: int, cached: int, available: int,
     *                swap_total: int, swap_used: int}
     */
    public function memory(): ?array
    {
        $inhalt = $this->readFile('/proc/meminfo');
        if ($inhalt === null) {
            return null;
        }

        $werte = [];
        foreach (explode("\n", $inhalt) as $zeile) {
            if (preg_match('/^(\w+):\s+(\d+)/', $zeile, $treffer) === 1) {
                $werte[$treffer[1]] = (int) $treffer[2] * 1024;
            }
        }

        if (!isset($werte['MemTotal'])) {
            return null;
        }

        $gesamt = $werte['MemTotal'];
        $frei = $werte['MemAvailable'] ?? ($werte['MemFree'] ?? 0);
        $swapGesamt = $werte['SwapTotal'] ?? 0;

        return [
            'total' => $gesamt,
            'used' => max(0, $gesamt - $frei),
            'cached' => ($werte['Cached'] ?? 0) + ($werte['Buffers'] ?? 0),
            'available' => $frei,
            'swap_total' => $swapGesamt,
            'swap_used' => max(0, $swapGesamt - ($werte['SwapFree'] ?? 0)),
        ];
    }

    /** @return ?array{total: int, used: int, free: int} */
    public function disk(string $pfad): ?array
    {
        while ($pfad !== '' && $pfad !== '/' && !is_dir($pfad)) {
            $pfad = dirname($pfad);
        }

        $gesamt = @disk_total_space($pfad === '' ? '/' : $pfad);
        $frei = @disk_free_space($pfad === '' ? '/' : $pfad);

        if (!is_float($gesamt) || !is_float($frei) || $gesamt <= 0) {
            return null;
        }

        return ['total' => (int) $gesamt, 'used' => (int) ($gesamt - $frei), 'free' => (int) $frei];
    }

    public function uptime(): ?int
    {
        $zeile = $this->readFile('/proc/uptime');

        return $zeile === null ? null : (int) (float) strtok(trim($zeile), ' ');
    }

    public function processes(): ?int
    {
        $eintraege = @scandir('/proc');
        if ($eintraege === false) {
            return null;
        }

        return count(array_filter($eintraege, static fn (string $e): bool => ctype_digit($e)));
    }

    /** Läuft ein Prozess dieses Namens? Gelesen aus /proc, ohne pgrep. */
    public function processRunning(string $name): bool
    {
        $eintraege = @scandir('/proc');
        if ($eintraege === false) {
            return false;
        }

        foreach ($eintraege as $eintrag) {
            if (!ctype_digit($eintrag)) {
                continue;
            }

            $comm = @file_get_contents('/proc/' . $eintrag . '/comm');
            if (is_string($comm) && trim($comm) === $name) {
                return true;
            }
        }

        return false;
    }

    // --- Werte, die einen Vergleich brauchen -------------------------------

    /**
     * Momentaufnahme über ein kurzes Fenster. Hält den Aufruf für die Dauer
     * an — deshalb kurz: ein Fünftel einer Sekunde reicht für eine Zahl, die
     * sich nicht wie ein Zufallswert anfühlt.
     *
     * @return array{cpu_percent: ?float, net_rx: ?int, net_tx: ?int}
     */
    public function instant(float $fenster = 0.2): array
    {
        $cpuVorher = $this->cpuJiffies();
        $netVorher = $this->netCounters();

        // Ohne /proc gibt es nichts zu vergleichen, also auch nichts abzuwarten
        if ($cpuVorher === null && $netVorher === null) {
            return ['cpu_percent' => null, 'net_rx' => null, 'net_tx' => null];
        }

        // Zählerstände von eben ersparen das Warten: Der Planer merkt sie sich in jedem Takt,
        // jede Anzeige ebenfalls. Verglichen wird nur mit einem Stand aus den letzten zwei Minuten.
        $eben = $this->readState('recent.json');
        $alter = microtime(true) - (float) ($eben['time'] ?? 0);
        if ($eben !== null && $alter >= 1 && $alter <= 120) {
            $werte = $this->compare(is_array($eben['cpu'] ?? null) ? $eben['cpu'] : null, $cpuVorher,
                is_array($eben['net'] ?? null) ? $eben['net'] : null, $netVorher, $alter);
            // null heißt: Neustart dazwischen. Dann lieber kurz messen als nichts zeigen
            if ($werte['cpu_percent'] !== null) {
                if ($alter >= 10) {
                    $this->remember();
                }

                return $werte;
            }
        }

        usleep((int) max(50000, $fenster * 1000000));

        $werte = $this->compare(
            $cpuVorher,
            $this->cpuJiffies(),
            $netVorher,
            $this->netCounters(),
            $fenster
        );
        $this->remember();

        return $werte;
    }

    /** Zählerstände für die nächste Momentaufnahme merken (siehe instant()). */
    public function remember(): void
    {
        if (self::available()) {
            $this->writeState(['time' => microtime(true), 'cpu' => $this->cpuJiffies(), 'net' => $this->netCounters()], 'recent.json');
        }
    }

    /**
     * Vergleich mit der letzten gespeicherten Messung und Fortschreiben des
     * Zustands. Für den Planer: zwischen zwei Takten liegen Minuten, das
     * ergibt den ehrlicheren Mittelwert.
     *
     * @return array{cpu_percent: ?float, net_rx: ?int, net_tx: ?int}
     */
    public function sinceLast(): array
    {
        $jetzt = microtime(true);
        $cpu = $this->cpuJiffies();
        $net = $this->netCounters();
        $alt = $this->readState();

        $this->writeState(['time' => $jetzt, 'cpu' => $cpu, 'net' => $net]);

        if ($alt === null || !isset($alt['time'])) {
            return ['cpu_percent' => null, 'net_rx' => null, 'net_tx' => null];
        }

        $spanne = $jetzt - (float) $alt['time'];

        // Zu kurz oder zu lang her: dann lieber nichts als eine Fantasiezahl.
        // Nach einem Neustart laufen die Zähler bei null wieder los.
        if ($spanne < 1 || $spanne > 86400) {
            return ['cpu_percent' => null, 'net_rx' => null, 'net_tx' => null];
        }

        return $this->compare(
            is_array($alt['cpu'] ?? null) ? $alt['cpu'] : null,
            $cpu,
            is_array($alt['net'] ?? null) ? $alt['net'] : null,
            $net,
            $spanne
        );
    }

    /**
     * @param ?array{total: int, idle: int} $cpuVorher
     * @param ?array{total: int, idle: int} $cpuNachher
     * @param ?array{rx: int, tx: int} $netVorher
     * @param ?array{rx: int, tx: int} $netNachher
     * @return array{cpu_percent: ?float, net_rx: ?int, net_tx: ?int}
     */
    private function compare(
        ?array $cpuVorher,
        ?array $cpuNachher,
        ?array $netVorher,
        ?array $netNachher,
        float $spanne
    ): array {
        $cpu = null;

        if ($cpuVorher !== null && $cpuNachher !== null) {
            $gesamt = $cpuNachher['total'] - $cpuVorher['total'];
            $leer = $cpuNachher['idle'] - $cpuVorher['idle'];

            if ($gesamt > 0 && $leer >= 0) {
                $cpu = round(100.0 * ($gesamt - $leer) / $gesamt, 1);
                $cpu = max(0.0, min(100.0, $cpu));
            }
        }

        $rx = $tx = null;

        if ($netVorher !== null && $netNachher !== null && $spanne > 0) {
            // Nach einem Neustart sind die Zähler kleiner als vorher
            if ($netNachher['rx'] >= $netVorher['rx'] && $netNachher['tx'] >= $netVorher['tx']) {
                $rx = (int) round(($netNachher['rx'] - $netVorher['rx']) / $spanne);
                $tx = (int) round(($netNachher['tx'] - $netVorher['tx']) / $spanne);
            }
        }

        return ['cpu_percent' => $cpu, 'net_rx' => $rx, 'net_tx' => $tx];
    }

    /** @return ?array{total: int, idle: int} */
    private function cpuJiffies(): ?array
    {
        $inhalt = $this->readFile('/proc/stat');
        if ($inhalt === null || preg_match('/^cpu\s+(.+)$/m', $inhalt, $treffer) !== 1) {
            return null;
        }

        $felder = array_map('intval', preg_split('/\s+/', trim($treffer[1])) ?: []);
        if (count($felder) < 5) {
            return null;
        }

        // user nice system idle iowait irq softirq steal …
        // iowait zählt als Leerlauf: die CPU wartet, sie arbeitet nicht.
        return ['total' => array_sum($felder), 'idle' => $felder[3] + ($felder[4] ?? 0)];
    }

    /** @return ?array{rx: int, tx: int} */
    private function netCounters(): ?array
    {
        $inhalt = $this->readFile('/proc/net/dev');
        if ($inhalt === null) {
            return null;
        }

        $nurDiese = array_filter(array_map('trim', (array) App::config('monitor.interfaces', [])));
        $rx = $tx = 0;
        $gefunden = false;

        foreach (explode("\n", $inhalt) as $zeile) {
            if (!str_contains($zeile, ':')) {
                continue;
            }

            [$name, $rest] = explode(':', $zeile, 2);
            $name = trim($name);

            if ($nurDiese !== []) {
                if (!in_array($name, $nurDiese, true)) {
                    continue;
                }
            } elseif ($this->ignoriert($name)) {
                continue;
            }

            $felder = preg_split('/\s+/', trim($rest)) ?: [];
            if (count($felder) < 9) {
                continue;
            }

            $rx += (int) $felder[0];
            $tx += (int) $felder[8];
            $gefunden = true;
        }

        return $gefunden ? ['rx' => $rx, 'tx' => $tx] : null;
    }

    private function ignoriert(string $name): bool
    {
        if (in_array($name, self::IGNORE, true)) {
            return true;
        }

        foreach (self::IGNORE_PREFIX as $anfang) {
            if (str_starts_with($name, $anfang)) {
                return true;
            }
        }

        return false;
    }

    // --- Zustand zwischen zwei Messungen -----------------------------------

    private function statePath(string $datei = 'counters.json'): ?string
    {
        if ($this->stateDir === '') {
            return null;
        }

        if (!is_dir($this->stateDir) && !@mkdir($this->stateDir, 0750, true) && !is_dir($this->stateDir)) {
            return null;
        }

        return $this->stateDir . '/' . $datei;
    }

    /** @return ?array<string, mixed> */
    private function readState(string $datei = 'counters.json'): ?array
    {
        $pfad = $this->statePath($datei);

        if ($pfad === null || !is_file($pfad)) {
            return null;
        }

        $daten = json_decode((string) @file_get_contents($pfad), true);

        return is_array($daten) ? $daten : null;
    }

    /** @param array<string, mixed> $daten */
    private function writeState(array $daten, string $datei = 'counters.json'): void
    {
        $pfad = $this->statePath($datei);

        if ($pfad !== null) {
            @file_put_contents($pfad, json_encode($daten), LOCK_EX);
        }
    }

    private function readFile(string $pfad): ?string
    {
        if (!is_readable($pfad)) {
            return null;
        }

        $inhalt = @file_get_contents($pfad);

        return is_string($inhalt) && $inhalt !== '' ? $inhalt : null;
    }
}
