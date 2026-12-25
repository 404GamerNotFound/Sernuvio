<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\ProtectionRepository;

/**
 * Geschützte Verzeichnisse für Webseiten auf einem Hosting-Knoten.
 *
 * Passwortdateien und Server-Block liegen auf dem Knoten; dort wird auch
 * gehasht. Das Passwort reist im Klartext durch die signierte, an den
 * TLS-Schlüssel gebundene Leitung und wird auf dem Knoten nirgends abgelegt
 * außer als Hash. Hashes reisen nie zurück.
 */
final class HostedProtection
{
    public const OPERATIONS = ['protect-status', 'protect-store', 'protect-realm', 'protect-delete',
        'protect-user-add', 'protect-user-password', 'protect-user-delete'];

    // --- Knoten ---------------------------------------------------------

    /** @return array<string, mixed> */
    public static function perform(array $site, string $operation, array $input): array
    {
        if (!ProtectionManager::isEnabled()) {
            throw new RuntimeException(t('flash.protection_off'));
        }
        if ($site['status'] !== 'active') {
            throw new RuntimeException(t('hosting.feature_pending'));
        }
        $id = (int) $site['id'];
        $repository = new ProtectionRepository();
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';
        $notice = '';

        switch ($operation) {
            case 'protect-status':
                return self::snapshot($site, $repository);
            case 'protect-store':
                $path = ProtectionManager::normalize($text('path'));
                $realm = trim($text('realm')) === '' ? t('protection.default_realm') : trim($text('realm'));
                if (!ProtectionManager::isValidPath($path)) {
                    throw new RuntimeException(t('flash.protection_path_invalid'));
                }
                if (!ProtectionManager::isValidRealm($realm)) {
                    throw new RuntimeException(t('flash.protection_realm_invalid'));
                }
                self::assertUser($text('username'), $text('password'));
                $limit = max(1, (int) App::config('protection.max_per_website', 20));
                if ($repository->countForWebsite($id) >= $limit) {
                    throw new RuntimeException(t('flash.protection_limit', ['count' => $limit]));
                }
                if ($repository->findByPath($id, $path) !== null) {
                    throw new RuntimeException(t('flash.protection_exists'));
                }
                $dir = $repository->create($id, $path, $realm);
                $repository->addUser($dir, $text('username'), ProtectionManager::hash($text('password')));
                break;
            case 'protect-realm':
                $dir = self::dir($repository, $id, $input);
                $realm = trim($text('realm'));
                if (!ProtectionManager::isValidRealm($realm)) {
                    throw new RuntimeException(t('flash.protection_realm_invalid'));
                }
                $repository->updateRealm((int) $dir['id'], $realm);
                break;
            case 'protect-delete':
                $dir = self::dir($repository, $id, $input);
                $repository->delete((int) $dir['id']);
                (new ProtectionManager())->removeFile((string) $site['domain'], (int) $dir['id']);
                break;
            case 'protect-user-add':
                $dir = self::dir($repository, $id, $input);
                self::assertUser($text('username'), $text('password'));
                if ($repository->userExists((int) $dir['id'], $text('username'))) {
                    throw new RuntimeException(t('flash.protection_user_exists'));
                }
                $repository->addUser((int) $dir['id'], $text('username'), ProtectionManager::hash($text('password')));
                break;
            case 'protect-user-password':
                $dir = self::dir($repository, $id, $input);
                $user = self::user($repository, $dir, $input);
                self::assertUser((string) $user['username'], $text('password'));
                $repository->setPassword((int) $user['id'], ProtectionManager::hash($text('password')));
                break;
            case 'protect-user-delete':
                $dir = self::dir($repository, $id, $input);
                $repository->deleteUser((int) self::user($repository, $dir, $input)['id']);
                // Ohne Benutzer ist es kein Schutz mehr, sondern eine Mauer
                if ($repository->users((int) $dir['id']) === []) {
                    $repository->delete((int) $dir['id']);
                    (new ProtectionManager())->removeFile((string) $site['domain'], (int) $dir['id']);
                    $notice = t('flash.protection_last_user', ['path' => (string) $dir['path']]);
                }
                break;
            default:
                throw new RuntimeException(t('hosting.invalid_request'));
        }

        $warning = self::refresh($site, $repository);

        return self::snapshot($site, $repository) + ['warning' => $warning, 'notice' => $notice];
    }

    /**
     * Passwortdateien schreiben und den Server-Block anwenden. Dasselbe wie
     * ProtectionController::refresh(). Ein Fehler beim Anwenden ist eine
     * Warnung, keine Ausnahme: der Eintrag ist gespeichert und lässt sich mit
     * dem nächsten Anwenden nachziehen.
     */
    public static function refresh(array $site, ProtectionRepository $repository): string
    {
        try {
            $manager = new ProtectionManager();
            foreach ($repository->withUsers((int) $site['id']) as $dir) {
                $manager->writeFile((string) $site['domain'], (int) $dir['id'], $dir['users']);
            }

            return self::applyVhost($site);
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    /** Server-Block neu schreiben und anwenden. Leer heißt: geklappt. */
    public static function applyVhost(array $site): string
    {
        if (!(bool) $site['vhost_managed']) {
            return '';
        }
        try {
            $vhost = new VhostManager();
            $vhost->write($site);
            $result = $vhost->apply();

            return $result['ok'] ? '' : trim(t('flash.vhost_failed') . "\n" . mb_substr($result['output'], 0, 2000));
        } catch (RuntimeException $error) {
            return $error->getMessage();
        }
    }

    /** @return array<string, mixed> */
    public static function snapshot(array $site, ProtectionRepository $repository): array
    {
        $root = rtrim((string) $site['document_root'], '/');
        $dirs = [];
        foreach ($repository->withUsers((int) $site['id']) as $dir) {
            $path = (string) $dir['path'];
            $dirs[] = [
                'id' => (int) $dir['id'], 'path' => $path, 'realm' => (string) $dir['realm'],
                'exists' => is_dir($path === '/' ? $root : $root . $path),
                // Nur Kennung und Name, nie der Hash
                'users' => array_map(static fn (array $user): array => ['id' => (int) $user['id'],
                    'username' => (string) $user['username']], $dir['users']),
            ];
        }

        return ['dirs' => $dirs, 'limit' => max(1, (int) App::config('protection.max_per_website', 20))];
    }

    private static function assertUser(string $username, string $password): void
    {
        if (!ProtectionManager::isValidUsername($username)) {
            throw new RuntimeException(t('flash.protection_user_invalid'));
        }
        if (!ProtectionManager::isValidPassword($password)) {
            throw new RuntimeException(t('flash.protection_password_short',
                ['count' => (int) App::config('protection.min_password_length', 6)]));
        }
    }

    /** @return array<string, mixed> */
    private static function dir(ProtectionRepository $repository, int $websiteId, array $input): array
    {
        $dir = is_int($input['dir'] ?? null) ? $repository->find($input['dir']) : null;
        if ($dir === null || (int) $dir['website_id'] !== $websiteId) {
            throw new RuntimeException(t('flash.protection_missing'));
        }

        return $dir;
    }

    /** @return array<string, mixed> */
    private static function user(ProtectionRepository $repository, array $dir, array $input): array
    {
        $user = is_int($input['user'] ?? null) ? $repository->findUser($input['user']) : null;
        if ($user === null || (int) $user['dir_id'] !== (int) $dir['id']) {
            throw new RuntimeException(t('flash.protection_user_missing'));
        }

        return $user;
    }

    // --- Hauptserver ----------------------------------------------------

    /** Für protected/panel.php. @return array{dirs: list<array<string, mixed>>, limit: int} */
    public static function normalize(array $data): array
    {
        $dirs = [];
        foreach (is_array($data['dirs'] ?? null) ? $data['dirs'] : [] as $dir) {
            if (!is_array($dir) || !is_int($dir['id'] ?? null) || !is_string($dir['path'] ?? null)) {
                continue;
            }
            $users = [];
            foreach (is_array($dir['users'] ?? null) ? $dir['users'] : [] as $user) {
                if (is_array($user) && is_int($user['id'] ?? null) && is_string($user['username'] ?? null)) {
                    $users[] = ['id' => $user['id'], 'username' => $user['username']];
                }
            }
            $dirs[] = ['id' => $dir['id'], 'path' => $dir['path'],
                'realm' => is_string($dir['realm'] ?? null) ? $dir['realm'] : '',
                'exists' => ($dir['exists'] ?? false) === true, 'users' => $users];
        }

        return ['dirs' => $dirs, 'limit' => is_int($data['limit'] ?? null) ? max(1, $data['limit']) : 20];
    }
}
