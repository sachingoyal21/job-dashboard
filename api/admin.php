<?php
// Admin: invite people, set their monthly AI cap, see usage.
declare(strict_types=1);
require_once __DIR__ . '/../lib/ai.php';
$admin = require_admin();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $b = body();
    $action = (string) ($b['action'] ?? '');
    if ($action === 'invite') {
        $username = strtolower(trim((string) ($b['username'] ?? '')));
        if (!preg_match('/^[a-z0-9._-]{3,30}$/', $username)) json_out(['error' => 'Username: 3-30 letters, numbers, dot, dash or underscore.'], 400);
        if (user_by('username', $username)) json_out(['error' => 'That username is taken.'], 400);
        $count = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        if ($count >= 25) json_out(['error' => 'User limit reached.'], 400);
        $cap = isset($b['cap_usd']) && is_numeric($b['cap_usd']) ? max(0, min(200, (float) $b['cap_usd'])) : 25.0;
        $code = bin2hex(random_bytes(20));
        $pdo->prepare('INSERT INTO users (id, username, name, is_admin, api_token, invite_code, status, prefs, profile, cap_usd, created_at) VALUES (?,?,?,0,?,?,?,?,?,?,?)')
            ->execute([uid(), $username, cut(trim((string) ($b['name'] ?? '')), 120) ?: $username, bin2hex(random_bytes(24)), $code, 'invited',
                json_encode(default_prefs()), '{}', $cap, now()]);
        json_out(['ok' => true, 'join_path' => 'join.php?code=' . $code]);
    }
    if ($action === 'rescore_all') {
        // Re-read every post of the admin's own account, including ones judged "not a job".
        $n = $pdo->prepare("UPDATE jobs2 SET ai_done = 0, ai_tries = 0 WHERE user_id = ? AND ai_done <> 0 AND (? = 0 OR is_job = 0)");
        $n->execute([$admin['id'], empty($b['only_not_job']) ? 0 : 1]);
        json_out(['ok' => true, 'reset' => $n->rowCount()]);
    }
    $target = user_by('id', (string) ($b['id'] ?? ''));
    if (!$target) json_out(['error' => 'User not found'], 404);
    if ($action === 'cap') {
        $cap = is_numeric($b['cap_usd'] ?? null) ? max(0, min(500, (float) $b['cap_usd'])) : null;
        $pdo->prepare('UPDATE users SET cap_usd = ? WHERE id = ?')->execute([$cap, $target['id']]);
    } elseif ($action === 'disable' || $action === 'enable') {
        if ($target['is_admin']) json_out(['error' => 'The admin account cannot be disabled.'], 400);
        $pdo->prepare('UPDATE users SET status = ? WHERE id = ?')->execute([$action === 'disable' ? 'disabled' : ($target['password_hash'] ? 'active' : 'invited'), $target['id']]);
    } elseif ($action === 'reinvite') {
        $code = bin2hex(random_bytes(20));
        $pdo->prepare("UPDATE users SET invite_code = ?, status = 'invited' WHERE id = ? AND is_admin = 0")->execute([$code, $target['id']]);
        json_out(['ok' => true, 'join_path' => 'join.php?code=' . $code]);
    } else {
        json_out(['error' => 'Unknown action'], 400);
    }
    json_out(['ok' => true]);
}

$users = [];
foreach ($pdo->query('SELECT id, username, name, is_admin, status, cap_usd, created_at FROM users ORDER BY created_at')->fetchAll() as $u) {
    $n = $pdo->prepare('SELECT COUNT(*) FROM jobs2 WHERE user_id = ? AND is_job = 1');
    $n->execute([$u['id']]);
    $users[] = ['id' => $u['id'], 'username' => $u['username'], 'name' => $u['name'], 'is_admin' => (int) $u['is_admin'], 'status' => $u['status'],
        'cap_usd' => $u['cap_usd'] === null ? null : (float) $u['cap_usd'], 'month_cost' => round(month_cost($u['id']), 2), 'jobs' => (int) $n->fetchColumn()];
}
$kinds = [];
foreach ($pdo->query("SELECT kind, COUNT(*) AS calls, SUM(cost) AS cost FROM usage_log WHERE at >= '" . gmdate('Y-m-01 00:00:00') . "' GROUP BY kind")->fetchAll() as $k) {
    $kinds[] = ['kind' => $k['kind'], 'calls' => (int) $k['calls'], 'cost' => round((float) $k['cost'], 2)];
}
$err = @file_get_contents(cfg()['_dir'] . '/last-ai-error.txt');
if (!empty($_GET['jd'])) {
    // Checks what the server can read from one job link.
    require_once __DIR__ . '/../lib/sources.php';
    $u = (string) $_GET['jd'];
    $html = safe_fetch($u, 12);
    json_out(['status' => $GLOBALS['last_fetch_code'] ?? 0, 'html_bytes' => strlen($html), 'jsonld' => mb_strlen(jsonld_description($html)), 'page_text' => mb_strlen(html_to_text($html)),
        'description' => mb_strlen($d = job_description($u)), 'starts' => cut($d, 160)]);
}
if (!empty($_GET['debug'])) {
    $raw = $pdo->query("SELECT v FROM meta WHERE k = 'last_score_raw'")->fetchColumn();
    $nj = $pdo->prepare('SELECT COUNT(*) FROM jobs2 WHERE user_id = ? AND ai_done = 1 AND is_job = 0');
    $nj->execute([$admin['id']]);
    json_out(['last_score_raw' => $raw, 'not_job' => (int) $nj->fetchColumn()]);
}
json_out(['users' => $users, 'usage_by_kind' => $kinds, 'last_ai_error' => $err ? cut(trim($err), 400) : null, 'model' => ai_model()]);
