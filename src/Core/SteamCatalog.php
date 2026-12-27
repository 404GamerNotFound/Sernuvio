<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Spiele, die sich mit SteamCMD ohne Steam-Konto herunterladen lassen und einen Server für Linux haben.
 *
 * `command`: Programm (relativ zum Spielordner) und Argumente. {port} und {port+1} setzt der root-Helfer ein,
 * alle anderen Platzhalter kommen aus den Einstellungen. Eine Liste als Argument gilt nur, wenn das Feld
 * vorne ausgefüllt ist. `ports`: Protokoll und Abstand zum Hauptport. `config`: wo man den Rest einstellt.
 */
final class SteamCatalog
{
    public const CUSTOM = 'custom';
    /** Felder mit Kennwörtern und Schlüsseln */
    public const SECRETS = ['password', 'admin', 'token'];

    private const SOURCE = ['+ip', '0.0.0.0', '-port', '{port}', '-maxplayers', '{players}', '+map', '{map}', '+hostname', '{name}',
        ['password', '+sv_password', '{password}'], ['token', '+sv_setsteamaccount', '{token}'], '-strictportbind', '-norestart'];

    /** @var array<string, array<string, mixed>> memory in MB, disk in GB (grob, für die Prüfung vor dem Download) */
    public const GAMES = [
        'valheim' => ['name' => 'Valheim', 'app' => 896660, 'memory' => 4096, 'disk' => 3, 'port' => 2456, 'ports' => [['udp', 0], ['udp', 1]],
            'fields' => ['password' => ['', 5], 'world' => ['Dedicated', 1]],
            'command' => ['valheim_server.x86_64', '-nographics', '-batchmode', '-name', '{name}', '-port', '{port}', '-world', '{world}', '-password', '{password}', '-public', '1'],
            'env' => ['LD_LIBRARY_PATH' => './linux64', 'SteamAppId' => '892970'], 'config' => 'home/.config/unity3d/IronGate/Valheim'],
        'palworld' => ['name' => 'Palworld', 'app' => 2394010, 'memory' => 16384, 'disk' => 8, 'port' => 8211, 'ports' => [['udp', 0]],
            'fields' => ['password' => ['', 0], 'admin' => ['', 0], 'players' => [16, 1, 32]],
            'command' => ['PalServer.sh', '-port={port}', '-players={players}', '-servername={name}', ['password', '-serverpassword={password}'], ['admin', '-adminpassword={admin}'],
                '-useperfthreads', '-NoAsyncLoadingThread', '-UseMultithreadForDS'],
            'config' => 'game/Pal/Saved/Config/LinuxServer'],
        'satisfactory' => ['name' => 'Satisfactory', 'app' => 1690800, 'memory' => 12288, 'disk' => 12, 'port' => 7777, 'ports' => [['udp', 0], ['tcp', 0], ['tcp', 1]],
            'fields' => [], 'command' => ['FactoryServer.sh', '-Port={port}', '-ReliablePort={port+1}', '-log', '-unattended'],
            'config' => 'home/.config/Epic/FactoryGame/Saved/SaveGames', 'hint' => 'steam.hint_satisfactory'],
        'rust' => ['name' => 'Rust', 'app' => 258550, 'memory' => 12288, 'disk' => 15, 'port' => 28015, 'ports' => [['udp', 0], ['udp', 1], ['tcp', 2]],
            'fields' => ['players' => [50, 1, 500], 'world' => ['3500', 1]],
            'command' => ['RustDedicated', '-batchmode', '-nographics', '+server.port', '{port}', '+server.queryport', '{port+1}', '+app.port', '{port+2}', '+server.identity', 'sernuvio',
                '+server.hostname', '{name}', '+server.maxplayers', '{players}', '+server.worldsize', '{world}', '+server.saveinterval', '300'],
            'env' => ['LD_LIBRARY_PATH' => './RustDedicated_Data/Plugins/x86_64'], 'config' => 'game/server/sernuvio/cfg', 'hint' => 'steam.hint_rust'],
        'cs2' => ['name' => 'Counter-Strike 2', 'app' => 730, 'memory' => 4096, 'disk' => 65, 'port' => 27015, 'ports' => [['udp', 0], ['tcp', 0]],
            'fields' => ['password' => ['', 0], 'token' => ['', 0], 'players' => [12, 1, 64], 'map' => ['de_dust2', 1]],
            'command' => ['game/bin/linuxsteamrt64/cs2', '-dedicated', '-ip', '0.0.0.0', '-port', '{port}', '-maxplayers', '{players}', '+game_type', '0', '+game_mode', '1', '+map', '{map}',
                '+hostname', '{name}', ['password', '+sv_password', '{password}'], ['token', '+sv_setsteamaccount', '{token}']],
            'env' => ['LD_LIBRARY_PATH' => './game/bin/linuxsteamrt64'], 'config' => 'game/game/csgo/cfg', 'hint' => 'steam.hint_token'],
        'garrysmod' => ['name' => "Garry's Mod", 'app' => 4020, 'memory' => 3072, 'disk' => 8, 'port' => 27015, 'ports' => [['udp', 0], ['tcp', 0]],
            'fields' => ['password' => ['', 0], 'token' => ['', 0], 'players' => [16, 1, 128], 'map' => ['gm_flatgrass', 1]],
            'command' => ['srcds_run', '-game', 'garrysmod', '-console', ...self::SOURCE], 'config' => 'game/garrysmod/cfg', 'hint' => 'steam.hint_token'],
        'tf2' => ['name' => 'Team Fortress 2', 'app' => 232250, 'memory' => 3072, 'disk' => 18, 'port' => 27015, 'ports' => [['udp', 0], ['tcp', 0]],
            'fields' => ['password' => ['', 0], 'token' => ['', 0], 'players' => [24, 1, 100], 'map' => ['ctf_2fort', 1]],
            'command' => ['srcds_run', '-game', 'tf', '-console', ...self::SOURCE], 'config' => 'game/tf/cfg', 'hint' => 'steam.hint_token'],
        'zomboid' => ['name' => 'Project Zomboid', 'app' => 380870, 'memory' => 10240, 'disk' => 8, 'port' => 16261, 'ports' => [['udp', 0], ['udp', 1]],
            'fields' => ['admin' => ['', 5]],
            'command' => ['start-server.sh', '-servername', 'sernuvio', '-port', '{port}', '-udpport', '{port+1}', '-adminusername', 'admin', '-adminpassword', '{admin}'],
            'config' => 'home/Zomboid/Server', 'hint' => 'steam.hint_zomboid'],
        '7days' => ['name' => '7 Days to Die', 'app' => 294420, 'memory' => 8192, 'disk' => 18, 'port' => 26900, 'ports' => [['tcp', 0], ['udp', 0], ['udp', 1], ['udp', 2], ['udp', 3]],
            'fields' => ['password' => ['', 0], 'players' => [8, 1, 64]],
            'command' => ['7DaysToDieServer.x86_64', '-configfile=serverconfig.xml', '-quit', '-batchmode', '-nographics', '-dedicated', '-ServerPort={port}', '-ServerName={name}',
                '-ServerPassword={password}', '-ServerMaxPlayerCount={players}', '-TelnetEnabled=false', '-logfile', '-'],
            'env' => ['LD_LIBRARY_PATH' => '.'], 'config' => 'game'],
        'ark' => ['name' => 'ARK: Survival Evolved', 'app' => 376030, 'memory' => 12288, 'disk' => 35, 'port' => 7777, 'ports' => [['udp', 0], ['udp', 1], ['udp', 2]],
            'fields' => ['password' => ['', 0], 'admin' => ['', 5], 'players' => [20, 1, 200], 'map' => ['TheIsland', 1]],
            'command' => ['ShooterGame/Binaries/Linux/ShooterGameServer', '{map}?listen?SessionName={name}?ServerPassword={password}?ServerAdminPassword={admin}?Port={port}?QueryPort={port+2}?MaxPlayers={players}',
                '-server', '-log'], 'config' => 'game/ShooterGame/Saved/Config/LinuxServer'],
        'unturned' => ['name' => 'Unturned', 'app' => 1110390, 'memory' => 4096, 'disk' => 8, 'port' => 27015, 'ports' => [['udp', 0], ['udp', 1]],
            'fields' => ['password' => ['', 0], 'token' => ['', 0]],
            'command' => ['Unturned_Headless.x86_64', '-batchmode', '-nographics', '-port', '{port}', '-Name', '{name}', ['password', '-Password', '{password}'], ['token', '-GSLT', '{token}'], '+InternetServer/sernuvio'],
            'env' => ['LD_LIBRARY_PATH' => './Unturned_Headless_Data/Plugins/x86_64'], 'config' => 'game/Servers/sernuvio', 'hint' => 'steam.hint_token'],
        // Alles andere: Angaben kommen aus dem Formular
        self::CUSTOM => ['name' => '', 'app' => 0, 'memory' => 4096, 'disk' => 10, 'port' => 27015, 'ports' => [], 'fields' => [], 'command' => [], 'config' => 'game'],
    ];

    public static function name(string $game, int $app = 0): string
    {
        return $game === self::CUSTOM ? t('steam.custom') . ($app > 0 ? ' (' . $app . ')' : '') : (string) (self::GAMES[$game]['name'] ?? $game);
    }

    /**
     * Eingaben prüfen. Rein, für Tests.
     *
     * @param array<string, mixed> $i name, die Felder des Spiels, extra, beta; bei CUSTOM dazu app, file, arguments, ports
     * @return array<string, mixed> Einstellungen zum Speichern
     */
    public static function settings(string $game, array $i): array
    {
        $spiel = self::GAMES[$game] ?? throw new RuntimeException(t('steam.error.game'));
        $aus = ['extra' => self::line($i['extra'] ?? '', 1000), 'beta' => trim((string) ($i['beta'] ?? '')), 'auto_update' => (bool) ($i['auto_update'] ?? false)];
        if (preg_match('/^[A-Za-z0-9_.-]{0,60}$/D', $aus['beta']) !== 1) {
            throw new RuntimeException(t('steam.error.beta'));
        }
        foreach ($spiel['fields'] as $feld => $regel) {
            if ($feld === 'players') {
                $aus[$feld] = (int) ($i[$feld] ?? 0);
                if ($aus[$feld] < $regel[1] || $aus[$feld] > $regel[2]) {
                    throw new RuntimeException(t('steam.error.players', ['min' => $regel[1], 'max' => $regel[2]]));
                }
                continue;
            }
            $aus[$feld] = self::line($i[$feld] ?? '', 200);
            if (mb_strlen($aus[$feld]) < $regel[1]) {
                throw new RuntimeException(t('steam.error.short', ['field' => t('steam.field_' . $feld), 'count' => $regel[1]]));
            }
            // Fragezeichen trennen bei Unreal die Angaben, Anführungszeichen beenden sie bei Source
            if (preg_match('/["?\\\\]/', $aus[$feld]) === 1) {
                throw new RuntimeException(t('steam.error.characters', ['field' => t('steam.field_' . $feld)]));
            }
        }
        if ($game === 'valheim' && str_contains(mb_strtolower((string) ($i['name'] ?? '')), mb_strtolower($aus['password']))) {
            throw new RuntimeException(t('steam.error.valheim_password'));
        }
        if ($game === self::CUSTOM) {
            $aus += ['app' => (int) ($i['app'] ?? 0), 'file' => ltrim(trim((string) ($i['file'] ?? '')), './'), 'arguments' => self::line($i['arguments'] ?? '', 4000), 'ports' => trim((string) ($i['ports'] ?? ''))];
            if ($aus['app'] < 1) {
                throw new RuntimeException(t('steam.error.app'));
            }
            if (preg_match('#^[A-Za-z0-9_][A-Za-z0-9_. -]*(/[A-Za-z0-9_][A-Za-z0-9_. -]*)*$#D', $aus['file']) !== 1) {
                throw new RuntimeException(t('steam.error.file'));
            }
            self::ports($aus['ports']);
        }

        return $aus;
    }

    /**
     * Was der root-Helfer starten soll. Rein, für Tests.
     *
     * @param array<string, mixed> $settings aus settings()
     * @return array{app: int, beta: string, command: list<string>, env: array<string, string>|object, ports: list<array{protocol: string, offset: int}>, default_port: int}
     */
    public static function definition(string $game, string $name, array $settings): array
    {
        $spiel = self::GAMES[$game];
        if ($game === self::CUSTOM) {
            [$port, $ports] = self::ports((string) $settings['ports']);
            $befehl = [$settings['file'], ...self::split((string) $settings['arguments'])];
            $app = (int) $settings['app'];
        } else {
            [$port, $ports, $app, $befehl] = [$spiel['port'], $spiel['ports'], $spiel['app'], []];
            foreach ($spiel['command'] as $teil) {
                if (is_array($teil)) {
                    $feld = array_shift($teil);
                    array_push($befehl, ...((string) ($settings[$feld] ?? '') === '' ? [] : $teil));
                } else {
                    $befehl[] = $teil;
                }
            }
        }
        $werte = ['{name}' => $name];
        foreach ($settings as $feld => $wert) {
            $werte['{' . $feld . '}'] = (string) $wert;
        }

        return ['app' => $app, 'beta' => (string) ($settings['beta'] ?? ''), 'env' => (object) ($spiel['env'] ?? []), 'default_port' => $port,
            'command' => array_map(static fn (string $t): string => strtr($t, $werte), [...$befehl, ...self::split((string) ($settings['extra'] ?? ''))]),
            'ports' => array_map(static fn (array $p): array => ['protocol' => $p[0], 'offset' => $p[1]], $ports)];
    }

    /**
     * „27015/udp, 27016/tcp“ → Hauptport und Abstände.
     *
     * @return array{0: int, 1: list<array{0: string, 1: int}>}
     */
    public static function ports(string $text): array
    {
        $liste = [];
        foreach (array_filter(preg_split('/[\s,;]+/', strtolower(trim($text))) ?: []) as $teil) {
            if (preg_match('#^(\d{4,5})/(tcp|udp)$#D', $teil, $m) !== 1 || (int) $m[1] < 1024 || (int) $m[1] > 65535) {
                throw new RuntimeException(t('steam.error.ports'));
            }
            $liste[$m[2] . $m[1]] = [$m[2], (int) $m[1]];
        }
        $haupt = $liste === [] ? 0 : min(array_column($liste, 1));
        if ($liste === [] || count($liste) > 10 || max(array_column($liste, 1)) - $haupt > 20) {
            throw new RuntimeException(t('steam.error.ports'));
        }

        return [$haupt, array_values(array_map(static fn (array $p): array => [$p[0], $p[1] - $haupt], $liste))];
    }

    /** Startargumente wie in einer Eingabezeile trennen; Anführungszeichen halten zusammen. @return list<string> */
    public static function split(string $text): array
    {
        preg_match_all('/(?:[^\s"]+|"[^"]*"?)+/u', $text, $m);

        return array_map(static fn (string $t): string => str_replace('"', '', $t), $m[0]);
    }

    private static function line(mixed $wert, int $max): string
    {
        return mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string) $wert)), 0, $max);
    }
}
