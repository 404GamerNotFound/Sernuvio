<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\FirewallManager;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\LoginGuard;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\FirewallRepository;

/**
 * Eigene Firewall-Regeln (`/settings/system/firewall`, nur Administratoren).
 *
 * Jede Änderung wird sofort angewendet. Scheitert das, wird sie in der
 * Datenbank zurückgenommen: was in der Liste steht, soll auch gelten.
 */
final class FirewallController
{
    private const BACK = '/settings/system/firewall';
    private const PORTS = '/settings/system/ports';

    public function show(array $params = []): void
    {
        View::render('settings/firewall', [
            'title' => t('firewall.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('firewall.title')]],
            'available' => FirewallManager::available(),
            'rules' => (new FirewallRepository())->all(),
            'status' => FirewallManager::status(),
            'services' => FirewallManager::SERVICES,
            'clientIp' => LoginGuard::clientIp(),
        ]);
    }

    public function store(array $params = []): void
    {
        $repository = new FirewallRepository();
        try {
            if ($repository->count() >= FirewallManager::MAX) {
                throw new RuntimeException(t('firewall.too_many', ['max' => FirewallManager::MAX]));
            }
            $regel = FirewallManager::validate(Input::text('action'), Input::text('source'), Input::text('service'),
                Input::text('ports'), Input::text('proto'), Input::text('note'));
            if (FirewallManager::blocksAddress($regel, LoginGuard::clientIp())) {
                throw new RuntimeException(t('firewall.own_ip', ['ip' => LoginGuard::clientIp()]));
            }
            $id = $repository->add($regel['action'], $regel['source'], $regel['ports'], $regel['proto'], $regel['service'], $regel['note']);
            $ergebnis = FirewallManager::apply();
            if (!$ergebnis['ok']) {
                $repository->delete($id);
                FirewallManager::apply();
                throw new RuntimeException(trim(t('firewall.apply_failed') . ' ' . $ergebnis['message']));
            }
            AuditLog::record('firewall_rule_added', $regel['source'], $regel['action'] . ' ' . ($regel['ports'] ?: 'all') . '/' . $regel['proto']);
            Flash::set('success', t('firewall.added'));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
        Response::redirect(self::BACK);
    }

    /** Was von außen erreichbar ist (`/settings/system/ports`). */
    public function ports(array $params = []): void
    {
        $geschlossen = [];
        foreach ((new FirewallRepository())->all() as $regel) {
            if ($regel['source'] === FirewallManager::PUBLIC) {
                $geschlossen[] = $regel;
            }
        }
        View::render('settings/ports', [
            'title' => t('ports.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('ports.title')]],
            'ports' => FirewallManager::openPorts(),
            'closedRules' => $geschlossen,
        ]);
    }

    /** Einen Port von außen schließen: eine Regel wie jede andere, löschbar unter Firewall. */
    public function close(array $params = []): void
    {
        $port = Input::int('port');
        $proto = Input::text('proto');
        $repository = new FirewallRepository();
        try {
            // Geglaubt wird nicht dem Formular, sondern der frisch gelesenen Liste
            $eintrag = null;
            foreach (FirewallManager::openPorts()['open'] ?? [] as $offen) {
                if ($offen['port'] === $port && $offen['proto'] === $proto && $offen['closable']) {
                    $eintrag = $offen;
                }
            }
            if ($eintrag === null) {
                throw new RuntimeException(t('ports.not_closable'));
            }
            if ($repository->count() >= FirewallManager::MAX) {
                throw new RuntimeException(t('firewall.too_many', ['max' => FirewallManager::MAX]));
            }
            $id = $repository->add('deny', FirewallManager::PUBLIC, (string) $port, $proto, 'custom', $eintrag['program']);
            $ergebnis = FirewallManager::apply();
            if (!$ergebnis['ok']) {
                $repository->delete($id);
                FirewallManager::apply();
                throw new RuntimeException(trim(t('firewall.apply_failed') . ' ' . $ergebnis['message']));
            }
            AuditLog::record('firewall_rule_added', FirewallManager::PUBLIC, 'deny ' . $port . '/' . $proto);
            Flash::set('success', t('ports.closed', ['port' => $port . '/' . $proto]));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
        Response::redirect(self::PORTS);
    }

    public function delete(array $params = []): void
    {
        $repository = new FirewallRepository();
        $regel = $repository->find((int) ($params['rule'] ?? 0));
        if ($regel === null) {
            Response::redirect(self::BACK);
        }
        $repository->delete((int) $regel['id']);
        $ergebnis = FirewallManager::apply();
        if (!$ergebnis['ok']) {
            $repository->add((string) $regel['action'], (string) $regel['source'], (string) $regel['ports'],
                (string) $regel['proto'], (string) $regel['service'], (string) $regel['note']);
            Flash::set('error', trim(t('firewall.apply_failed') . ' ' . $ergebnis['message']));
        } else {
            AuditLog::record('firewall_rule_removed', (string) $regel['source'], (string) $regel['action'] . ' ' . ((string) $regel['ports'] ?: 'all'));
            Flash::set('success', t('firewall.removed'));
        }
        Response::redirect($regel['source'] === FirewallManager::PUBLIC ? self::PORTS : self::BACK);
    }
}
