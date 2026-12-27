<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\ServerBackup;
use Sernuvio\Core\View;

/** Sicherung des ganzen Servers (`/settings/server-backup`, nur Administratoren). */
final class ServerBackupController
{
    private const BACK = '/settings/server-backup';
    private const FIELDS = ['type', 'host', 'port', 'user', 'sftp_path', 'endpoint', 'bucket', 'region', 'key_id', 'local_path', 'hour', 'daily', 'weekly', 'monthly', 'enabled'];

    public function show(array $params = []): void
    {
        $stand = null;
        $fehler = '';
        try {
            $stand = ServerBackup::status();
        } catch (RuntimeException $e) {
            $fehler = $e->getMessage();
        }
        $form = $_SESSION['server_backup_form'] ?? null;
        unset($_SESSION['server_backup_form']);
        View::render('settings/server-backup', [
            'title' => t('server_backup.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('server_backup.title')]],
            'state' => $stand,
            'error' => $fehler,
            'recoverySaved' => $stand !== null && ServerBackup::recoverySaved($stand),
            // Eingaben nach einem Fehler und der noch nicht bestätigte Host-Schlüssel
            'form' => is_array($form) ? $form : null,
        ]);
    }

    public function save(array $params = []): void
    {
        $eingabe = [];
        foreach (self::FIELDS as $feld) {
            $eingabe[$feld] = Input::text($feld);
        }
        try {
            $auftrag = ServerBackup::request($eingabe + ['secret' => Input::raw('secret')]);
            if ($auftrag['target']['type'] === 'sftp') {
                $stand = ServerBackup::status()['target'];
                $gleich = $stand['host'] === $auftrag['target']['host'] && $stand['port'] === $auftrag['target']['port'];
                $schluessel = Input::text('hostkey') ?: ($gleich ? $stand['hostkey'] : '');
                if ($schluessel === '') {
                    // Erst zeigen, wem die Zugangsdaten gegeben werden
                    $_SESSION['server_backup_form'] = $eingabe + ['scan' => ServerBackup::scan($auftrag['target']['host'], $auftrag['target']['port'])];
                    Response::redirect(self::BACK . '#sv-backup-target');
                }
                $auftrag['target']['hostkey'] = $schluessel;
            }
            set_time_limit(330);
            ServerBackup::save($auftrag);
            Flash::set('success', t('server_backup.saved'));
        } catch (RuntimeException $e) {
            $_SESSION['server_backup_form'] = $eingabe;
            Flash::set('error', $e->getMessage());
        }
        Response::redirect(self::BACK);
    }

    public function key(array $params = []): void
    {
        $this->attempt(static fn () => ServerBackup::createKey());
    }

    public function run(array $params = []): void
    {
        $this->attempt(static function (): void {
            ServerBackup::start();
            Flash::set('success', t('server_backup.started'));
        });
    }

    public function recovery(array $params = []): void
    {
        $this->attempt(static function (): void {
            if (!Auth::confirmPassword(Input::raw('current_password'))) {
                throw new RuntimeException(t('flash.account_current_wrong'));
            }
            $datei = ServerBackup::recovery();
            header('Content-Type: application/json');
            header('Content-Disposition: attachment; filename="sernuvio-wiederherstellung.json"');
            header('Cache-Control: no-store');
            header('Content-Length: ' . strlen($datei));
            echo $datei;
            exit;
        });
    }

    private function attempt(callable $vorgang): never
    {
        try {
            $vorgang();
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect(self::BACK);
    }
}
