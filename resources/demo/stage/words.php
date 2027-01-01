<?php
declare(strict_types=1);

/**
 * Bezeichnungen, die in der echten Welt ein Mensch eingetragen hätte. Auf Deutsch stehen sie in data.json und
 * answers.php, in den übrigen Sprachen auf Englisch. Namen von Betrieben und Personen bleiben.
 */
const DEMO_WORDS = [
    'Newsletter verschicken' => 'Send newsletter',
    'Cache aufräumen' => 'Clean up cache',
    'Nächtlicher Abgleich' => 'Nightly sync',
    'Nur für das Team' => 'Team only',
    'Formularspam' => 'form spam',
    'Büro' => 'Office',
    'Auswertung' => 'Reporting',
    'Dauernde Anmeldeversuche' => 'Constant login attempts',
    'Wir sind im Urlaub.' => 'We are on holiday.',
    'Betriebsferien' => 'Company holiday',
    'Einstieg: eine Webseite' => 'Getting started: one website',
    'Mehrere Webseiten, mehr Platz' => 'Several websites, more space',
    'Ohne enge Grenzen' => 'Without tight limits',
    'Agentur' => 'Agency',
    'Gleich wieder da' => 'Back in a moment',
    'iPhone von Mira' => 'Mira’s iPhone',
    'buchhaltung' => 'accounting',
    'testumgebung' => 'staging',
    'Küstenlinie' => 'Coastline',
    'Vor dem Update' => 'Before the update',
    'Nachtsicherung' => 'Nightly backup',
    'Neustart am Morgen' => 'Morning restart',
    ', monatlich' => ', monthly',
    'Einträge geprüft' => 'entries checked',
    'Vorschau' => 'Preview',
    'Sprachserver' => 'Voice server',
    'Vereinsserver' => 'Club server',
    'Werkstatt-App' => 'Workshop app',
    'Kursbuchung' => 'Course booking',
    'Projekttafel' => 'Project board',
    'Messwerte' => 'Readings',
];

function demo_words(string $text, string $lang): string
{
    return $lang === 'de' ? $text : strtr($text, DEMO_WORDS);
}
