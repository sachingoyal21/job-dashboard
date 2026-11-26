<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/ai.php';
require_login_or_token();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
if (empty(cfg()['anthropic_key'])) json_out(['error' => 'The AI key is not set on the server yet.'], 400);

$b = body();
$type = ($b['type'] ?? 'email') === 'dm' ? 'dm' : 'email';
$st = db()->prepare('SELECT * FROM jobs WHERE post_id = ?');
$st->execute([(string) ($b['id'] ?? '')]);
$job = $st->fetch();
if (!$job) json_out(['error' => 'Job not found'], 404);

@set_time_limit(120);
try {
    $d = draft_message($job, $type);
} catch (Throwable $e) {
    json_out(['error' => $e->getMessage()], 502);
}
if ($type === 'dm') {
    db()->prepare('UPDATE jobs SET dm_body = ?, updated_at = ? WHERE post_id = ?')->execute([$d['body'], now(), $job['post_id']]);
} else {
    db()->prepare('UPDATE jobs SET draft_subject = ?, draft_body = ?, updated_at = ? WHERE post_id = ?')
        ->execute([$d['subject'], $d['body'], now(), $job['post_id']]);
}
json_out($d);
