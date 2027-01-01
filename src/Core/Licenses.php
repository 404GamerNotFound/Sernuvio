<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Fremde Software und ihre Lizenzen (/settings/licenses).
 *
 * Neue mitgelieferte Teile kommen in BUNDLED, neue Dienste und Werkzeuge des Installers in SERVER.
 * Docker-Apps und CMS nennen Lizenz und Projektseite in ihrem Katalog, Themes und Plugins in ihrer
 * eigenen Datei. Fehlt die Angabe dort, wird sie an der Datei LICENSE erkannt.
 *
 * Lizenzen stehen als SPDX-Kennung da; „ / “ trennt mehrere.
 */
final class Licenses
{
    /** Was im Paket von Sernuvio steckt: Name, Lizenz, Projekt, Urheber, Lizenztext im Panel. */
    private const BUNDLED = [
        ['Bootstrap', 'MIT', 'https://getbootstrap.com', '© 2011–2026 The Bootstrap Authors', '/assets/vendor/bootstrap-LICENSE.txt'],
        ['Bootstrap Icons', 'MIT', 'https://icons.getbootstrap.com', '© 2019–2024 The Bootstrap Authors', '/assets/vendor/bootstrap-LICENSE.txt'],
        ['xterm.js', 'MIT', 'https://xtermjs.org', '© The xterm.js authors, SourceLair, Christopher Jeffrey', '/assets/vendor/xterm-LICENSE.txt'],
        ['Composer Autoloader', 'MIT', 'https://getcomposer.org', '© Nils Adermann, Jordi Boggiano', ''],
        ['SernuvioLogin (Matomo)', 'GPL-3.0-or-later', 'https://sernuvio.de/quellcode', '© 2026 Tony Brüser-Moore', ''],
    ];

    /** Was der Installer oder ein Knopf im Panel einrichtet: Name, Lizenz, Projekt, woran man es erkennt, Lizenzwechsel [bis, ab]. */
    private const SERVER = [
        ['PHP', 'PHP-3.01 / BSD-3-Clause', 'https://www.php.net', [], ['8.5', '8.6']],
        ['nginx', 'BSD-2-Clause', 'https://nginx.org', ['/usr/sbin/nginx']],
        ['Apache HTTP Server', 'Apache-2.0', 'https://httpd.apache.org', ['/usr/sbin/apache2', '/usr/sbin/httpd']],
        ['MariaDB', 'GPL-2.0-only', 'https://mariadb.org', ['/usr/sbin/mariadbd', '/usr/libexec/mariadbd']],
        ['PostgreSQL', 'PostgreSQL', 'https://www.postgresql.org', ['/usr/bin/pg_lsclusters']],
        ['SQLite', 'Public Domain', 'https://www.sqlite.org', []],
        ['Redis', 'BSD-3-Clause / AGPL-3.0-only', 'https://redis.io', ['/usr/bin/redis-server'], ['7.2', '8.0']],
        ['phpMyAdmin', 'GPL-2.0-only', 'https://www.phpmyadmin.net', ['/usr/share/phpmyadmin/index.php']],
        ['PowerDNS', 'GPL-2.0-only', 'https://www.powerdns.com', ['/usr/sbin/pdns_server']],
        ['BIND (dig)', 'MPL-2.0', 'https://www.isc.org/bind/', ['/usr/bin/dig']],
        ['Postfix', 'EPL-2.0 / IPL-1.0', 'https://www.postfix.org', ['/usr/sbin/postfix']],
        ['Dovecot', 'LGPL-2.1-only / MIT', 'https://www.dovecot.org', ['/usr/sbin/dovecot']],
        ['OpenDKIM', 'BSD-3-Clause', 'http://www.opendkim.org', ['/usr/sbin/opendkim']],
        ['Rspamd', 'Apache-2.0', 'https://rspamd.com', ['/usr/bin/rspamd']],
        ['Roundcube', 'GPL-3.0-or-later', 'https://roundcube.net', ['/opt/sernuvio-webmail/current/index.php', '/opt/sernuvio-webmail/current/public_html/index.php']],
        ['Radicale', 'GPL-3.0-or-later', 'https://radicale.org', ['/usr/lib/python3/dist-packages/radicale/__init__.py']],
        ['Matomo', 'GPL-3.0-or-later', 'https://matomo.org', ['/opt/sernuvio-analytics/current/matomo.php']],
        ['Certbot', 'Apache-2.0', 'https://certbot.eff.org', ['/usr/bin/certbot']],
        ['OpenSSL', 'Apache-2.0', 'https://www.openssl.org', ['/usr/bin/openssl']],
        ['OpenSSH', 'SSH-OpenSSH', 'https://www.openssh.com', ['/usr/sbin/sshd']],
        ['sudo', 'ISC', 'https://www.sudo.ws', ['/usr/bin/sudo']],
        ['ufw', 'GPL-3.0-only', 'https://launchpad.net/ufw', ['/usr/sbin/ufw']],
        ['firewalld', 'GPL-2.0-or-later', 'https://firewalld.org', ['/usr/sbin/firewalld']],
        ['Fail2ban', 'GPL-2.0-or-later', 'https://github.com/fail2ban/fail2ban', ['/usr/bin/fail2ban-server']],
        ['ModSecurity', 'Apache-2.0', 'https://github.com/owasp-modsecurity/ModSecurity', ['/etc/modsecurity', '/etc/sernuvio/modsec']],
        ['OWASP Core Rule Set', 'Apache-2.0', 'https://coreruleset.org', ['/usr/share/modsecurity-crs']],
        ['unattended-upgrades', 'GPL-2.0-or-later', 'https://github.com/mvo5/unattended-upgrades', ['/usr/bin/unattended-upgrade']],
        ['ClamAV', 'GPL-2.0-only', 'https://www.clamav.net', ['/usr/bin/clamscan']],
        ['WireGuard', 'GPL-2.0-only', 'https://www.wireguard.com', ['/usr/bin/wg']],
        ['HAProxy', 'GPL-2.0-or-later / LGPL-2.1-or-later', 'https://www.haproxy.org', ['/usr/sbin/haproxy']],
        ['Pacemaker', 'GPL-2.0-or-later / LGPL-2.1-or-later', 'https://clusterlabs.org', ['/usr/sbin/pacemakerd']],
        ['Corosync', 'BSD-3-Clause', 'https://corosync.github.io/corosync/', ['/usr/sbin/corosync']],
        ['DRBD', 'GPL-2.0-or-later', 'https://linbit.com/drbd/', ['/usr/sbin/drbdadm']],
        ['Docker Engine', 'Apache-2.0', 'https://mobyproject.org', ['/usr/bin/docker']],
        ['Incus', 'Apache-2.0', 'https://linuxcontainers.org/incus/', ['/usr/bin/incus']],
        ['QEMU', 'GPL-2.0-only', 'https://www.qemu.org', ['/usr/bin/qemu-system-x86_64', '/usr/bin/qemu-system-aarch64']],
        ['LVM2', 'GPL-2.0-only', 'https://sourceware.org/lvm2/', ['/usr/sbin/lvm']],
        ['VirtIO-Treiber für Windows', 'BSD-3-Clause', 'https://github.com/virtio-win/kvm-guest-drivers-windows', ['/var/lib/sernuvio/vm-windows']],
        ['wimlib', 'GPL-3.0-or-later', 'https://wimlib.net', ['/usr/bin/wimlib-imagex']],
        ['cdrkit (genisoimage)', 'GPL-2.0-only', 'https://packages.debian.org/source/stable/cdrkit', ['/usr/bin/genisoimage']],
        ['7-Zip', 'LGPL-2.1-or-later', 'https://www.7-zip.org', ['/usr/bin/7z', '/usr/bin/7zz']],
        ['SteamCMD', 'Steam Subscriber Agreement', 'https://store.steampowered.com/subscriber_agreement/', ['/var/lib/sernuvio-steam/steamcmd_linux.tar.gz']],
        ['restic', 'BSD-2-Clause', 'https://restic.net', ['/usr/bin/restic']],
        ['ProFTPD', 'GPL-2.0-or-later', 'http://www.proftpd.org', ['/usr/sbin/proftpd']],
        ['Pterodactyl Panel', 'MIT', 'https://pterodactyl.io', ['/var/www/pterodactyl/artisan']],
        ['Pterodactyl Wings', 'MIT', 'https://pterodactyl.io', ['/usr/local/bin/wings']],
        ['Git', 'GPL-2.0-only', 'https://git-scm.com', ['/usr/bin/git']],
        ['Composer', 'MIT', 'https://getcomposer.org', ['/usr/bin/composer', '/usr/local/bin/composer']],
        ['WP-CLI', 'MIT', 'https://wp-cli.org', ['/usr/local/bin/wp']],
        ['Node.js', 'MIT', 'https://nodejs.org', ['/usr/bin/node']],
        ['npm', 'Artistic-2.0', 'https://www.npmjs.com', ['/usr/bin/npm']],
        ['Python', 'PSF-2.0', 'https://www.python.org', ['/usr/bin/python3']],
        ['Chromium', 'BSD-3-Clause', 'https://www.chromium.org', ['/usr/bin/chromium', '/usr/bin/chromium-browser', '/snap/bin/chromium']],
        ['BusyBox', 'GPL-2.0-only', 'https://busybox.net', ['/usr/bin/busybox', '/bin/busybox']],
        ['logrotate', 'GPL-2.0-or-later', 'https://github.com/logrotate/logrotate', ['/usr/sbin/logrotate']],
        ['GNU tar', 'GPL-3.0-or-later', 'https://www.gnu.org/software/tar/', ['/usr/bin/tar']],
    ];

    /** Kennungen, zu denen spdx.org den Text zeigt. */
    private const SPDX = ['MIT', 'PostgreSQL', 'ISC', 'Zlib', 'Unlicense', 'CC0-1.0', 'CC-BY-4.0', 'Apache-2.0', 'BSD-2-Clause', 'BSD-3-Clause', 'MPL-2.0', 'EPL-2.0', 'IPL-1.0', 'PHP-3.01',
        'PSF-2.0', 'Artistic-2.0', 'SSH-OpenSSH', 'GPL-2.0', 'GPL-2.0-only', 'GPL-2.0-or-later', 'GPL-3.0', 'GPL-3.0-only', 'GPL-3.0-or-later', 'LGPL-2.1', 'LGPL-2.1-only',
        'LGPL-2.1-or-later', 'LGPL-3.0', 'LGPL-3.0-only', 'LGPL-3.0-or-later', 'AGPL-3.0', 'AGPL-3.0-only', 'AGPL-3.0-or-later'];

    /**
     * Alle Gruppen in der Reihenfolge der Seite.
     *
     * @return array<string, list<array{name: string, license: string, url: string, note: string, text: string, present: bool}>>
     */
    public static function all(): array
    {
        $gruppen = self::catalog() + ['themes' => [], 'plugins' => []];
        foreach (Themes::all() as $eintrag) {
            $t = $eintrag['theme'];
            $gruppen['themes'][] = self::entry($t['name'], $t['license'], $eintrag['link'], self::by($t['author'], $t['version']));
        }
        foreach (Plugins::installed() as $p) {
            array_push($gruppen['plugins'], ...self::plugin($p));
        }

        return $gruppen;
    }

    /**
     * Was für jedes Panel gleich ist.
     *
     * @return array<string, list<array{name: string, license: string, url: string, note: string, text: string, present: bool}>>
     */
    public static function catalog(): array
    {
        $gruppen = ['bundled' => [], 'server' => [], 'apps' => []];
        foreach (self::BUNDLED as [$name, $lizenz, $url, $urheber, $text]) {
            $gruppen['bundled'][] = self::entry($name, $lizenz, $url, $urheber, $text);
        }
        foreach (self::SERVER as $s) {
            // PHP und SQLite laufen immer: Damit ist diese Seite entstanden
            $da = $s[3] === [] || array_filter($s[3], static fn (string $pfad): bool => @file_exists($pfad)) !== [];
            $gruppen['server'][] = self::entry($s[0], $s[1], $s[2], isset($s[4]) ? t('licenses.changed', ['until' => $s[4][0], 'from' => $s[4][1]]) : '', '', $da);
        }
        foreach (CmsCatalog::ENTRIES as $cms) {
            $gruppen['apps'][] = self::entry($cms['name'], $cms['license'], $cms['url'], 'CMS');
        }
        foreach ([...array_values(DockerCatalog::APPS), ...array_values(Containers::PRESETS)] as $app) {
            $gruppen['apps'][] = self::entry($app['name'], $app['license'], $app['url'], 'Docker');
        }

        return $gruppen;
    }

    /**
     * Ein Plugin und alles, was es mitbringt.
     *
     * @param array<string, mixed> $p Manifest
     * @return list<array{name: string, license: string, url: string, note: string, text: string, present: bool}>
     */
    public static function plugin(array $p): array
    {
        $name = $p['name'] ?: $p['key'];
        $teil = t('licenses.part_of', ['name' => $name]);
        $aus = [self::entry($name, $p['license'] ?: self::ofFolder((string) $p['dir']), $p['url'], self::by($p['author'], $p['version']))];
        foreach ([...$p['includes'], ...array_values($p['docker'])] as $t) {
            $aus[] = self::entry($t['name'], $t['license'], $t['url'], $teil);
        }
        foreach (Plugins::cms() as $cms) {
            if (($cms['plugin'] ?? '') === $p['key']) {
                $aus[] = self::entry($cms['name'], $cms['license'], $cms['url'], $teil);
            }
        }

        return $aus;
    }

    /** Erkennt verbreitete Lizenzen am Text, leer wenn unklar. */
    public static function detect(string $text): string
    {
        $text = (string) preg_replace('/\s+/', ' ', $text);
        $kopf = substr($text, 0, 1500);
        foreach ([
            '/GNU AFFERO GENERAL PUBLIC LICENSE,? Version 3/i' => 'AGPL-3.0', '/GNU LESSER GENERAL PUBLIC LICENSE,? Version 3/i' => 'LGPL-3.0',
            '/GNU LESSER GENERAL PUBLIC LICENSE,? Version 2\.1/i' => 'LGPL-2.1', '/GNU GENERAL PUBLIC LICENSE,? Version 3/i' => 'GPL-3.0',
            '/GNU GENERAL PUBLIC LICENSE,? Version 2/i' => 'GPL-2.0', '/Apache License,? Version 2\.0/i' => 'Apache-2.0',
            '/Mozilla Public License,? Version 2\.0/i' => 'MPL-2.0', '/CC0 1\.0 Universal/i' => 'CC0-1.0', '/Attribution 4\.0 International/i' => 'CC-BY-4.0',
            '/released into the public domain/i' => 'Unlicense', '/Permission is hereby granted, free of charge, to any person obtaining a copy/i' => 'MIT',
            '/Permission to use, copy, modify, and\/or distribute this software/i' => 'ISC',
        ] as $muster => $lizenz) {
            if (preg_match($muster, $kopf) === 1) {
                return $lizenz;
            }
        }

        return stripos($kopf, 'Redistribution and use in source and binary forms') === false ? ''
            : (stripos($text, 'endorse or promote products') !== false ? 'BSD-3-Clause' : 'BSD-2-Clause');
    }

    /**
     * Zerlegt „A / B“ und nennt je Lizenz die Adresse des Textes, leer wenn es keine gibt.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function links(string $license): array
    {
        return array_map(static fn (string $l): array => [$l, in_array($l, self::SPDX, true) ? 'https://spdx.org/licenses/' . $l . '.html' : ''],
            $license === '' ? [] : explode(' / ', $license));
    }

    private static function ofFolder(string $dir): string
    {
        foreach (['LICENSE', 'LICENSE.md', 'LICENSE.txt', 'COPYING'] as $name) {
            if (is_file($dir . '/' . $name)) {
                return self::detect((string) @file_get_contents($dir . '/' . $name, false, null, 0, 65536));
            }
        }

        return '';
    }

    private static function by(string $author, string $version): string
    {
        return implode(' · ', array_filter([$author, $version], static fn (string $s): bool => $s !== ''));
    }

    /** @return array{name: string, license: string, url: string, note: string, text: string, present: bool} */
    private static function entry(string $name, string $license, string $url, string $note = '', string $text = '', bool $present = false): array
    {
        return ['name' => $name, 'license' => $license, 'url' => $url, 'note' => $note, 'text' => $text, 'present' => $present];
    }
}
