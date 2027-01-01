<?php
declare(strict_types=1);

/**
 * @var array<string, mixed> $a
 * @var array<string, string> $errors
 * @var array<string, mixed> $facts
 */
use Sernuvio\Core\View;

$feld = static fn (array $d): string => View::partial('setup/field', $d + ['errors' => $errors]);
$gesetzt = $a['admin_password'] !== '';
$pflicht = !$facts['installed'];
?>
<h1 class="h4"><?= e(t('setup.account_title')) ?></h1>
<p class="text-secondary"><?= e(t($facts['installed'] ? 'setup.account_intro_installed' : 'setup.account_intro')) ?></p>
<form method="post" action="/step" novalidate>
    <?= $feld(['name' => 'admin_name', 'label' => 'setup.account_name', 'value' => $a['admin_name'], 'required' => $pflicht, 'attributes' => 'maxlength="100" autocomplete="name"']) ?>
    <?= $feld(['name' => 'admin_username', 'label' => 'account.username', 'value' => $a['admin_username'] ?? '', 'hint' => 'setup.username_hint', 'attributes' => 'maxlength="32" autocapitalize="none" spellcheck="false" autocomplete="off"']) ?>
    <?= $feld(['name' => 'admin_email', 'label' => 'auth.email', 'value' => $a['admin_email'], 'type' => 'email', 'required' => $pflicht, 'attributes' => 'maxlength="190" autocomplete="username"']) ?>
    <?= $feld(['name' => 'admin_password', 'label' => 'auth.password', 'value' => '', 'type' => 'password', 'required' => $pflicht && !$gesetzt,
        'hint' => isset($errors['admin_password']) ? '' : ($gesetzt ? 'setup.password_kept' : 'setup.password_hint'), 'attributes' => 'maxlength="200" autocomplete="new-password"']) ?>
    <?= $feld(['name' => 'admin_password_repeat', 'label' => 'setup.password_repeat', 'value' => '', 'type' => 'password', 'required' => $pflicht && !$gesetzt, 'attributes' => 'maxlength="200" autocomplete="new-password"']) ?>
    <?= View::partial('setup/form', compact('step', 'csrf', 'reached')) ?>
</form>
