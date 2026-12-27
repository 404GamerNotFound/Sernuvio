<?php

declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\MailRepository;

/**
 * E-Mail in den Sicherungen einer Webseite.
 *
 * Gesichert werden die Mail-Domains, deren Name zur Webseite gehört (Domain oder weiterer
 * Hostname): die Postfächer (über den Helfer, die Oberfläche darf /var/vmail nicht lesen)
 * und die Konfiguration aus der Datenbank, damit sich eine gelöschte Domain vollständig
 * wiederherstellen lässt. DKIM-Schlüssel bleiben so verschlüsselt, wie sie gespeichert sind;
 * das Archiv taugt deshalb nur für dieses Panel.
 */
final class MailBackup
{
    public const ARCHIVE = 'postfaecher.tar.gz';
    public const CONFIG = 'config.json';

    /**
     * Mail-Domains, die zu dieser Webseite gehören.
     *
     * @param array<string, mixed> $website
     * @param list<string> $mailDomains vorhandene Mail-Domains
     * @return list<string>
     */
    public static function domainsFor(array $website, array $mailDomains): array
    {
        $domain = strtolower((string) $website['domain']);
        $namen = array_map('strtolower', [$domain, ...Hosting::parseAliases((string) ($website['aliases'] ?? ''), $domain)]);
        $treffer = array_values(array_intersect(array_map('strtolower', $mailDomains), $namen));
        sort($treffer);

        return array_values(array_unique($treffer));
    }

    /**
     * Konfiguration der Domains: Einstellungen, DKIM, Konten (mit Hash) und Aliase.
     *
     * @param list<string> $domains
     * @return array{domains: list<array<string, mixed>>, accounts: list<array<string, mixed>>, aliases: list<array<string, mixed>>}
     */
    public static function config(array $domains): array
    {
        $repo = new MailRepository();
        $ausgabe = ['domains' => [], 'accounts' => [], 'aliases' => []];
        foreach ($repo->domains() as $d) {
            if (in_array((string) $d['domain'], $domains, true)) {
                $ausgabe['domains'][] = [
                    'domain' => (string) $d['domain'],
                    'dkim_selector' => (string) $d['dkim_selector'],
                    'dkim_public' => (string) $d['dkim_public'],
                    'dkim_private' => (string) $d['dkim_private'],
                    'spam_filter' => (int) $d['spam_filter'],
                    'catch_all' => (string) $d['catch_all'],
                    'forward_to' => (string) $d['forward_to'],
                ];
            }
        }
        foreach ($repo->accounts() as $k) {
            if (in_array((string) $k['domain'], $domains, true)) {
                $ausgabe['accounts'][] = [
                    'domain' => (string) $k['domain'], 'local_part' => (string) $k['local_part'],
                    'password_hash' => (string) $k['password_hash'],
                    'vacation_subject' => (string) $k['vacation_subject'], 'vacation_text' => (string) $k['vacation_text'],
                    'quota_mb' => (int) $k['quota_mb'], 'forward_to' => (string) $k['forward_to'],
                    'forward_keep' => (int) $k['forward_keep'],
                    'send_limit' => $k['send_limit'] === null ? null : (int) $k['send_limit'], 'send_any' => (int) $k['send_any'],
                ];
            }
        }
        foreach ($repo->aliases() as $a) {
            if (in_array((string) $a['domain'], $domains, true)) {
                $ausgabe['aliases'][] = [
                    'domain' => (string) $a['domain'], 'local_part' => (string) $a['local_part'],
                    'destination' => (string) $a['destination'],
                ];
            }
        }

        return $ausgabe;
    }

    /**
     * Stellt fehlende Domains, Konten und Aliase wieder her. Was es schon gibt, bleibt unverändert:
     * ein Passwort, das seit der Sicherung geändert wurde, wird nicht zurückgedreht.
     *
     * @param array<string, mixed> $config
     * @param list<string> $erlaubt Domains, die heute zu dieser Webseite gehören
     * @return array{domains: int, accounts: int, aliases: int}
     */
    public static function restoreConfig(array $config, array $erlaubt): array
    {
        $repo = new MailRepository();
        $zahl = ['domains' => 0, 'accounts' => 0, 'aliases' => 0];

        foreach ((array) ($config['domains'] ?? []) as $d) {
            $name = MailManager::domain((string) ($d['domain'] ?? ''));
            if ($name === null || !in_array($name, $erlaubt, true) || $repo->findDomainByName($name) !== null) {
                continue;
            }
            $selector = (string) ($d['dkim_selector'] ?? MailManager::SELECTOR);
            $id = $repo->addDomain(
                $name,
                preg_match('/^[a-z0-9]{1,32}$/', $selector) === 1 ? $selector : MailManager::SELECTOR,
                (string) ($d['dkim_public'] ?? ''),
                (string) ($d['dkim_private'] ?? '')
            );
            $weiter = MailManager::forwardTarget((string) ($d['forward_to'] ?? ''), $name) ?? '';
            $catch = (string) ($d['catch_all'] ?? '');
            $repo->updateDomainSettings($id, (int) ($d['spam_filter'] ?? 1) === 1, MailManager::destination($catch) ?? '', $weiter);
            $zahl['domains']++;
        }

        foreach ((array) ($config['accounts'] ?? []) as $k) {
            $domain = $repo->findDomainByName((string) ($k['domain'] ?? ''));
            $lokal = MailManager::localPart((string) ($k['local_part'] ?? ''));
            $hash = (string) ($k['password_hash'] ?? '');
            if ($domain === null || $lokal === null || !in_array((string) $domain['domain'], $erlaubt, true)
                || preg_match('/^\$6\$[.\/0-9A-Za-z]{1,16}\$[.\/0-9A-Za-z]{86}$/', $hash) !== 1
                || $repo->findAccountAddress((int) $domain['id'], $lokal) !== null
                || $repo->findAliasAddress((int) $domain['id'], $lokal) !== null) {
                continue;
            }
            $id = $repo->addAccount((int) $domain['id'], $lokal, $hash);
            $repo->setSending($id, isset($k['send_limit']) ? max(0, (int) $k['send_limit']) : null, (int) ($k['send_any'] ?? 0) === 1);
            $betreff = MailManager::vacationSubject((string) ($k['vacation_subject'] ?? '')) ?? '';
            $text = MailManager::vacationText((string) ($k['vacation_text'] ?? '')) ?? '';
            if ($text !== '') {
                $repo->setVacation($id, $betreff, $text);
            }
            $adresse = $lokal . '@' . $domain['domain'];
            $repo->setMailboxSettings(
                $id,
                MailManager::quotaMb((string) ($k['quota_mb'] ?? '0')) ?? 0,
                MailManager::mailboxForward((string) ($k['forward_to'] ?? ''), $adresse) ?? '',
                (int) ($k['forward_keep'] ?? 1) === 1
            );
            $zahl['accounts']++;
        }

        foreach ((array) ($config['aliases'] ?? []) as $a) {
            $domain = $repo->findDomainByName((string) ($a['domain'] ?? ''));
            $lokal = MailManager::localPart((string) ($a['local_part'] ?? ''));
            $ziel = MailManager::destination((string) ($a['destination'] ?? ''));
            if ($domain === null || $lokal === null || $ziel === null || !in_array((string) $domain['domain'], $erlaubt, true)
                || $repo->findAliasAddress((int) $domain['id'], $lokal) !== null
                || $repo->findAccountAddress((int) $domain['id'], $lokal) !== null
                || $ziel === $lokal . '@' . $domain['domain']) {
                continue;
            }
            $repo->addAlias((int) $domain['id'], $lokal, $ziel);
            $zahl['aliases']++;
        }

        return $zahl;
    }

    /**
     * Postfächer der Domains als tar.gz in eine Datei. Der Helfer schreibt nach stdout.
     *
     * @param list<string> $domains
     */
    public static function export(array $domains, string $ziel): void
    {
        $ergebnis = self::helfer(['action' => 'export', 'domains' => $domains], ['file', $ziel, 'w']);
        if ($ergebnis['code'] !== 0 || !is_file($ziel)) {
            @unlink($ziel);
            throw new RuntimeException(t('msg.postfaecher_liessen_sich_nicht_sichern', ['v1' => trim($ergebnis['stderr'])]));
        }
    }

    /**
     * Spielt die Postfächer aus einem Archiv ein. Die Datei muss dem Panel-Benutzer gehören;
     * der Helfer prüft das selbst.
     *
     * @param list<string> $domains
     */
    public static function import(array $domains, string $archiv): string
    {
        $ergebnis = self::helfer(['action' => 'import', 'domains' => $domains, 'archive' => $archiv], ['pipe', 'w']);
        if ($ergebnis['code'] !== 0) {
            throw new RuntimeException(t('msg.postfaecher_liessen_sich_nicht_einspielen', ['v1' => trim($ergebnis['stderr'] . ' ' . $ergebnis['stdout'])]));
        }

        return trim($ergebnis['stdout']);
    }

    /**
     * @param array<string, mixed> $auftrag
     * @param array<int, string> $ausgabe Beschreibung für stdout
     * @return array{code: int, stdout: string, stderr: string}
     */
    private static function helfer(array $auftrag, array $ausgabe): array
    {
        $prozess = proc_open(
            ['sudo', '-n', '/usr/local/sbin/' . MailManager::HELPER],
            [0 => ['pipe', 'r'], 1 => $ausgabe, 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($prozess)) {
            throw new RuntimeException(t('msg.mail_helfer_nicht_startbar'));
        }
        fwrite($pipes[0], json_encode($auftrag, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = isset($pipes[1]) ? (string) stream_get_contents($pipes[1]) : '';
        if (isset($pipes[1])) {
            fclose($pipes[1]);
        }
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        return ['code' => proc_close($prozess), 'stdout' => $stdout, 'stderr' => $stderr];
    }
}
