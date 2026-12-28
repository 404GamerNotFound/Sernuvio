<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\QuotaManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\SiteLimits;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Quoten einer Webseite: Grenzen setzen und Belegung neu messen.
 *
 * Die Anzeige steckt im Reiter „Verbrauch" der Webseite; hier stehen nur die
 * beiden Vorgänge, die etwas ändern. Grenzen setzen darf nur ein Administrator —
 * wer sich seine eigene Quote hochschrauben kann, hat keine.
 */
final class QuotaController
{
    /** Die sechs Grenzen speichern. */
    public function save(array $params = []): void
    {
        $website = $this->open($params);
        $back = '/websites/' . (int) $website['id'] . '#sv-usage';

        if (!QuotaManager::isEnabled()) {
            Flash::set('error', t('flash.quota_off'));
            Response::redirect($back);
        }

        (new WebsiteRepository())->updateQuotas((int) $website['id'], [
            'quota_disk_mb' => QuotaManager::clampLimit(Input::int('quota_disk_mb')),
            'quota_db_mb' => QuotaManager::clampLimit(Input::int('quota_db_mb')),
            'quota_traffic_mb' => QuotaManager::clampLimit(Input::int('quota_traffic_mb')),
            'quota_databases' => QuotaManager::clampLimit(Input::int('quota_databases')),
            'quota_credentials' => QuotaManager::clampLimit(Input::int('quota_credentials')),
            'quota_tasks' => QuotaManager::clampLimit(Input::int('quota_tasks')),
        ]);

        if (isset($_POST['quota_cpu_percent'], $_POST['quota_memory_mb'])) {
            (new WebsiteRepository())->setLimits((int) $website['id'], SiteLimits::input(Input::text('quota_cpu_percent'), SiteLimits::MIN_CPU, 6400),
                SiteLimits::input(Input::text('quota_memory_mb'), SiteLimits::MIN_MEMORY, 1048576));
        }

        $aktion = Input::text('traffic_action');
        (new \Sernuvio\Repositories\WebsiteRepository())->updateTrafficAction(
            (int) $website['id'],
            in_array($aktion, QuotaManager::TRAFFIC_ACTIONS, true) ? $aktion : 'none'
        );

        Flash::set('success', t('flash.quota_saved'));
        Response::redirect($back);
    }

    /** Belegung sofort neu messen, statt auf den Planer zu warten. */
    public function measure(array $params = []): void
    {
        $website = $this->open($params);
        $back = '/websites/' . (int) $website['id'] . '#sv-usage';

        $ergebnis = (new QuotaManager())->measure($website);

        Flash::set('success', t('flash.quota_measured', [
            'size' => bytes_text($ergebnis['disk']),
            'count' => $ergebnis['files'],
        ]));

        Response::redirect($back);
    }

    /** @return array<string, mixed> */
    private function open(array $params): array
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        if ($website === null) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        return $website;
    }
}
