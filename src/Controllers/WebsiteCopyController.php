<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Core\WebsiteCopy;
use Sernuvio\Repositories\WebsiteRepository;

final class WebsiteCopyController
{
    public function show(array $params): void
    {
        $source = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        $copy = new WebsiteCopy();
        if ($source === null || !$copy->available($source)) {
            http_response_code(404);
            View::render('error', ['title' => t('website_copy.title'), 'code' => 404, 'message' => t('website_copy.unavailable')]);
            return;
        }
        $databases = $copy->databases($source);
        View::render('websites/copy', [
            'title' => t('website_copy.title'),
            'breadcrumb' => [
                ['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => $source['name'], 'url' => '/websites/' . (int) $source['id']],
                ['label' => t('website_copy.title')],
            ],
            'source' => $source, 'hasDatabases' => $databases['mysql'] !== [] || $databases['sqlite'] !== [],
        ]);
    }

    public function store(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        try {
            // Finish an in-progress copy if the client disconnects.
            ignore_user_abort(true);
            set_time_limit(0);
            $result = (new WebsiteCopy())->create($id, Input::text('name'), strtolower(Input::text('domain')), Input::bool('databases'));
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
            Response::redirect('/websites/' . $id . '/copy');
        }
        Flash::set('success', t('website_copy.created'));
        if ($result['mysql'] !== []) {
            $names = [];
            foreach ($result['mysql'] as $source => $destination) {
                $names[] = $source . ' → ' . $destination;
            }
            Flash::set('info', t('website_copy.mysql_mapping', ['mapping' => implode(', ', $names)]));
        }
        Response::redirect('/websites/' . (int) $result['id']);
    }
}
