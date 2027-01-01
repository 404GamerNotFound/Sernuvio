<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

final class WebsiteDiscovery
{
    /**
     * Read only VirtualHost blocks reported by Apache, including sites reached
     * through custom Include directives and sites with several hosts per file.
     */
    public static function apache(string $dump): array
    {
        preg_match_all('/\((\/[^\r\n]+):(\d+)\)\h*$/m', $dump, $references, PREG_SET_ORDER);
        if ($references === [] && !str_contains($dump, 'VirtualHost configuration:')) {
            throw new RuntimeException('Apache hat keine lesbare Liste aktiver VirtualHosts ausgegeben.');
        }

        $files = [];
        $sites = [];
        $seen = [];
        foreach ($references as [, $file, $line]) {
            if (isset($seen[$file][$line])) {
                continue;
            }
            $seen[$file][$line] = true;
            $files[$file] ??= is_file($file) ? @file($file, FILE_IGNORE_NEW_LINES) : false;
            $lines = $files[$file];
            $offset = (int) $line - 1;
            if ($lines === false || !isset($lines[$offset])) {
                error_log("Apache-Konfiguration nicht lesbar: $file:$line");
                continue;
            }
            if (!preg_match('/^\h*<VirtualHost\h+([^>]+)>/i', $lines[$offset], $opening)) {
                continue;
            }

            $site = ['ssl' => preg_match('/(?:^|\s)\S+:443(?:\s|$)/', $opening[1]) === 1];
            for ($index = $offset + 1; isset($lines[$index]); $index++) {
                if (preg_match('/^\h*<\/VirtualHost\s*>/i', $lines[$index])) {
                    break;
                }
                if (!preg_match('/^\h*(ServerName|ServerAlias|DocumentRoot|SSLEngine|SetHandler|ProxyPassMatch|ProxyPass|Redirect(?:Permanent|Match)?)\h+(.+)$/i', $lines[$index], $match)) {
                    continue;
                }

                $value = trim($match[2], " \t\"'");
                switch (strtolower($match[1])) {
                    case 'servername':
                        $site['domain'] = preg_replace('~^(?:https?://)|:\d+$~i', '', $value);
                        if (str_starts_with(strtolower($value), 'https://')) {
                            $site['ssl'] = true;
                        }
                        break;
                    case 'serveralias':
                        $site['aliases'] = array_merge($site['aliases'] ?? [], preg_split('/\s+/', $value));
                        break;
                    case 'documentroot':
                        $site['root'] = $value;
                        break;
                    case 'sslengine':
                        $site['ssl'] = strcasecmp($value, 'on') === 0;
                        break;
                    case 'proxypass':
                        $site['kind'] ??= 'proxy';
                        break;
                    case 'redirect':
                    case 'redirectpermanent':
                    case 'redirectmatch':
                        $site['kind'] ??= 'redirect';
                        break;
                    default:
                        if (preg_match('~php(\d+\.\d+)-fpm\.sock~i', $value, $version)) {
                            $site['php'] = $version[1];
                        }
                }
            }
            $sites[] = $site;
        }

        return $sites;
    }

    /** Read ordinary HTTP server blocks from the active nginx configuration dump. */
    public static function nginx(string $dump): array
    {
        if (!preg_match('/^# configuration file \/[^\r\n]+:\h*$/m', $dump)) {
            throw new RuntimeException('nginx hat keine lesbare Konfiguration ausgegeben.');
        }

        $files = preg_split('/^# configuration file \/[^\r\n]+:\h*$/m', $dump);
        $sites = [];

        foreach ($files as $contents) {
            // Keep quoted values, escaped characters and variables within one token.
            preg_match_all(<<<'REGEX'
~#[^\r\n]*|"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|[;{}]|(?:\\.|\$\{[^}]+\}|[^\s;{}"'#\\])+~
REGEX, $contents, $matches);
            $context = [];
            $directive = [];
            $site = null;
            $serverDepth = 0;
            $werte = [];
            $hauptpfad = false;
            foreach ($matches[0] as $token) {
                if (str_starts_with($token, '#')) {
                    continue;
                }

                if ($token === '{') {
                    $context[] = $directive[0] ?? '';
                    if ($site !== null && count($context) === $serverDepth + 1) {
                        $hauptpfad = in_array($directive, [['location', '/'], ['location', '^~', '/']], true);
                    }
                    if ($site === null && end($context) === 'server'
                        && !in_array('stream', $context, true) && !in_array('mail', $context, true)) {
                        $site = ['ssl' => false];
                        $serverDepth = count($context);
                        $werte = [];
                    }
                } elseif ($token === '}') {
                    if ($site !== null && count($context) === $serverDepth) {
                        $site['root'] ??= $site['location_root'] ?? '';
                        unset($site['location_root']);
                        $sites[] = $site;
                        $site = null;
                    }
                    array_pop($context);
                } elseif ($token === ';') {
                    if ($site !== null && count($context) === $serverDepth) {
                        switch ($directive[0] ?? '') {
                            case 'server_name':
                                $names = array_slice($directive, 1);
                                // „_“, Platzhalter und reguläre Ausdrücke sind keine Domain; steht eine echte daneben, zählt die
                                $echt = array_values(array_filter($names, static fn (string $n): bool => Hosting::isValidHostname(strtolower(rtrim($n, '.')))));
                                if (!Hosting::isValidHostname((string) ($site['domain'] ?? ''))) {
                                    $site['domain'] = $echt[0] ?? $names[0] ?? '';
                                    $names = array_values(array_diff($names, [$site['domain']]));
                                }
                                $site['aliases'] = array_merge($site['aliases'] ?? [], $names);
                                break;
                            case 'root':
                                $site['root'] = strtr($directive[1] ?? '', $werte);
                                break;
                            case 'set':
                                // set $base /var/www/beispiel; root $base/public;
                                if (preg_match('/^\$(\w+)$/D', $directive[1] ?? '', $name) === 1) {
                                    $wert = strtr($directive[2] ?? '', $werte);
                                    $werte['$' . $name[1]] = $wert;
                                    $werte['${' . $name[1] . '}'] = $wert;
                                }
                                break;
                            case 'return':
                                $site['kind'] ??= 'redirect';
                                break;
                            case 'listen':
                                $site['ssl'] = $site['ssl'] || in_array('ssl', $directive, true);
                                break;
                        }
                    }
                    if ($site !== null && count($context) === $serverDepth + 1 && $hauptpfad) {
                        // Der Ordner steht oft nur in „location / { … }“
                        if (($directive[0] ?? '') === 'root') {
                            $site['location_root'] = strtr($directive[1] ?? '', $werte);
                        } elseif (($directive[0] ?? '') === 'proxy_pass') {
                            $site['kind'] = 'proxy';
                        } elseif (($directive[0] ?? '') === 'return') {
                            $site['kind'] ??= 'redirect';
                        }
                    }
                    if ($site !== null && ($directive[0] ?? '') === 'fastcgi_pass'
                        && preg_match('~php(\d+\.\d+)-fpm\.sock$~', $directive[1] ?? '', $version)) {
                        $site['php'] = $version[1];
                    }
                } else {
                    $directive[] = trim($token, "\"'");
                    continue;
                }
                $directive = [];
            }
        }

        return $sites;
    }

    /**
     * Was der Webserver ausliefert, sich aber nicht übernehmen lässt, und warum. Ohne das stünde auf der Seite nur
     * „nichts gefunden“, obwohl dort etwas läuft.
     *
     * @param array<string, mixed> $sites Ergebnis von websites()
     * @return list<array{name: string, root: string, reason: string}> reason: unnamed, panel, proxy, redirect, path, no_root
     */
    public static function skipped(array $blocks, array $sites, string $panelRoot, string $panelHost): array
    {
        $aus = [];
        $panelRealRoot = realpath($panelRoot);
        foreach ($blocks as $block) {
            $domain = strtolower(rtrim((string) ($block['domain'] ?? ''), '.'));
            $root = rtrim((string) ($block['root'] ?? ''), '/');
            $benannt = Hosting::isValidHostname($domain);
            if (isset($sites[$domain])) {
                continue;
            }
            $grund = match (true) {
                $domain !== '' && $domain === $panelHost, $root !== '' && ($root === $panelRoot || ($panelRealRoot !== false && realpath($root) === $panelRealRoot)) => 'panel',
                ($block['kind'] ?? '') === 'proxy' => 'proxy',
                // Ohne Namen und ohne Ordner liefert der Block nichts aus, etwa der Auffang-Server
                !$benannt && $root === '' => '',
                !$benannt => 'unnamed',
                ($block['kind'] ?? '') === 'redirect' => 'redirect',
                $root === '' => 'no_root',
                default => 'path',
            };
            if ($grund !== '') {
                $name = $benannt ? $domain : '';
                $aus[$name . "\n" . $grund . "\n" . $root] ??= ['name' => $name, 'root' => $root, 'reason' => $grund];
            }
        }

        return array_values($aus);
    }

    /**
     * Merge HTTP/HTTPS blocks, preserving the served HTTPS root when available.
     * @return array<string, array{root: string, ssl: bool, php: string, aliases: list<string>}>
     */
    public static function websites(array $blocks, string $panelRoot, string $panelHost): array
    {
        $sites = [];
        $panelRealRoot = realpath($panelRoot);

        foreach ($blocks as $block) {
            $domain = strtolower(rtrim((string) ($block['domain'] ?? ''), '.'));
            $root = rtrim((string) ($block['root'] ?? ''), '/');
            $ssl = $block['ssl'];
            if (!Hosting::isValidHostname($domain) || $domain === $panelHost || !Hosting::isValidPath($root)
                || $root === $panelRoot || ($panelRealRoot !== false && realpath($root) === $panelRealRoot)) {
                continue;
            }

            $aliases = array_values(array_diff(
                Hosting::parseAliases(implode(' ', $block['aliases'] ?? []), $domain),
                [$panelHost]
            ));
            $php = $block['php'] ?? '';
            if (!isset($sites[$domain])) {
                $sites[$domain] = ['root' => $root, 'ssl' => $ssl, 'php' => $php, 'aliases' => $aliases];
                continue;
            }

            $site = &$sites[$domain];
            if ($ssl && !$site['ssl']) {
                $site['root'] = $root;

                // Die PHP-Version nur übernehmen, wenn der HTTPS-Block auch
                // eine nennt. Sonst löscht ein reiner SSL-Block (der die
                // PHP-Behandlung oft gar nicht enthält) die Version, die im
                // HTTP-Block stand — je nach Reihenfolge im Abzug.
                if ($php !== '') {
                    $site['php'] = $php;
                }
            } elseif ($site['root'] === $root && $site['php'] === '') {
                $site['php'] = $php;
            }
            $site['ssl'] = $site['ssl'] || $ssl;
            $site['aliases'] = array_values(array_unique(array_merge($site['aliases'], $aliases)));
            unset($site);
        }

        ksort($sites);
        return $sites;
    }
}
