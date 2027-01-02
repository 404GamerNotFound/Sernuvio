<?php

declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\CustomerAccess;
use Sernuvio\Core\Crypto;
use Sernuvio\Core\DomainProof;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\MailActions;
use Sernuvio\Core\MailManager;
use Sernuvio\Core\MailQuota;
use Sernuvio\Core\MailSetup;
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
            'listen' => array_values(array_filter($repo->lists(), static fn (array $l): bool => in_array((int) $l['domain_id'], $eigeneIds, true))),
            'dkim' => $dkim,
            'helperVorhanden' => is_file('/usr/local/sbin/' . MailManager::HELPER),
            'vorschlaege' => MailManager::candidates(
                (new OwnershipRepository())->websiteNames(Auth::isAdmin() ? null : CustomerAccess::userId()),
                array_map(static fn (array $d): string => (string) $d['domain'], $repo->domains())
            ),
            'minPasswort' => MailManager::MIN_PASSWORD,
            'webmail' => is_file('/opt/sernuvio-webmail/current/public_html/index.php'),
            'verbrauch' => MailManager::usage(),
            'versand' => MailManager::sending(),
            'uebernahmen' => MailManager::fetches(),
            'mailHost' => MailSetup::host(),
            'kalender' => self::calendarDomains(),
            'sendeVorgabe' => MailManager::defaultSendLimit(),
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

        try {
            MailActions::checkCount($domain, 'max_mail_domains');
            DomainProof::requireForMail($domain);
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
        $this->attempt(static fn (): string => MailActions::addAccount(
            Input::int('domain_id'), Input::text('local_part'), Input::raw('password')));
    }

    public function deleteAccount(array $params = []): void
    {
        $this->attempt(static fn (): string => MailActions::deleteAccount(Input::int('id')));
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
            $this->abbrechenBei(MailQuota::sizeProblem($kontingent, $alt, $quelle['limits'], $quelle['used']));
        }
        $weiter = MailManager::mailboxForward(Input::text('forward_to'), $adresse);
        if ($weiter === null) {
            Flash::set('error', t('mail.invalid_mailbox_forward'));
            Response::redirect('/mail');
        }

        $kennwort = Input::raw('password');
        if ($kennwort !== '' && !MailManager::validPassword($kennwort)) {
            Flash::set('error', t('mail.invalid_password', ['min' => MailManager::MIN_PASSWORD]));
            Response::redirect('/mail');
        }

        // Das Sendelimit schützt den Ruf des ganzen Servers, deshalb setzt es nur der Administrator
        $limit = $konto['send_limit'] === null ? null : (int) $konto['send_limit'];
        if (Auth::isAdmin() && isset($_POST['send_limit'])) {
            $limit = MailManager::sendLimit(Input::text('send_limit'));
            if ($limit === false) {
                Flash::set('error', t('mail.invalid_send_limit'));
                Response::redirect('/mail');
            }
        }
        $repo->setMailboxSettings((int) $konto['id'], $kontingent, $weiter, Input::bool('forward_keep'));
        $repo->setSending((int) $konto['id'], $limit, Input::bool('send_any'));
        if ($kennwort !== '') {
            $repo->setPassword((int) $konto['id'], MailManager::hashPassword($kennwort));
            AuditLog::record('mail_password_changed', $adresse);
        }
        AuditLog::record('mail_account_changed', $adresse);
        $this->sync(t('mail.mailbox_saved'));
        Response::redirect('/mail');
    }

    /** Alte Mails von einem anderen Anbieter holen. */
    public function fetch(array $params = []): void
    {
        $repo = new MailRepository();
        $konto = $repo->findAccount(Input::int('id'));
        $domain = $konto === null ? '' : $this->domainName($repo, (int) $konto['domain_id']);
        $this->erlaubt($domain);
        $this->attempt(static function () use ($konto, $domain): string {
            if ($konto === null) {
                throw new RuntimeException(t('mail.not_found'));
            }
            $adresse = $konto['local_part'] . '@' . $domain;
            MailManager::fetch($adresse, Input::text('server'), Input::text('user'), Input::raw('password'), (int) $konto['quota_mb']);
            AuditLog::record('mail_account_changed', $adresse, t('mail_fetch.title'));

            return t('mail_fetch.started');
        });
    }

    /** Abwesenheitsnotiz eines Postfachs. Leerer Text schaltet sie ab. */
    public function updateVacation(array $params = []): void
    {
        $this->attempt(static fn (): string => MailActions::setVacation(
            Input::int('id'), Input::bool('vacation_on'), Input::raw('vacation_subject'), Input::raw('vacation_text')));
    }

    public function addAlias(array $params = []): void
    {
        $this->attempt(static fn (): string => MailActions::addAlias(
            Input::int('domain_id'), Input::text('local_part'), Input::text('destination')));
    }

    public function deleteAlias(array $params = []): void
    {
        $this->attempt(static fn (): string => MailActions::deleteAlias(Input::int('id')));
    }

    /** Warteschlange von Postfix, nur für Administratoren (Route). */
    public function queue(array $params = []): void
    {
        $stand = null;
        $fehler = '';
        try {
            $stand = MailManager::queue();
        } catch (RuntimeException $e) {
            $fehler = $e->getMessage();
        }
        View::render('mail/queue', [
            'title' => t('mail_queue.title'),
            'breadcrumb' => [['label' => t('mail.title'), 'url' => '/mail'], ['label' => t('mail_queue.title')]],
            'queue' => $stand,
            'web' => self::websiteSending(),
            'webLimit' => MailManager::webLimit(),
            'error' => $fehler,
        ]);
    }

    /** Zustellprotokoll. Kunden sehen nur Mails ihrer eigenen Domains. */
    public function log(array $params = []): void
    {
        if (!CustomerAccess::may('mail')) {
            Flash::set('error', t('mail.no_access'));
            Response::redirect('/');
        }
        $domains = Auth::isAdmin() ? null : array_values(array_map(static fn (array $d): string => (string) $d['domain'], $this->visibleDomains(new MailRepository())));
        $suche = mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 200);
        $eintraege = null;
        $fehler = '';
        try {
            $eintraege = MailManager::log($suche, $domains);
        } catch (RuntimeException $e) {
            $fehler = $e->getMessage();
        }
        View::render('mail/log', [
            'title' => t('mail_log.title'),
            'breadcrumb' => [['label' => t('mail.title'), 'url' => '/mail'], ['label' => t('mail_log.title')]],
            'query' => $suche,
            'entries' => $eintraege,
            'error' => $fehler,
        ]);
    }

    /** @return array<string, int> Domains, unter denen es Kalender und Kontakte gibt */
    private static function calendarDomains(): array
    {
        return array_flip(array_column(array_filter((new \Sernuvio\Repositories\WebsiteRepository())->all(),
            static fn (array $w): bool => $w['hosting_server_id'] === null && (bool) $w['vhost_managed'] && MailSetup::dav($w)), 'domain'));
    }

    /** Einrichtungsprofil eines Postfachs für iPhone, iPad und Mac. */
    public function profile(array $params = []): void
    {
        $konto = array_values(array_filter((new MailRepository())->accounts(), static fn (array $k): bool => (int) $k['id'] === (int) ($params['id'] ?? 0)))[0] ?? null;
        $host = MailSetup::host();
        if ($konto === null || $host === '') {
            Flash::set('error', t($konto === null ? 'mail.not_found' : 'mail.setup_no_host'));
            Response::redirect('/mail');
        }
        $this->erlaubt((string) $konto['domain']);
        header('Content-Type: application/x-apple-aspen-config');
        header('Content-Disposition: attachment; filename="mail.mobileconfig"');
        header('Cache-Control: no-store');
        echo MailSetup::appleProfile($konto['local_part'] . '@' . $konto['domain'], $host, isset(self::calendarDomains()[$konto['domain']]) ? (string) $konto['domain'] : '');
    }

    public function flushQueue(array $params = []): void
    {
        $this->queueAction(static function (): string {
            MailManager::flushQueue();

            return t('mail_queue.flushed');
        });
    }

    public function deleteQueued(array $params = []): void
    {
        $this->queueAction(static function (): string {
            $absender = isset($_POST['sender']) ? Input::text('sender') : null;
            $zahl = MailManager::deleteQueued(Input::text('id'), $absender);
            AuditLog::record('mail_queue_deleted', $absender ?? Input::text('id'), (string) $zahl);

            return t('mail_queue.deleted', ['count' => (string) $zahl]);
        });
    }

    /** Mails von Webseiten: Name, je Stunde, je Tag, gebremst. @return list<array{name: string, hour: int, day: int, blocked: bool}> */
    private static function websiteSending(): array
    {
        $websites = (new \Sernuvio\Repositories\WebsiteRepository())->all();
        $aus = [];
        foreach (MailManager::sending() as $wer => $z) {
            if (str_starts_with((string) $wer, 'web:')) {
                $aus[] = ['name' => MailManager::senderName((string) $wer, $websites), 'hour' => $z['hour'], 'day' => $z['day'], 'blocked' => $z['blocked_at'] > time() - 3600];
            }
        }
        usort($aus, static fn (array $a, array $b): int => $b['day'] <=> $a['day']);

        return $aus;
    }

    private function queueAction(callable $vorgang): never
    {
        try {
            Flash::set('success', $vorgang());
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect('/mail/queue');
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

    /** @param callable(): string $vorgang liefert die Erfolgsmeldung */
    private function attempt(callable $vorgang): never
    {
        try {
            Flash::set('success', $vorgang());
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect('/mail');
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
