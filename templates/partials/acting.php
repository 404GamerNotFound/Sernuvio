<?php
/** Hinweis über jeder Seite, solange jemand im Konto eines anderen arbeitet. */
$acting = \Sernuvio\Core\Auth::acting();
if ($acting === null) {
    return;
}
?>
<div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2" role="status">
    <span><?= e(t('acting.' . $acting['level'], ['name' => (string) $acting['user']['name']])) ?></span>
    <form method="post" action="/acting/stop"><?= csrf_field() ?><button type="submit" class="btn btn-sm btn-warning"><?= e(t('acting.stop')) ?></button></form>
</div>
