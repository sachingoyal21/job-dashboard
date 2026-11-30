<?php
// Invited users choose their password here.
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';
start_session();
$code = (string) ($_GET['code'] ?? $_POST['code'] ?? '');
$u = preg_match('/^[a-f0-9]{40}$/', $code) ? user_by('invite_code', $code) : null;
if ($u && $u['status'] !== 'invited') $u = null;
$msg = '';
if ($u && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $pass = (string) ($_POST['password'] ?? '');
    if (strlen($pass) < 8) {
        $msg = 'Use at least 8 characters.';
    } else {
        db()->prepare("UPDATE users SET password_hash = ?, status = 'active', invite_code = NULL WHERE id = ?")->execute([password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
        session_regenerate_id(true);
        $_SESSION['uid'] = $u['id'];
        header('Location: ./#settings');
        exit;
    }
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow"><title>Join the job dashboard</title><link rel="stylesheet" href="assets/app.css?v=3"></head>
<body>
<form class="login" method="post" autocomplete="off">
  <h1>Job dashboard</h1>
  <?php if (!$u): ?>
    <p class="err">This invite link is not valid any more. Ask for a new one.</p>
  <?php else: ?>
    <p class="muted">Welcome, <?= htmlspecialchars($u['name'] ?: $u['username']) ?>. Your username is <b><?= htmlspecialchars($u['username']) ?></b>. Choose a password.</p>
    <input type="hidden" name="code" value="<?= htmlspecialchars($code) ?>">
    <input type="password" name="password" placeholder="New password (8+ characters)" minlength="8" required autofocus>
    <button class="primary">Create my account</button>
    <?php if ($msg): ?><p class="err"><?= htmlspecialchars($msg) ?></p><?php endif; ?>
  <?php endif; ?>
</form>
</body></html>
