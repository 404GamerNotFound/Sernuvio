<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Pterodactyl mit einem Klick auf diesem Server einrichten.
 *
 * Fragen und Prüfungen kommen aus der Web-Einrichtung (WebSetup), die Arbeit
 * macht install.sh. Angestoßen wird es über den Helfer sernuvio-update: Den hat
 * jeder eingerichtete Server schon, und er arbeitet außerhalb des PHP-Dienstes.
 */
final class GameSetup
{
    /** Pterodactyl fehlt noch, nur der Spielhost fehlt, oder es gibt hier nichts einzurichten. */
    public const NEW = 'new';
    public const NODE = 'node';
    public const NONE = '';

    /** @param array<string, mixed> $settings siehe GameServerManager::settings() */
    public static function mode(array $settings): string
    {
        // Nach einem gescheiterten Lauf gibt es den Dienst vielleicht schon, aber er tut noch nichts
        $spielhost = is_file('/etc/systemd/system/wings.service') && (self::job()['status'] ?? '') !== UpdateManager::JOB_FAILED;

        return self::decide($settings['key_set'] && $settings['client_key_set'], self::installed(), $spielhost,
            UpdateManager::isEnabled() && is_executable('/usr/bin/apt-get'));
    }

    public static function decide(bool $connected, bool $installed, bool $node, bool $possible): string
    {
        return match (true) {
            !$possible => self::NONE,
            !$connected => self::NEW,
            // Mit einem Pterodactyl anderswo verbunden: Dessen Spielhosts richtet man dort ein
            $installed && !$node => self::NODE,
            default => self::NONE,
        };
    }

    /** Liegt Pterodactyl auf diesem Server? Der Inhalt der Datei gehört root, dass es sie gibt, sieht jeder. */
    public static function installed(): bool
    {
        return is_file('/etc/sernuvio/game-panel.env');
    }

    /** @return array<string, mixed>|null der letzte Lauf */
    public static function job(): ?array
    {
        foreach ((new UpdateManager())->jobs(20) as $job) {
            if ($job['action'] === UpdateManager::ACTION_GAMES) {
                return $job;
            }
        }

        return null;
    }

    /** @return array<string, mixed> Vorgaben des Formulars; nach einem gescheiterten Lauf dessen Angaben */
    public static function answers(string $email): array
    {
        $job = self::job()['data'] ?? [];
        $aus = WebSetup::defaults(['hostname' => (string) gethostname(), 'apt' => true]);

        return array_replace($aus, ['admin_email' => $email, 'panel_mode' => 'host', 'panel_host' => (string) parse_url(App::baseUrl(), PHP_URL_HOST)],
            $job === [] ? [] : ['game_host' => (string) ($job['host'] ?? ''), 'game_email' => (string) ($job['email'] ?? ''),
                'game_node' => ($job['node_host'] ?? '') !== '', 'node_host' => (string) (($job['node_host'] ?? '') ?: $aus['node_host'])]);
    }

    /**
     * Angaben prüfen, dann den Server und das Netz.
     *
     * @param array<string, mixed> $input
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: list<array{state: string, key: string, values: array<string, string>}>}
     */
    public static function check(string $mode, string $email, array $input, string $baseUrl = ''): array
    {
        $fakten = ['wings' => is_file('/etc/systemd/system/wings.service'), 'webserver_found' => true, 'apt' => true] + SetupServer::facts(0);
        $vorher = self::answers($email);
        if ($mode === self::NODE) {
            $input = ['game_node' => '1', 'game_host' => (string) parse_url($baseUrl, PHP_URL_HOST)] + $input;
        }
        // Um DNS kümmert sich gameChecks(), das nennt auch den Grund
        [$antworten, $fehler] = WebSetup::apply('games', $vorher, ['game_panel' => '1', 'dns_anyway' => '1'] + $input, $fakten, SetupServer::resolve(...));
        $antworten['dns_anyway'] = ($input['dns_anyway'] ?? '') === '1';

        return [$antworten, $fehler, $fehler === [] ? WebSetup::gameChecks($antworten, $fakten, SetupServer::resolve(...), SetupServer::reaches(...)) : []];
    }

    /** @param array<string, mixed> $answers */
    public static function start(array $answers): void
    {
        // Von dieser Adresse aus darf der Browser später die Live-Konsole öffnen
        $herkunft = strtolower(App::baseUrl());
        $updates = new UpdateManager();
        $updates->startWorker($updates->createJob(UpdateManager::ACTION_GAMES, [
            'host' => (string) $answers['game_host'], 'email' => (string) $answers['game_email'],
            'node_host' => $answers['game_node'] ? (string) $answers['node_host'] : '',
            'origin' => preg_match('~^https://[a-z0-9.-]+(:\d{1,5})?$~D', $herkunft) === 1 ? $herkunft : '',
        ]));
    }
}
