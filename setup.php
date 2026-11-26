<?php
// One-time setup screen: sets the dashboard password and the Anthropic API key, then locks itself.
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';

$c = cfg();
$file = $c['_dir'] . '/local-secrets.php';
$done = is_file($file);
$msg = '';
if (!$done && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $code = (string) ($_POST['code'] ?? '');
    $pass = (string) ($_POST['password'] ?? '');
    $key = trim((string) ($_POST['key'] ?? ''));
    if (empty($c['setup_code_hash']) || !password_verify($code, (string) $c['setup_code_hash'])) {
        sleep(2);
        $msg = 'Wrong setup code.';
    } elseif (strlen($pass) < 8) {
        $msg = 'Choose a password of at least 8 characters.';
    } elseif (!preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,}$/', $key)) {
        $msg = 'That does not look like an Anthropic API key (it starts with sk-ant-).';
    } else {
        $data = ['dashboard_password_hash' => password_hash($pass, PASSWORD_DEFAULT), 'anthropic_key' => $key];
        $ok = file_put_contents($file, "<?php\nreturn " . var_export($data, true) . ";\n", LOCK_EX);
        if ($ok === false) {
            $msg = 'Could not save on the server.';
        } else {
            @chmod($file, 0600);
            $done = true;
            $msg = 'Saved. This screen is now locked.';
        }
    }
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Job dashboard setup</title>
<link rel="stylesheet" href="assets/app.css?v=1">
</head>
<body>
<form class="login" method="post" autocomplete="off">
  <h1>One-time setup</h1>
  <?php if ($msg): ?><p class="<?= $done ? 'muted' : 'err' ?>"><?= htmlspecialchars($msg) ?></p><?php endif; ?>
  <?php if ($done): ?>
    <p class="muted">Setup is complete. <a href="./">Open the dashboard</a></p>
  <?php else: ?>
    <input type="password" name="code" placeholder="Setup code" required>
    <input type="password" name="password" placeholder="New dashboard password" minlength="8" required>
    <input type="password" name="key" placeholder="Anthropic API key (sk-ant-…)" required>
    <button class="primary">Save</button>
    <p class="muted">The key is stored only on your server and is never shown again.</p>
  <?php endif; ?>
</form>
</body>
</html>
