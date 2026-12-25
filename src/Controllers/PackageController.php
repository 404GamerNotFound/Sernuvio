<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PackageJobs;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Die gemeinsame Oberfläche von Composer und Python.
 *
 * Vier Abrufe, für beide gleich: die Seite zeigen, einen Vorgang anstoßen,
 * Zustand und Protokoll nachreichen, ein abgeschlossenes Protokoll
 * wegräumen. Was sich unterscheidet, steht in den beiden Unterklassen — und
 * das ist wenig genug, dass es kein zweites Mal dieselben hundertfünfzig
 * Zeilen rechtfertigt.
 *
 * **Die Prüfung ist dieselbe wie beim Terminal**: die Kennung in der Adresse
 * beweist nichts, geprüft wird bei jedem Abruf gegen das angemeldete Konto.
 * Und hier gilt nicht „freigeschaltet heißt ansehen" — wer Composer oder pip
 * darf, führt Code aus. Dass dieser Code als Konto der Webseite läuft und
 * nicht als Panel-Benutzer, ist die ganze Begründung für den Umweg über den
 * Helfer; siehe src/Core/PackageJobs.php.
 */
abstract class PackageController
{
    /** @return class-string<PackageJobs> */
    abstract protected static function manager(): string;

    /** Der Name in der Adresse, in der Vorlage und in den Sprachschlüsseln. */
    abstract protected static function name(): string;

    /**
     * Felder, die nur dieses Werkzeug kennt, aus der Eingabe.
     *
     * @return array<string, mixed>
     */
    protected static function extra(): array
    {
        return [];
    }

    /**
     * Zusätzliche Werte für die Vorlage, die nur dieses Werkzeug kennt.
     *
     * @param array<string, mixed> $website
     * @param array<string, mixed> $stand
     * @return array<string, mixed>
     */
    protected static function viewData(array $website, array $stand): array
    {
        return [];
    }

    public function show(array $params = []): void
    {
        $website = $this->website($params);
        $verwalter = static::manager();
        $name = static::name();

        try {
            $stand = $verwalter::state($website);
        } catch (RuntimeException $fehler) {
            // Der Knoten ist nicht erreichbar. Die Seite soll trotzdem
            // aufgehen und sagen, woran es liegt.
            $stand = ['job' => null, 'info' => [], 'log' => '', 'offset' => 0,
                'error' => $fehler->getMessage()];
        }

        View::render($name . '/index', static::viewData($website, $stand) + [
            'title' => t($name . '.title'),
            'breadcrumb' => [
                ['label' => t('nav.websites'), 'url' => '/websites'],
                ['label' => (string) $website['name'], 'url' => '/websites/' . (int) $website['id']],
                ['label' => t($name . '.title')],
            ],
            'website' => $website,
            'ready' => $verwalter::available() || $verwalter::isRemote($website),
            'reason' => $verwalter::unavailableReason($website),
            'info' => $stand['info'] ?? [],
            'job' => $stand['job'] ?? null,
            'log' => (string) ($stand['log'] ?? ''),
            'offset' => (int) ($stand['offset'] ?? 0),
            'error' => (string) ($stand['error'] ?? ''),
            'scripts' => ['/assets/package-jobs.js'],
        ]);
    }

    /** Einen Vorgang anstoßen. */
    public function run(array $params = []): void
    {
        $website = $this->website($params);
        $verwalter = static::manager();

        // Paketnamen kommen aus einem Textfeld: mehrere, durch Leerzeichen
        // oder Zeilenumbrüche getrennt. Geprüft wird jeder einzeln, und zwar
        // hier und noch einmal im Helfer.
        $pakete = array_values(array_filter(
            preg_split('/[\s,]+/', Input::text('packages')) ?: [],
            static fn (string $wert): bool => $wert !== ''
        ));

        try {
            $verwalter::queue($website, Input::text('action'), $pakete, static::extra());
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }

        Response::redirect($this->back($website));
    }

    /** Zustand und Protokoll, während etwas läuft. */
    public function status(array $params = []): void
    {
        $website = $this->website($params, false);

        if ($website === null) {
            $this->json(['error' => 'website'], 404);

            return;
        }

        $seit = Input::query('since');
        $seit = preg_match('/^\d{1,12}$/D', $seit) === 1 ? (int) $seit : 0;

        try {
            $stand = static::manager()::state($website, $seit);
        } catch (RuntimeException $fehler) {
            $this->json(['error' => $fehler->getMessage()], 502);

            return;
        }

        $job = $stand['job'] ?? null;

        $this->json([
            'state' => (string) ($job['state'] ?? ''),
            'action' => (string) ($job['action'] ?? ''),
            'exit' => (int) ($job['exit'] ?? 0),
            'log' => base64_encode((string) ($stand['log'] ?? '')),
            'offset' => (int) ($stand['offset'] ?? $seit),
            'packages' => count((array) (($stand['info'] ?? [])['packages'] ?? [])),
        ]);
    }

    /** Ein abgeschlossenes Protokoll wegräumen. */
    public function forget(array $params = []): void
    {
        $website = $this->website($params);
        $verwalter = static::manager();
        $id = (int) $website['id'];

        if (!$verwalter::busy($id)) {
            $verwalter::forget($id);
        }

        Response::redirect($this->back($website));
    }

    /** @param array<string, mixed> $website */
    protected function back(array $website): string
    {
        return '/websites/' . (int) $website['id'] . '/' . static::name();
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    protected function website(array $params, bool $redirect = true): ?array
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        if ($website === null || !static::manager()::allowedOnWebsite($website)) {
            if (!$redirect) {
                return null;
            }

            // Nicht vorhanden und nicht erlaubt sehen gleich aus.
            Flash::set('error', t(static::name() . '.not_allowed'));
            Response::redirect('/websites');
        }

        return $website;
    }

    /** @param array<string, mixed> $daten */
    protected function json(array $daten, int $status = 200): void
    {
        Response::json($daten, $status);
    }
}
