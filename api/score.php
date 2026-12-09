<?php
// Scores this user's waiting posts. Called by the dashboard and by the extension right after it sends posts.
declare(strict_types=1);
require_once __DIR__ . '/../lib/ai.php';
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, X-Api-Token');
header('Access-Control-Allow-Methods: POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit;
$user = require_user();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
if (!ai_ready()) json_out(['error' => 'The AI key is not set on the server yet.'], 400);
if (!empty(body()['retry'])) {
    db()->prepare('UPDATE jobs2 SET ai_done = 0, ai_tries = 0 WHERE ai_done = -1 AND user_id = ?')->execute([$user['id']]);
}
if (over_cap($user)) json_out(['scored' => 0, 'graded' => 0, 'remaining' => pending_count($user['id']), 'depth_remaining' => depth_count($user['id']), 'error' => 'Your monthly AI limit is used up. It resets on the 1st.']);
@set_time_limit(240);
ignore_user_abort(true); // AI calls already under way are paid for: save their results even if the page is closed
session_write_close();
// First pass on new posts; once none are waiting, the depth check on the jobs that came through it.
$r = score_pending($user['id'], 15);
$d = ['graded' => 0, 'remaining' => depth_count($user['id']), 'error' => null];
if (!$r['scored'] && !$r['error'] && $d['remaining']) $d = depth_pending($user['id'], 6);
json_out(['scored' => $r['scored'], 'graded' => $d['graded'], 'remaining' => $r['remaining'], 'depth_remaining' => $d['remaining'], 'error' => $r['error'] ?: $d['error']]);
