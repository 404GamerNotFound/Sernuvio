<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\NotificationManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;

final class NotificationController
{
    public const PATH = '/settings/system/notifications';

    private const ENCRYPTIONS = ['starttls', 'ssl', 'none'];

    public function show(array $params = []): void
    {
        $this->render();
    }

    public function save(array $params = []): void
    {
        $eingabe = $this->read();

        if ($eingabe['error'] !== null) {
            Flash::set('danger', t($eingabe['error']));
            Response::redirect(self::PATH);
        }

        (new NotificationManager())->save($eingabe['values']);

        Flash::set('success', t('notifications.saved'));
        Response::redirect(self::PATH);
    }

    public function test(array $params = []): void
    {
        try {
            (new NotificationManager())->sendTest();
            Flash::set('success', t('notifications.test_sent'));
        } catch (RuntimeException $fehler) {
            Flash::set('danger', t('notifications.test_failed', ['error' => $fehler->getMessage()]));
        }

        Response::redirect(self::PATH);
    }

    /**
     * Liest das Formular und prüft es. Das Kennwort wird nicht gelesen, wenn
     * das Feld leer ist: dann bleibt das bisherige.
     *
     * @return array{values: array<string, mixed>, error: ?string}
     */
    private function read(): array
    {
        $enabled = Input::bool('enabled');
        $host = Input::text('smtp_host');
        $port = Input::int('smtp_port');
        $encryption = Input::text('smtp_encryption');
        $user = Input::text('smtp_user');
        $password = Input::raw('smtp_password');
        $from = Input::text('from_address');
        $to = Input::text('to_address');
        $notifyTasks = Input::bool('notify_failed_tasks');
        $webhook = Input::text('webhook_url');

        $values = [
            'enabled' => $enabled,
            'smtp_host' => $host,
            'smtp_port' => $port === 0 ? 587 : $port,
            'smtp_encryption' => $encryption,
            'smtp_user' => $user,
            'smtp_password' => $password,
            'from_address' => $from,
            'to_address' => $to,
            'cpu_percent' => $this->threshold('cpu_percent'),
            'memory_percent' => $this->threshold('memory_percent'),
            'disk_percent' => $this->threshold('disk_percent'),
            'notify_failed_tasks' => $notifyTasks,
            'webhook_url' => $webhook,
        ];

        if (!in_array($encryption, self::ENCRYPTIONS, true)) {
            return ['values' => $values, 'error' => 'notifications.error_encryption'];
        }

        if ($values['smtp_port'] < 1 || $values['smtp_port'] > 65535) {
            return ['values' => $values, 'error' => 'notifications.error_port'];
        }

        if (preg_match('/[\r\n\x00]/', $host . $user . $from . $to) === 1) {
            return ['values' => $values, 'error' => 'notifications.error_addresses'];
        }

        $webhookFehler = NotificationManager::webhookProblem($webhook);
        if ($webhookFehler !== null) {
            return ['values' => $values, 'error' => $webhookFehler];
        }

        $mailVoll = $host !== '' && $from !== '' && $to !== '';
        $mailTeil = $host !== '' || $from !== '' || $to !== '';

        if ($enabled) {
            if (!$mailVoll && $webhook === '') {
                return ['values' => $values, 'error' => 'notifications.error_addresses'];
            }

            // Halb ausgefüllte E-Mail-Angaben fallen sonst still weg
            if ($mailTeil && !$mailVoll) {
                return ['values' => $values, 'error' => 'notifications.error_addresses'];
            }

            if ($mailVoll && (filter_var($from, FILTER_VALIDATE_EMAIL) === false || filter_var($to, FILTER_VALIDATE_EMAIL) === false)) {
                return ['values' => $values, 'error' => 'notifications.error_addresses'];
            }
        }

        return ['values' => $values, 'error' => null];
    }

    private function threshold(string $field): int
    {
        $value = Input::int($field);

        return $value >= 1 && $value <= 100 ? $value : 90;
    }

    private function render(): void
    {
        View::render('settings/notifications', [
            'title' => t('notifications.title'),
            'breadcrumb' => [
                ['label' => t('nav.system'), 'url' => '/settings/system'],
                ['label' => t('notifications.title')],
            ],
            'settings' => (new NotificationManager())->settings(),
        ]);
    }
}
