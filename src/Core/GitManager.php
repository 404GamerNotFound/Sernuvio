<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Git-Anbindung einer Webseite.
 *
 * Sernuvio holt von einem entfernten Repository und veröffentlicht den Stand
 * im Dokumentenverzeichnis. Entwickelt wird hier nicht: es gibt kein Commit,
 * kein Push, keine Arbeitskopie im Dokumentenverzeichnis.
 *
 * Aufbau:
 *   <vhost_root>/<domain>/git/repo.git   nackter Klon, außerhalb des Dokumentenverzeichnisses
 *   <Zielverzeichnis>                    die veröffentlichten Dateien, ohne .git
 *
 * Veröffentlicht wird mit "checkout --work-tree". Dadurch landet kein .git
 * im Dokumentenverzeichnis, und es wird nur geschrieben, was sich geändert hat.
 *
 * Rechte: alles läuft mit den Rechten des Webserver-Benutzers, wie der
 * Dateimanager. Git braucht hier keine Sonderrechte, also auch kein sudo.
 */
final class GitManager
{
    use JobFiles;

    public const JOB_PENDING = 'pending';
    public const JOB_RUNNING = 'running';
    public const JOB_DONE = 'done';
    public const JOB_FAILED = 'failed';

    /** Aufträge, die der Arbeiter im Hintergrund abarbeitet. */
    public const ACTIONS = ['clone', 'fetch', 'deploy', 'update'];

    public const AUTH_MODES = ['none', 'token', 'key'];

    /** Hängt ein Auftrag länger, gilt er als fehlgeschlagen. */
    private const STALE_AFTER_SECONDS = 1800;

    public static function isEnabled(): bool
    {
        return (bool) App::config('git.enabled', false);
    }

    // --- Prüfungen ---------------------------------------------------------

    /**
     * Welche Art von Adresse ist das? Erlaubt sind nur https und ssh.
     *
     * Bewusst nicht erlaubt:
     *   - Zugangsdaten in der Adresse (https://user:token@...). Sie würden in
     *     .git/config landen und dort im Klartext stehen bleiben.
     *   - git:// (unverschlüsselt und ohne Authentifizierung)
     *   - file://, ext::, alles andere. "ext::" kann beliebige Befehle starten.
     *   - Adressen, die mit "-" beginnen. Git würde sie als Option lesen,
     *     etwa --upload-pack=<befehl>.
     */
    public static function urlKind(string $url): ?string
    {
        if ($url === '' || strlen($url) > 512 || trim($url) !== $url) {
            return null;
        }

        // Keine Steuerzeichen, kein Leerraum, kein "@" außer als Benutzertrenner
        if (preg_match('/[\s\x00-\x1f\x7f]/', $url) === 1) {
            return null;
        }

        if (str_contains($url, '..')) {
            return null;
        }

        // Hostname: einzelne Namen (ein eigenes GitLab im LAN heißt gern nur
        // "gitlab"), Namen mit Punkten und IPv4-Adressen.
        $label = '[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?';
        $host = $label . '(?:\.' . $label . ')*';
        $port = '(?::[0-9]{1,5})?';
        $path = '/[A-Za-z0-9][A-Za-z0-9._/-]{0,250}';

        if (preg_match('#^https://' . $host . $port . $path . '$#', $url) === 1) {
            return 'https';
        }

        $user = '[A-Za-z0-9._-]{1,64}';

        // ssh://git@host[:port]/pfad
        if (preg_match('#^ssh://(?:' . $user . '@)?' . $host . $port . $path . '$#', $url) === 1) {
            return 'ssh';
        }

        // git@host:pfad (die kurze Schreibweise, die GitHub anzeigt)
        if (preg_match('#^' . $user . '@' . $host . ':[A-Za-z0-9][A-Za-z0-9._/-]{0,250}$#', $url) === 1) {
            return 'ssh';
        }

        return null;
    }

    public static function isValidUrl(string $url): bool
    {
        return self::urlKind($url) !== null;
    }

    /** Passt die Zugangsart zur Adresse? Ein Token über ssh wäre wirkungslos. */
    public static function authFitsUrl(string $mode, string $url): bool
    {
        $kind = self::urlKind($url);
        if ($kind === null || !in_array($mode, self::AUTH_MODES, true)) {
            return false;
        }

        return match ($mode) {
            'token' => $kind === 'https',
            'key' => $kind === 'ssh',
            default => true,
        };
    }

    /** Ein Branch-Name, der für Git eindeutig ein Name ist und keine Option. */
    public static function isValidBranch(string $branch): bool
    {
        if ($branch === '' || strlen($branch) > 100) {
            return false;
        }

        if (preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]*$#', $branch) !== 1) {
            return false;
        }

        if (str_contains($branch, '..') || str_contains($branch, '//')) {
            return false;
        }

        if (str_ends_with($branch, '/') || str_ends_with($branch, '.lock') || str_ends_with($branch, '.')) {
            return false;
        }

        return true;
    }

    // --- Verzeichnisse -----------------------------------------------------

    /** Ordner der Webseite: <vhost_root>/<domain> */
    public static function websiteDir(string $domain): string
    {
        $base = rtrim((string) App::config('hosting.vhost_root', '/var/www/vhosts'), '/');

        return $base . '/' . $domain;
    }

    /**
     * Der nackte Klon, im `storage/` des Panels nach der Kennung der Webseite.
     *
     * Bis 0.24 lag er bei nicht isolierten Webseiten neben dem Dokumentenverzeichnis.
     * Dort konnte ihn der Code der Webseite austauschen, und Git liest aus dem Klon
     * Einstellungen, die Programme starten — als Benutzer der Oberfläche.
     */
    public function repoDir(array $website): string
    {
        return self::cloneRoot() . '/' . (int) $website['id'] . '/repo.git';
    }

    /** Ablage aller Klone. */
    public static function cloneRoot(): string
    {
        return App::root() . '/storage/git-clones';
    }

    /**
     * Fehlt der Klon, obwohl schon einmal geholt wurde? So ist es nach dem Umzug der Klone
     * ins `storage/`: Der alte wird nicht übernommen, sondern neu geholt (bin/git-worker.php).
     */
    public function needsReclone(array $repository, array $website): bool
    {
        return (string) ($repository['cloned_at'] ?? '') !== '' && !$this->isCloned($website);
    }

    /** Den früheren Klon neben dem Dokumentenverzeichnis entfernen. Gelesen wird er nie wieder. */
    public function removeOldClone(array $website): void
    {
        $sub = trim((string) App::config('git.clone_dir', 'git'), '/');
        $ordner = self::websiteDir((string) $website['domain']) . '/' . $sub;
        if ($sub === '' || str_contains($sub, '/') || !is_dir($ordner . '/repo.git')) {
            return;
        }
        try {
            $wurzel = SafeFiles::root(dirname($ordner));
            SafeFiles::enter($wurzel, $sub, static fn (): bool => SafeFiles::delete('repo.git', $wurzel));
            SafeFiles::at($wurzel, $wurzel, static fn (): bool => @rmdir('./' . $sub));
        } catch (RuntimeException $fehler) {
            error_log('Sernuvio: alter Git-Klon nicht entfernt: ' . $fehler->getMessage());
        }
    }

    /**
     * Wo ein eigenes Ziel liegen darf, für Prüfung und Hinweis. Isoliert ist
     * das das Dokumentenverzeichnis (das Jail der Webseite), sonst der Ordner
     * der Webseite unter dem vHost-Stamm.
     */
    public function targetBase(array $website): string
    {
        return SiteIsolation::enabled($website)
            ? rtrim((string) $website['document_root'], '/')
            : self::websiteDir((string) $website['domain']);
    }

    public function isCloned(array $website): bool
    {
        return is_dir($this->repoDir($website) . '/objects');
    }

    /** Wohin veröffentlicht wird. Leeres Ziel heißt: Dokumentenverzeichnis. */
    public function targetPath(array $repository, array $website): string
    {
        $target = trim((string) ($repository['target_path'] ?? ''));

        return $target !== '' ? $target : (string) $website['document_root'];
    }

    /**
     * Erlaubt ist das Dokumentenverzeichnis der Webseite und alles im Ordner
     * der Webseite. Das Dokumentenverzeichnis zählt auch dann, wenn es woanders
     * liegt: bei Bestandsseiten ist das üblich, und der Dateimanager schreibt
     * ohnehin schon dorthin. Der Klon selbst ist nie ein Ziel, sonst stünde
     * .git im Netz. Geprüft wird der Pfad als Zeichenkette, bevor etwas
     * angelegt wird.
     */
    public function isAllowedTarget(string $path, array $website): bool
    {
        if (!Hosting::isValidPath($path)) {
            return false;
        }

        $path = rtrim($path, '/');
        $clone = rtrim(dirname($this->repoDir($website)), '/');

        if ($path === $clone || str_starts_with($path, $clone . '/')) {
            return false;
        }

        $documentRoot = rtrim((string) ($website['document_root'] ?? ''), '/');
        if ($documentRoot !== '' && $path === $documentRoot) {
            return true;
        }

        // Isoliert: nur innerhalb des eigenen Dokumentenverzeichnisses. Dort
        // legt das Panel Dateien mit Gruppe und Standard-ACL der Webseite an
        // (setgid, `default:` aus sernuvio-site-isolation), sie gehören also
        // zur Webseite, auch wenn der Panel-Benutzer sie schreibt.
        $dir = rtrim($this->targetBase($website), '/');
        if (SiteIsolation::enabled($website)) {
            return $dir !== '' && str_starts_with($path, $dir . '/') && !str_contains($path, '/../');
        }

        return $path === $dir || str_starts_with($path, $dir . '/');
    }

    private function runDir(): string
    {
        $dir = rtrim((string) App::config('git.run_dir', ''), '/');
        if ($dir === '') {
            throw new RuntimeException(t('msg.kein_arbeitsverzeichnis_konfiguriert_git_r'));
        }

        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException(t('msg.arbeitsverzeichnis_konnte_nicht_angelegt_w', ['v1' => $dir]));
        }

        return $dir;
    }

    private function binary(): string
    {
        $binary = trim((string) App::config('git.binary', 'git'));

        return $binary === '' ? 'git' : $binary;
    }

    /** Liegt git überhaupt vor? Sonst hilft die Oberfläche beim Einrichten. */
    public function version(): ?string
    {
        $result = $this->exec([$this->binary(), '--version'], [], null, 10);
        if ($result['code'] !== 0) {
            return null;
        }

        return trim($result['output']) !== '' ? trim($result['output']) : null;
    }

    // --- Deploy-Key --------------------------------------------------------

    /**
     * Erzeugt ein Schlüsselpaar für den Lesezugriff auf ein privates Repository.
     * Der öffentliche Teil wird beim Anbieter als Deploy-Key eingetragen, der
     * private bleibt hier und wird verschlüsselt gespeichert.
     *
     * @return array{private: string, public: string}
     */
    public function generateKeyPair(string $comment): array
    {
        $comment = preg_replace('/[^A-Za-z0-9@._-]/', '', 'sernuvio-' . $comment) ?? 'sernuvio';
        $file = $this->runDir() . '/keygen-' . bin2hex(random_bytes(6));

        // ssh-keygen legt zwei Dateien an und will beide selbst anlegen
        @unlink($file);
        @unlink($file . '.pub');

        $result = $this->exec([
            'ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', $comment, '-f', $file,
        ], [], null, 30);

        try {
            if ($result['code'] !== 0 || !is_file($file) || !is_file($file . '.pub')) {
                throw new RuntimeException(
                    t('msg.schluessel_konnte_nicht_erzeugt_werden_ist', ['v1' => trim($result['output'])])
                );
            }

            $private = (string) file_get_contents($file);
            $public = trim((string) file_get_contents($file . '.pub'));

            if ($private === '' || $public === '') {
                throw new RuntimeException(t('msg.schluessel_konnte_nicht_gelesen_werden'));
            }

            return ['private' => $private, 'public' => $public];
        } finally {
            $this->shred($file);
            @unlink($file . '.pub');
        }
    }

    // --- Git-Aufrufe -------------------------------------------------------

    /**
     * Grundgerüst jedes Aufrufs. Die Optionen schließen aus, dass ein
     * Repository von außen bestimmt, was hier ausgeführt wird:
     *   - nur https und ssh als Transport, insbesondere kein file:// und kein ext::
     *   - keine Hooks aus dem Repository
     *   - kein Credential-Helper, der nach Passwörtern sucht
     *
     * @return list<string>
     */
    private function base(): array
    {
        return [
            $this->binary(),
            '-c', 'protocol.allow=never',
            '-c', 'protocol.https.allow=always',
            '-c', 'protocol.ssh.allow=always',
            '-c', 'protocol.file.allow=never',
            '-c', 'credential.helper=',
            '-c', 'core.hooksPath=/dev/null',
            '-c', 'core.fsmonitor=false',
            '-c', 'advice.detachedHead=false',
        ];
    }

    /**
     * Führt ein Programm aus, ohne Shell. Die Argumente gehen als Liste an
     * proc_open; dadurch kann kein Argument zu einem zweiten Befehl werden.
     *
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{code: int, output: string}
     */
    private function exec(array $args, array $env = [], ?string $cwd = null, int $timeout = 60): array
    {
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];

        $environment = array_merge([
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'LC_ALL' => 'C',
            'HOME' => $this->runDir(),
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_ADVICE' => '0',
        ], $env);

        $process = @proc_open($args, $descriptors, $pipes, $cwd, $environment);
        if (!is_resource($process)) {
            return ['code' => -1, 'output' => t('msg.programm_konnte_nicht_gestartet_werden', ['v1' => ($args[0] ?? '')])];
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $deadline = microtime(true) + max(5, $timeout);
        $killed = false;

        while (true) {
            $read = array_filter([$pipes[1], $pipes[2]], static fn ($p) => is_resource($p) && !feof($p));
            if ($read !== []) {
                $write = $except = null;
                if (stream_select($read, $write, $except, 1) > 0) {
                    foreach ($read as $pipe) {
                        $chunk = fread($pipe, 65536);
                        if (is_string($chunk)) {
                            $output .= $chunk;
                        }
                    }
                }
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }

            if (microtime(true) > $deadline) {
                $killed = true;
                proc_terminate($process, 9);
                break;
            }

            // Ausgabe im Zaum halten: ein Repository soll nicht den Speicher füllen
            if (strlen($output) > 256 * 1024) {
                $output = substr($output, 0, 256 * 1024) . "\n[…]";
            }
        }

        foreach ([$pipes[1], $pipes[2]] as $pipe) {
            if (is_resource($pipe)) {
                $rest = stream_get_contents($pipe);
                if (is_string($rest)) {
                    $output .= $rest;
                }
                fclose($pipe);
            }
        }

        // Bis PHP 8.2 kennt proc_close() den Rückgabewert nicht mehr, wenn proc_get_status() ihn schon geholt hat
        $code = proc_close($process);
        $code = $code === -1 ? $status['exitcode'] : $code;

        if ($killed) {
            return [
                'code' => 124,
                'output' => t('msg.abgebrochen_laenger_als_sekunden', ['v1' => rtrim($output), 'v2' => $timeout]),
            ];
        }

        return ['code' => $code, 'output' => $output];
    }

    /**
     * Baut die Zugangsdaten auf, ruft die Funktion und räumt danach auf.
     *
     * Der Token wandert nie in die Adresse und nie in die Befehlszeile: Git
     * fragt über GIT_ASKPASS nach, und das kleine Skript antwortet aus einer
     * Umgebungsvariable. Der private Schlüssel liegt für die Dauer des Aufrufs
     * als Datei mit 0600 im Arbeitsverzeichnis von Sernuvio.
     *
     * @param array<string, mixed> $repository
     * @param callable(array<string, string>): array{code: int, output: string} $call
     * @return array{code: int, output: string}
     */
    private function withCredentials(array $repository, callable $call): array
    {
        $mode = (string) ($repository['auth_mode'] ?? 'none');
        $env = [];
        $cleanup = [];

        try {
            if ($mode === 'token') {
                $secret = (string) ($repository['secret_encrypted'] ?? '');
                if ($secret === '') {
                    throw new RuntimeException(t('msg.fuer_diesen_zugang_ist_kein_token_gespeich'));
                }

                $askpass = $this->runDir() . '/askpass-' . bin2hex(random_bytes(6)) . '.sh';
                $script = "#!/bin/sh\n"
                    . "case \"\$1\" in\n"
                    . "  *[Uu]sername*) printf '%s' \"\$SERNUVIO_GIT_USER\" ;;\n"
                    . "  *) printf '%s' \"\$SERNUVIO_GIT_TOKEN\" ;;\n"
                    . "esac\n";

                if (file_put_contents($askpass, $script, LOCK_EX) === false) {
                    throw new RuntimeException(t('msg.askpass_skript_konnte_nicht_angelegt_werde'));
                }

                chmod($askpass, 0700);
                $cleanup[] = $askpass;

                $username = (string) ($repository['username'] ?? '');

                $env['GIT_ASKPASS'] = $askpass;
                $env['SERNUVIO_GIT_USER'] = $username !== '' ? $username : 'x-access-token';
                $env['SERNUVIO_GIT_TOKEN'] = Crypto::decrypt($secret);
            }

            if ($mode === 'key') {
                $secret = (string) ($repository['secret_encrypted'] ?? '');
                if ($secret === '') {
                    throw new RuntimeException(t('msg.fuer_diesen_zugang_ist_kein_schluessel_ges'));
                }

                $keyFile = $this->runDir() . '/key-' . bin2hex(random_bytes(6));
                $key = Crypto::decrypt($secret);
                if (!str_ends_with($key, "\n")) {
                    $key .= "\n";
                }

                // Erst anlegen, dann füllen: die Datei darf nie kurz lesbar sein
                $handle = fopen($keyFile, 'wb');
                if ($handle === false) {
                    throw new RuntimeException(t('msg.schluesseldatei_konnte_nicht_angelegt_werd'));
                }

                chmod($keyFile, 0600);
                fwrite($handle, $key);
                fclose($handle);
                $cleanup[] = $keyFile;

                $known = $this->runDir() . '/known_hosts';
                if (!is_file($known)) {
                    touch($known);
                    chmod($known, 0600);
                }

                // accept-new: beim ersten Verbinden wird der Serverschlüssel
                // gemerkt, ändert er sich später, bricht die Verbindung ab.
                $env['GIT_SSH_COMMAND'] = 'ssh -i ' . escapeshellarg($keyFile)
                    . ' -o IdentitiesOnly=yes'
                    . ' -o IdentityAgent=none'
                    . ' -o StrictHostKeyChecking=accept-new'
                    . ' -o UserKnownHostsFile=' . escapeshellarg($known)
                    . ' -o BatchMode=yes'
                    . ' -o ConnectTimeout=15';
            }

            return $call($env);
        } finally {
            foreach ($cleanup as $file) {
                $this->shred($file);
            }
        }
    }

    /** Überschreibt eine Datei, bevor sie gelöscht wird. */
    private function shred(string $file): void
    {
        if (!is_file($file)) {
            return;
        }

        $size = (int) filesize($file);
        if ($size > 0) {
            $handle = @fopen($file, 'wb');
            if ($handle !== false) {
                fwrite($handle, str_repeat("\0", $size));
                fflush($handle);
                fclose($handle);
            }
        }

        @unlink($file);
    }

    // --- Vorgänge ----------------------------------------------------------

    /**
     * Prüft Erreichbarkeit und Zugang, ohne etwas anzulegen. Läuft im Dialog,
     * deshalb mit kurzer Frist.
     *
     * @param array<string, mixed> $repository
     * @return array{ok: bool, output: string, branches: list<string>}
     */
    public function probe(array $repository): array
    {
        $url = (string) $repository['url'];
        if (!self::isValidUrl($url)) {
            return ['ok' => false, 'output' => t('msg.ungueltige_adresse'), 'branches' => []];
        }

        $timeout = max(5, (int) App::config('git.probe_timeout', 25));

        $result = $this->withCredentials(
            $repository,
            fn (array $env): array => $this->exec(
                array_merge($this->base(), ['ls-remote', '--heads', '--', $url]),
                $env,
                null,
                $timeout
            )
        );

        $branches = [];
        if ($result['code'] === 0) {
            foreach (explode("\n", $result['output']) as $line) {
                if (preg_match('#^[0-9a-f]{40,64}\s+refs/heads/(\S+)$#', trim($line), $match) === 1) {
                    $branches[] = $match[1];
                }
            }

            sort($branches, SORT_NATURAL);
        }

        return [
            'ok' => $result['code'] === 0,
            'output' => $this->scrub(trim($result['output'])),
            'branches' => $branches,
        ];
    }

    /**
     * Holt das Repository erstmalig. Nackter Klon: dadurch liegt kein .git im
     * Dokumentenverzeichnis, und das Veröffentlichen bleibt ein eigener Schritt.
     *
     * @param array<string, mixed> $repository
     * @param array<string, mixed> $website
     * @return array{code: int, output: string}
     */
    public function cloneRepository(array $repository, array $website): array
    {
        $url = (string) $repository['url'];
        $branch = (string) $repository['branch'];

        if (!self::isValidUrl($url) || !self::isValidBranch($branch)) {
            return ['code' => 1, 'output' => t('msg.adresse_oder_branch_ungueltig')];
        }

        $target = $this->repoDir($website);
        if (is_dir($target . '/objects')) {
            return ['code' => 0, 'output' => t('msg.der_klon_liegt_bereits_vor')];
        }

        $parent = dirname($target);
        if (!is_dir($parent) && !mkdir($parent, 0750, true) && !is_dir($parent)) {
            return ['code' => 1, 'output' => t('msg.verzeichnis_konnte_nicht_angelegt_werden', ['v1' => $parent])];
        }

        // Ein halb angelegter Ordner aus einem früheren Fehlversuch stört
        if (is_dir($target)) {
            $this->removeTree($target);
        }

        $timeout = max(30, (int) App::config('git.job_timeout', 600));

        $result = $this->withCredentials(
            $repository,
            fn (array $env): array => $this->exec(
                array_merge($this->base(), [
                    'clone', '--bare', '--branch', $branch, '--', $url, $target,
                ]),
                $env,
                $parent,
                $timeout
            )
        );

        if ($result['code'] !== 0) {
            // Nichts Halbfertiges stehen lassen
            if (is_dir($target)) {
                $this->removeTree($target);
            }
        }

        $result['output'] = $this->scrub($result['output']);

        return $result;
    }

    /**
     * Holt neue Commits. Der nackte Klon hat keine Refspec, deshalb steht sie
     * hier: alle Branches spiegeln, verschwundene entfernen.
     *
     * @return array{code: int, output: string}
     */
    public function fetchRepository(array $repository, array $website): array
    {
        $dir = $this->repoDir($website);
        if (!is_dir($dir . '/objects')) {
            return ['code' => 1, 'output' => 'Es gibt noch keinen Klon. Bitte zuerst holen.'];
        }

        $url = (string) $repository['url'];
        if (!self::isValidUrl($url)) {
            return ['code' => 1, 'output' => t('msg.ungueltige_adresse')];
        }

        $timeout = max(30, (int) App::config('git.job_timeout', 600));

        $result = $this->withCredentials(
            $repository,
            fn (array $env): array => $this->exec(
                array_merge($this->base(), [
                    '--git-dir=' . $dir,
                    'fetch', '--prune', '--quiet', '--',
                    $url, '+refs/heads/*:refs/heads/*',
                ]),
                $env,
                null,
                $timeout
            )
        );

        $result['output'] = $this->scrub($result['output']);

        return $result;
    }

    /**
     * Veröffentlicht einen Branch im Zielverzeichnis.
     *
     * Geschrieben wird mit "checkout --work-tree": es landen nur die Dateien
     * dort, kein .git. Dateien, die im Repository gelöscht wurden, werden auch
     * im Ziel entfernt; alles andere bleibt unangetastet. Hochgeladene Daten
     * und Konfigurationsdateien, die nicht im Repository stehen, überlebt das.
     *
     * @return array{code: int, output: string, commit: string}
     */
    public function deploy(array $repository, array $website): array
    {
        $dir = $this->repoDir($website);
        if (!is_dir($dir . '/objects')) {
            return ['code' => 1, 'output' => 'Es gibt noch keinen Klon. Bitte zuerst holen.', 'commit' => ''];
        }

        $branch = (string) $repository['branch'];
        if (!self::isValidBranch($branch)) {
            return ['code' => 1, 'output' => t('msg.ungueltiger_branch'), 'commit' => ''];
        }

        $target = $this->targetPath($repository, $website);
        if (!$this->isAllowedTarget($target, $website)) {
            return [
                'code' => 1,
                'output' => t('msg.das_zielverzeichnis_liegt_ausserhalb_des_o', ['v1' => $target]),
                'commit' => '',
            ];
        }

        $commit = $this->resolve($dir, 'refs/heads/' . $branch);
        if ($commit === null) {
            return [
                'code' => 1,
                'output' => t('msg.den_branch_gibt_es_im_klon_nicht_bitte_neu', ['v1' => $branch]),
                'commit' => '',
            ];
        }

        // Das Ziel betreten statt es zu benennen: Ein Repository darf Verknüpfungen enthalten, und über eine
        // davon als Zielordner schrieb Git sonst außerhalb der Webseite, mit den Rechten der Oberfläche.
        $docroot = rtrim((string) $website['document_root'], '/');
        $basis = $target === $docroot || str_starts_with($target, $docroot . '/') ? $docroot : $this->targetBase($website);
        $log = '';
        $gesperrt = [];
        try {
            if (!is_dir($basis)) {
                @mkdir($basis, 0755, true);
            }
            $wurzel = SafeFiles::root($basis);
            [$result, $geteilt] = SafeFiles::enter($wurzel, substr($target, strlen($basis)),
                function (string $hier) use ($repository, $dir, $commit, $wurzel, &$log, &$gesperrt): array {
                    // Erst entfernen, was im Repository gelöscht wurde, dann schreiben.
                    $previous = (string) ($repository['last_commit'] ?? '');
                    if ($previous !== '' && $previous !== $commit && $this->hasCommit($dir, $previous)) {
                        $count = $this->removeFromTarget($hier, $this->removedPaths($dir, $previous, $commit));
                        $log = $count > 0 ? t('msg.im_repository_geloeschte_datei_en_im_ziel', ['v1' => $count]) : '';
                    }
                    // Ordner, die die Webseite für sich gesperrt hat (etwa storage mit 0700): Hat sich dort seit dem letzten
                    // Mal nichts geändert, gibt es nichts zu schreiben. Sonst gälte jede Veröffentlichung als gescheitert.
                    $gesperrt = $this->lockedFolders($dir, $commit);
                    $auslassen = $previous === '' || !$this->hasCommit($dir, $previous) ? []
                        : array_values(array_filter($gesperrt, fn (string $o): bool => $this->unchanged($dir, $previous, $commit, $o)));
                    $gesperrt = array_values(array_diff($gesperrt, $auslassen));
                    if ($auslassen !== []) {
                        $log .= ($log === '' ? '' : "\n") . t('msg.git_ordner_ausgelassen', ['v1' => implode(', ', $auslassen)]) . "\n";
                    }
                    // Ohne eigenes Arbeitsverzeichnis erbt Git das gerade geprüfte
                    $result = $this->exec(
                        array_merge($this->base(), ['--git-dir=' . $dir, '--work-tree=.', 'checkout', '--force', $commit, '--', '.'],
                            array_map(static fn (string $o): string => ':(exclude,literal)' . $o, $auslassen)),
                        [],
                        null,
                        max(30, (int) App::config('git.job_timeout', 600))
                    );

                    // Git schreibt die Dateien mit den Rechten aus dem Repository und
                    // als der Benutzer der Anwendung. Damit der Webserver sie danach
                    // ausliefern und ändern kann, bekommen sie die gemeinsame Gruppe.
                    return [$result, $result['code'] !== 0 || Hosting::shareTree($hier)];
                }, true);
        } catch (RuntimeException $fehler) {
            return ['code' => 1, 'output' => $fehler->getMessage(), 'commit' => ''];
        }

        $output = $log . $this->scrub($result['output']);
        if ($result['code'] !== 0 && $gesperrt !== []) {
            $output = rtrim($output) . "\n" . t('msg.git_ordner_gesperrt', ['v1' => implode(', ', $gesperrt)]);
        }

        if ($result['code'] === 0) {
            if (!$geteilt) {
                $output = t('msg.hinweis_nicht_alle_dateien_liessen_sich_d', ['v1' => rtrim($output)]);
            }

            $output = rtrim($output) === ''
                ? t('msg.veroeffentlicht_nach', ['v1' => substr($commit, 0, 8), 'v2' => $target])
                : t('msg.veroeffentlicht_nach_2', ['v1' => rtrim($output), 'v2' => substr($commit, 0, 8), 'v3' => $target]);
        }

        return ['code' => $result['code'], 'output' => $output, 'commit' => $result['code'] === 0 ? $commit : ''];
    }

    /**
     * Schritt nach dem Veröffentlichen: composer install einreihen. Nur wenn das Ziel das
     * Dokumentenverzeichnis ist und dort eine composer.json liegt. Der Lauf ist ein eigener
     * Composer-Auftrag; hier kommt nur eine Zeile für das Protokoll zurück.
     */
    public function afterDeployComposer(array $repository, array $website): string
    {
        $ziel = realpath($this->targetPath($repository, $website));
        $wurzel = realpath((string) ($website['document_root'] ?? ''));

        if ($ziel === false || $wurzel === false || $ziel !== $wurzel) {
            return t('msg.composer_uebersprungen_das_ziel_ist_nicht');
        }

        if (!is_file($ziel . '/composer.json')) {
            return t('msg.composer_uebersprungen_im_ziel_liegt_keine');
        }

        try {
            $frisch = (new \Sernuvio\Repositories\WebsiteRepository())->find((int) ($website['id'] ?? 0)) ?? $website;
            ComposerManager::queue($frisch, 'install');

            return 'Composer install eingereiht.';
        } catch (RuntimeException $fehler) {
            return t('msg.composer_install_nicht_eingereiht', ['v1' => $fehler->getMessage()]);
        }
    }

    /**
     * Ordner des Repositorys, in die das Panel im gerade betretenen Ziel nicht schreiben darf, jeweils der oberste.
     *
     * @return list<string>
     */
    private function lockedFolders(string $gitDir, string $commit): array
    {
        $result = $this->exec(array_merge($this->base(), ['--git-dir=' . $gitDir, 'ls-tree', '-r', '-d', '-z', '--name-only', $commit]), [], null, 60);
        $aus = [];
        foreach ($result['code'] === 0 ? explode("\0", $result['output']) : [] as $ordner) {
            foreach ($aus as $oben) {
                if (str_starts_with($ordner, $oben . '/')) {
                    continue 2;
                }
            }
            if ($ordner !== '' && !is_link('./' . $ordner) && is_dir('./' . $ordner) && !(is_executable('./' . $ordner) && is_writable('./' . $ordner))) {
                $aus[] = $ordner;
            }
        }

        return $aus;
    }

    private function unchanged(string $gitDir, string $from, string $to, string $folder): bool
    {
        return $this->exec(array_merge($this->base(), ['--git-dir=' . $gitDir, 'diff', '--quiet', $from, $to, '--', ':(literal)' . $folder]), [], null, 60)['code'] === 0;
    }

    /** Auflösen eines Refs in einen Commit. */
    private function resolve(string $gitDir, string $ref): ?string
    {
        $result = $this->exec(
            array_merge($this->base(), ['--git-dir=' . $gitDir, 'rev-parse', '--verify', '--quiet', $ref . '^{commit}']),
            [],
            null,
            20
        );

        $commit = trim($result['output']);

        return $result['code'] === 0 && preg_match('#^[0-9a-f]{40,64}$#', $commit) === 1 ? $commit : null;
    }

    private function hasCommit(string $gitDir, string $commit): bool
    {
        if (preg_match('#^[0-9a-f]{40,64}$#', $commit) !== 1) {
            return false;
        }

        return $this->resolve($gitDir, $commit) !== null;
    }

    /**
     * Welche Dateien sind zwischen zwei Commits gelöscht worden?
     * Umbenennungen werden nicht zusammengefasst, damit der alte Pfad als
     * Löschung auftaucht und im Ziel verschwindet.
     *
     * @return list<string>
     */
    private function removedPaths(string $gitDir, string $from, string $to): array
    {
        $result = $this->exec(
            array_merge($this->base(), [
                '--git-dir=' . $gitDir,
                'diff', '--no-renames', '--diff-filter=D', '--name-only', '-z', $from, $to,
            ]),
            [],
            null,
            60
        );

        if ($result['code'] !== 0) {
            return [];
        }

        $paths = [];
        foreach (explode("\0", $result['output']) as $path) {
            $path = trim($path);
            if ($path !== '') {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * Entfernt genau die übergebenen Pfade im Ziel. Jeder Pfad wird vorher
     * geprüft: relativ, ohne "..", und nach dem Auflösen noch innerhalb des
     * Ziels. Symbolische Verweise werden gelöscht, nicht verfolgt.
     *
     * @param list<string> $paths
     */
    private function removeFromTarget(string $target, array $paths): int
    {
        $root = realpath($target);
        if ($root === false) {
            return 0;
        }

        $root = rtrim($root, '/');
        $count = 0;

        foreach ($paths as $path) {
            if ($path === '' || str_starts_with($path, '/') || str_contains($path, "\0")) {
                continue;
            }

            if (preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
                continue;
            }

            try {
                $weg = SafeFiles::enter($root, dirname($path), static function () use ($path): bool {
                    $stat = @lstat('./' . basename($path));

                    return $stat !== false && ($stat['mode'] & 0170000) !== 0040000 && @unlink('./' . basename($path));
                });
            } catch (RuntimeException) {
                continue; // der Ordner fehlt schon oder führt hinaus
            }
            if ($weg) {
                $count++;
                $this->removeEmptyParents($root, dirname($path));
            }
        }

        return $count;
    }

    /** Räumt Verzeichnisse auf, die durch das Löschen leer geworden sind. */
    private function removeEmptyParents(string $root, string $relative): void
    {
        $relative = trim($relative, '/');

        while ($relative !== '' && $relative !== '.') {
            $dir = $root . '/' . $relative;
            if (!is_dir($dir) || is_link($dir)) {
                return;
            }

            $entries = @scandir($dir);
            if ($entries === false || array_diff($entries, ['.', '..']) !== []) {
                return;
            }

            if (!@rmdir($dir)) {
                return;
            }

            $relative = trim(dirname($relative), '/');
            if ($relative === '.') {
                return;
            }
        }
    }

    /**
     * Der Verlauf eines Branches, neueste zuerst.
     *
     * @return list<array{commit: string, short: string, author: string, date: string, subject: string}>
     */
    public function log(array $repository, array $website, ?int $limit = null): array
    {
        $dir = $this->repoDir($website);
        $branch = (string) $repository['branch'];

        if (!is_dir($dir . '/objects') || !self::isValidBranch($branch)) {
            return [];
        }

        $limit = $limit ?? (int) App::config('git.log_limit', 15);
        $limit = max(1, min(100, $limit));

        // Trennzeichen, die in einer Commit-Nachricht nicht vorkommen können
        $result = $this->exec(
            array_merge($this->base(), [
                '--git-dir=' . $dir,
                'log', '--max-count=' . $limit, '--no-color',
                '--pretty=format:%H%x1f%an%x1f%aI%x1f%s%x1e',
                'refs/heads/' . $branch,
            ]),
            [],
            null,
            30
        );

        if ($result['code'] !== 0) {
            return [];
        }

        $commits = [];
        foreach (explode("\x1e", $result['output']) as $record) {
            $record = trim($record, "\n\r");
            if ($record === '') {
                continue;
            }

            $parts = explode("\x1f", $record);
            if (count($parts) < 4) {
                continue;
            }

            $commits[] = [
                'commit' => $parts[0],
                'short' => substr($parts[0], 0, 8),
                'author' => $parts[1],
                'date' => $parts[2],
                'subject' => $parts[3],
            ];
        }

        return $commits;
    }

    /**
     * Wie viele Commits liegen zwischen dem veröffentlichten Stand und der
     * Spitze des Branches? null heißt: lässt sich nicht sagen.
     */
    public function behind(array $repository, array $website): ?int
    {
        $dir = $this->repoDir($website);
        $branch = (string) $repository['branch'];
        $previous = (string) ($repository['last_commit'] ?? '');

        if (!is_dir($dir . '/objects') || !self::isValidBranch($branch) || $previous === '') {
            return null;
        }

        if (!$this->hasCommit($dir, $previous)) {
            return null;
        }

        $head = $this->resolve($dir, 'refs/heads/' . $branch);
        if ($head === null) {
            return null;
        }

        if ($head === $previous) {
            return 0;
        }

        $result = $this->exec(
            array_merge($this->base(), [
                '--git-dir=' . $dir, 'rev-list', '--count', $previous . '..' . $head,
            ]),
            [],
            null,
            30
        );

        $count = trim($result['output']);

        return $result['code'] === 0 && preg_match('#^[0-9]+$#', $count) === 1 ? (int) $count : null;
    }

    /** Die Branches, die im Klon liegen. @return list<string> */
    public function localBranches(array $website): array
    {
        $dir = $this->repoDir($website);
        if (!is_dir($dir . '/objects')) {
            return [];
        }

        $result = $this->exec(
            array_merge($this->base(), [
                '--git-dir=' . $dir, 'for-each-ref', '--format=%(refname:short)', 'refs/heads/',
            ]),
            [],
            null,
            20
        );

        if ($result['code'] !== 0) {
            return [];
        }

        $branches = [];
        foreach (explode("\n", $result['output']) as $line) {
            $line = trim($line);
            if ($line !== '' && self::isValidBranch($line)) {
                $branches[] = $line;
            }
        }

        sort($branches, SORT_NATURAL);

        return $branches;
    }

    /** Entfernt den Klon. Das Veröffentlichte im Dokumentenverzeichnis bleibt. */
    public function removeClone(array $website): bool
    {
        $dir = $this->repoDir($website);
        if (!is_dir($dir)) {
            return true;
        }

        // Sicherheitsnetz: nur in der Ablage der Klone löschen
        $root = realpath(self::cloneRoot());
        $real = realpath($dir);

        if ($root === false || $real === false || !str_starts_with($real, rtrim($root, '/') . '/')) {
            return false;
        }

        $this->removeTree($real);

        // Den leeren Elternordner mitnehmen, wenn nichts mehr darin liegt
        $parent = dirname($real);
        $entries = @scandir($parent);
        if ($entries !== false && array_diff($entries, ['.', '..']) === []) {
            @rmdir($parent);
        }

        return !is_dir($real);
    }

    /** Löscht einen Baum, ohne symbolischen Verweisen zu folgen. */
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
            if ($entry === '.' || $entry === '..' || !is_string($entry)) {
                continue;
            }

            $this->removeTree($path . '/' . $entry);
        }

        @rmdir($path);
    }

    /**
     * Nimmt aus Ausgaben heraus, was nach Zugangsdaten aussieht. Git schreibt
     * eine Adresse im Fehlerfall gern vollständig in die Meldung.
     */
    private function scrub(string $text): string
    {
        $text = (string) preg_replace('#(https?://)[^/@\s]*@#i', '$1', $text);
        $text = (string) preg_replace('#(ghp|gho|ghu|ghs|ghr|github_pat)_[A-Za-z0-9_]{10,}#', '***', $text);
        $text = (string) preg_replace('#glpat-[A-Za-z0-9_-]{10,}#', '***', $text);

        return mb_substr($text, -8000);
    }

    // --- Aufträge ----------------------------------------------------------

    public function jobsDir(): string
    {
        $dir = rtrim((string) App::config('git.jobs_dir', ''), '/');
        if ($dir === '') {
            throw new RuntimeException(t('msg.kein_auftragsordner_konfiguriert_git_jobs'));
        }

        return $dir;
    }

    /**
     * Legt einen Auftrag ab. Darin steht nur, was zu tun ist und für welches
     * Repository: keine Adresse, kein Branch, kein Pfad und erst recht kein
     * Zugangsdatum. Der Arbeiter liest alles selbst aus der Datenbank.
     */
    public function createJob(string $action, int $repositoryId): string
    {
        if (!in_array($action, self::ACTIONS, true)) {
            throw new RuntimeException(t('msg.unbekannte_aktion', ['v1' => $action]));
        }

        if ($repositoryId <= 0) {
            throw new RuntimeException(t('msg.ungueltiges_repository'));
        }

        return $this->writeJob(['action' => $action, 'repository_id' => $repositoryId]);
    }

    /** Stößt den Arbeiter an. Er läuft im Hintergrund weiter. */
    public function startWorker(): void
    {
        $command = trim((string) App::config('git.worker_command', ''));
        if ($command === '') {
            throw new RuntimeException(t('msg.kein_arbeiter_konfiguriert_git_worker_comm'));
        }

        $handle = popen($command . ' > /dev/null 2>&1 &', 'r');
        if ($handle !== false) {
            pclose($handle);
        }
    }

    /**
     * Aufträge eines Repositorys, neueste zuerst.
     * @return list<array<string, mixed>>
     */
    public function jobs(int $repositoryId, int $limit = 5): array
    {
        return $this->jobList(
            static fn (array $job): bool => (int) ($job['repository_id'] ?? 0) === $repositoryId,
            $limit
        );
    }

    public function hasUnfinishedJob(int $repositoryId): bool
    {
        return $this->jobUnfinished(
            static fn (array $job): bool => (int) ($job['repository_id'] ?? 0) === $repositoryId
        );
    }

    protected function staleAfter(): int
    {
        return self::STALE_AFTER_SECONDS;
    }

    // --- Seite des Arbeiters ----------------------------------------------

    /**
     * Offene Aufträge, älteste zuerst. Nur der Arbeiter ruft das auf.
     * @return list<array<string, mixed>>
     */
    public function pendingJobs(): array
    {
        $directory = $this->jobsDir();
        if (!is_dir($directory)) {
            return [];
        }

        $files = glob($directory . '/*.json') ?: [];
        sort($files, SORT_STRING);

        $jobs = [];
        foreach ($files as $file) {
            $id = basename($file, '.json');
            if ($this->jobStatus($directory, $id) !== self::JOB_PENDING) {
                continue;
            }

            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data)) {
                continue;
            }

            $action = (string) ($data['action'] ?? '');
            $repositoryId = (int) ($data['repository_id'] ?? 0);

            // Ein Auftrag, der nicht in die Positivliste passt, wird übergangen
            if (!in_array($action, self::ACTIONS, true) || $repositoryId <= 0) {
                continue;
            }

            $jobs[] = ['id' => $id, 'action' => $action, 'repository_id' => $repositoryId];
        }

        return $jobs;
    }

    /** Belegt einen Auftrag. false heißt: ein anderer Lauf war schneller. */
    public function claim(string $id): bool
    {
        if (preg_match('#^[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$#', $id) !== 1) {
            return false;
        }

        $marker = $this->jobsDir() . '/' . $id . '.' . self::JOB_RUNNING;
        $handle = @fopen($marker, 'x');
        if ($handle === false) {
            return false;
        }

        fclose($handle);

        return true;
    }

    public function appendLog(string $id, string $text): void
    {
        if (preg_match('#^[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$#', $id) !== 1) {
            return;
        }

        file_put_contents($this->jobsDir() . '/' . $id . '.log', $text, FILE_APPEND | LOCK_EX);
    }

    public function finish(string $id, bool $ok): void
    {
        if (preg_match('#^[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$#', $id) !== 1) {
            return;
        }

        $directory = $this->jobsDir();
        touch($directory . '/' . $id . '.' . ($ok ? self::JOB_DONE : self::JOB_FAILED));
        @unlink($directory . '/' . $id . '.' . self::JOB_RUNNING);
    }

    /** Räumt Auftragsdateien weg, die älter als einige Tage sind. */
    public function pruneJobs(int $keepDays = 7): void
    {
        $directory = $this->jobsDir();
        if (!is_dir($directory)) {
            return;
        }

        $limit = time() - max(1, $keepDays) * 86400;
        foreach ((array) glob($directory . '/*') as $file) {
            if (is_string($file) && is_file($file) && (int) filemtime($file) < $limit) {
                @unlink($file);
            }
        }
    }
}
