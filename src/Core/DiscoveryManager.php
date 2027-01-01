<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Bestehende Webseiten auf dem Server finden.
 *
 * Wer Sernuvio auf einen Server legt, auf dem schon Webseiten laufen, soll
 * sie nicht von Hand nachtragen müssen. Gefragt wird der Webserver selbst —
 * `apachectl -S` beziehungsweise `nginx -T` —, nicht das Dateisystem: nur so
 * steht da, was wirklich ausgeliefert wird, samt eingebundener Dateien und
 * mehrerer vHosts je Datei. Ein Ordner unter /var/www kann eine Leiche sein;
 * ein aktiver vHost ist eine Webseite.
 *
 * Den Abzug holt der privilegierte Helfer: beide Befehle lesen die gesamte
 * Konfiguration, und als Webserver-Benutzer wäre sie unvollständig lesbar —
 * das Ergebnis sähe aber vollständig aus. Das Auswerten übernimmt
 * WebsiteDiscovery, das Übernehmen dieser Verwalter.
 */
final class DiscoveryManager
{
    private readonly WebsiteRepository $websites;

    public function __construct(?WebsiteRepository $websites = null)
    {
        $this->websites = $websites ?? new WebsiteRepository();
    }

    public static function isEnabled(): bool
    {
        return (bool) App::config('discovery.enabled', false);
    }

    /** Ist der Helfer eingerichtet? Ohne ihn lässt sich nichts erkennen. */
    public function helperInstalled(): bool
    {
        $pfad = (string) App::config('discovery.helper', '');

        return $pfad !== '' && is_file($pfad);
    }

    /**
     * Den Abzug des Webservers holen.
     *
     * @return array{ok: bool, dump: string, error: string}
     */
    public function dump(): array
    {
        $command = trim((string) App::config('discovery.command', ''));

        if ($command === '') {
            return ['ok' => false, 'dump' => '', 'error' => t('discovery.no_command')];
        }

        $args = preg_split('/\s+/', $command) ?: [];
        $lauf = ProcessRunner::run($args, null, [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'LC_ALL' => 'C',
        ], max(5, (int) App::config('discovery.timeout', 20)), 1048576);

        if ($lauf['code'] !== 0) {
            return [
                'ok' => false,
                'dump' => '',
                'error' => trim($lauf['output']) !== ''
                    ? trim($lauf['output'])
                    : t('discovery.helper_failed', ['code' => $lauf['code']]),
            ];
        }

        return ['ok' => true, 'dump' => $lauf['output'], 'error' => ''];
    }

    /**
     * Was der Server ausliefert und Sernuvio noch nicht kennt.
     *
     * @return array{ok: bool, error: string, found: int, sites: list<array<string, mixed>>, skipped: list<array{name: string, root: string, reason: string}>}
     */
    public function scan(?string $dump = null): array
    {
        if ($dump === null) {
            $abzug = $this->dump();

            if (!$abzug['ok']) {
                return ['ok' => false, 'error' => $abzug['error'], 'found' => 0, 'sites' => [], 'skipped' => []];
            }

            $dump = $abzug['dump'];
        }

        $webserver = (string) App::config('hosting.webserver', 'nginx');

        try {
            $blocks = $webserver === 'apache'
                ? WebsiteDiscovery::apache($dump)
                : WebsiteDiscovery::nginx($dump);
        } catch (RuntimeException $fehler) {
            return ['ok' => false, 'error' => $fehler->getMessage(), 'found' => 0, 'sites' => [], 'skipped' => []];
        }

        $gefunden = WebsiteDiscovery::websites(
            $blocks,
            App::root() . '/public',
            strtolower((string) App::config('discovery.panel_host', ''))
        );

        $uebergangen = WebsiteDiscovery::skipped($blocks, $gefunden, App::root() . '/public', strtolower((string) App::config('discovery.panel_host', '')));

        return [
            'skipped' => $uebergangen,
            'ok' => true,
            'error' => '',
            'found' => count($gefunden),
            'sites' => $this->newOnes($gefunden),
        ];
    }

    /**
     * Aus den gefundenen Webseiten die herausnehmen, die Sernuvio schon
     * kennt — als Domain oder als weiterer Hostname einer anderen Webseite.
     *
     * @param array<string, array{root: string, ssl: bool, php: string, aliases: list<string>}> $gefunden
     * @return list<array<string, mixed>>
     */
    public function newOnes(array $gefunden): array
    {
        $belegt = $this->knownHostnames();
        $hauptdomains = array_keys($gefunden);
        $aus = [];

        foreach ($gefunden as $domain => $site) {
            if (isset($belegt[$domain])) {
                continue;
            }

            // Ein weiterer Hostname darf nicht zugleich eigene Webseite sein
            // und nicht schon woanders hängen.
            $aliases = array_values(array_diff($site['aliases'], $hauptdomains, array_keys($belegt)));

            foreach ($aliases as $alias) {
                $belegt[$alias] = true;
            }

            $aus[] = [
                'domain' => (string) $domain,
                'document_root' => (string) $site['root'],
                'aliases' => $aliases,
                'ssl' => (bool) $site['ssl'],
                'php_version' => (string) $site['php'],
                'root_exists' => is_dir((string) $site['root']),
            ];
        }

        return $aus;
    }

    /**
     * Eine Webseite übernehmen.
     *
     * @param array<string, mixed> $site aus newOnes()
     * @return array{ok: bool, id: int, message: string}
     */
    public function import(array $site, bool $manageVhost): array
    {
        $domain = strtolower(trim((string) ($site['domain'] ?? '')));
        $docroot = rtrim((string) ($site['document_root'] ?? ''), '/');

        if (!Hosting::isValidHostname($domain) || !Hosting::isValidPath($docroot)) {
            return ['ok' => false, 'id' => 0, 'message' => t('discovery.invalid', ['domain' => $domain])];
        }

        if (isset($this->knownHostnames()[$domain])) {
            return ['ok' => false, 'id' => 0, 'message' => t('discovery.already_known', ['domain' => $domain])];
        }

        $aliases = [];
        foreach ((array) ($site['aliases'] ?? []) as $alias) {
            $alias = strtolower(trim((string) $alias));

            if (Hosting::isValidHostname($alias) && $alias !== $domain) {
                $aliases[] = $alias;
            }
        }

        $id = $this->websites->create(
            $domain,
            $domain,
            $docroot,
            implode(' ', array_unique($aliases)),
            $manageVhost,
            (bool) ($site['ssl'] ?? false),
            Hosting::shortVersion((string) ($site['php_version'] ?? ''))
        );

        return ['ok' => true, 'id' => $id, 'message' => ''];
    }

    /**
     * Alle Hostnamen, die Sernuvio schon kennt — Domains und weitere Namen.
     *
     * @return array<string, true>
     */
    public function knownHostnames(): array
    {
        $belegt = [];

        foreach ($this->websites->all() as $website) {
            $domain = strtolower((string) $website['domain']);
            $belegt[$domain] = true;

            foreach (Hosting::parseAliases((string) $website['aliases'], $domain) as $alias) {
                $belegt[strtolower($alias)] = true;
            }
        }

        return $belegt;
    }
}
