<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\App;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Plugins;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;

/** Plugins ansehen, ein- und ausschalten, einstellen. Auf den Server kommen sie nur mit bin/plugin.php. */
final class PluginController
{
    private const PATH = '/settings/system/plugins';
    private const TYPES = ['css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'svg' => 'image/svg+xml', 'png' => 'image/png',
        'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'woff2' => 'font/woff2'];

    public function index(array $params = []): void
    {
        View::render('settings/plugins', [
            'title' => t('plugins.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('plugins.title')]],
            'plugins' => Plugins::installed(),
            'bundled' => array_values(array_filter(array_map(static fn (string $d): ?array => Plugins::manifest($d), glob(App::root() . '/resources/plugins/*') ?: []))),
            'command' => 'sudo php ' . App::root() . '/bin/plugin.php',
        ]);
    }

    public function toggle(array $params = []): void
    {
        $key = (string) ($params['plugin'] ?? '');
        $an = Input::text('enabled') === '1';
        try {
            $an ? Plugins::enable($key) : Plugins::disable($key);
            AuditLog::record($an ? 'plugin_enabled' : 'plugin_disabled', $key);
            Flash::set('success', t($an ? 'plugins.enabled' : 'plugins.disabled'));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect(self::PATH);
    }

    public function settings(array $params = []): void
    {
        $plugin = Plugins::get((string) ($params['plugin'] ?? ''));
        if ($plugin === null || $plugin->fields() === []) {
            Response::redirect(self::PATH);
        }
        View::render('settings/plugin', [
            'title' => $plugin->name(),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('plugins.title'), 'url' => self::PATH], ['label' => $plugin->name()]],
            'plugin' => $plugin,
        ]);
    }

    public function save(array $params = []): void
    {
        $plugin = Plugins::get((string) ($params['plugin'] ?? ''));
        if ($plugin === null) {
            Response::redirect(self::PATH);
        }
        $werte = is_array($_POST['s'] ?? null) ? $_POST['s'] : [];
        try {
            foreach ($plugin->fields() as $name => $feld) {
                // Leeres Passwortfeld: das gespeicherte bleibt
                if (($feld['type'] ?? 'text') !== 'password' || ($werte[$name] ?? '') !== '') {
                    $plugin->saveSetting($name, $werte[$name] ?? '');
                }
            }
            AuditLog::record('plugin_settings', $plugin->key());
            Flash::set('success', t('plugins.saved'));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect(self::PATH . '/' . $plugin->key());
    }

    /** Datei aus assets/ eines eingeschalteten Plugins, auch vor der Anmeldung (Anmeldeseite). */
    public function asset(array $params = []): void
    {
        $plugin = Plugins::get((string) ($params['plugin'] ?? ''));
        $name = rawurldecode((string) ($params['file'] ?? ''));
        $art = self::TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
        $datei = $plugin?->path('assets/' . $name) ?? '';
        if ($art === null || preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/D', $name) !== 1 || !is_file($datei) || is_link($datei)) {
            http_response_code(404);

            return;
        }
        header('Content-Type: ' . $art);
        header('Content-Length: ' . filesize($datei));
        header('Cache-Control: public, max-age=2592000, immutable');
        readfile($datei);
    }
}
