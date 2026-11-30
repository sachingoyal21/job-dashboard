<?php
// Fallback scorer, run by cron every 10 minutes: php /path/to/cron/score.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
require_once __DIR__ . '/../lib/ai.php';
if (!ai_ready()) exit("AI key not set\n");
$start = time();
$total = 0;
while (time() - $start < 240) {
    $r = score_pending(null, 15);
    $total += $r['scored'];
    if (!empty($r['error'])) { echo 'Error: ' . $r['error'] . "\n"; break; }
    if ($r['scored'] === 0) break;
}
echo "Scored $total posts, " . pending_count() . " waiting\n";
