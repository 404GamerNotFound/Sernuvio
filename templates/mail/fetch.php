<?php
/** Alte Mails eines Postfachs holen. @var array<string, mixed> $konto @var string $adresse @var array<string, array<string, mixed>> $uebernahmen */
$u = $uebernahmen[$adresse] ?? null;
$laeuft = ($u['state'] ?? '') === 'running';
$werte = $u === null ? [] : ['copied' => (int) ($u['copied'] ?? 0), 'found' => (int) ($u['found'] ?? 0), 'folder' => (string) ($u['folder'] ?? ''), 'source' => (string) ($u['source'] ?? '')];
$grund = in_array($u['error'] ?? '', ['host', 'private', 'tls', 'auth', 'connect', 'quota', 'lost', 'renumbered', 'interrupted'], true) ? $u['error'] : 'server';
?>
<details class="mt-2"<?= $laeuft ? ' open data-sv-poll="10"' : '' ?>>
    <summary class="small"><?= e(t('mail_fetch.title')) ?></summary>
    <div class="mt-2" style="max-width: 36rem">
        <?php if ($laeuft): ?>
            <p class="small mb-0"><?= e(t('mail_fetch.running', $werte)) ?></p>
        <?php else: ?>
            <?php if ($u !== null): ?>
                <div class="alert alert-<?= $u['state'] === 'done' ? 'success' : 'warning' ?> small py-2">
                    <?= e(t($u['state'] === 'done' ? 'mail_fetch.done' : 'mail_fetch.failed', $werte)) ?>
                    <?php if ($u['state'] !== 'done'): ?><br><?= e(t('mail_fetch.error_' . $grund)) ?><?php if (($u['detail'] ?? '') !== ''): ?> <span class="text-break">(<?= e((string) $u['detail']) ?>)</span><?php endif; ?><?php endif; ?>
                    <?php if ((int) ($u['skipped'] ?? 0) > 0): ?><br><?= e(t('mail_fetch.skipped', ['count' => (int) $u['skipped']])) ?><?php endif; ?>
                </div>
            <?php endif; ?>
            <p class="small text-secondary mb-2"><?= e(t('mail_fetch.hint')) ?></p>
            <form method="post" action="/mail/accounts/fetch" class="d-grid gap-2" autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= e((string) $konto['id']) ?>">
                <input class="form-control form-control-sm" name="server" required maxlength="190" placeholder="imap.example.com" value="<?= e((string) ($u['host'] ?? '')) ?>" aria-label="<?= e(t('mail_fetch.server')) ?>">
                <input class="form-control form-control-sm" name="user" required maxlength="255" value="<?= e((string) ($u['source'] ?? $adresse)) ?>" aria-label="<?= e(t('mail_fetch.user')) ?>">
                <input type="password" class="form-control form-control-sm" name="password" required maxlength="255" autocomplete="new-password" placeholder="<?= e(t('mail_fetch.password')) ?>" aria-label="<?= e(t('mail_fetch.password')) ?>">
                <button type="submit" class="btn btn-sm btn-primary justify-self-start"><?= e(t('mail_fetch.start')) ?></button>
            </form>
        <?php endif; ?>
    </div>
</details>
