<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Sernuvio\Repositories\BackupRepository;

/**
 * Neue Versionen des Panels, angeboten von sernuvio.de.
 *
 * Diese Klasse sieht nur nach und zeigt an. Eingespielt wird vom root-Helfer sernuvio-update
 * (Aktion „panel“). Der lädt selbst, prüft selbst und bekommt von hier weder Adresse noch
 * Version: Ein übernommenes Panel kann nur auslösen, was wir unterschrieben haben.
 *
 * Ausgelöst wird es vom Knopf auf /settings/update oder, ab Werk, nachts vom Planer (autoIfDue()).
 */
final class PanelUpdate
{
    /** Gegenstück zum Schlüssel, mit dem GitHub Actions die Pakete unterschreibt. Auch im Helfer. */
    public const PUBLIC_KEY = 'u1kDBo0bS52iQiKnRnoVuqk9MJrSXvtlwSLv8sVgcC8=';
    public const CONTEXT = "sernuvio-release-v1\n";

    private const EVERY_SECONDS = 21600;
    /** So oft versucht es die Automatik je Version, einmal in der Nacht. Danach entscheidet ein Mensch. */
    private const AUTO_TRIES = 3;

    /** @return array{current: string, latest: string, date: string, notes: string, available: bool, checked_at: int, error: string} */
    public static function status(): array
    {
        $s = self::read();
        $r = self::verify((string) ($s['release'] ?? ''));

        return ['current' => Version::NUMBER, 'latest' => (string) ($r['version'] ?? ''), 'date' => (string) ($r['date'] ?? ''),
            'notes' => is_string($r['notes'] ?? null) ? $r['notes'] : '',
            'available' => $r !== null && version_compare($r['version'], Version::NUMBER, '>'),
            'checked_at' => (int) ($s['checked_at'] ?? 0), 'error' => (string) ($s['error'] ?? '')];
    }

    /** @return array<string, mixed>|null nur mit gültiger Unterschrift */
    public static function verify(string $json, string $publicKey = self::PUBLIC_KEY): ?array
    {
        $huelle = json_decode($json, true);
        $text = base64_decode((string) ($huelle['manifest'] ?? ''), true);
        $unterschrift = base64_decode((string) ($huelle['signature'] ?? ''), true);
        if (!is_string($text) || !is_string($unterschrift) || strlen($unterschrift) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($unterschrift, self::CONTEXT . $text, (string) base64_decode($publicKey, true))) {
            return null;
        }
        $r = json_decode($text, true);

        return is_array($r) && preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/D', (string) ($r['version'] ?? '')) === 1 ? $r : null;
    }

    /** @return string leer bei Erfolg, sonst der Grund als Text */
    public static function check(): string
    {
        $s = ['tried_at' => time()] + self::read();
        try {
            $c = curl_init(rtrim((string) App::config('license.server', License::SHOP), '/') . '/releases/latest.json');
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_USERAGENT => 'Sernuvio']);
            $antwort = curl_exec($c);
            $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            if (!is_string($antwort) || $status !== 200) {
                throw new RuntimeException(t($status === 404 ? 'panel_update.none' : 'panel_update.unreachable'));
            }
            if (self::verify($antwort) === null) {
                throw new RuntimeException(t('panel_update.bad_signature'));
            }
            $s = ['release' => $antwort, 'checked_at' => time(), 'error' => ''] + $s;
        } catch (RuntimeException $fehler) {
            $s = ['error' => $fehler->getMessage()] + $s;
        }
        self::write($s);

        return (string) $s['error'];
    }

    /** Für den Planer: viermal am Tag, nach einem Fehler stündlich. */
    public static function checkIfDue(int $now): void
    {
        $s = self::read();
        if ($now - (int) ($s['tried_at'] ?? 0) >= (($s['error'] ?? '') === '' ? self::EVERY_SECONDS : 3600)) {
            self::check();
        }
    }

    /**
     * Den Auftrag auflegen, samt Hosting-Servern: Haupt- und Hosting-Server sprechen miteinander und
     * sollen denselben Stand haben. Die Hosting-Server zuerst, weil der eigene Lauf PHP neu lädt.
     *
     * @return array{0: string, 1: list<string>} Auftrag und Hosting-Server, die nicht mitmachen
     */
    public static function start(string $wer = ''): array
    {
        $manager = new UpdateManager();
        $auftrag = $manager->createJob(UpdateManager::ACTION_PANEL);
        $fehler = [];
        foreach (ClusterUpdates::available() ? ClusterUpdates::dispatch(UpdateManager::ACTION_PANEL) : [] as $knoten) {
            if (!$knoten['ok']) {
                $fehler[] = $knoten['name'] . ': ' . $knoten['message'];
            }
        }
        AuditLog::record('panel_update', self::status()['latest'], $wer);
        $manager->startWorker($auftrag);

        return [$auftrag, $fehler];
    }

    /** Hosting-Server aktualisiert ihr Hauptserver mit; allein liefen sie ihm davon. */
    public static function autoEnabled(): bool
    {
        return App::config('update.panel_auto', true) === true && UpdateManager::isEnabled()
            && !ClusterHosting::isWorker() && UpdateManager::panelUpdateAllowed();
    }

    /** @return array{enabled: bool, at: int, failed: bool} at: wann die neue Version kommt, 0 wenn keine wartet */
    public static function autoInfo(int $now): array
    {
        $a = self::read()['auto'] ?? [];
        $neu = self::status();
        $an = self::autoEnabled();
        $diese = $an && $neu['available'] && ($a['version'] ?? '') === $neu['latest'];
        $aus = $diese && (int) $a['tries'] >= self::AUTO_TRIES;

        return ['enabled' => $an, 'failed' => $aus,
            'at' => $an && $neu['available'] && !$aus ? max($now, self::slot($diese ? max((int) $a['seen'], (int) $a['at']) : $now)) : 0];
    }

    /** Der erste Termin nach $seit. Die Minute hängt am Server, damit nicht alle zugleich laden. */
    public static function slot(int $seit): int
    {
        $tag = (new DateTimeImmutable('@' . $seit))->setTimezone(new DateTimeZone(CronManager::timezone()));
        $minute = hexdec(substr(hash('sha256', App::root() . '|' . gethostname()), 0, 4)) % 60;
        $termin = $tag->setTime(max(0, min(23, (int) App::config('update.panel_auto_hour', 5))), $minute);

        return ($termin->getTimestamp() > $seit ? $termin : $termin->modify('+1 day'))->getTimestamp();
    }

    /**
     * Für den Planer, jede Minute: eine neue Version in der nächsten Nacht einspielen und danach sagen,
     * wie es ausging. War der Server zu der Zeit aus, wird es nachgeholt.
     *
     * @param array{status?: array<string, mixed>, start?: callable, job?: callable, wait?: callable, notify?: callable} $h nur für Tests
     */
    public static function autoIfDue(int $now, array $h = []): void
    {
        $neu = $h['status'] ?? self::status();
        $melden = $h['notify'] ?? static fn (bool $gut, string $version, string $detail) => (new NotificationManager())->panelUpdate($gut, $version, $detail);
        $a = self::read()['auto'] ?? [];
        $merken = static function (array $a): void {
            self::write(['auto' => $a] + self::read());
        };

        if (($a['job'] ?? '') !== '') {
            [$stand, $protokoll] = ($h['job'] ?? self::jobState(...))($a['job']);
            if (in_array($stand, [UpdateManager::JOB_PENDING, UpdateManager::JOB_RUNNING], true)) {
                return;
            }
            $gut = version_compare($neu['current'], $a['version'], '>=');
            // Dieser Durchgang kann noch mit dem alten Code gestartet sein; der nächste weiß es sicher
            if (!$gut && $stand === UpdateManager::JOB_DONE && $now - ($a['done_at'] ?? $now) < 120) {
                $merken($a + ['done_at' => $now]);

                return;
            }
            $merken(['job' => '', 'done_at' => null] + $a);
            $melden($gut, (string) $a['version'], $gut ? (string) ($a['nodes'] ?? '') : mb_strcut(trim($protokoll), -1500));

            return;
        }

        if (!($h['enabled'] ?? self::autoEnabled()) || !$neu['available']) {
            // Wer die Automatik später wieder einschaltet, soll nicht sofort überrascht werden
            if ($a !== []) {
                $merken([]);
            }

            return;
        }
        if (($a['version'] ?? '') !== $neu['latest']) {
            $merken(['version' => $neu['latest'], 'seen' => $now, 'at' => 0, 'tries' => 0]);

            return;
        }
        if ($a['tries'] >= self::AUTO_TRIES || $now < self::slot(max((int) $a['seen'], (int) $a['at'])) || ($h['wait'] ?? self::mustWait(...))()) {
            return;
        }
        // Vor dem Start merken: Bricht der Durchgang ab, darf es nicht jede Minute von vorn losgehen
        $a = ['at' => $now, 'tries' => $a['tries'] + 1] + $a;
        $merken($a);
        try {
            [$auftrag, $fehler] = ($h['start'] ?? static fn (): array => self::start('scheduler'))();
            $merken(['job' => $auftrag, 'nodes' => implode("\n", $fehler)] + $a);
        } catch (RuntimeException $fehler) {
            $melden(false, (string) $a['version'], $fehler->getMessage());
        }
    }

    /**
     * Für den Planer: Hosting-Server nachholen, die eine Aktualisierung verpasst haben, etwa weil sie nicht
     * erreichbar waren. Einmal je Nacht und nur, wenn dieser Server selbst auf dem neuesten Stand ist.
     *
     * @param array{enabled?: bool, available?: bool, behind?: callable, dispatch?: callable, wait?: callable} $h nur für Tests
     */
    public static function nodesIfDue(int $now, array $h = []): void
    {
        if (!($h['enabled'] ?? (self::autoEnabled() && ClusterUpdates::available())) || ($h['available'] ?? self::status()['available'])) {
            return;
        }
        $zuletzt = (int) (self::read()['nodes_at'] ?? 0);
        if ($zuletzt > 0 && ($now < self::slot($zuletzt) || ($h['wait'] ?? self::mustWait(...))())) {
            return;
        }
        self::write(['nodes_at' => $now] + self::read());
        // Beim ersten Mal nur merken, dann gilt der nächste Termin
        $alt = $zuletzt === 0 ? [] : ($h['behind'] ?? static fn (): array => ClusterUpdates::behind(ClusterUpdates::status()))();
        if ($alt === []) {
            return;
        }
        foreach (($h['dispatch'] ?? static fn (array $ids): array => ClusterUpdates::dispatch(UpdateManager::ACTION_PANEL, $ids))($alt) as $knoten) {
            if (!$knoten['ok']) {
                error_log('Panel-Update auf ' . $knoten['name'] . ': ' . $knoten['message']);
            }
        }
    }

    /** Eine Sicherung oder ein anderer Update-Lauf soll nicht mittendrin neuen Code bekommen. */
    private static function mustWait(): bool
    {
        return (new UpdateManager())->busy() || (new BackupRepository())->anyRunning();
    }

    /** @return array{0: string, 1: string} Zustand und Protokoll */
    private static function jobState(string $id): array
    {
        foreach ((new UpdateManager())->jobs(100) as $job) {
            if ($job['id'] === $id) {
                return [$job['status'], $job['log']];
            }
        }

        return [UpdateManager::JOB_FAILED, ''];
    }

    private static function file(): string
    {
        return App::root() . '/storage/panel-update.json';
    }

    /** @return array<string, mixed> */
    private static function read(): array
    {
        $s = json_decode((string) @file_get_contents(self::file()), true);

        return is_array($s) ? $s : [];
    }

    /** @param array<string, mixed> $s */
    private static function write(array $s): void
    {
        @file_put_contents(self::file(), json_encode($s, JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    }

    /** Versionstext von GitHub als HTML: Überschriften, Listen, Fettes und Code. Alles andere bleibt Text. */
    public static function notesHtml(string $notes): string
    {
        $html = '';
        $liste = false;
        foreach (explode("\n", str_replace("\r", '', $notes)) as $zeile) {
            $zeile = trim($zeile);
            $punkt = preg_match('/^[-*] +(.+)$/', $zeile, $p) === 1;
            if ($liste !== $punkt && ($punkt || $zeile !== '')) {
                $html .= $punkt ? '<ul class="mb-2 ps-3">' : '</ul>';
                $liste = $punkt;
            }
            if ($zeile === '' || preg_match('/^-{3,}$/', $zeile) === 1) {
                continue;
            }
            $titel = preg_match('/^#{1,6} +(.+)$/', $zeile, $u) === 1;
            $text = (string) preg_replace(['/\*\*(.+?)\*\*/u', '/`([^`]+)`/u'], ['<strong>$1</strong>', '<code>$1</code>'], e($punkt ? $p[1] : ($titel ? $u[1] : $zeile)));
            $html .= $punkt ? "<li>$text</li>" : ($titel ? '<h3 class="h6 mt-3 mb-1">' . $text . '</h3>' : "<p>$text</p>");
        }

        return $html . ($liste ? '</ul>' : '');
    }
}
