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
        'resume_points' => $r['resume_points'], 'company_note' => $r['company_note']]);
}

$cols = 'id, url, author, author_url, posted_ago, source, captured_at, ai_done, role, company, exp_min, exp_max, location_text, location_class,
    work_mode, working_days, apply_methods, apply_email, apply_link, match_score, strengths, gaps, summary, tag, reasons, status, notes, applied_at,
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
    foreach (['apply_methods', 'reasons', 'strengths', 'gaps'] as $k) $r[$k] = arr($r[$k]);
    foreach (['ai_done', 'has_draft', 'has_dm', 'has_points'] as $k) $r[$k] = (int) $r[$k];
    foreach (['exp_min', 'exp_max'] as $k) $r[$k] = $r[$k] === null ? null : (float) $r[$k];
    $r['match_score'] = $r['match_score'] === null ? null : (int) $r['match_score'];
    $out[] = $r;
}
$c = $pdo->prepare("SELECT COALESCE(tag, 'none') AS t, COUNT(*) AS n FROM jobs2 WHERE user_id = ? AND ai_done = 1 AND is_job = 1 AND dup_of IS NULL GROUP BY tag");
$c->execute([$user['id']]);
$counts = [];
foreach ($c->fetchAll() as $row) $counts[$row['t']] = (int) $row['n'];
json_out(['jobs' => $out, 'counts' => $counts, 'pending' => pending_count($user['id']), 'ai_ready' => ai_ready(),
    'over_cap' => over_cap($user), 'all' => $all]);
