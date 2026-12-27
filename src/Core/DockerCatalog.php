<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Fertige Apps für Docker: was das Panel vorbelegt, damit ein Klick genügt.
 *
 * Aufgenommen wird nur, was ohne root, ohne Sonderrechte und mit schreibgeschütztem Dateisystem läuft und
 * nicht ohne Anmeldung offen im Netz steht. Image und Datenordner stehen zusätzlich im root-Helfer
 * sernuvio-docker; nur dessen Liste entscheidet. Ein Test vergleicht beide.
 *
 *   https  die App braucht HTTPS, sonst klappt die Anmeldung nicht
 *   license, url  SPDX-Kennung und Projektseite für /settings/licenses
 *   env    Umgebung; {url} und {domain} werden ersetzt
 *
 * Texte: docker.app_<kennung> und docker.app_<kennung>_after (was nach dem Start zu tun ist).
 */
final class DockerCatalog
{
    public const APPS = [
        'uptime-kuma' => ['name' => 'Uptime Kuma', 'license' => 'MIT', 'url' => 'https://uptime.kuma.pet', 'image' => 'louislam/uptime-kuma:2-slim-rootless', 'port' => 3001, 'memory' => 384, 'https' => false,
            'env' => ['UPTIME_KUMA_DB_TYPE' => 'sqlite']],
        'vaultwarden' => ['name' => 'Vaultwarden', 'license' => 'AGPL-3.0-only', 'url' => 'https://github.com/dani-garcia/vaultwarden', 'image' => 'vaultwarden/server:latest-alpine', 'port' => 8080, 'memory' => 256, 'https' => true,
            'env' => ['ROCKET_PORT' => '8080', 'DOMAIN' => '{url}', 'SIGNUPS_ALLOWED' => 'true']],
        'n8n' => ['name' => 'n8n', 'license' => 'Sustainable Use License', 'url' => 'https://github.com/n8n-io/n8n/blob/master/LICENSE.md', 'image' => 'n8nio/n8n:stable', 'port' => 5678, 'memory' => 1024, 'https' => true,
            'env' => ['N8N_HOST' => '{domain}', 'N8N_PROTOCOL' => 'https', 'N8N_EDITOR_BASE_URL' => '{url}', 'WEBHOOK_URL' => '{url}',
                'N8N_PROXY_HOPS' => '1', 'N8N_DIAGNOSTICS_ENABLED' => 'false']],
        'memos' => ['name' => 'Memos', 'license' => 'MIT', 'url' => 'https://usememos.com', 'image' => 'neosmemo/memos:stable', 'port' => 5230, 'memory' => 256, 'https' => false,
            'env' => ['MEMOS_INSTANCE_URL' => '{url}']],
        'actual' => ['name' => 'Actual Budget', 'license' => 'MIT', 'url' => 'https://actualbudget.org', 'image' => 'actualbudget/actual-server:latest', 'port' => 5006, 'memory' => 384, 'https' => true, 'env' => []],
        'privatebin' => ['name' => 'PrivateBin', 'license' => 'Zlib', 'url' => 'https://privatebin.info', 'image' => 'privatebin/nginx-fpm-alpine:stable', 'port' => 8080, 'memory' => 256, 'https' => true, 'env' => []],
    ];

    /** Der Katalog samt den Apps der Plugins. @return array<string, array<string, mixed>> */
    public static function apps(): array
    {
        return self::APPS + Plugins::dockerApps();
    }

    /** Kennung der App zu einem Image, null bei einem eigenen Image. */
    public static function keyOf(string $image): ?string
    {
        foreach (self::apps() as $kennung => $app) {
            if ($app['image'] === $image) {
                return $kennung;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $website @return array<string, string> */
    public static function env(string $key, array $website): array
    {
        $domain = (string) $website['domain'];
        $ersetzen = ['{domain}' => $domain, '{url}' => ((bool) ($website['ssl_enabled'] ?? false) ? 'https://' : 'http://') . $domain];

        return array_map(static fn (string $wert): string => strtr($wert, $ersetzen), self::apps()[$key]['env']);
    }
}
