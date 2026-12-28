<?php

declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\App;
use Sernuvio\Core\Auth;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\CustomerAccess;
use Sernuvio\Core\DnsActions;
use Sernuvio\Core\DnsLookup;
use Sernuvio\Core\DnsRecords;
use Sernuvio\Core\DnsSecondary;
use Sernuvio\Core\Dnssec;
use Sernuvio\Core\DnsTemplates;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PowerDns;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\MailRepository;
use Sernuvio\Repositories\OwnershipRepository;

/**
 * DNS-Zonen und -Einträge auf dem eigenen PowerDNS-Server.
 * Administratoren sehen und ändern alle Zonen. Kunden sehen und ändern nur Zonen ihrer
 * Webseiten, und nur wenn ihr Konto die Funktion »dns« freigeschaltet hat.
 */
final class DnsController
{
    public function index(array $params = []): void
    {
        $this->erlaubt(null);
        $api = PowerDns::fromConfig();
        $zonen = [];
        $eintraege = [];
        $aktiv = '';
        $fehler = null;
        $dnssec = null;
        $weitere = DnsSecondary::all();

        if ($api !== null) {
            try {
                $zonen = array_values(array_filter($api->zones(), static fn (string $z): bool => CustomerAccess::ownsZone($z)));
                $gewaehlt = DnsRecords::zone((string) ($_GET['zone'] ?? ''));
                if ($gewaehlt !== null && in_array($gewaehlt, $zonen, true)) {
                    $aktiv = $gewaehlt;
                    $eintraege = DnsRecords::flatten($api->zone($aktiv));
                    $dns = DnsLookup::fromConfig();
                    $dnssec = Dnssec::status($api, $aktiv);
                    $dnssec['state'] = Dnssec::state($dns->canAskServers() ? ($dns->query($aktiv, 'DS')['records'] ?? null) : null, $dnssec['ds']);
                    $weitere = $weitere === [] ? [] : DnsSecondary::check($aktiv, $dns);
                }
            } catch (RuntimeException $e) {
                $fehler = $e->getMessage();
            }
        }

        View::render('dns/index', [
            'title' => t('dns.title'),
            'breadcrumb' => [['label' => t('dns.title')]],
            'konfiguriert' => $api !== null,
            'zonen' => $zonen,
            'aktiv' => $aktiv,
            'eintraege' => $eintraege,
            'typen' => DnsRecords::TYPES,
            'standardTtl' => DnsRecords::TTL_DEFAULT,
            'fehler' => $fehler,
            'dnssec' => $dnssec,
            'weitere' => $weitere,
            'weitergabe' => $api === null || !Auth::isAdmin() || DnsSecondary::ready($api),
            'ipv4' => $this->vorgaben()['ipv4'],
        ]);
    }

    public function createZone(array $params = []): void
    {
        $this->erlaubt(null);
        $api = $this->api();
        $zone = DnsRecords::zone(Input::text('zone'));
        if ($zone === null) {
            Flash::set('error', t('dns.invalid_zone'));
            Response::redirect('/dns');
        }
        if (!CustomerAccess::ownsDomain($zone)) {
            Flash::set('error', t('dns.not_yours'));
            Response::redirect('/dns');
        }

        try {
            $api->createZone($zone, $this->nameservers());
            (new OwnershipRepository())->setZoneOwner($zone, Auth::isAdmin() ? 0 : CustomerAccess::userId());
            AuditLog::record('dns_zone_created', $zone);
            $angewendet = $this->vorlagenAnwenden($api, $zone);
            Flash::set('success', t('dns.zone_created') . ' ' . t('dns.templates_done', ['count' => $angewendet]));
            Response::redirect('/dns?zone=' . rawurlencode($zone));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
            Response::redirect('/dns');
        }
    }

    public function deleteZone(array $params = []): void
    {
        $zone = DnsRecords::zone(Input::text('zone'));
        $this->erlaubt($zone);
        $api = $this->api();
        if ($zone === null) {
            Flash::set('error', t('dns.invalid_zone'));
            Response::redirect('/dns');
        }

        try {
            $api->deleteZone($zone);
            (new OwnershipRepository())->deleteZoneOwner($zone);
            AuditLog::record('dns_zone_deleted', $zone);
            Flash::set('success', t('dns.zone_deleted'));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect('/dns');
    }

    public function dnssec(array $params = []): void
    {
        $zone = DnsRecords::zone(Input::text('zone'));
        $this->erlaubt($zone);
        $api = $this->api();
        if ($zone === null) {
            Flash::set('error', t('dns.invalid_zone'));
            Response::redirect('/dns');
        }
        $an = Input::text('enable') === '1';
        try {
            if (!$an) {
                // Solange oben ein DS steht, machte das Ausschalten die Domain unerreichbar
                $oben = DnsLookup::fromConfig()->query($zone, 'DS')['records'] ?? [];
                if ($oben !== [] && !Input::bool('force')) {
                    throw new RuntimeException(t('dnssec.ds_still_there'));
                }
            }
            $api->setDnssec($zone, $an);
            AuditLog::record('dns_record_changed', $zone . ' DNSSEC ' . ($an ? 'an' : 'aus'));
            Flash::set('success', t($an ? 'dnssec.enabled' : 'dnssec.disabled'));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect($this->zurueck($zone));
    }

    /** Weitere Nameserver eintragen oder entfernen. Gilt für alle Zonen, deshalb nur Administratoren (Route). */
    public function secondary(array $params = []): void
    {
        $api = $this->api();
        try {
            $zahl = Input::text('remove') !== '' ? DnsSecondary::remove($api, Input::text('remove')) : DnsSecondary::add($api, Input::text('name'), Input::text('ip'));
            AuditLog::record('dns_record_changed', 'Nameserver ' . (Input::text('remove') ?: Input::text('name')));
            Flash::set('success', t('dns2.saved', ['count' => $zahl]));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect('/dns');
    }

    public function applyTemplates(array $params = []): void
    {
        $zone = DnsRecords::zone(Input::text('zone'));
        $this->erlaubt($zone);
        $api = $this->api();
        if ($zone === null) {
            Flash::set('error', t('dns.invalid_zone'));
            Response::redirect('/dns');
        }

        try {
            $angewendet = $this->vorlagenAnwenden($api, $zone);
            AuditLog::record('dns_record_changed', $zone . ' Vorlagen');
            Flash::set('success', t('dns.templates_done', ['count' => $angewendet]));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect($this->zurueck($zone));
    }

    public function addRecord(array $params = []): void
    {
        $zone = DnsRecords::zone(Input::text('zone'));
        $this->erlaubt($zone);
        $api = $this->api();
        if ($zone === null) {
            Flash::set('error', t('dns.invalid_record'));
            Response::redirect('/dns');
        }

        try {
            DnsActions::addRecord($api, $zone, Input::text('type'), Input::text('name'), Input::raw('content'), Input::text('ttl'));
            Flash::set('success', t('dns.record_saved'));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect($this->zurueck($zone));
    }

    public function deleteRecord(array $params = []): void
    {
        $zone = DnsRecords::zone(Input::text('zone'));
        $this->erlaubt($zone);
        $api = $this->api();
        if ($zone === null) {
            Flash::set('error', t('dns.invalid_record'));
            Response::redirect('/dns');
        }

        try {
            DnsActions::deleteRecord($api, $zone, Input::text('type'), Input::text('name'), Input::raw('content'));
            Flash::set('success', t('dns.record_deleted'));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect($this->zurueck($zone));
    }

    /**
     * Prüft Freischaltung und Eigentum, bevor etwas geschieht. Ein Fehler beendet die Anfrage.
     */
    private function erlaubt(?string $zone): void
    {
        if (!CustomerAccess::may('dns')) {
            Flash::set('error', t('dns.no_access'));
            Response::redirect('/');
        }
        if ($zone !== null && !CustomerAccess::ownsZone($zone)) {
            Flash::set('error', t('dns.not_yours'));
            Response::redirect('/dns');
        }
    }

    /**
     * Ergänzt die Standard-Einträge, wo sie noch fehlen. Bestehende Einträge bleiben unverändert.
     * Gibt die Anzahl der ergänzten RRsets zurück.
     */
    private function vorlagenAnwenden(PowerDns $api, string $zone): int
    {
        $rrsets = DnsRecords::flatten($api->zone($zone));
        $dkim = (new MailRepository())->findDomainByName(rtrim($zone, '.'));
        $dkimPublic = $dkim !== null && (string) $dkim['dkim_public'] !== '' ? (string) $dkim['dkim_public'] : null;

        $vorgaben = $this->vorgaben();
        $vorlagen = DnsTemplates::build($zone, $vorgaben['ipv4'], $vorgaben['ipv6'], $vorgaben['mail_host'], $dkimPublic);

        $patches = [];
        foreach ($vorlagen as $vorlage) {
            $gleiche = array_filter($rrsets, static fn (array $e): bool => $e['name'] === $vorlage['name'] && $e['type'] === $vorlage['type']);
            if ($vorlage['prefix'] === '' && $gleiche !== []) {
                continue;
            }
            $belegt = false;
            foreach ($gleiche as $eintrag) {
                if (str_starts_with((string) $eintrag['content'], $vorlage['prefix'])) {
                    $belegt = true;
                }
            }
            if ($belegt) {
                continue;
            }

            $inhalte = array_values(array_map(static fn (array $e): string => (string) $e['content'], $gleiche));
            $inhalte[] = $vorlage['content'];
            $ttl = $gleiche === [] ? $vorlage['ttl'] : (int) reset($gleiche)['ttl'];
            $patches[] = DnsRecords::ersetzen($vorlage['name'], $vorlage['type'], $ttl, $inhalte);
        }

        if ($patches !== []) {
            $api->patch($zone, $patches);
        }

        return count($patches);
    }

    private function api(): PowerDns
    {
        $api = PowerDns::fromConfig();
        if ($api === null) {
            Flash::set('error', t('dns.not_configured'));
            Response::redirect('/dns');
        }

        return $api;
    }

    /** @return list<string> */
    private function nameservers(): array
    {
        return $this->vorgaben()['nameservers'];
    }

    /** @return array{ipv4: string, ipv6: string, mail_host: string, nameservers: list<string>} */
    private function vorgaben(): array
    {
        return DnsTemplates::defaults((array) App::config('dns', []), DnsTemplates::detected());
    }

    private function zurueck(?string $zone): string
    {
        return $zone === null ? '/dns' : '/dns?zone=' . rawurlencode($zone);
    }
}
