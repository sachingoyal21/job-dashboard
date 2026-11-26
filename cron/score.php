<?php
// Run by a Hostinger cron job every 30 minutes: php /path/to/cron/score.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}
require_once __DIR__ . '/../lib/ai.php';
if (empty(cfg()['anthropic_key'])) exit("AI key not set\n");

$start = time();
$total = 0;
for ($i = 0; $i < 15 && time() - $start < 240; $i++) {
    $r = score_batch(8);
    $total += $r['scored'];
    if (!empty($r['error'])) {
        echo 'Error: ' . $r['error'] . "\n";
        break;
    }
    if ($r['remaining'] === 0 || $r['scored'] === 0) break;
}
echo "Scored $total posts, " . pending_count() . " waiting\n";
