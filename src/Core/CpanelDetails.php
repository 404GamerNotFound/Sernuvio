<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Bestand eines cPanel-Servers für den Umzug. Verbindung, Aufträge und Übernahme sind dieselben wie bei Plesk
 * (PleskImport, PleskMigration); hier steht nur, wo cPanel etwas ablegt. Gelesen wird über seine eigenen
 * Programme (whmapi1, uapi) als JSON. Die Auswertung ist rein und getestet.
 */
final class CpanelDetails
{
    /** @return list<array<string, mixed>> in derselben Form wie PleskImport::parseSites() */
    public static function inventory(): array
    {
        $konten = self::json("whmapi1 --output=json listaccts want=user,domain,email,plan,suspended,disklimit,maxsql,maxpop,maxaddons");
        $domains = self::json('whmapi1 --output=json get_domain_info');
        $datenbanken = [];
        $postfaecher = [];
        foreach (self::accounts($konten) as $user => $konto) {
            $datenbanken[$user] = self::json('uapi --output=json --user=' . escapeshellarg($user) . ' Mysql list_databases', true);
            $postfaecher[$user] = self::json('uapi --output=json --user=' . escapeshellarg($user) . ' Email list_pops', true);
        }
        $sites = self::parse($konten, $domains, $datenbanken, $postfaecher);
        // Adressen des alten Servers, sie werden in den Zonen ersetzt
        $ips = preg_split('/\s+/', PleskImport::remote('hostname -I', 30)['output'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $ips = array_values(array_filter($ips, static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false));
        foreach ($sites as &$site) {
            if ($site['parent'] !== '') {
                continue;
            }
            $zone = self::records(self::json('whmapi1 --output=json dumpzone domain=' . escapeshellarg((string) $site['domain']), true), (string) $site['domain']);
            $site['dns'] = $zone === [] ? null : ['records' => $zone, 'old_ips' => $ips];
            // Weiterleitungen: eine Zeile je Adresse
            $site['forwards'] = self::forwards(PleskImport::remote('cat ' . escapeshellarg('/etc/valiases/' . $site['domain']) . ' 2>/dev/null', 30)['output'], (string) $site['domain']);
        }
        unset($site);

        return $sites;
    }

    /** @return array<string, mixed> */
    private static function json(string $befehl, bool $egal = false): array
    {
        $lauf = PleskImport::remote($befehl, 180);
        $start = strpos($lauf['output'], '{');
        $daten = $lauf['code'] === 0 && $start !== false ? json_decode(substr($lauf['output'], $start), true) : null;
        if (!is_array($daten)) {
            if ($egal) {
                return [];
            }
            throw new \RuntimeException(t('plesk.query_failed', ['output' => mb_substr(trim($lauf['output']), 0, 400)]));
        }

        return $daten;
    }

    /** @return array<string, array<string, mixed>> Kontoname → Zeile */
    public static function accounts(array $listaccts): array
    {
        $aus = [];
        foreach ((array) ($listaccts['data']['acct'] ?? []) as $konto) {
            if (is_array($konto) && is_string($konto['user'] ?? null) && preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $konto['user']) === 1) {
                $aus[$konto['user']] = $konto;
            }
        }

        return $aus;
    }

    /**
     * @param array<string, mixed> $listaccts
     * @param array<string, mixed> $domainInfo
     * @param array<string, array<string, mixed>> $databases je Konto die Antwort von uapi
     * @param array<string, array<string, mixed>> $pops je Konto die Antwort von uapi
     * @return list<array<string, mixed>>
     */
    public static function parse(array $listaccts, array $domainInfo, array $databases, array $pops): array
    {
        $konten = self::accounts($listaccts);
        $sites = [];
        $aliase = [];
        $haupt = [];
        foreach ((array) ($domainInfo['data']['domains'] ?? []) as $d) {
            $name = strtolower((string) ($d['domain'] ?? ''));
            $user = (string) ($d['user'] ?? '');
            if (!isset($konten[$user]) || !Hosting::isValidHostname($name)) {
                continue;
            }
            $art = (string) ($d['domain_type'] ?? '');
            if ($art === 'parked') {
                $aliase[$user][] = $name;
                continue;
            }
            $root = rtrim((string) ($d['docroot'] ?? ''), '/');
            if ($art === 'main') {
                $haupt[$user] = $name;
            }
            $sites[$name] = [
                'panel' => 'cpanel', 'account' => $user, 'home' => preg_match('#^/home[0-9]{0,3}/[^/]+#', $root, $m) === 1 && self::validRoot($root) ? $m[0] : '/home/' . $user, 'type' => $art, 'domain' => $name,
                'status' => (int) ($konten[$user]['suspended'] ?? 0) === 1 ? 'suspended' : 'active',
                'root' => self::validRoot($root) ? $root : '', 'php' => PleskImport::phpVersion((string) ($d['php_version'] ?? '')),
                'aliases' => [], 'databases' => [], 'mailboxes' => [], 'forwards' => [], 'excludes' => [],
                'skipped' => self::validRoot($root) ? [] : [['plesk.skip_root', ['path' => $root]]], 'dns' => null,
                'customer' => self::customer($konten[$user]), 'plan' => self::plan($konten[$user]),
            ];
        }
        // Zu jeder Zusatzdomain legt cPanel eine Unterdomain im selben Ordner an; sie ist keine eigene Webseite
        foreach ($sites as $name => $site) {
            foreach ($sites as $andere) {
                if ($site['type'] === 'sub' && $andere['type'] === 'addon' && $site['root'] !== '' && $site['root'] === $andere['root'] && $site['account'] === $andere['account']) {
                    unset($sites[$name]);
                }
                // Zusatzdomains liegen oft im Ordner der Hauptdomain und kämen sonst doppelt
                if ($site['root'] !== '' && $andere['root'] !== $site['root'] && str_starts_with($andere['root'], $site['root'] . '/') && isset($sites[$name])) {
                    $sites[$name]['excludes'][] = substr($andere['root'], strlen($site['root']) + 1);
                }
            }
        }
        foreach ($sites as $name => $site) {
            $sites[$name]['excludes'] = array_values(array_unique($sites[$name]['excludes']));
        }
        foreach ($haupt as $user => $name) {
            if (!isset($sites[$name])) {
                continue;
            }
            $sites[$name]['aliases'] = array_values(array_unique($aliase[$user] ?? []));
            // Datenbanken gehören bei cPanel zum Konto, nicht zu einer Domain
            foreach ((array) ($databases[$user]['result']['data'] ?? []) as $db) {
                $dbName = (string) ($db['database'] ?? '');
                if (!MysqlManager::isValidName($dbName)) {
                    $sites[$name]['skipped'][] = ['plesk.skip_database', ['name' => $dbName]];
                    continue;
                }
                $sites[$name]['databases'][] = ['name' => $dbName,
                    'users' => array_values(array_filter(array_map(strval(...), (array) ($db['users'] ?? [])), PleskImport::validDbUser(...)))];
            }
        }
        foreach ($pops as $antwort) {
            foreach ((array) ($antwort['result']['data'] ?? []) as $pop) {
                [$lokal, $domain] = explode('@', strtolower((string) ($pop['email'] ?? ''))) + ['', ''];
                if (isset($sites[$domain]) && preg_match('/^[a-z0-9][a-z0-9._+-]{0,63}$/D', $lokal) === 1) {
                    $sites[$domain]['mailboxes'][] = $lokal;
                }
            }
        }
        $namen = array_keys($sites);
        foreach ($sites as $name => $site) {
            $sites[$name]['parent'] = Subdomains::closestParent($name, $namen) ?? '';
        }

        return Subdomains::underParents(array_values($sites), 'domain', 'parent');
    }

    public static function validRoot(string $path): bool
    {
        return preg_match('#^/home[0-9]{0,3}/[a-z][a-z0-9_-]{0,31}(/[A-Za-z0-9._@-]+)+$#D', $path) === 1 && !str_contains($path . '/', '/../') && !str_contains($path . '/', '/./');
    }

    /** @return array{login: string, name: string, email: string}|null */
    private static function customer(array $konto): ?array
    {
        // Mehrere Adressen trennt cPanel mit Komma
        $email = strtolower(trim(explode(',', (string) ($konto['email'] ?? ''))[0]));

        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : ['login' => $konto['user'], 'name' => (string) $konto['user'], 'email' => $email];
    }

    /** @return array{name: string, limits: array<string, int>}|null */
    private static function plan(array $konto): ?array
    {
        $name = trim((string) ($konto['plan'] ?? ''));
        if ($name === '' || $name === 'undefined' || mb_strlen($name) > 80) {
            return null;
        }
        $zahl = static fn (string $feld): int => preg_match('/^(\d{1,9})(?:\.\d+)?M?$/D', (string) ($konto[$feld] ?? ''), $m) === 1 ? (int) $m[1] : 0;
        $zusatz = (string) ($konto['maxaddons'] ?? '');

        return ['name' => $name, 'limits' => ['max_disk_mb' => $zahl('disklimit'), 'max_databases' => $zahl('maxsql'), 'max_mailboxes' => $zahl('maxpop'),
            'max_websites' => ctype_digit($zusatz) ? (int) $zusatz + 1 : 0]];
    }

    /**
     * Antwort von dumpzone in der Form, die PleskDetails::rrsets() erwartet.
     *
     * @return list<array{type: string, host: string, val: string, opt: string}>
     */
    public static function records(array $dump, string $domain): array
    {
        $aus = [];
        $zonen = $dump['data']['zone'] ?? [];
        foreach ((array) ($zonen[0]['record'] ?? []) as $r) {
            $typ = strtoupper((string) ($r['type'] ?? ''));
            $host = strtolower((string) ($r['name'] ?? ''));
            // Adressen, unter denen cPanel sich selbst anbietet, gibt es hier nicht
            if (preg_match('/^(?:cpanel|whm|webdisk|cpcalendars|cpcontacts|webmail|_cpanel-dcv-test-record|autodiscover|autoconfig|_autodiscover\._tcp|_caldavs?\._tcp|_carddavs?\._tcp)\./', $host) === 1) {
                continue;
            }
            [$wert, $zusatz] = match ($typ) {
                'A', 'AAAA' => [$r['address'] ?? '', ''],
                'CNAME' => [$r['cname'] ?? '', ''],
                'MX' => [$r['exchange'] ?? '', $r['preference'] ?? '10'],
                'TXT' => [$r['txtdata'] ?? '', ''],
                'SRV' => [$r['target'] ?? '', ($r['priority'] ?? '0') . ' ' . ($r['weight'] ?? '0') . ' ' . ($r['port'] ?? '0')],
                'CAA' => [$r['value'] ?? '', ($r['flag'] ?? '0') . ' ' . ($r['tag'] ?? 'issue')],
                default => ['', ''],
            };
            if ((string) $wert !== '' && $host !== '') {
                $aus[] = ['type' => $typ, 'host' => str_ends_with($host, '.') ? $host : $host . '.' . $domain . '.', 'val' => (string) $wert, 'opt' => (string) $zusatz];
            }
        }

        return $aus;
    }

    /** /etc/valiases/<domain>: nur Weiterleitungen an Adressen, keine Programme. @return array<string, list<string>> */
    public static function forwards(string $datei, string $domain): array
    {
        $aus = [];
        foreach (explode("\n", $datei) as $zeile) {
            if (preg_match('/^([a-z0-9][a-z0-9._+-]{0,63})@' . preg_quote($domain, '/') . ':\s*(.+)$/iD', trim($zeile), $m) !== 1) {
                continue;
            }
            foreach (explode(',', $m[2]) as $ziel) {
                $ziel = strtolower(trim($ziel, " \t\""));
                if (filter_var($ziel, FILTER_VALIDATE_EMAIL) !== false) {
                    $aus[strtolower($m[1])][] = $ziel;
                }
            }
        }

        return $aus;
    }

    /** Kennwort-Hashes aus /home/<konto>/etc/<domain>/shadow, soweit Dovecot sie hier versteht. @return array<string, string> */
    public static function shadow(string $datei): array
    {
        $aus = [];
        foreach (explode("\n", $datei) as $zeile) {
            if (preg_match('#^([a-z0-9][a-z0-9._+-]{0,63}):(\$6\$[./0-9A-Za-z]{1,16}\$[./0-9A-Za-z]{86}):#iD', trim($zeile) . ':', $m) === 1) {
                $aus[strtolower($m[1])] = $m[2];
            }
        }

        return $aus;
    }
}
