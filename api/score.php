<?php
// "Score now" button on the dashboard: scores one batch per call.
declare(strict_types=1);
require_once __DIR__ . '/../lib/ai.php';
// Allowed for a logged-in dashboard user, or a caller holding the extension token.
$token = (string) ($_SERVER['HTTP_X_API_TOKEN'] ?? '');
$expected = (string) (cfg()['api_token'] ?? '');
if ($token === '' || $expected === '' || !hash_equals($expected, $token)) require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
if (!empty(body()['retry'])) db()->exec('UPDATE jobs SET ai_done = 0, ai_tries = 0 WHERE ai_done = -1');
if (empty(cfg()['anthropic_key'])) json_out(['error' => 'The AI key is not set on the server yet.'], 400);
@set_time_limit(120);
json_out(score_batch(8));
