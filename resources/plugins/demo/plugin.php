<?php
declare(strict_types=1);

use Plugin\Demo\Notes;
use Sernuvio\Plugin\Plugin;
use Sernuvio\Plugin\Refused;

// Hier wird nur angemeldet. Gearbeitet wird erst in den Funktionen, wenn das Panel sie aufruft.
return static function (Plugin $plugin): void {
    $notes = new Notes($plugin->db());

    // Einstellungen: Das Formular dazu baut das Panel
    $plugin->settings([
        'dashboard' => ['label' => 'set.dashboard', 'type' => 'bool', 'default' => true],
        'max' => ['label' => 'set.max', 'type' => 'number', 'default' => 2000, 'min' => 100, 'max' => 5000, 'hint' => 'set.max_hint'],
        'blocked' => ['label' => 'set.blocked', 'hint' => 'set.blocked_hint'],
    ]);

    // Eigene Seite und Eintrag in der Hauptleiste
    $plugin->menu('title', icon: 'edit');
    $plugin->page('/', static fn () => $plugin->render('list', ['notes' => $notes->all()], 'title'));

    // Bereich bei jeder Webseite, auch für ihren Besitzer, wenn sein Paket die Funktion hat
    $plugin->feature('notes', 'title', 'feature_hint');
    $plugin->websitePage('notes', 'title',
        show: static fn (array $website) => $plugin->render('note', ['website' => $website, 'text' => $notes->get((int) $website['id'])], 'title'),
        save: static function (array $website) use ($plugin, $notes): void {
            $text = trim((string) ($_POST['text'] ?? ''));
            if (mb_strlen($text) > $plugin->setting('max')) {
                throw new Refused($plugin->t('too_long', ['max' => $plugin->setting('max')]));
            }
            $notes->set((int) $website['id'], $text);
            $plugin->flash('success', 'saved');
        },
        icon: 'edit', group: 'data', access: 'user', feature: 'notes',
        note: static fn (array $website): string => $plugin->t($notes->get((int) $website['id']) === '' ? 'empty' : 'present'));

    // Startseite, eigenes CSS
    $plugin->assets('demo.css');
    $plugin->slot('dashboard', static fn (): string => $plugin->setting('dashboard') && ($alle = $notes->all()) !== []
        ? $plugin->partial('card', ['notes' => array_slice($alle, 0, 3)]) : '');

    // Ereignisse: vorher ablehnen, nachher aufräumen
    $plugin->on('website.creating', static function (array $e) use ($plugin): void {
        $wort = strtolower((string) $plugin->setting('blocked'));
        if ($wort !== '' && str_contains((string) $e['domain'], $wort)) {
            throw new Refused($plugin->t('refused', ['word' => $wort]));
        }
    });

    // Regelmäßige Aufgabe, Befehl für die Kommandozeile, REST-API, Systemprüfung
    $plugin->schedule('cleanup', '15 3 * * *', static fn () => $notes->cleanup());
    $plugin->command('count', static function () use ($notes): int {
        echo count($notes->all()), "\n";

        return 0;
    });
    $plugin->api('GET', '/notes', static fn (): array => $notes->all());
    $plugin->api('POST', '/notes/{website}', static function (array $params, array $body) use ($plugin, $notes): array {
        $website = $plugin->website((int) $params['website']) ?? throw new Refused('Unknown website');
        $notes->set((int) $website['id'], mb_substr((string) ($body['text'] ?? ''), 0, (int) $plugin->setting('max')));

        return ['saved' => true];
    });
    $plugin->check('title', static fn (): array => ['state' => 'ok', 'detail' => (string) count($notes->all())]);
};
