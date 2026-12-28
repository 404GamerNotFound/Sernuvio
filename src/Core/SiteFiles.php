<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\UsageRepository;

/**
 * Dateien einer Webseite, egal wo sie liegt: im Dokumentenverzeichnis dieses Servers, in einer
 * bereitgestellten Webseite oder auf einem Hosting-Knoten. Gemeinsam für beide Dateimanager der
 * Oberfläche und die REST-API. Wer die Webseite sehen darf, prüft der Aufrufer.
 */
final class SiteFiles
{
    public const CHANGES = ['create-file', 'create-directory', 'save', 'delete', 'rename', 'upload', 'unzip'];

    /** Bereitgestellt über den Hosting-Weg (hier oder auf einem Knoten)? */
    public static function hosted(array $site): bool
    {
        return HostedSite::validKey($site['hosting_key'] ?? null);
    }

    /**
     * Lesen (`list`, `read`, `usage`, `download`) oder eine einzelne Änderung ohne Quotenprüfung.
     *
     * @return array<string, mixed>
     */
    public static function request(array $site, string $operation, array $input = []): array
    {
        if ($site['hosting_server_id'] !== null) {
            return ClusterHosting::request($site, $operation, $input);
        }
        if (self::hosted($site)) {
            return HostedFiles::perform($site, $operation, $input);
        }
        if (!FileManager::isEnabled()) {
            throw new RuntimeException(t('files.disabled'));
        }

        return HostedFiles::apply(new FileManager((string) $site['document_root']), $operation, $input);
    }

    /**
     * Eine Änderung samt Quote. Nur der Zuwachs zählt: kleiner speichern geht auch über der Grenze.
     *
     * @return array<string, mixed> beim Entpacken `files` und `skipped`, sonst leer
     */
    public static function change(array $site, string $operation, array $input): array
    {
        if (!in_array($operation, self::CHANGES, true)) {
            throw new RuntimeException(t('hosting.invalid_request'));
        }
        $growth = 0;
        if ($operation === 'save') {
            $old = self::request($site, 'read', ['path' => $input['path'] ?? ''])['content'] ?? '';
            // Wer die Datei vor einer Weile geöffnet hat, soll fremde Änderungen nicht überschreiben
            if (isset($input['hash']) && !hash_equals(sha1((string) $old), (string) $input['hash'])) {
                throw new RuntimeException(t('files.changed_meanwhile'));
            }
            unset($input['hash']);
            $growth = max(0, strlen((string) ($input['content'] ?? '')) - strlen((string) $old));
        } elseif ($operation === 'upload') {
            $growth = strlen((string) base64_decode((string) ($input['contents'] ?? ''), true));
        }
        if ($operation === 'unzip') {
            $growth = (int) (self::request($site, 'inspect-zip', ['path' => $input['path'] ?? ''])['growth'] ?? 0);
        }
        if ($growth > 0) {
            if (self::hosted($site)) {
                self::refreshUsage($site);
            }
            $limit = PlanManager::withQuota($site, 'disk', $growth);
            if ($limit !== '') {
                throw new RuntimeException($limit);
            }
        }
        $ergebnis = self::request($site, $operation, $input);
        if (self::hosted($site)) {
            self::refreshUsage($site);
        }

        return $ergebnis;
    }

    /** Meldung nach dem Entpacken. @param array<string, mixed> $ergebnis */
    public static function unzipped(array $ergebnis): string
    {
        $text = t('zip.extracted', ['count' => (int) ($ergebnis['files'] ?? 0)]);

        return (int) ($ergebnis['skipped'] ?? 0) === 0 ? $text : $text . ' ' . t('zip.skipped', ['count' => (int) $ergebnis['skipped']]);
    }

    private static function refreshUsage(array $site): void
    {
        $usage = self::request($site, 'usage');
        $repository = new UsageRepository();
        $id = (int) $site['id'];
        $repository->store($id, array_replace($repository->find($id) ?? [], [
            'disk_bytes' => (int) $usage['bytes'], 'disk_files' => (int) $usage['files'],
            'measured_at' => date('Y-m-d H:i:s'),
        ]));
    }
}
