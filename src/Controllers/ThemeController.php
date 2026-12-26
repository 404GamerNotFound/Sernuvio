<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\Themes;
use Sernuvio\Core\View;

/** Aussehen des Panels: Themes über GitHub-Links hinzufügen, benutzen, aktualisieren, entfernen. */
final class ThemeController
{
    private const PATH = '/settings/themes';

    public function index(array $params = []): void
    {
        View::render('settings/themes', [
            'title' => t('themes.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('themes.title')]],
            'themes' => Themes::all(),
            'active' => Themes::active(),
        ]);
    }

    public function add(array $params = []): void
    {
        $this->run(static function (): string {
            $theme = Themes::add(Input::text('link'));
            AuditLog::record('theme_added', $theme['name'], Input::text('link'));

            return t('themes.added', ['name' => $theme['name']]);
        });
    }

    public function activate(array $params = []): void
    {
        $this->run(static function (): string {
            $key = Input::text('theme');
            Themes::activate($key);
            AuditLog::record('theme_activated', $key === '' ? 'Sernuvio' : Themes::all()[$key]['theme']['name']);

            return t('themes.activated');
        });
    }

    public function refresh(array $params = []): void
    {
        $this->run(static function () use ($params): string {
            $theme = Themes::refresh((string) $params['theme']);
            AuditLog::record('theme_updated', $theme['name']);

            return t('themes.updated', ['name' => $theme['name']]);
        });
    }

    public function destroy(array $params = []): void
    {
        $this->run(static function () use ($params): string {
            $key = (string) $params['theme'];
            $name = Themes::all()[$key]['theme']['name'] ?? '';
            Themes::remove($key);
            AuditLog::record('theme_removed', $name);

            return t('themes.removed');
        });
    }

    private function run(callable $aktion): never
    {
        try {
            Flash::set('success', $aktion());
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect(self::PATH);
    }
}
