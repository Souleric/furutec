<?php
require_once __DIR__ . '/lib/auth.php';
fx_require_login(true);  // allow this specific page even if must_change_password

$err = '';
$ok  = false;
$lock = 'change|' . fx_client_ip();   // separate from the sign-in lockout

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!fx_csrf_check(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
        $err = 'Session expired. Refresh the page and try again.';
    } else {
        $cur  = isset($_POST['cur'])  ? (string)$_POST['cur']  : '';
        $cfg  = fx_config();
        $new  = isset($_POST['new'])  ? (string)$_POST['new']  : '';
        $conf = isset($_POST['conf']) ? (string)$_POST['conf'] : '';
        // Being signed in isn't enough: an unattended computer must not be
        // able to lock everyone else out.
        if (fx_login_is_locked($lock)) {
            $err = 'Too many failed attempts. Try again in a few minutes.';
        } elseif (!password_verify($cur, $cfg['admin_pass_hash'])) {
            fx_login_record_failure($lock);
            $err = 'The current password is not correct.';
        } elseif (strlen($new) < 10) {
            $err = 'Password must be at least 10 characters.';
        } elseif ($new !== $conf) {
            $err = 'Passwords do not match.';
        } elseif ($new === 'changeme123') {
            $err = 'Please pick something other than the default password.';
        } elseif (!fx_change_password($new)) {
            $err = 'Could not save the new password. Check that /config is writable.';
        } else {
            fx_login_clear_failures($lock);
            $ok = true;
        }
    }
}
$csrf = fx_csrf_token();
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"/>
    <meta name="viewport" content="width=device-width,initial-scale=1"/>
    <title>Furutec Editor · Change Password</title>
    <link rel="stylesheet" href="assets/editor.css?v=3"/>
    <link rel="icon" href="data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><rect width='100' height='100' rx='18' fill='%232E3192'/><text x='50' y='72' text-anchor='middle' font-family='-apple-system,Arial,sans-serif' font-weight='800' font-size='62' fill='white'>F</text></svg>"/>
    <meta name="robots" content="noindex, nofollow"/>
</head>
<body class="fx-login-body">
    <form class="fx-login-card" method="post" autocomplete="off" novalidate>
        <div class="fx-login-brand">Set a new password</div>
        <div class="fx-login-sub"><?= fx_must_change_password() ? 'First-time login — please replace the default password.' : 'This replaces the password used to sign in to the editor.' ?></div>

        <?php if ($err !== ''): ?>
        <div class="fx-alert fx-alert-error"><?= fx_escape($err) ?></div>
        <?php endif; ?>
        <?php if ($ok): ?>
        <div class="fx-alert fx-alert-ok">Password updated. <a href="index.php">Open the editor →</a></div>
        <?php else: ?>

        <label class="fx-field">
            <span class="fx-field-label">Current password</span>
            <input class="fx-input" type="password" name="cur" required autofocus/>
        </label>
        <label class="fx-field">
            <span class="fx-field-label">New password (10+ characters)</span>
            <input class="fx-input" type="password" name="new" required minlength="10"/>
        </label>
        <label class="fx-field">
            <span class="fx-field-label">Confirm new password</span>
            <input class="fx-input" type="password" name="conf" required minlength="10"/>
        </label>
        <input type="hidden" name="csrf" value="<?= fx_escape($csrf) ?>"/>
        <button type="submit" class="fx-btn fx-btn-primary fx-btn-block">Save new password</button>
        <?php endif; ?>

        <div class="fx-login-foot">
            <?php if (!fx_must_change_password()): ?><a href="index.php">Back to the editor</a> · <?php endif; ?>
            <a href="logout.php">Sign out</a>
        </div>
    </form>
</body>
</html>
