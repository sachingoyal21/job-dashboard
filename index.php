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
function ico(string $d): string
{
    return '<svg class="i" viewBox="0 0 24 24" aria-hidden="true"><path d="' . $d . '"/></svg>';
}
$name = $me ? ($me['name'] ?: $me['username']) : '';
// New people go through setup once. Anyone can open it again from Settings.
$setup = $me && (empty($me['onboarded_at']) || isset($_GET['setup']));
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Job dashboard</title>
<link rel="stylesheet" href="assets/app.css?v=11">
</head>
<?php if (!$me): ?>
<body class="auth">
<div class="login">
  <div class="brand">Job dashboard</div>
  <h1>Welcome back</h1>
  <form class="card" method="post">
    <label>Username<input type="text" name="username" autocomplete="username" autofocus required></label>
    <label>Password<input type="password" name="password" autocomplete="current-password" required></label>
    <?php if ($error): ?><p class="err"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <button class="dark">Sign in</button>
  </form>
</div>
</body>
<?php elseif ($setup): ?>
<body class="setup">
<header class="setup-top">
  <div class="brand">Job dashboard</div>
  <div class="grow"></div>
  <?php if (!empty($me['onboarded_at'])): ?><a class="btn" href="./">Back to dashboard</a><?php endif; ?>
  <a class="btn ghost" href="?logout=1">Log out</a>
</header>
<main id="setup" data-rerun="<?= empty($me['onboarded_at']) ? '0' : '1' ?>"><p class="muted">Loading…</p></main>
<div id="toast" role="status"></div>
<script src="assets/app.js?v=17"></script>
<script src="assets/onboard.js?v=1"></script>
</body>
<?php else: ?>
<body>
<div class="app">
  <aside class="side">
    <div class="brand">Job dashboard</div>
    <nav id="views">
      <a href="#jobs"><?= ico('M4 7h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2') ?>Jobs<span class="n" id="navJobs"></span></a>
      <a href="#targets"><?= ico('M3 21h18M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16M9 7h1M14 7h1M9 11h1M14 11h1M9 15h1M14 15h1') ?>Target companies<span class="n" id="navTargets"></span></a>
      <a href="#insights"><?= ico('M4 20V10M10 20V4M16 20v-7M22 20H2') ?>Insights</a>
      <a href="#settings"><?= ico('M4 21v-7M4 10V3M12 21v-9M12 8V3M20 21v-5M20 12V3M1 14h6M9 8h6M17 16h6') ?>Settings</a>
      <?php if ($me['is_admin']): ?><a href="#admin"><?= ico('M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8M23 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75') ?>People and usage</a><?php endif; ?>
    </nav>
    <div class="box"><b>AI usage this month</b><span id="usage" class="muted">…</span></div>
    <div class="me">
      <div class="avatar"><?= htmlspecialchars(mb_strtoupper(mb_substr($name, 0, 1))) ?></div>
      <div class="who"><div><?= htmlspecialchars($name) ?></div><div class="muted small"><?= htmlspecialchars($me['username']) ?></div></div>
      <a class="btn ghost sq" href="?logout=1" title="Log out" aria-label="Log out"><?= ico('M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9') ?></a>
    </div>
  </aside>

  <div class="main">
    <div id="runbar" hidden></div>
    <section id="v-jobs" class="view">
      <div class="head">
        <div><h1>Jobs</h1><p id="stats">Openings matched against your resume.</p></div>
        <div class="grow"></div>
        <button id="btnFind"><?= ico('M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16M21 21l-4.35-4.35') ?><span class="lab">Search the web</span></button>
        <button id="btnTargets"><?= ico('M3 21h18M5 21V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2v16M9 7h1M14 7h1M9 11h1M14 11h1') ?><span class="lab">Check target companies</span></button>
      </div>
      <div id="tabs" class="tabs"></div>
      <div class="filters">
        <input id="q" name="job-filter" type="search" autocomplete="off" placeholder="Search role, company, notes">
        <select id="fTag" aria-label="Fit">
          <option value="fit">Best, close and maybe fit</option>
          <option value="best_fit">Best fit only</option>
          <option value="close_fit">Close fit only</option>
          <option value="maybe_fit">Maybe fit only</option>
          <option value="not_fit">Not a fit</option>
          <option value="all">Everything</option>
        </select>
        <select id="fStatus" aria-label="Status">
          <option value="open">Not applied yet</option>
          <option value="applied">Applied and later</option>
          <option value="skipped">Skipped</option>
          <option value="all">Any status</option>
        </select>
        <select id="fSource" aria-label="Source">
          <option value="all">All sources</option>
          <option value="feed">LinkedIn feed</option>
          <option value="search">LinkedIn search</option>
          <option value="web">Web search</option>
          <option value="careers">Company pages</option>
          <option value="target">Target companies</option>
          <option value="naukri">Naukri</option>
        </select>
        <span id="msg"></span>
      </div>
      <div id="list"></div>
    </section>
    <section id="v-targets" class="view" hidden></section>
    <section id="v-insights" class="view" hidden></section>
    <section id="v-settings" class="view" hidden></section>
    <section id="v-admin" class="view" hidden></section>
  </div>
</div>

<dialog id="dlg">
  <h2 id="dlgTitle"></h2>
  <p id="dlgTo" class="muted"></p>
  <input id="dlgSubject" type="text" placeholder="Subject">
  <textarea id="dlgBody" rows="11"></textarea>
  <p id="dlgNote" class="muted small" style="margin-top:8px"></p>
  <p id="dlgMsg" class="muted small" style="margin-top:4px"></p>
  <div class="rowbtns">
    <button id="dlgRedo">Write again</button>
    <div class="grow"></div>
    <button id="dlgClose">Close</button>
    <button id="dlgCopy">Copy</button>
    <button id="dlgGo" class="dark"></button>
  </div>
</dialog>
<div id="toast" role="status"></div>
<script src="assets/app.js?v=17"></script>
</body>
<?php endif; ?>
</html>
