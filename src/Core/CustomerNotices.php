<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;
use Sernuvio\Repositories\MetricRepository;
use Sernuvio\Repositories\NotificationRepository;
use Sernuvio\Repositories\UsageRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Warnungen an die Kunden: Speicherplatz, Datenbanken und Traffic werden knapp, ein Postfach ist fast voll, ein
 * Zertifikat läuft ab. NotificationManager schreibt dem Betreiber, diese Klasse denen, die es betrifft.
 *
 * Gemeldet wird je Anlass zweimal: wenn es eng wird und wenn die Grenze erreicht ist. Erst wenn der Wert deutlich
 * darunter liegt, beginnt es von vorn, sonst käme bei jedem Schwanken eine Mail. Mehrere Anlässe stehen in einer.
 */
final class CustomerNotices
{
    public const WARN = 80;
    /** Ein Postfach füllt sich langsam; 80 % wären bei großen Postfächern noch Monate */
    public const WARN_MAILBOX = 90;
    private const RESET = 10;
    /** Mails je Stunde. Der Rest folgt eine Stunde später, der Versandserver soll nicht sperren. */
    private const MAX_MAILS = 100;
    /** So viele Fehlschläge in einem Lauf heißen: Der Versandserver ist nicht erreichbar. */
    private const MAX_FAILURES = 3;

    private static int $failures = 0;

    public static function isEnabled(): bool
    {
        return (bool) App::config('notices.customers', true) && Mailer::configured() !== null;
    }

    /** Stufe eines Werts: 0 in Ordnung, 1 knapp, 2 Grenze erreicht, -1 unverändert lassen. */
    public static function stage(float $percent, int $warn): int
    {
        return match (true) {
            $percent >= 100 => 2,
            $percent >= $warn => 1,
            $percent >= $warn - self::RESET => -1,
            default => 0,
        };
    }

    /**
     * Was ein Konto gerade betrifft. Nur gespeicherte Stände.
     *
     * @param array<string, mixed> $user
     * @param list<array<string, mixed>> $websites nur eigene
     * @return list<array{key: string, stage: int, text: string, params: array<string, string>, website: ?int}>
     */
    public static function issues(array $user, array $websites): array
    {
        $aus = [];
        $merke = static function (string $key, string $text, array $zeile, array $params, ?int $website) use (&$aus): void {
            if ($zeile['percent'] === null) {
                return;
            }
            $aus[] = ['key' => $key, 'stage' => self::stage((float) $zeile['percent'], self::WARN), 'text' => $text, 'website' => $website,
                'params' => $params + ['percent' => (string) (int) floor((float) $zeile['percent']), 'used' => bytes_text($zeile['used']), 'limit' => bytes_text($zeile['limit'])]];
        };

        $paket = (new PlanManager())->planOf($user);
        if ($paket !== null && ((int) $paket['max_disk_mb'] > 0 || (int) $paket['max_traffic_mb'] > 0)) {
            $stand = (new PlanManager())->state($user, $paket);
            foreach (['disk', 'traffic'] as $was) {
                $merke('plan.' . $was, 'plan_' . $was, $stand[$was], [], null);
            }
        }

        $quoten = new QuotaManager();
        $monat = (new DateTimeImmutable('now'))->format('Y-m');
        foreach ($websites as $w) {
            $id = (int) $w['id'];
            $grenzen = $quoten->limits($w);
            $domain = ['domain' => (string) $w['domain']];
            if (QuotaManager::isEnabled() && $grenzen['disk'] + $grenzen['databases'] + $grenzen['traffic'] > 0) {
                $gemessen = (new UsageRepository())->find($id);
                $stand = QuotaTable::build(['disk', 'databases', 'traffic'], [
                    'disk' => (int) ($gemessen['disk_bytes'] ?? 0), 'databases' => (int) ($gemessen['db_bytes'] ?? 0),
                    'traffic' => $grenzen['traffic'] > 0 ? (int) (new MetricRepository())->trafficSum($id, $monat . '-01', $monat . '-31')['bytes'] : 0,
                ], $grenzen);
                foreach ($stand as $was => $zeile) {
                    $merke('site.' . $id . '.' . $was, 'site_' . $was, $zeile, $domain, $id);
                }
            }
        }

        return $aus;
    }

    /** @param list<array<string, mixed>> $websites @return list<array<string, mixed>> dieselbe Form wie issues() */
    private static function certificates(array $websites): array
    {
        $aus = [];
        foreach ($websites as $w) {
            if (!(bool) $w['ssl_enabled'] || $w['status'] !== 'active' || $w['hosting_server_id'] !== null) {
                continue;
            }
            $stand = (new CertManager())->status((string) $w['domain']);
            if (in_array($stand['state'], ['valid', 'expiring', 'expired'], true)) {
                $aus[] = ['key' => 'site.' . $w['id'] . '.cert', 'stage' => ['valid' => 0, 'expiring' => 1, 'expired' => 2][$stand['state']], 'text' => 'cert',
                    'params' => ['domain' => (string) $w['domain'], 'days' => (string) max(0, (int) $stand['days_left'])], 'website' => (int) $w['id']];
            }
        }

        return $aus;
    }

    /** @param array{used_kb: int, limit_kb: ?int} $wert @return ?array<string, mixed> */
    private static function mailbox(string $address, array $wert): ?array
    {
        if ((int) $wert['limit_kb'] <= 0) {
            return null;
        }
        $prozent = 100 * $wert['used_kb'] / $wert['limit_kb'];

        return ['key' => 'mailbox.' . $address, 'stage' => self::stage($prozent, self::WARN_MAILBOX), 'text' => 'mailbox', 'website' => null,
            'params' => ['address' => $address, 'percent' => (string) (int) floor($prozent),
                'used' => bytes_text($wert['used_kb'] * 1024), 'limit' => bytes_text($wert['limit_kb'] * 1024)]];
    }

    /** Text eines Anlasses in der laufenden Sprache. @param array<string, mixed> $issue */
    public static function text(array $issue): string
    {
        return t('notices.' . $issue['text'] . ($issue['stage'] === 2 ? '_full' : ''), $issue['params']);
    }

    /** Vom Planer, einmal je Stunde. */
    public static function run(): void
    {
        if (!self::isEnabled()) {
            return;
        }
        $websites = $domains = [];
        foreach ((new WebsiteRepository())->all() as $w) {
            if ($w['owner_id'] !== null) {
                $websites[(int) $w['owner_id']][] = $w;
                foreach ([(string) $w['domain'], ...Hosting::parseAliases((string) $w['aliases'], (string) $w['domain'])] as $name) {
                    $domains[strtolower($name)] ??= (int) $w['owner_id'];
                }
            }
        }
        $postfaecher = $jePostfach = [];
        foreach (MailManager::usage() as $adresse => $wert) {
            $anlass = self::mailbox((string) $adresse, $wert);
            if ($anlass !== null) {
                $jePostfach[(string) $adresse] = $anlass;
                $postfaecher[$domains[substr((string) strrchr((string) $adresse, '@'), 1)] ?? 0][] = $anlass;
            }
        }

        $sprache = Translator::locale();
        $gesendet = self::$failures = 0;
        try {
            $sprachen = [];
            foreach ((new UserRepository())->all() as $user) {
                $id = (int) $user['id'];
                $sprachen[$id] = (string) ($user['locale'] ?? '') ?: $sprache;
                if (Role::isAdmin((string) $user['role']) || (int) ($user['member_only'] ?? 0) === 1 || (int) $user['notices'] !== 1) {
                    continue;
                }
                $eigene = $websites[$id] ?? [];
                $gesendet += self::notify('user.' . $id, (string) $user['email'], (string) $user['name'], $sprachen[$id],
                    [...self::issues($user, $eigene), ...self::certificates($eigene), ...($postfaecher[$id] ?? [])]) ? 1 : 0;
                if ($gesendet >= self::MAX_MAILS || self::$failures >= self::MAX_FAILURES) {
                    return;
                }
            }
            // Dem Benutzer des Postfachs selbst: Er kann aufräumen, und oft hat er am Panel kein Konto
            foreach ($jePostfach as $adresse => $anlass) {
                $besitzer = $domains[substr((string) strrchr($adresse, '@'), 1)] ?? 0;
                // Ist es ganz voll, käme die Mail nicht mehr an
                $anlass['stage'] = min($anlass['stage'], 1);
                $gesendet += self::notify('box', $adresse, '', $sprachen[$besitzer] ?? $sprache, [$anlass]) ? 1 : 0;
                if ($gesendet >= self::MAX_MAILS || self::$failures >= self::MAX_FAILURES) {
                    return;
                }
            }
        } finally {
            Translator::use($sprache);
        }
    }

    /**
     * Neues in einer Mail schicken und merken. Scheitert der Versand, bleibt der Stand, und der nächste Lauf versucht
     * es noch einmal.
     *
     * @param list<array<string, mixed>> $issues
     */
    private static function notify(string $scope, string $to, string $name, string $locale, array $issues): bool
    {
        $repository = new NotificationRepository();
        $neu = $merken = [];
        foreach ($issues as $issue) {
            if ($issue['stage'] < 0) {
                continue;
            }
            foreach ([1, 2] as $stufe) {
                $key = 'notice.' . $scope . '.' . $issue['key'] . '.' . $stufe;
                $war = (bool) ($repository->state($key)['active'] ?? false);
                $ist = $issue['stage'] >= $stufe;
                if ($war !== $ist) {
                    $merken[$key] = $ist;
                    if ($ist) {
                        $neu[(string) $issue['key']] = $issue;
                    }
                }
            }
        }
        if ($neu !== []) {
            Translator::use($locale);
            $punkte = implode("\n\n", array_map(static fn (array $i): string => '- ' . self::text($i), array_values($neu)));
            $panel = (string) App::config('name', 'Sernuvio');
            $url = rtrim((string) App::config('url', ''), '/');
            $text = ($name === '' ? t('notices.hello_plain') : t('notices.hello', ['name' => $name])) . "\n\n" . $punkte . "\n\n"
                . ($scope === 'box' ? t('notices.footer_mailbox') : ($url === '' ? '' : $url . "\n\n") . t('notices.footer'));
            try {
                Mailer::send((array) Mailer::configured(), $to,
                    count($neu) === 1 ? t('notices.subject_' . reset($neu)['text'], reset($neu)['params']) : t('notices.subject_many', ['count' => count($neu), 'panel' => $panel]), $text);
            } catch (Throwable $fehler) {
                self::$failures++;
                error_log('Warnung an einen Kunden nicht verschickt: ' . $fehler->getMessage());

                return false;
            }
        }
        foreach ($merken as $key => $ist) {
            $repository->setState($key, $ist, $ist ? CronManager::stamp() : null);
        }

        return $neu !== [];
    }

    /** Für Übersicht, App und Push. @param list<array<string, mixed>> $websites eigene @return list<array<string, mixed>> */
    public static function current(int $userId, array $websites): array
    {
        try {
            $user = (new UserRepository())->find($userId);

            return $user === null ? [] : array_values(array_filter(self::issues($user, $websites), static fn (array $i): bool => $i['stage'] > 0));
        } catch (Throwable $fehler) {
            error_log('Hinweise zu Grenzen: ' . $fehler->getMessage());

            return [];
        }
    }
}
