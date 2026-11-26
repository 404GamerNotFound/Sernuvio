<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Composer im Verzeichnis einer Webseite.
 *
 * **Die Mechanik steht in PackageJobs**: einreihen, abkoppeln, Helfer rufen,
 * Protokoll mitschreiben. Hier steht nur, was mit Composer zu tun hat — die
 * Vorgänge, die Form eines Paketnamens, das Lesen von composer.json und
 * composer.lock und das Einrichten von Composer selbst.
 *
 * **Warum der Umweg über einen root-Helfer.** `composer install` führt Code
 * aus, den der Kunde gewählt hat: eine composer.json darf `post-install-cmd`
 * enthalten, und Composer führt es aus. Als Panel-Benutzer wäre das beliebige
 * Codeausführung als genau das Konto, das die root-Helfer aufrufen darf. Also
 * läuft Composer über einen Helfer, der Rechte **abgibt** — an das Konto der
 * Webseite, sonst an den Benutzer des Webservers; siehe
 * deploy/sernuvio-composer.
 */
final class ComposerManager extends PackageJobs
{
    protected const HELPER = '/usr/local/sbin/sernuvio-composer';
    protected const SETTINGS = '/etc/sernuvio/composer.ini';
    protected const REQUEST_VAR = 'SERNUVIO_COMPOSER';
    protected const NAME = 'composer';
    protected const BINARY_KEY = 'composer';
    protected const JOBS = 'composer-jobs';

    /** Länger darf das Einrichten nicht dauern — es hängt an einer Anfrage. */
    private const PROVISION_TIMEOUT = 240;

    /**
     * Was eine Webseite anstoßen darf.
     *
     * Dieselbe Liste wie im Helfer — dort ist sie verbindlich, hier dient sie
     * der Oberfläche. Doppelt gepflegt, weil die Oberfläche nie entscheiden
     * soll, was erlaubt ist.
     *
     * @return list<string>
     */
    public static function actions(): array
    {
        return ['install', 'update', 'require', 'remove', 'dump-autoload', 'show', 'outdated', 'validate'];
    }

    /**
     * Vorgänge, die etwas verändern. Nur sie sperren die Webseite.
     *
     * @return list<string>
     */
    public static function writing(): array
    {
        return ['install', 'update', 'require', 'remove', 'dump-autoload'];
    }

    /**
     * Composer kennt eine Unterscheidung, die pip so nicht hat: Pakete nur
     * für die Entwicklung. Das Feld reist deshalb zusätzlich mit.
     *
     * @param array<string, mixed> $website
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    protected static function payload(array $website, array $job): array
    {
        return ['dev' => ($job['dev'] ?? false) === true];
    }

/**
     * Der Zustand des Projekts: was in composer.json steht und was installiert ist.
     *
     * Gelesen und nicht ausgeführt — `composer show` würde für eine reine
     * Ansicht einen ganzen Composer-Lauf kosten, und das bei jedem Aufruf der
     * Seite.
     *
     * @param array<string, mixed> $website
     * @return array<string, mixed>
     */
    public static function info(array $website): array
    {
        $wurzel = self::root($website);
        $leer = [
            'has_json' => false, 'has_lock' => false, 'name' => '', 'description' => '',
            'require' => [], 'require_dev' => [], 'packages' => [], 'php' => '',
        ];

        if ($wurzel === null) {
            return $leer;
        }

        $json = self::readJson($wurzel . '/composer.json');
        $lock = self::readJson($wurzel . '/composer.lock');

        if ($json === null) {
            return $leer;
        }

        $anforderungen = is_array($json['require'] ?? null) ? $json['require'] : [];

        $pakete = [];
        foreach ((array) ($lock['packages'] ?? []) as $paket) {
            if (!is_array($paket) || !is_string($paket['name'] ?? null)) {
                continue;
            }

            $pakete[] = [
                'name' => (string) $paket['name'],
                'version' => (string) ($paket['version'] ?? ''),
                'description' => mb_substr((string) ($paket['description'] ?? ''), 0, 160),
                // Direkt angefordert oder nur mitgekommen? Der Unterschied
                // entscheidet, ob ein Entfernen sinnvoll ist.
                'direct' => isset($anforderungen[(string) $paket['name']]),
            ];
        }

        usort($pakete, static fn (array $a, array $b): int => [$b['direct'], $a['name']] <=> [$a['direct'], $b['name']]);

        return [
            'has_json' => true,
            'has_lock' => $lock !== null,
            'name' => mb_substr((string) ($json['name'] ?? ''), 0, 120),
            'description' => mb_substr((string) ($json['description'] ?? ''), 0, 200),
            'require' => array_map('strval', array_filter($anforderungen, 'is_string')),
            'require_dev' => array_map('strval', array_filter(
                is_array($json['require-dev'] ?? null) ? $json['require-dev'] : [], 'is_string')),
            'packages' => array_slice($pakete, 0, 300),
            'php' => (string) ($anforderungen['php'] ?? ''),
        ];
    }

/** @return list<int> Webseiten mit einem wartenden Vorgang. */
    public static function pending(): array
    {
        $offen = [];

        foreach (@glob(self::directory() . '/*.json') ?: [] as $datei) {
            $id = (int) basename($datei, '.json');

            if ($id > 0 && (self::read($id)['state'] ?? '') === 'queued') {
                $offen[] = $id;
            }
        }

        return $offen;
    }

    public static function validPackage(string $name): bool
    {
        if ($name === '' || strlen($name) > 160 || str_starts_with($name, '-')) {
            return false;
        }

        return (bool) preg_match(
            '#^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*(:[^\s:/\\\\]{1,40})?$#D',
            $name
        );
    }

/**
     * Composer auf diesem Server einrichten.
     *
     * Läuft an einer Anfrage und nicht im abgekoppelten Arbeiter: der
     * Paketweg braucht Sekunden, der Download auch, und ein Vorgang, der
     * genau einmal im Leben eines Servers stattfindet, verdient keine zweite
     * Auftragsmaschinerie. Die Grenze darüber verhindert, dass eine hängende
     * Paketverwaltung die Oberfläche festhält.
     *
     * @return array{ok: bool, output: string}
     */
    public static function provision(): array
    {
        if (!self::installed()) {
            return ['ok' => false, 'output' => t('composer.not_installed')];
        }

        $prozess = @proc_open(['sudo', '-n', self::HELPER],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $leitungen, null,
            ['SERNUVIO_COMPOSER' => json_encode(['action' => 'provision'], JSON_THROW_ON_ERROR),
                'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin']);

        if (!is_resource($prozess)) {
            return ['ok' => false, 'output' => t('composer.start_failed')];
        }

        stream_set_blocking($leitungen[1], false);
        $ende = time() + self::PROVISION_TIMEOUT;
        $text = '';
        $abgebrochen = false;

        while (true) {
            $teil = fread($leitungen[1], 65536);

            if (is_string($teil) && $teil !== '') {
                $text .= $teil;
            }

            if (!proc_get_status($prozess)['running']) {
                $text .= (string) stream_get_contents($leitungen[1]);
                break;
            }

            if (time() > $ende) {
                proc_terminate($prozess, SIGKILL);
                $abgebrochen = true;
                break;
            }

            usleep(200000);
        }

        @fclose($leitungen[1]);
        $code = proc_close($prozess);

        if ($abgebrochen) {
            return ['ok' => false, 'output' => t('composer.provision_timed_out',
                ['minutes' => intdiv(self::PROVISION_TIMEOUT, 60)]) . "\n" . $text];
        }

        return ['ok' => $code === 0 && self::binary() !== null, 'output' => trim($text)];
    }
}
