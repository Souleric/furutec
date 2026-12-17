<?php
// Furutec Editor — password reset for when nobody knows the password.
//
// Proof of ownership is hosting access, not email: someone with cPanel or FTP
// creates /config/reset-password.txt holding a code they make up, then types
// that code here with a new password.  /config is never served over HTTP, so
// the file can't be read or created from outside.  The file works once and
// only for an hour after it was saved.
//
// PHP 5.6-safe.
require_once __DIR__ . '/lib/auth.php';

define('FX_RESET_MIN_CODE', 8);
define('FX_RESET_TTL', 3600);

function fx_reset_path() { return dirname(fx_config_path()) . '/reset-password.txt'; }

/** Returns array(state, code).  state: none | short | expired | ready */
function fx_reset_state() {
    $path = fx_reset_path();
    clearstatcache(true, $path);
    if (!is_file($path)) return array('none', '');
    if (time() - (int)@filemtime($path) > FX_RESET_TTL) return array('expired', '');
    $raw  = (string)@file_get_contents($path, false, null, 0, 500);
    $code = trim(preg_replace('/^\xEF\xBB\xBF/', '', $raw));   // Notepad may add a BOM
    if (strlen($code) < FX_RESET_MIN_CODE) return array('short', '');
    return array('ready', $code);
}

$err  = '';
$ok   = false;
$lock = 'reset|' . fx_client_ip();          // separate from the sign-in lockout
list($state, $code) = fx_reset_state();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $state === 'ready') {
    $given = isset($_POST['code']) ? trim((string)$_POST['code']) : '';
    $new   = isset($_POST['new'])  ? (string)$_POST['new']  : '';
    $conf  = isset($_POST['conf']) ? (string)$_POST['conf'] : '';
    if (!fx_csrf_check(isset($_POST['csrf']) ? $_POST['csrf'] : '')) {
        $err = 'Session expired. Refresh the page and try again.';
    } elseif (fx_login_is_locked($lock)) {
        $err = 'Too many failed attempts. Try again in a few minutes.';
    } elseif (!hash_equals($code, $given)) {
        fx_login_record_failure($lock);
        $err = 'That code does not match the one in reset-password.txt.';
    } elseif (strlen($new) < 10) {
        $err = 'Password must be at least 10 characters.';
    } elseif ($new !== $conf) {
        $err = 'Passwords do not match.';
    } elseif (!@unlink(fx_reset_path())) {
        // Remove the file first: a code that outlives its reset is a spare key.
        $err = 'Could not remove reset-password.txt. Check the permissions of the config folder.';
    } elseif (!fx_change_password($new)) {
        $err = 'Could not save the new password. Check that the config folder is writable, then create reset-password.txt again.';
    } else {
        fx_login_clear_failures($lock);
        fx_login_clear_failures(fx_client_ip());
        $ok = true;
    }
}
$cfg  = fx_config();
$csrf = fx_csrf_token();
?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8"/>
    <meta name="viewport" content="width=device-width,initial-scale=1"/>
    <title>Furutec Editor · Reset Password</title>
    <link rel="stylesheet" href="assets/editor.css?v=31"/>
    <meta name="robots" content="noindex, nofollow"/>
</head>
<body class="fx-login-body">
    <form class="fx-login-card" method="post" autocomplete="off" novalidate>
        <div class="fx-login-brand">Reset the password</div>
        <?php if ($ok): ?>
        <div class="fx-alert fx-alert-ok">Password updated. Your username is <strong><?= fx_escape($cfg['admin_user']) ?></strong>. <a href="login.php">Sign in →</a></div>
        <?php else: ?>
        <?php if ($err !== ''): ?><div class="fx-alert fx-alert-error"><?= fx_escape($err) ?></div><?php endif; ?>
        <?php if ($state === 'ready'): ?>
        <div class="fx-login-sub">Enter the code from reset-password.txt and choose a new password.</div>
        <label class="fx-field">
            <span class="fx-field-label">Code from the file</span>
            <input class="fx-input" type="text" name="code" required autofocus/>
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
        <?php else: ?>
        <?php if ($state === 'expired'): ?><div class="fx-alert fx-alert-error">reset-password.txt is more than an hour old. Delete it and create a new one.</div><?php endif; ?>
        <?php if ($state === 'short'): ?><div class="fx-alert fx-alert-error">The code in reset-password.txt is too short. Use at least <?= FX_RESET_MIN_CODE ?> characters.</div><?php endif; ?>
        <div class="fx-login-sub">This needs your IT team, who can open the website hosting.</div>
        <ol class="fx-intro-steps">
            <li>In the hosting File Manager, open the website's <strong>config</strong> folder.</li>
            <li>Create a file named <strong>reset-password.txt</strong>.</li>
            <li>Type a code of your own in it, at least <?= FX_RESET_MIN_CODE ?> characters, and save.</li>
            <li>Within one hour, reload this page and enter the code.</li>
        </ol>
        <?php endif; ?>
        <?php endif; ?>
        <div class="fx-login-foot"><a href="login.php">Back to sign in</a></div>
    </form>
</body>
</html>
