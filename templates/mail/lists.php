<?php
/** Mailinglisten. @var list<array<string, mixed>> $listen @var list<array<string, mixed>> $domains */
$formular = static function (?array $l) use ($domains): void {
    $n = 'ml' . (int) ($l['id'] ?? 0); ?>
    <form method="post" action="/mail/lists" class="row g-2"><?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int) ($l['id'] ?? 0) ?>">
        <?php if ($l === null): ?>
            <div class="col-12 col-md-6"><label class="form-label small" for="<?= $n ?>l"><?= e(t('mail.address')) ?></label>
                <div class="input-group"><input class="form-control" id="<?= $n ?>l" name="local_part" required placeholder="team">
                    <span class="input-group-text">@</span>
                    <select class="form-select" name="domain_id" aria-label="<?= e(t('mail.domain_name')) ?>"><?php foreach ($domains as $d): ?><option value="<?= (int) $d['id'] ?>"><?= e((string) $d['domain']) ?></option><?php endforeach; ?></select></div></div>
        <?php endif; ?>
        <div class="col-12 col-md-6"><label class="form-label small" for="<?= $n ?>t"><?= e(t('mail_list.name')) ?></label>
            <input class="form-control" id="<?= $n ?>t" name="title" maxlength="80" value="<?= e((string) ($l['title'] ?? '')) ?>"></div>
        <div class="col-12 col-md-6"><label class="form-label small" for="<?= $n ?>c"><?= e(t('mail_list.contact')) ?></label>
            <input type="email" class="form-control" id="<?= $n ?>c" name="contact" required value="<?= e((string) ($l['contact'] ?? '')) ?>">
            <div class="form-text"><?= e(t('mail_list.contact_hint')) ?></div></div>
        <div class="col-12"><label class="form-label small" for="<?= $n ?>m"><?= e(t('mail_list.members')) ?></label>
            <textarea class="form-control sv-mono" id="<?= $n ?>m" name="members" rows="5"><?= e((string) ($l['members'] ?? '')) ?></textarea>
            <div class="form-text"><?= e(t('mail_list.members_hint', ['max' => \Sernuvio\Core\MailLists::MAX_MEMBERS])) ?></div></div>
        <?php foreach (['post' => \Sernuvio\Core\MailLists::POST, 'reply' => \Sernuvio\Core\MailLists::REPLY] as $feld => $werte): ?>
            <div class="col-12 col-md-6"><label class="form-label small" for="<?= $n . $feld ?>"><?= e(t('mail_list.' . $feld)) ?></label>
                <select class="form-select" id="<?= $n . $feld ?>" name="<?= $feld ?>"><?php foreach ($werte as $w): ?><option value="<?= $w ?>"<?= ($l[$feld] ?? $werte[0]) === $w ? ' selected' : '' ?>><?= e(t('mail_list.' . $feld . '_' . $w)) ?></option><?php endforeach; ?></select></div>
        <?php endforeach; ?>
        <div class="col-12"><label class="form-label small" for="<?= $n ?>p"><?= e(t('mail_list.posters')) ?></label>
            <textarea class="form-control sv-mono" id="<?= $n ?>p" name="posters" rows="2"><?= e((string) ($l['posters'] ?? '')) ?></textarea></div>
        <div class="col-12"><button type="submit" class="btn btn-primary"><?= e(t($l === null ? 'mail_list.create' : 'common.save')) ?></button></div>
    </form>
<?php };
?>
<div class="card mb-4" id="sv-lists">
    <div class="card-header"><?= e(t('mail_list.title')) ?></div>
    <ul class="list-group list-group-flush">
        <?php foreach ($listen as $l): $zahl = $l['members'] === '' ? 0 : substr_count((string) $l['members'], "\n") + 1; ?>
            <li class="list-group-item">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="me-auto min-w-0"><span class="sv-mono text-break"><?= e($l['local_part'] . '@' . $l['domain']) ?></span>
                        <span class="d-block small text-secondary"><?= e(t('mail_list.count', ['count' => $zahl])) ?> · <?= e(t('mail_list.post_' . $l['post'])) ?></span></span>
                    <form method="post" action="/mail/lists/delete" data-sv-confirm="<?= e(t('mail_list.delete_confirm')) ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $l['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('common.delete')) ?></button></form>
                </div>
                <details class="mt-2"><summary class="small"><?= e(t('mail_list.edit')) ?></summary><div class="mt-2"><?php $formular($l); ?></div></details>
            </li>
        <?php endforeach; ?>
    </ul>
    <div class="card-body<?= $listen === [] ? '' : ' border-top' ?>">
        <p class="small text-secondary"><?= e(t('mail_list.hint')) ?></p>
        <details><summary><?= e(t('mail_list.create')) ?></summary><div class="mt-3"><?php $formular(null); ?></div></details>
    </div>
</div>
