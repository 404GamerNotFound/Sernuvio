<?php

declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\CustomerAccess;
use Sernuvio\Core\Crypto;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\MailManager;
use Sernuvio\Core\MailQuota;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\MailRepository;
use Sernuvio\Repositories\OwnershipRepository;

/**
 * Mail-Domains, Konten und Aliase. Administratoren verwalten alle Domains. Kunden nur die
 * Domains ihrer Webseiten, und nur mit der Funktion »mail«.
 */
final class MailController
{
    public function index(array $params = []): void
    {
        if (!CustomerAccess::may('mail')) {
            Flash::set('error', t('mail.no_access'));
            Response::redirect('/');
        }
        $repo = new MailRepository();
        $domains = $this->visibleDomains($repo);
        // Kunden sehen ihr Mail-Kontingent; Administratoren haben keins
        $ich = Auth::user() ?? [];
        $eigenes = Auth::isAdmin() ? [] : MailQuota::state($ich);
        $grenzen = Auth::isAdmin() ? [] : MailQuota::limit($ich, (new \Sernuvio\Core\PlanManager())->planOf($ich));
        $eigeneIds = array_map(static fn (array $d): int => (int) $d['id'], $domains);
        $eigeneNamen = array_map(static fn (array $d): string => (string) $d['domain'], $domains);
        $dkim = [];
        foreach ($domains as $domain) {
            $dkim[(int) $domain['id']] = (string) $domain['dkim_public'] === ''
                ? ''
                : MailManager::dkimRecord((string) $domain['dkim_public']);
        }

        View::render('mail/index', [
            'title' => t('mail.title'),
            'breadcrumb' => [['label' => t('mail.title')]],
            'domains' => $domains,
            'konten' => array_values(array_filter($repo->accounts(), static fn (array $k): bool => in_array((int) $k['domain_id'], $eigeneIds, true))),
            'aliase' => array_values(array_filter($repo->aliases(), static fn (array $a): bool => in_array((int) $a['domain_id'], $eigeneIds, true))),
            'dkim' => $dkim,
            'helperVorhanden' => is_file('/usr/local/sbin/' . MailManager::HELPER),
            'vorschlaege' => MailManager::candidates(
                (new OwnershipRepository())->websiteNames(Auth::isAdmin() ? null : CustomerAccess::userId()),
                array_map(static fn (array $d): string => (string) $d['domain'], $repo->domains())
            ),
            'minPasswort' => MailManager::MIN_PASSWORD,
            'webmail' => is_file('/opt/sernuvio-webmail/current/public_html/index.php'),
            'verbrauch' => MailManager::usage(),
            'darfKontingent' => Auth::isAdmin() || MailQuota::limited($grenzen),
            'kontingent' => $eigenes,
            'grenzen' => $grenzen,
        ]);
    }

    public function dkimStatus(array $params = []): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if (!CustomerAccess::may('mail')) {
            http_response_code(403);
            echo '{}';
            return;
        }

        $domains = $this->visibleDomains(new MailRepository());
        session_write_close();

        $results = [];
        $deadline = microtime(true) + 8;
        foreach ($domains as $domain) {
            if ((string) $domain['dkim_public'] === '') {
                continue;
            }
            $status = microtime(true) < $deadline
                ? MailManager::dkimDnsStatus((string) $domain['domain'], (string) $domain['dkim_selector'], (string) $domain['dkim_public'])
                : 'unavailable';
            $results[(int) $domain['id']] = match ($status) {
                'verified' => ['tone' => 'success', 'text' => t('mail.dkim_verified')],
                'missing' => ['tone' => 'secondary', 'text' => t('mail.dkim_missing')],
                'mismatch' => ['tone' => 'warning', 'text' => t('mail.dkim_mismatch')],
                default => ['tone' => 'secondary', 'text' => t('mail.dkim_unavailable')],
            };
        }

        echo json_encode((object) $results, JSON_THROW_ON_ERROR);
    }

    public function addDomain(array $params = []): void
    {
        $domain = MailManager::domain(Input::text('domain'));
        $repo = new MailRepository();
        if ($domain === null) {
            Flash::set('error', t('mail.invalid_domain'));
            Response::redirect('/mail');
        }
        $this->erlaubt($domain);
        if ($repo->findDomainByName($domain) !== null) {
            Flash::set('error', t('mail.domain_exists'));
            Response::redirect('/mail');
        }
        $this->anzahlPruefen($domain, 'max_mail_domains');

        try {
            $schluessel = MailManager::generateDkim();
            $repo->addDomain(
                $domain,
                MailManager::SELECTOR,
                $schluessel['public'],
                Crypto::encrypt($schluessel['private'])
            );
            AuditLog::record('mail_domain_added', $domain);
            $this->sync(t('mail.domain_added'));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect('/mail');
    }

    public function deleteDomain(array $params = []): void
    {
        $repo = new MailRepository();
        $domain = $repo->findDomain(Input::int('id'));
        if ($domain === null) {
            Flash::set('error', t('mail.not_found'));
            Response::redirect('/mail');
        }

        $this->erlaubt((string) $domain['domain']);
        $repo->deleteDomain((int) $domain['id']);
        AuditLog::record('mail_domain_deleted', (string) $domain['domain']);
        $this->sync(t('mail.domain_deleted'));
        Response::redirect('/mail');
    }

    public function addAccount(array $params = []): void
    {
        $repo = new MailRepository();
        $domain = $repo->findDomain(Input::int('domain_id'));
        $local = MailManager::localPart(Input::text('local_part'));
        $passwort = Input::raw('password');

        if ($domain === null || $local === null) {
            Flash::set('error', t('mail.invalid_address'));
            Response::redirect('/mail');
        }
        $this->erlaubt((string) $domain['domain']);
        if (!MailManager::validPassword($passwort)) {
            Flash::set('error', t('mail.invalid_password', ['min' => MailManager::MIN_PASSWORD]));
            Response::redirect('/mail');
        }
        if ($repo->findAccountAddress((int) $domain['id'], $local) !== null) {
            Flash::set('error', t('mail.account_exists'));
            Response::redirect('/mail');
        }
        if ($repo->findAliasAddress((int) $domain['id'], $local) !== null) {
            Flash::set('error', t('mail.alias_conflict'));
            Response::redirect('/mail');
        }

        // Kontingent des Kontos: Anzahl und Größe. Mit Speichergrenze bekommt jedes neue
        // Postfach eine Größe, sonst ließe sich der Speicher unbegrenzt überbuchen.
        $groesse = 0;
        $konto = MailQuota::accountFor((string) $domain['domain']);
        if ($konto !== null) {
            $belegt = MailQuota::usage((int) $konto['user']['id']);
            $this->abbrechenBei(MailQuota::countProblem('max_mailboxes', $konto['limits'], $belegt));
            $groesse = MailQuota::newMailboxSize($konto['limits'], $belegt);
            if ($groesse === null) {
                $this->abbrechenBei(['mail.quota_storage_full', ['free' => 0, 'limit' => $konto['limits']['max_mail_storage_mb']]]);
            }
        }

        $adresse = $local . '@' . $domain['domain'];
        $neu = $repo->addAccount((int) $domain['id'], $local, MailManager::hashPassword($passwort));
        if ($groesse > 0) {
            $repo->setMailboxSettings($neu, (int) $groesse, '', true);
        }
        AuditLog::record('mail_account_changed', $adresse);
        $this->sync(t('mail.account_saved'));
        Response::redirect('/mail');
    }

    public function deleteAccount(array $params = []): void
    {
        $repo = new MailRepository();
        $konto = $repo->findAccount(Input::int('id'));
        if ($konto === null) {
            Flash::set('error', t('mail.not_found'));
            Response::redirect('/mail');
        }

        $this->erlaubt($this->domainName($repo, (int) $konto['domain_id']));
        $repo->deleteAccount((int) $konto['id']);
        AuditLog::record('mail_account_changed', $konto['local_part'] . '@' . $this->domainName($repo, (int) $konto['domain_id']));
        $this->sync(t('mail.account_deleted'));
        Response::redirect('/mail');
    }

    /** Spamfilter, Catch-All und Weiterleitung einer Domain. */
    public function updateDomain(array $params = []): void
    {
        $repo = new MailRepository();
        $domain = $repo->findDomain(Input::int('id'));
        if ($domain === null) {
            Flash::set('error', t('mail.not_found'));
            Response::redirect('/mail');
        }
        $name = (string) $domain['domain'];
        $this->erlaubt($name);

        $weiter = MailManager::forwardTarget(Input::text('forward_to'), $name);
        if ($weiter === null) {
            Flash::set('error', t('mail.invalid_forward'));
            Response::redirect('/mail');
        }
        // Keine Schleife: das Ziel darf nicht seinerseits hierher weiterleiten
        if ($weiter !== '') {
            $ziel = $repo->findDomainByName($weiter);
            if ($ziel !== null && (string) $ziel['forward_to'] === $name) {
                Flash::set('error', t('mail.forward_loop'));
                Response::redirect('/mail');
            }
        }

        $catchAll = MailManager::catchAll(Input::text('catch_all'), $name, $repo->accountLocalParts((int) $domain['id']));
        if ($catchAll === null) {
            Flash::set('error', t('mail.invalid_catch_all'));
            Response::redirect('/mail');
        }

        $repo->updateDomainSettings((int) $domain['id'], Input::bool('spam_filter'), $catchAll, $weiter);
        AuditLog::record('mail_domain_changed', $name);
        $this->sync(t('mail.domain_saved'));
        Response::redirect('/mail');
    }

    /**
     * Kontingent und Weiterleitung eines Postfachs. Die Größe setzt der Administrator, oder der
     * Kunde selbst, wenn sein Paket Mail-Grenzen hat: dann nur innerhalb davon. Ohne Grenzen
     * könnte er sich sonst selbst unbegrenzt machen.
     */
    public function updateMailbox(array $params = []): void
    {
        $repo = new MailRepository();
        $konto = $repo->findAccount(Input::int('id'));
        if ($konto === null) {
            Flash::set('error', t('mail.not_found'));
            Response::redirect('/mail');
        }
        $domainName = $this->domainName($repo, (int) $konto['domain_id']);
        $this->erlaubt($domainName);
        $adresse = $konto['local_part'] . '@' . $domainName;

        $quelle = MailQuota::accountFor($domainName);
        $darf = Auth::isAdmin() || ($quelle !== null && MailQuota::limited($quelle['limits']));
        $alt = (int) $konto['quota_mb'];
        $kontingent = $darf ? MailManager::quotaMb(Input::text('quota_mb')) : $alt;
        if ($kontingent === null) {
            Flash::set('error', t('mail.invalid_quota', ['max' => MailManager::MAX_QUOTA_MB]));
            Response::redirect('/mail');
        }
        // Auch der Administrator bleibt im Paket des Kunden; mehr gibt es über die Grenzen am Benutzer
        if ($quelle !== null && $kontingent !== $alt) {
            $this->abbrechenBei(MailQuota::sizeProblem($kontingent, $alt, $quelle['limits'], MailQuota::usage((int) $quelle['user']['id'])));
        }
        $weiter = MailManager::mailboxForward(Input::text('forward_to'), $adresse);
        if ($weiter === null) {
            Flash::set('error', t('mail.invalid_mailbox_forward'));
            Response::redirect('/mail');
        }

        $repo->setMailboxSettings((int) $konto['id'], $kontingent, $weiter, Input::bool('forward_keep'));
        AuditLog::record('mail_account_changed', $adresse);
        $this->sync(t('mail.mailbox_saved'));
        Response::redirect('/mail');
    }

    /** Abwesenheitsnotiz eines Postfachs. Leerer Text schaltet sie ab. */
    public function updateVacation(array $params = []): void
    {
        $repo = new MailRepository();
        $konto = $repo->findAccount(Input::int('id'));
        if ($konto === null) {
            Flash::set('error', t('mail.not_found'));
            Response::redirect('/mail');
        }
        $domainName = $this->domainName($repo, (int) $konto['domain_id']);
        $this->erlaubt($domainName);

        $text = Input::bool('vacation_on') ? MailManager::vacationText(Input::raw('vacation_text')) : '';
        $betreff = MailManager::vacationSubject(Input::raw('vacation_subject'));
        if ($text === null || $betreff === null) {
            Flash::set('error', t('mail.invalid_vacation', ['max' => MailManager::MAX_VACATION_TEXT]));
            Response::redirect('/mail');
        }
        if (Input::bool('vacation_on') && $text === '') {
            Flash::set('error', t('mail.vacation_empty'));
            Response::redirect('/mail');
        }

        $repo->setVacation((int) $konto['id'], $betreff, $text);
        AuditLog::record('mail_account_changed', $konto['local_part'] . '@' . $domainName);
        $this->sync($text === '' ? t('mail.vacation_off') : t('mail.vacation_on'));
        Response::redirect('/mail');
    }

    public function addAlias(array $params = []): void
    {
        $repo = new MailRepository();
        $domain = $repo->findDomain(Input::int('domain_id'));
        $local = MailManager::localPart(Input::text('local_part'));
        $ziel = MailManager::destination(Input::text('destination'));

        if ($domain === null || $local === null) {
            Flash::set('error', t('mail.invalid_address'));
            Response::redirect('/mail');
        }
        $this->erlaubt((string) $domain['domain']);
        if ($ziel === null) {
            Flash::set('error', t('mail.invalid_destination'));
            Response::redirect('/mail');
        }
        $quelle = $local . '@' . $domain['domain'];
        if ($ziel === $quelle) {
            Flash::set('error', t('mail.alias_loop'));
            Response::redirect('/mail');
        }
        if ($repo->findAliasAddress((int) $domain['id'], $local) !== null
            || $repo->findAccountAddress((int) $domain['id'], $local) !== null) {
            Flash::set('error', t('mail.alias_exists'));
            Response::redirect('/mail');
        }
        $this->anzahlPruefen((string) $domain['domain'], 'max_mail_aliases');

        $repo->addAlias((int) $domain['id'], $local, $ziel);
        AuditLog::record('mail_alias_changed', $quelle);
        $this->sync(t('mail.alias_saved'));
        Response::redirect('/mail');
    }

    public function deleteAlias(array $params = []): void
    {
        $repo = new MailRepository();
        $alias = null;
        foreach ($repo->aliases() as $eintrag) {
            if ((int) $eintrag['id'] === Input::int('id')) {
                $alias = $eintrag;
            }
        }
        if ($alias === null) {
            Flash::set('error', t('mail.not_found'));
            Response::redirect('/mail');
        }

        $this->erlaubt((string) $alias['domain']);
        $repo->deleteAlias((int) $alias['id']);
        AuditLog::record('mail_alias_changed', $alias['local_part'] . '@' . $alias['domain']);
        $this->sync(t('mail.alias_deleted'));
        Response::redirect('/mail');
    }

    /**
     * Prüft Freischaltung und Eigentum, bevor etwas geschieht. Ein Fehler beendet die Anfrage.
     */
    private function erlaubt(string $domain): void
    {
        if (!CustomerAccess::may('mail')) {
            Flash::set('error', t('mail.no_access'));
            Response::redirect('/');
        }
        if (!CustomerAccess::ownsDomain($domain)) {
            Flash::set('error', t('mail.not_yours'));
            Response::redirect('/mail');
        }
    }

    /** Passt noch eine Domain, ein Postfach oder ein Alias ins Kontingent des Kontos dieser Domain? */
    private function anzahlPruefen(string $domain, string $feld): void
    {
        $konto = MailQuota::accountFor($domain);
        if ($konto !== null) {
            $this->abbrechenBei(MailQuota::countProblem($feld, $konto['limits'], MailQuota::usage((int) $konto['user']['id'])));
        }
    }

    /** @param array{0: string, 1: array<string, int|string>}|null $problem */
    private function abbrechenBei(?array $problem): void
    {
        if ($problem !== null) {
            Flash::set('error', t($problem[0], $problem[1]));
            Response::redirect('/mail');
        }
    }

    /** @return list<array<string, mixed>> */
    private function visibleDomains(MailRepository $repo): array
    {
        return array_values(array_filter(
            $repo->domains(),
            static fn (array $domain): bool => CustomerAccess::ownsDomain((string) $domain['domain'])
        ));
    }

    /** Gespeichert ist gespeichert; schlägt die Übergabe fehl, sagt die Meldung das. */
    private function sync(string $erfolg): void
    {
        try {
            MailManager::sync();
            Flash::set('success', $erfolg);
        } catch (RuntimeException $e) {
            Flash::set('error', t('mail.saved_not_applied') . ' ' . $e->getMessage());
        }
    }

    private function domainName(MailRepository $repo, int $id): string
    {
        $domain = $repo->findDomain($id);

        return $domain === null ? '' : (string) $domain['domain'];
    }
}
