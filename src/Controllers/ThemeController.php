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

    /** Farben des Panels für das Webmail. Eine Störung darf dort nicht das Aussehen kosten, deshalb nie ein Fehler. */
    public function webmail(array $params = []): void
    {
        header('Content-Type: text/css; charset=utf-8');
        header('Cache-Control: public, max-age=300');
        try {
            echo Themes::webmail(Themes::current());
        } catch (\Throwable $fehler) {
            error_log('Theme: ' . $fehler->getMessage());
        }
    }

    public function index(array $params = []): void
    {
        View::render('settings/themes', [
            'title' => t('themes.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('themes.title')]],
            'themes' => Themes::all(),
            'active' => Themes::active(),
            'custom' => Themes::custom(),
        ]);
    }

    public function customize(array $params = []): void
    {
        $this->run(static function (): string {
            $werte = [];
            if (Input::text('reset') !== '1') {
                foreach (['font', ...array_keys(Themes::STYLE), ...array_keys(Themes::CHOICES)] as $name) {
                    $werte[$name] = Input::text($name);
                }
                $werte['accent'] = Input::text('own_accent') === '1' ? Input::text('accent') : '';
            }
            Themes::saveCustom($werte);
            AuditLog::record('theme_customized', implode(', ', array_keys(Themes::custom())));

            return t(Themes::custom() === [] ? 'themes.custom_reset' : 'themes.custom_saved');
        });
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
