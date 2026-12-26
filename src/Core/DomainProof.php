<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Nachweis, dass eine Domain dem Kunden gehört, bevor dieser Server Mail für sie annimmt.
 *
 * Eine Webseite darf jeder unter jedem Namen anlegen, ohne DNS zeigt sie niemandem etwas. Bei Mail ist
 * das anders: Trägt jemand eine fremde Domain ein, stellt Postfix jede Mail anderer Kunden dorthin
 * nicht mehr zu, sondern hier ab. Als Nachweis genügt, was nur der Inhaber einrichten kann: der MX
 * zeigt hierher, die Domain liegt auf den Nameservern dieses Servers, oder ein TXT-Eintrag steht da.
 */
final class DomainProof
{
    public const LABEL = '_sernuvio-challenge';

    public static function token(string $domain, int $userId, string $secret): string
    {
        return 'sernuvio-' . substr(hash_hmac('sha256', 'domain-proof|' . $userId . '|' . strtolower($domain), $secret), 0, 40);
    }

    /** @throws RuntimeException mit der Anleitung, wenn der Nachweis fehlt */
    public static function requireForMail(string $domain): void
    {
        if (Auth::isAdmin()) {
            return;
        }
        $werte = DnsTemplates::defaults((array) App::config('dns', []), DnsTemplates::detected());
        $token = self::token($domain, CustomerAccess::userId(), (string) App::config('secret', ''));
        $dns = DnsLookup::fromConfig();
        $frage = static fn (string $name, string $typ): array => $dns->query($name, $typ)['records'] ?? [];

        // Fragt sich der Server selbst (eigener PowerDNS als Resolver), bestätigte jede hier angelegte Zone sich selbst
        if ($frage('com', 'NS') !== []
            && self::proven($frage($domain, 'MX'), $frage($domain, 'NS'), $frage(self::LABEL . '.' . $domain, 'TXT'),
                $werte['mail_host'], $werte['nameservers'], $token)) {
            return;
        }

        throw new RuntimeException(t('mail.proof_needed', ['name' => self::LABEL . '.' . $domain, 'value' => $token]));
    }

    /**
     * @param list<string> $mx  "10 mail.example.com."
     * @param list<string> $ns
     * @param list<string> $txt
     * @param list<string> $nameservers
     */
    public static function proven(array $mx, array $ns, array $txt, string $mailHost, array $nameservers, string $token): bool
    {
        $norm = static fn (string $n): string => strtolower(rtrim(trim($n), '.'));
        if ($mailHost !== '') {
            foreach ($mx as $eintrag) {
                $teile = preg_split('/\s+/', trim($eintrag)) ?: [];
                if ($norm((string) end($teile)) === $norm($mailHost)) {
                    return true;
                }
            }
        }
        if (CertManager::delegatedTo($ns, $nameservers)) {
            return true;
        }
        foreach ($txt as $eintrag) {
            if (hash_equals($token, trim(DnsLookup::joinTxt($eintrag)))) {
                return true;
            }
        }

        return false;
    }
}
