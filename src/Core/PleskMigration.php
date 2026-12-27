<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\FeatureRepository;
use Sernuvio\Repositories\MailRepository;
use Sernuvio\Repositories\OwnershipRepository;
use Sernuvio\Repositories\PlanRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Eine Webseite aus Plesk übernehmen. Läuft im Arbeiter (bin/plesk-import.php),
 * nie in einer Seitenanfrage: Dateien und Datenbanken können Gigabytes sein.
 *
 * Reihenfolge: Webseite anlegen → Dateien → Datenbanken → E-Mail. Jeder
 * Schritt schreibt ins Protokoll, was er getan oder warum er etwas ausgelassen
 * hat. Ein Fehler in Datenbanken oder Mail bricht den Rest nicht ab, sondern
 * steht im Protokoll und macht den Auftrag am Ende „fehlgeschlagen" — die
 * Webseite bleibt dann bestehen und lässt sich von Hand nachziehen.
 *
 * Auf Wunsch auch die DNS-Zone (mit den Adressen dieses Servers statt der
 * alten) und, mit Besitzer -1, Kunde und Paket aus Plesk. Zertifikate nicht:
 * siehe PleskDetails.
 */
final class PleskMigration
{
    /** Zeit für einen einzelnen Übertragungsschritt. */
    private const TRANSFER_TIMEOUT = 4 * 3600;

    private string $work;

    /** @param callable(string): void $log */
    public function __construct(private readonly mixed $log)
    {
    }

    /**
     * @param array<string, mixed> $site Eintrag aus dem Bestand (PleskImport::parseSites)
     * @param list<string> $parts
     * @return bool alles übernommen
     */
    public function run(array $site, array $parts, int $ownerId): bool
    {
        $this->work = PleskImport::dir() . '/work/' . bin2hex(random_bytes(6));
        if (!mkdir($this->work, 0700, true) && !is_dir($this->work)) {
            throw new RuntimeException('Arbeitsordner nicht anlegbar.');
        }
        $ok = true;
        try {
            foreach ((array) ($site['skipped'] ?? []) as $note) {
                $this->say('Hinweis: ' . PleskImport::note($note));
            }
            if ($ownerId === -1) {
                $ownerId = $this->customer($site);
            }
            $website = $this->createWebsite($site, $ownerId);
            if (in_array('files', $parts, true)) {
                $ok = $this->step('Dateien', fn () => $this->files($site, $website)) && $ok;
            }
            if (in_array('databases', $parts, true)) {
                $ok = $this->step('Datenbanken', fn () => $this->databases($site, $website)) && $ok;
            }
            if (in_array('mail', $parts, true)) {
                $ok = $this->step('E-Mail', fn () => $this->mail($site)) && $ok;
            }
            if (in_array('dns', $parts, true)) {
                $ok = $this->step('DNS', fn () => $this->dns($site, $ownerId)) && $ok;
            }
            $this->say(in_array('dns', $parts, true)
                ? 'Danach: beim Registrar die Nameserver dieses Servers eintragen und im Reiter SSL ein Zertifikat anfordern. Vorher lässt sich die Seite über die Vorschau-Adresse prüfen.'
                : 'Danach: DNS der Domain auf diesen Server umstellen und im Reiter SSL ein Zertifikat anfordern.');
        } finally {
            $this->removeTree($this->work);
        }

        return $ok;
    }

    private function step(string $name, callable $action): bool
    {
        try {
            $action();

            return true;
        } catch (Throwable $error) {
            $this->say($name . ' fehlgeschlagen: ' . $error->getMessage());

            return false;
        }
    }

    private function say(string $text): void
    {
        ($this->log)('[' . gmdate('H:i:s') . '] ' . $text . "\n");
    }

    // --- Kunde und Paket ---------------------------------------------------

    /**
     * Den Plesk-Kunden als Konto finden oder anlegen und ihm das Paket geben.
     * Liefert die Konto-ID, 0 für „beim Administrator".
     */
    private function customer(array $site): int
    {
        $kunde = is_array($site['customer'] ?? null) ? $site['customer'] : null;
        if ($kunde === null) {
            $this->say('Kein Kunde am alten Server (Domain des Administrators); die Webseite bleibt beim Administrator.');

            return 0;
        }
        $email = strtolower((string) $kunde['email']);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->say('Kunde ohne gültige E-Mail-Adresse; die Webseite bleibt beim Administrator.');

            return 0;
        }
        $users = new UserRepository();
        $konto = $users->findByEmail($email);
        if ($konto !== null && ($konto['role'] ?? '') !== 'user') {
            $this->say('Zu ' . $email . ' gibt es hier ein Administratorkonto; die Webseite bleibt beim Administrator.');

            return 0;
        }
        if ($konto === null) {
            $id = $users->create($email, (string) $kunde['name'], password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT), 'user');
            AuditLog::record('plesk_customer_created', $email);
            $this->say('Kunde ' . $email . ' angelegt. Ein Kennwort setzt er über „Kennwort vergessen" oder der Administrator in der Benutzerverwaltung.');
            $konto = $users->find($id) ?? throw new RuntimeException('Konto nicht anlegbar.');
        } else {
            $this->say('Kunde ' . $email . ' gibt es hier schon; die Webseite kommt zu diesem Konto.');
        }

        $paket = is_array($site['plan'] ?? null) ? $site['plan'] : null;
        if ($paket !== null) {
            $plans = new PlanRepository();
            $vorhanden = $plans->findByName((string) $paket['name']);
            if ($vorhanden === null) {
                // Funktionen vom ersten bestehenden Paket: ohne welche sähe der Kunde fast nichts
                $vorlage = $plans->all()[0] ?? null;
                $planId = $plans->create((string) $paket['name'], 'Vom alten Server übernommen', 0,
                    array_map('intval', (array) $paket['limits']));
                $funktionen = new FeatureRepository();
                if ($vorlage !== null) {
                    $funktionen->setPlanFeatures($planId, $funktionen->forPlan((int) $vorlage['id']));
                }
                $this->say('Paket „' . $paket['name'] . '" angelegt, Grenzen vom alten Server, Funktionen '
                    . ($vorlage !== null ? 'wie Paket „' . $vorlage['name'] . '"' : 'keine') . ' — bitte unter Pakete prüfen.');
            } else {
                $planId = (int) $vorhanden['id'];
            }
            if ((int) ($konto['plan_id'] ?? 0) === 0) {
                $plans->assign((int) $konto['id'], $planId);
                $this->say('Paket „' . $paket['name'] . '" dem Kunden zugewiesen.');
            } elseif ((int) $konto['plan_id'] !== $planId) {
                $this->say('Der Kunde hat schon ein anderes Paket; es bleibt.');
            }
        }

        return (int) $konto['id'];
    }

    // --- DNS ----------------------------------------------------------------

    /** Die Zone in den eigenen PowerDNS, mit den Adressen dieses Servers. */
    private function dns(array $site, int $ownerId): void
    {
        $dns = is_array($site['dns'] ?? null) ? $site['dns'] : null;
        if ($dns === null) {
            $this->say(($site['parent'] ?? '') !== ''
                ? 'Unterdomain: ihre Einträge liegen in der Zone der übergeordneten Domain.'
                : 'Keine DNS-Zone auf dem alten Server; nichts zu tun.');

            return;
        }
        $api = PowerDns::fromConfig() ?? throw new RuntimeException('PowerDNS ist hier nicht eingerichtet.');
        $zone = DnsRecords::zone((string) $site['domain']) ?? throw new RuntimeException('Ungültiger Zonenname.');
        if (in_array($zone, $api->zones(), true)) {
            $this->say('Zone ' . $zone . ' gibt es hier schon; sie bleibt unverändert.');

            return;
        }
        $vorgaben = DnsTemplates::defaults((array) App::config('dns', []), DnsTemplates::detected());
        if ($vorgaben['ipv4'] === '') {
            throw new RuntimeException('Die öffentliche IPv4-Adresse dieses Servers ist nicht bekannt (DNS-Einstellungen).');
        }
        $ergebnis = PleskDetails::rrsets($zone, (array) $dns['records'], (array) $dns['old_ips'], $vorgaben['ipv4'], $vorgaben['ipv6']);
        $api->createZone($zone, $vorgaben['nameservers']);
        (new OwnershipRepository())->setZoneOwner($zone, max(0, $ownerId));
        if ($ergebnis['rrsets'] !== []) {
            $api->patch($zone, $ergebnis['rrsets']);
        }
        AuditLog::record('dns_zone_created', $zone, 'plesk');
        $this->say('Zone ' . $zone . ' angelegt: ' . count($ergebnis['rrsets']) . ' Eintragsgruppen, '
            . $ergebnis['replaced'] . ' Adressen auf diesen Server umgeschrieben.');
        foreach (array_slice($ergebnis['skipped'], 0, 30) as $eintrag) {
            $this->say('Ausgelassen: ' . $eintrag);
        }
    }

    // --- Webseite ---------------------------------------------------------

    /** @return array<string, mixed> */
    private function createWebsite(array $site, int $ownerId): array
    {
        $domain = (string) $site['domain'];
        $repository = new WebsiteRepository();
        if ($repository->findByDomain($domain) !== null) {
            throw new RuntimeException(t('plesk.site_exists', ['domain' => $domain]));
        }
        HostedSite::assertDomainAvailable($domain);

        $aliases = [];
        foreach ((array) $site['aliases'] as $alias) {
            if ($repository->findByDomain((string) $alias) === null) {
                $aliases[] = (string) $alias;
            } else {
                $this->say('Alias ' . $alias . ' gibt es hier schon als Webseite; ausgelassen.');
            }
        }
        $php = (string) $site['php'];
        if ($php !== '' && !in_array($php, Hosting::installedFpmVersions(), true)) {
            $this->say('PHP ' . $php . ' ist hier nicht installiert; die Webseite nimmt die Vorgabe des Servers.');
            $php = '';
        }
        $documentRoot = Hosting::documentRoot($domain);
        $managed = trim((string) App::config('hosting.apply_command', '')) !== '';
        $id = $repository->create($domain, $domain, $documentRoot, implode(' ', $aliases), vhostManaged: $managed,
            phpVersion: $php, status: (string) $site['status'] === 'suspended' ? 'suspended' : 'active');
        if ($ownerId > 0 && ($owner = (new UserRepository())->find($ownerId)) !== null) {
            $repository->setOwner($id, $ownerId);
            $quotas = PlanManager::websiteQuotas((new PlanManager())->planOf($owner));
            if ($quotas !== []) {
                $repository->updateQuotas($id, $quotas);
            }
        }
        Hosting::ensureDocumentRoot($documentRoot, $domain);
        $website = $repository->find($id) ?? throw new RuntimeException(t('flash.website_not_found'));
        if ($managed) {
            $vhosts = new VhostManager();
            $vhosts->write($website);
            $result = $vhosts->apply();
            $this->say($result['ok'] ? 'Webseite angelegt, Webserver-Konfiguration angewendet.'
                : 'Webseite angelegt, aber der Webserver hat die Konfiguration nicht genommen: ' . mb_substr($result['output'], 0, 500));
        } else {
            $this->say('Webseite angelegt (Konfiguration extern).');
        }

        return $website;
    }

    // --- Dateien ----------------------------------------------------------

    private function files(array $site, array $website): void
    {
        $source = (string) $site['root'];
        $target = rtrim((string) $website['document_root'], '/');
        $cpanel = ($site['panel'] ?? '') === 'cpanel';
        if ($source === '' || !($cpanel ? CpanelDetails::validRoot($source) : PleskImport::validRoot($source))) {
            throw new RuntimeException('Kein übertragbares Dokumentenverzeichnis auf dem alten Server.');
        }
        if (!is_dir($target) || !is_writable($target)) {
            throw new RuntimeException('Das Dokumentenverzeichnis hier ist nicht beschreibbar: ' . $target);
        }
        // Die Platzhalterseite einer frisch angelegten Webseite käme vor index.php
        $placeholder = $target . '/index.html';
        if (@scandir($target) === ['.', '..', 'index.html']
            && (string) @file_get_contents($placeholder) === Hosting::placeholder((string) $website['domain'])) {
            @unlink($placeholder);
        }
        // Ordner anderer Domains, die in diesem liegen, kommen mit ihrer eigenen Webseite
        $ohne = implode('', array_map(static fn (string $o): string => ' --exclude=' . escapeshellarg('./' . $o), array_filter((array) ($site['excludes'] ?? []), is_string(...))));
        $result = PleskImport::pipe('tar -C ' . escapeshellarg($source) . $ohne . ' -czf - .',
            ['tar', '-xzf', '-', '-C', $target, '--no-same-owner', '--no-same-permissions', '--warning=no-unknown-keyword'],
            self::TRANSFER_TIMEOUT);
        if ($result['code'] !== 0) {
            throw new RuntimeException('tar über ssh: ' . mb_substr(trim($result['output']), 0, 800));
        }
        if (!Hosting::shareTree($target)) {
            $this->say('Hinweis: Nicht alle Dateien ließen sich der Gruppe des Webservers übergeben.');
        }
        $this->say('Dateien übertragen: ' . $source . ' → ' . $target);
    }

    // --- Datenbanken ------------------------------------------------------

    private function databases(array $site, array $website): void
    {
        $list = (array) $site['databases'];
        if ($list === []) {
            $this->say('Keine MySQL-Datenbanken.');

            return;
        }
        if (!MysqlManager::isEnabled()) {
            throw new RuntimeException('Die MySQL-Verwaltung ist hier nicht eingerichtet.');
        }
        $mysql = new MysqlManager();
        if (($problem = $mysql->check()) !== null) {
            throw new RuntimeException($problem);
        }
        $backups = new BackupManager();
        $registry = new DatabaseRepository();
        $host = MysqlManager::userHost();
        $failed = [];

        foreach ($list as $entry) {
            $name = (string) $entry['name'];
            try {
                if (!MysqlManager::isValidName($name)) {
                    throw new RuntimeException('Name passt nicht zu Sernuvio.');
                }
                if ($mysql->databaseExists($name)) {
                    throw new RuntimeException('Eine Datenbank mit diesem Namen gibt es hier schon.');
                }
                $dump = $this->work . '/' . $name . '.sql';
                $result = PleskImport::pipe(
                    (($site['panel'] ?? '') === 'cpanel' ? 'mysqldump --defaults-file=/root/.my.cnf' : 'MYSQL_PWD="$(cat /etc/psa/.psa.shadow)" mysqldump -uadmin') . ' --single-transaction --quick --routines '
                        . '--triggers --events --default-character-set=utf8mb4 ' . escapeshellarg($name),
                    ['dd', 'of=' . $dump, 'status=none'], self::TRANSFER_TIMEOUT);
                if ($result['code'] !== 0 || !is_file($dump)) {
                    throw new RuntimeException('mysqldump: ' . mb_substr(trim($result['output']), 0, 600));
                }
                $mysql->createDatabase($name);
                $backups->importDatabase($name, $dump);
                @unlink($dump);
                $databaseId = $registry->create((int) $website['id'], $name);
                $this->say('Datenbank ' . $name . ' übernommen.');

                foreach ((array) $entry['users'] as $user) {
                    $this->databaseUser($mysql, $registry, $databaseId, (string) $user, $host, $name);
                }
            } catch (Throwable $error) {
                $failed[] = $name;
                $this->say('Datenbank ' . $name . ': ' . $error->getMessage());
            }
        }
        if ($failed !== []) {
            throw new RuntimeException('nicht übernommen: ' . implode(', ', $failed));
        }
    }

    /**
     * Den Benutzer mit seinem Passwort-Hash anlegen: die Webseite meldet sich
     * danach mit ihrem bisherigen Passwort an, ohne dass es jemand kennen muss.
     */
    private function databaseUser(MysqlManager $mysql, DatabaseRepository $registry, int $databaseId, string $user,
        string $host, string $database): void
    {
        if (!PleskImport::validDbUser($user)) {
            $this->say('Datenbankbenutzer ' . $user . ': Name ungültig, ausgelassen.');

            return;
        }
        $pdo = $mysql->connection();
        $secret = '';
        if ($mysql->userExists($user, $host)) {
            $this->say('Datenbankbenutzer ' . $user . ' gibt es schon; er bekommt zusätzlich Rechte auf ' . $database . '.');
        } else {
            $hosts = array_filter(array_map('trim', explode("\n",
                PleskImport::query("SELECT Host FROM mysql.user WHERE User = '" . $user . "' ORDER BY Host = 'localhost' DESC"))));
            $hash = null;
            foreach ($hosts as $remoteHost) {
                if (preg_match('/^[A-Za-z0-9.%_:-]{1,60}$/D', $remoteHost) === 1) {
                    $hash = PleskImport::nativeHash(PleskImport::query("SHOW CREATE USER '" . $user . "'@'" . $remoteHost . "'"));
                    break;
                }
            }
            if ($hash !== null) {
                try {
                    $pdo->exec(sprintf('CREATE USER %s@%s IDENTIFIED WITH mysql_native_password AS %s',
                        $pdo->quote($user), $pdo->quote($host), $pdo->quote($hash)));
                } catch (Throwable) {
                    // Ältere MariaDB-Fassungen kennen nur diese Schreibweise
                    $pdo->exec(sprintf('CREATE USER %s@%s IDENTIFIED BY PASSWORD %s',
                        $pdo->quote($user), $pdo->quote($host), $pdo->quote($hash)));
                }
                $this->say('Datenbankbenutzer ' . $user . ' mit bisherigem Passwort übernommen.');
            } else {
                $password = $mysql->generatePassword();
                $pdo->exec(sprintf('CREATE USER %s@%s IDENTIFIED BY %s', $pdo->quote($user), $pdo->quote($host), $pdo->quote($password)));
                $secret = $password;
                $this->say('Datenbankbenutzer ' . $user . ': Passwort nicht übertragbar (kein mysql_native_password); '
                    . 'neues Passwort gesetzt, zu sehen unter Verbindungsdaten. Die Konfiguration der Webseite muss angepasst werden.');
            }
        }
        $mysql->grant($user, $host, $database);
        if (!$registry->userExists($user, $host)) {
            $registry->createUser($databaseId, $user, $host, Crypto::encrypt($secret));
        }
    }

    // --- E-Mail -----------------------------------------------------------

    private function mail(array $site): void
    {
        $domain = (string) $site['domain'];
        $boxes = array_values(array_filter((array) $site['mailboxes'], 'is_string'));
        if ($boxes === [] && (array) ($site['forwards'] ?? []) === []) {
            $this->say('Keine Postfächer.');

            return;
        }
        if (!is_file('/usr/local/sbin/' . MailManager::HELPER)) {
            throw new RuntimeException('Mail ist auf diesem Server nicht eingerichtet.');
        }
        $repository = new MailRepository();
        $mailDomain = $repository->findDomainByName($domain);
        if ($mailDomain === null) {
            $dkim = MailManager::generateDkim();
            $repository->addDomain($domain, MailManager::SELECTOR, $dkim['public'], Crypto::encrypt($dkim['private']));
            $mailDomain = $repository->findDomainByName($domain) ?? throw new RuntimeException('Mail-Domain nicht angelegt.');
            $this->say('Mail-Domain ' . $domain . ' angelegt (neuer DKIM-Schlüssel, DNS-Eintrag im Mail-Bereich).');
        }

        $cpanel = ($site['panel'] ?? '') === 'cpanel';
        $home = (string) ($site['home'] ?? '');
        if ($cpanel && (preg_match('#^/home[0-9]{0,3}/[a-z][a-z0-9_-]{0,31}$#D', $home) !== 1 || !Hosting::isValidHostname($domain))) {
            throw new RuntimeException('Ungültiges Konto.');
        }
        $passwords = [];
        $hashes = [];
        if ($cpanel) {
            $hashes = CpanelDetails::shadow(PleskImport::remote('cat ' . escapeshellarg($home . '/etc/' . $domain . '/shadow'), 30)['output']);
        } else {
            $auth = PleskImport::remote('/usr/local/psa/admin/bin/mail_auth_view', 120);
            $passwords = $auth['code'] === 0 ? PleskImport::parseMailAuth($auth['output']) : [];
        }
        $existing = [];
        foreach ($repository->accounts() as $account) {
            $existing[(string) $account['local_part'] . '@' . (string) $account['domain']] = true;
        }
        $created = 0;
        foreach ($boxes as $local) {
            $address = $local . '@' . $domain;
            if (isset($existing[$address])) {
                $this->say('Postfach ' . $address . ' gibt es schon; nur die Mails werden ergänzt.');
                continue;
            }
            $plain = $passwords[$address] ?? null;
            $known = isset($hashes[$local]) || ($plain !== null && MailManager::validPassword($plain));
            $repository->addAccount((int) $mailDomain['id'], $local,
                $hashes[$local] ?? MailManager::hashPassword($known ? $plain : bin2hex(random_bytes(16))));
            $created++;
            if (!$known) {
                $this->say('Postfach ' . $address . ': Passwort nicht lesbar, ein zufälliges ist gesetzt — im Mail-Bereich neu vergeben.');
            }
        }
        foreach ((array) ($site['forwards'] ?? []) as $lokal => $ziele) {
            $da = array_filter($repository->aliases(), static fn (array $a): bool => $a['domain'] === $domain && $a['local_part'] === (string) $lokal);
            if ($da === [] && !isset($existing[$lokal . '@' . $domain])) {
                foreach ((array) $ziele as $adresse) {
                    $repository->addAlias((int) $mailDomain['id'], (string) $lokal, (string) $adresse);
                }
                $this->say('Weiterleitung ' . $lokal . '@' . $domain . ' übernommen.');
            }
        }
        MailManager::sync();
        $this->say($created . ' Postfach/Postfächer angelegt.');

        if ($boxes === []) {
            return;
        }
        // Mails: cPanel legt sie unter /home/<konto>/mail/<domain>/<postfach> ab, schon als Maildir. Plesk legt sie unter /var/qmail/mailnames/<domain>/<postfach>/Maildir ab,
        // Sernuvio unter /var/vmail/<domain>/<postfach>. tar benennt beim Packen um.
        $archive = $this->work . '/mail.tar.gz';
        $list = implode(' ', array_map(static fn (string $box): string => escapeshellarg($box), $boxes));
        $command = 'cd ' . escapeshellarg('/var/qmail/mailnames/' . $domain) . ' && for b in ' . $list
            . '; do [ -d "$b/Maildir" ] && printf "%s\n" "$b/Maildir"; done | tar -czf - --exclude="dovecot.index*" '
            . '--exclude="dovecot-keywords" ' . escapeshellarg('--transform=s,^\([^/]*\)/Maildir,' . $domain . '/\1,') . ' -T -';
        if ($cpanel) {
            $command = 'cd ' . escapeshellarg($home . '/mail') . ' && for b in ' . $list . '; do [ -d "' . $domain . '/$b" ] && printf "%s\n" "' . $domain . '/$b"; done | tar -czf - '
                . '--exclude="dovecot*" --exclude="maildirsize" -T -';
        }
        $result = PleskImport::pipe($command, ['dd', 'of=' . $archive, 'status=none'], self::TRANSFER_TIMEOUT);
        if ($result['code'] !== 0 || !is_file($archive)) {
            throw new RuntimeException('Mails ließen sich nicht packen: ' . mb_substr(trim($result['output']), 0, 600));
        }
        $this->say('Mails eingespielt. ' . MailBackup::import([$domain], (string) realpath($archive)));
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($path);
    }
}
