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
    $u = user_by('username', strtolower(trim((string) ($_POST['username'] ?? ''))));
    if ($u && $u['status'] === 'active' && $u['password_hash'] && password_verify((string) $_POST['password'], $u['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['uid'] = $u['id'];
        header('Location: ./');
        exit;
    }
    sleep(1);
    $error = 'Wrong username or password';
}
$me = !empty($_SESSION['uid']) ? user_by('id', (string) $_SESSION['uid']) : null;
if ($me && $me['status'] !== 'active') $me = null;
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Job dashboard</title>
<link rel="stylesheet" href="assets/app.css?v=3">
</head>
<body>
<?php if (!$me): ?>
<form class="login" method="post">
  <h1>Job dashboard</h1>
  <input type="text" name="username" placeholder="Username" autocomplete="username" autofocus required>
  <input type="password" name="password" placeholder="Password" autocomplete="current-password" required>
  <button class="primary">Log in</button>
  <?php if ($error): ?><p class="err"><?= htmlspecialchars($error) ?></p><?php endif; ?>
</form>
<?php else: ?>
<header>
  <h1>Job dashboard</h1>
  <nav id="views">
    <a href="#jobs">Jobs</a><a href="#settings">Settings</a><?php if ($me['is_admin']): ?><a href="#admin">Admin</a><?php endif; ?>
  </nav>
  <div id="stats" class="muted"></div>
  <div class="grow"></div>
  <span class="muted"><?= htmlspecialchars($me['name'] ?: $me['username']) ?></span>
  <a class="btn" href="?logout=1">Log out</a>
</header>

<section id="v-jobs">
  <nav id="tabs"></nav>
  <div class="toolbar">
    <input id="q" type="search" placeholder="Search role, company, notes…">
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
    <select id="fSource">
      <option value="all">All sources</option>
      <option value="feed">LinkedIn feed</option>
      <option value="search">LinkedIn search</option>
      <option value="web">Web search</option>
      <option value="careers">Company pages</option>
      <option value="target">Target companies</option>
    </select>
    <button id="btnFind">Find jobs on the web</button>
    <span id="msg" class="muted"></span>
  </div>
  <main id="list"></main>
</section>
<section id="v-settings" hidden></section>
<section id="v-admin" hidden></section>

<dialog id="dlg">
  <h2 id="dlgTitle"></h2>
  <p id="dlgTo" class="muted"></p>
  <input id="dlgSubject" type="text" placeholder="Subject">
  <textarea id="dlgBody" rows="11"></textarea>
  <p id="dlgNote" class="muted"></p>
  <p id="dlgMsg" class="muted"></p>
  <div class="row">
    <button id="dlgRedo">Write again</button>
    <div class="grow"></div>
    <button id="dlgClose">Close</button>
    <button id="dlgCopy">Copy</button>
    <button id="dlgGo" class="primary"></button>
  </div>
</dialog>
<script src="assets/app.js?v=5"></script>
<?php endif; ?>
</body>
</html>
