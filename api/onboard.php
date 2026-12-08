<?php
// First-time setup. Reads the resume into details, saves each step as the person confirms it,
// and builds a starting list of target companies. Nothing here runs a job search.
declare(strict_types=1);
require_once __DIR__ . '/../lib/sources.php';
if (($_SERVER['HTTP_X_API_TOKEN'] ?? '') !== '') json_out(['error' => 'Sign in on the dashboard to use setup.'], 403);
$user = require_user();

const BUILD_STALE = 320; // one batch of the company list never takes this long

/** Where setup stands: the step reached, what the resume reading suggested, and what is already saved. */
function setup_state(array $u): array
{
    $setup = (array) ($u['profile']['setup'] ?? []);
    $p = $u['prefs'];
    $n = db()->prepare('SELECT COUNT(*) FROM targets WHERE user_id = ?');
    $n->execute([$u['id']]);
    $total = (int) $n->fetchColumn();
    $top = db()->prepare('SELECT name, info FROM targets WHERE user_id = ? ORDER BY priority DESC, name ASC LIMIT 12');
    $top->execute([$u['id']]);
    $next = array_key_exists('tb', $setup) ? $setup['tb'] : 0; // null once the list is finished
    $accepted = !empty($u['risk_accepted_at']);
    return [
        'done' => !empty($u['onboarded_at']), 'step' => max(1, min(6, (int) ($setup['step'] ?? 1))),
        'username' => $u['username'], 'name' => (string) $u['name'], 'resume_chars' => mb_strlen(trim((string) $u['resume_text'])),
        'profile' => ['summary' => (string) ($u['profile']['summary'] ?? ''), 'phone' => (string) ($u['profile']['phone'] ?? ''),
            'email' => (string) ($u['profile']['email'] ?? ''), 'linkedin' => (string) ($u['profile']['linkedin'] ?? '')],
        'read' => isset($setup['read']) && is_array($setup['read']) ? $setup['read'] : null,
        'prefs' => ['locations_preferred' => $p['locations_preferred'], 'locations_ok' => $p['locations_ok'], 'country' => $p['country'], 'remote_ok' => !empty($p['remote_ok']),
            'reject_six_day' => !empty($p['reject_six_day']), 'exp_min' => $p['exp_min'], 'exp_max' => $p['exp_max'], 'roles' => $p['roles'], 'roles_adjacent' => $p['roles_adjacent'],
            'searches' => $p['searches'], 'naukri_searches' => $p['naukri_searches'], 'naukri_experience' => $p['naukri_experience']],
        'rules_saved' => !empty($setup['rules']),
        'risk_accepted' => $accepted, 'api_token' => $accepted ? $u['api_token'] : null, 'ext_seen' => !empty($u['ext_seen_at']), 'ext' => (string) ($setup['ext'] ?? ''),
        'targets' => ['total' => $total, 'top' => $top->fetchAll(), 'finished' => $next === null, 'next' => $next, 'groups' => count(TARGET_GROUPS),
            'per_request' => TARGET_PER_REQUEST, 'goal' => TARGET_GOAL, 'error' => (string) ($setup['tb_error'] ?? ''),
            'busy' => (bool) run_get('tb', $u['id'], BUILD_STALE)],
        'ai_ready' => ai_ready(), 'month_cost' => round(month_cost($u['id']), 2), 'cap_usd' => $u['cap_usd'] === null ? null : (float) $u['cap_usd'],
    ];
}

/** Saves changes to the user's row. $setup is merged into the setup record kept inside the profile. */
function setup_save(array $u, array $fields = [], array $setup = []): array
{
    $profile = $fields['profile'] ?? $u['profile'];
    $profile['setup'] = array_merge((array) ($profile['setup'] ?? []), $setup);
    if (isset($setup['step'])) $profile['setup']['step'] = max((int) ($u['profile']['setup']['step'] ?? 1), (int) $setup['step']);
    $prefs = $fields['prefs'] ?? $u['prefs'];
    db()->prepare('UPDATE users SET name = ?, resume_text = ?, profile = ?, prefs = ? WHERE id = ?')->execute([
        $fields['name'] ?? $u['name'], $fields['resume_text'] ?? $u['resume_text'],
        json_encode($profile, JSON_UNESCAPED_UNICODE), json_encode($prefs, JSON_UNESCAPED_UNICODE), $u['id']]);
    return user_by('id', $u['id']);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') json_out(setup_state($user));

$b = body();
$action = (string) ($b['action'] ?? '');
$needsAi = in_array($action, ['resume', 'read', 'build'], true);
if ($needsAi && !ai_ready()) json_out(['error' => 'The AI key is not set on the server yet. Ask the person who invited you.'], 400);
if ($needsAi) { @set_time_limit(300); session_write_close(); }

try {
    if ($action === 'resume') {
        // Step 1: an uploaded file, or pasted text.
        if (isset($b['text']) && is_string($b['text'])) {
            $text = trim($b['text']);
        } else {
            $bytes = base64_decode((string) ($b['data'] ?? ''), true);
            if ($bytes === false || $bytes === '' || strlen($bytes) > 6000000) json_out(['error' => 'The file is empty or larger than 6 MB.'], 400);
            $text = extract_resume($user, (string) ($b['filename'] ?? ''), $bytes);
        }
        $text = cut($text, 20000);
        if (mb_strlen($text) < 200) json_out(['error' => 'That is too short to be a resume. Upload the full file or paste the full text.'], 400);
        $squash = fn($t) => preg_replace('/\s+/', ' ', trim((string) $t));
        $changed = $squash($text) !== $squash($user['resume_text']);
        $user = setup_save($user, ['resume_text' => $text], $changed ? ['read' => null] : []);
        sync_main_resume($user['id'], $text);
        if ($changed) reset_for_new_resume($user['id']);
        json_out(setup_state($user) + ['resume_changed' => $changed]);
    }

    if ($action === 'read') {
        // Step 2 opens: the AI reads the resume into details. They are suggestions until the person confirms them.
        if (trim((string) $user['resume_text']) === '') json_out(['error' => 'Add your resume first.'], 400);
        $read = read_profile($user);
        $years = $read['years'];
        if ($years !== null) {
            // People apply to jobs asking for a little less or a little more than they have.
            $read['exp_min'] = max(0, floor($years) - 3);
            $read['exp_max'] = ceil($years) + 1;
        }
        $user = setup_save($user, [], ['read' => $read, 'step' => 2]);
        json_out(setup_state($user));
    }

    if ($action === 'details') {
        // Step 2 confirmed.
        $name = cut(trim((string) ($b['name'] ?? '')), 120);
        if ($name === '') json_out(['error' => 'Add your name.'], 400);
        $roles = str_list($b['roles'] ?? [], 6, 60);
        if (!$roles) json_out(['error' => 'Add at least one role you are looking for.'], 400);
        $profile = $user['profile'];
        foreach (['summary' => 1500, 'phone' => 40, 'email' => 120, 'linkedin' => 160] as $k => $max) $profile[$k] = cut(trim((string) ($b[$k] ?? '')), $max);
        $prefs = $user['prefs'];
        $prefs['roles'] = $roles;
        $prefs['roles_adjacent'] = str_list($b['roles_adjacent'] ?? [], 5, 60);
        $read = (array) ($profile['setup']['read'] ?? []);
        if (is_numeric($b['years'] ?? null)) {
            $read['years'] = max(0, min(50, round((float) $b['years'], 1)));
            $read['exp_min'] = max(0, floor($read['years']) - 3);
            $read['exp_max'] = ceil($read['years']) + 1;
        }
        $user = setup_save($user, ['name' => $name, 'profile' => $profile, 'prefs' => $prefs], ['read' => $read, 'step' => 3]);
        json_out(setup_state($user));
    }

    if ($action === 'rules') {
        // Step 3 confirmed: where, how much experience, and the searches built from them.
        $prefs = $user['prefs'];
        $prefs['locations_preferred'] = str_list($b['locations_preferred'] ?? [], 10, 60);
        $prefs['locations_ok'] = array_values(array_udiff(str_list($b['locations_ok'] ?? [], 15, 60), $prefs['locations_preferred'], 'strcasecmp'));
        $prefs['country'] = cut(trim((string) ($b['country'] ?? '')), 60) ?: 'India';
        $prefs['remote_ok'] = !empty($b['remote_ok']);
        $prefs['reject_six_day'] = !empty($b['reject_six_day']);
        if (!$prefs['locations_preferred'] && !$prefs['remote_ok']) json_out(['error' => 'Add at least one city, or tick remote jobs.'], 400);
        $lo = is_numeric($b['exp_min'] ?? null) ? max(0, min(50, (float) $b['exp_min'])) : 0;
        $hi = is_numeric($b['exp_max'] ?? null) ? max(0, min(50, (float) $b['exp_max'])) : 40;
        if ($hi < $lo) json_out(['error' => 'The upper experience limit is below the lower one.'], 400);
        $prefs['exp_min'] = $lo;
        $prefs['exp_max'] = $hi;
        $prefs['searches'] = str_list($b['searches'] ?? [], 6, 80);
        $india = stripos($prefs['country'], 'india') !== false;
        $prefs['naukri_searches'] = $india ? str_list($b['naukri_searches'] ?? [], 12, 80) : [];
        $prefs['naukri_experience'] = is_numeric($b['naukri_experience'] ?? null) ? max(0, min(40, (int) $b['naukri_experience'])) : null;
        $user = setup_save($user, ['prefs' => $prefs], ['rules' => 1, 'step' => 4]);
        json_out(setup_state($user));
    }

    if ($action === 'ext') {
        // Step 4: installed, or skipped for now.
        $choice = ($b['choice'] ?? '') === 'installed' ? 'installed' : 'skipped';
        $user = setup_save($user, [], ['ext' => $choice, 'step' => 5]);
        json_out(setup_state($user));
    }

    if ($action === 'build') {
        // Step 5: one request builds the next part of the company list. The page keeps asking until it is finished.
        if (trim((string) $user['resume_text']) === '') json_out(['error' => 'Add your resume first.'], 400);
        $setup = (array) ($user['profile']['setup'] ?? []);
        if (!empty($b['restart'])) $setup['tb'] = 0;
        $from = array_key_exists('tb', $setup) ? $setup['tb'] : 0;
        if ($from === null) json_out(setup_state($user));
        $uid = $user['id'];
        if (!run_begin('tb', $uid, ['started' => time()], BUILD_STALE)) json_out(['error' => 'The company list is already being built.', 'busy' => true] + setup_state($user), 409);
        ignore_user_abort(true); // a refresh must not lose the batch in flight
        try {
            if ($from === 'watch') {
                // Last of all, look once for company career boards to watch, so the first web search has them.
                try {
                    $found = suggest_watchlist($user);
                    if ($found) {
                        $fresh = user_by('id', $uid);
                        $prefs = $fresh['prefs'];
                        $prefs['watchlist'] = array_map(fn($w) => ['type' => $w['type'], 'slug' => $w['slug'], 'name' => $w['name']], $found);
                        db()->prepare('UPDATE users SET prefs = ? WHERE id = ?')->execute([json_encode($prefs, JSON_UNESCAPED_UNICODE), $uid]);
                    }
                } catch (CapReached $e) {
                    throw $e;
                } catch (Throwable $e) { /* the list itself is done; career boards can be suggested later from Settings */ }
                $more = ['tb' => null, 'tb_error' => ''];
            } else {
                $r = build_targets($user, (int) $from);
                $more = ['tb' => $r['next'] ?? ($user['prefs']['watchlist'] ? null : 'watch'), 'tb_error' => ''];
            }
            $user = setup_save(user_by('id', $uid), [], $more);
        } catch (Throwable $e) {
            run_clear('tb', $uid);
            setup_save(user_by('id', $uid), [], ['tb_error' => cut($e->getMessage(), 200)]);
            throw $e;
        }
        run_clear('tb', $uid);
        json_out(setup_state($user));
    }

    if ($action === 'finish') {
        if (trim((string) $user['resume_text']) === '') json_out(['error' => 'Add your resume first.'], 400);
        if (empty($user['onboarded_at'])) db()->prepare('UPDATE users SET onboarded_at = ? WHERE id = ?')->execute([now(), $user['id']]);
        $user = setup_save(user_by('id', $user['id']), [], ['step' => 6]);
        json_out(setup_state($user));
    }

    json_out(['error' => 'Unknown action'], 400);
} catch (CapReached $e) {
    json_out(['error' => $e->getMessage()], 402);
} catch (Throwable $e) {
    json_out(['error' => $e->getMessage()], 502);
}
