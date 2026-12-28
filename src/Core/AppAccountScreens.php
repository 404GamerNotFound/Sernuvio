<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\PlanRepository;

/** Bildschirme der App für Konten, Pakete, Rechnungen und die Übersichten über alle Webseiten. */
trait AppAccountScreens
{
    /** Beschriftungen wie im Formular der Oberfläche. */
    private const PLAN_FIELDS = [
        'max_websites' => 'plan.websites', 'max_databases' => 'plan.databases', 'max_credentials' => 'plan.credentials',
        'max_tasks' => 'plan.tasks', 'max_disk_mb' => 'plan.disk', 'max_traffic_mb' => 'plan.traffic',
        'site_disk_mb' => 'quota.disk', 'site_db_mb' => 'quota.databases', 'site_traffic_mb' => 'quota.traffic',
        'site_databases' => 'quota.db_count', 'site_credentials' => 'quota.credentials', 'site_tasks' => 'quota.tasks',
        'site_cpu_percent' => 'limits.cpu', 'site_memory_mb' => 'limits.memory',
    ];

    public static function account(array $d, string $path): array
    {
        $u = $d['user'];
        if (!isset($u['id'])) {
            return self::screen(t('account.title'), [self::section('', [self::text(t('cluster_login.account_managed'))])]);
        }
        $sitzungen = array_map(static fn (array $s): array => self::item(mb_strimwidth((string) $s['user_agent'], 0, 80, '…') ?: t('app.unknown'),
            (string) $s['ip'] . ' · ' . t('account.session_last_seen') . ': ' . (string) $s['last_seen_at'], actions: [
                self::act(t('account.session_end'), '/account/sessions/' . (string) $s['id'] . '/revoke', destructive: true, icon: 'delete')], icon: 'user'), $d['sessions'] ?? []);

        return self::screen(t('account.title'), [
            self::section('', [
                self::fact(t('users.email'), (string) $u['email']),
                self::fact(t('account.twofa_card'), t(($d['twoFactorEnabled'] ?? false) ? 'options.on' : 'options.off'), ($d['twoFactorEnabled'] ?? false) ? 'ok' : 'warn'),
            ], ($d['twoFactorEnabled'] ?? false) ? '' : t('app.twofa_in_panel')),
            self::section(t('account.profile'), [], '', self::act(t('common.save'), '/account/profile', Role::isAdmin((string) $u['role']) ? [] : ['notices_form' => '1'], [self::field('name', t('users.name'), value: $u['name'], required: true),
                Role::isAdmin((string) $u['role']) ? null : self::field('notices', t('notices.account'), 'toggle', (int) ($u['notices'] ?? 1) === 1, t('notices.account_hint'))])),
            self::section(t('account.password'), [], t('account.password_hint', ['count' => (string) $d['minLength']]), self::act(t('account.change_password'), '/account/password', [], [
                self::field('current_password', t('account.current_password'), 'secure', required: true),
                self::field('new_password', t('account.new_password'), 'secure', required: true),
                self::field('new_password_confirm', t('account.repeat_password'), 'secure', required: true),
            ])),
            self::section(t('account.sessions'), $sitzungen === [] ? [] : [...$sitzungen,
                self::button(self::act(t('app.sessions_end_all'), '/account/sessions/revoke-others', confirm: t('app.sessions_end_all_confirm'), destructive: true))]),
        ]);
    }

    /** @param array<string, mixed> $r */
    private static function invoice(array $r, array $actions = []): array
    {
        $datum = static fn (string $feld): string => substr((string) ($r[$feld] ?? ''), 0, 10);
        $stand = (string) $r['status'];

        return self::item((string) ($r['number'] ?? '') ?: t('billing.draft'), match (true) {
            $stand === 'paid' && $datum('paid_at') !== '' => t('billing.paid_on', ['date' => $datum('paid_at')]),
            $stand === 'open' && $datum('due_at') !== '' => t('billing.due_on', ['date' => $datum('due_at')]),
            $datum('issued_at') !== '' => t('billing.issued_on', ['date' => $datum('issued_at')]),
            default => '',
        }, Money::format((int) $r['gross_cents'], (string) $r['currency']), match ($stand) { 'paid' => 'ok', 'open' => 'warn', default => '' }, $actions, icon: 'file');
    }

    /** @param array<string, mixed>|null $s @return list<array<string, mixed>|null> */
    private static function subscription(?array $s): array
    {
        return $s === null ? [self::text(t('billing.no_subscription'))] : [
            self::fact(t('website.status'), t('billing.status_' . $s['status']), $s['status'] === 'active' ? 'ok' : 'warn'),
            self::fact(t('app.period_end'), substr((string) ($s['current_period_end'] ?? ''), 0, 10)),
            (int) ($s['cancel_at_period_end'] ?? 0) === 1 ? self::text(t('billing.will_end'), 'warn') : null,
        ];
    }

    /**
     * Nur ansehen. Kein Bezahlen und kein Hinweis darauf, wo es geht: Apple nimmt Apps zu
     * bezahltem Webhosting ohne In-App-Kauf nur an, wenn sie weder verkaufen noch dazu
     * auffordern (Richtlinie 3.1.3 f). Bezahlt wird im Browser.
     */
    public static function billing(array $d, string $path): array
    {
        $zeilen = [];
        foreach ($d['invoices'] ?? [] as $r) {
            if ($r['status'] === 'draft') {
                continue;
            }
            $zeilen[] = self::invoice($r);
        }

        return self::screen(t('billing.my_invoices'), [
            self::section(t('billing.subscription'), self::subscription($d['subscription'] ?? null)),
            self::section(t('billing.invoices'), $zeilen === [] ? [self::text(t('billing.no_invoices'))] : $zeilen),
        ]);
    }

    public static function users(array $d, string $path): array
    {
        $rollen = self::choices(array_map(strval(...), $d['roles']), 'role.');

        return self::screen(t('users.title'), [
            self::section('', [self::button(self::act(t('users.add'), '/users', [], [
                self::field('name', t('users.name'), required: true),
                self::field('email', t('users.email'), 'email', required: true),
                self::field('password', t('users.password'), 'secure', hint: t('users.password_hint', ['min' => (string) \Sernuvio\Controllers\AccountController::minLength()]), required: true),
                self::field('role', t('users.role'), 'select', 'user', t('users.role_hint'), $rollen),
            ], icon: 'add'))]),
            self::section(t('users.title'), array_map(static fn (array $u): array => self::link((string) $u['name'], '/users/' . (int) $u['id'], 'user',
                (string) $u['email'], Role::isAdmin((string) $u['role']) ? t('role.' . $u['role']) : (string) ($u['plan_name'] ?? '')), $d['users'])),
        ]);
    }

    /** Überschreibbare Grenzen: leer heißt aus dem Paket. @return list<array<string, mixed>> */
    private static function limitFields(array $felder, string $prefix, array $user): array
    {
        return array_map(static fn (string $f): array => self::field($f, t($prefix . $f), 'number', $user[$f] ?? ''), $felder);
    }

    public static function user(array $d, string $path): array
    {
        $u = $d['user'];
        $admin = Role::isAdmin((string) $u['role']);
        $kopf = self::section('', [
            self::fact(t('users.email'), (string) $u['email']),
            self::fact(t('users.role'), t('role.' . $u['role'])),
            $admin ? null : self::fact(t('plans.single'), (string) ($d['plan']['name'] ?? '') ?: t('plan.none')),
        ]);
        $ende = self::section(t('users.reset_password'), [], t('users.reset_password_hint', ['count' => (string) $d['minLength']]),
            self::act(t('users.reset_password'), $path . '/password', [], [
                self::field('new_password', t('account.new_password'), 'secure', required: true),
                self::field('new_password_confirm', t('account.repeat_password'), 'secure', required: true),
            ]));
        $gesperrt = ($u['suspended_at'] ?? null) !== null;
        $sperre = Role::isAdmin((string) $u['role']) ? null : self::section(t('customers.suspend'), $gesperrt ? [self::fact(t('customers.badge_suspended'), (string) $u['suspend_reason'] ?: '—', 'warn')] : [], t('customers.suspend_hint'),
            self::act(t($gesperrt ? 'customers.unsuspend' : 'customers.suspend'), '/customers/' . (int) $u['id'] . '/suspend', [], $gesperrt ? [] : [self::field('reason', t('customers.reason'))]));
        $weg = (int) $u['id'] === Auth::id() ? null : self::section('', [
            self::button(self::act(t('app.user_delete'), $path . '/delete', confirm: t('users.delete_confirm'), destructive: true, icon: 'delete'))]);
        if ($admin) {
            return self::screen((string) $u['name'], [$kopf, self::section('', [self::text(t('users.admin_notice'))]), $ende, $weg]);
        }

        $pakete = ['0' => t('plan.none')];
        foreach ($d['plans'] as $p) {
            $pakete[(string) (int) $p['id']] = (string) $p['name'];
        }
        $server = ['0' => t('hosting.primary')];
        foreach ($d['hostingNodes'] ?? [] as $nr => $knoten) {
            $server[(string) $nr] = (string) $knoten['name'];
        }
        $belegt = [];
        foreach ($d['planState'] ?? [] as $dim => $zeile) {
            $belegt[] = self::quota(t('plan.' . $dim), $zeile, in_array($dim, ['disk', 'traffic'], true) ? 'bytes' : '');
        }
        $funktionen = array_map(static function (string $f) use ($d): array {
            $stand = array_key_exists($f, $d['featureOverrides']) ? ($d['featureOverrides'][$f] ? 'on' : 'off') : 'plan';
            $paket = in_array($f, $d['planFeatures'], true);

            return self::field('feature[' . $f . ']', t('feature.' . $f), 'select', $stand,
                options: ['plan' => t('app.from_plan') . ' (' . t($paket ? 'options.on' : 'options.off') . ')', 'on' => t('options.on'), 'off' => t('options.off')]);
        }, FeatureAccess::all());
        $zugaenge = array_map(static fn (array $c): array => self::item((string) $c['username'], (string) $c['website_name'], strtoupper((string) $c['type']), actions: [
            self::act(t('users.revoke'), $path . '/access/' . (int) $c['id'] . '/revoke', destructive: true, icon: 'delete')], icon: 'key'), $d['assigned']);
        $frei = [];
        foreach ($d['available'] as $c) {
            $frei[(string) (int) $c['id']] = (string) $c['website_name'] . ' · ' . strtoupper((string) $c['type']) . ' · ' . (string) $c['username'];
        }
        if ($frei !== []) {
            $zugaenge[] = self::button(self::act(t('users.grant_access'), $path . '/access', [],
                [self::field('credential_id', t('users.select_access'), 'select', (string) array_key_first($frei), options: $frei)], icon: 'add'));
        }

        return self::screen((string) $u['name'], [
            $kopf,
            self::section(t('plan.heading'), $belegt, '', self::act(t('plan.assign'), $path . '/plan', [],
                [self::field('plan_id', t('plan.select'), 'select', (string) (int) ($u['plan_id'] ?? 0), options: $pakete)])),
            self::section(t('plan.owned_sites'), array_map(static fn (array $w): array => self::link((string) $w['domain'], '/websites/' . (int) $w['id'], 'globe'), $d['ownedSites'])),
            count($server) > 1 ? self::section(t('hosting.placement'), [], t('hosting.account_placement_hint'), self::act(t('common.save'), $path . '/hosting-server', [],
                [self::field('hosting_server_id', t('hosting.placement'), 'select', (string) (int) ($u['hosting_server_id'] ?? 0), options: $server)])) : null,
            self::section(t('users.assigned_access'), $zugaenge),
            ...self::userBilling($d, $path),
            self::section(t('app.more'), [
                self::button(self::act(t('app.features'), $path . '/features', [], $funktionen, icon: 'settings')),
                self::button(self::act(t('mail.quota_heading'), $path . '/mail-limits', [], self::limitFields(MailQuota::LIMITS, 'mail.quota_', $u), icon: 'mail')),
                self::button(self::act(t('games.quota_heading'), $path . '/game-limits', [], self::limitFields(GameQuota::LIMITS, 'games.quota_', $u), icon: 'game')),
                self::button(self::act(t('vms.quota_heading'), $path . '/vm-limits', [], self::limitFields(VmQuota::LIMITS, 'vms.quota_', $u), icon: 'server')),
            ], t('mail.quota_override_hint')),
            $ende, $sperre, $weg,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private static function userBilling(array $d, string $path): array
    {
        if (!($d['billingEnabled'] ?? false)) {
            return [];
        }
        $s = $d['subscription'] ?? null;
        $angebote = [];
        foreach ($d['purchasablePlans'] ?? [] as $p) {
            $angebote[(string) (int) $p['id']] = (string) $p['name'] . ' — ' . Money::format((int) $p['price_monthly_cents'], (string) $p['currency']);
        }
        $endet = (int) ($s['cancel_at_period_end'] ?? 0) === 1;
        $aktionen = $s === null ? [$angebote === [] ? null : self::button(self::act(t('billing.subscribe'), $path . '/subscription', [], [
            self::field('plan_id', t('plans.single'), 'select', (string) array_key_first($angebote), options: $angebote),
            self::field('period', t('billing.billing_period'), 'select', 'monthly', options: ['monthly' => t('billing.period_monthly'), 'yearly' => t('billing.period_yearly')]),
        ], icon: 'add'))] : [
            self::button($endet ? self::act(t('billing.resume'), $path . '/subscription/resume')
                : self::act(t('billing.cancel'), $path . '/subscription/cancel', confirm: t('app.subscription_cancel_confirm'), destructive: true)),
            self::button(self::act(t('billing.invoice_now'), $path . '/invoices', confirm: t('app.invoice_confirm'))),
        ];

        return [
            self::section(t('billing.subscription'), [...self::subscription($s), ...$aktionen]),
            self::section(t('billing.invoices'), array_map(static fn (array $r): array => self::invoice($r, $r['status'] === 'open' ? [
                self::act(t('billing.mark_paid'), '/invoices/' . (int) $r['id'] . '/settle', confirm: t('app.invoice_paid_confirm'), icon: 'ok'),
                self::act(t('billing.void'), '/invoices/' . (int) $r['id'] . '/void', confirm: t('app.invoice_void_confirm'), destructive: true, icon: 'delete'),
            ] : []), $d['invoices'] ?? [])),
        ];
    }

    public static function plans(array $d, string $path): array
    {
        return self::screen(t('plans.title'), [
            self::section('', [self::button(self::act(t('plans.add'), '/plans', [], [
                self::field('name', t('plans.name'), required: true),
                self::field('description', t('plans.description')),
            ], icon: 'add'))], t('plans.add_hint')),
            self::section(t('plans.title'), $d['plans'] === [] ? [self::text(t('plans.empty'))] : array_map(static fn (array $p): array
                => self::link((string) $p['name'], '/plans/' . (int) $p['id'], 'package', (string) $p['description'], t('app.accounts', ['count' => (int) $p['user_count']])), $d['plans'])),
        ]);
    }

    public static function plan(array $d, string $path): array
    {
        $p = $d['plan'];
        $preis = static fn (string $feld): string => ($c = (int) ($p[$feld] ?? 0)) === 0 ? '' : intdiv($c, 100) . t('money.decimal_separator') . str_pad((string) ($c % 100), 2, '0', STR_PAD_LEFT);
        $satz = (int) ($p['vat_percent'] ?? 0);
        $grenzen = array_map(static function (string $f) use ($p): array {
            // Beschriftung aus dem Bereich, zu dem die Spalte gehört
            $name = match (true) {
                in_array($f, GameQuota::LIMITS, true) => t('games.quota_heading') . ': ' . t('games.quota_' . $f),
                in_array($f, VmQuota::LIMITS, true) => t('nav.vms') . ': ' . t('vms.quota_' . $f),
                in_array($f, MailQuota::LIMITS, true) => t('nav.mail') . ': ' . t('mail.quota_' . $f),
                default => (str_starts_with($f, 'site_') ? t('app.per_website') . ': ' : '') . t(self::PLAN_FIELDS[$f] ?? 'plans.single')
                    . (str_ends_with($f, '_mb') ? ' (MB)' : ''),
            };

            return self::field($f, $name, 'number', (int) ($p[$f] ?? 0));
        }, PlanRepository::LIMITS);

        return self::screen((string) $p['name'], [
            self::section('', [self::fact(t('plans.users'), (int) ($p['user_count'] ?? 0))]),
            // Ein Formular: das Panel speichert ein Paket immer als Ganzes
            self::section(t('plans.section_name'), [], t('plans.zero_hint'), self::act(t('common.save'), $path, [], [
                self::field('name', t('plans.name'), value: $p['name'], required: true),
                self::field('description', t('plans.description'), value: $p['description']),
                self::field('sort_order', t('plans.sort_order'), 'number', $p['sort_order']),
                self::field('price_monthly', t('plans.price_monthly'), 'text', $preis('price_monthly_cents')),
                self::field('price_yearly', t('plans.price_yearly'), 'text', $preis('price_yearly_cents')),
                self::field('setup', t('plans.setup'), 'text', $preis('setup_cents')),
                self::field('vat_percent', t('plans.vat') . ' (%)', 'text', rtrim(rtrim(number_format($satz / 100, 2, t('money.decimal_separator'), ''), '0'), t('money.decimal_separator'))),
                self::field('currency', t('plans.currency'), 'text', Money::currency((string) ($p['currency'] ?? 'EUR'))),
                self::field('purchasable', t('plans.purchasable'), 'toggle', (int) ($p['purchasable'] ?? 0) === 1, t('plans.purchasable_hint')),
                ...$grenzen,
                self::field('features', t('plans.section_features'), 'multi', $d['features'], options: self::choices(FeatureAccess::all(), 'feature.')),
            ])),
            self::section('', [self::button(self::act(t('plans.delete_title'), $path . '/delete', [], [self::field('confirm', t('plans.name'),
                hint: t('plans.delete_typed', ['name' => (string) $p['name']]), required: true)], destructive: true, icon: 'delete'))],
                (int) ($p['user_count'] ?? 0) > 0 ? t('plans.delete_users', ['count' => (int) $p['user_count']]) : ''),
        ]);
    }

    public static function credentials(array $d, string $path): array
    {
        $zeilen = array_map(static fn (array $c): array => self::credentialItem($c, true), $d['credentials']);
        $seiten = [];
        foreach ($d['websites'] ?? [] as $w) {
            $seiten[(string) (int) $w['id']] = (string) $w['domain'];
        }

        return self::screen(t('credentials.title'), [
            $seiten === [] ? null : self::section('', [self::button(self::act(t('credentials.add'), '/credentials', [], [
                self::field('website_id', t('credentials.website'), 'select', (string) array_key_first($seiten), options: $seiten),
                ...self::credentialFields()], icon: 'add'))]),
            self::section(t('credentials.title'), $zeilen === [] ? [self::text(t('credentials.empty'))] : $zeilen),
        ]);
    }

    public static function cronOverview(array $d, string $path): array
    {
        $zeilen = array_map(static fn (array $a): array => self::item((string) $a['name'], (string) $a['website_domain'] . ' · ' . (string) $a['schedule'],
            (int) $a['enabled'] === 1 ? (($a['last_status'] ?? '') === '' || $a['last_status'] === null ? '' : t('cron.status_' . $a['last_status'])) : t('cron.paused'),
            in_array($a['last_status'] ?? '', ['failed', 'timeout'], true) ? 'bad' : ((int) $a['enabled'] === 1 ? 'ok' : ''),
            path: '/websites/' . (int) $a['website_id'] . '?tab=cron', icon: 'clock'), $d['tasks'] ?? []);

        return self::screen(t('nav.cron'), [self::section('', $zeilen === [] ? [self::text(t('cron.empty'))] : $zeilen)]);
    }
}
