<?php
// Writes an email or DM draft, or tailored resume points, for one job.
declare(strict_types=1);
require_once __DIR__ . '/../lib/ai.php';
$user = require_user();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
if (!ai_ready()) json_out(['error' => 'The AI key is not set on the server yet.'], 400);

$b = body();
$type = in_array($b['type'] ?? '', ['email', 'dm', 'points', 'fit'], true) ? $b['type'] : 'email';
$st = db()->prepare('SELECT * FROM jobs2 WHERE id = ? AND user_id = ?');
$st->execute([(string) ($b['id'] ?? ''), $user['id']]);
$job = $st->fetch();
if (!$job) json_out(['error' => 'Job not found'], 404);
if (trim((string) $user['resume_text']) === '') json_out(['error' => 'Add your resume in Settings first.'], 400);

@set_time_limit(180);
session_write_close();
try {
    if ($type === 'fit') {
        $fit = fit_check($user, $job);
        db()->prepare('UPDATE jobs2 SET fit_check = ?, updated_at = ? WHERE id = ?')->execute([$fit, now(), $job['id']]);
        json_out(['fit' => $fit]);
    }
    if ($type === 'points') {
        $points = tailor_points($user, $job);
        db()->prepare('UPDATE jobs2 SET resume_points = ?, updated_at = ? WHERE id = ?')->execute([$points, now(), $job['id']]);
        json_out(['points' => $points]);
    }
    $d = draft_message($user, $job, $type);
} catch (CapReached $e) {
    json_out(['error' => $e->getMessage()], 402);
} catch (Throwable $e) {
    json_out(['error' => $e->getMessage()], 502);
}
if ($type === 'dm') {
    db()->prepare('UPDATE jobs2 SET dm_body = ?, company_note = ?, updated_at = ? WHERE id = ?')->execute([$d['body'], $d['company_note'], now(), $job['id']]);
} else {
    db()->prepare('UPDATE jobs2 SET draft_subject = ?, draft_body = ?, company_note = ?, updated_at = ? WHERE id = ?')
        ->execute([$d['subject'], $d['body'], $d['company_note'], now(), $job['id']]);
}
json_out($d);
