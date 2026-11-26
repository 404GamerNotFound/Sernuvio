<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Auth;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\SiteIsolation;
use Sernuvio\Core\Terminal;
use Sernuvio\Core\View;
use Sernuvio\Repositories\TerminalRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Das Web-Terminal.
 *
 * Zwei Dinge, die beim Lesen auffallen sollen:
 *
 * **Jeder Abruf prüft neu.** Nicht nur das Öffnen. Eine Sitzungskennung ist
 * kein Ausweis — sie steht in Adressen, Protokollen und Verläufen. Geprüft
 * wird gegen das angemeldete Konto, bei Eingabe, Ausgabe und Schluss gleich.
 *
 * **Ausgabe und Eingabe laufen als Base64.** Nicht aus Vorsicht vor Angriffen,
 * sondern weil eine Shell keine Zeichenkette ausgibt, sondern einen Bytestrom:
 * Steuerzeichen, halbe UTF-8-Folgen an der Puffergrenze, eine Datei, die
 * jemand versehentlich mit `cat` öffnet. Wer das durch json_encode schickt,
 * bekommt irgendwann eine Antwort, die kein JSON mehr ist.
 */
final class TerminalController
{
    /**
     * Was nur diese beiden Seiten brauchen.
     *
     * xterm.js sind knapp 300 KB. Die gehören nicht in jede Seite des Panels,
     * sondern dorthin, wo ein Terminal steht.
     */
    private const ASSETS = [
        'styles' => ['/assets/vendor/xterm.css'],
        'scripts' => [
            '/assets/vendor/xterm.js',
            '/assets/vendor/xterm-addon-fit.js',
            '/assets/terminal.js',
        ],
    ];

    /** Der Reiter an einer Webseite. */
    public function website(array $params = []): void
    {
        $website = $this->website_($params);

        View::render('terminal/website', [
            'title' => t('terminal.title'),
            'breadcrumb' => [
                ['label' => t('nav.websites'), 'url' => '/websites'],
                ['label' => (string) $website['name'], 'url' => '/websites/' . (int) $website['id']],
                ['label' => t('terminal.title')],
            ],
            'website' => $website,
            'ready' => Terminal::available(),
            'account' => SiteIsolation::account($website),
        ] + self::ASSETS);
    }

    /** Die Servershell. */
    public function admin(): void
    {
        $knoten = [];
        foreach (ClusterHosting::nodes() as $id => $node) {
            $knoten[$id] = (string) $node['name'];
        }

        View::render('terminal/admin', [
            'title' => t('terminal.server_title'),
            'breadcrumb' => [['label' => t('terminal.server_title')]],
            // Für eine Shell auf einem Knoten muss hier nichts eingerichtet
            // sein — das entscheidet der Knoten. Bereit ist die Seite also
            // auch dann, wenn es überhaupt einen Knoten gibt.
            'ready' => Terminal::available() || Terminal::adminAccount() === '' || $knoten !== [],
            'account' => Terminal::adminAccount(),
            'nodes' => $knoten,
            'sessions' => (new TerminalRepository())->recent(25),
        ] + self::ASSETS);
    }

    /** Eine Sitzung an einer Webseite beginnen. */
    public function openWebsite(array $params = []): void
    {
        $website = $this->website_($params);

        $this->start($website);
    }

    /** Eine Servershell beginnen. */
    /**
     * Eine Servershell beginnen — hier oder auf einem Knoten.
     *
     * Ohne Angabe: dieser Server. Das ist die Vorgabe und nicht nur
     * Bequemlichkeit — eine Shell auf einem fremden Rechner soll man
     * ausgewählt haben und nicht versehentlich bekommen.
     */
    public function openAdmin(): void
    {
        if (!Auth::isAdmin()) {
            $this->json(['error' => t('terminal.not_allowed')], 403);

            return;
        }

        $server = Input::text('server');

        if ($server === '' || $server === 'local') {
            $this->start(null);

            return;
        }

        $user = Auth::user();

        if ($user === null || preg_match('/^\d{1,9}$/D', $server) !== 1) {
            $this->json(['error' => t('terminal.unknown_server')], 400);

            return;
        }

        try {
            $token = Terminal::openAdminRemote($user, (int) $server,
                (int) Input::int('columns'), (int) Input::int('rows'));
        } catch (RuntimeException $fehler) {
            $this->json(['error' => $fehler->getMessage()], 409);

            return;
        }

        $this->json(['token' => $token]);
    }

    public function input(array $params = []): void
    {
        [$token, $meta] = $this->session($params);
        if ($token === null) {
            return;
        }

        $roh = base64_decode(Input::text('data'), true);

        // Mehr als das tippt niemand. Ein Einfügen aus der Zwischenablage ist
        // größer, aber nicht unbegrenzt — und was hier hereinkommt, landet
        // ungeprüft in einer Shell.
        if ($roh === false || strlen($roh) > 65536) {
            $this->json(['error' => 'input'], 400);

            return;
        }

        try {
            Terminal::write($token, $roh);
        } catch (RuntimeException $fehler) {
            $this->json(['error' => $fehler->getMessage()], 502);

            return;
        }

        $this->json(['ok' => true]);
    }

    public function output(array $params = []): void
    {
        [$token, $meta] = $this->session($params);
        if ($token === null) {
            return;
        }

        $seit = Input::query('since');
        $seit = preg_match('/^\d{1,18}$/D', $seit) === 1 ? (int) $seit : 0;

        try {
            $ergebnis = Terminal::read($token, $seit);
        } catch (RuntimeException $fehler) {
            $this->json(['error' => $fehler->getMessage()], 502);

            return;
        }

        $this->json([
            'data' => base64_encode($ergebnis['data']),
            'offset' => $ergebnis['offset'],
            'closed' => $ergebnis['closed'],
            'reason' => $ergebnis['reason'],
        ]);
    }

    public function close(array $params = []): void
    {
        [$token, $meta] = $this->session($params);
        if ($token === null) {
            return;
        }

        Terminal::stop($token);
        $this->json(['ok' => true]);
    }

    /** @param array<string, mixed>|null $website */
    private function start(?array $website): void
    {
        $user = Auth::user();
        if ($user === null) {
            $this->json(['error' => 'auth'], 403);

            return;
        }

        $spalten = (int) Input::int('columns');
        $zeilen = (int) Input::int('rows');

        try {
            if ($website !== null && !Terminal::isRemote($website)) {
                // Das Jail einer isolierten Webseite ist für internal-sftp
                // gebaut und darum leer. Eine Shell braucht etwas darin.
                // Liegt die Webseite auf einem Nebenserver, macht das der
                // Knoten für sich selbst — sein Jail steht auf seiner Platte.
                //
                // Bei **jedem** Öffnen, nicht nur wenn busybox fehlt: im Jail
                // liegen Kopien, und Kopien veralten. Ist busybox dynamisch
                // gebunden, liegen dort auch seine Bibliotheken, und nach
                // einem libc-Update wäre das Jail sonst das einzige auf dem
                // Server, das noch die alte trägt — mit einem ENOENT auf eine
                // Datei, die sichtbar da ist. Der Helfer überspringt, was
                // schon stimmt; das kostet nichts gegen einen Menschen, der
                // ein Terminal aufmacht.
                Terminal::prepare($website);
            }

            $token = $website !== null && Terminal::isRemote($website)
                ? Terminal::openRemote($user, $website, $spalten, $zeilen)
                : Terminal::open($user, $website, $spalten, $zeilen);
        } catch (RuntimeException $fehler) {
            $this->json(['error' => $fehler->getMessage()], 409);

            return;
        }

        $this->json(['token' => $token]);
    }

    /**
     * Die Webseite laden und prüfen, dass dieses Konto hier ein Terminal
     * öffnen darf.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function website_(array $params): array
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        if ($website === null || !Terminal::allowedOnWebsite($website)) {
            // Nicht vorhanden und nicht erlaubt sehen gleich aus. Ein
            // Unterschied wäre die Auskunft, welche Webseiten es gibt.
            Flash::set('error', t('terminal.not_allowed'));
            Response::redirect('/websites');
        }

        return $website;
    }

    /**
     * Eine laufende Sitzung dieses Kontos.
     *
     * @param array<string, mixed> $params
     * @return array{0: string|null, 1: array<string, mixed>|null}
     */
    private function session(array $params): array
    {
        $user = Auth::user();
        $token = (string) ($params['token'] ?? '');

        if ($user === null) {
            $this->json(['error' => 'auth'], 403);

            return [null, null];
        }

        $meta = Terminal::session($token, $user);

        if ($meta === null) {
            $this->json(['error' => 'session'], 404);

            return [null, null];
        }

        // Die Freischaltung kann während einer laufenden Sitzung entzogen
        // worden sein. Dann endet sie hier und nicht erst beim Zeitablauf.
        //
        // Beide Webseiten-Arten zählen hier gleich: `site` liegt auf diesem
        // Server, `remote` auf einem Knoten. Prüfte man nur `site`, fiele
        // jede Sitzung auf einem Knoten in den Administratorenzweig darunter —
        // und ein Kunde, dessen Webseite auf einem Nebenserver liegt,
        // bekäme ab dem ersten Tastendruck 403.
        if (in_array((string) $meta['mode'], ['site', 'remote'], true)) {
            $website = (new WebsiteRepository())->find((int) $meta['website_id']);

            if ($website === null || !Terminal::allowedOnWebsite($website)) {
                Terminal::stop($token);
                $this->json(['error' => 'revoked'], 403);

                return [null, null];
            }
        } elseif (!Auth::isAdmin()) {
            Terminal::stop($token);
            $this->json(['error' => 'revoked'], 403);

            return [null, null];
        }

        return [$token, $meta];
    }


    /** @param array<string, mixed> $daten */
    private function json(array $daten, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        echo json_encode($daten, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function fail(int $status, string $meldung): void
    {
        http_response_code($status);
        View::render('error', [
            'title' => t('error.title', ['code' => $status]),
            'code' => $status,
            'message' => $meldung,
        ]);
    }
}
