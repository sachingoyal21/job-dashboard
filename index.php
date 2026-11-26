<?php
declare(strict_types=1);
require_once __DIR__ . '/lib/bootstrap.php';
start_session();

if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: ./');
    exit;
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['password'])) {
    $hash = (string) (cfg()['dashboard_password_hash'] ?? '');
    if ($hash !== '' && password_verify((string) $_POST['password'], $hash)) {
        session_regenerate_id(true);
        $_SESSION['ok'] = 1;
        header('Location: ./');
        exit;
    }
    sleep(1);
    $error = 'Wrong password';
}
$in = !empty($_SESSION['ok']);
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Job dashboard</title>
<link rel="stylesheet" href="assets/app.css?v=1">
</head>
<body>
<?php if (!$in): ?>
<form class="login" method="post">
  <h1>Job dashboard</h1>
  <input type="password" name="password" placeholder="Password" autofocus required>
  <button class="primary">Log in</button>
  <?php if ($error): ?><p class="err"><?= htmlspecialchars($error) ?></p><?php endif; ?>
</form>
<?php else: ?>
<header>
  <h1>Job dashboard</h1>
  <div id="stats" class="muted"></div>
  <div class="grow"></div>
  <button id="btnScore">Score new posts</button>
  <button id="btnRefresh">Refresh</button>
  <a class="btn" href="?logout=1">Log out</a>
</header>
<nav id="tabs"></nav>
<section class="toolbar">
  <input id="q" type="search" placeholder="Search role, company, text…">
  <select id="fTag">
    <option value="fit">Best, close and maybe fit</option>
    <option value="best_fit">Best fit only</option>
    <option value="close_fit">Close fit only</option>
    <option value="maybe_fit">Maybe fit only</option>
    <option value="not_fit">Not a fit</option>
    <option value="all">Everything</option>
  </select>
  <select id="fStatus">
    <option value="open">Not applied yet</option>
    <option value="applied">Applied and later</option>
    <option value="skipped">Skipped</option>
    <option value="all">Any status</option>
  </select>
  <span id="msg" class="muted"></span>
</section>
<main id="list"></main>

<dialog id="dlg">
  <h2 id="dlgTitle"></h2>
  <p id="dlgTo" class="muted"></p>
  <input id="dlgSubject" type="text" placeholder="Subject">
  <textarea id="dlgBody" rows="12"></textarea>
  <p id="dlgMsg" class="muted"></p>
  <div class="row">
    <button id="dlgRedo">Write again</button>
    <div class="grow"></div>
    <button id="dlgClose">Close</button>
    <button id="dlgCopy">Copy</button>
    <button id="dlgGo" class="primary"></button>
  </div>
</dialog>
<script src="assets/app.js?v=1"></script>
<?php endif; ?>
</body>
</html>
