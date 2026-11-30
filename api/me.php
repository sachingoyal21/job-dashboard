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
        'ai_ready' => ai_ready(),
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') me_out($user);

$b = body();
$action = (string) ($b['action'] ?? 'save');
if ($action === 'accept_risk') {
    $pdo->prepare('UPDATE users SET risk_accepted_at = ? WHERE id = ?')->execute([now(), $user['id']]);
} elseif ($action === 'password') {
    if (strlen((string) ($b['password'] ?? '')) < 8) json_out(['error' => 'Use at least 8 characters.'], 400);
    $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash((string) $b['password'], PASSWORD_DEFAULT), $user['id']]);
} elseif ($action === 'build_profile' || $action === 'find_jobs') {
    if (!ai_ready()) json_out(['error' => 'The AI key is not set on the server yet.'], 400);
    if (trim((string) $user['resume_text']) === '') json_out(['error' => 'Paste your resume and save it first.'], 400);
    @set_time_limit(240);
    session_write_close();
    try {
        if ($action === 'find_jobs') {
            $web = !empty($user['prefs']['web_search']) ? websearch_jobs($user) : 0;
            json_out(['ok' => true, 'web' => $web, 'careers' => watchlist_jobs($user)]);
        }
        $built = build_profile($user);
        $profile = array_merge($user['profile'], ['summary' => $built['summary']]);
        $prefs = $user['prefs'];
        if (!$prefs['searches']) $prefs['searches'] = $built['searches'];
        $pdo->prepare('UPDATE users SET profile = ?, prefs = ? WHERE id = ?')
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
    if (array_key_exists('watchlist', $in)) $prefs['watchlist'] = parse_watchlist($in['watchlist']);
    foreach (['remote_ok', 'reject_six_day', 'web_search'] as $k) if (array_key_exists($k, $in)) $prefs[$k] = !empty($in[$k]);
    foreach (['exp_min' => [0, 50], 'exp_max' => [0, 50], 'min_match' => [0, 100], 'feed_minutes' => [0, 30], 'search_minutes' => [0, 30]] as $k => [$lo, $hi]) {
        if (isset($in[$k]) && is_numeric($in[$k])) $prefs[$k] = max($lo, min($hi, (float) $in[$k]));
    }
    if (isset($in['country'])) $prefs['country'] = cut(trim((string) $in['country']), 60) ?: 'India';
    $profile = $user['profile'];
    foreach (['summary' => 1500, 'phone' => 40, 'email' => 120, 'linkedin' => 160] as $k => $max) {
        if (isset($b['profile'][$k]) && is_string($b['profile'][$k])) $profile[$k] = cut(trim($b['profile'][$k]), $max);
    }
    $resume = isset($b['resume_text']) && is_string($b['resume_text']) ? cut($b['resume_text'], 20000) : (string) $user['resume_text'];
    $name = isset($b['name']) && is_string($b['name']) && trim($b['name']) !== '' ? cut(trim($b['name']), 120) : $user['name'];
    $rescore = $resume !== (string) $user['resume_text'] || json_encode($prefs) !== json_encode($user['prefs']);
    $pdo->prepare('UPDATE users SET name = ?, resume_text = ?, profile = ?, prefs = ? WHERE id = ?')
        ->execute([$name, $resume, json_encode($profile, JSON_UNESCAPED_UNICODE), json_encode($prefs, JSON_UNESCAPED_UNICODE), $user['id']]);
    // Changed rules or resume: re-read open jobs the old rules did not hard-reject. Applied and skipped jobs are left alone.
    if (!empty($b['rescore']) && $rescore) {
        $pdo->prepare("UPDATE jobs2 SET ai_done = 0, ai_tries = 0 WHERE user_id = ? AND ai_done = 1 AND is_job = 1 AND status = 'new'")->execute([$user['id']]);
    }
}
me_out(user_by('id', $user['id']));
