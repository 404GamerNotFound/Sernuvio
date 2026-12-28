<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\MailLists;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;

final class MailListController
{
    public function save(array $params = []): void
    {
        $this->attempt(static fn (): string => MailLists::save(Input::int('id'), array_map(static fn (string $f): string => Input::raw($f),
            array_combine($f = ['domain_id', 'local_part', 'title', 'contact', 'post', 'reply', 'members', 'posters'], $f))));
    }

    public function delete(array $params = []): void
    {
        $this->attempt(static fn (): string => MailLists::delete(Input::int('id')));
    }

    /** Seite hinter dem Abmeldelink. Öffnen allein meldet niemanden ab: Virenscanner rufen Links von selbst auf. */
    public function confirm(array $params = []): void
    {
        $this->page(false);
    }

    /** Abmelden, von der Seite oder direkt vom Mailprogramm (One-Click nach RFC 8058). */
    public function leave(array $params = []): void
    {
        $this->page(true);
    }

    private function page(bool $jetzt): void
    {
        [$id, $adresse, $summe] = [(int) ($_GET['l'] ?? 0), is_string($_GET['m'] ?? null) ? $_GET['m'] : '', is_string($_GET['s'] ?? null) ? $_GET['s'] : ''];
        $liste = MailLists::check($id, $adresse, $summe);
        $fertig = false;
        if ($liste !== null && $jetzt) {
            try {
                MailLists::leave($liste, $adresse);
            } catch (RuntimeException $e) {
                // Gespeichert ist es; der nächste Abgleich zieht nach
                error_log('Abmeldung von einer Liste: ' . $e->getMessage());
            }
            $fertig = true;
        }
        http_response_code($liste === null ? 404 : 200);
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        View::render('mail/leave', ['title' => t('mail_list.leave_title'), 'liste' => $liste === null ? '' : ($liste['title'] ?: $liste['local_part'] . '@' . $liste['domain']), 'adresse' => $adresse,
            'ziel' => '/list/leave?' . http_build_query(['l' => $id, 'm' => $adresse, 's' => $summe]), 'fertig' => $fertig], 'layout-plain');
    }

    /** @param callable(): string $vorgang */
    private function attempt(callable $vorgang): never
    {
        try {
            Flash::set('success', $vorgang());
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect('/mail#sv-lists');
    }
}
