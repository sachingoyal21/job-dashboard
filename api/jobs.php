<?php
// Job list for the dashboard. Light rows only (no post text); fit jobs by default so it loads fast.
declare(strict_types=1);
require_once __DIR__ . '/../lib/ai.php';
$user = require_user();
$pdo = db();

if (isset($_GET['id'])) {
    $st = $pdo->prepare('SELECT * FROM jobs2 WHERE id = ? AND user_id = ?');
    $st->execute([(string) $_GET['id'], $user['id']]);
    $r = $st->fetch();
    if (!$r) json_out(['error' => 'Job not found'], 404);
    json_out(['post_text' => $r['post_text'], 'draft_subject' => $r['draft_subject'], 'draft_body' => $r['draft_body'], 'dm_body' => $r['dm_body'],
        'resume_points' => $r['resume_points'], 'company_note' => $r['company_note'], 'depth' => depth_view($r, resumes_of($user['id']))]);
}

$cols = 'id, url, author, author_url, posted_ago, source, captured_at, ai_done, role, company, exp_min, exp_max, location_text, location_class,
    work_mode, working_days, apply_methods, apply_email, apply_link, match_score, strengths, gaps, summary, tag, reasons, status, notes, applied_at,
    depth_state, depth_score, kw_score, depth_scores, apply_resume, applied_resume, CASE WHEN depth_reqs LIKE \'%"limited":true%\' THEN 1 ELSE 0 END AS depth_limited,
    CASE WHEN draft_body IS NULL OR draft_body = \'\' THEN 0 ELSE 1 END AS has_draft, CASE WHEN dm_body IS NULL OR dm_body = \'\' THEN 0 ELSE 1 END AS has_dm,
    CASE WHEN resume_points IS NULL OR resume_points = \'\' THEN 0 ELSE 1 END AS has_points';
$all = !empty($_GET['all']);
$where = $all
    ? '(ai_done <> 1 OR is_job = 1)'
    : "(ai_done <> 1 OR tag IN ('best_fit', 'close_fit', 'maybe_fit') OR (is_job = 1 AND status <> 'new'))";
$st = $pdo->prepare("SELECT $cols FROM jobs2 WHERE user_id = ? AND dup_of IS NULL AND $where ORDER BY captured_at DESC LIMIT 1500");
$st->execute([$user['id']]);
$out = [];
foreach ($st->fetchAll() as $r) {
    // Strict freshness rule: a job published too long ago is not shown, unless you already acted on it.
    if ($r['status'] === 'new' && too_old($r['posted_ago'], $r['captured_at'], $user['prefs'], $r['source'])) continue;
    foreach (['apply_methods', 'reasons', 'strengths', 'gaps'] as $k) $r[$k] = arr($r[$k]);
    foreach (['ai_done', 'has_draft', 'has_dm', 'has_points', 'depth_limited'] as $k) $r[$k] = (int) $r[$k];
    foreach (['exp_min', 'exp_max'] as $k) $r[$k] = $r[$k] === null ? null : (float) $r[$k];
    foreach (['match_score', 'depth_state', 'depth_score', 'kw_score'] as $k) $r[$k] = $r[$k] === null ? null : (int) $r[$k];
    $r['depth_scores'] = (object) ((array) json_decode((string) $r['depth_scores'], true));
    $out[] = $r;
}
$c = $pdo->prepare("SELECT tag, status, posted_ago, captured_at, source FROM jobs2 WHERE user_id = ? AND ai_done = 1 AND is_job = 1 AND dup_of IS NULL");
$c->execute([$user['id']]);
$counts = [];
$hiddenOld = 0;
foreach ($c->fetchAll() as $row) {
    if ($row['status'] === 'new' && too_old($row['posted_ago'], $row['captured_at'], $user['prefs'], $row['source'])) {
        if (in_array($row['tag'], ['best_fit', 'close_fit', 'maybe_fit'], true)) $hiddenOld++;
        continue;
    }
    $t = $row['tag'] ?? 'none';
    $counts[$t] = ($counts[$t] ?? 0) + 1;
}
$resumes = array_map(fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'version' => (int) $r['version'], 'is_main' => (int) $r['is_main']], resumes_of($user['id']));
json_out(['jobs' => $out, 'counts' => $counts, 'pending' => pending_count($user['id']), 'depth_pending' => depth_count($user['id']), 'resumes' => $resumes, 'ai_ready' => ai_ready(),
    'over_cap' => over_cap($user), 'all' => $all,
    'hidden_old' => $hiddenOld, 'max_age_days' => (float) ($user['prefs']['max_age_days'] ?? 5), 'max_age_days_web' => max_age_for($user['prefs'], 'web')]);
