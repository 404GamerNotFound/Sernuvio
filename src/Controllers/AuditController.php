<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\View;
use Sernuvio\Repositories\AuditRepository;

/** Ereignisprotokoll ansehen. Die Route ist nur für Administratoren freigegeben. */
final class AuditController
{
    private const PER_PAGE = 50;

    public function index(array $params = []): void
    {
        $repository = new AuditRepository();
        $gesamt = $repository->count();
        $seiten = max(1, (int) ceil($gesamt / self::PER_PAGE));

        $roh = filter_var($_GET['seite'] ?? '1', FILTER_VALIDATE_INT);
        $seite = min($seiten, max(1, $roh === false ? 1 : $roh));

        View::render('audit/index', [
            'title' => t('audit.title'),
            'breadcrumb' => [['label' => t('audit.title')]],
            'eintraege' => $repository->page(self::PER_PAGE, ($seite - 1) * self::PER_PAGE),
            'seite' => $seite,
            'seiten' => $seiten,
        ]);
    }
}
