<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Eine Webseite mit externer Webserver-Konfiguration an Sernuvio übergeben: eigenen Server-Block
 * schreiben (mit dem Prüfpfad für Let's Encrypt vor jeder Umleitung) und anwenden.
 *
 * Automatisch (SSL-Prüfung, Zertifikat anfordern) nur, wenn die Webseite im Standardverzeichnis
 * liegt, also von Sernuvio angelegt wurde, und sicher keine fremde Datei die Domain belegt.
 * Eine von Hand gepflegte Konfiguration wird nie stillschweigend ersetzt.
 */
final class VhostTakeover
{
    /** Kommt für die Übernahme in Frage: extern, keine Hosting-Webseite, Standardverzeichnis, Helfer da. */
    public static function eligible(array $website): bool
    {
        return !(bool) $website['vhost_managed']
            && empty($website['hosting_key'])
            && rtrim((string) $website['document_root'], '/') === Hosting::documentRoot((string) $website['domain'])
            && trim((string) App::config('hosting.apply_command', '')) !== '';
    }

    /**
     * Übernehmen. $automatisch: nur, wenn die Prüfung auf fremde Dateien möglich war und nichts fand.
     *
     * @throws RuntimeException mit einer Meldung für die Oberfläche; die Webseite bleibt dann extern
     */
    public static function run(array $website, bool $automatisch = false): array
    {
        if ((bool) $website['vhost_managed']) {
            return $website;
        }
        if (!empty($website['hosting_key'])) {
            throw new RuntimeException(t('hosting.invalid_request'));
        }
        if (trim((string) App::config('hosting.apply_command', '')) === '') {
            throw new RuntimeException(t('vhost.manage_no_helper'));
        }
        $namen = array_values(array_filter(array_merge([(string) $website['domain']],
            preg_split('/\s+/', (string) $website['aliases']) ?: [])));
        $fremd = self::foreignConfigs($namen);
        if ($fremd === null && $automatisch) {
            throw new RuntimeException(t('vhost.manage_unverified'));
        }
        if ($fremd !== null && $fremd !== []) {
            throw new RuntimeException(t('vhost.manage_conflict', ['files' => implode(', ', $fremd)]));
        }

        $id = (int) $website['id'];
        $repository = new WebsiteRepository();
        $repository->setVhostManaged($id, true);
        $website = $repository->find($id) ?? $website;
        $manager = new VhostManager();
        try {
            $certificate = $manager->certificateState($website);
            if ($certificate['state'] === 'missing') {
                throw new RuntimeException(t('flash.certificate_missing', ['path' => $certificate['path']]));
            }
            Hosting::ensureDocumentRoot((string) $website['document_root'], (string) $website['domain']);
            $manager->write($website);
            $result = $manager->apply();
            if (!$result['ok']) {
                // Zurück auf extern: abgelegte Datei weg, sonst bleibt der kaputte Stand stehen
                $manager->remove((string) $website['domain']);
                $manager->apply();
                throw new RuntimeException(t('hosting.webserver_failed')
                    . ($result['output'] !== '' ? ' ' . mb_substr(trim($result['output']), 0, 500) : ''));
            }
        } catch (RuntimeException $fehler) {
            $repository->setVhostManaged($id, false);
            throw $fehler;
        }
        AuditLog::record('website_vhost_managed', (string) $website['domain']);

        return $website;
    }

    /**
     * Dateien der laufenden Webserver-Konfiguration, die einen dieser Namen in server_name bzw.
     * ServerName/ServerAlias tragen und nicht von Sernuvio stammen. Null, wenn sich das nicht
     * prüfen lässt (kein Discovery-Helfer).
     *
     * @param list<string> $namen
     * @return list<string>|null
     */
    public static function foreignConfigs(array $namen): ?array
    {
        $discovery = new DiscoveryManager();
        if (!DiscoveryManager::isEnabled() || !$discovery->helperInstalled()) {
            return null;
        }
        $abzug = $discovery->dump();
        if (!$abzug['ok']) {
            return null;
        }

        return self::matches((string) $abzug['dump'], $namen);
    }

    /**
     * Null, wenn der Abzug keine Dateigrenzen nennt (nur nginx -T tut das).
     *
     * @param list<string> $namen
     * @return list<string>|null
     */
    public static function matches(string $dump, array $namen): ?array
    {
        if (preg_match('/^# configuration file \//m', $dump) !== 1) {
            return null;
        }
        $teile = preg_split('/^# configuration file (\/[^\r\n]+?):\h*$/m', $dump, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $dateien = [];
        for ($i = 1; $i + 1 < count($teile); $i += 2) {
            if (str_contains($teile[$i + 1], VhostManager::MARKER)) {
                continue;
            }
            foreach ($namen as $name) {
                $muster = '/^\s*(server_name|ServerName|ServerAlias)\b[^;\n]*(?<=\s)' . preg_quote($name, '/') . '(?=[\s;]|$)/mi';
                if (preg_match($muster, $teile[$i + 1]) === 1) {
                    $dateien[] = $teile[$i];
                    break;
                }
            }
        }

        return array_values(array_unique($dateien));
    }
}
