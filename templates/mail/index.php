<?php
/**
 * @var list<array<string, mixed>> $domains
 * @var list<array<string, mixed>> $konten
 * @var list<array<string, mixed>> $aliase
 * @var array<int, string> $dkim
 * @var bool $helperVorhanden
 * @var int $minPasswort
 * @var bool $webmail
 * @var array<string, array{used_kb: int, limit_kb: ?int}> $verbrauch
 * @var bool $darfKontingent
 * @var array<string, array{hour: int, day: int, blocked_at: int, blocked: int}> $versand
 * @var int $sendeVorgabe Empfänger je Stunde, 0 = keine Grenze
 * @var list<string> $vorschlaege  Domains von Webseiten ohne Mail
 * @var array<string, array{used: int, limit: int, percent: ?float, over: bool, warn: bool}> $kontingent  nur für Kunden
 * @var array<string, int> $grenzen  wirksame Mail-Grenzen des Kunden
 */
$vorschlaege ??= [];
$webmail ??= false;
$verbrauch ??= [];
$darfKontingent ??= false;
$kontingent ??= [];
$grenzen ??= [];
$versand ??= [];
$sendeVorgabe ??= 0;
$mailHost ??= '';
$jePostfach = (int) ($grenzen['mailbox_quota_mb'] ?? 0);
$mb = static fn (int $kb): string => $kb < 1024 ? $kb . ' KB' : number_format($kb / 1024, $kb < 10240 ? 1 : 0, ',', '.') . ' MB';
?>
<div class="mb-4 d-flex flex-wrap justify-content-between align-items-start gap-2">
    <div>
        <h1 class="h3 mb-1"><?= e(t('mail.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('mail.intro')) ?></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if (\Sernuvio\Core\Auth::isAdmin() && $helperVorhanden): ?>
            <a class="btn sv-chip" href="/mail/queue"><?= icon('clock') ?> <?= e(t('mail_queue.title')) ?></a>
        <?php endif; ?>
        <?php if ($helperVorhanden && $domains !== []): ?>
            <a class="btn sv-chip" href="/mail/log"><?= icon('logs') ?> <?= e(t('mail_log.title')) ?></a>
        <?php endif; ?>
        <?php if ($webmail): ?>
            <a class="btn btn-outline-primary d-inline-flex align-items-center gap-2" href="/webmail/" target="_blank" rel="noopener">
                <?= icon('key') ?><span><?= e(t('mail.open_webmail')) ?></span>
            </a>
        <?php endif; ?>
    </div>
</div>
<?php if ($webmail): ?>
    <p class="small text-secondary"><?= e(t('mail.webmail_hint')) ?></p>
<?php endif; ?>

<?php if (!$helperVorhanden): ?>
    <div class="alert alert-warning"><?= e(t('mail.not_installed')) ?></div>
<?php endif; ?>

<?php if ($kontingent !== [] && array_sum(array_column($kontingent, 'limit')) > 0): ?>
    <div class="card mb-4" id="mail-kontingent">
        <div class="card-header"><?= e(t('mail.quota_heading')) ?></div>
        <div class="card-body row g-3">
            <?php foreach ($kontingent as $feld => $wert): ?>
                <div class="col-12 col-sm-6 col-xl-3">
                    <div class="small text-secondary"><?= e(t('mail.quota_' . $feld)) ?></div>
                    <div class="fw-medium">
                        <?= e((string) $wert['used']) ?> / <?= $wert['limit'] > 0 ? e((string) $wert['limit']) : '∞' ?><?= str_ends_with($feld, '_mb') ? ' MB' : '' ?>
                    </div>
                    <?php if ($wert['percent'] !== null): ?>
                        <div class="progress mt-1" style="height: .4rem" role="progressbar" aria-label="<?= e(t('mail.quota_' . $feld)) ?>" aria-valuenow="<?= e((string) min(100, $wert['percent'])) ?>" aria-valuemin="0" aria-valuemax="100">
                            <div class="progress-bar<?= $wert['over'] ? ' bg-danger' : ($wert['warn'] ? ' bg-warning' : '') ?>" style="width: <?= e((string) min(100, $wert['percent'])) ?>%"></div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if ($jePostfach > 0): ?>
                <div class="col-12 small text-secondary"><?= e(t('mail.quota_per_mailbox_hint', ['max' => $jePostfach])) ?></div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<div class="card mb-4" data-sv-dkim-url="/mail/dkim-status"
     data-sv-dkim-checking="<?= e(t('mail.dkim_checking')) ?>" data-sv-dkim-unavailable="<?= e(t('mail.dkim_unavailable')) ?>">
    <div class="card-header"><?= e(t('mail.domains')) ?></div>
    <ul class="list-group list-group-flush">
        <?php if ($domains === []): ?>
            <li class="list-group-item text-secondary"><?= e(t('mail.domains_empty')) ?></li>
        <?php endif; ?>
        <?php foreach ($domains as $domain): ?>
            <?php
            $domainId = (int) $domain['id'];
            $domainName = (string) $domain['domain'];
            $dkimValue = $dkim[$domainId] ?? '';
            $dkimName = $domain['dkim_selector'] . '._domainkey.' . $domainName;
            ?>
            <li class="list-group-item p-0">
                <details class="sv-mail-domain">
                    <summary class="sv-mail-domain-summary px-3 py-3">
                        <span class="d-flex flex-wrap align-items-center gap-2">
                            <span class="sv-mono fw-semibold sv-mail-domain-text"><?= e($domainName) ?></span>
                            <span class="badge <?= (int) $domain['spam_filter'] === 1 ? 'text-bg-success' : 'text-bg-secondary' ?>">
                                <?= e((int) $domain['spam_filter'] === 1 ? t('mail.badge_spam_on') : t('mail.badge_spam_off')) ?>
                            </span>
                            <?php if ((string) $domain['forward_to'] !== ''): ?>
                                <span class="badge text-bg-warning text-wrap text-start sv-mail-domain-text"><?= e(t('mail.badge_forward', ['domain' => (string) $domain['forward_to']])) ?></span>
                            <?php elseif ((string) $domain['catch_all'] !== ''): ?>
                                <span class="badge text-bg-info text-wrap text-start sv-mail-domain-text"><?= e(t('mail.badge_catch_all', ['address' => (string) $domain['catch_all']])) ?></span>
                            <?php endif; ?>
                        </span>
                        <?php if ($dkimValue !== ''): ?>
                            <span role="status">
                                <span class="badge text-bg-secondary text-wrap text-start" data-sv-dkim-domain="<?= e((string) $domainId) ?>"><?= e(t('mail.dkim_unavailable')) ?></span>
                            </span>
                        <?php else: ?>
                            <span class="small text-secondary"><?= e(t('mail.dkim_no_key')) ?></span>
                        <?php endif; ?>
                        <span class="sv-mail-domain-toggle small text-secondary"><?= e(t('mail.domain_settings')) ?></span>
                    </summary>
                    <div class="border-top px-3 py-3">
                        <form method="post" action="/mail/domains/settings">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= e((string) $domainId) ?>">
                            <div class="form-check form-switch mb-3">
                                <input class="form-check-input" type="checkbox" role="switch" name="spam_filter" value="1"
                                       id="spam_<?= $domainId ?>" aria-describedby="spam_hint_<?= $domainId ?>"<?= (int) $domain['spam_filter'] === 1 ? ' checked' : '' ?>>
                                <label class="form-check-label" for="spam_<?= $domainId ?>"><?= e(t('mail.spam_filter')) ?></label>
                                <div class="form-text" id="spam_hint_<?= $domainId ?>"><?= e(t('mail.spam_filter_hint')) ?></div>
                            </div>
                            <div class="row g-3">
                                <div class="col-12 col-lg-6">
                                    <label class="form-label small" for="catch_<?= $domainId ?>"><?= e(t('mail.catch_all')) ?></label>
                                    <input type="email" class="form-control form-control-sm" name="catch_all" id="catch_<?= $domainId ?>"
                                           value="<?= e((string) $domain['catch_all']) ?>" placeholder="info@<?= e($domainName) ?>" aria-describedby="catch_hint_<?= $domainId ?>">
                                    <div class="form-text" id="catch_hint_<?= $domainId ?>"><?= e(t('mail.catch_all_hint')) ?></div>
                                </div>
                                <div class="col-12 col-lg-6">
                                    <label class="form-label small" for="fwd_<?= $domainId ?>"><?= e(t('mail.forward_to')) ?></label>
                                    <input type="text" class="form-control form-control-sm" name="forward_to" id="fwd_<?= $domainId ?>"
                                           value="<?= e((string) $domain['forward_to']) ?>" placeholder="example.org" aria-describedby="fwd_hint_<?= $domainId ?>">
                                    <div class="form-text" id="fwd_hint_<?= $domainId ?>"><?= e(t('mail.forward_to_hint')) ?></div>
                                </div>
                            </div>
                            <button type="submit" class="btn btn-sm btn-primary mt-3"><?= e(t('common.save')) ?></button>
                        </form>
                        <div class="border-top pt-3 mt-3 d-flex flex-wrap align-items-start justify-content-between gap-3">
                            <?php if ($dkimValue !== ''): ?>
                                <details class="sv-mail-dkim small">
                                    <summary><?= e(t('mail.dkim')) ?></summary>
                                    <dl class="mb-0 mt-2">
                                        <dt class="fw-normal text-secondary"><?= e(t('dns.col_name')) ?></dt>
                                        <dd class="d-flex flex-wrap align-items-center gap-2 mb-2">
                                            <code class="sv-mono text-body sv-mail-domain-text"><?= e($dkimName) ?></code>
                                            <button type="button" class="btn btn-sm sv-chip" data-sv-copy="<?= e($dkimName) ?>"
                                                    data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                                        </dd>
                                        <dt class="fw-normal text-secondary">TXT</dt>
                                        <dd class="mb-0">
                                            <code class="sv-output d-block text-body text-wrap sv-mail-domain-text my-1"><?= e($dkimValue) ?></code>
                                            <button type="button" class="btn btn-sm sv-chip" data-sv-copy="<?= e($dkimValue) ?>"
                                                    data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                                        </dd>
                                    </dl>
                                </details>
                            <?php endif; ?>
                            <form method="post" action="/mail/domains/delete" class="m-0 ms-auto">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= e((string) $domainId) ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('mail.delete_domain')) ?></button>
                            </form>
                        </div>
                    </div>
                </details>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if ($vorschlaege !== []): ?>
        <div class="card-body border-top">
            <div class="fw-medium mb-1"><?= e(t('mail.suggestions_title')) ?></div>
            <p class="small text-secondary mb-2"><?= e(t('mail.suggestions_hint')) ?></p>
            <div class="d-flex flex-wrap gap-2">
                <?php foreach ($vorschlaege as $vorschlag): ?>
                    <form method="post" action="/mail/domains" class="m-0">
                        <?= csrf_field() ?>
                        <input type="hidden" name="domain" value="<?= e($vorschlag) ?>">
                        <button type="submit" class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-2">
                            <?= icon('key') ?><span class="sv-mono"><?= e($vorschlag) ?></span><span><?= e(t('mail.enable_for_domain')) ?></span>
                        </button>
                    </form>
                <?php endforeach; ?>
            </div>
        </div>
    <?php elseif ($domains === []): ?>
        <div class="card-body border-top small text-secondary"><?= e(t('mail.suggestions_none')) ?></div>
    <?php endif; ?>
    <?php if (\Sernuvio\Core\Auth::isAdmin()): ?>
        <form method="post" action="/mail/domains" class="card-body border-top">
            <?= csrf_field() ?>
            <label class="form-label small" for="mail-domain-frei"><?= e(t('mail.add_other_domain')) ?></label>
            <div class="input-group">
                <input type="text" class="form-control" id="mail-domain-frei" name="domain" required placeholder="example.com">
                <button type="submit" class="btn btn-primary"><?= e(t('mail.add_domain')) ?></button>
            </div>
        </form>
    <?php endif; ?>
</div>

<?php if ($domains !== []): ?>
<div class="card mb-4">
    <div class="card-header"><?= e(t('mail.accounts')) ?></div>
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col"><?= e(t('mail.address')) ?></th>
                    <th scope="col"></th>
                </tr>
            </thead>
            <tbody>
            <?php if ($konten === []): ?>
                <tr><td colspan="2" class="text-secondary"><?= e(t('mail.accounts_empty')) ?></td></tr>
            <?php endif; ?>
            <?php foreach ($konten as $konto): ?>
                <tr>
                    <td>
                        <span class="sv-mono"><?= e((string) $konto['local_part']) ?>@<?= e((string) $konto['domain']) ?></span>
                        <?php if ((string) ($konto['vacation_text'] ?? '') !== ''): ?>
                            <span class="badge text-bg-warning ms-1"><?= e(t('mail.badge_vacation')) ?></span>
                        <?php endif; ?>
                        <?php if ((string) ($konto['forward_to'] ?? '') !== ''): ?>
                            <span class="badge text-bg-info ms-1"><?= e(t('mail.badge_mailbox_forward', ['address' => (string) $konto['forward_to']])) ?></span>
                        <?php endif; ?>
                        <?php
                        $adresse = strtolower($konto['local_part'] . '@' . $konto['domain']);
                        $belegt = $verbrauch[$adresse] ?? null;
                        $grenzeMb = (int) ($konto['quota_mb'] ?? 0);
                        ?>
                        <?php if ($belegt !== null || $grenzeMb > 0): ?>
                            <div class="small text-secondary mt-1" style="max-width: 20rem">
                                <?php if ($grenzeMb > 0): ?>
                                    <?php $prozent = $belegt === null ? 0 : min(100, (int) round($belegt['used_kb'] / ($grenzeMb * 1024) * 100)); ?>
                                    <?= e(t('mail.usage_of', ['used' => $mb($belegt['used_kb'] ?? 0), 'limit' => $mb($grenzeMb * 1024), 'percent' => $prozent])) ?>
                                    <div class="progress mt-1" style="height: .35rem" role="progressbar" aria-label="<?= e(t('mail.usage_of', ['used' => $mb($belegt['used_kb'] ?? 0), 'limit' => $mb($grenzeMb * 1024), 'percent' => $prozent])) ?>" aria-valuenow="<?= $prozent ?>" aria-valuemin="0" aria-valuemax="100">
                                        <div class="progress-bar<?= $prozent >= 90 ? ' bg-danger' : ($prozent >= 75 ? ' bg-warning' : '') ?>" style="width: <?= $prozent ?>%"></div>
                                    </div>
                                <?php else: ?>
                                    <?= e(t('mail.usage_unlimited', ['used' => $mb($belegt['used_kb'] ?? 0)])) ?>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php
                        $gesendet = $versand[strtolower($konto['local_part'] . '@' . $konto['domain'])] ?? null;
                        $sendegrenze = (int) ($konto['send_limit'] ?? $sendeVorgabe);
                        ?>
                        <?php if ($gesendet !== null): ?>
                            <div class="small mt-1 <?= $gesendet['blocked_at'] > time() - 3600 ? 'text-danger' : 'text-secondary' ?>">
                                <?= e(t('mail.sent', ['hour' => (string) $gesendet['hour'], 'day' => (string) $gesendet['day'], 'limit' => $sendegrenze === 0 ? '∞' : (string) $sendegrenze])) ?>
                                <?php if ($gesendet['blocked_at'] > time() - 3600): ?><br><?= e(t('mail.sent_blocked')) ?><?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($mailHost !== ''): ?>
                            <details class="mt-2">
                                <summary class="small"><?= e(t('mail.setup')) ?></summary>
                                <div class="small mt-2">
                                    <p class="mb-2"><?= e(t('mail.setup_hint')) ?></p>
                                    <dl class="row mb-2">
                                        <dt class="col-sm-4"><?= e(t('mail.setup_user')) ?></dt><dd class="col-sm-8 sv-mono text-break"><?= e($konto['local_part'] . '@' . $konto['domain']) ?></dd>
                                        <dt class="col-sm-4">IMAP</dt><dd class="col-sm-8 sv-mono text-break"><?= e($mailHost) ?>, 993, SSL/TLS</dd>
                                        <dt class="col-sm-4">SMTP</dt><dd class="col-sm-8 sv-mono text-break"><?= e($mailHost) ?>, 587, STARTTLS</dd>
                                    </dl>
                                    <?php if (isset($kalender[$konto['domain']])): ?>
                                        <p class="mb-2"><span class="fw-medium"><?= e(t('mail.calendar')) ?></span><br><?= e(t('mail.calendar_hint', ['domain' => (string) $konto['domain']])) ?>
                                            <a href="https://<?= e((string) $konto['domain']) ?>/.well-known/dav/" target="_blank" rel="noopener"><?= e(t('mail.calendar_manage')) ?></a></p>
                                    <?php endif; ?>
                                    <a class="btn btn-sm sv-chip" href="/mail/accounts/<?= (int) $konto['id'] ?>/profile"><?= icon('download') ?> <?= e(t('mail.setup_apple')) ?></a>
                                </div>
                            </details>
                        <?php endif; ?>
                        <details class="mt-2">
                            <summary class="small"><?= e(t('mail.mailbox_settings')) ?></summary>
                            <form method="post" action="/mail/accounts/settings" class="mt-2" style="max-width: 36rem">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= e((string) $konto['id']) ?>">
                                <label class="form-label small" for="mpw_<?= e((string) $konto['id']) ?>"><?= e(t('mail.password_new')) ?></label>
                                <input type="password" class="form-control form-control-sm mb-2" name="password" id="mpw_<?= e((string) $konto['id']) ?>"
                                       minlength="<?= \Sernuvio\Core\MailManager::MIN_PASSWORD ?>" autocomplete="new-password" placeholder="<?= e(t('mail.password_keep')) ?>">
                                <label class="form-label small" for="quota_<?= e((string) $konto['id']) ?>"><?= e(t('mail.quota')) ?></label>
                                <div class="input-group input-group-sm mb-1" style="max-width: 14rem">
                                    <input type="number" min="0" max="1048576" class="form-control" name="quota_mb" id="quota_<?= e((string) $konto['id']) ?>"
                                           value="<?= e((string) $grenzeMb) ?>"<?= $darfKontingent ? '' : ' disabled' ?>>
                                    <span class="input-group-text">MB</span>
                                </div>
                                <div class="form-text mb-2"><?= e(!$darfKontingent ? t('mail.quota_admin_only')
                                    : ($grenzen !== [] ? t('mail.quota_customer_hint', ['max' => $jePostfach > 0 ? $jePostfach . ' MB' : '–']) : t('mail.quota_hint'))) ?></div>
                                <label class="form-label small" for="mfwd_<?= e((string) $konto['id']) ?>"><?= e(t('mail.mailbox_forward')) ?></label>
                                <input type="email" class="form-control form-control-sm mb-1" name="forward_to" id="mfwd_<?= e((string) $konto['id']) ?>"
                                       value="<?= e((string) ($konto['forward_to'] ?? '')) ?>" placeholder="name@example.org">
                                <div class="form-check mb-2">
                                    <input class="form-check-input" type="checkbox" name="forward_keep" value="1" id="mkeep_<?= e((string) $konto['id']) ?>"
                                           <?= (int) ($konto['forward_keep'] ?? 1) === 1 ? 'checked' : '' ?>>
                                    <label class="form-check-label small" for="mkeep_<?= e((string) $konto['id']) ?>"><?= e(t('mail.forward_keep')) ?></label>
                                </div>
                                <div class="form-check mb-1">
                                    <input class="form-check-input" type="checkbox" name="send_any" value="1" id="many_<?= e((string) $konto['id']) ?>"
                                           <?= (int) ($konto['send_any'] ?? 0) === 1 ? 'checked' : '' ?>>
                                    <label class="form-check-label small" for="many_<?= e((string) $konto['id']) ?>"><?= e(t('mail.send_any', ['domain' => (string) $konto['domain']])) ?></label>
                                </div>
                                <div class="form-text mb-2"><?= e(t('mail.send_any_hint')) ?></div>
                                <?php if (\Sernuvio\Core\Auth::isAdmin()): ?>
                                    <label class="form-label small" for="mlim_<?= e((string) $konto['id']) ?>"><?= e(t('mail.send_limit')) ?></label>
                                    <input type="number" min="0" max="999999" class="form-control form-control-sm" style="max-width: 14rem" name="send_limit" id="mlim_<?= e((string) $konto['id']) ?>"
                                           value="<?= e((string) ($konto['send_limit'] ?? '')) ?>" placeholder="<?= $sendeVorgabe ?>">
                                    <div class="form-text mb-2"><?= e(t('mail.send_limit_hint', ['default' => (string) $sendeVorgabe])) ?></div>
                                <?php endif; ?>
                                <button type="submit" class="btn btn-sm btn-primary"><?= e(t('common.save')) ?></button>
                            </form>
                        </details>
                        <?php require __DIR__ . '/fetch.php'; ?>
                        <details class="mt-2">
                            <summary class="small"><?= e(t('mail.vacation')) ?></summary>
                            <form method="post" action="/mail/accounts/vacation" class="mt-2" style="max-width: 36rem">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= e((string) $konto['id']) ?>">
                                <div class="form-check form-switch mb-2">
                                    <input class="form-check-input" type="checkbox" role="switch" name="vacation_on" value="1"
                                           id="vac_<?= e((string) $konto['id']) ?>"<?= (string) ($konto['vacation_text'] ?? '') !== '' ? ' checked' : '' ?>>
                                    <label class="form-check-label" for="vac_<?= e((string) $konto['id']) ?>"><?= e(t('mail.vacation_active')) ?></label>
                                </div>
                                <label class="form-label small" for="vsub_<?= e((string) $konto['id']) ?>"><?= e(t('mail.vacation_subject')) ?></label>
                                <input type="text" class="form-control form-control-sm mb-2" name="vacation_subject" id="vsub_<?= e((string) $konto['id']) ?>"
                                       maxlength="200" value="<?= e((string) ($konto['vacation_subject'] ?? '')) ?>" placeholder="<?= e(t('mail.vacation_subject_default')) ?>">
                                <label class="form-label small" for="vtext_<?= e((string) $konto['id']) ?>"><?= e(t('mail.vacation_text')) ?></label>
                                <textarea class="form-control form-control-sm mb-1" name="vacation_text" id="vtext_<?= e((string) $konto['id']) ?>"
                                          rows="4" maxlength="4000"><?= e((string) ($konto['vacation_text'] ?? '')) ?></textarea>
                                <div class="form-text mb-2"><?= e(t('mail.vacation_hint', ['days' => \Sernuvio\Core\MailManager::VACATION_DAYS])) ?></div>
                                <button type="submit" class="btn btn-sm btn-primary"><?= e(t('common.save')) ?></button>
                            </form>
                        </details>
                    </td>
                    <td class="text-end align-top">
                        <form method="post" action="/mail/accounts/delete" class="m-0">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= e((string) $konto['id']) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('mail.delete_account')) ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <form method="post" action="/mail/accounts" class="card-body border-top">
        <?= csrf_field() ?>
        <div class="row g-2">
            <div class="col-12 col-md-3">
                <label class="form-label" for="konto_domain"><?= e(t('mail.domain_name')) ?></label>
                <select class="form-select" id="konto_domain" name="domain_id">
                    <?php foreach ($domains as $domain): ?>
                        <option value="<?= e((string) $domain['id']) ?>"><?= e((string) $domain['domain']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-3">
                <label class="form-label" for="local_part"><?= e(t('mail.local_part')) ?></label>
                <input type="text" class="form-control" id="local_part" name="local_part" required>
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label" for="password"><?= e(t('mail.password')) ?></label>
                <input type="password" class="form-control" id="password" name="password" minlength="<?= e((string) $minPasswort) ?>" required autocomplete="new-password">
                <div class="form-text"><?= e(t('mail.password_hint', ['min' => $minPasswort])) ?></div>
            </div>
            <div class="col-12 col-md-2 d-flex align-items-end">
                <button type="submit" class="btn btn-primary w-100"><?= e(t('mail.add_account')) ?></button>
            </div>
        </div>
    </form>
</div>

<div class="card mb-4">
    <div class="card-header"><?= e(t('mail.aliases')) ?></div>
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col"><?= e(t('mail.address')) ?></th>
                    <th scope="col"><?= e(t('mail.alias_destination')) ?></th>
                    <th scope="col"></th>
                </tr>
            </thead>
            <tbody>
            <?php if ($aliase === []): ?>
                <tr><td colspan="3" class="text-secondary"><?= e(t('mail.aliases_empty')) ?></td></tr>
            <?php endif; ?>
            <?php foreach ($aliase as $alias): ?>
                <tr>
                    <td class="sv-mono"><?= e((string) $alias['local_part']) ?>@<?= e((string) $alias['domain']) ?></td>
                    <td class="sv-mono"><?= e((string) $alias['destination']) ?></td>
                    <td class="text-end">
                        <form method="post" action="/mail/aliases/delete" class="m-0">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= e((string) $alias['id']) ?>">
                            <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('mail.delete_alias')) ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <form method="post" action="/mail/aliases" class="card-body border-top">
        <?= csrf_field() ?>
        <div class="row g-2">
            <div class="col-12 col-md-3">
                <label class="form-label" for="alias_domain"><?= e(t('mail.domain_name')) ?></label>
                <select class="form-select" id="alias_domain" name="domain_id">
                    <?php foreach ($domains as $domain): ?>
                        <option value="<?= e((string) $domain['id']) ?>"><?= e((string) $domain['domain']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-12 col-md-3">
                <label class="form-label" for="alias_local"><?= e(t('mail.local_part')) ?></label>
                <input type="text" class="form-control" id="alias_local" name="local_part" required>
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label" for="destination"><?= e(t('mail.alias_destination')) ?></label>
                <input type="email" class="form-control" id="destination" name="destination" required>
            </div>
            <div class="col-12 col-md-2 d-flex align-items-end">
                <button type="submit" class="btn btn-primary w-100"><?= e(t('mail.add_alias')) ?></button>
            </div>
        </div>
    </form>
</div>
<?php require __DIR__ . '/lists.php'; ?>
<?php endif; ?>
