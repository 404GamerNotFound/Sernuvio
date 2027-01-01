<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\SecurityAudit;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\View;

/** Sicherheitsprüfung über alle Webseiten und den Server (nur Administratoren). */
final class SecurityAuditController
{
    public function show(array $params = []): void
    {
        View::render('security/audit', [
            'title' => t('secaudit.title'),
            'breadcrumb' => [['label' => t('secaudit.title')]],
            'audit' => SecurityAudit::run(),
            'job' => SecurityAudit::toolJob(),
            'canInstall' => UpdateManager::isEnabled() && (new UpdateManager())->readiness()['ok'],
        ]);
    }

    /** Ein fehlendes Werkzeug einrichten. */
    public function install(array $params = []): void
    {
        try {
            SecurityAudit::install(Input::text('tool'));
            Flash::set('success', t('secaudit.tool_started'));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
        Response::redirect('/security-audit');
    }
}
