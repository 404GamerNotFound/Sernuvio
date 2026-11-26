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
                fwrite(STDERR, "Apache-Konfiguration nicht lesbar: $file:$line\n");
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
                if (!preg_match('/^\h*(ServerName|ServerAlias|DocumentRoot|SSLEngine|SetHandler|ProxyPassMatch)\h+(.+)$/i', $lines[$index], $match)) {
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
            foreach ($matches[0] as $token) {
                if (str_starts_with($token, '#')) {
                    continue;
                }

                if ($token === '{') {
                    $context[] = $directive[0] ?? '';
                    if ($site === null && end($context) === 'server'
                        && !in_array('stream', $context, true) && !in_array('mail', $context, true)) {
                        $site = ['ssl' => false];
                        $serverDepth = count($context);
                    }
                } elseif ($token === '}') {
                    if ($site !== null && count($context) === $serverDepth) {
                        $sites[] = $site;
                        $site = null;
                    }
                    array_pop($context);
                } elseif ($token === ';') {
                    if ($site !== null && count($context) === $serverDepth) {
                        switch ($directive[0] ?? '') {
                            case 'server_name':
                                $names = array_slice($directive, 1);
                                $site['domain'] ??= array_shift($names);
                                $site['aliases'] = array_merge($site['aliases'] ?? [], $names);
                                break;
                            case 'root':
                                $site['root'] = $directive[1] ?? '';
                                break;
                            case 'listen':
                                $site['ssl'] = $site['ssl'] || in_array('ssl', $directive, true);
                                break;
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
