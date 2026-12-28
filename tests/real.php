<?php
declare(strict_types=1);

/** Schritte für tests/real.sh, die als Benutzer der Oberfläche laufen: php tests/real.php <schritt> [angaben …] */
if (PHP_SAPI !== 'cli' || getenv('SERNUVIO_REAL_TEST') !== 'wegwerfserver') {
    fwrite(STDERR, "Nur über tests/real.sh.\n");
    exit(1);
}
require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\{App, Auth, Crypto, FtpAccounts, MailActions, MailManager, MovePackage, PackageJobs, ServerBackup, SiteIsolation, WebsiteRemoval, WebsiteRename};
use Sernuvio\Repositories\{DatabaseRepository, MailRepository, UserRepository, WebsiteRepository};

App::init(dirname(__DIR__));
$sites = new WebsiteRepository();
$admin = array_values(array_filter((new UserRepository())->all(), static fn (array $u): bool => $u['role'] === 'admin'))[0] ?? null;
$admin !== null && Auth::actAs($admin);
[$schritt, $a, $b, $c] = array_slice($argv, 1) + ['', '', '', ''];
$site = static fn (string $domain): array => $sites->findByDomain($domain) ?? throw new RuntimeException($domain . ' fehlt');

$antwort = match ($schritt) {
    // Eine Angabe zu einer Webseite: root, id oder konto
    'site' => $b === 'konto' ? SiteIsolation::account($site($a)) : (string) $site($a)[$b],
    'isoliert' => SiteIsolation::enabled($site($a)) ? 'ja' : 'nein',
    'dbs' => implode(',', array_column((new DatabaseRepository())->forWebsite((int) $site($a)['id']), 'name')),
    'aktiv' => (static function () use ($sites, $site, $a): string {
        MovePackage::setStatus($site($a), 'active');

        return $site($a)['status'];
    })(),
    'ftp' => (string) FtpAccounts::create($site($a), $b, '', $c),
    'mail' => (static function () use ($a, $b, $c): string {
        $repo = new MailRepository();
        if ($repo->findDomainByName($a) === null) {
            $dkim = MailManager::generateDkim();
            $repo->addDomain($a, MailManager::SELECTOR, $dkim['public'], Crypto::encrypt($dkim['private']));
        }

        return MailActions::addAccount((int) $repo->findDomainByName($a)['id'], $b, $c);
    })(),
    'abwesend' => (static function () use ($a, $b): string {
        $repo = new MailRepository();
        [$local, $domain] = explode('@', $a);

        return MailActions::setVacation((int) $repo->findAccountAddress((int) $repo->findDomainByName($domain)['id'], $local)['id'], $b !== '', 'Bin weg', $b);
    })(),
    'postfach' => (static function () use ($a): string {
        $repo = new MailRepository();
        [$local, $domain] = explode('@', $a);

        return (string) $repo->findAccountAddress((int) $repo->findDomainByName($domain)['id'], $local)['id'];
    })(),
    'token' => (static function () use ($admin): string {
        $neu = Sernuvio\Core\ApiTokens::generate();
        (new Sernuvio\Repositories\ApiTokenRepository())->create((int) $admin['id'], 'Test', $neu['lookup'], $neu['hash'], 'write', null, date('Y-m-d H:i:s'));

        return $neu['token'];
    })(),
    // Eigenes Zertifikat, damit HTTPS ohne Let's Encrypt geht
    'zertifikat' => json_encode(Sernuvio\Core\CertActions::upload($site($a), new Sernuvio\Core\CertManager(), (string) file_get_contents($b), ''), JSON_THROW_ON_ERROR),
    'maillog' => json_encode(MailManager::log($a, null), JSON_THROW_ON_ERROR),
    'umbenennen' => json_encode(WebsiteRename::run($site($a), $b, true), JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR),
    'sichern' => (static function () use ($a): string {
        ServerBackup::save(ServerBackup::request(['type' => 'local', 'local_path' => $a, 'hour' => '3', 'daily' => '7', 'weekly' => '4', 'monthly' => '6', 'enabled' => '1']));

        return ServerBackup::recovery();
    })(),
    'packen' => (static function () use ($site, $a, $b): string {
        PackageJobs::asSystem(static fn () => MovePackage::export($site($a), $b));

        return implode(' ', array_map(static fn (string $f): string => basename($f), glob($b . '/*') ?: []));
    })(),
    'auspacken' => json_encode(PackageJobs::asSystem(static fn (): array => MovePackage::import($site($a), $b)), JSON_THROW_ON_ERROR),
    'loeschen' => json_encode(WebsiteRemoval::run($site($a)), JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR),
    default => throw new RuntimeException('Unbekannter Schritt'),
};
echo $antwort, "\n";
