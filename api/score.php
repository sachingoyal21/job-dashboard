<?php
// "Score now" button on the dashboard: scores one batch per call.
declare(strict_types=1);
require_once __DIR__ . '/../lib/ai.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
if (empty(cfg()['anthropic_key'])) json_out(['error' => 'The AI key is not set on the server yet.'], 400);
@set_time_limit(120);
json_out(score_batch(8));
