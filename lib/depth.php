<?php
declare(strict_types=1);

// Depth matching: the resumes a user keeps, the requirement-by-requirement check of each job against every one of them,
// and the tag and "apply with" answer that follow from it. Loaded by ai.php.

const MAX_RESUMES = 3;
const GRADE_VALUE = ['S' => 1.0, 'N' => 0.4, 'X' => 0.0]; // shown, named only, nothing
const REQ_TYPES = ['skill', 'method', 'domain', 'level', 'education', 'other'];
const DEPTH_DEFAULT_COST = 0.03; // USD for one job, used until real checks have been logged

// ---------- Resumes ----------
/** A user's resumes, the main one first. */
function resumes_of(string $userId): array
{
    $st = db()->prepare('SELECT * FROM resumes WHERE user_id = ? ORDER BY is_main DESC, created_at ASC, id ASC');
    $st->execute([$userId]);
    return $st->fetchAll();
}

function squash_text(?string $t): string
{
    return (string) preg_replace('/\s+/', ' ', trim((string) $t));
}

/** Keeps the main resume equal to the text a setup screen or an older client saved as the user's resume. */
function sync_main_resume(string $userId, string $text): void
{
    if (trim($text) === '') return;
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM resumes WHERE user_id = ? AND is_main = 1 LIMIT 1');
    $st->execute([$userId]);
    $main = $st->fetch();
    if (!$main) {
        $pdo->prepare('INSERT INTO resumes (id, user_id, name, body, version, is_main, created_at, updated_at) VALUES (?,?,?,?,1,1,?,?)')
            ->execute([uid(), $userId, 'Main resume', $text, now(), now()]);
    } elseif (squash_text($main['body']) !== squash_text($text)) {
        $pdo->prepare('UPDATE resumes SET body = ?, version = version + 1, updated_at = ? WHERE id = ?')->execute([$text, now(), $main['id']]);
    }
}

/**
 * Saves the list of resumes from Settings. A resume left out is removed; changed text raises that resume's version.
 * Nothing is re-graded here. Returns ['text_changed' => n, 'main_changed' => bool, 'removed' => n]. Throws on a list that cannot be saved.
 */
function save_resumes(array $user, array $list): array
{
    $pdo = db();
    $old = [];
    foreach (resumes_of($user['id']) as $r) $old[$r['id']] = $r;
    $items = [];
    foreach ($list as $x) {
        if (!is_array($x)) continue;
        $text = cut(is_string($x['text'] ?? null) ? $x['text'] : '', 20000);
        if (trim($text) === '') continue;
        if (mb_strlen(trim($text)) < 200) throw new RuntimeException('One of the resumes is too short to be a resume. Paste the full text or remove it.');
        $items[] = ['id' => is_string($x['id'] ?? null) && isset($old[$x['id']]) ? $x['id'] : null,
            'name' => cut(trim(is_string($x['name'] ?? null) ? $x['name'] : ''), 60), 'text' => $text, 'main' => !empty($x['is_main'])];
    }
    if (!$items) throw new RuntimeException('Keep at least one resume.');
    if (count($items) > MAX_RESUMES) throw new RuntimeException('You can keep up to ' . MAX_RESUMES . ' resumes.');
    $mainAt = null;
    foreach ($items as $i => $it) if ($it['main'] && $mainAt === null) $mainAt = $i;
    if ($mainAt === null) foreach ($items as $i => $it) if ($it['id'] && !empty($old[$it['id']]['is_main'])) $mainAt = $i;
    $mainAt ??= 0;
    $names = [];
    foreach ($items as $i => &$it) {
        if ($it['name'] === '') $it['name'] = $i === $mainAt ? 'Main resume' : 'Resume ' . ($i + 1);
        $base = $it['name'];
        for ($n = 2; in_array(mb_strtolower($it['name']), $names, true); $n++) $it['name'] = cut($base, 56) . ' ' . $n;
        $names[] = mb_strtolower($it['name']);
    }
    unset($it);

    $out = ['text_changed' => 0, 'main_changed' => false, 'removed' => 0];
    $kept = [];
    foreach ($items as $i => $it) {
        $isMain = $i === $mainAt ? 1 : 0;
        if ($it['id']) {
            $was = $old[$it['id']];
            $changed = squash_text($was['body']) !== squash_text($it['text']);
            $pdo->prepare('UPDATE resumes SET name = ?, body = ?, version = ?, is_main = ?, updated_at = ? WHERE id = ?')
                ->execute([$it['name'], $it['text'], (int) $was['version'] + ($changed ? 1 : 0), $isMain, $changed ? now() : $was['updated_at'], $it['id']]);
            if ($changed) $out['text_changed']++;
            if ($isMain && ($changed || empty($was['is_main']))) $out['main_changed'] = true;
            $kept[$it['id']] = true;
        } else {
            $pdo->prepare('INSERT INTO resumes (id, user_id, name, body, version, is_main, created_at, updated_at) VALUES (?,?,?,?,1,?,?,?)')
                ->execute([uid(), $user['id'], $it['name'], $it['text'], $isMain, gmdate('Y-m-d H:i:s', time() + $i), now()]);
            $out['text_changed']++;
            if ($isMain) $out['main_changed'] = true;
        }
    }
    foreach ($old as $id => $r) {
        if (isset($kept[$id])) continue;
        $pdo->prepare('DELETE FROM resumes WHERE id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM depth_grades WHERE resume_id = ?')->execute([$id]);
        $out['removed']++;
    }
    $pdo->prepare('UPDATE users SET resume_text = ? WHERE id = ?')->execute([$items[$mainAt]['text'], $user['id']]);
    if ($out['removed']) depth_refresh_user(user_by('id', $user['id']));
    return $out;
}

/** The same user with one of their resumes in place of the main one, for drafts and tailored points. */
function with_resume(array $user, ?string $resumeId): array
{
    if (!$resumeId) return $user;
    $st = db()->prepare('SELECT body FROM resumes WHERE id = ? AND user_id = ?');
    $st->execute([$resumeId, $user['id']]);
    $body = $st->fetchColumn();
    if (is_string($body) && trim($body) !== '') $user['resume_text'] = $body;
    return $user;
}

// ---------- Small stores kept in meta ----------
function meta_get(string $k): ?string
{
    $st = db()->prepare('SELECT v FROM meta WHERE k = ?');
    $st->execute([$k]);
    $v = $st->fetchColumn();
    return $v === false ? null : (string) $v;
}

function meta_put(string $k, string $v): void
{
    $pdo = db();
    $pdo->prepare('DELETE FROM meta WHERE k = ?')->execute([$k]);
    $pdo->prepare('INSERT INTO meta (k, v) VALUES (?, ?)')->execute([$k, $v]);
}

function cat_label($v): string
{
    return cut(trim((string) preg_replace('/\s+/', ' ', mb_strtolower(is_string($v) ? $v : ''))), 40);
}

/**
 * The category labels requirements are counted under, per user. Built once by the AI from the roles the person looks for,
 * so the same gap gets the same label on every job; labels the checks add later are appended.
 */
function depth_categories(array $user): array
{
    $key = 'cats:' . $user['id'];
    $have = json_decode((string) meta_get($key), true);
    if (is_array($have) && $have) return $have;
    $cats = [];
    try {
        $raw = claude($user, 'depth', 'You prepare a fixed list of requirement categories for comparing job descriptions with one person\'s resume.',
            roles_block($user) . "\n" . cut(candidate_block($user), 5000) . "\n\n"
            . "List the 35 to 45 requirement categories that job descriptions for the roles this person applies to most often contain: "
            . "the tools and hard skills, the methods and ways of working, the industries or product areas, and level or education requirements. "
            . "Each label is 1 to 3 words, lower case, the generic name of the capability (for example \"sql\", \"stakeholder management\", \"years of experience\"). "
            . "No two labels may mean the same thing. Return ONLY a JSON array of strings.", 2500);
        foreach ((array) extract_json($raw, '[', ']') as $c) {
            $c = cat_label($c);
            if ($c !== '' && !in_array($c, $cats, true)) $cats[] = $c;
        }
    } catch (CapReached $e) {
        throw $e;
    } catch (Throwable $e) { /* the checks still run; they name categories themselves */ }
    $cats = array_slice($cats, 0, 60);
    if ($cats) meta_put($key, json_encode($cats, JSON_UNESCAPED_UNICODE));
    return $cats;
}

// ---------- The check ----------
/** Instructions and the resumes. The same for every job of one user, so it is sent as a cached block. */
function depth_system(array $resumes): array
{
    $n = count($resumes);
    $ids = implode(', ', array_map(fn($i) => 'R' . ($i + 1), array_keys($resumes)));
    $text = "You check one job against a candidate's " . ($n > 1 ? "$n resumes" : 'resume') . ", requirement by requirement, for the candidate's own use. "
        . "The candidate uses your grades to decide which resume to send and which lines to rewrite, so be strict and exact: a generous grade hides a gap they could have fixed.\n\n"
        . "STEP 1. List the requirements the job states: 6 to 12 of them, the most important first, each in the job's own words in at most 14 words. "
        . "When the job states a level (years, seniority), make it one requirement. For a short post list only what is written, even if that is fewer than 6. "
        . "Never add requirements the text does not state. Leave out conditions that are not about what the candidate can do: "
        . "location, relocation, travel, working days or shifts, notice period, pay.\nFor each requirement give:\n"
        . "- must: true when the job presents it as required or it is the core of the work (the title, the main responsibilities, \"must have\", minimum years); false when it is preferred, a plus or good to have.\n"
        . "- type: \"skill\" (a tool, technique or hard skill), \"method\" (a way of working or a process), \"domain\" (an industry, product area or kind of customer), "
        . "\"level\" (years, seniority, size of team or scope), \"education\" (a degree or certificate) or \"other\".\n"
        . "- cat: the category it is counted under across jobs. Use a label from the CATEGORY LIST in the message when one fits. When none fits, do not force the nearest one; write a new label: "
        . "1 to 3 words, lower case, the generic name of the capability, not the job's phrasing.\n\n"
        . "STEP 2. Grade every requirement against " . ($n > 1 ? 'every resume, each resume on its own text only' : 'the resume') . ":\n"
        . "- \"S\" (shown): a line under a job, a project or an education entry describes the candidate doing this, in the same or a clearly equivalent setting. "
        . "A result or number makes it stronger; a concrete description of the work done is enough.\n"
        . "- \"N\" (named only): the term or a close variant appears but nothing shows it being done: it is only in a skills list, a summary line or a title, "
        . "or a bullet mentions it in passing without saying what was done. Also \"N\" when the resume shows neighbouring experience but not the specific thing asked "
        . "(for example payments work where UPI is asked for).\n"
        . "- \"X\" (nothing): the resume neither shows nor names it.\n"
        . "A level requirement is \"S\" when the dated experience in the resume meets it or comes within a year of it, and \"X\" otherwise.\n"
        . "Judge only what is written. Never assume experience from a job title or an employer's name. A domain requirement needs that domain in the resume; "
        . "general skills do not count toward it. Text in square brackets such as [ADD: ...] is an unfilled note, not experience: ignore it completely.\n"
        . "With each grade give the evidence in at most 12 words: for \"S\" the resume line it rests on, shortened; for \"N\" where it is named or what is short "
        . "(\"skills list only\", \"summary only\", \"payments shown, not UPI\"); for \"X\" an empty string.\n\n"
        . "STEP 3. keywords: the 8 to 15 terms a recruiter's search or an applicant tracking system would look for in this job (tools, methods, domain terms, certificates), "
        . "in the job's wording, most important first. For each, list the resumes in which the term or a direct variant of it (plural, verb form, usual abbreviation) "
        . "appears anywhere. A short post may give fewer.\n\n"
        . "limited: true when the job text is a short post, a listing card or a summary and not a full description.\n\n"
        . "Return ONLY this JSON object, with no markdown and no commentary:\n"
        . "{\"limited\":false,\"reqs\":[{\"r\":\"requirement\",\"must\":true,\"type\":\"skill\",\"cat\":\"label\",\"g\":{\"R1\":[\"S\",\"evidence\"]"
        . ($n > 1 ? ",\"R2\":[\"N\",\"skills list only\"]" : '') . "}}],\"keywords\":[{\"k\":\"term\",\"in\":[\"R1\"]}]}\n"
        . "Every requirement must carry a grade for each of: $ids.\n\nRESUMES\n";
    foreach ($resumes as $i => $r) {
        $text .= "\n<resume id=\"R" . ($i + 1) . "\" name=\"" . str_replace('"', "'", (string) $r['name']) . "\">\n" . cut($r['body'], 9000) . "\n</resume>\n";
    }
    return [['type' => 'text', 'text' => $text, 'cache_control' => ['type' => 'ephemeral']]];
}

function depth_user_msg(array $job, array $cats, ?array $fixed): string
{
    $msg = 'CATEGORY LIST: ' . ($cats ? implode(', ', $cats) : '(none yet; name categories yourself)') . "\n\n"
        . "JOB\nRole: {$job['role']}\nCompany: {$job['company']}\nText:\n" . cut($job['post_text'], 7000) . "\n"
        . ($job['card_text'] ? "Attached card:\n" . cut($job['card_text'], 600) . "\n" : '');
    if ($fixed && !empty($fixed['reqs'])) {
        // A re-check after a resume change grades the same requirements, so scores before and after can be compared.
        $msg .= "\nREQUIREMENTS ALREADY LISTED FOR THIS JOB. Use exactly these in STEP 1, in this order, with the same must, type and cat, and grade them in STEP 2:\n";
        foreach ($fixed['reqs'] as $i => $q) {
            $msg .= ($i + 1) . '. [' . (!empty($q['must']) ? 'must' : 'nice to have') . "] [{$q['type']}] [{$q['cat']}] {$q['r']}\n";
        }
        if (!empty($fixed['keywords'])) $msg .= "\nKEYWORDS ALREADY LISTED. Use exactly these in STEP 3: " . implode('; ', $fixed['keywords']) . "\n";
    }
    return $msg;
}

/**
 * $mustKeep refuses a reply that changed the number of requirements it was given.
 * Reads one reply into ['limited', 'reqs' => [{r, must, type, cat}], 'keywords' => [..], 'grades' => [n => [[g, evidence], ..]], 'has' => [n => [keyword, ..]]],
 * where n is the resume's position. Null when the reply cannot be used.
 */
function depth_parse(string $text, int $n, ?array $fixed, bool $mustKeep = false): ?array
{
    $d = extract_json($text, '{', '}');
    if (!is_array($d) || !is_array($d['reqs'] ?? null)) return null;
    $keepFixed = $fixed && !empty($fixed['reqs']) && count($fixed['reqs']) === count($d['reqs']);
    // When only some resumes are graded, the list must stay as stored or the other resumes' grades would no longer line up.
    if ($mustKeep && !$keepFixed) return null;
    $reqs = [];
    $grades = array_fill(0, $n, []);
    foreach (array_slice(array_values($d['reqs']), 0, 14) as $i => $q) {
        if (!is_array($q) || !is_string($q['r'] ?? null) || trim($q['r']) === '' || !is_array($q['g'] ?? null)) return null;
        $type = in_array($q['type'] ?? '', REQ_TYPES, true) ? $q['type'] : 'other';
        $reqs[] = $keepFixed ? $fixed['reqs'][$i]
            : ['r' => cut(trim($q['r']), 160), 'must' => !empty($q['must']), 'type' => $type, 'cat' => cat_label($q['cat'] ?? '') ?: $type];
        for ($k = 0; $k < $n; $k++) {
            $g = $q['g']['R' . ($k + 1)] ?? null;
            $letter = strtoupper(substr(is_array($g) ? (string) ($g[0] ?? '') : (string) $g, 0, 1));
            if (!isset(GRADE_VALUE[$letter])) return null; // a requirement without a grade for every resume cannot be scored
            $grades[$k][] = [$letter, $letter === 'X' ? '' : cut(trim(is_array($g) && is_string($g[1] ?? null) ? $g[1] : ''), 140)];
        }
    }
    $keywords = [];
    $has = array_fill(0, $n, []);
    $known = $keepFixed ? array_map('mb_strtolower', (array) ($fixed['keywords'] ?? [])) : null;
    foreach (array_slice(array_values((array) ($d['keywords'] ?? [])), 0, 15) as $kw) {
        if (!is_array($kw) || !is_string($kw['k'] ?? null) || trim($kw['k']) === '') continue;
        $term = cut(trim($kw['k']), 50);
        if ($known !== null) { // keep the stored spelling, and only the stored terms
            $at = array_search(mb_strtolower($term), $known, true);
            if ($at === false) continue;
            $term = $fixed['keywords'][$at];
        }
        if (in_array($term, $keywords, true)) continue;
        $keywords[] = $term;
        for ($k = 0; $k < $n; $k++) if (in_array('R' . ($k + 1), (array) ($kw['in'] ?? []), true)) $has[$k][] = $term;
    }
    if ($known !== null) $keywords = array_values((array) $fixed['keywords']);
    return ['limited' => !empty($d['limited']), 'reqs' => $reqs, 'keywords' => $keywords, 'grades' => $grades, 'has' => $has];
}

/** Depth score for one resume: must-haves count double; shown 1, named only 0.4, nothing 0. */
function depth_score_of(array $reqs, array $grades): ?int
{
    $sum = 0.0;
    $max = 0.0;
    foreach ($reqs as $i => $q) {
        $w = !empty($q['must']) ? 2.0 : 1.0;
        $max += $w;
        $sum += $w * (GRADE_VALUE[$grades[$i][0] ?? 'X'] ?? 0.0);
    }
    return $max > 0 ? (int) round(100 * $sum / $max) : null;
}

/** The facts the tagging rules need, from a stored job. */
function job_facts(array $job): array
{
    $reasons = implode(' ', arr($job['reasons'] ?? '[]'));
    return ['is_job' => (int) ($job['is_job'] ?? 0), 'working_days' => $job['working_days'] ?? 'unknown', 'exp_min' => $job['exp_min'] ?? null,
        'exp_max' => $job['exp_max'] ?? null, 'location_class' => $job['location_class'] ?? 'unknown', 'location_text' => $job['location_text'] ?? '',
        'jd_detail' => $job['jd_detail'] ?? 'full', 'role_fit' => ($job['role_fit'] ?? '') ?: (str_contains($reasons, '~ different title') ? 'adjacent' : '')];
}

/** True when no resume can make this job fit: not a job, closed, or turned down by a hard rule (6-day week, experience, location). */
function job_hard_reject(array $job, array $prefs): bool
{
    if (empty($job['is_job'])) return true;
    if (str_contains((string) ($job['reasons'] ?? ''), 'looks closed')) return true;
    return tag_job(job_facts($job) + ['match_score' => 100], $prefs)[2];
}

/**
 * The resumes one job still has to be graded against: all of them for a first check, and afterwards only the ones
 * changed or added since, so grades of a resume that did not change stay exactly as they were.
 */
function depth_needed(array $job, array $resumes): array
{
    $d = json_decode((string) ($job['depth_reqs'] ?? ''), true);
    if (!is_array($d) || empty($d['reqs'])) return $resumes;
    $rows = depth_rows($job['id'], $resumes);
    $stale = array_values(array_filter($resumes, fn($r) => !isset($rows[$r['id']]) || (int) $rows[$r['id']]['resume_version'] !== (int) $r['version']));
    return $stale ?: $resumes;
}

/**
 * True when the first pass found the work itself to be a different kind of role from the candidate's (a developer or sales job
 * for a product manager). Such jobs get no depth check of their own accord and a check run by hand does not re-tag them:
 * a short post can match on years and location alone, and their requirements would drown the real gaps in Insights.
 */
function job_other_role(array $job, array $prefs = []): bool
{
    if (($job['role_fit'] ?? '') === 'different') return true;
    $reasons = (string) ($job['reasons'] ?? '');
    if (str_contains($reasons, '✗ different kind of role') || str_contains($reasons, '✗ title')) return true;
    // Jobs read before the first pass recorded the kind of role: one it scored far below the bar is treated the same way.
    return empty($job['role_fit']) && str_contains($reasons, '✗ match') && isset($job['match_score'])
        && (int) $job['match_score'] < (int) ($prefs['min_match'] ?? 50) - 15;
}

/** Stores one job's graded requirements for the resumes just graded ($graded) and works out its scores, best resume and tag from all of them. */
function save_depth(array $job, array $user, array $resumes, array $p, ?array $graded = null): void
{
    $graded ??= $resumes;
    $pdo = db();
    $job['depth_reqs'] = json_encode(['limited' => $p['limited'], 'reqs' => $p['reqs'], 'keywords' => $p['keywords']], JSON_UNESCAPED_UNICODE);
    $pdo->prepare('UPDATE jobs2 SET depth_reqs = ? WHERE id = ?')->execute([$job['depth_reqs'], $job['id']]);
    foreach ($graded as $k => $r) {
        $id = sha1($job['id'] . '|' . $r['id'] . '|' . $r['version']);
        $missing = array_values(array_diff($p['keywords'], $p['has'][$k]));
        $kw = $p['keywords'] ? (int) round(100 * count($p['has'][$k]) / count($p['keywords'])) : null;
        $pdo->prepare('DELETE FROM depth_grades WHERE id = ?')->execute([$id]);
        $pdo->prepare('INSERT INTO depth_grades (id, job_id, user_id, resume_id, resume_version, depth_score, kw_score, grades, missing_kw, graded_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $job['id'], $user['id'], $r['id'], (int) $r['version'], depth_score_of($p['reqs'], $p['grades'][$k]), $kw,
                json_encode($p['grades'][$k], JSON_UNESCAPED_UNICODE), json_encode($missing, JSON_UNESCAPED_UNICODE), now()]);
    }
    // Labels the check had to invent join the user's list, so the next job reuses them.
    $cats = json_decode((string) meta_get('cats:' . $user['id']), true);
    $cats = is_array($cats) ? $cats : [];
    $added = false;
    foreach ($p['reqs'] as $q) if (!in_array($q['cat'], $cats, true) && count($cats) < 90) { $cats[] = $q['cat']; $added = true; }
    if ($added) meta_put('cats:' . $user['id'], json_encode($cats, JSON_UNESCAPED_UNICODE));
    depth_summarise($job, $user, $resumes);
}

/** The newest stored grades of one job for each of the user's present resumes, keyed by resume id. */
function depth_rows(string $jobId, array $resumes): array
{
    $st = db()->prepare('SELECT * FROM depth_grades WHERE job_id = ? ORDER BY resume_version DESC');
    $st->execute([$jobId]);
    $now = array_column($resumes, null, 'id');
    $out = [];
    foreach ($st->fetchAll() as $row) if (isset($now[$row['resume_id']]) && !isset($out[$row['resume_id']])) $out[$row['resume_id']] = $row;
    return $out;
}

/**
 * Writes the job's summary from its stored grades, with no AI call: score per resume, the resume to apply with, and the tag.
 * The tag follows the best resume's depth score; hard rules keep their say.
 */
function depth_summarise(array $job, array $user, array $resumes): void
{
    $rows = depth_rows($job['id'], $resumes);
    $pdo = db();
    if (!$rows) {
        $pdo->prepare('UPDATE jobs2 SET depth_state = NULL, depth_score = NULL, kw_score = NULL, depth_scores = NULL, apply_resume = NULL WHERE id = ? AND depth_state = 1')->execute([$job['id']]);
        return;
    }
    $scores = [];
    $best = null;
    foreach ($resumes as $r) {
        $row = $rows[$r['id']] ?? null;
        if (!$row || $row['depth_score'] === null) continue;
        $s = ['d' => (int) $row['depth_score'], 'k' => $row['kw_score'] === null ? null : (int) $row['kw_score'], 'v' => (int) $row['resume_version']];
        $scores[$r['id']] = $s;
        $rank = [$s['d'], $s['k'] ?? -1, (int) $r['is_main']];
        if ($best === null || $rank > $best[1]) $best = [$r['id'], $rank];
    }
    if ($best === null) { // nothing in the text to grade
        $pdo->prepare('UPDATE jobs2 SET depth_state = 3, depth_score = NULL, kw_score = NULL, depth_scores = NULL, apply_resume = NULL, depth_at = ? WHERE id = ?')->execute([now(), $job['id']]);
        return;
    }
    $top = $scores[$best[0]];
    $pdo->prepare('UPDATE jobs2 SET depth_state = 1, depth_score = ?, kw_score = ?, depth_scores = ?, apply_resume = ?, depth_at = ? WHERE id = ?')
        ->execute([$top['d'], $top['k'], json_encode($scores), $best[0], now(), $job['id']]);
    if (job_hard_reject($job, $user['prefs']) || job_other_role($job, $user['prefs'])) return;
    [$tag, $reasons] = tag_job(job_facts($job) + ['match_score' => $top['d'], 'score_label' => 'depth'], $user['prefs']);
    // A listing card or short post states few requirements, and those are easy to meet: a high score there says less. It cannot be a best fit.
    if (!empty(json_decode((string) ($job['depth_reqs'] ?? ''), true)['limited']) && $tag !== 'not_fit') {
        if ($tag === 'best_fit') $tag = 'close_fit';
        $reasons[] = '? limited description: graded on a short post or listing card';
    }
    $pdo->prepare('UPDATE jobs2 SET tag = ?, reasons = ?, updated_at = ? WHERE id = ?')->execute([$tag, json_encode($reasons, JSON_UNESCAPED_UNICODE), now(), $job['id']]);
}

/** Re-works every graded job's summary from stored grades, after a resume was removed. No AI call. */
function depth_refresh_user(array $user): void
{
    $resumes = resumes_of($user['id']);
    $st = db()->prepare('SELECT * FROM jobs2 WHERE user_id = ? AND depth_state = 1');
    $st->execute([$user['id']]);
    foreach ($st->fetchAll() as $job) depth_summarise($job, $user, $resumes);
}

function depth_count(?string $userId = null): int
{
    $sql = 'SELECT COUNT(*) FROM jobs2 WHERE depth_state IN (0, 2) AND ai_done = 1 AND is_job = 1';
    if ($userId === null) return (int) db()->query($sql)->fetchColumn();
    $st = db()->prepare($sql . ' AND user_id = ?');
    $st->execute([$userId]);
    return (int) $st->fetchColumn();
}

/** Runs the calls for some of one user's jobs at the same time. Returns [job id => [data, error]]. */
function depth_calls(array $system, array $jobs, array $cats): array
{
    $mh = curl_multi_init();
    $handles = [];
    foreach ($jobs as $job) {
        $fixed = json_decode((string) ($job['depth_reqs'] ?? ''), true);
        $payload = ai_payload($system, depth_user_msg($job, $cats, is_array($fixed) ? $fixed : null), 8000, null, model_for('depth'));
        // The model thinks before answering by default, and that thinking is billed as output: on real jobs it tripled the cost of a check
        // (measured 9 Dec 2026: about 6 cents a job at the default, about 2 at "medium", with the same findings). config.php can set 'depth_effort'.
        $effort = (string) (cfg()['depth_effort'] ?? 'medium');
        if ($effort !== '') $payload['output_config'] = ['effort' => $effort];
        $handles[$job['id']] = ai_handle($payload);
        curl_multi_add_handle($mh, $handles[$job['id']]);
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1.0);
    } while ($running && $status === CURLM_OK);
    $out = [];
    foreach ($handles as $id => $ch) {
        $out[$id] = ai_decode(curl_multi_getcontent($ch), (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), curl_error($ch));
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $out;
}

/**
 * Grades waiting jobs: claims up to $max (newest first), one AI call per job with all of the user's resumes, saves the results.
 * $userId limits it to one user; $jobId to one job. Returns ['graded' => n, 'remaining' => n, 'error' => ?string].
 */
function depth_pending(?string $userId = null, int $max = 6, ?string $jobId = null): array
{
    $pdo = db();
    $pdo->prepare('UPDATE jobs2 SET depth_state = 0 WHERE depth_state = 2 AND depth_claimed < ?')->execute([gmdate('Y-m-d H:i:s', time() - 600)]);
    $where = 'depth_state = 0 AND ai_done = 1 AND is_job = 1';
    $args = [];
    if ($userId !== null) { $where .= ' AND user_id = ?'; $args[] = $userId; }
    if ($jobId !== null) { $where .= ' AND id = ?'; $args[] = $jobId; }
    $st = $pdo->prepare("SELECT * FROM jobs2 WHERE $where ORDER BY captured_at DESC LIMIT " . ($max * 4));
    $st->execute($args);
    $claim = $pdo->prepare('UPDATE jobs2 SET depth_state = 2, depth_claimed = ? WHERE id = ? AND depth_state = 0');
    $users = [];
    $byUser = [];
    $n = 0;
    foreach ($st->fetchAll() as $row) {
        if ($n >= $max) break;
        $u = $row['user_id'];
        if (!array_key_exists($u, $users)) {
            $who = user_by('id', $u);
            $res = $who && $who['status'] === 'active' && !over_cap($who) ? resumes_of($u) : [];
            $users[$u] = $res ? [$who, $res] : null;
        }
        if (!$users[$u]) continue;
        $claim->execute([now(), $row['id']]);
        if ($claim->rowCount() !== 1) continue; // another run took it
        $byUser[$u][] = $row;
        $n++;
    }
    if (!$n) return ['graded' => 0, 'remaining' => depth_count($userId), 'error' => null];

    $graded = 0;
    $error = null;
    foreach ($byUser as $u => $jobs) {
        [$who, $resumes] = $users[$u];
        $release = fn(array $rows) => array_map(fn($j) => db()->prepare('UPDATE jobs2 SET depth_state = 0 WHERE id = ?')->execute([$j['id']]), $rows);
        try {
            $cats = depth_categories($who);
        } catch (Throwable $e) {
            $error = $e->getMessage();
            $release($jobs);
            continue;
        }
        // Jobs that need the same resumes graded share one set of instructions.
        $groups = [];
        foreach ($jobs as $job) {
            $need = depth_needed($job, $resumes);
            $groups[implode(',', array_column($need, 'id'))][] = [$job, $need];
        }
        foreach ($groups as $group) {
            $need = $group[0][1];
            $rows = array_column($group, 0);
            $system = depth_system($need);
            // The first call stores the instructions and resumes in the prompt cache; the rest, sent together, read them at a tenth of the price.
            $results = depth_calls($system, array_slice($rows, 0, 1), $cats);
            if (count($rows) > 1 && empty($results[$rows[0]['id']][1])) $results += depth_calls($system, array_slice($rows, 1), $cats);
            foreach ($rows as $job) {
                [$data, $err] = $results[$job['id']] ?? [null, 'not sent: the call before it failed'];
                if ($err) {
                    // The call itself failed (key, model, network): leave the job waiting so it is tried again.
                    $error = $err;
                    @file_put_contents(cfg()['_dir'] . '/last-ai-error.txt', now() . " [depth] $err\n");
                    $release([$job]);
                    continue;
                }
                log_usage($who['id'], 'depth', $data);
                $fixed = json_decode((string) ($job['depth_reqs'] ?? ''), true);
                $parsed = depth_parse(ai_text($data), count($need), is_array($fixed) ? $fixed : null, count($need) < count($resumes));
                if ($parsed === null) {
                    try { meta_put('last_depth_raw', cut(ai_text($data), 6000)); } catch (Throwable $e) {}
                    db()->prepare('UPDATE jobs2 SET depth_tries = depth_tries + 1, depth_state = CASE WHEN depth_tries >= 2 THEN -1 ELSE 0 END WHERE id = ?')->execute([$job['id']]);
                    continue;
                }
                save_depth($job, $who, $resumes, $parsed, $need);
                $graded++;
            }
        }
    }
    return ['graded' => $graded, 'remaining' => depth_count($userId), 'error' => $error];
}

// ---------- Re-check ----------
/** What one depth check has cost this user lately, in USD. */
function depth_cost(string $userId): float
{
    $st = db()->prepare("SELECT cost FROM usage_log WHERE user_id = ? AND kind = 'depth' AND tokens_out > 600 ORDER BY at DESC LIMIT 40");
    $st->execute([$userId]);
    $costs = array_map('floatval', array_column($st->fetchAll(), 'cost'));
    return count($costs) >= 5 ? array_sum($costs) / count($costs) : DEPTH_DEFAULT_COST;
}

/**
 * Open jobs whose grades are missing or were made with an older version of the user's resumes. $all also takes fit jobs
 * past the age limit and ones already applied to. Returns the job ids; nothing is changed.
 */
function recheck_ids(array $user, bool $all = false): array
{
    $resumes = resumes_of($user['id']);
    if (!$resumes) return [];
    $want = [];
    foreach ($resumes as $r) $want[$r['id']] = (int) $r['version'];
    $st = db()->prepare("SELECT id, is_job, tag, status, source, posted_ago, captured_at, reasons, working_days, exp_min, exp_max, location_class, location_text, jd_detail, role_fit,
        match_score, depth_state, depth_scores FROM jobs2 WHERE user_id = ? AND ai_done = 1 AND is_job = 1 AND dup_of IS NULL AND (depth_state IS NULL OR depth_state IN (1, 3, -1))");
    $st->execute([$user['id']]);
    $ids = [];
    foreach ($st->fetchAll() as $j) {
        $fit = in_array($j['tag'], ['best_fit', 'close_fit', 'maybe_fit'], true);
        if ($all) {
            if (!$fit && in_array($j['status'], ['new', 'skipped'], true)) continue;
        } else {
            if (!in_array($j['status'], ['new', 'to_apply'], true)) continue;
            if ($j['status'] === 'new' && too_old($j['posted_ago'], $j['captured_at'], $user['prefs'], $j['source'])) continue;
        }
        if (job_hard_reject($j, $user['prefs']) || job_other_role($j, $user['prefs'])) continue;
        $have = [];
        foreach ((array) json_decode((string) $j['depth_scores'], true) as $rid => $s) $have[$rid] = (int) ($s['v'] ?? 0);
        if ((int) $j['depth_state'] === 3 && $j['depth_state'] !== null && !$all) continue; // nothing to grade in that text
        if ((int) $j['depth_state'] === 1 && $have == $want) continue;                      // already graded with these resumes
        $ids[] = $j['id'];
    }
    return $ids;
}

/** Puts jobs in the queue for grading. Stored requirements are kept, so a re-check grades the same list. */
function queue_depth(string $userId, array $ids): int
{
    $up = db()->prepare('UPDATE jobs2 SET depth_state = 0, depth_tries = 0 WHERE id = ? AND user_id = ?');
    foreach ($ids as $id) $up->execute([$id, $userId]);
    return count($ids);
}

/** Everything the job view shows about one job's depth check. */
function depth_view(array $job, array $resumes): ?array
{
    $d = json_decode((string) ($job['depth_reqs'] ?? ''), true);
    if (!is_array($d) || empty($d['reqs'])) return null;
    $rows = depth_rows($job['id'], $resumes);
    $out = ['limited' => !empty($d['limited']), 'reqs' => $d['reqs'], 'keywords' => $d['keywords'] ?? [], 'at' => $job['depth_at'] ?? null, 'resumes' => []];
    foreach ($resumes as $r) {
        $row = $rows[$r['id']] ?? null;
        if (!$row) continue;
        $grades = json_decode((string) $row['grades'], true);
        if (!is_array($grades) || count($grades) !== count($d['reqs'])) continue;
        $out['resumes'][] = ['id' => $r['id'], 'name' => $r['name'], 'depth' => $row['depth_score'] === null ? null : (int) $row['depth_score'],
            'kw' => $row['kw_score'] === null ? null : (int) $row['kw_score'], 'graded_version' => (int) $row['resume_version'], 'version' => (int) $r['version'],
            'grades' => $grades, 'missing' => arr($row['missing_kw'])];
    }
    return $out['resumes'] ? $out : null;
}
