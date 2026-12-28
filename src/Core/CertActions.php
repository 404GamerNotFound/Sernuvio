<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Was die Knöpfe „Zertifikat anfordern“ und „HTTPS einschalten“ tun, ohne
 * Oberfläche. Rückgabe sind Meldungen `[Art, Text]` wie bei GitActions;
 * CertController macht Flash-Meldungen daraus, die REST-API eine Antwort.
 * Vorher stand das nur im Controller, und die App hätte es kopieren müssen.
 */
final class CertActions
{
    /**
     * Erreichbarkeit prüfen, bei Bedarf die Konfiguration übernehmen
     * (VhostTakeover) und den Auftrag an certbot geben.
     *
     * @param array<string, mixed> $website
     * @return array{started: bool, website: array<string, mixed>, checks: list<array<string, mixed>>,
     *               messages: list<array{0: string, 1: string}>}
     */
    public static function request(array $website, CertManager $manager, string $email = ''): array
    {
        $domain = (string) $website['domain'];
        if ($manager->hasUnfinishedJob($domain)) {
            throw new RuntimeException(t('cert.job_exists'));
        }
        $meldungen = [];
        $checks = (new AcmeCheck())->run($website);
        if (!AcmeCheck::passed($checks)) {
            [$neu, $hinweis] = self::takeOver($website);
            if ($hinweis !== null) {
                $meldungen[] = ['info', $hinweis];
            }
            if ($neu !== null) {
                $website = $neu;
                $checks = (new AcmeCheck())->run($website);
            }
        }
        if (!AcmeCheck::passed($checks)) {
            $meldungen[] = ['error', t('cert.check_failed')];

            return ['started' => false, 'website' => $website, 'checks' => $checks, 'messages' => $meldungen];
        }
        $aliases = Hosting::parseAliases((string) $website['aliases'], $domain);
        $manager->startWorker($manager->createJob('issue', $domain, $aliases, AcmeCheck::webroot($website), $email));
        AuditLog::record('certificate_requested', $domain);
        $meldungen[] = ['success', t('flash.cert_requested')];

        return ['started' => true, 'website' => $website, 'checks' => $checks, 'messages' => $meldungen];
    }

    /**
     * Scheitert die Prüfung bei einer von Sernuvio angelegten Webseite, deren Konfiguration als
     * extern gilt, schreibt Sernuvio seinen eigenen Server-Block mit dem Prüfpfad — nur, wenn
     * sicher keine fremde Datei die Domain belegt.
     *
     * @param array<string, mixed> $website
     * @return array{0: ?array<string, mixed>, 1: ?string} übernommene Webseite oder null, dazu ein Hinweis
     */
    public static function takeOver(array $website): array
    {
        if (!VhostTakeover::eligible($website)) {
            return [null, null];
        }
        $lock = CmsInstaller::lockWebsite((int) $website['id']);
        try {
            return [VhostTakeover::run($website, automatisch: true), t('vhost.auto_taken_over')];
        } catch (RuntimeException $fehler) {
            return [null, t('vhost.auto_not_taken', ['reason' => $fehler->getMessage()])];
        } finally {
            unset($lock);
        }
    }

    /**
     * SSL einschalten, Webserver-Konfiguration neu ablegen und anwenden; scheitert
     * das, wird die vorige Datei zurückgelegt und erneut angewendet.
     *
     * @param array<string, mixed> $website
     * @return array{ok: bool, messages: list<array{0: string, 1: string}>}
     */
    public static function activate(array $website, CertManager $manager): array
    {
        $status = $manager->status((string) $website['domain']);
        if (!(bool) $website['vhost_managed'] || !in_array($status['state'], ['valid', 'expiring'], true)
            || !$manager->covers($status, AcmeCheck::names($website))) {
            return ['ok' => false, 'messages' => [['error', t('flash.cert_not_usable')]]];
        }

        $meldungen = [];
        $vhost = new VhostManager();
        $file = $vhost->stagedPath((string) $website['domain']);
        $previous = is_file($file) ? file_get_contents($file) : null;
        $applied = false;
        $saved = false;
        try {
            $vhost->write(array_replace($website, ['ssl_enabled' => true]));
            $result = $vhost->apply();
            $applied = $result['ok'];
            if ($applied) {
                (new WebsiteRepository())->setSslEnabled((int) $website['id']);
                $saved = true;
                WordPress::useHttps($website);
            }
            $meldungen[] = [$result['ok'] ? 'success' : 'error', $result['ok'] ? t('flash.cert_activated') : t('flash.vhost_failed')];
            if ($result['output'] !== '') {
                $meldungen[] = ['output', mb_substr($result['output'], 0, 2000)];
            }
        } catch (Throwable $exception) {
            $meldungen[] = ['error', $exception->getMessage()];
        } finally {
            if (!$saved && is_string($previous)) {
                file_put_contents($file, $previous, LOCK_EX);
            } elseif (!$saved && $previous === null) {
                $vhost->remove((string) $website['domain']);
            }
            if ($applied && !$saved) {
                $rollback = $vhost->apply();
                if (!$rollback['ok']) {
                    $meldungen[] = ['output', mb_substr($rollback['output'], 0, 2000)];
                }
            }
        }

        return ['ok' => $saved, 'messages' => $meldungen];
    }

    /** @param list<array{0: string, 1: string}> $meldungen */
    public static function flash(array $meldungen): void
    {
        foreach ($meldungen as [$art, $text]) {
            Flash::set($art, $text);
        }
    }

    /**
     * Eigenes Zertifikat speichern und HTTPS damit einschalten.
     *
     * @return list<array{0: string, 1: string}> Meldungen [Art, Text]
     */
    public static function upload(array $website, CertManager $manager, string $certs, string $key): array
    {
        $domain = (string) $website['domain'];
        $geprueft = CustomCertificate::check($certs, $key, AcmeCheck::names($website), time());
        $manager->storeCustom($domain, $geprueft['pem']);
        AuditLog::record('certificate_uploaded', $domain);
        $meldungen = [['success', t('cert_own.saved')]];
        if (!$geprueft['chain']) {
            $meldungen[] = ['info', t('cert_own.no_chain')];
        }
        if ($geprueft['missing'] !== []) {
            $meldungen[] = ['info', t('cert_own.missing_names', ['names' => implode(', ', $geprueft['missing'])])];

            return $meldungen;
        }
        // Auch wenn HTTPS schon an ist: Der Server-Block zeigt sonst weiter auf das alte Zertifikat
        return (bool) $website['vhost_managed'] && $website['status'] === 'active' ? [...$meldungen, ...self::activate($website, $manager)['messages']] : $meldungen;
    }

    /**
     * Eigenes Zertifikat entfernen. Gibt es noch eines von Let's Encrypt, läuft die Webseite damit weiter, sonst ohne HTTPS.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function removeCustom(array $website, CertManager $manager): array
    {
        $domain = (string) $website['domain'];
        if ($manager->status($domain)['source'] !== 'custom') {
            return [['error', t('cert_own.none')]];
        }
        $vhost = new VhostManager();
        $verwaltet = (bool) $website['vhost_managed'];
        if ($verwaltet && (bool) $website['ssl_enabled']) {
            // Zuerst den Server-Block umstellen: Zeigt er auf eine fehlende Datei, nimmt der Webserver gar keine Änderung mehr an
            $aus = array_replace($website, ['ssl_enabled' => 0]);
            $vhost->write($aus);
            $ergebnis = $vhost->apply();
            if (!$ergebnis['ok']) {
                $vhost->write($website);

                return [['error', t('flash.vhost_failed')], ['output', mb_substr($ergebnis['output'], 0, 2000)]];
            }
            (new WebsiteRepository())->setSslEnabled((int) $website['id'], false);
        }
        $manager->removeCustom($domain);
        AuditLog::record('certificate_removed', $domain);
        $meldungen = [['success', t('cert_own.removed')]];
        $stand = $manager->status($domain);
        if ($verwaltet && (bool) $website['ssl_enabled']) {
            if (in_array($stand['state'], ['valid', 'expiring'], true) && $manager->covers($stand, AcmeCheck::names($website))) {
                return [...$meldungen, ...self::activate($website, $manager)['messages']];
            }
            $meldungen[] = ['info', t('cert_own.https_off')];
        }

        return $meldungen;
    }
}
