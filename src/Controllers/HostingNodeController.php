<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\Analytics;

use RuntimeException;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\ClusterJoin;
use Sernuvio\Core\ComposerManager;
use Sernuvio\Core\MalwareScan;
use Sernuvio\Core\NodeApps;
use Sernuvio\Core\PackageJobs;
use Sernuvio\Core\PythonManager;
use Sernuvio\Core\ClusterLogin;
use Sernuvio\Core\ClusterRuntime;
use Sernuvio\Core\CmsInstaller;
use Sernuvio\Core\MovePackage;
use Sernuvio\Core\HostedBackups;
use Sernuvio\Core\HostedCertificates;
use Sernuvio\Core\HostedCron;
use Sernuvio\Core\HostedDatabases;
use Sernuvio\Core\HostedFiles;
use Sernuvio\Core\HostedGit;
use Sernuvio\Core\HostedLogs;
use Sernuvio\Core\HostedProtection;
use Sernuvio\Core\HostedRouting;
use Sernuvio\Core\HostedSite;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\Security;
use Sernuvio\Core\SiteIsolation;
use Sernuvio\Core\SyncStatus;
use Sernuvio\Core\Terminal;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\Version;
use Sernuvio\Core\WebsiteMove;
use Sernuvio\Core\WebsiteRename;
use Sernuvio\Core\WebsiteSync;
use Sernuvio\Core\WordPress;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

final class HostingNodeController
{
    public function receive(): void
    {
        $trust = ClusterLogin::settings();
        $receiver = SyncStatus::receiver();
        $source = WebsiteSync::privateAddress((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !Security::isHttps()
            || !ClusterRuntime::canRunPanel() || ($trust['mode'] ?? null) !== 'target'
            || $receiver === null || $source !== $receiver['source']) {
            $this->reply(403);
            return;
        }

        $body = file_get_contents('php://input', false, null, 0, ClusterHosting::MAX_MESSAGE + 1);
        if ($body === false || strlen($body) > ClusterHosting::MAX_MESSAGE) {
            $this->reply(413);
            return;
        }
        $now = time();
        $nonce = ClusterHosting::verify($trust, (string) ($_SERVER['HTTP_X_SERNUVIO_HOSTING'] ?? ''), $body, $now);
        if ($nonce === null) {
            $this->reply(403);
            return;
        }

        try {
            if (!ClusterHosting::consume($nonce, $now)) {
                $this->reply(403);
                return;
            }
            $request = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            $key = $request['key'] ?? null;
            $operation = $request['operation'] ?? '';
            $input = $request['arguments'] ?? null;
            if (!HostedSite::validKey($key) || !is_array($input) || !is_string($operation)) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }
            // Die globale Sperre gilt für alles, was den Knoten verändert.
            // Für ein Terminal gilt sie nicht: dessen Abrufe kommen alle paar
            // Hundertstelsekunden, und eine Sperre dafür würde jede andere
            // Clusterarbeit hinter einer offenen Shell anstellen. Die
            // Sitzungsdateien sind je Sitzung getrennt und brauchen keine
            // serverweite Serialisierung.
            // Dasselbe gilt für reine Leseabrufe, die im Takt kommen oder lange
            // laufen: Protokolle nachladen und Stücke herunterladen.
            $lock = str_starts_with($operation, 'terminal-')
                || in_array($operation, ['log-index', 'log-read', 'log-stats', 'log-chunk', 'backup-chunk', 'server-status', 'move-state', 'move-files', 'move-chunk', 'move-put'], true)
                ? null : ClusterHosting::lock();
            // Berechtigungen hat der Hauptserver geprüft; hier gibt es keine
            // Anmeldung, und Aufträge (Composer, WordPress, …) liefen sonst ins Leere
            $result = PackageJobs::asSystem(fn (): array => $this->apply($key, $operation, $input));
            $this->reply(200, $result);
        } catch (\PDOException) {
            $this->reply(500, message: t('hosting.database_failed'));
        } catch (RuntimeException $error) {
            $this->reply(409, message: $error->getMessage());
        } catch (Throwable $error) {
            error_log('Sernuvio hosting node: ' . $error->getMessage());
            $this->reply(500, message: t('hosting.unavailable'));
        }
    }

    private function apply(string $key, string $operation, array $input): array
    {
        $sites = new WebsiteRepository();
        $site = $sites->findHosted($key);
        // Pakete des Knotens. Ohne Webseitenbezug, wie check-domain: hier geht
        // es um den Server, nicht um eine Seite darauf. Der Auftrag trägt nur
        // 'check' oder 'upgrade' — Paketnamen reisen nie über diese Leitung,
        // und der Knoten entscheidet selbst, ob sein Helfer bereitsteht.
        if ($operation === 'update-queue' || $operation === 'update-status') {
            if (!UpdateManager::isEnabled()) {
                throw new RuntimeException(t('flash.update_off'));
            }
            $updates = new UpdateManager();

            if ($operation === 'update-status') {
                return $this->updateReport($updates);
            }

            $aktion = $this->text($input, 'action', 10);
            if ($aktion === UpdateManager::CANCEL) {
                $updates->cancel();

                return $this->updateReport($updates);
            }
            if (!in_array($aktion, UpdateManager::ACTIONS, true)) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }

            $updates->startWorker($updates->createJob($aktion));

            return $this->updateReport($updates);
        }

        // Messwerte für die Übersicht des Hauptservers, wenn der Austausch über Sync keine liefert
        if ($operation === 'server-status') {
            return SyncStatus::reading();
        }

        // Der Hauptserver entfernt diesen Server: eigene Schlüssel und das private Netz abbauen
        if ($operation === 'cluster-leave') {
            return ClusterJoin::helper(['action' => 'leave']);
        }

        // Statistik: der Hauptserver gibt den Importschlüssel. Die Adresse baut der Knoten aus
        // der privaten Adresse, von der dieser geprüfte Auftrag kam, und dem Port des
        // Hauptservers: so geht der Import durch das private Netz, nie über eine Adresse aus
        // dem Auftrag.
        if ($operation === 'analytics-config') {
            $pfad = $this->text($input, 'public_path', 64);
            $schluessel = $this->text($input, 'import_token', 64);
            $quelle = WebsiteSync::privateAddress((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            $port = (int) (parse_url((string) ClusterHosting::primaryOrigin(), PHP_URL_PORT) ?: 8443);
            if ($quelle === null || preg_match('#^/[a-z0-9/_-]*/$#', $pfad) !== 1) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }
            $host = str_contains($quelle, ':') ? '[' . $quelle . ']' : $quelle;
            Analytics::connectNode('https://' . $host . ':' . $port . $pfad, $schluessel);

            return ['connected' => true];
        }

        // --- Das Web-Terminal -------------------------------------------
        //
        // Wer fragen darf, hat der Hauptserver entschieden; er ist der
        // einzige, der die Anmeldung kennt. Was dieser Knoten entscheidet,
        // ist alles Übrige: ob die Webseite isoliert ist, unter welchem Konto
        // die Shell läuft, und dass eine Sitzungskennung zu genau dieser
        // Webseite gehört.
        if (str_starts_with($operation, 'terminal-')) {
            return $this->terminal($site, $operation, $input);
        }

        // Composer. Anders als beim Terminal gibt es hier keine serverweite
        // Spielart: Composer gehört immer zu einer Webseite.
        if (str_starts_with($operation, 'composer-')) {
            if ($site === null) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }

            return $this->composer($site, $operation, $input);
        }

        // WordPress und Schadcode-Suche: derselbe Helfer, dieselbe Strecke
        if (str_starts_with($operation, 'wordpress-') || str_starts_with($operation, 'malware-')) {
            if ($site === null) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }

            return $this->siteTool($site, $operation, $input);
        }

        // Python, aus demselben Grund und mit derselben Strecke.
        if (str_starts_with($operation, 'python-')) {
            if ($site === null) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }

            return $this->python($site, $operation, $input);
        }

        // Node.js: Aufträge wie bei Python, dazu Einstellungen und Dienst.
        if (str_starts_with($operation, 'nodejs-')) {
            if ($site === null) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }

            return $this->nodejs($site, $operation, $input);
        }

        if (str_starts_with($operation, 'move-')) {
            return WebsiteMove::perform($site, $key, $operation, $input);
        }

        if ($operation === 'check-domain') {
            HostedSite::assertDomainAvailable($this->text($input, 'domain'));
            return ['wordpress' => CmsInstaller::availableForHosted()];
        }
        if ($operation === 'provision' || $operation === 'prepare-site') {
            $domain = $this->text($input, 'domain');
            $name = $this->text($input, 'name');
            if ($name === '' || strlen($name) > 180 || !Hosting::isValidHostname($domain)) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }
            if ($site === null) {
                HostedSite::assertDomainAvailable($domain);
                $id = $sites->reserveHosted($name, $domain, $key, null, null);
                $site = $sites->find($id);
            }
            if ($site === null || $site['domain'] !== $domain || $site['hosting_server_id'] !== null) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }

            if ($operation === 'prepare-site') {
                return [];
            }
            // Beim Umzug: dieselbe PHP-Version, wenn es sie hier gibt
            $php = $this->text($input, 'php', 10);
            if ($php !== '' && in_array($php, Hosting::installedFpmVersions(), true) && version_compare($php, '8.2', '>=')) {
                $site['php_version'] = $php;
            }
            return HostedSite::provision($site, ($input['starter'] ?? '') !== 'wordpress');
        }
        if ($operation === 'site-retire' && $site === null) {
            return [];
        }
        if ($site === null || $site['hosting_server_id'] !== null) {
            throw new RuntimeException(t('flash.website_not_found'));
        }
        if ($operation === 'site-limits') {
            $grenze = static fn (string $feld): int => is_int($input[$feld] ?? null) ? $input[$feld] : throw new RuntimeException(t('hosting.invalid_request'));
            (new SiteIsolation())->run($site, 'limits', ['cpu' => $grenze('cpu'), 'memory' => $grenze('memory'), 'disk' => $grenze('disk')]);
            // Hier gilt, was der Hauptserver schickt; der eigene Planer soll es nicht zurücknehmen
            $webseiten = new WebsiteRepository();
            $webseiten->setLimits((int) $site['id'], $input['cpu'], $input['memory']);
            $webseiten->limitsApplied((int) $site['id'], $input['cpu'] . ' ' . $input['memory'] . ' ' . $input['disk'], 0);
            $webseiten->limitsFixed((int) $site['id'], true);

            return [];
        }
        if ($operation === 'site-status') {
            $status = $this->text($input, 'status', 10);
            if (!in_array($status, ['active', 'suspended'], true) || !SiteIsolation::enabled($site)) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }
            $lock = CmsInstaller::lockWebsite((int) $site['id']);
            MovePackage::setStatus($site, $status);

            return [];
        }
        if ($operation === 'site-rename') {
            $lock = CmsInstaller::lockWebsite((int) $site['id']);

            return ['left' => WebsiteRename::run($site, $this->text($input, 'domain', 253), ($input['alias'] ?? false) === true)];
        }
        if ($operation === 'site-retire') {
            $lock = CmsInstaller::lockWebsite((int) $site['id']);
            return ['left' => HostedSite::retire($site, ($input['purge'] ?? false) === true)];
        }
        if ($operation === 'db-inspect') {
            return HostedDatabases::inspect($site);
        }
        if (in_array($operation, ['db-create', 'db-remove', 'db-connection'], true)) {
            $lock = CmsInstaller::lockWebsite((int) $site['id']);
            if ($operation !== 'db-connection' && CmsInstaller::busy((int) $site['id'])) {
                throw new RuntimeException(t('cms.working'));
            }
            $kind = $this->text($input, 'kind', 6);
            $name = $this->text($input, 'name', 64);
            if ($operation === 'db-connection') {
                return HostedDatabases::connection($site, $name);
            }
            if ($operation === 'db-create') {
                HostedDatabases::create($site, $kind, $name);
            } else {
                HostedDatabases::remove($site, $kind, $name);
            }
            return [];
        }
        // Zertifikate. certbot, Helfer und Statusdateien liegen hier auf dem
        // Knoten; der Hauptserver zeigt nur an und gibt Aufträge.
        if (in_array($operation, HostedCertificates::OPERATIONS, true)) {
            $lock = $operation === 'cert-status' ? null : CmsInstaller::lockWebsite((int) $site['id']);

            return HostedCertificates::perform($site, $operation, $input);
        }
        // Sicherungen: Archive, Vorgänge und Zeitplan bleiben auf dem Knoten.
        // Die eigentliche Arbeit macht bin/backup.php im Hintergrund; der
        // Auftrag legt nur den Vorgang an und kehrt sofort zurück.
        if (in_array($operation, HostedBackups::OPERATIONS, true)) {
            return HostedBackups::perform($site, $operation, $input);
        }
        // Geplante Aufgaben: der Planer dieses Knotens führt sie aus.
        if (in_array($operation, HostedCron::OPERATIONS, true)) {
            return HostedCron::perform($site, $operation, $input);
        }
        // Protokolle: nur lesen und leeren, der Webserver des Knotens schreibt sie.
        if (in_array($operation, HostedLogs::OPERATIONS, true)) {
            return HostedLogs::perform($site, $operation, $input);
        }
        // Verzeichnisschutz und Weiterleitungen schreiben den Server-Block dieses Knotens neu.
        if (in_array($operation, HostedProtection::OPERATIONS, true)) {
            $lock = CmsInstaller::lockWebsite((int) $site['id']);

            return HostedProtection::perform($site, $operation, $input);
        }
        // Git: Klon, Zugangsdaten und Arbeiter liegen auf diesem Knoten.
        if (in_array($operation, HostedGit::OPERATIONS, true)) {
            return HostedGit::perform($site, $operation, $input);
        }
        if (in_array($operation, HostedRouting::OPERATIONS, true)) {
            $lock = CmsInstaller::lockWebsite((int) $site['id']);

            return HostedRouting::perform($site, $operation, $input);
        }
        if ($operation === 'cms-status') {
            return CmsInstaller::status((int) $site['id']) ?? [];
        }
        if ($operation === 'cms-queue') {
            $requestId = $this->text($input, 'request_id', 32);
            $account = $input['account'] ?? [];
            $limit = $input['disk_limit'] ?? null;
            if (!preg_match('/^[a-f0-9]{32}$/D', $requestId) || !is_array($account) || ($limit !== null && (!is_int($limit) || $limit < 0))) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }
            $username = $this->text($account, 'username', 60);
            $email = $this->text($account, 'email', 100);
            $password = $this->text($account, 'password', 64);
            if (!CmsInstaller::validAccount($username, $email, $password)) {
                throw new RuntimeException(t('cms.invalid_account'));
            }
            CmsInstaller::acceptHostedWordPress($site, $requestId,
                ['username' => $username, 'email' => $email, 'password' => $password], $limit);
            return [];
        }

        return HostedFiles::perform($site, $operation, $input);
    }

    /**
     * Was der Knoten über seine Pakete zu sagen hat.
     *
     * Knapp gehalten: der Hauptserver zeigt eine Zeile je Knoten, keine
     * zweite vollständige Oberfläche. Das Protokoll bleibt auf dem Knoten.
     *
     * @return array<string, mixed>
     */
    private function updateReport(UpdateManager $updates): array
    {
        $status = $updates->status();
        $jobs = $updates->jobs(1);
        $bereit = $updates->readiness();

        return [
            'version' => Version::NUMBER,
            'ready' => $bereit['ok'],
            'reason' => $bereit['reason'],
            'busy' => $updates->busy(),
            'pending' => count($status['pending']),
            'checked_at' => $status['checked_at'],
            'reboot_required' => $status['reboot_required'],
            'last_status' => $jobs[0]['status'] ?? '',
            'last_action' => $jobs[0]['action'] ?? '',
            'last_at' => $jobs[0]['created_at'] ?? '',
        ];
    }

    private function text(array $input, string $key, int $limit = 4096): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) || strlen($value) > $limit) {
            throw new RuntimeException(t('hosting.invalid_request'));
        }

        return $value;
    }

    /**
     * Python auf dem Knoten — dieselbe Strecke wie bei Composer.
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function python(array $site, string $operation, array $input): array
    {
        if (!PythonManager::available()) {
            throw new RuntimeException(t('python.not_installed'));
        }

        // Geprüft wird hier und nicht auf dem Hauptserver: ihm gehören weder
        // das Chroot noch das Konto, unter dem pip laufen wird.
        if (!SiteIsolation::enabled($site) && !PythonManager::separateWebUser()) {
            throw new RuntimeException(t('python.needs_account'));
        }

        if ($operation === 'python-queue') {
            $pakete = $input['packages'] ?? [];

            if (!is_array($pakete) || count($pakete) > 40) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }

            foreach ($pakete as $name) {
                if (!is_string($name) || !PythonManager::validPackage($name)) {
                    throw new RuntimeException(t('hosting.invalid_request'));
                }
            }

            PythonManager::queue($site, $this->text($input, 'action', 20),
                array_values(array_map('strval', $pakete)));

            return ['ok' => true];
        }

        if ($operation === 'python-status') {
            $seit = (int) ($input['since'] ?? 0);
            $stand = PythonManager::state($site, max(0, $seit));

            return [
                'job' => $stand['job'],
                'info' => $stand['info'],
                'log' => base64_encode((string) $stand['log']),
                'offset' => (int) $stand['offset'],
            ];
        }

        throw new RuntimeException(t('hosting.invalid_request'));
    }

    /**
     * Node.js auf dem Knoten. Geprüft wird hier: ihm gehören Konto, Unit und Port.
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function nodejs(array $site, string $operation, array $input): array
    {
        if (!NodeApps::available()) {
            throw new RuntimeException(t('nodejs.not_installed'));
        }
        if (!SiteIsolation::enabled($site)) {
            throw new RuntimeException(t('nodejs.needs_isolation'));
        }

        if ($operation === 'nodejs-queue') {
            NodeApps::queue($site, $this->text($input, 'action', 20));

            return ['ok' => true];
        }
        if ($operation === 'nodejs-status') {
            $stand = NodeApps::state($site, max(0, (int) ($input['since'] ?? 0)));

            return [
                'job' => $stand['job'],
                'info' => $stand['info'],
                'log' => base64_encode((string) $stand['log']),
                'offset' => (int) $stand['offset'],
            ];
        }
        if ($operation === 'nodejs-config') {
            $config = $input['config'] ?? null;
            if (!is_array($config)) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }

            return ['ok' => true, 'warning' => NodeApps::saveConfig($site, $config)];
        }
        if ($operation === 'nodejs-service') {
            $action = $this->text($input, 'action', 20);
            if ($action === 'status') {
                return ['status' => NodeApps::status($site)];
            }
            if ($action === 'logs') {
                return ['output' => base64_encode(NodeApps::logs($site, (int) ($input['lines'] ?? 200)))];
            }
            if (!in_array($action, NodeApps::SERVICE, true)) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }

            return NodeApps::service($site, $action);
        }

        throw new RuntimeException(t('hosting.invalid_request'));
    }

    /**
     * @param array<string, mixed> $site
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function composer(array $site, string $operation, array $input): array
    {
        if (!ComposerManager::available()) {
            throw new RuntimeException(t('composer.not_installed'));
        }

        // Geprüft wird hier und nicht auf dem Hauptserver: ihm gehören weder
        // das Chroot noch das Konto, unter dem Composer laufen wird.
        if (!SiteIsolation::enabled($site) && !ComposerManager::separateWebUser()) {
            throw new RuntimeException(t('composer.needs_account'));
        }

        if ($operation === 'composer-queue') {
            $pakete = $input['packages'] ?? [];

            if (!is_array($pakete) || count($pakete) > 40) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }

            foreach ($pakete as $name) {
                if (!is_string($name) || !ComposerManager::validPackage($name)) {
                    throw new RuntimeException(t('hosting.invalid_request'));
                }
            }

            ComposerManager::queue($site, $this->text($input, 'action', 20),
                array_values(array_map('strval', $pakete)), ['dev' => ($input['dev'] ?? false) === true]);

            return ['ok' => true];
        }

        if ($operation === 'composer-status') {
            $seit = (int) ($input['since'] ?? 0);
            $stand = ComposerManager::state($site, max(0, $seit));

            return [
                'job' => $stand['job'],
                'info' => $stand['info'],
                'log' => base64_encode((string) $stand['log']),
                'offset' => (int) $stand['offset'],
            ];
        }

        throw new RuntimeException(t('hosting.invalid_request'));
    }

    /**
     * WordPress und Schadcode-Suche für eine Webseite dieses Knotens. Jedes
     * Feld wird hier noch einmal geprüft, so wie im Hauptserver und im Helfer.
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function siteTool(array $site, string $operation, array $input): array
    {
        $verwalter = str_starts_with($operation, 'wordpress-') ? WordPress::class : MalwareScan::class;
        $vorgang = substr($operation, strpos($operation, '-') + 1);

        if ($vorgang === 'status') {
            $stand = $verwalter::state($site, max(0, (int) ($input['since'] ?? 0)));

            return ['job' => $stand['job'], 'info' => $stand['info'], 'log' => base64_encode((string) $stand['log']),
                'offset' => (int) $stand['offset']];
        }
        if (!$verwalter::available()) {
            throw new RuntimeException(t($verwalter === WordPress::class ? 'wordpress.not_installed' : 'malware.not_installed'));
        }

        if ($vorgang === 'queue') {
            $pakete = $input['packages'] ?? [];
            if (!is_array($pakete) || count($pakete) > 40) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }
            foreach ($pakete as $name) {
                if (!is_string($name) || !$verwalter::validPackage($name)) {
                    throw new RuntimeException(t('hosting.invalid_request'));
                }
            }
            $extra = [];
            if ($verwalter === WordPress::class) {
                $extra['parts'] = array_values(array_intersect((array) ($input['parts'] ?? []), ['core', 'plugins', 'themes']));
                $extra['fixes'] = array_values(array_intersect(WordPress::FIX_STEPS, (array) ($input['fixes'] ?? [])));
                foreach (['smart', 'minor', 'salts', 'activate', 'auto'] as $schalter) {
                    $extra[$schalter] = ($input[$schalter] ?? false) === true;
                }
                foreach (['from' => 253, 'to' => 253, 'snapshot' => 20, 'user' => 60] as $feld => $laenge) {
                    $extra[$feld] = $this->text($input, $feld, $laenge);
                }
            } else {
                $dateien = $input['files'] ?? [];
                if (!is_array($dateien) || count($dateien) > 50) {
                    throw new RuntimeException(t('hosting.invalid_request'));
                }
                $extra['files'] = array_values(array_filter($dateien,
                    static fn ($d): bool => is_string($d) && MalwareScan::validFile($d)));
                $extra['entry'] = $this->text($input, 'entry', 40);
            }
            $verwalter::queue($site, $this->text($input, 'action', 30), array_values(array_map('strval', $pakete)), $extra);

            return ['ok' => true];
        }

        if ($verwalter === WordPress::class && $vorgang === 'login') {
            $user = $this->text($input, 'user', 60);
            $link = WordPress::loginLink($site, $user);

            return ['url' => $link['url'], 'user' => $link['user']];
        }

        if ($verwalter === WordPress::class && $vorgang === 'settings') {
            $auto = $this->text($input, 'auto_update', 10);
            $webserver = WordPress::saveSettings($site, ($input['harden'] ?? false) === true, ($input['xmlrpc'] ?? false) === true,
                $auto, ($input['smart'] ?? false) === true);

            return ['ok' => true, 'warning' => $webserver ? HostedProtection::applyVhost($site) : ''];
        }

        throw new RuntimeException(t('hosting.invalid_request'));
    }

    /**
     * @param array<string, mixed> $site
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function terminal(?array $site, string $operation, array $input): array
    {
        // Eine Servershell dieses Knotens gehört keiner Webseite. Sie wird
        // deshalb ohne Schlüssel angesprochen, und der Hauptserver muss sie
        // ausdrücklich verlangen — ein fehlender Schlüssel allein genügt
        // nicht, sonst wäre jeder nicht auffindbare Schlüssel ein Weg zur
        // Servershell.
        $servershell = (string) ($input['scope'] ?? '') === 'admin';

        if (!$servershell && $site === null) {
            throw new RuntimeException(t('hosting.invalid_request'));
        }

        if ($operation === 'terminal-open') {
            if ($servershell) {
                if (!Terminal::available() && Terminal::adminAccount() !== '') {
                    throw new RuntimeException(t('terminal.not_installed'));
                }

                $token = Terminal::open(['id' => 0], null,
                    (int) ($input['columns'] ?? 80), (int) ($input['rows'] ?? 24), false);

                return ['token' => $token, 'account' => Terminal::adminAccountName()];
            }

            if (!Terminal::available()) {
                throw new RuntimeException(t('terminal.not_installed'));
            }

            if ($site === null || !SiteIsolation::enabled($site)) {
                throw new RuntimeException(t('terminal.not_allowed'));
            }

            if (!is_file('/var/lib/sernuvio/site-jails/' . SiteIsolation::account($site) . '/bin/busybox')) {
                Terminal::prepare($site);
            }

            // Kein Konto, keine Grenze je Konto: auf diesem Rechner sind alle
            // Sitzungen derselbe Aufrufer, nämlich der Hauptserver. Seine
            // Grenze hat er vor dem Weiterreichen selbst angewendet.
            $token = Terminal::open(['id' => 0], $site,
                (int) ($input['columns'] ?? 80), (int) ($input['rows'] ?? 24), false);

            return ['token' => $token, 'account' => SiteIsolation::account($site)];
        }

        $sitzung = Terminal::nodeSession((string) ($input['token'] ?? ''),
            $servershell ? 0 : (int) $site['id']);
        if ($sitzung === null) {
            throw new RuntimeException(t('terminal.not_allowed'));
        }

        $token = (string) $input['token'];

        if ($operation === 'terminal-input') {
            $roh = base64_decode((string) ($input['data'] ?? ''), true);
            if ($roh === false || strlen($roh) > 65536) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }

            Terminal::write($token, $roh);

            return ['ok' => true];
        }

        if ($operation === 'terminal-output') {
            $ergebnis = Terminal::read($token, max(0, (int) ($input['since'] ?? 0)));

            return [
                'data' => base64_encode($ergebnis['data']),
                'offset' => $ergebnis['offset'],
                'closed' => $ergebnis['closed'],
                'reason' => $ergebnis['reason'],
            ];
        }

        if ($operation === 'terminal-close') {
            Terminal::stop($token);

            return ['ok' => true];
        }

        throw new RuntimeException(t('hosting.invalid_request'));
    }

    private function reply(int $status, array $data = [], string $message = ''): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => $status === 200, 'data' => $data, 'message' => $message],
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
