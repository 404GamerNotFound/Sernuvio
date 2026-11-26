<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\CmsInstaller;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\SiteIsolation;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

final class SiteIsolationController
{
    public function enable(array $params): void
    {
        $this->perform($params, static function (SiteIsolation $isolation, array $site): void {
            $isolation->enable($site);
        }, 'isolation.enabled_message');
    }

    public function grant(array $params): void
    {
        $this->updateKey($params, 'grant', 'isolation.added');
    }

    public function revoke(array $params): void
    {
        $this->updateKey($params, 'revoke', 'isolation.revoked');
    }

    private function updateKey(array $params, string $action, string $success): void
    {
        $this->perform($params, static function (SiteIsolation $isolation, array $site) use ($action): void {
            if (!SiteIsolation::enabled($site) || !SiteIsolation::available()) {
                throw new \RuntimeException(t('isolation.unavailable'));
            }
            $isolation->run($site, $action, ['key' => SiteIsolation::key(Input::text('public_key'))]);
        }, $success);
    }

    private function perform(array $params, callable $operation, string $success): void
    {
        $id = (int) ($params['id'] ?? 0);
        $lock = CmsInstaller::lockWebsite($id);
        $website = (new WebsiteRepository())->find($id);
        if ($website === null) {
            http_response_code(404);
            return;
        }

        try {
            if (CmsInstaller::busy($id)) {
                throw new \RuntimeException(t('cms.working'));
            }
            $operation(new SiteIsolation(), $website);
            Flash::set('success', t($success));
        } catch (Throwable $error) {
            Flash::set('error', mb_substr($error->getMessage(), 0, 2000));
        }

        Response::redirect('/websites/' . $id . '?tab=access#sv-isolation');
    }
}
