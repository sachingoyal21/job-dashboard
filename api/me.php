<?php
// The signed-in user's settings. GET also serves the extension (token) its session plan.
declare(strict_types=1);
require_once __DIR__ . '/../lib/sources.php';
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, X-Api-Token');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit;
$user = require_user();
$pdo = db();

/** How many open jobs a re-check would grade, and roughly what it costs. The extension does not need it. */
function recheck_plan(array $u): ?array
{
    if (($_SERVER['HTTP_X_API_TOKEN'] ?? '') !== '') return null;
    $n = count(recheck_ids($u));
    $each = depth_cost($u['id']);
    // What "Save and re-read open jobs" would send back through the first pass, and roughly what one such read costs.
    $st = db()->prepare("SELECT COUNT(*) FROM jobs2 WHERE user_id = ? AND ai_done = 1 AND is_job = 1 AND status = 'new'");
    $st->execute([$u['id']]);
    $sc = db()->prepare("SELECT AVG(cost) FROM (SELECT cost FROM usage_log WHERE user_id = ? AND kind = 'score' ORDER BY at DESC LIMIT 40) t");
    $sc->execute([$u['id']]);
    $read = ((float) $sc->fetchColumn() ?: 0.03) / 5; // a first-pass call reads five posts
    return ['jobs' => $n, 'cost' => round($n * $each, 2), 'each' => round($each, 3), 'waiting' => depth_count($u['id']),
        'reread_jobs' => (int) $st->fetchColumn(), 'reread_each' => round($read, 4)];
}

function me_out(array $u): void
{
    $accepted = !empty($u['risk_accepted_at']);
    $watch = array_map(fn($w) => "{$w['type']}:{$w['slug']} {$w['name']}", array_filter((array) $u['prefs']['watchlist'], 'is_array'));
    json_out([
        'username' => $u['username'], 'name' => $u['name'], 'is_admin' => (int) $u['is_admin'],
        'resume_text' => (string) $u['resume_text'], 'profile' => (object) $u['profile'],
        'prefs' => array_merge($u['prefs'], ['watchlist' => array_values($watch)]),
        'risk_accepted' => $accepted, 'api_token' => $accepted ? $u['api_token'] : null,
        'month_cost' => round(month_cost($u['id']), 2), 'cap_usd' => $u['cap_usd'] === null ? null : (float) $u['cap_usd'],
        'ai_ready' => ai_ready(), 'resume_changed' => !empty($u['_resume_changed']), 'targets' => targets_summary($u),
        'onboarded' => !empty($u['onboarded_at']), 'ext_seen' => !empty($u['ext_seen_at']),
        'resumes' => array_map(fn($r) => ['id' => $r['id'], 'name' => $r['name'], 'text' => (string) $r['body'], 'version' => (int) $r['version'], 'is_main' => (int) $r['is_main']], resumes_of($u['id'])),
        'max_resumes' => MAX_RESUMES, 'recheck' => recheck_plan($u), 'resumes_changed' => (int) ($u['_resumes_changed'] ?? 0),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['runs'])) json_out(['runs' => runs_status($user)]);
    me_out($user);
}

$b = body();
$action = (string) ($b['action'] ?? 'save');
if ($action === 'accept_risk') {
    $pdo->prepare('UPDATE users SET risk_accepted_at = ? WHERE id = ?')->execute([now(), $user['id']]);
} elseif ($action === 'password') {
    if (strlen((string) ($b['password'] ?? '')) < 8) json_out(['error' => 'Use at least 8 characters.'], 400);
    $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash((string) $b['password'], PASSWORD_DEFAULT), $user['id']]);
} elseif ($action === 'stop_targets') {
    run_clear('tg', $user['id']);
    json_out(['ok' => true, 'runs' => runs_status($user)]);
} elseif ($action === 'recheck') {
    // Grades open jobs against the resumes as they are now. Pressed by the user, who has seen the count and the cost.
    if (!ai_ready()) json_out(['error' => 'The AI key is not set on the server yet.'], 400);
    if (over_cap($user)) json_out(['error' => 'Your monthly AI limit is used up. It resets on the 1st.'], 402);
    queue_depth($user['id'], recheck_ids($user));
} elseif ($action === 'save_targets') {
    save_targets($user, $b['targets'] ?? '');
    if (!empty($b['recheck'])) db()->prepare('UPDATE targets SET last_checked = NULL WHERE user_id = ?')->execute([$user['id']]);
} elseif (in_array($action, ['build_profile', 'find_jobs', 'extract_resume', 'retarget', 'suggest_watchlist', 'check_targets', 'reread_descriptions'], true)) {
    if (!ai_ready()) json_out(['error' => 'The AI key is not set on the server yet.'], 400);
    if ($action !== 'extract_resume' && trim((string) $user['resume_text']) === '') json_out(['error' => 'Add your resume and save it first.'], 400);
    @set_time_limit(300);
    session_write_close();
    try {
        if ($action === 'reread_descriptions') json_out(['ok' => true] + reread_descriptions($user, 2));
        if ($action === 'check_targets') {
            $uid = $user['id'];
            $run = run_get('tg', $uid, TARGETS_STALE);
            if ($run && !empty($run['busy']) && time() - (int) $run['busy'] < BATCH_BUSY) {
                json_out(['error' => 'A company check is already running.', 'busy' => true, 'runs' => runs_status($user)], 409);
            }
            if (!empty($b['start'])) {
                if ($run) json_out(['error' => 'A company check is already running.', 'busy' => false, 'runs' => runs_status($user)], 409);
                $n = db()->prepare('SELECT COUNT(*) FROM targets WHERE user_id = ?');
                $n->execute([$uid]);
                $total = (int) $n->fetchColumn();
                if (!$total) json_out(['error' => 'Add companies to your target list first.'], 400);
                $run = ['started' => time(), 'total' => $total, 'done' => 0, 'added' => 0, 'batches' => 0, 'secs' => 0];
            }
            if (!$run) json_out(['error' => 'The company check was stopped.', 'stopped' => true, 'runs' => runs_status($user)], 409);
            ignore_user_abort(true); // a refresh must not lose the batch that is in flight
            $run['busy'] = time();
            run_put('tg', $uid, $run);
            $t0 = time();
            try {
                $r = targets_jobs($user, 8);
            } catch (Throwable $e) {
                if ($cur = run_get('tg', $uid, TARGETS_STALE)) { $cur['busy'] = 0; run_put('tg', $uid, $cur); }
                throw $e;
            }
            $cur = run_get('tg', $uid, TARGETS_STALE);
            if (!$cur) json_out(['ok' => true, 'finished' => true, 'stopped' => true, 'done' => $run['done'] + count($r['checked']), 'added' => $run['added'] + $r['added'], 'runs' => runs_status($user)]);
            $cur['busy'] = 0;
            $cur['done'] = min($cur['total'], $cur['done'] + count($r['checked']));
            $cur['added'] += $r['added'];
            $cur['batches']++;
            $cur['secs'] += time() - $t0;
            $finished = $cur['done'] >= $cur['total'] || !count($r['checked']);
            if ($finished) run_clear('tg', $uid); else run_put('tg', $uid, $cur);
            json_out(['ok' => true, 'finished' => $finished, 'done' => $cur['done'], 'added' => $cur['added'], 'runs' => runs_status($user)]);
        }
        if ($action === 'extract_resume') {
            $bytes = base64_decode((string) ($b['data'] ?? ''), true);
            if ($bytes === false || $bytes === '' || strlen($bytes) > 6000000) json_out(['error' => 'The file is empty or larger than 6 MB.'], 400);
            json_out(['ok' => true, 'text' => cut(extract_resume($user, (string) ($b['filename'] ?? ''), $bytes), 20000)]);
        }
        if ($action === 'suggest_watchlist' || $action === 'retarget') {
            $prefs = $user['prefs'];
            $profile = $user['profile'];
            $out = ['ok' => true];
            if ($action === 'retarget') {
                // New resume: rebuild the summary and the LinkedIn searches from it.
                $built = build_profile($user);
                $profile['summary'] = $built['summary'];
                if ($built['searches']) $prefs['searches'] = $built['searches'];
                $out += ['summary' => $built['summary'], 'searches' => $prefs['searches']];
            }
            $found = suggest_watchlist($user);
            if ($found) $prefs['watchlist'] = array_map(fn($w) => ['type' => $w['type'], 'slug' => $w['slug'], 'name' => $w['name']], $action === 'retarget' ? $found
                : array_slice(array_values(array_column(array_merge($found, array_filter((array) $prefs['watchlist'], 'is_array')), null, 'slug')), 0, 25));
            db()->prepare('UPDATE users SET profile = ?, prefs = ? WHERE id = ?')
                ->execute([json_encode($profile, JSON_UNESCAPED_UNICODE), json_encode($prefs, JSON_UNESCAPED_UNICODE), $user['id']]);
            $out['companies'] = array_map(fn($w) => "{$w['name']} ({$w['open']} open in your locations)", $found);
            $out['watchlist'] = array_map(fn($w) => "{$w['type']}:{$w['slug']} {$w['name']}", $prefs['watchlist']);
            json_out($out);
        }
        if ($action === 'find_jobs') {
            $uid = $user['id'];
            $st = db()->prepare('SELECT v FROM meta WHERE k = ?');
            $st->execute(["dur:web:$uid"]);
            $est = max(60, min(400, (int) $st->fetchColumn() ?: 180));
            $t0 = time();
            if (!run_begin('web', $uid, ['started' => $t0, 'step' => 'web', 'estimate' => $est], WEB_STALE)) {
                json_out(['error' => 'A web search is already running.', 'busy' => true, 'runs' => runs_status($user)], 409);
            }
            ignore_user_abort(true); // keep going if the page is refreshed
            register_shutdown_function(function () use ($uid) { try { run_clear('web', $uid); } catch (Throwable $e) {} });
            $web = !empty($user['prefs']['web_search']) ? websearch_jobs($user) : 0;
            run_put('web', $uid, ['started' => $t0, 'step' => 'boards', 'estimate' => $est]);
            $careers = watchlist_jobs($user);
            $pdo2 = db();
            foreach (["dur:web:$uid" => (string) (time() - $t0), "last:web:$uid" => json_encode(['web' => $web, 'careers' => $careers, 'at' => time(), 'log' => $GLOBALS['web_log'] ?? null], JSON_UNESCAPED_UNICODE)] as $k => $v) {
                $pdo2->prepare('DELETE FROM meta WHERE k = ?')->execute([$k]);
                $pdo2->prepare('INSERT INTO meta (k, v) VALUES (?, ?)')->execute([$k, $v]);
            }
            run_clear('web', $uid);
            json_out(['ok' => true, 'web' => $web, 'careers' => $careers, 'log' => $GLOBALS['web_log'] ?? null, 'runs' => runs_status($user)]);
        }
        $built = build_profile($user);
        $profile = array_merge($user['profile'], ['summary' => $built['summary']]);
        $prefs = $user['prefs'];
        if (!$prefs['searches']) $prefs['searches'] = $built['searches'];
        db()->prepare('UPDATE users SET profile = ?, prefs = ? WHERE id = ?')
            ->execute([json_encode($profile, JSON_UNESCAPED_UNICODE), json_encode($prefs, JSON_UNESCAPED_UNICODE), $user['id']]);
        json_out(['ok' => true, 'summary' => $built['summary'], 'suggested_searches' => $built['searches'], 'years' => $built['years']]);
    } catch (CapReached $e) {
        json_out(['error' => $e->getMessage()], 402);
    } catch (Throwable $e) {
        json_out(['error' => $e->getMessage()], 502);
    }
} else {
    $prefs = $user['prefs'];
    $in = (array) ($b['prefs'] ?? []);
    if (array_key_exists('locations_preferred', $in)) $prefs['locations_preferred'] = str_list($in['locations_preferred'], 10, 60);
    if (array_key_exists('locations_ok', $in)) $prefs['locations_ok'] = str_list($in['locations_ok'], 15, 60);
    if (array_key_exists('searches', $in)) $prefs['searches'] = str_list($in['searches'], 6, 80);
    if (array_key_exists('naukri_searches', $in)) $prefs['naukri_searches'] = str_list($in['naukri_searches'], 12, 80);
    if (array_key_exists('naukri_experience', $in)) $prefs['naukri_experience'] = is_numeric($in['naukri_experience']) ? max(0, min(40, (int) $in['naukri_experience'])) : null;
    if (array_key_exists('watchlist', $in)) $prefs['watchlist'] = parse_watchlist($in['watchlist']);
    if (array_key_exists('roles', $in)) $prefs['roles'] = str_list($in['roles'], 6, 60);
    if (array_key_exists('roles_adjacent', $in)) $prefs['roles_adjacent'] = str_list($in['roles_adjacent'], 5, 60);
    foreach (['remote_ok', 'reject_six_day', 'web_search'] as $k) if (array_key_exists($k, $in)) $prefs[$k] = !empty($in[$k]);
    foreach (['exp_min' => [0, 50], 'exp_max' => [0, 50], 'min_match' => [0, 100], 'best_match' => [0, 100], 'max_age_days_web' => [0, 90], 'feed_minutes' => [0, 30], 'search_minutes' => [0, 30], 'max_age_days' => [0, 90], 'naukri_pages' => [1, 5]] as $k => [$lo, $hi]) {
        if (isset($in[$k]) && is_numeric($in[$k])) $prefs[$k] = max($lo, min($hi, (float) $in[$k]));
    }
    if (isset($in['country'])) $prefs['country'] = cut(trim((string) $in['country']), 60) ?: 'India';
    $profile = $user['profile'];
    foreach (['summary' => 1500, 'phone' => 40, 'email' => 120, 'linkedin' => 160] as $k => $max) {
        if (isset($b['profile'][$k]) && is_string($b['profile'][$k])) $profile[$k] = cut(trim($b['profile'][$k]), $max);
    }
    $name = isset($b['name']) && is_string($b['name']) && trim($b['name']) !== '' ? cut(trim($b['name']), 120) : $user['name'];
    $resumesChanged = 0;
    if (is_array($b['resumes'] ?? null)) {
        // Settings sends the whole list of resumes. The main one is also kept as the user's resume for the first pass, searches and profile.
        try {
            $r = save_resumes($user, $b['resumes']);
        } catch (RuntimeException $e) {
            json_out(['error' => $e->getMessage()], 400);
        }
        $resume = (string) user_by('id', $user['id'])['resume_text'];
        $resumeChanged = $r['main_changed'];
        $resumesChanged = $r['text_changed'] + $r['removed'];
    } else {
        $resume = isset($b['resume_text']) && is_string($b['resume_text']) ? cut($b['resume_text'], 20000) : (string) $user['resume_text'];
        $resumeChanged = squash_text($resume) !== squash_text($user['resume_text']);
        if ($resumeChanged) { sync_main_resume($user['id'], $resume); $resumesChanged = 1; }
    }
    $prefsChanged = json_encode($prefs) !== json_encode($user['prefs']);
    $pdo->prepare('UPDATE users SET name = ?, resume_text = ?, profile = ?, prefs = ? WHERE id = ?')
        ->execute([$name, $resume, json_encode($profile, JSON_UNESCAPED_UNICODE), json_encode($prefs, JSON_UNESCAPED_UNICODE), $user['id']]);
    // A changed main resume drops drafts that quote the old one. Re-reading and re-grading cost money, so they wait for a button.
    if ($resumeChanged) reset_for_new_resume($user['id']);
    $fresh = user_by('id', $user['id']);
    // New score bars apply to jobs already graded straight away, from their stored grades.
    if ($prefs['min_match'] != $user['prefs']['min_match'] || $prefs['best_match'] != $user['prefs']['best_match']) depth_refresh_user($fresh);
    if (!empty($b['rescore']) && ($resumeChanged || $prefsChanged)) {
        $pdo->prepare("UPDATE jobs2 SET ai_done = 0, ai_tries = 0 WHERE user_id = ? AND ai_done = 1 AND is_job = 1 AND status = 'new'")->execute([$user['id']]);
    }
    me_out($fresh + ['_resume_changed' => $resumeChanged, '_resumes_changed' => $resumesChanged]);
}
me_out(user_by('id', $user['id']));
