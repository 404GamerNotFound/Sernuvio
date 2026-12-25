<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\AuditLog;
use Sernuvio\Core\DnsTemplates;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PanelOptions;
use Sernuvio\Core\Response;
use Sernuvio\Core\Security;
use Sernuvio\Core\View;

/** Betriebseinstellungen (`/settings/options`, nur Administratoren), je Bereich ein Formular. */
final class OptionsController
{
    private const PATH = '/settings/options';

    public function show(array $params = []): void
    {
        $this->render(self::group(Input::query('group')));
    }

    public function save(array $params = []): void
    {
        $bereich = self::group(Input::text('group'));
        $zurueck = self::PATH . '?group=' . $bereich;

        $einzeln = Input::text('reset');
        if ($einzeln !== '') {
            $geaendert = PanelOptions::reset(isset(PanelOptions::GROUPS[$bereich][$einzeln]) ? [$einzeln] : []);
        } else {
            $eingabe = $_POST['o'] ?? [];
            $eingabe = is_array($eingabe) ? $eingabe : [];
            $ergebnis = PanelOptions::check($bereich, $eingabe);
            if ($ergebnis['invalid'] !== []) {
                http_response_code(422);
                $this->render($bereich, $eingabe, $ergebnis['invalid']);
                return;
            }
            // Beides wirkt nur über TLS. Über eine Klartext-Adresse gesetzt, käme danach niemand mehr herein.
            if (!Security::isHttps() && (($ergebnis['values']['auth.cookie_secure'] ?? 'auto') === 'always'
                || ($ergebnis['values']['security.hsts_seconds'] ?? '0') !== '0')) {
                Flash::set('error', t('options.need_https'));
                Response::redirect($zurueck);
            }
            $geaendert = PanelOptions::save($ergebnis['values']);
        }

        if ($geaendert !== []) {
            AuditLog::record('options_changed', $bereich, mb_substr(implode(' ', $geaendert), 0, 250));
        }
        Flash::set('success', $geaendert === [] ? t('options.unchanged') : t('options.saved', ['count' => (string) count($geaendert)]));
        Response::redirect($zurueck);
    }

    /**
     * @param array<mixed> $eingabe Eingaben, die wegen eines Fehlers wieder angezeigt werden
     * @param list<string> $falsch
     */
    private function render(string $bereich, array $eingabe = [], array $falsch = []): void
    {
        $felder = PanelOptions::fields($bereich);
        if ($falsch !== []) {
            foreach ($felder as $key => $feld) {
                if ($feld['fixed'] === '') {
                    $felder[$key]['value'] = is_string($eingabe[$key] ?? null) ? $eingabe[$key] : '';
                }
            }
        }

        View::render('settings/options', [
            'title' => t('options.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('options.title')]],
            'group' => $bereich,
            'fields' => $felder,
            'invalid' => $falsch,
            'placeholders' => $bereich === 'services' ? self::detected() : [],
        ]);
    }

    /** Was ohne Eintrag gilt, wenn Sernuvio den Wert selbst ermittelt. @return array<string, string> */
    private static function detected(): array
    {
        $werte = DnsTemplates::defaults([], DnsTemplates::detected());

        return [
            'dns.ipv4' => (string) $werte['ipv4'],
            'dns.ipv6' => (string) $werte['ipv6'],
            'dns.mail_host' => (string) $werte['mail_host'],
            'dns.nameservers' => implode(', ', (array) $werte['nameservers']),
        ];
    }

    private static function group(string $name): string
    {
        return isset(PanelOptions::GROUPS[$name]) ? $name : 'general';
    }
}
