<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\Auth;
use Sernuvio\Core\CustomerAccess;
use Sernuvio\Core\DnsDiagnosis;
use Sernuvio\Core\DnsLookup;
use Sernuvio\Core\DnsRecords;
use Sernuvio\Core\View;
use Sernuvio\Repositories\OwnershipRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * DNS-Diagnose einer Domain (`/dns/diagnose?domain=…`).
 *
 * Bewusst ohne die Funktion »dns«: die Diagnose liest nur, was ohnehin
 * öffentlich ist, und hilft gerade dann, wenn das DNS woanders liegt. Ein
 * Kunde darf die Domains seiner Webseiten prüfen, ein Administrator jede.
 */
final class DnsDiagnosisController
{
    public function show(array $params = []): void
    {
        $eingabe = strtolower(trim((string) ($_GET['domain'] ?? '')));
        $domain = $eingabe === '' ? null : DnsRecords::zone($eingabe);
        $ergebnis = null;
        $fehler = null;

        if ($eingabe !== '' && $domain === null) {
            $fehler = t('dnsdiag.invalid_domain');
        } elseif ($domain !== null && !CustomerAccess::ownsDomain(rtrim($domain, '.'))) {
            $fehler = t('dnsdiag.not_yours');
        } elseif ($domain !== null) {
            $name = rtrim($domain, '.');
            $kontext = DnsDiagnosis::context($name);
            // Die Abfragen dauern Sekunden; die Sitzung soll andere Seiten so lange nicht sperren
            session_write_close();
            $ergebnis = (new DnsDiagnosis(DnsLookup::fromConfig()))->run($name, $kontext);
            $ergebnis['context'] = $kontext;
        }

        View::render('dns/diagnose', [
            'title' => t('dnsdiag.title'),
            'breadcrumb' => CustomerAccess::may('dns')
                ? [['label' => t('dns.title'), 'url' => '/dns'], ['label' => t('dnsdiag.title')]]
                : [['label' => t('dnsdiag.title')]],
            'eingabe' => $eingabe,
            'ergebnis' => $ergebnis,
            'fehler' => $fehler,
            'vorschlaege' => self::suggestions(),
        ]);
    }

    /** Domains für die Auswahl: die eigenen Webseiten, beim Administrator alle. @return list<string> */
    private static function suggestions(): array
    {
        if (Auth::isAdmin()) {
            $namen = array_map(static fn (array $w): string => (string) $w['domain'], (new WebsiteRepository())->all());
        } else {
            $namen = (new OwnershipRepository())->domainsOf(CustomerAccess::userId());
        }
        $namen = array_values(array_unique(array_filter($namen, static fn (string $n): bool => !str_starts_with($n, '*.'))));
        sort($namen);

        return array_slice($namen, 0, 500);
    }
}
