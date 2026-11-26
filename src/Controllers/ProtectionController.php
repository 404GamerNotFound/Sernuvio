<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\App;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\ProtectionManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\VhostManager;
use Sernuvio\Repositories\ProtectionRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Geschützte Verzeichnisse einer Webseite.
 *
 * Nur für Administratoren: jede Änderung schreibt die Webserver-Konfiguration
 * neu und lässt sie anwenden. Wer das darf, kann den Webserver anhalten —
 * das ist nichts für einen Benutzer, dem nur eine Webseite zugeordnet ist.
 */
final class ProtectionController
{
    /** Ein Verzeichnis unter Schutz stellen, mit dem ersten Benutzer. */
    public function store(array $params = []): void
    {
        [$website, $repository] = $this->open($params);
        $websiteId = (int) $website['id'];
        $back = $this->back($websiteId);

        $pfad = ProtectionManager::normalize(Input::text('path'));
        $realm = trim(Input::text('realm'));
        $benutzer = Input::text('username');
        $passwort = Input::raw('password');

        if ($realm === '') {
            $realm = t('protection.default_realm');
        }

        $problem = $this->check($pfad, $realm, $benutzer, $passwort);

        if ($problem !== '') {
            Flash::set('error', $problem);
            Response::redirect($back);
        }

        $grenze = max(1, (int) App::config('protection.max_per_website', 20));

        if ($repository->countForWebsite($websiteId) >= $grenze) {
            Flash::set('error', t('flash.protection_limit', ['count' => $grenze]));
            Response::redirect($back);
        }

        if ($repository->findByPath($websiteId, $pfad) !== null) {
            Flash::set('error', t('flash.protection_exists'));
            Response::redirect($back);
        }

        $dirId = $repository->create($websiteId, $pfad, $realm);
        $repository->addUser($dirId, $benutzer, ProtectionManager::hash($passwort));

        Flash::set('success', t('flash.protection_created', ['path' => $pfad]));
        $this->refresh($website, $repository);
        Response::redirect($back);
    }

    /** Den Text im Anmeldefenster ändern. */
    public function update(array $params = []): void
    {
        [$website, $repository, $dir] = $this->openDir($params);
        $realm = trim(Input::text('realm'));

        if (!ProtectionManager::isValidRealm($realm)) {
            Flash::set('error', t('flash.protection_realm_invalid'));
            Response::redirect($this->back((int) $website['id']));
        }

        $repository->updateRealm((int) $dir['id'], $realm);
        Flash::set('success', t('flash.protection_updated'));

        $this->refresh($website, $repository);
        Response::redirect($this->back((int) $website['id']));
    }

    /** Schutz aufheben. */
    public function destroy(array $params = []): void
    {
        [$website, $repository, $dir] = $this->openDir($params);

        $repository->delete((int) $dir['id']);
        (new ProtectionManager())->removeFile((string) $website['domain'], (int) $dir['id']);

        Flash::set('success', t('flash.protection_deleted', ['path' => (string) $dir['path']]));

        $this->refresh($website, $repository);
        Response::redirect($this->back((int) $website['id']));
    }

    /** Einen weiteren Benutzer eintragen. */
    public function addUser(array $params = []): void
    {
        [$website, $repository, $dir] = $this->openDir($params);
        $back = $this->back((int) $website['id']);

        $benutzer = Input::text('username');
        $passwort = Input::raw('password');

        if (!ProtectionManager::isValidUsername($benutzer)) {
            Flash::set('error', t('flash.protection_user_invalid'));
            Response::redirect($back);
        }

        if (!ProtectionManager::isValidPassword($passwort)) {
            Flash::set('error', t('flash.protection_password_short', [
                'count' => (int) App::config('protection.min_password_length', 6),
            ]));
            Response::redirect($back);
        }

        if ($repository->userExists((int) $dir['id'], $benutzer)) {
            Flash::set('error', t('flash.protection_user_exists'));
            Response::redirect($back);
        }

        $repository->addUser((int) $dir['id'], $benutzer, ProtectionManager::hash($passwort));
        Flash::set('success', t('flash.protection_user_added', ['name' => $benutzer]));

        $this->refresh($website, $repository);
        Response::redirect($back);
    }

    /** Passwort eines Benutzers neu setzen. */
    public function password(array $params = []): void
    {
        [$website, $repository, $dir] = $this->openDir($params);
        $back = $this->back((int) $website['id']);
        $user = $this->user($repository, $dir, $params, $back);

        $passwort = Input::raw('password');

        if (!ProtectionManager::isValidPassword($passwort)) {
            Flash::set('error', t('flash.protection_password_short', [
                'count' => (int) App::config('protection.min_password_length', 6),
            ]));
            Response::redirect($back);
        }

        $repository->setPassword((int) $user['id'], ProtectionManager::hash($passwort));
        Flash::set('success', t('flash.protection_password_changed', [
            'name' => (string) $user['username'],
        ]));

        $this->refresh($website, $repository);
        Response::redirect($back);
    }

    /** Einen Benutzer entfernen. */
    public function destroyUser(array $params = []): void
    {
        [$website, $repository, $dir] = $this->openDir($params);
        $back = $this->back((int) $website['id']);
        $user = $this->user($repository, $dir, $params, $back);

        $repository->deleteUser((int) $user['id']);
        Flash::set('success', t('flash.protection_user_deleted', [
            'name' => (string) $user['username'],
        ]));

        // Ohne Benutzer kommt niemand mehr hinein — das ist kein Schutz
        // mehr, sondern eine Mauer. Dann lieber den Schutz ganz aufheben.
        if ($repository->users((int) $dir['id']) === []) {
            $repository->delete((int) $dir['id']);
            (new ProtectionManager())->removeFile((string) $website['domain'], (int) $dir['id']);
            Flash::set('success', t('flash.protection_last_user', ['path' => (string) $dir['path']]));
        }

        $this->refresh($website, $repository);
        Response::redirect($back);
    }

    // --- Innereien ---------------------------------------------------------

    private function back(int $websiteId): string
    {
        return '/websites/' . $websiteId . '#sv-protected';
    }

    private function check(string $pfad, string $realm, string $benutzer, string $passwort): string
    {
        if (!ProtectionManager::isValidPath($pfad)) {
            return t('flash.protection_path_invalid');
        }

        if (!ProtectionManager::isValidRealm($realm)) {
            return t('flash.protection_realm_invalid');
        }

        if (!ProtectionManager::isValidUsername($benutzer)) {
            return t('flash.protection_user_invalid');
        }

        if (!ProtectionManager::isValidPassword($passwort)) {
            return t('flash.protection_password_short', [
                'count' => (int) App::config('protection.min_password_length', 6),
            ]);
        }

        return '';
    }

    /**
     * Passwortdateien neu schreiben und die Webserver-Konfiguration anwenden.
     * Ohne diesen Schritt stünde der Schutz in der Datenbank und sonst nirgends.
     *
     * @param array<string, mixed> $website
     */
    private function refresh(array $website, ProtectionRepository $repository): void
    {
        $manager = new ProtectionManager();
        $domain = (string) $website['domain'];

        try {
            foreach ($repository->withUsers((int) $website['id']) as $dir) {
                $manager->writeFile($domain, (int) $dir['id'], $dir['users']);
            }

            $vhost = new VhostManager();
            $vhost->write($website);
            $ergebnis = $vhost->apply();

            if (!$ergebnis['ok']) {
                Flash::set('error', t('flash.vhost_failed'));

                if ($ergebnis['output'] !== '') {
                    Flash::set('output', mb_substr($ergebnis['output'], 0, 2000));
                }
            }
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
    }

    /** @return array{0: array<string, mixed>, 1: ProtectionRepository} */
    private function open(array $params): array
    {
        if (!ProtectionManager::isEnabled()) {
            Flash::set('error', t('flash.protection_off'));
            Response::redirect('/websites');
        }

        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        if ($website === null) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        // Besitz und Freischaltung — die Prüfung, die früher die Route
        // getragen hat (`admin: true`). Sie steht jetzt hier, weil nur an
        // dieser Stelle beides bekannt ist: wer fragt und worüber.
        if (!FeatureAccess::canOperate($website, 'protection')) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        return [$website, new ProtectionRepository()];
    }

    /** @return array{0: array<string, mixed>, 1: ProtectionRepository, 2: array<string, mixed>} */
    private function openDir(array $params): array
    {
        [$website, $repository] = $this->open($params);
        $dir = $repository->find((int) ($params['dir'] ?? 0));

        if ($dir === null || (int) $dir['website_id'] !== (int) $website['id']) {
            Flash::set('error', t('flash.protection_missing'));
            Response::redirect($this->back((int) $website['id']));
        }

        return [$website, $repository, $dir];
    }

    /** @return array<string, mixed> */
    private function user(ProtectionRepository $repository, array $dir, array $params, string $back): array
    {
        $user = $repository->findUser((int) ($params['user'] ?? 0));

        if ($user === null || (int) $user['dir_id'] !== (int) $dir['id']) {
            Flash::set('error', t('flash.protection_user_missing'));
            Response::redirect($back);
        }

        return $user;
    }
}
