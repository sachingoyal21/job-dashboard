<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/bootstrap.php';
require_login_or_token();

$rows = db()->query('SELECT * FROM jobs WHERE ai_done <> 1 OR is_job = 1 ORDER BY captured_at DESC LIMIT 2000')->fetchAll();
$out = [];
foreach ($rows as $r) {
    foreach (['emails', 'phones', 'links', 'job_links', 'apply_methods', 'reasons'] as $k) $r[$k] = arr($r[$k]);
    foreach (['ai_done', 'is_job', 'domain_match', 'job_score'] as $k) $r[$k] = $r[$k] === null ? null : (int) $r[$k];
    foreach (['exp_min', 'exp_max'] as $k) $r[$k] = $r[$k] === null ? null : (float) $r[$k];
    $out[] = $r;
}
json_out(['jobs' => $out, 'ai_ready' => !empty(cfg()['anthropic_key'])]);
