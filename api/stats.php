<?php
// Numbers for the Insights page: what was collected, what fits, why jobs are rejected, what it costs.
declare(strict_types=1);
require_once __DIR__ . '/../lib/sources.php';
$user = require_user();
$pdo = db();
$prefs = $user['prefs'];

$st = $pdo->prepare('SELECT source, captured_at, posted_ago, ai_done, is_job, tag, status, reasons, gaps, company, role, apply_methods, match_score,
    location_class, work_mode, applied_at, updated_at, depth_score FROM jobs2 WHERE user_id = ? AND dup_of IS NULL');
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
    '6-day work week' => 0, 'Score below your bar' => 0, 'Different kind of role' => 0, 'Opening already closed' => 0, 'Other' => 0];
$open = ['best_fit' => 0, 'close_fit' => 0, 'maybe_fit' => 0];
$apply = ['email' => 0, 'link' => 0, 'dm' => 0, 'unclear' => 0];
$companies = [];
$expiring = 0;
$hiddenOld = 0;
$status = [];
$followUp = 0;
$scores = [];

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
        elseif (str_contains($reasons, '✗ different kind of role') || str_contains($reasons, '✗ title')) $reject['Different kind of role']++;
        elseif (str_contains($reasons, '✗ match') || str_contains($reasons, '✗ depth')) $reject['Score below your bar']++;
        elseif (str_contains($reasons, 'looks closed')) $reject['Opening already closed']++;
        else $reject['Other']++;
    }
    $wasSent = in_array($r['status'], $sent, true);
    if ($isFit || $wasSent) {
        $funnel['fit']++;
        $bySource[$src]['fit']++;
        if (isset($days[$day])) $days[$day]['fit']++;
        if (($r['depth_score'] ?? $r['match_score']) !== null) $scores[] = (int) ($r['depth_score'] ?? $r['match_score']);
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
}

arsort($companies);

// ---------- Depth: what each resume shows, names only, or lacks, counted over every graded job ----------
$resumes = resumes_of($user['id']);
$dj = $pdo->prepare('SELECT id, depth_reqs, depth_scores, apply_resume, applied_resume, status FROM jobs2 WHERE user_id = ? AND dup_of IS NULL AND (depth_state = 1 OR applied_resume IS NOT NULL OR status IN (\'applied\', \'followed_up\', \'interview\', \'offer\', \'rejected\'))');
$dj->execute([$user['id']]);
$graded = [];
$appliedBy = [];
$either = 0;
foreach ($dj->fetchAll() as $j) {
    if (in_array($j['status'], $sent, true)) {
        $k = $j['applied_resume'] ?: '';
        $appliedBy[$k] ??= ['sent' => 0, 'interview' => 0, 'offer' => 0, 'rejected' => 0, 'waiting' => 0];
        $appliedBy[$k]['sent']++;
        $appliedBy[$k][['interview' => 'interview', 'offer' => 'offer', 'rejected' => 'rejected'][$j['status']] ?? 'waiting']++;
    }
    $reqs = json_decode((string) $j['depth_reqs'], true)['reqs'] ?? null;
    if (!is_array($reqs) || !$reqs || $j['apply_resume'] === null) continue;
    $graded[$j['id']] = ['reqs' => $reqs, 'best' => $j['apply_resume']];
    $ds = array_column((array) json_decode((string) $j['depth_scores'], true), 'd');
    rsort($ds);
    if (count($ds) > 1 && $ds[0] - $ds[1] <= 5) $either++;
}
$dr = $pdo->prepare('SELECT job_id, resume_id, resume_version, depth_score, kw_score, grades FROM depth_grades WHERE user_id = ? ORDER BY resume_version DESC');
$dr->execute([$user['id']]);
$byResume = [];   // resume id => job id => rows, newest version first
foreach ($dr->fetchAll() as $row) if (isset($graded[$row['job_id']])) $byResume[$row['resume_id']][$row['job_id']][] = $row;
$rank = ['S' => 0, 'N' => 1, 'X' => 2];
$depthOut = [];
foreach ($resumes as $res) {
    $jobsOf = $byResume[$res['id']] ?? [];
    $sumD = 0; $sumK = 0; $nK = 0; $bestFor = 0;
    $cats = ['N' => [], 'X' => []];
    $versions = [];
    foreach ($jobsOf as $jobId => $rows) {
        $now = $rows[0];
        $sumD += (int) $now['depth_score'];
        if ($now['kw_score'] !== null) { $sumK += (int) $now['kw_score']; $nK++; }
        if ($graded[$jobId]['best'] === $res['id']) $bestFor++;
        foreach ($rows as $row) $versions[(int) $row['resume_version']][$jobId] = (int) $row['depth_score'];
        // Each category counts once per job, at its worst grade there.
        $worst = [];
        foreach ((array) json_decode((string) $now['grades'], true) as $i => $g) {
            $q = $graded[$jobId]['reqs'][$i] ?? null;
            $letter = $g[0] ?? '';
            if (!$q || !isset($rank[$letter])) continue;
            $c = $q['cat'];
            if (!isset($worst[$c]) || $rank[$letter] > $rank[$worst[$c][0]]) $worst[$c] = [$letter, !empty($q['must']), $q['type'] ?? 'other'];
            elseif ($letter === $worst[$c][0] && !empty($q['must'])) $worst[$c][1] = true;
        }
        foreach ($worst as $c => [$letter, $must, $type]) {
            if ($letter === 'S') continue;
            $cats[$letter][$c] ??= ['cat' => $c, 'type' => $type, 'jobs' => 0, 'must' => 0];
            $cats[$letter][$c]['jobs']++;
            if ($must) $cats[$letter][$c]['must']++;
        }
    }
    foreach ($cats as &$list) {
        usort($list, fn($a, $b) => [$b['must'], $b['jobs']] <=> [$a['must'], $a['jobs']]);
        $list = array_slice($list, 0, 10);
    }
    unset($list);
    // Before and after: the same jobs graded with the last two versions of this resume.
    krsort($versions);
    $change = null;
    $vs = array_keys($versions);
    if (count($vs) > 1) {
        $both = array_intersect_key($versions[$vs[0]], $versions[$vs[1]]);
        if (count($both) >= 3) $change = ['from' => $vs[1], 'to' => $vs[0], 'jobs' => count($both),
            'before' => (int) round(array_sum(array_intersect_key($versions[$vs[1]], $both)) / count($both)), 'after' => (int) round(array_sum($both) / count($both))];
    }
    $n = count($jobsOf);
    $depthOut[] = ['id' => $res['id'], 'name' => $res['name'], 'version' => (int) $res['version'], 'is_main' => (int) $res['is_main'], 'jobs' => $n, 'best_for' => $bestFor,
        'avg_depth' => $n ? (int) round($sumD / $n) : null, 'avg_kw' => $nK ? (int) round($sumK / $nK) : null,
        'named' => $cats['N'], 'nothing' => $cats['X'], 'change' => $change, 'applied' => $appliedBy[$res['id']] ?? null];
}
$appliedOther = ['sent' => 0, 'interview' => 0, 'offer' => 0, 'rejected' => 0, 'waiting' => 0];
foreach ($appliedBy as $rid => $a) {
    if ($rid !== '' && in_array($rid, array_column($resumes, 'id'), true)) continue;
    foreach ($a as $k => $v) $appliedOther[$k] += $v;
}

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
    'companies' => array_slice($companies, 0, 8, true),
    'depth' => ['resumes' => $depthOut, 'graded' => count($graded), 'either' => $either, 'waiting' => depth_count($user['id']), 'applied_other' => $appliedOther, 'recheck' => count(recheck_ids($user))],
    'expiring' => $expiring, 'hidden_old' => $hiddenOld, 'max_age_days' => (float) ($prefs['max_age_days'] ?? 5), 'max_age_days_web' => max_age_for($prefs, 'web'), 'last_web' => runs_status($user)['last_web'], 'status' => $status, 'follow_up' => $followUp,
    'median_score' => $scores ? $scores[intdiv(count($scores), 2)] : null,
    'usage' => $usage, 'month_cost' => $month, 'cap_usd' => $user['cap_usd'] === null ? null : (float) $user['cap_usd'],
    'cost_per_fit' => $funnel['fit'] ? round($month / $funnel['fit'], 2) : null,
    'targets' => ['total' => $t['total'], 'checked' => $t['checked'], 'with_jobs' => $t['with_jobs'], 'hires' => $hires, 'chance' => $chance],
]);
