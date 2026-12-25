<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\SecurityAudit;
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
        ]);
    }
}
