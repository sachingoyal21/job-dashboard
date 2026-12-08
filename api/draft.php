<?php
// Writes an email or DM draft or tailored resume points for one job, or runs its depth check now.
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
        // The depth check for this one job, now: every requirement graded against every resume.
        if (empty($job['is_job']) || (int) $job['ai_done'] !== 1) json_out(['error' => 'This post has not been read as a job yet.'], 400);
        if (over_cap($user)) throw new CapReached('Your monthly AI limit is used up. It resets on the 1st.');
        // With every resume already graded as it is now, "check again" means a fresh look: the requirements are listed anew.
        $all = resumes_of($user['id']);
        $rows = depth_rows($job['id'], $all);
        $current = array_filter($all, fn($r) => isset($rows[$r['id']]) && (int) $rows[$r['id']]['resume_version'] === (int) $r['version']);
        $fresh = (int) ($job['depth_state'] ?? 0) === 1 && count($current) === count($all);
        db()->prepare('UPDATE jobs2 SET depth_state = 0, depth_tries = 0' . ($fresh ? ', depth_reqs = NULL' : '') . ' WHERE id = ?')->execute([$job['id']]);
        $r = depth_pending($user['id'], 1, $job['id']);
        $st->execute([$job['id'], $user['id']]);
        $job = $st->fetch();
        $view = depth_view($job, resumes_of($user['id']));
        if (!$view) json_out(['error' => $r['error'] ?: ((int) $job['depth_state'] === 3 ? 'The post states nothing that can be graded.' : 'The AI reply could not be read. Try again.')], 502);
        json_out(['depth' => $view, 'job' => ['tag' => $job['tag'], 'reasons' => arr($job['reasons']), 'depth_state' => (int) $job['depth_state'],
            'depth_score' => $job['depth_score'] === null ? null : (int) $job['depth_score'], 'kw_score' => $job['kw_score'] === null ? null : (int) $job['kw_score'],
            'depth_scores' => (object) ((array) json_decode((string) $job['depth_scores'], true)), 'apply_resume' => $job['apply_resume']]]);
    }
    // Drafts and tailored points speak from the resume this job is best answered with.
    $user = with_resume($user, $job['apply_resume'] ?? null);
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
