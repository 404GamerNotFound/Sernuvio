<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Vorschaubilder der Webseiten.
 *
 * Aufgenommen wird mit einem Browser auf dem eigenen Server (Chromium oder
 * Chrome im Kopflos-Betrieb). Dadurch verlässt keine Kundendomain die Maschine,
 * und es ist kein Dienst im Netz nötig. Fehlt der Browser, zeigt die Oberfläche
 * einen Platzhalter und sagt, womit man ihn nachinstalliert.
 *
 * Die Bilder liegen in storage/, also außerhalb des Webroots. Ausgeliefert
 * werden sie über eine Route mit derselben Rechteprüfung wie die Webseite
 * selbst — ein Vorschaubild verrät, wie eine Seite aussieht, und geht deshalb
 * nur die an, die die Webseite ohnehin sehen dürfen.
 *
 * Einen Datenbankeintrag gibt es nicht: der Stand der Datei ist der Zustand.
 */
final class ScreenshotManager
{
    /** Nach so vielen Sekunden gilt eine laufende Aufnahme als abgebrochen. */
    private const LOCK_STALE_SECONDS = 300;

    /** Webseite, die gerade aufgenommen wird; bestimmt den Profilordner. */
    private int $currentId = 0;

    public static function isEnabled(): bool
    {
        return (bool) App::config('screenshots.enabled', false);
    }

    // --- Browser -----------------------------------------------------------

    /**
     * Der Browser, mit dem aufgenommen wird. null heißt: keiner gefunden.
     * Das Ergebnis wird im Prozess gemerkt, die Suche läuft über PATH.
     */
    public function binary(): ?string
    {
        static $gefunden = false;
        static $pfad = null;

        if ($gefunden) {
            return $pfad;
        }

        $gefunden = true;

        $konfiguriert = trim((string) App::config('screenshots.binary', ''));
        if ($konfiguriert !== '') {
            return $pfad = is_executable($konfiguriert) ? $konfiguriert : null;
        }

        foreach ((array) App::config('screenshots.binaries', []) as $kandidat) {
            if (!is_string($kandidat) || $kandidat === '') {
                continue;
            }

            // Nur harmlose Namen und absolute Pfade, nichts mit Leerzeichen
            if (preg_match('#^/?[A-Za-z0-9._/-]+$#', $kandidat) !== 1) {
                continue;
            }

            if (str_contains($kandidat, '/')) {
                if (is_executable($kandidat)) {
                    return $pfad = $kandidat;
                }

                continue;
            }

            foreach (explode(':', (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin')) as $verzeichnis) {
                $voll = rtrim($verzeichnis, '/') . '/' . $kandidat;
                if ($verzeichnis !== '' && is_executable($voll)) {
                    return $pfad = $voll;
                }
            }
        }

        return $pfad = null;
    }

    public function available(): bool
    {
        return $this->binary() !== null;
    }

    // --- Ablage ------------------------------------------------------------

    public function dir(): string
    {
        $dir = rtrim((string) App::config('screenshots.dir', ''), '/');
        if ($dir === '') {
            throw new RuntimeException('Kein Ablageordner konfiguriert (screenshots.dir).');
        }

        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Ablageordner konnte nicht angelegt werden: ' . $dir);
        }

        return $dir;
    }

    /** Das Bild der Detailseite, oder mit $klein die kleine Fassung für die Liste. */
    public function file(int $websiteId, bool $klein = false): string
    {
        return $this->dir() . '/' . max(0, $websiteId) . ($klein ? '-klein' : '') . '.png';
    }

    private function lockFile(int $websiteId): string
    {
        return $this->dir() . '/' . max(0, $websiteId) . '.running';
    }

    private function errorFile(int $websiteId): string
    {
        return $this->dir() . '/' . max(0, $websiteId) . '.error';
    }

    public function exists(int $websiteId): bool
    {
        return is_file($this->file($websiteId));
    }

    /** Wann wurde zuletzt aufgenommen? null heißt: noch nie. */
    public function capturedAt(int $websiteId): ?int
    {
        $file = $this->file($websiteId);

        return is_file($file) ? (int) filemtime($file) : null;
    }

    public function isStale(int $websiteId, ?int $days = null): bool
    {
        $days = $days ?? (int) App::config('screenshots.max_age_days', 7);
        $captured = $this->capturedAt($websiteId);

        if ($captured === null) {
            return true;
        }

        return $captured < time() - max(1, $days) * 86400;
    }

    /**
     * Ist die Webseite für den Planer dran? Nur wenn das Bild alt ist **und**
     * der letzte Fehlversuch lange genug her ist. Ein Knopfdruck von Hand
     * fragt das nicht, der geht immer.
     */
    public function isDue(int $websiteId): bool
    {
        if (!$this->isStale($websiteId)) {
            return false;
        }

        $error = $this->errorFile($websiteId);
        if (!is_file($error)) {
            return true;
        }

        $minuten = max(1, (int) App::config('screenshots.retry_after_minutes', 60));

        return (int) filemtime($error) < time() - $minuten * 60;
    }

    public function isRunning(int $websiteId): bool
    {
        $lock = $this->lockFile($websiteId);

        if (!is_file($lock)) {
            return false;
        }

        if ((int) filemtime($lock) < time() - self::LOCK_STALE_SECONDS) {
            @unlink($lock);

            return false;
        }

        return true;
    }

    /** Der Fehler des letzten Versuchs, für die Anzeige. */
    public function lastError(int $websiteId): ?string
    {
        $file = $this->errorFile($websiteId);
        if (!is_file($file)) {
            return null;
        }

        $text = trim((string) file_get_contents($file));

        return $text === '' ? null : mb_substr($text, 0, 2000);
    }

    /** Bild, Fehler und Sperre einer Webseite entfernen. */
    public function forget(int $websiteId): void
    {
        foreach ([$this->file($websiteId), $this->file($websiteId, true), $this->errorFile($websiteId), $this->lockFile($websiteId)] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    // --- Adresse der Webseite ---------------------------------------------

    /**
     * Aufgenommen wird immer die eigene Domain. Die Adresse wird gebaut, nicht
     * eingegeben: so kann über die Vorschau kein fremdes Ziel abgerufen werden.
     */
    /**
     * Domain und weitere Hostnamen der Webseite mit ihrer ersten öffentlichen Adresse.
     * Namen ohne öffentliche Adresse fehlen. @return array<string, string>
     */
    public static function publicTargets(array $website): array
    {
        $domain = strtolower(trim((string) $website['domain']));
        $namen = array_merge([$domain], array_map('strtolower',
            Hosting::parseAliases((string) ($website['aliases'] ?? ''), $domain)));
        $ziele = [];
        foreach (array_unique($namen) as $name) {
            if (!Hosting::isValidHostname($name)) {
                continue;
            }
            $gefunden = null;
            foreach ([DNS_A, DNS_AAAA] as $art) {
                foreach ((@dns_get_record($name, $art) ?: []) as $eintrag) {
                    $adresse = $eintrag['ip'] ?? $eintrag['ipv6'] ?? null;
                    if (is_string($adresse) && filter_var($adresse, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false) {
                        $gefunden = $adresse;
                        break 2;
                    }
                }
            }
            if ($gefunden !== null) {
                $ziele[$name] = $gefunden;
            }
        }

        return $ziele;
    }

    public function url(array $website): ?string
    {
        $domain = strtolower(trim((string) $website['domain']));

        if (!Hosting::isValidHostname($domain)) {
            return null;
        }

        $pfad = (string) ($website['screenshot_path'] ?? '/');
        if (self::pathProblem($pfad) !== null) {
            $pfad = '/';
        }

        return ((int) ($website['ssl_enabled'] ?? 0) === 1 ? 'https://' : 'http://') . $domain . $pfad;
    }

    /**
     * Prüft den Pfad der Unterseite für das Vorschaubild. Liefert null, wenn er passt,
     * sonst den Übersetzungsschlüssel. Erlaubt sind / und ein Pfad mit Abfrage, ohne
     * Leerzeichen, Steuerzeichen, Backslash oder „..“.
     */
    public static function pathProblem(string $pfad): ?string
    {
        if ($pfad === '' || $pfad[0] !== '/' || strlen($pfad) > 200
            || preg_match('/[\\s\\x00-\\x1f\\x7f\\\\]/', $pfad) === 1 || str_contains($pfad, '..')) {
            return 'flash.shot_path_invalid';
        }

        return null;
    }

    // --- Aufnehmen ---------------------------------------------------------

    /** Startet die Aufnahme abgekoppelt. Die Oberfläche wartet nicht darauf. */
    public function start(int $websiteId): void
    {
        $command = trim((string) App::config('screenshots.command', ''));
        if ($command === '' || $websiteId <= 0) {
            throw new RuntimeException('Kein Aufnahmeprogramm konfiguriert (screenshots.command).');
        }

        $handle = popen($command . ' --website=' . $websiteId . ' > /dev/null 2>&1 &', 'r');
        if ($handle !== false) {
            pclose($handle);
        }
    }

    /**
     * Nimmt auf. Läuft im Hintergrundprogramm, nicht in einer Anfrage.
     *
     * @return array{ok: bool, message: string}
     */
    public function capture(array $website): array
    {
        $id = (int) $website['id'];
        $browser = $this->binary();

        if ($browser === null) {
            return $this->fail($id, 'Es ist kein Browser installiert, mit dem sich aufnehmen ließe.');
        }

        $url = $this->url($website);
        if ($url === null) {
            return $this->fail($id, 'Der Hostname der Webseite passt nicht.');
        }

        // Nur öffentliche Adressen. Die Seite stammt vom Kunden: ohne diese Sperre
        // könnte sie per Umleitung oder Skript Chromium auf interne Dienste schicken
        // (127.0.0.1, 10.x, 169.254.169.254) und deren Inhalt im Vorschaubild zeigen.
        $ziele = self::publicTargets($website);
        if (!isset($ziele[strtolower((string) $website['domain'])])) {
            return $this->fail($id, $url . "\n"
                . 'Die Domain zeigt auf keine öffentliche Adresse. Aus Sicherheitsgründen wird keine Vorschau aufgenommen.');
        }

        // Erst anklopfen. Antwortet die Seite gar nicht, malt Chromium seine
        // eigene Fehlerseite — die als Vorschau abzulegen wäre irreführend.
        $erreichbar = $this->reachable($url, $ziele);
        if (!$erreichbar['ok']) {
            return $this->fail($id, $url . "\n" . $erreichbar['message']);
        }

        // Sperre. Zwei Aufnahmen derselben Webseite gleichzeitig bringen nichts.
        $lock = $this->lockFile($id);
        if ($this->isRunning($id)) {
            return ['ok' => false, 'message' => 'Für diese Webseite läuft schon eine Aufnahme.'];
        }

        $handle = @fopen($lock, 'x');
        if ($handle === false) {
            return ['ok' => false, 'message' => 'Für diese Webseite läuft schon eine Aufnahme.'];
        }

        fclose($handle);

        $this->currentId = $id;
        $ziel = $this->dir() . '/' . $id . '.tmp.png';
        $profil = $this->profileDir($id);

        try {
            @unlink($ziel);

            $breite = max(320, min(2560, (int) App::config('screenshots.width', 1280)));
            $hoehe = max(240, min(2000, (int) App::config('screenshots.height', 800)));
            $warten = max(500, min(30000, (int) App::config('screenshots.wait_ms', 4000)));

            $args = [
                $browser,
                '--headless',
                '--disable-gpu',
                '--hide-scrollbars',
                '--no-first-run',
                '--no-default-browser-check',
                '--disable-extensions',
                '--disable-background-networking',
                '--disable-sync',
                '--disable-dev-shm-usage',
                '--mute-audio',
                '--force-device-scale-factor=1',
                '--user-data-dir=' . $profil,
                '--virtual-time-budget=' . $warten,
                '--window-size=' . $breite . ',' . $hoehe,
                '--screenshot=' . $ziel,
                // Der Seiteninhalt geht auf die Standardausgabe. Daran lässt
                // sich erkennen, ob Chromium die Seite geladen oder seine
                // eigene Fehlerseite gezeichnet hat.
                '--dump-dom',
            ];

            $abschalten = trim((string) App::config('screenshots.disable_features', ''));
            if ($abschalten !== '' && preg_match('#^[A-Za-z0-9,_-]+$#', $abschalten) === 1) {
                $args[] = '--disable-features=' . $abschalten;
            }

            if ((bool) App::config('screenshots.no_sandbox', false)) {
                $args[] = '--no-sandbox';
            }

            if ((bool) App::config('screenshots.ignore_certificate_errors', true)) {
                $args[] = '--ignore-certificate-errors';
            }

            // Abschottung: alles läuft über einen Proxy, den es nicht gibt, außer den
            // Hostnamen der Webseite — und die nur zu ihrer geprüften öffentlichen Adresse
            // (gegen DNS-Rebinding). "<-loopback>" hebt die eingebaute Ausnahme für
            // 127.0.0.1/localhost auf. Fremde Inhalte (CDN, Schriften) fehlen dadurch in
            // der Vorschau; das ist der Preis.
            $regeln = [];
            foreach ($ziele as $name => $adresse) {
                $regeln[] = 'MAP ' . $name . ' ' . (str_contains($adresse, ':') ? '[' . $adresse . ']' : $adresse);
            }
            $args[] = '--proxy-server=http://127.0.0.1:9';
            $args[] = '--proxy-bypass-list=<-loopback>;' . implode(';', array_keys($ziele));
            $args[] = '--host-resolver-rules=' . implode(', ', $regeln);

            // Die Adresse zuletzt und hinter "--": sie ist gebaut, nicht eingegeben,
            // aber ein Argument, das wie eine Option aussieht, bleibt so wirkungslos.
            $args[] = '--';
            $args[] = $url;

            $ergebnis = $this->exec($args, max(10, (int) App::config('screenshots.timeout', 45)));

            if (!is_file($ziel) || (int) filesize($ziel) === 0) {
                $meldung = $this->onlyMessages($ergebnis['output']);

                if (str_contains($meldung, 'No usable sandbox') || str_contains($meldung, 'SUID sandbox')) {
                    $meldung = 'Chromium startet mit seiner Sandbox nicht. '
                        . 'In der Konfiguration lässt sich screenshots.no_sandbox setzen. '
                        . $meldung;
                }

                return $this->fail($id, $url . "\n" . ($meldung !== '' ? $meldung : 'Es kam kein Bild zurück.'));
            }

            // Ist das wirklich ein Bild?
            $groesse = @getimagesize($ziel);
            if ($groesse === false || $groesse[2] !== IMAGETYPE_PNG) {
                @unlink($ziel);

                return $this->fail($id, 'Die Aufnahme ist kein PNG geworden.');
            }

            // Chromiums eigene Fehlerseite als Vorschau abzulegen wäre irreführend:
            // sie sieht aus wie eine Seite, ist aber keine. Zwei Kennzeichen
            // müssen zusammenkommen, damit eine echte Seite nicht hereinfällt.
            if ($this->isErrorPage($ergebnis['output'])) {
                @unlink($ziel);

                return $this->fail(
                    $id,
                    $url . "\n" . 'Der Browser konnte die Seite nicht laden und hat seine eigene '
                    . 'Fehlerseite gezeigt. Ist sie von diesem Server aus erreichbar?'
                );
            }

            // Ein Bild zu haben heißt nicht, etwas aufgenommen zu haben: lädt die
            // Seite nicht, liefert der Browser eine weiße Fläche und meldet nichts.
            if ($this->isBlank($ziel)) {
                @unlink($ziel);

                return $this->fail(
                    $id,
                    $url . "\n" . 'Die Seite kam leer zurück. Ist sie unter dieser Adresse erreichbar?'
                );
            }

            $this->shrink($ziel);
            self::shrinkImage($ziel, $this->file($id, true), (int) App::config('screenshots.small_width', 320));

            if (!@rename($ziel, $this->file($id))) {
                @unlink($ziel);

                return $this->fail($id, 'Das Bild ließ sich nicht ablegen.');
            }

            @chmod($this->file($id), 0640);
            @unlink($this->errorFile($id));

            return ['ok' => true, 'message' => $url . ' aufgenommen (' . $groesse[0] . '×' . $groesse[1] . ').'];
        } finally {
            @unlink($lock);
            $this->removeTree($profil);

            if (is_file($ziel)) {
                @unlink($ziel);
            }
        }
    }

    /**
     * Antwortet die Webseite überhaupt? Geprüft wird nur der Transport: ein
     * Fehler der Anwendung (500) ist eine ehrliche Vorschau und wird aufgenommen.
     *
     * @return array{ok: bool, message: string}
     */
    private function reachable(string $url, array $ziele = []): array
    {
        $timeout = max(5, min(30, (int) App::config('screenshots.timeout', 45) / 3));

        if (function_exists('curl_init')) {
            $handle = curl_init($url);
            if ($handle === false) {
                return ['ok' => false, 'message' => 'Die Adresse ließ sich nicht aufrufen.'];
            }

            // Ohne Umleitungen und fest auf die geprüfte Adresse: eine Umleitung (3xx)
            // zählt schon als Antwort, folgen muss der Abruf ihr nicht.
            $festgelegt = [];
            foreach ($ziele as $name => $adresse) {
                foreach ([80, 443] as $port) {
                    $festgelegt[] = $name . ':' . $port . ':' . (str_contains($adresse, ':') ? '[' . $adresse . ']' : $adresse);
                }
            }
            curl_setopt_array($handle, [
                CURLOPT_NOBODY => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_RESOLVE => $festgelegt,
                CURLOPT_TIMEOUT => (int) $timeout,
                CURLOPT_CONNECTTIMEOUT => (int) $timeout,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_USERAGENT => 'Sernuvio/' . App::config('version', '0'),
            ]);

            $ok = curl_exec($handle) !== false;
            $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $fehler = curl_error($handle);
            curl_close($handle);

            if (!$ok || $code === 0) {
                return ['ok' => false, 'message' => $fehler !== ''
                    ? 'Die Webseite antwortet nicht: ' . $fehler
                    : 'Die Webseite antwortet nicht.'];
            }

            return ['ok' => true, 'message' => 'HTTP ' . $code];
        }

        $context = stream_context_create([
            'http' => ['method' => 'HEAD', 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);

        $kopf = @get_headers($url, true, $context);

        return $kopf === false
            ? ['ok' => false, 'message' => 'Die Webseite antwortet nicht.']
            : ['ok' => true, 'message' => 'erreichbar'];
    }

    private function profileDir(int $websiteId): string
    {
        return $this->dir() . '/profil-' . max(0, $websiteId);
    }

    /** Hat Chromium seine eigene Fehlerseite gezeichnet? */
    private function isErrorPage(string $output): bool
    {
        return str_contains($output, 'main-frame-error') && str_contains($output, 'neterror');
    }

    /**
     * Aus der Ausgabe des Browsers die Meldungen herausziehen. Mit --dump-dom
     * steht dort auch der Seitenquelltext; der gehört nicht in eine Fehlermeldung.
     */
    private function onlyMessages(string $output): string
    {
        $zeilen = [];

        foreach (explode("\n", $output) as $zeile) {
            $zeile = trim($zeile);

            if ($zeile === '' || str_starts_with($zeile, '<') || str_contains($zeile, '</')) {
                continue;
            }

            $zeilen[] = $zeile;

            if (count($zeilen) >= 12) {
                break;
            }
        }

        return implode("\n", $zeilen);
    }

    /**
     * Ist das Bild einfarbig? Dann hat der Browser nichts gerendert — bei einer
     * Seite, die nicht lädt, kommt eine weiße Fläche zurück. Geprüft wird ein
     * Raster, nicht jedes Pixel.
     */
    private function isBlank(string $file): bool
    {
        if (!function_exists('imagecreatefrompng')) {
            return false;
        }

        $bild = @imagecreatefrompng($file);
        if ($bild === false) {
            return false;
        }

        $breite = imagesx($bild);
        $hoehe = imagesy($bild);
        $farben = [];

        for ($x = 0; $x < 40; $x++) {
            for ($y = 0; $y < 25; $y++) {
                $px = (int) ($x * ($breite - 1) / 39);
                $py = (int) ($y * ($hoehe - 1) / 24);
                $farben[imagecolorat($bild, $px, $py)] = true;

                if (count($farben) > 2) {
                    imagedestroy($bild);

                    return false;
                }
            }
        }

        imagedestroy($bild);

        return true;
    }

    /** Verkleinert das Bild, wenn GD vorliegt. Spart Platz und Ladezeit. */
    /**
     * Schreibt eine verkleinerte Kopie von $quelle nach $ziel, mit der Breite $breite und
     * dem Seitenverhältnis erhalten. Ohne GD oder wenn das Bild schon schmal genug ist, wird
     * kopiert. Liefert false, wenn nichts geschrieben werden konnte.
     */
    public static function shrinkImage(string $quelle, string $ziel, int $breite): bool
    {
        $breite = max(160, min(2560, $breite));
        $groesse = @getimagesize($quelle);
        if ($groesse === false) {
            return false;
        }

        if (!function_exists('imagecreatefrompng') || !function_exists('imagescale') || $groesse[0] <= $breite) {
            return @copy($quelle, $ziel);
        }

        $bild = @imagecreatefrompng($quelle);
        if ($bild === false) {
            return @copy($quelle, $ziel);
        }

        $klein = @imagescale($bild, $breite);
        $ok = false;
        if ($klein !== false) {
            $ok = @imagepng($klein, $ziel, 6);
            imagedestroy($klein);
        }
        imagedestroy($bild);

        return $ok;
    }

    private function shrink(string $file): void
    {
        $breite = max(200, min(2560, (int) App::config('screenshots.thumb_width', 640)));

        if (!function_exists('imagecreatefrompng') || !function_exists('imagescale')) {
            return;
        }

        $groesse = @getimagesize($file);
        if ($groesse === false || $groesse[0] <= $breite) {
            return;
        }

        $bild = @imagecreatefrompng($file);
        if ($bild === false) {
            return;
        }

        $klein = @imagescale($bild, $breite);
        if ($klein !== false) {
            @imagepng($klein, $file, 6);
            imagedestroy($klein);
        }

        imagedestroy($bild);
    }

    /** @return array{ok: false, message: string} */
    private function fail(int $websiteId, string $message): array
    {
        @file_put_contents($this->errorFile($websiteId), gmdate('c') . "\n" . $message, LOCK_EX);

        return ['ok' => false, 'message' => $message];
    }

    /**
     * Chromium starten, mit eigenem Profil und Frist.
     *
     * Die Schleife steht in ProcessRunner; hier steht nur, was Chromium
     * braucht: ein Heimatverzeichnis, das es beschreiben darf, und die
     * XDG-Variablen, ohne die es nach einem Schlüsselbund sucht und wartet.
     *
     * @param list<string> $args
     * @return array{code: int, output: string}
     */
    private function exec(array $args, int $timeout): array
    {
        // Chromium legt eigene Ordner an (dconf, Profilreste). Sie gehören in das
        // Profil der Aufnahme, das danach gelöscht wird, nicht in die Ablage.
        $heim = $this->profileDir($this->currentId);

        if (!is_dir($heim)) {
            @mkdir($heim, 0700, true);
        }

        return ProcessRunner::run($args, $heim, [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'LC_ALL' => 'C',
            'HOME' => $heim,
            // Sonst sucht Chromium nach einem Schlüsselbund und wartet darauf
            'XDG_CONFIG_HOME' => $heim,
            'XDG_CACHE_HOME' => $heim,
            'XDG_DATA_HOME' => $heim,
        ], $timeout, 32768, 'Der Browser ließ sich nicht starten.');
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach ((array) @scandir($path) as $entry) {
            if (is_string($entry) && $entry !== '.' && $entry !== '..') {
                $this->removeTree($path . '/' . $entry);
            }
        }

        @rmdir($path);
    }

    /** Hinweis, wie sich der Browser nachinstallieren lässt. */
    public static function installHint(): string
    {
        $profil = (string) App::config('php.profile', 'debian');

        return $profil === 'rhel' ? 'sudo dnf install chromium' : 'sudo apt install chromium';
    }
}
