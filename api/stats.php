<?php
// Numbers for the Insights page: what was collected, what fits, why jobs are rejected, what it costs.
declare(strict_types=1);
require_once __DIR__ . '/../lib/sources.php';
$user = require_user();
$pdo = db();
$prefs = $user['prefs'];

$st = $pdo->prepare('SELECT source, captured_at, posted_ago, ai_done, is_job, tag, status, reasons, gaps, company, role, apply_methods, match_score,
    location_class, work_mode, applied_at, updated_at FROM jobs2 WHERE user_id = ? AND dup_of IS NULL');
$st->execute([$user['id']]);
$rows = $st->fetchAll();

$fitTags = ['best_fit', 'close_fit', 'maybe_fit'];
$acted = ['to_apply', 'applied', 'followed_up', 'interview', 'offer', 'rejected'];
$sent = ['applied', 'followed_up', 'interview', 'offer', 'rejected'];
$funnel = ['collected' => 0, 'jobs' => 0, 'fit' => 0, 'applied' => 0, 'interview' => 0, 'offer' => 0];
$bySource = [];
$days = [];
for ($i = 13; $i >= 0; $i--) $days[gmdate('Y-m-d', time() + 19800 - $i * 86400)] = ['collected' => 0, 'fit' => 0]; // dates in India time
$reject = ['Not a job opening' => 0, 'Location outside your list' => 0, 'Asks for more experience' => 0, 'Asks for less experience' => 0,
    '6-day work week' => 0, 'Match below your bar' => 0, 'Different kind of role' => 0, 'Opening already closed' => 0, 'Other' => 0];
$open = ['best_fit' => 0, 'close_fit' => 0, 'maybe_fit' => 0];
$apply = ['email' => 0, 'link' => 0, 'dm' => 0, 'unclear' => 0];
$companies = [];
$gapWords = [];
$expiring = 0;
$hiddenOld = 0;
$status = [];
$followUp = 0;
$scores = [];
$stop = array_flip(explode(' ', 'the a an of in on for to and or with no not is are as at by from experience years year specific stated required requirement requirements role roles level lacks lack limited direct prior background candidate job work working more than less given unclear listed only may be shown product domain seniority responsibilities ownership post management range stated details detail visible employer named application method evidence evidenced clear explicit junior senior partly few gives asked asks holds degree unknown large heavy deep depth hands-on scale team teams based role-specific exposure knowledge skills skill none any some has have its this that who what per over under into out also but such via like new one two beyond below above within around tech services client clients'));

foreach ($rows as $r) {
    $src = $r['source'] ?: 'feed';
    $bySource[$src] ??= ['collected' => 0, 'jobs' => 0, 'fit' => 0, 'applied' => 0];
    $bySource[$src]['collected']++;
    $funnel['collected']++;
    $day = gmdate('Y-m-d', (strtotime($r['captured_at'] . ' UTC') ?: time()) + 19800);
    if (isset($days[$day])) $days[$day]['collected']++;
    if ((int) $r['ai_done'] !== 1) continue;
    $reasons = implode(' ', arr($r['reasons']));
    if (!(int) $r['is_job']) { $reject['Not a job opening']++; continue; }
    $funnel['jobs']++;
    $bySource[$src]['jobs']++;
    $isFit = in_array($r['tag'], $fitTags, true);
    if (!$isFit) {
        if (str_contains($reasons, '✗ location') || str_contains($reasons, '✗ remote')) $reject['Location outside your list']++;
        elseif (str_contains($reasons, 'above your')) $reject['Asks for more experience']++;
        elseif (str_contains($reasons, 'below your') && str_contains($reasons, 'minimum')) $reject['Asks for less experience']++;
        elseif (str_contains($reasons, '6-day')) $reject['6-day work week']++;
        elseif (str_contains($reasons, '✗ different kind of role')) $reject['Different kind of role']++;
        elseif (str_contains($reasons, '✗ match')) $reject['Match below your bar']++;
        elseif (str_contains($reasons, 'looks closed')) $reject['Opening already closed']++;
        else $reject['Other']++;
    }
    $wasSent = in_array($r['status'], $sent, true);
    if ($isFit || $wasSent) {
        $funnel['fit']++;
        $bySource[$src]['fit']++;
        if (isset($days[$day])) $days[$day]['fit']++;
        if ($r['match_score'] !== null) $scores[] = (int) $r['match_score'];
    }
    if ($wasSent) {
        $funnel['applied']++;
        $bySource[$src]['applied']++;
        if (in_array($r['status'], ['interview', 'offer'], true)) $funnel['interview']++;
        if ($r['status'] === 'offer') $funnel['offer']++;
        $when = strtotime((string) ($r['applied_at'] ?: $r['updated_at']) . ' UTC');
        if ($r['status'] === 'applied' && $when && time() - $when > 7 * 86400) $followUp++;
    }
    if ($r['status'] !== 'new') $status[$r['status']] = ($status[$r['status']] ?? 0) + 1;
    if (!$isFit) continue;
    $old = $r['status'] === 'new' && too_old($r['posted_ago'], $r['captured_at'], $prefs, $r['source']);
    if ($old) { $hiddenOld++; continue; }
    if (!in_array($r['status'], ['new', 'to_apply'], true)) continue;
    // Still open and visible: the working list.
    $open[$r['tag']]++;
    $m = arr($r['apply_methods']);
    $apply[in_array('email', $m, true) ? 'email' : (in_array('link', $m, true) ? 'link' : (in_array('dm', $m, true) ? 'dm' : 'unclear'))]++;
    if (trim((string) $r['company']) !== '') $companies[trim($r['company'])] = ($companies[trim($r['company'])] ?? 0) + 1;
    $maxAge = max_age_for($prefs, $r['source']);
    if ($maxAge > 0 && $r['status'] === 'new' && time() - published_ts($r['posted_ago'], $r['captured_at']) > ($maxAge - 1) * 86400) $expiring++;
    foreach (arr($r['gaps']) as $g) {
        $seen = [];
        foreach (preg_split('~[^a-z0-9+#/.]+~', strtolower((string) $g)) as $w) {
            $w = trim($w, '.');
            if (strlen($w) < 3 || isset($stop[$w]) || isset($seen[$w]) || is_numeric($w)) continue;
            $seen[$w] = 1;
            $gapWords[$w] = ($gapWords[$w] ?? 0) + 1;
        }
    }
}

arsort($companies);
arsort($gapWords);
$gapWords = array_filter($gapWords, fn($n) => $n >= 2);

$u = $pdo->prepare('SELECT kind, COUNT(*) AS calls, COALESCE(SUM(cost), 0) AS cost FROM usage_log WHERE user_id = ? AND at >= ? GROUP BY kind ORDER BY cost DESC');
$u->execute([$user['id'], gmdate('Y-m-01 00:00:00')]);
$usage = array_map(fn($k) => ['kind' => $k['kind'], 'calls' => (int) $k['calls'], 'cost' => round((float) $k['cost'], 2)], $u->fetchAll());
$month = round(array_sum(array_column($usage, 'cost')), 2);

$t = targets_summary($user);
$chance = ['safe' => 0, 'match' => 0, 'reach' => 0];
$hires = 0;
foreach ($t['rows'] as $row) {
    if (isset($chance[$row['chance'] ?? ''])) $chance[$row['chance']]++;
    if (($row['hires_here'] ?? '') === 'yes') $hires++;
}

sort($scores);
json_out([
    'funnel' => $funnel, 'by_source' => $bySource, 'days' => $days, 'reject' => array_filter($reject), 'open' => $open, 'apply' => $apply,
    'companies' => array_slice($companies, 0, 8, true), 'gaps' => array_slice($gapWords, 0, 12, true),
    'expiring' => $expiring, 'hidden_old' => $hiddenOld, 'max_age_days' => (float) ($prefs['max_age_days'] ?? 5), 'max_age_days_web' => max_age_for($prefs, 'web'), 'last_web' => runs_status($user)['last_web'], 'status' => $status, 'follow_up' => $followUp,
    'median_score' => $scores ? $scores[intdiv(count($scores), 2)] : null,
    'usage' => $usage, 'month_cost' => $month, 'cap_usd' => $user['cap_usd'] === null ? null : (float) $user['cap_usd'],
    'cost_per_fit' => $funnel['fit'] ? round($month / $funnel['fit'], 2) : null,
    'targets' => ['total' => $t['total'], 'checked' => $t['checked'], 'with_jobs' => $t['with_jobs'], 'hires' => $hires, 'chance' => $chance],
]);
