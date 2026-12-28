<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\MailRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Mailprogramme richten sich selbst ein: Dateien für Thunderbird und Outlook unter der Domain, ein Profil für iPhone und Mac.
 *
 * Thunderbird und Outlook fragen die Webseite der Domain nach festen Adressen. Der Webserver liefert dort zwei Dateien aus, die
 * neben den Fehlerseiten liegen. Sie enthalten nur Servernamen und Ports, nie ein Kennwort.
 */
final class MailSetup
{
    public const THUNDERBIRD = 'mail-autoconfig.xml';
    public const OUTLOOK = 'mail-autodiscover.xml';
    /** Legt deploy/calendar.sh an, wenn der Dienst läuft. */
    private const DAV = '/etc/sernuvio/calendar';

    /** Name des Mailservers, wie er im Zertifikat steht; leer, wenn unbekannt. */
    public static function host(): string
    {
        return DnsTemplates::defaults((array) App::config('dns', []), DnsTemplates::detected())['mail_host'];
    }

    /** Liefert der Webserver die beiden Dateien aus? Wirft nie. */
    public static function forVhost(array $website): bool
    {
        $domain = (string) ($website['domain'] ?? '');

        return Hosting::isValidHostname($domain) && is_file(ErrorPageManager::dir($domain) . '/' . self::OUTLOOK);
    }

    /** Gibt es unter der Domain Kalender und Kontakte? Nur mit HTTPS und eigenen Postfächern. Wirft nie. */
    public static function dav(array $website): bool
    {
        return is_file(self::DAV) && (bool) ($website['ssl_enabled'] ?? false) && self::forVhost($website);
    }

    /** Kam der Kalender-Dienst dazu oder ging er weg, müssen die Webseiten der Mail-Domains neu geschrieben werden. */
    public static function tick(): void
    {
        $soll = is_file(self::DAV) ? '1' : '0';
        if (SecuritySettings::get('dav_vhosts', '0') === $soll) {
            return;
        }
        SecuritySettings::save(['dav_vhosts' => $soll]);
        try {
            $vhosts = new VhostManager();
            foreach ((new WebsiteRepository())->all() as $website) {
                if ((bool) $website['vhost_managed'] && $website['hosting_server_id'] === null && self::forVhost($website)) {
                    $vhosts->write($website);
                }
            }
            $vhosts->apply();
        } catch (Throwable $e) {
            error_log('Sernuvio Kalender: ' . $e->getMessage());
        }
    }

    /**
     * Dateien zu den Mail-Domains anlegen oder entfernen und den vHost erneuern, wo sich etwas ändert.
     * Wirft nie: Die Mail selbst geht auch ohne.
     */
    public static function refresh(): void
    {
        $host = self::host();
        try {
            $domains = array_column(array_filter((new MailRepository())->domains(),
                static fn (array $d): bool => (string) ($d['forward_to'] ?? '') === ''), 'domain');
            $vhosts = new VhostManager();
            $neu = false;
            foreach ((new WebsiteRepository())->all() as $website) {
                $domain = (string) $website['domain'];
                if (!(bool) $website['vhost_managed'] || $website['hosting_server_id'] !== null || !Hosting::isValidHostname($domain)) {
                    continue;
                }
                $soll = $host !== '' && in_array($domain, $domains, true);
                $dateien = $soll ? [self::THUNDERBIRD => self::thunderbird($domain, $host), self::OUTLOOK => self::outlook($host)]
                    : [self::THUNDERBIRD => null, self::OUTLOOK => null];
                $vorher = self::forVhost($website);
                foreach ($dateien as $name => $inhalt) {
                    $ist = @file_get_contents(ErrorPageManager::dir($domain) . '/' . $name);
                    if ($inhalt === null) {
                        $ist === false || ErrorPageManager::drop($domain, $name);
                    } elseif ($ist !== $inhalt) {
                        ErrorPageManager::put($domain, $name, $inhalt);
                    }
                }
                if ($vorher !== $soll) {
                    $vhosts->write($website);
                    $neu = true;
                }
            }
            if ($neu) {
                $vhosts->apply();
            }
        } catch (Throwable $e) {
            error_log('Sernuvio Mail-Einrichtung: ' . $e->getMessage());
        }
    }

    private static function x(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** Thunderbird, K-9 und andere (Format von Mozilla). */
    public static function thunderbird(string $domain, string $host): string
    {
        [$d, $h] = [self::x($domain), self::x($host)];

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <clientConfig version="1.1">
              <emailProvider id="$d">
                <domain>$d</domain>
                <displayName>$d</displayName>
                <displayShortName>$d</displayShortName>
                <incomingServer type="imap">
                  <hostname>$h</hostname>
                  <port>993</port>
                  <socketType>SSL</socketType>
                  <authentication>password-cleartext</authentication>
                  <username>%EMAILADDRESS%</username>
                </incomingServer>
                <outgoingServer type="smtp">
                  <hostname>$h</hostname>
                  <port>587</port>
                  <socketType>STARTTLS</socketType>
                  <authentication>password-cleartext</authentication>
                  <username>%EMAILADDRESS%</username>
                </outgoingServer>
              </emailProvider>
            </clientConfig>

            XML;
    }

    /** Outlook. Ohne LoginName meldet es sich mit der eingegebenen Adresse an, die Datei gilt also für jedes Postfach. */
    public static function outlook(string $host): string
    {
        $h = self::x($host);

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <Autodiscover xmlns="http://schemas.microsoft.com/exchange/autodiscover/responseschema/2006">
              <Response xmlns="http://schemas.microsoft.com/exchange/autodiscover/outlook/responseschema/2006a">
                <Account>
                  <AccountType>email</AccountType>
                  <Action>settings</Action>
                  <Protocol>
                    <Type>IMAP</Type>
                    <Server>$h</Server>
                    <Port>993</Port>
                    <DomainRequired>off</DomainRequired>
                    <SPA>off</SPA>
                    <SSL>on</SSL>
                    <AuthRequired>on</AuthRequired>
                  </Protocol>
                  <Protocol>
                    <Type>SMTP</Type>
                    <Server>$h</Server>
                    <Port>587</Port>
                    <DomainRequired>off</DomainRequired>
                    <SPA>off</SPA>
                    <Encryption>TLS</Encryption>
                    <AuthRequired>on</AuthRequired>
                    <UsePOPAuth>off</UsePOPAuth>
                    <SMTPLast>off</SMTPLast>
                  </Protocol>
                </Account>
              </Response>
            </Autodiscover>

            XML;
    }

    /** Profil für iPhone, iPad und Mac. Das Kennwort fragt das Gerät ab. */
    public static function appleProfile(string $address, string $host, string $dav = ''): string
    {
        [$a, $h] = [self::x($address), self::x($host)];
        $x = self::x(...);
        $uuid = static function (string $was) use ($address): string {
            $x = hash('sha256', $was . $address);

            return strtoupper(sprintf('%s-%s-4%s-8%s-%s', substr($x, 0, 8), substr($x, 8, 4), substr($x, 13, 3), substr($x, 17, 3), substr($x, 20, 12)));
        };
        [$u1, $u2] = [$uuid('profil'), $uuid('konto')];
        $kennung = 'sernuvio.mail.' . substr(hash('sha256', $address), 0, 12);
        $mehr = '';
        foreach ($dav === '' ? [] : ['caldav' => 'CalDAV', 'carddav' => 'CardDAV'] as $art => $feld) {
            $mehr .= "\n    <dict><key>PayloadType</key><string>com.apple.$art.account</string><key>PayloadVersion</key><integer>1</integer>"
                . "<key>PayloadIdentifier</key><string>$kennung.$art</string><key>PayloadUUID</key><string>{$uuid($art)}</string><key>PayloadDisplayName</key><string>$a</string>"
                . "<key>{$feld}AccountDescription</key><string>$a</string><key>{$feld}HostName</key><string>{$x($dav)}</string><key>{$feld}Port</key><integer>443</integer>"
                . "<key>{$feld}UseSSL</key><true/><key>{$feld}Username</key><string>$a</string></dict>";
        }

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
            <plist version="1.0">
            <dict>
              <key>PayloadType</key><string>Configuration</string>
              <key>PayloadVersion</key><integer>1</integer>
              <key>PayloadIdentifier</key><string>$kennung</string>
              <key>PayloadUUID</key><string>$u1</string>
              <key>PayloadDisplayName</key><string>$a</string>
              <key>PayloadContent</key>
              <array>
                <dict>
                  <key>PayloadType</key><string>com.apple.mail.managed</string>
                  <key>PayloadVersion</key><integer>1</integer>
                  <key>PayloadIdentifier</key><string>$kennung.konto</string>
                  <key>PayloadUUID</key><string>$u2</string>
                  <key>PayloadDisplayName</key><string>$a</string>
                  <key>EmailAccountType</key><string>EmailTypeIMAP</string>
                  <key>EmailAccountDescription</key><string>$a</string>
                  <key>EmailAddress</key><string>$a</string>
                  <key>IncomingMailServerAuthentication</key><string>EmailAuthPassword</string>
                  <key>IncomingMailServerHostName</key><string>$h</string>
                  <key>IncomingMailServerPortNumber</key><integer>993</integer>
                  <key>IncomingMailServerUseSSL</key><true/>
                  <key>IncomingMailServerUsername</key><string>$a</string>
                  <key>OutgoingMailServerAuthentication</key><string>EmailAuthPassword</string>
                  <key>OutgoingMailServerHostName</key><string>$h</string>
                  <key>OutgoingMailServerPortNumber</key><integer>587</integer>
                  <key>OutgoingMailServerUseSSL</key><true/>
                  <key>OutgoingMailServerUsername</key><string>$a</string>
                  <key>OutgoingPasswordSameAsIncomingPassword</key><true/>
                </dict>$mehr
              </array>
            </dict>
            </plist>

            XML;
    }
}
