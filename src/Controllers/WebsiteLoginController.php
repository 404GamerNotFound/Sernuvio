<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\App;
use Sernuvio\Core\Auth;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\Role;
use Sernuvio\Core\WebsiteLogin;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteLoginRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Der Anmeldedienst einer Webseite, eingerichtet in der Oberfläche.
 *
 * Nur für Administratoren. Wer den Dienst einer Webseite einrichtet,
 * entscheidet, welche Konten des Panels sich dort anmelden können — das ist
 * eine Entscheidung über fremde Konten, nicht über eine eigene Webseite.
 *
 * Das Verfahren selbst steht im OpenIdController.
 */
final class WebsiteLoginController
{
    /** Den Dienst für eine Webseite einrichten. */
    public function store(array $params = []): void
    {
        [$website, $repository] = $this->open($params);
        $websiteId = (int) $website['id'];
        $back = $this->back($websiteId);

        if ($repository->forWebsite($websiteId) !== null) {
            Flash::set('error', t('flash.login_server_exists'));
            Response::redirect($back);
        }

        $adressen = $this->readRedirectUris();
        if ($adressen === null) {
            Response::redirect($back);
        }

        $geheimnis = WebsiteLogin::newSecret();
        $clientRowId = $repository->create(
            $websiteId,
            WebsiteLogin::newClientId(),
            WebsiteLogin::hashSecret($geheimnis),
            implode("\n", $adressen),
            $this->readAccess()
        );

        $this->saveMembers($repository, $clientRowId);
        WebsiteLogin::showSecretOnce($clientRowId, $geheimnis);

        // Beim Einrichten entsteht der Schlüssel, mit dem die Anmeldescheine
        // signiert werden. Hier, nicht bei der ersten Anmeldung: dort wäre es
        // eine Sekunde Rechenzeit mitten im Anmeldevorgang eines Besuchers.
        try {
            WebsiteLogin::privateKey();
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }

        Flash::set('success', t('flash.login_server_created', ['domain' => (string) $website['domain']]));
        Response::redirect($back);
    }

    /** Rücksprungadressen, Zugang und Freigaben ändern. */
    public function update(array $params = []): void
    {
        [$website, $repository, $client] = $this->openClient($params);
        $back = $this->back((int) $website['id']);

        $adressen = $this->readRedirectUris();
        if ($adressen === null) {
            Response::redirect($back);
        }

        $zugang = $this->readAccess();
        $repository->update((int) $client['id'], implode("\n", $adressen), $zugang, Input::bool('enabled'));
        $this->saveMembers($repository, (int) $client['id']);

        // Wer den Zugang einschränkt, will nicht, dass die bisher Angemeldeten
        // weiterlaufen. Geprüft wird bei jedem Abruf der Kontoangaben erneut,
        // aber der Anmeldeschein in der Webseite gilt bis zu seinem Ablauf.
        if ($zugang !== (string) $client['access'] || !Input::bool('enabled')) {
            $repository->revokeTokens((int) $client['id']);
        }

        Flash::set('success', t('flash.login_server_updated'));
        Response::redirect($back);
    }

    /** Ein neues Geheimnis ausstellen. Das alte gilt sofort nicht mehr. */
    public function secret(array $params = []): void
    {
        [$website, $repository, $client] = $this->openClient($params);

        $geheimnis = WebsiteLogin::newSecret();
        $repository->setSecret((int) $client['id'], WebsiteLogin::hashSecret($geheimnis));
        WebsiteLogin::showSecretOnce((int) $client['id'], $geheimnis);

        Flash::set('success', t('flash.login_server_secret'));
        Response::redirect($this->back((int) $website['id']));
    }

    /** Laufende Anmeldungen beenden und Zustimmungen zurücknehmen. */
    public function revoke(array $params = []): void
    {
        [$website, $repository, $client] = $this->openClient($params);

        $anzahl = $repository->revokeTokens((int) $client['id']);
        $repository->forgetConsent((int) $client['id']);

        Flash::set('success', t('flash.login_server_revoked', ['count' => $anzahl]));
        Response::redirect($this->back((int) $website['id']));
    }

    /** Den Dienst abschaffen. */
    public function destroy(array $params = []): void
    {
        [$website, $repository, $client] = $this->openClient($params);

        $repository->delete((int) $client['id']);

        Flash::set('success', t('flash.login_server_deleted', ['domain' => (string) $website['domain']]));
        Response::redirect($this->back((int) $website['id']));
    }

    // --- Innereien ---------------------------------------------------------

    private function back(int $websiteId): string
    {
        return '/websites/' . $websiteId . '#sv-login';
    }

    /**
     * Die Rücksprungadressen aus dem Formular, geprüft.
     *
     * Liefert null, wenn eine Adresse nicht taugt; die Meldung steht dann
     * schon bereit.
     *
     * @return list<string>|null
     */
    private function readRedirectUris(): ?array
    {
        $adressen = WebsiteLogin::parseRedirectUris(Input::raw('redirect_uris'));
        $grenze = max(1, (int) App::config('login_server.max_redirect_uris', 10));

        if ($adressen === []) {
            Flash::set('error', t('flash.login_server_no_redirect'));

            return null;
        }

        if (count($adressen) > $grenze) {
            Flash::set('error', t('flash.login_server_too_many', ['count' => $grenze]));

            return null;
        }

        foreach ($adressen as $adresse) {
            if (!WebsiteLogin::isValidRedirectUri($adresse)) {
                Flash::set('error', t('flash.login_server_redirect_invalid', ['uri' => $adresse]));

                return null;
            }
        }

        return $adressen;
    }

    private function readAccess(): string
    {
        // Der Kunde richtet den Dienst für **sein** Konto ein, nicht für
        // fremde. `all` hieße: jeder im Panel darf sich an seiner Anwendung
        // anmelden, `admins` hieße: die Betreiber dieses Servers. Beides mag
        // ein Administrator entscheiden, der Kunde entscheidet es nicht —
        // deshalb bleibt für ihn nur die namentliche Liste, und in der steht
        // er selbst.
        if (!Auth::isAdmin()) {
            return 'list';
        }

        $zugang = Input::text('access');

        return in_array($zugang, ['all', 'admins', 'list'], true) ? $zugang : 'admins';
    }

    /**
     * Die namentliche Freigabe speichern.
     *
     * Eingetragen wird nur, was es als Konto gibt. Ohne diese Prüfung stünden
     * in der Tabelle Kennungen, die niemandem gehören — und ein später neu
     * angelegtes Konto bekäme mit derselben Kennung still einen Zugang.
     */
    private function saveMembers(WebsiteLoginRepository $repository, int $clientRowId): void
    {
        // Für den Kunden ist die Liste nicht wählbar: sie enthält ihn, und
        // sonst niemanden. Ohne diese Zeile könnte er fremden Konten den
        // Zugang zu seiner Anwendung geben — und das wäre keine Einstellung
        // seiner Webseite mehr, sondern eine über andere Leute.
        if (!Auth::isAdmin()) {
            $eigenes = Auth::user();
            $repository->replaceMembers($clientRowId, $eigenes === null ? [] : [(int) $eigenes['id']]);

            return;
        }

        $gewaehlt = $_POST['members'] ?? [];
        if (!is_array($gewaehlt)) {
            $gewaehlt = [];
        }

        $vorhanden = [];
        foreach ((new UserRepository())->all() as $konto) {
            $vorhanden[(int) $konto['id']] = true;
        }

        $ids = [];
        foreach ($gewaehlt as $wert) {
            $id = is_scalar($wert) ? (int) $wert : 0;
            if ($id > 0 && isset($vorhanden[$id])) {
                $ids[] = $id;
            }
        }

        $repository->replaceMembers($clientRowId, $ids);
    }

    /** @return array{0: array<string, mixed>, 1: WebsiteLoginRepository} */
    private function open(array $params): array
    {
        if (!WebsiteLogin::isEnabled()) {
            Flash::set('error', t('flash.login_server_off'));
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
        if (!FeatureAccess::canOperate($website, 'login_server')) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        return [$website, new WebsiteLoginRepository()];
    }

    /** @return array{0: array<string, mixed>, 1: WebsiteLoginRepository, 2: array<string, mixed>} */
    private function openClient(array $params): array
    {
        [$website, $repository] = $this->open($params);
        $client = $repository->forWebsite((int) $website['id']);

        if ($client === null) {
            Flash::set('error', t('flash.login_server_missing'));
            Response::redirect($this->back((int) $website['id']));
        }

        return [$website, $repository, $client];
    }

    /**
     * Die Angaben für den Reiter in der Webseitenansicht.
     *
     * @param array<string, mixed> $website
     * @return array<string, mixed>
     */
    public static function panelData(array $website): array
    {
        $repository = new WebsiteLoginRepository();
        $client = $repository->forWebsite((int) $website['id']);
        $clientRowId = $client === null ? 0 : (int) $client['id'];

        $konten = [];
        foreach ((new UserRepository())->all() as $konto) {
            $konten[] = [
                'id' => (int) $konto['id'],
                'name' => (string) $konto['name'],
                'email' => (string) $konto['email'],
                'is_admin' => Role::isAdmin((string) $konto['role']),
            ];
        }

        return [
            'client' => $client,
            'members' => $clientRowId === 0 ? [] : $repository->members($clientRowId),
            'users' => $konten,
            'sessions' => $clientRowId === 0 ? 0 : $repository->countTokens($clientRowId),
            'secret' => $clientRowId === 0 ? '' : WebsiteLogin::takeSecret($clientRowId),
            'issuer' => WebsiteLogin::issuer(),
            'discovery' => WebsiteLogin::issuer() . '/.well-known/openid-configuration',
            'can_issue' => WebsiteLogin::canIssue(),
        ];
    }
}
