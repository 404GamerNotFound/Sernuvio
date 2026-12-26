<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Throwable;

/**
 * Pakete aller Server des Verbunds.
 *
 * Der Hauptserver aktualisiert sich selbst über den Helfer; die Knoten über
 * dieselbe signierte Leitung, über die auch das Hosting läuft. Im Auftrag
 * steht nur 'check' oder 'upgrade' — ein Paketname reist nie über diese
 * Leitung, und jeder Knoten entscheidet selbst, ob sein Helfer bereitsteht.
 *
 * **Nicht abgewartet wird hier nichts.** Ein Upgrade dauert Minuten; die
 * Fächerung stößt je Knoten nur an und liest später den Stand nach. Sonst
 * säße der Browser auf einem Request, der über die Zahl der Knoten hinweg
 * aufaddiert, und das globale Schloss der Hosting-Leitung dazu.
 */
final class ClusterUpdates
{
    /** Wie lange der zuletzt gelesene Stand je Knoten gilt. */
    private const FRESH_SECONDS = 60;
    /** Damit holt sich ein Server die neue Version selbst, egal wie alt er ist. */
    public const COMMAND = 'curl -fsSL https://sernuvio.de/get.sh | sudo bash';

    public static function available(): bool
    {
        return ClusterHosting::nodes() !== [];
    }

    /**
     * Einen Auftrag an alle Knoten geben.
     *
     * Ein Knoten, der nicht antwortet, hält die übrigen nicht auf: sein
     * Fehler landet in seiner Zeile, und der Durchgang geht weiter. Alles
     * andere hieße, dass ein abgeschalteter Server die Wartung des ganzen
     * Verbunds verhindert.
     *
     * @param list<int>|null $only nur diese Knoten, null für alle
     * @return array<int, array{name: string, ok: bool, message: string}>
     */
    public static function dispatch(string $action, ?array $only = null): array
    {
        $ergebnis = [];

        foreach (ClusterHosting::nodes() as $id => $node) {
            if ($only !== null && !in_array($id, $only, true)) {
                continue;
            }
            try {
                ClusterHosting::request(self::ziel($id), 'update-queue', ['action' => $action]);
                $ergebnis[$id] = ['name' => $node['name'], 'ok' => true, 'message' => ''];
            } catch (Throwable $fehler) {
                $ergebnis[$id] = ['name' => $node['name'], 'ok' => false,
                    'message' => $action === UpdateManager::ACTION_PANEL && self::tooOld($id, $fehler)
                        ? t('update.node_manual') . ' ' . self::COMMAND : $fehler->getMessage()];
            }
        }

        self::forget();

        return $ergebnis;
    }

    /**
     * Der Stand je Knoten, kurz zwischengespeichert.
     *
     * Die Seite des Hauptservers fragt sonst bei jedem Aufruf jeden Knoten —
     * und wartet im schlechtesten Fall je Knoten vier Sekunden auf eine
     * Verbindung, die nicht zustande kommt.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function status(): array
    {
        $gespeichert = self::readCache();
        if ($gespeichert !== null) {
            return $gespeichert;
        }

        $stand = [];
        foreach (ClusterHosting::nodes() as $id => $node) {
            $zeile = ['name' => $node['name'], 'address' => $node['public_ip'], 'reachable' => false,
                'ready' => false, 'reason' => '', 'busy' => false, 'pending' => 0,
                'checked_at' => '', 'reboot_required' => false,
                'last_status' => '', 'last_action' => '', 'last_at' => '', 'version' => '', 'problem' => '', 'manual' => false];

            try {
                // Kurz gefasst: diese Abfrage hängt an einem Seitenaufruf.
                $antwort = ClusterHosting::request(self::ziel($id), 'update-status', [], 2, 8);
                $zeile['reachable'] = true;
                foreach (['ready', 'busy', 'reboot_required'] as $feld) {
                    $zeile[$feld] = (bool) ($antwort[$feld] ?? false);
                }
                foreach (['reason', 'checked_at', 'last_status', 'last_action', 'last_at', 'version'] as $feld) {
                    $zeile[$feld] = (string) ($antwort[$feld] ?? '');
                }
                $zeile['pending'] = max(0, (int) ($antwort['pending'] ?? 0));
                $zeile['manual'] = $zeile['version'] === '' && self::tooOld($id);
            } catch (Throwable $fehler) {
                $zeile['reason'] = $fehler->getMessage();
                $zeile['problem'] = $fehler instanceof NodeError ? $fehler->reason : NodeError::OTHER;
            }

            $stand[$id] = $zeile;
        }

        self::writeCache($stand);

        return $stand;
    }

    /**
     * Kennt der Knoten den Auftrag „neue Version einspielen“ noch nicht? Er kam in 0.14 zusammen mit der Abfrage
     * „server-status“. An ihr lässt es sich ablesen, ohne etwas anzustoßen.
     */
    private static function tooOld(int $id, ?Throwable $fehler = null): bool
    {
        $abgelehnt = static fn (?Throwable $f): bool => $f instanceof NodeError && $f->reason === NodeError::ANSWERED;
        if ($fehler !== null && !$abgelehnt($fehler)) {
            return false;
        }
        try {
            ClusterHosting::request(self::ziel($id), 'server-status', [], 2, 6);

            return false;
        } catch (Throwable $f) {
            return $abgelehnt($f);
        }
    }

    /**
     * Knoten mit einer älteren Fassung als dieser Server, die sich von hier aus nachholen lassen.
     *
     * @param array<int, array<string, mixed>> $status aus status()
     * @return list<int>
     */
    public static function behind(array $status, string $current = Version::NUMBER): array
    {
        return array_keys(array_filter($status, static fn (array $z): bool => $z['reachable'] && !($z['manual'] ?? false)
            && version_compare(($z['version'] ?? '') ?: '0', $current, '<')));
    }

    public static function forget(): void
    {
        @unlink(self::cachePath());
    }

    /**
     * Ein Knoten ohne Webseite. Die Leitung verlangt einen Schlüssel im
     * richtigen Format; für serverweite Aufträge ist er bedeutungslos, weil
     * der Knoten ihn gar nicht erst nachschlägt.
     *
     * @return array<string, mixed>
     */
    private static function ziel(int $serverId): array
    {
        return ['hosting_server_id' => $serverId, 'hosting_key' => bin2hex(random_bytes(32))];
    }

    private static function cachePath(): string
    {
        return App::root() . '/storage/cluster-updates.json';
    }

    /** @return array<int, array<string, mixed>>|null */
    private static function readCache(): ?array
    {
        $roh = @file_get_contents(self::cachePath());
        $daten = is_string($roh) ? json_decode($roh, true) : null;

        if (!is_array($daten) || !is_int($daten['at'] ?? null) || !is_array($daten['nodes'] ?? null)) {
            return null;
        }

        if ($daten['at'] + self::FRESH_SECONDS < time()) {
            return null;
        }

        $stand = [];
        foreach ($daten['nodes'] as $id => $zeile) {
            if (is_array($zeile)) {
                $stand[(int) $id] = $zeile;
            }
        }

        return $stand;
    }

    /** @param array<int, array<string, mixed>> $stand */
    private static function writeCache(array $stand): void
    {
        @file_put_contents(
            self::cachePath(),
            json_encode(['at' => time(), 'nodes' => $stand], JSON_INVALID_UTF8_SUBSTITUTE),
            LOCK_EX
        );
    }
}
