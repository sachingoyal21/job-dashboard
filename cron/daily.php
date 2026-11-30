<?php
// Daily job search outside LinkedIn (AI web search + company watchlists) for every active user.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Forbidden'); }
require_once __DIR__ . '/../lib/sources.php';
if (!ai_ready()) exit("AI key not set\n");
@set_time_limit(900);
foreach (db()->query("SELECT id FROM users WHERE status = 'active'")->fetchAll() as $row) {
    $u = user_by('id', $row['id']);
    if (!$u || trim((string) $u['resume_text']) === '' || over_cap($u)) continue;
    try {
        $web = !empty($u['prefs']['web_search']) ? websearch_jobs($u) : 0;
        $careers = watchlist_jobs($u);
        // Target companies: two batches of eight a day, so a 250-company list is covered about every two weeks.
        $targets = 0;
        for ($i = 0; $i < 2 && !over_cap($u); $i++) $targets += targets_jobs($u, 8)['added'];
        echo "{$u['username']}: $web from web search, $careers from watchlist, $targets from target companies\n";
    } catch (Throwable $e) {
        echo "{$u['username']}: " . $e->getMessage() . "\n";
    }
}
for ($i = 0; $i < 10; $i++) {
    $r = score_pending(null, 15);
    if ($r['scored'] === 0 || !empty($r['error'])) break;
}
echo pending_count() . " waiting\n";
