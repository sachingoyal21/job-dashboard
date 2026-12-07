<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/rules.php';

const PRICES = ['claude-sonnet-5-5' => [2.0, 10.0], 'claude-haiku-5-5' => [0.1, 0.5], 'claude-opus-5-5' => [4.0, 20.0], 'claude-fable-5-2' => [8.0, 40.0]];
const SEARCH_PRICE = 0.01; // USD per web search

class CapReached extends RuntimeException {}

function ai_model(): string
{
    return (string) (cfg()['model'] ?? 'claude-sonnet-5-5');
}

/** Search-heavy and copy-out tasks run on the light model; judgement and writing stay on the main model. */
function model_for(string $kind): string
{
    // The "Search the web" button runs on the strongest model: choosing searches and judging what is worth reporting decides what it finds.
    if ($kind === 'jobsearch') return (string) (cfg()['model_search'] ?? 'claude-fable-5-2');
    return in_array($kind, ['websearch', 'lookup', 'extract', 'watchlist'], true) ? (string) (cfg()['model_light'] ?? 'claude-haiku-5-5') : ai_model();
}

function ai_ready(): bool
{
    return !empty(cfg()['anthropic_key']);
}

function month_cost(string $userId): float
{
    $st = db()->prepare('SELECT COALESCE(SUM(cost), 0) FROM usage_log WHERE user_id = ? AND at >= ?');
    $st->execute([$userId, gmdate('Y-m-01 00:00:00')]);
    return (float) $st->fetchColumn();
}

function over_cap(array $user): bool
{
    return $user['cap_usd'] !== null && month_cost($user['id']) >= (float) $user['cap_usd'];
}

function log_usage(string $userId, string $kind, array $data): void
{
    $u = $data['usage'] ?? [];
    $in = (int) ($u['input_tokens'] ?? 0) + (int) ($u['cache_creation_input_tokens'] ?? 0) + (int) ($u['cache_read_input_tokens'] ?? 0);
    $out = (int) ($u['output_tokens'] ?? 0);
    $searches = (int) ($u['server_tool_use']['web_search_requests'] ?? 0);
    $model = (string) ($data['model'] ?? ai_model());
    $price = PRICES[ai_model()] ?? [2.0, 10.0];
    foreach (PRICES as $name => $p) if (strpos($model, $name) === 0) $price = $p;
    $cost = $in / 1e6 * $price[0] + $out / 1e6 * $price[1] + $searches * SEARCH_PRICE;
    db()->prepare('INSERT INTO usage_log (id, user_id, at, kind, model, tokens_in, tokens_out, searches, cost) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([uid(), $userId, now(), $kind, cut($model, 60), $in, $out, $searches, $cost]);
}

function ai_handle(array $payload, int $timeout = 150)
{
    $c = cfg();
    $ch = curl_init($c['ai_endpoint'] ?? 'https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => ['content-type: application/json', 'x-api-key: ' . ($c['anthropic_key'] ?? ''), 'anthropic-version: 2023-06-01'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
    ]);
    return $ch;
}

function ai_payload(string $system, $messages, int $maxTokens, ?array $tools = null, ?string $model = null): array
{
    $p = ['model' => $model ?: ai_model(), 'max_tokens' => $maxTokens, 'system' => $system,
        'messages' => is_string($messages) ? [['role' => 'user', 'content' => $messages]] : $messages];
    if ($tools) $p['tools'] = $tools;
    return $p;
}

/** Decodes one API reply. Returns [data, error]. */
function ai_decode($raw, int $code, string $curlErr): array
{
    if ($raw === false || $raw === null || $raw === '') return [null, 'AI request failed: ' . ($curlErr ?: 'no reply')];
    $data = json_decode((string) $raw, true);
    if ($code !== 200 || !is_array($data)) return [null, 'AI error ' . $code . ': ' . ($data['error']['message'] ?? cut((string) $raw, 200))];
    return [$data, null];
}

function ai_text(array $data): string
{
    $text = '';
    foreach ($data['content'] ?? [] as $b) if (($b['type'] ?? '') === 'text') $text .= $b['text'];
    return $text;
}

/** One AI call for one user. Checks the monthly cap first and records the cost. */
/**
 * Several AI calls for one user at the same time, each with its own question. Returns the reply texts in the same order
 * ('' for a call that failed). $model overrides the model for the task. Throws only when every call failed.
 */
function claude_many(array $user, string $kind, string $system, array $asks, int $maxTokens, ?array $tools = null, ?string $model = null, int $timeout = 200): array
{
    if (over_cap($user)) throw new CapReached('Your monthly AI limit is used up. It resets on the 1st.');
    $model = $model ?: model_for($kind);
    $convs = [];
    foreach ($asks as $i => $ask) $convs[$i] = ['messages' => [['role' => 'user', 'content' => $ask]], 'text' => '', 'open' => true, 'err' => null];
    for ($round = 0; $round < 4; $round++) {
        $mh = curl_multi_init();
        $handles = [];
        foreach ($convs as $i => $c) {
            if (!$c['open']) continue;
            $handles[$i] = ai_handle(ai_payload($system, $c['messages'], $maxTokens, $tools, $model), $timeout);
            curl_multi_add_handle($mh, $handles[$i]);
        }
        if (!$handles) { curl_multi_close($mh); break; }
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) curl_multi_select($mh, 1.0);
        } while ($running && $status === CURLM_OK);
        foreach ($handles as $i => $ch) {
            [$data, $err] = ai_decode(curl_multi_getcontent($ch), (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), curl_error($ch));
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $convs[$i]['open'] = false;
            if ($err) {
                $convs[$i]['err'] = $err;
                @file_put_contents(cfg()['_dir'] . '/last-ai-error.txt', now() . " [$kind] $err\n");
                continue;
            }
            log_usage($user['id'], $kind, $data);
            $convs[$i]['text'] .= ai_text($data);
            // A long web-search turn can pause; send it back to continue.
            if (($data['stop_reason'] ?? '') === 'pause_turn') {
                $convs[$i]['messages'][] = ['role' => 'assistant', 'content' => $data['content']];
                $convs[$i]['open'] = true;
            }
        }
        curl_multi_close($mh);
    }
    $errs = array_values(array_filter(array_column($convs, 'err')));
    if ($errs && count($errs) === count($convs)) throw new RuntimeException($errs[0]);
    return array_map(fn($c) => $c['text'], $convs);
}

function claude(array $user, string $kind, string $system, $userMsg, int $maxTokens = 2000, ?array $tools = null): string
{
    if (over_cap($user)) throw new CapReached('Your monthly AI limit is used up. It resets on the 1st.');
    $messages = [['role' => 'user', 'content' => $userMsg]];
    $text = '';
    for ($i = 0; $i < 4; $i++) {
        $ch = ai_handle(ai_payload($system, $messages, $maxTokens, $tools, model_for($kind)));
        $raw = curl_exec($ch);
        [$data, $err] = ai_decode($raw, (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), curl_error($ch));
        curl_close($ch);
        if ($err) {
            @file_put_contents(cfg()['_dir'] . '/last-ai-error.txt', now() . " [$kind] $err\n");
            throw new RuntimeException($err);
        }
        log_usage($user['id'], $kind, $data);
        $text .= ai_text($data);
        // A long web-search turn can pause; send it back to continue.
        if (($data['stop_reason'] ?? '') !== 'pause_turn') break;
        $messages[] = ['role' => 'assistant', 'content' => $data['content']];
    }
    if (trim($text) === '') {
        $types = implode(',', array_map(fn($b) => $b['type'] ?? '?', $data['content'] ?? []));
        @file_put_contents(cfg()['_dir'] . '/last-ai-error.txt', now() . " [$kind] empty reply; stop_reason=" . ($data['stop_reason'] ?? '?') . "; blocks=$types; out_tokens=" . ($data['usage']['output_tokens'] ?? '?') . "\n");
    }
    return $text;
}

function tag_of(string $text, string $tag): string
{
    return preg_match('~<' . $tag . '>(.*?)</' . $tag . '>~s', $text, $m) ? trim($m[1]) : '';
}

function extract_json(string $text, string $open, string $close)
{
    $a = strpos($text, $open);
    $b = strrpos($text, $close);
    if ($a === false || $b === false || $b <= $a) return null;
    return json_decode(substr($text, $a, $b - $a + 1), true);
}

function candidate_block(array $user): string
{
    $p = $user['profile'];
    return "CANDIDATE RESUME\n" . cut($user['resume_text'] ?: ($p['summary'] ?? ''), 9000);
}

/** The job titles the user said they want, for the AI's instructions. Empty when they have not said, and the AI works from the resume alone. */
function roles_block(array $user): string
{
    $own = implode(', ', array_filter((array) ($user['prefs']['roles'] ?? []), 'is_string'));
    $adj = implode(', ', array_filter((array) ($user['prefs']['roles_adjacent'] ?? []), 'is_string'));
    if ($own === '' && $adj === '') return '';
    return "ROLES THE CANDIDATE IS LOOKING FOR\n" . ($own !== '' ? "Main roles: $own\n" : '') . ($adj !== '' ? "Also open to: $adj\n" : '');
}

/** A new resume changes everything built from the old one: open jobs are re-read and drafts that quote the old resume are dropped. */
function reset_for_new_resume(string $userId): void
{
    $pdo = db();
    $pdo->prepare("UPDATE jobs2 SET draft_subject = NULL, draft_body = NULL, dm_body = NULL, resume_points = NULL, company_note = NULL
        WHERE user_id = ? AND status IN ('new', 'to_apply')")->execute([$userId]);
    $pdo->prepare("UPDATE jobs2 SET ai_done = 0, ai_tries = 0 WHERE user_id = ? AND ai_done = 1 AND is_job = 1 AND status IN ('new', 'to_apply') AND captured_at >= ?")
        ->execute([$userId, gmdate('Y-m-d H:i:s', time() - 45 * 86400)]);
}

// ---------- Scoring ----------
function pending_count(?string $userId = null): int
{
    if ($userId === null) return (int) db()->query('SELECT COUNT(*) FROM jobs2 WHERE ai_done IN (0, 2)')->fetchColumn();
    $st = db()->prepare('SELECT COUNT(*) FROM jobs2 WHERE user_id = ? AND ai_done IN (0, 2)');
    $st->execute([$userId]);
    return (int) $st->fetchColumn();
}

function score_system(array $user): string
{
    $p = $user['prefs'];
    $pref = implode(', ', $p['locations_preferred']) ?: 'none given';
    $ok = implode(', ', $p['locations_ok']) ?: 'none given';
    $roles = roles_block($user);
    return "You screen job posts for one job seeker and judge how well each job fits what this person can actually do. "
        . "Read every post completely. Report only what the post says; use null or \"unknown\" when it does not say.\n\n"
        . candidate_block($user) . "\n\n"
        . "LOCATIONS\nPreferred: $pref\nAlso acceptable: $ok\nCandidate's country: {$p['country']}\n\n"
        . ($roles !== '' ? $roles . "\n" : '')
        . "Return ONLY a JSON array with one object per post. Every object must contain ALL of these keys, in this order: "
        . "n, is_job, role, company, exp_min, exp_max, location_text, location_class, work_mode, working_days, apply_methods, apply_email, apply_link, "
        . "jd_detail, role_fit, match_score, strengths, gaps, summary.\n\nWhat each key means:\n"
        . "n (the post number), is_job (true only if the post advertises an open position someone can apply to; false for job seekers, "
        . "new-job announcements, advice, lists of companies, course ads),\n"
        . "role (job title; if several roles are listed pick the one this candidate fits best), company (string or null),\n"
        . "exp_min, exp_max (years as numbers or null; \"5+ years\" -> 5 and null; \"3-6 yrs\" -> 3 and 6; not stated -> null and null),\n"
        . "location_text (as written, or null),\n"
        . "location_class: \"preferred\" if the job is in a preferred location (treat common alternate names as the same city, e.g. Gurgaon = Gurugram, Bangalore = Bengaluru); "
        . "\"acceptable\" if in an also-acceptable location; \"remote\" only if fully remote and open to people in the candidate's country; "
        . "\"other\" for a different named city or country, including hybrid there or remote limited to another country; "
        . "\"unknown\" if no city is stated (a bare country or \"PAN India\" is unknown). With several locations choose the best for the candidate: preferred, remote, acceptable, other.\n"
        . "work_mode (\"office\" | \"hybrid\" | \"remote\" | \"unknown\"), working_days (\"5\" | \"6\" | \"unknown\"; \"6\" also for Mon-Sat or alternate Saturdays working),\n"
        . "apply_methods (array with any of \"email\", \"dm\", \"link\": email = send CV to an address; dm = message, DM or comment; link = URL, careers page, form or job link),\n"
        . "apply_email (string or null), apply_link (string or null),\n"
        . "jd_detail (\"full\" if the post describes responsibilities or requirements; \"thin\" if it is little more than a title),\n"
        . "role_fit: \"same\" if this is the kind of role the candidate holds or has held" . ($roles !== '' ? ', or one of their main roles listed above' : '') . "; "
        . "\"adjacent\" if the title or function is different from the candidate's own but the work mostly uses skills the resume shows and the candidate "
        . "could reasonably grow into the rest" . ($roles !== '' ? ' (a role listed above as "also open to" is adjacent when its work fits)' : '') . "; "
        . "\"different\" if the core work needs skills the resume does not show, whatever the title. Decide this from this resume, not from what is usual for the title.\n"
        . "match_score (0-100): how well the resume matches what THIS job asks for in responsibilities, skills, domain and seniority. Judge ability, not job titles. "
        . "The candidate is open to differently titled roles when their skills transfer and they could grow into the role, so never mark a job down for its title or "
        . "function name alone: score the work described against the evidence in the resume, and count a skill shown in another setting as evidence. "
        . "80+ = direct evidence for most requirements; 70-79 = direct evidence for the main requirements with one or two real gaps; "
        . "60-69 = solid overlap with several gaps, or an adjacent role where most of the work is covered by transferable skills; "
        . "50-59 = an adjacent role the candidate could grow into, with about half the requirements evidenced; "
        . "under 50 = role_fit is \"different\", or most requirements are unmet. For a thin post, score on what is stated.\n"
        . "strengths (up to 3 short phrases: resume evidence that fits this job), gaps (up to 3 short phrases: what the job asks that the resume lacks),\n"
        . "summary (one sentence, max 25 words, about the job itself: what the role does and for whom. Do not mention the candidate in it).\n"
        . "In strengths and gaps write \"the candidate\" or no subject at all; never he or she.\n"
        . "A post that begins with NAUKRI LISTING is a job-board listing: is_job is true, apply_methods is [\"link\"] with its Apply link as apply_link, "
        . "and jd_detail is \"full\" when it gives a title, experience and skills.\n"
        . "A post with a line starting JOB DESCRIPTION SOURCE says where its description came from. Judge the match against that description. "
        . "When the line says none, the full description is unknown: set jd_detail to \"thin\" and do not assume requirements that are not written.";
}

function score_user_msg(array $rows): string
{
    $msg = "Posts:\n";
    foreach ($rows as $i => $row) {
        $msg .= "\n<post n=\"" . ($i + 1) . "\">\n"
            . 'Source: ' . $row['source'] . ' · Posted by: ' . $row['author'] . "\n"
            . 'Emails found: ' . implode(', ', arr($row['emails'])) . "\n"
            . 'Links found: ' . implode(', ', array_filter(array_merge([$row['source'] !== 'feed' && $row['source'] !== 'search' ? (string) $row['url'] : ''], arr($row['job_links']), arr($row['links'])))) . "\n"
            . "Text:\n" . cut($row['post_text'], 7000) . "\n"
            . ($row['card_text'] ? "Attached card:\n" . cut($row['card_text'], 600) . "\n" : '')
            . "</post>\n";
    }
    return $msg;
}

function save_score(array $row, array $o, array $prefs): void
{
    $emails = arr($row['emails']);
    $links = array_merge(arr($row['job_links']), arr($row['links']));
    if (in_array($row['source'], ['web', 'careers', 'target'], true) && $row['url']) array_unshift($links, (string) $row['url']);
    $methods = array_values(array_intersect(['email', 'dm', 'link'], is_array($o['apply_methods'] ?? null) ? $o['apply_methods'] : []));
    $applyEmail = is_string($o['apply_email'] ?? null) && filter_var($o['apply_email'], FILTER_VALIDATE_EMAIL) ? $o['apply_email'] : ($emails[0] ?? null);
    $applyLink = is_string($o['apply_link'] ?? null) && preg_match('~^https?://~i', $o['apply_link']) ? $o['apply_link'] : ($links[0] ?? null);
    if ($applyEmail && !in_array('email', $methods, true)) $methods[] = 'email';
    if (in_array('email', $methods, true) && !$applyEmail) $methods = array_values(array_diff($methods, ['email']));
    if (in_array($row['source'], ['web', 'careers', 'target'], true) && $applyLink && !in_array('link', $methods, true)) $methods[] = 'link';
    if (in_array('link', $methods, true) && !$applyLink) $methods = array_values(array_diff($methods, ['link']));
    // A reply that leaves is_job out still describes a job unless it says otherwise.
    if (!array_key_exists('is_job', $o)) $o['is_job'] = trim((string) ($o['role'] ?? '')) !== '' && stripos((string) $o['role'], 'not a job') === false;
    [$tag, $reasons] = tag_job($o, $prefs);
    $num = fn($v) => is_numeric($v) ? (float) $v : null;
    $list = fn($v) => json_encode(array_slice(array_map(fn($s) => cut((string) $s, 160), array_filter((array) $v, 'is_string')), 0, 3), JSON_UNESCAPED_UNICODE);
    db()->prepare('UPDATE jobs2 SET ai_done = 1, is_job = ?, role = ?, company = ?, exp_min = ?, exp_max = ?, location_text = ?, location_class = ?,
        work_mode = ?, working_days = ?, apply_methods = ?, apply_email = ?, apply_link = ?, match_score = ?, strengths = ?, gaps = ?, jd_detail = ?,
        summary = ?, tag = ?, reasons = ?, updated_at = ? WHERE id = ?')->execute([
        empty($o['is_job']) ? 0 : 1, cut((string) ($o['role'] ?? ''), 250), cut((string) ($o['company'] ?? ''), 250),
        $num($o['exp_min'] ?? null), $num($o['exp_max'] ?? null), cut((string) ($o['location_text'] ?? ''), 250),
        cut((string) ($o['location_class'] ?? 'unknown'), 20), cut((string) ($o['work_mode'] ?? 'unknown'), 20), cut((string) ($o['working_days'] ?? 'unknown'), 10),
        json_encode($methods), $applyEmail, $applyLink, is_numeric($o['match_score'] ?? null) ? max(0, min(100, (int) $o['match_score'])) : null,
        $list($o['strengths'] ?? []), $list($o['gaps'] ?? []), ($o['jd_detail'] ?? 'full') === 'thin' ? 'thin' : 'full',
        cut((string) ($o['summary'] ?? ''), 500), $tag, json_encode($reasons, JSON_UNESCAPED_UNICODE), now(), $row['id'],
    ]);
    // The same opening posted by someone else (or found on another source): keep one, hide this copy.
    $company = mb_strtolower(trim((string) ($o['company'] ?? '')));
    $role = mb_strtolower(trim((string) ($o['role'] ?? '')));
    if (!empty($o['is_job']) && $company !== '' && $role !== '' && ($row['status'] ?? 'new') === 'new') {
        $st = db()->prepare('SELECT id FROM jobs2 WHERE user_id = ? AND id <> ? AND ai_done = 1 AND is_job = 1 AND dup_of IS NULL AND LOWER(company) = ? AND LOWER(role) = ? LIMIT 1');
        $st->execute([$row['user_id'], $row['id'], cut($company, 250), cut($role, 250)]);
        if ($twin = $st->fetchColumn()) db()->prepare('UPDATE jobs2 SET dup_of = ? WHERE id = ?')->execute([$twin, $row['id']]);
    } else {
        db()->prepare('UPDATE jobs2 SET dup_of = NULL WHERE id = ? AND dup_of IS NOT NULL AND fp IS NULL')->execute([$row['id']]);
    }
}

/**
 * Scores waiting posts: claims up to $max, sends them in batches of 5 in parallel, saves the results.
 * $userId limits it to one user. Returns ['scored' => n, 'remaining' => n, 'error' => ?string].
 */
function score_pending(?string $userId = null, int $max = 15): array
{
    $pdo = db();
    // Release posts a crashed run left claimed.
    $pdo->prepare('UPDATE jobs2 SET ai_done = 0 WHERE ai_done = 2 AND claimed_at < ?')->execute([gmdate('Y-m-d H:i:s', time() - 600)]);
    $st = $userId === null
        ? $pdo->query('SELECT * FROM jobs2 WHERE ai_done = 0 ORDER BY captured_at ASC LIMIT ' . ($max * 4))
        : $pdo->prepare('SELECT * FROM jobs2 WHERE user_id = ? AND ai_done = 0 ORDER BY captured_at ASC LIMIT ' . $max);
    if ($userId !== null) $st->execute([$userId]);
    $claim = $pdo->prepare('UPDATE jobs2 SET ai_done = 2, claimed_at = ? WHERE id = ? AND ai_done = 0');
    $users = [];
    $byUser = [];
    $n = 0;
    foreach ($st->fetchAll() as $row) {
        if ($n >= $max) break;
        $uidKey = $row['user_id'];
        if (!array_key_exists($uidKey, $users)) {
            $u = user_by('id', $uidKey);
            $users[$uidKey] = ($u && $u['status'] === 'active' && !over_cap($u)) ? $u : null;
        }
        if (!$users[$uidKey]) continue;
        $claim->execute([now(), $row['id']]);
        if ($claim->rowCount() !== 1) continue; // another run took it
        $byUser[$uidKey][] = $row;
        $n++;
    }
    if (!$n) return ['scored' => 0, 'remaining' => pending_count($userId), 'error' => null];

    $batches = [];
    foreach ($byUser as $uidKey => $rows) foreach (array_chunk($rows, 5) as $chunk) $batches[] = [$users[$uidKey], $chunk];
    $mh = curl_multi_init();
    $handles = [];
    foreach ($batches as $i => [$u, $chunk]) {
        $handles[$i] = ai_handle(ai_payload(score_system($u), score_user_msg($chunk), 9000));
        curl_multi_add_handle($mh, $handles[$i]);
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1.0);
    } while ($running && $status === CURLM_OK);

    $pdo = db(); // the wait above can outlive the connection
    $release = $pdo->prepare('UPDATE jobs2 SET ai_done = 0 WHERE id = ?');
    $miss = $pdo->prepare('UPDATE jobs2 SET ai_tries = ai_tries + 1, ai_done = CASE WHEN ai_tries >= 2 THEN -1 ELSE 0 END WHERE id = ?');
    $scored = 0;
    $error = null;
    foreach ($batches as $i => [$u, $chunk]) {
        $ch = $handles[$i];
        [$data, $err] = ai_decode(curl_multi_getcontent($ch), (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), curl_error($ch));
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        if ($err) {
            // The call itself failed (key, model, network): leave the posts untouched so they are retried.
            $error = $err;
            @file_put_contents(cfg()['_dir'] . '/last-ai-error.txt', now() . " [score] $err\n");
            foreach ($chunk as $row) $release->execute([$row['id']]);
            continue;
        }
        log_usage($u['id'], 'score', $data);
        $out = extract_json(ai_text($data), '[', ']');
        try { // kept for troubleshooting: the most recent raw scoring reply
            $pdo->exec("DELETE FROM meta WHERE k = 'last_score_raw'");
            $pdo->prepare("INSERT INTO meta (k, v) VALUES ('last_score_raw', ?)")->execute([cut(ai_text($data), 6000)]);
        } catch (Throwable $e) {}
        $byN = [];
        foreach (is_array($out) ? $out : [] as $o) if (is_array($o) && isset($o['n'])) $byN[(int) $o['n']] = $o;
        foreach ($chunk as $k => $row) {
            $o = $byN[$k + 1] ?? null;
            // A reply that describes a job but leaves its score out is retried, not saved as a 0% match.
            $noScore = $o !== null && ($o['is_job'] ?? true) && !is_numeric($o['match_score'] ?? null);
            if ($o !== null && !$noScore) {
                save_score($row, $o, $u['prefs']);
                $scored++;
            } else {
                $miss->execute([$row['id']]);
            }
        }
    }
    curl_multi_close($mh);
    return ['scored' => $scored, 'remaining' => pending_count($userId), 'error' => $error];
}

// ---------- Writing ----------
const HUMAN_RULES = "Write like a busy professional typing a quick note, not like marketing copy.\n"
    . "- Plain words and plain verbs (is, has, built, ran, led). State facts; never announce or sell them.\n"
    . "- Never use the pattern \"not X but Y\" or \"not just X\". Never end with a line that restates the message.\n"
    . "- No lists of three, no em dashes or en dashes, no exclamation marks, no bold, no emojis.\n"
    . "- Banned words: passionate, excited, thrilled, leverage, robust, seamless, delve, pivotal, crucial, showcase, proven track record, "
    . "results-driven, dynamic, synergy, align, journey, keen, eager, valuable, innovative, cutting-edge, hope this finds you well.\n"
    . "- No flattery of the company or the reader. No claims about what you would bring; give the fact and let it stand.\n"
    . "- Vary sentence length. Contractions are fine.";

/** Drafts must not contain em or en dashes: number ranges get a hyphen, everything else a comma. */
function no_dashes(string $t): string
{
    $t = preg_replace('/(\d)\s*[—–]\s*(\d)/u', '$1-$2', $t) ?? $t;
    return preg_replace('/\s*[—–]\s*/u', ', ', $t) ?? $t;
}

/** Short facts about a company from a web lookup, cached for three weeks and shared by all drafts. */
function company_facts(array $user, string $company, string $role): string
{
    $key = cut(mb_strtolower(trim($company)), 190);
    if ($key === '') return '';
    $pdo = db();
    $st = $pdo->prepare('SELECT note, at FROM company_notes WHERE ckey = ?');
    $st->execute([$key]);
    $hit = $st->fetch();
    if ($hit && strtotime((string) $hit['at'] . ' UTC') > time() - 21 * 86400) return (string) $hit['note'];
    $raw = claude($user, 'lookup', 'You look up companies on the web for a job applicant. Report only what the search results say. Never guess.',
        "Company: $company\nIt is hiring for: $role\n\nSearch the web, then return exactly:\n<note>What the company does, in one sentence. Then up to two things from the last 12 months "
        . "that someone applying could mention (a launch, product, funding, expansion, acquisition), each with its date and the source site in brackets. "
        . "If you cannot confirm you found the right company, write only: none</note>", 3000,
        [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 2]]);
    $note = cut(tag_of($raw, 'note'), 900) ?: 'none';
    $pdo = db();
    $pdo->prepare('DELETE FROM company_notes WHERE ckey = ?')->execute([$key]);
    $pdo->prepare('INSERT INTO company_notes (ckey, note, at) VALUES (?,?,?)')->execute([$key, $note, now()]);
    return $note;
}

/**
 * The outreach playbook the draft writer follows. It mirrors the user's written playbook:
 * read the job, pick the proof, write the message, with fixed fallbacks when something is missing.
 */
const PLAYBOOK = "PLAYBOOK. Follow it exactly.\n\n"
    . "STEP 1, READ THE JOB. Work out: the exact role title (and job ID if shown); who is hiring (recruiter, hiring manager or founder); "
    . "the TOP TWO requirements, ranked by what the job would fail without, not by what the candidate matches best; the job's own words for each; "
    . "and the problem behind the role.\n\n"
    . "STEP 2, PICK THE PROOF. For each of the two requirements choose the ONE resume fact that answers it most directly. Prefer the most recent role when two fit equally. "
    . "Keep the number that comes with the fact, exactly as the resume gives it. If no resume fact answers a requirement, do not stretch one: "
    . "when it is the main requirement, say so plainly and name the closest real experience (\"I haven't worked in X, but I ...\"); otherwise skip it and answer the next requirement.\n\n"
    . "STEP 3, WRITE. The reader must know from the subject and first two lines which role this is and why the sender is worth a reply.\n"
    . "- Opener: name the role and where it was seen, then who the sender is in one clause (title, years, current company). No greeting filler.\n"
    . "- Proof 1: the top requirement in the job's words, then the resume fact with its number.\n"
    . "- Proof 2: the second requirement, the second fact. Shorter than proof 1.\n"
    . "- Company line: optional, one sentence, only from the COMPANY FACTS given and only if it ties to the candidate's experience. With no such fact, leave it out.\n"
    . "- Ask: exactly one question, the last line before the name. Default \"Is the role still open?\". If the candidate's years fall outside the stated range, or the main requirement is a gap, "
    . "use \"Would my profile be worth a look for this role?\". If the reader is clearly not the recruiter, ask whether they are the right person or who is.\n"
    . "- Recruiters screen on title, years and location, so give those plainly. Hiring managers and founders care about the problem, so lead with the closest result.\n"
    . "- One idea per paragraph, a blank line between paragraphs, no bullets.\n"
    . "- Numbers as digits (57K+, INR 100 Cr, 5+ years).\n\n"
    . "NEVER WRITE: \"I hope this finds you well\", \"I am writing to express my interest\", \"I came across\", \"I was impressed\", \"I believe I would be a great fit\", "
    . "\"I would love the opportunity\", \"for your kind perusal\", \"looking forward to hearing from you\", \"Dear Sir/Madam\", \"Respected\", \"kindly\", "
    . "\"extensive experience\", \"spearheaded\", \"esteemed\". Do not start two sentences in a row with \"I\". "
    . "Nothing may appear in the message that is not in the resume, the job post or the COMPANY FACTS. "
    . "Test before returning: if the message would still make sense sent to a different company for a different role, it is too generic; rewrite it.";

/** Words in the body of a draft, leaving out the sign-off block. */
function body_words(string $draft): int
{
    $parts = preg_split('/\n\s*\n/', trim($draft)) ?: [];
    if (count($parts) > 1 && str_word_count((string) end($parts)) <= 12 && !str_contains((string) end($parts), '?')) array_pop($parts);
    return count(preg_split('/\s+/', trim(implode(' ', $parts)), -1, PREG_SPLIT_NO_EMPTY) ?: []);
}

function draft_message(array $user, array $job, string $type): array
{
    $p = $user['profile'];
    $name = $user['name'] ?: $user['username'];
    $company = trim((string) $job['company']);
    $facts = '';
    try { $facts = $company !== '' ? company_facts($user, $company, (string) $job['role']) : ''; } catch (CapReached $e) { throw $e; } catch (Throwable $e) { $facts = ''; }
    $known = $facts !== '' && stripos($facts, 'none') !== 0;
    $where = ['feed' => 'in a LinkedIn post', 'search' => 'in a LinkedIn post', 'naukri' => 'on Naukri', 'careers' => "on the company's careers page",
        'target' => "on the company's careers page", 'web' => 'online'][$job['source'] ?? 'feed'] ?? 'online';
    $poster = in_array($job['source'] ?? '', ['feed', 'search'], true) ? trim((string) $job['author']) : '';
    $system = "You write short job-application messages sent by $name, in first person.\n\n" . HUMAN_RULES . "\n\n" . PLAYBOOK . "\n\n"
        . ($known
            ? "COMPANY FACTS (from a web lookup, the only things you may say about the company): $facts\n"
            : "COMPANY FACTS: none. Make no claim about the company and leave the company line out.\n")
        . "\n" . candidate_block($user)
        . "\nSign-off details: $name" . (($p['phone'] ?? '') ? ' · ' . $p['phone'] : '') . (($p['linkedin'] ?? '') ? ' · ' . $p['linkedin'] : '');
    $post = "JOB POST:\n" . cut($job['post_text'], 7000)
        . "\n\nRole: {$job['role']}\nCompany: " . ($company ?: 'not named') . "\nWhere the candidate saw it: $where"
        . "\nPerson to address: " . ($poster !== '' ? "$poster (use the first name only)" : 'not known, so greet with "Hi,"')
        . "\nExperience the job asks for: " . (($job['exp_min'] ?? null) !== null || ($job['exp_max'] ?? null) !== null ? trim(($job['exp_min'] ?? '?') . ' to ' . ($job['exp_max'] ?? '?') . ' years') : 'not stated');
    if ($type === 'dm') {
        $ask = "Write a LINKEDIN MESSAGE: 200 to 400 characters, never more than 420. Structure: the role named exactly in the first eight words; ONE proof line "
            . "(the strongest fact for the top requirement, with its number); years and city in a few words if they fit; one question; then offer to send the resume. "
            . "No company line unless it fits in under ten words. No sign-off block, no subject.";
    } else {
        $ask = "Write an APPLICATION EMAIL. Body 60 to 90 words, never more than 95 (the sign-off does not count). Paragraphs in this order: opener; proof 1; proof 2; "
            . "optional company line; then \"Resume attached.\" followed by the one question. Sign off with the name, then phone, then LinkedIn, each on its own line.\n"
            . "Subject: 4 to 9 words in the form \"<exact role>" . "<, job ID if the post shows one>: <the single fact most relevant to this job>\", for example "
            . "\"Financial Analyst, FP&A: cut monthly close from 9 days to 5\" or \"Product Manager, Payments: built a B2B wealth platform\". Never \"Application for\" or \"Job application\". If the post demands a subject format, use that instead.";
    }
    $ask .= "\n\nReturn exactly this and nothing else:\n"
        . "<plan>requirement 1 in the job's words => the resume fact used | requirement 2 => the resume fact used (or \"gap, said so\") | ask chosen</plan>\n"
        . ($type === 'dm' ? '' : "<subject>the subject line</subject>\n")
        . "<draft>the message</draft>\n<company_note>" . ($known ? 'the company fact you used with its source, or "not used"' : 'none') . "</company_note>";
    $raw = claude($user, 'draft', $system, $post . "\n\n" . $ask, 6000);
    $body = tag_of($raw, 'draft');
    if ($body === '') {
        @file_put_contents(cfg()['_dir'] . '/last-ai-error.txt', now() . ' [draft] no draft tag; reply: ' . cut($raw, 400) . "\n");
        throw new RuntimeException('The AI returned an empty draft. Try again.');
    }
    // Hold the length limit: one rewrite if the first attempt runs long.
    $tooLong = $type === 'dm' ? mb_strlen($body) > 430 : body_words($body) > 98;
    if ($tooLong) {
        try {
            $limit = $type === 'dm' ? 'under 400 characters' : 'a body of under 88 words (sign-off not counted)';
            $again = claude($user, 'draft', $system, $post . "\n\n" . $ask . "\n\nYour previous draft was too long:\n<previous>$body</previous>\n"
                . "Rewrite it to $limit. Keep the role, the proof numbers and the single question. Cut the weakest sentence first.", 6000);
            if (tag_of($again, 'draft') !== '') $raw = $again;
            $body = tag_of($raw, 'draft');
        } catch (CapReached $e) { throw $e; } catch (Throwable $e) { /* keep the first draft */ }
    }
    $plan = trim(preg_replace('/\s+/', ' ', tag_of($raw, 'plan')) ?? '');
    $note = trim(tag_of($raw, 'company_note'));
    $why = ($plan !== '' ? "Answers: $plan" : '') . ($known && $note !== '' && stripos($note, 'not used') === false ? "\nCompany: $note" : '');
    return ['subject' => no_dashes(tag_of($raw, 'subject')), 'body' => no_dashes($body), 'company_note' => cut($why, 600),
        'words' => body_words($body), 'chars' => mb_strlen($body)];
}

/** Reads the text out of an uploaded resume: PDF (read by the AI), Word .docx, or plain text. */
function extract_resume(array $user, string $filename, string $bytes): string
{
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if (strncmp($bytes, '%PDF', 4) === 0) $ext = 'pdf';
    if ($ext === 'txt' || $ext === 'md') return trim(mb_convert_encoding($bytes, 'UTF-8', 'UTF-8, ISO-8859-1'));
    if ($ext === 'docx') {
        if (!class_exists('ZipArchive')) throw new RuntimeException('Word files cannot be read on this server. Upload a PDF or paste the text.');
        $tmp = tempnam(sys_get_temp_dir(), 'cv');
        file_put_contents($tmp, $bytes);
        $zip = new ZipArchive();
        $xml = $zip->open($tmp) === true ? (string) $zip->getFromName('word/document.xml') : '';
        @unlink($tmp);
        if ($xml === '') throw new RuntimeException('Could not read that Word file. Upload a PDF or paste the text.');
        $xml = preg_replace('~</w:p>|<w:br[^>]*/>~', "\n", $xml) ?? $xml;
        $xml = preg_replace('~<w:tab[^>]*/>~', "\t", $xml) ?? $xml;
        return trim(preg_replace("/\n{3,}/", "\n\n", html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8')) ?? '');
    }
    if ($ext === 'pdf') {
        $raw = claude($user, 'extract', 'You copy text out of documents exactly. You add nothing and leave nothing out.', [
            ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($bytes)]],
            ['type' => 'text', 'text' => 'Copy out the full text of this resume as plain text, in reading order. Keep every line, number, date and link exactly as written. '
                . 'No commentary, no markdown. Wrap the text in <resume></resume>.'],
        ], 8000);
        $text = tag_of($raw, 'resume');
        if (mb_strlen($text) < 200) throw new RuntimeException('Could not read text from that PDF. Paste the resume text instead.');
        return $text;
    }
    throw new RuntimeException('Upload a PDF, a Word .docx or a .txt file.');
}

function tailor_points(array $user, array $job): string
{
    $system = "You adapt resume bullet points to one job. " . HUMAN_RULES . "\n\n"
        . "Rules: use only facts and numbers already in the resume; never add skills, tools or results that are not there. "
        . "Reorder and reword so the experience this job asks for comes first, using the job's own terms where they truthfully apply.\n\n" . candidate_block($user);
    $ask = "JOB:\n" . cut($job['post_text'], 6000) . "\n\nRole: {$job['role']}\n\n"
        . "Write 4 or 5 resume bullets tailored to this job, most relevant first, each under 28 words and starting with a verb. "
        . "Then one line starting \"Gap:\" naming the main requirement the resume does not cover, if any.\n"
        . "Return exactly: <points>one bullet per line, each starting with \"- \"</points>";
    $raw = claude($user, 'tailor', $system, $ask, 5000);
    $points = tag_of($raw, 'points');
    if ($points === '') throw new RuntimeException('The AI returned nothing. Try again.');
    return no_dashes($points);
}

/** A requirement-by-requirement check of the resume against one job's description. */
function fit_check(array $user, array $job): string
{
    $system = "You check one candidate's resume against one job description, requirement by requirement, for the candidate's own use. "
        . "Be exact and plain. Use only what the resume and the job text say; never assume experience that is not written. "
        . "Do not flatter: a requirement the resume does not show is a gap.\n\n" . candidate_block($user);
    $ask = "JOB TEXT:\n" . cut($job['post_text'], 9000) . "\n\nRole: {$job['role']}\nCompany: {$job['company']}\n\n"
        . "Return exactly this, inside <fit></fit>, as plain text with no markdown:\n"
        . "Verdict: Strong fit, Possible fit or Weak fit, then one sentence saying why.\n"
        . "Based on: \"the full job description\" or \"a short summary only\" (say which the job text is).\n\n"
        . "Requirements\nOne line per requirement the job states (up to 10, most important first). Start each line with \"Met:\", \"Partly:\" or \"Missing:\", "
        . "then the requirement in the job's words, then \" - \" and the resume evidence in under 18 words, or what is absent.\n\n"
        . "Stress in your application\nTwo lines: the resume facts that answer this job's biggest needs.\n\n"
        . "Be ready for\nOne line: the gap an interviewer is most likely to raise and an honest way to address it.";
    $raw = claude($user, 'tailor', $system, $ask, 6000);
    $fit = tag_of($raw, 'fit');
    if ($fit === '') throw new RuntimeException('The AI returned nothing. Try again.');
    return no_dashes($fit);
}

/** Builds the profile summary and suggested LinkedIn searches from a resume. */
function build_profile(array $user): array
{
    $p = $user['prefs'];
    $where = implode(', ', array_merge($p['locations_preferred'], $p['locations_ok'])) ?: $p['country'];
    $raw = claude($user, 'profile', 'You read a resume and prepare job-search settings. Be factual and brief.',
        candidate_block($user) . "\n\nPreferred job locations: $where\n\n"
        . "Return exactly:\n<summary>3 sentences, first person left out, covering years of experience, main domains and the two strongest results with numbers</summary>\n"
        . "<years>total years of professional experience as a number</years>\n"
        . "<searches>5 LinkedIn post-search phrases, one per line, that would surface hiring posts this person fits, each in the form \"hiring <job title> <city>\" using their own titles and the locations above. "
        . "Three for their main role, two for adjacent roles their experience supports.</searches>", 4000);
    return ['summary' => cut(tag_of($raw, 'summary'), 1200), 'years' => (float) tag_of($raw, 'years'), 'searches' => str_list(tag_of($raw, 'searches'), 6)];
}

/**
 * Reads a resume into the details the setup screens pre-fill: contact details, a summary, years of experience,
 * where the person is, and the job titles to search for. Returns plain values; nothing is saved here.
 */
function read_profile(array $user): array
{
    $raw = claude($user, 'profile', 'You read one resume and pull out the facts a job-search tool needs. Report only what the resume supports. Never invent contact details.',
        candidate_block($user) . "\n\nToday: " . gmdate('Y-m-d') . "\n\n"
        . "Return ONLY a JSON object with exactly these keys:\n"
        . "name (the person's full name as written),\n"
        . "email, phone, linkedin (as written in the resume, or an empty string when absent; linkedin as a full address when one is given),\n"
        . "city (the city the person lives or works in now, taken from the resume header or the most recent job; empty string if not stated),\n"
        . "country (the country of that city; empty string if it cannot be told),\n"
        . "years (total years of professional experience as a number, counted from the dates in the resume; internships count half),\n"
        . "current_title (their present or most recent job title),\n"
        . "field (two to four words naming their line of work, in the words recruiters in that field use),\n"
        . "summary (3 sentences, first person left out, covering years of experience, main domains and the two strongest results with numbers),\n"
        . "roles (array of 3 to 5 job titles this person should search for now: their own kind of role at the level their experience supports, "
        . "worded the way employers title these jobs, most fitting first),\n"
        . "roles_adjacent (array of 2 to 4 differently titled roles that most of their experience transfers to and that they could grow into).\n"
        . "Take every title from what this resume shows the person has done. No commentary and no markdown.", 4000);
    $d = extract_json($raw, '{', '}');
    if (!is_array($d)) throw new RuntimeException('The AI could not read the resume. Try again, or fill in the details yourself.');
    $str = fn($k, $n) => cut(trim(is_string($d[$k] ?? null) ? $d[$k] : ''), $n);
    $years = is_numeric($d['years'] ?? null) ? max(0, min(50, round((float) $d['years'], 1))) : null;
    return [
        'name' => $str('name', 120), 'email' => $str('email', 120), 'phone' => $str('phone', 40), 'linkedin' => $str('linkedin', 160),
        'city' => $str('city', 60), 'country' => $str('country', 60), 'years' => $years, 'current_title' => $str('current_title', 120),
        'field' => $str('field', 60), 'summary' => $str('summary', 1200),
        'roles' => str_list($d['roles'] ?? [], 6, 60), 'roles_adjacent' => str_list($d['roles_adjacent'] ?? [], 5, 60),
    ];
}
