<?php
// Job sources outside LinkedIn: AI web search and company career boards.
declare(strict_types=1);
require_once __DIR__ . '/ai.php';

/** Fetches a public web page. Refuses private or local addresses. */
function safe_fetch(string $url, int $timeout = 12, int $maxBytes = 1500000): string
{
    $parts = parse_url($url);
    if (!$parts || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || empty($parts['host'])) return '';
    $ips = @gethostbynamel($parts['host']) ?: [];
    if (!$ips) return '';
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return '';
    }
    $ch = curl_init($url);
    $buf = '';
    curl_setopt_array($ch, [
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; JobDashboard/2.0)', CURLOPT_HTTPHEADER => ['Accept: text/html,application/json'],
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buf, $maxBytes) {
            $buf .= $chunk;
            return strlen($buf) > $maxBytes ? 0 : strlen($chunk);
        },
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $GLOBALS['last_fetch_code'] = $code;
    return $code >= 200 && $code < 300 ? $buf : '';
}

function html_to_text(string $html): string
{
    $html = preg_replace('~<(script|style|noscript|svg|nav|footer|header)\b.*?</\1>~is', ' ', $html) ?? $html;
    $html = preg_replace('~<(br|/p|/div|/li|/h[1-6]|/tr)\b[^>]*>~i', "\n", $html) ?? $html;
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/[ \t\x{00a0}]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/\s*\n\s*/', "\n", $text) ?? $text;
    return trim($text);
}

function add_job(array $user, string $key, string $source, array $j): bool
{
    if (too_old((string) ($j['posted'] ?? ''), now(), $user['prefs'], $source)) return false; // freshness rule
    $id = sha1($user['id'] . '|' . $key);
    $pdo = db();
    $has = $pdo->prepare('SELECT 1 FROM jobs2 WHERE id = ?');
    $has->execute([$id]);
    if ($has->fetchColumn()) return false;
    $pdo->prepare('INSERT INTO jobs2 (id, user_id, post_id, url, author, posted_ago, post_text, emails, phones, links, job_links, source, job_score, captured_at, updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([
        $id, $user['id'], cut($key, 190), cut($j['url'] ?? '', 2000), cut($j['company'] ?? '', 250), cut($j['posted'] ?? '', 40),
        cut($j['text'] ?? '', 12000), '[]', '[]', '[]', '[]', $source, 0, now(), now(),
    ]);
    return true;
}

/** Openings already saved from the web and company pages in the last month, so a new search is told to look for others. */
function known_openings(array $user, int $max = 60): string
{
    $st = db()->prepare("SELECT role, company, author, post_text FROM jobs2 WHERE user_id = ? AND source IN ('web', 'careers', 'target') AND captured_at >= ?
        ORDER BY captured_at DESC LIMIT " . max(1, min(120, $max)));
    $st->execute([$user['id'], gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
    $lines = [];
    foreach ($st->fetchAll() as $r) {
        $role = trim((string) $r['role']) ?: trim((string) strtok((string) $r['post_text'], "\n"));
        $company = trim((string) $r['company']) ?: trim((string) $r['author']);
        if ($role !== '' && $company !== '') $lines[mb_strtolower("$company|$role")] = '- ' . cut($company, 60) . ': ' . cut($role, 90);
    }
    return implode("\n", $lines);
}

/**
 * AI web search for recent openings, run when the user presses "Search the web".
 * Two searches run side by side on the strongest model: one for the candidate's own kind of role, one for differently
 * titled roles their skills transfer to. Both are told what is already saved. Returns the number of new jobs added;
 * what happened to every opening found is left in $GLOBALS['web_log'] for the run log.
 */
function websearch_jobs(array $user): int
{
    $p = $user['prefs'];
    $where = implode(', ', array_merge($p['locations_preferred'], $p['locations_ok'])) ?: $p['country'];
    if (!empty($p['remote_ok'])) $where .= ', or fully remote for people in ' . $p['country'];
    $days = (int) ceil(max_age_for($p, 'web')) ?: 14;
    $known = known_openings($user);
    $system = "You find current job openings for one job seeker using web search. Only report openings you saw in search results, with their real URLs. Never invent a job or a link.";
    $roles = array_filter((array) ($p['roles'] ?? []), 'is_string');
    $adjacent = array_filter((array) ($p['roles_adjacent'] ?? []), 'is_string');
    $focus = [
        'own' => "Find openings for the kind of role the candidate holds now or has held. "
            . ($roles ? 'They are looking for: ' . implode(', ', $roles) . '. Use these titles and close variants of them.'
                : 'Work out from the resume which job titles those are, and use them and close variants of them.'),
        'adjacent' => "Find openings with a DIFFERENT title that this person's skills transfer to and that they could grow into. "
            . ($adjacent ? 'They are open to: ' . implode(', ', $adjacent) . '. Add others the resume supports.' : 'Work out from the resume which those are.')
            . " Report a role only when most of its work is covered by skills the resume shows. Do not report roles with the candidate's own current title; another search covers those.",
    ];
    $asks = [];
    foreach ($focus as $what) {
        $asks[] = candidate_block($user) . "\n\nLocations: $where\nExperience range the candidate applies to: {$p['exp_min']} to {$p['exp_max']} years\nToday: " . gmdate('Y-m-d') . "\n\n"
            . "TASK\n$what\nJudge by the work described, not only the job title.\n\n"
            . "HOW TO SEARCH\nYou have 5 searches. Make every one different: another role name, another city, another site. Company job pages are indexed under "
            . "applicant-tracking sites, so name the site in the query, in forms such as \"<role> <city> greenhouse\", \"lever <city> <role>\", "
            . "\"ashby remote <country> <role>\", \"myworkdayjobs <city> <role>\", \"<role> smartrecruiters <city>\", \"darwinbox careers <role>\", \"keka careers <role>\", "
            . "\"zohorecruit <role>\", or \"<role> <city> careers apply\", with the candidate's own role names and locations in place of <role>, <city> and <country>. "
            . "When a city goes by two names (Gurgaon and Gurugram, Bangalore and Bengaluru), try both. Prefer results that look recently posted.\n\n"
            . "WHAT TO REPORT\nReport an opening ONLY if the result is the company's own careers page or an applicant-tracking page for one specific job "
            . "(greenhouse, lever, ashby, workday, smartrecruiters, darwinbox, keka and similar). "
            . "Do not report job-board or aggregator listings, search-result pages, or pages listing many jobs. Leave out anything whose location does not match, "
            . "anything whose minimum experience is above {$p['exp_max']} years, and anything the page shows as posted more than $days days ago.\n\n"
            . ($known !== '' ? "ALREADY SAVED. Do not report these again; look for others:\n$known\n\n" : '')
            . "Return up to 8 openings, best match first, each in this exact form, and nothing else:\n<job>\ntitle: \ncompany: \nlocation: \nposted: (a date or \"3 days ago\" if the page shows it, otherwise the single word unknown)\nurl: \nabout: (2-4 sentences on responsibilities and requirements, from the page)\n</job>";
    }
    $tools = [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 5, 'blocked_domains' => ['linkedin.com', 'naukri.com', 'jooble.org', 'jobsfrontrunner.com', 'talent.com', 'jobrapido.com', 'simplyhired.co.in', 'glassdoor.co.in', 'indeed.com']]];
    $log = ['model' => model_for('jobsearch'), 'found' => 0, 'added' => 0, 'dup' => 0, 'old' => 0, 'closed' => 0, 'board' => 0, 'bad' => 0, 'late' => 0, 'days' => $days, 'items' => [], 'note' => ''];
    try {
        $replies = claude_many($user, 'jobsearch', $system, $asks, 16000, $tools);
    } catch (CapReached $e) {
        throw $e;
    } catch (Throwable $e) {
        // The strongest model is not available on every key: fall back to the main model so the search still runs.
        $log['note'] = 'The search model failed (' . cut($e->getMessage(), 120) . '), so this run used ' . ai_model() . '.';
        $log['model'] = ai_model();
        $replies = claude_many($user, 'jobsearch', $system, $asks, 16000, $tools, ai_model());
    }
    $GLOBALS['found_deadline'] = time() + 150; // reading each job page takes time; stop before the request is cut off
    foreach ($replies as $raw) {
        store_found($user, $raw, 'web', 8);
        foreach ($GLOBALS['found_log'] ?? [] as $k => $v) {
            if ($k === 'items') $log['items'] = array_slice(array_merge($log['items'], $v), 0, 24);
            else $log[$k] += $v;
        }
    }
    unset($GLOBALS['found_deadline']);
    $GLOBALS['web_log'] = $log;
    return $log['added'];
}

/** Saves the <job> blocks from a search reply. Returns [number added, company names seen]. */
/** Pulls the description out of a schema.org JobPosting block, which most careers pages embed for search engines. */
function jsonld_description(string $html): string
{
    if (!preg_match_all('~<script[^>]+application/ld\+json[^>]*>(.*?)</script>~is', $html, $m)) return '';
    foreach ($m[1] as $block) {
        $data = json_decode(html_entity_decode(trim($block), ENT_QUOTES | ENT_HTML5, 'UTF-8'), true) ?? json_decode(trim($block), true);
        if (!is_array($data)) continue;
        $stack = [$data];
        while ($stack) {
            $node = array_pop($stack);
            if (!is_array($node)) continue;
            $type = $node['@type'] ?? '';
            if (($type === 'JobPosting' || (is_array($type) && in_array('JobPosting', $type, true))) && !empty($node['description']) && is_string($node['description'])) {
                $extra = '';
                foreach (['qualifications', 'responsibilities', 'skills', 'experienceRequirements', 'educationRequirements'] as $k) {
                    if (!empty($node[$k]) && is_string($node[$k])) $extra .= "\n" . ucfirst($k) . ': ' . $node[$k];
                }
                return html_to_text(html_entity_decode($node['description'], ENT_QUOTES | ENT_HTML5, 'UTF-8') . $extra);
            }
            foreach ($node as $v) if (is_array($v)) $stack[] = $v;
        }
    }
    return '';
}

/**
 * The full description for one job link, read from the company's own page.
 * Uses the applicant-tracking system's public data where there is one (Lever, Greenhouse, Ashby, Workday),
 * otherwise the page's embedded job data or its main text. Returns '' when nothing usable can be read.
 */
function job_description(string $url): string
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $path = (string) parse_url($url, PHP_URL_PATH);
    $text = '';
    $GLOBALS['jd_gone'] = false; // set when the posting's own page says it no longer exists
    $GLOBALS['last_fetch_code'] = 0;
    $gone = fn() => in_array($GLOBALS['last_fetch_code'] ?? 0, [404, 410], true);
    if ($host === 'jobs.lever.co' && preg_match('~^/([^/]+)/([0-9a-f-]{20,})~i', $path, $m)) {
        $j = json_decode(safe_fetch("https://api.lever.co/v0/postings/$m[1]/$m[2]", 15), true);
        if (is_array($j) && !empty($j['text'])) {
            $text = (string) ($j['descriptionPlain'] ?? '');
            foreach ((array) ($j['lists'] ?? []) as $l) $text .= "\n\n" . ($l['text'] ?? '') . "\n" . html_to_text((string) ($l['content'] ?? ''));
            $text .= "\n\n" . (string) ($j['additionalPlain'] ?? '');
        }
    } elseif (str_ends_with($host, 'greenhouse.io') && preg_match('~^/(?:embed/job_app\?for=)?([^/]+)/jobs/(\d+)~', $path, $m)) {
        $j = json_decode(safe_fetch("https://boards-api.greenhouse.io/v1/boards/$m[1]/jobs/$m[2]", 15), true);
        if (is_array($j) && !empty($j['content'])) $text = html_to_text(html_entity_decode((string) $j['content'], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    } elseif ($host === 'jobs.ashbyhq.com' && preg_match('~^/([^/]+)/([0-9a-f-]{20,})~i', $path, $m)) {
        $data = json_decode(safe_fetch('https://api.ashbyhq.com/posting-api/job-board/' . rawurlencode(urldecode($m[1])), 20, 12000000), true);
        foreach ((array) ($data['jobs'] ?? []) as $j) {
            if (($j['id'] ?? '') === $m[2] || str_contains((string) ($j['jobUrl'] ?? ''), $m[2])) { $text = (string) ($j['descriptionPlain'] ?? ''); break; }
        }
    } elseif (preg_match('~^([a-z0-9-]+)\.wd\d+\.myworkdayjobs\.com$~', $host, $h) && preg_match('~^/(?:[a-z]{2}-[A-Z]{2}/)?([^/]+)(/job/.+)$~', $path, $m)) {
        $j = json_decode(safe_fetch("https://$host/wday/cxs/$h[1]/$m[1]$m[2]", 15), true);
        if (is_array($j) && !empty($j['jobPostingInfo']['jobDescription'])) $text = html_to_text((string) $j['jobPostingInfo']['jobDescription']);
    }
    $text = trim($text);
    if (mb_strlen($text) >= 400) return cut($text, 9000);
    $apiGone = $gone() && preg_match('~lever\.co$|greenhouse\.io$~', $host);

    $html = safe_fetch($url, 12);
    if ($html === '') { $GLOBALS['jd_gone'] = $gone() || $apiGone; return ''; }
    if ($apiGone) { $GLOBALS['jd_gone'] = true; return ''; } // the board still loads, but this posting is no longer on it
    $ld = jsonld_description($html);
    if (mb_strlen($ld) >= 400) return cut($ld, 9000);
    // Plain page text counts only when it reads like a job description, and from where that part starts.
    $page = html_to_text($html);
    if (mb_strlen($page) < 800 || !preg_match_all('~responsibilit|requirement|qualification|what you.ll|what you will|about the role|key skills|must have|years of experience~i', $page, $hits, PREG_OFFSET_CAPTURE) || count($hits[0]) < 2) return '';
    $start = max(0, $hits[0][0][1] - 1500);
    return cut(ltrim(substr($page, $start)), 9000);
}

/** Last resort for a page that cannot be read directly: a web search for the same posting. */
function jd_from_search(array $user, string $title, string $company, string $url): string
{
    try {
        $raw = claude($user, 'lookup', 'You find the text of one specific job posting on the web. Report only what the search results say. Never invent requirements.',
            "Job: $title\nCompany: $company\nPosting link: $url\n\nSearch for this exact posting. If you find its description, return the responsibilities and the requirements "
            . "(experience, skills, education) as the posting states them, in up to 250 words, inside <jd></jd>. If you cannot find this posting's description, return <jd>none</jd>.",
            4000, [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 2]]);
    } catch (CapReached $e) {
        throw $e;
    } catch (Throwable $e) {
        return '';
    }
    $jd = trim(tag_of($raw, 'jd'));
    return mb_strlen($jd) >= 250 && strtolower($jd) !== 'none' ? cut($jd, 4000) : '';
}

const JD_FULL = "JOB DESCRIPTION SOURCE: the company's own job page (full text)";
const JD_SEARCH = 'JOB DESCRIPTION SOURCE: found by web search, because the job page could not be read directly';
const JD_NONE = 'JOB DESCRIPTION SOURCE: none. The job page could not be read, so only this short summary is known';

/** The text stored for a job found on the web: its header, where the description came from, and the description. */
function job_text(array $user, array $f): ?string
{
    $head = "{$f['title']}\nCompany: {$f['company']}\nLocation: {$f['location']}\nPosted: {$f['posted']}\n\n";
    $jd = job_description($f['url']);
    if ($jd !== '') return $head . JD_FULL . "\n\n" . $jd;
    if (!empty($GLOBALS['jd_gone'])) return null; // the posting has been taken down
    $jd = jd_from_search($user, $f['title'], $f['company'], $f['url']);
    if ($jd !== '') return $head . JD_SEARCH . "\n\n" . $jd;
    return $head . JD_NONE . ":\n\n" . $f['about'];
}

/**
 * Re-reads the description of web and target-company jobs saved before descriptions were fetched properly,
 * and sends them back to be matched again. Returns counts by where the description came from.
 */
function reread_descriptions(array $user, int $n = 6): array
{
    $pdo = db();
    $cond = "user_id = ? AND source IN ('web', 'target') AND dup_of IS NULL AND url <> '' AND status IN ('new', 'to_apply')
        AND post_text NOT LIKE '%SOURCE: the company%' AND post_text NOT LIKE '%[link checked]%'";
    $st = $pdo->prepare("SELECT id, url, post_text FROM jobs2 WHERE $cond ORDER BY captured_at DESC LIMIT " . max(1, min(12, $n)));
    $st->execute([$user['id']]);
    $out = ['full' => 0, 'search' => 0, 'none' => 0, 'closed' => 0, 'left' => 0];
    foreach ($st->fetchAll() as $r) {
        $old = (string) $r['post_text'];
        if (str_contains($old, 'JOB DESCRIPTION SOURCE:')) {
            // Already re-read once: only confirm the posting is still up, and upgrade it if the page can now be read.
            $jd = job_description($r['url']);
            if (!empty($GLOBALS['jd_gone'])) $text = null;
            elseif ($jd !== '') $text = explode('JOB DESCRIPTION SOURCE:', $old, 2)[0] . JD_FULL . "\n\n" . $jd;
            else { db()->prepare('UPDATE jobs2 SET post_text = ? WHERE id = ?')->execute([cut($old . "\n[link checked]", 12000), $r['id']]); $out[str_contains($old, JD_SEARCH) ? 'search' : 'none']++; continue; }
        } else {
            [$head, $body] = array_pad(explode("\n\n", $old, 2), 2, '');
            $f = ['title' => trim((string) strtok($head, "\n")), 'company' => '', 'location' => '', 'posted' => '', 'url' => $r['url'], 'about' => mb_strlen($body) < 900 ? $body : cut($body, 500)];
            foreach (['company', 'location', 'posted'] as $k) if (preg_match('~^' . ucfirst($k) . ':\s*(.*)$~mi', $head, $m)) $f[$k] = trim($m[1]);
            $text = job_text($user, $f);
        }
        if ($text === null) {
            // The posting's own page is gone: take it off the list instead of matching it.
            db()->prepare("UPDATE jobs2 SET ai_done = 1, is_job = 1, tag = 'not_fit', reasons = ?, post_text = ?, updated_at = ? WHERE id = ?")
                ->execute([json_encode(['✗ the job page is gone, so this opening looks closed'], JSON_UNESCAPED_UNICODE), cut($old . "\n[link checked]", 12000), now(), $r['id']]);
            $out['closed']++;
            continue;
        }
        $out[str_contains($text, JD_FULL) ? 'full' : (str_contains($text, JD_SEARCH) ? 'search' : 'none')]++;
        db()->prepare('UPDATE jobs2 SET post_text = ?, ai_done = 0, fit_check = NULL, depth_state = NULL, depth_reqs = NULL, updated_at = ? WHERE id = ?')
            ->execute([cut($text . (str_contains($text, JD_FULL) ? '' : "\n[link checked]"), 12000), now(), $r['id']]);
    }
    $c = db()->prepare("SELECT COUNT(*) FROM jobs2 WHERE $cond");
    $c->execute([$user['id']]);
    $out['left'] = (int) $c->fetchColumn();
    return $out;
}

function store_found(array $user, string $raw, string $source, int $max): array
{
    preg_match_all('~<job>(.*?)</job>~s', $raw, $m);
    $added = 0;
    $companies = [];
    // What happened to each opening in this reply, for the run log.
    $log = ['found' => 0, 'added' => 0, 'dup' => 0, 'old' => 0, 'closed' => 0, 'board' => 0, 'bad' => 0, 'late' => 0, 'items' => []];
    $note = function (string $what, array $f) use (&$log) {
        $log[$what]++;
        $log['items'][] = ['title' => cut($f['title'] ?? '', 90), 'company' => cut($f['company'] ?? '', 60), 'posted' => cut($f['posted'] ?? '', 30), 'result' => $what];
    };
    foreach (array_slice($m[1], 0, $max) as $block) {
        $log['found']++;
        $f = [];
        foreach (['title', 'company', 'location', 'posted', 'url', 'about'] as $k) {
            $f[$k] = preg_match('~^\s*' . $k . ':\s*(.+?)\s*(?=^\s*(?:title|company|location|posted|url|about):|\z)~ims', $block, $mm) ? trim($mm[1]) : '';
        }
        if (!preg_match('~^https?://~i', $f['url']) || $f['title'] === '') { $note('bad', $f); continue; }
        if (preg_match('~(^|\.)(linkedin\.com|naukri\.com|jooble\.org|talent\.com|indeed\.com)$~i', (string) parse_url($f['url'], PHP_URL_HOST))) { $note('board', $f); continue; }
        if (mb_strlen($f['posted']) > 30) $f['posted'] = 'unknown';
        $key = 'web:' . sha1($f['url']);
        $has = db()->prepare('SELECT 1 FROM jobs2 WHERE id = ?');
        $has->execute([sha1($user['id'] . '|' . $key)]);
        $companies[] = mb_strtolower($f['company']);
        if ($has->fetchColumn()) { $note('dup', $f); continue; }
        if (too_old($f['posted'], now(), $user['prefs'], $source)) { $note('old', $f); continue; }
        if (isset($GLOBALS['found_deadline']) && time() > $GLOBALS['found_deadline']) { $note('late', $f); continue; } // left for the next run
        $text = job_text($user, $f); // the real description, so the match is judged against it
        if ($text === null) { $note('closed', $f); continue; } // posting already taken down
        if (add_job($user, $key, $source, ['url' => $f['url'], 'company' => $f['company'], 'posted' => $f['posted'], 'text' => $text])) { $added++; $note('added', $f); }
        else $note('dup', $f);
    }
    $GLOBALS['found_log'] = $log;
    return [$added, $companies];
}

function store_found_jobs(array $user, string $raw, string $source, int $max): int
{
    return store_found($user, $raw, $source, $max)[0];
}

/**
 * Checks the next few companies on the user's target list for openings that fit.
 * Highest priority and longest-unchecked first. Returns ['checked' => [names], 'added' => n].
 */
function targets_jobs(array $user, int $n = 8): array
{
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM targets WHERE user_id = ? ORDER BY CASE WHEN last_checked IS NULL THEN 0 ELSE 1 END, last_checked ASC, priority DESC, name ASC LIMIT ' . max(1, min(12, $n)));
    $st->execute([$user['id']]);
    $batch = $st->fetchAll();
    if (!$batch) return ['checked' => [], 'added' => 0];
    $p = $user['prefs'];
    $where = implode(', ', array_merge($p['locations_preferred'], $p['locations_ok'])) ?: $p['country'];
    if (!empty($p['remote_ok'])) $where .= ', or fully remote for people in ' . $p['country'];
    $own = implode(', ', array_filter((array) ($p['roles'] ?? []), 'is_string'));
    $adj = implode(', ', array_filter((array) ($p['roles_adjacent'] ?? []), 'is_string'));
    $rolesLine = ($own !== '' ? "The candidate is looking for: $own." : '') . ($adj !== '' ? ($own !== '' ? ' ' : '') . "They are also open to: $adj." : '');
    $list = '';
    foreach ($batch as $t) $list .= '- ' . $t['name'] . ($t['info'] ? ' (' . $t['info'] . ')' : '') . "\n";
    $system = "You check specific companies' careers pages for one job seeker using web search. Only report openings you saw in search results, with their real URLs. Never invent a job or a link.";
    $ask = candidate_block($user) . "\n\nLocations: $where\nExperience range the candidate applies to: {$p['exp_min']} to {$p['exp_max']} years\nToday: " . gmdate('Y-m-d') . "\n\n"
        . "COMPANIES TO CHECK:\n$list\n"
        . "For each company, search for its current openings in these locations that this person could do well or grow into, judged by the work described and not by the title. "
        . "A differently titled role counts when most of its work uses skills the resume shows. "
        . ($rolesLine !== '' ? $rolesLine . ' ' : '')
        . "(Search in the form \"<company> careers <city> <role>\"; use the role words the resume supports, including those other titles.) One or two searches per company. "
        . "Report an opening ONLY if the result is that company's own careers site or its applicant-tracking page for one specific job, in a matching location. "
        . "No job boards or aggregators. At most 2 openings per company; skip a company where you find nothing suitable.\n\n"
        . "Return each opening in this exact form:\n<job>\ntitle: \ncompany: (the name exactly as in the list above)\nlocation: \nposted: (a date or \"3 days ago\" if the page shows it, otherwise the single word unknown)\nurl: \nabout: (2-4 sentences on responsibilities and requirements, from the page)\n</job>\n\n"
        . "Then, for EVERY company in the list, one block in this exact form:\n<company>\nname: (exactly as in the list above)\n"
        . "hires_here: (yes if your results show roles at this company in these locations, on any site and under any title, whose work the candidate's skills fit or could grow into; "
        . "no if they show roles here but none the candidate's skills transfer to; unclear if you found nothing either way)\n"
        . "roles: (up to 3 role titles you saw for these locations, comma separated, or the words none seen)\n"
        . "chance: (reach, match or safe: how realistic this company is for this candidate, weighing seniority, domain overlap and how selective it is known to be)\n"
        . "why: (one short sentence giving the main reason for that rating)\n</company>\nNothing else.";
    $tools = [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => count($batch) + 3,
        'blocked_domains' => ['linkedin.com', 'naukri.com', 'jooble.org', 'talent.com', 'jobrapido.com', 'glassdoor.co.in', 'indeed.com']]];
    $raw = claude($user, 'websearch', $system, $ask, 10000, $tools);
    [$added, $companies] = store_found($user, $raw, 'target', 2 * count($batch));
    $pdo = db();
    $upd = $pdo->prepare('UPDATE targets SET last_checked = ?, found = found + ? WHERE id = ?');
    $names = [];
    $note = $pdo->prepare('UPDATE targets SET hires_here = ?, roles_seen = ?, chance = ?, why = ? WHERE id = ?');
    preg_match_all('~<company>(.*?)</company>~s', $raw, $cm);
    foreach ($cm[1] as $block) {
        $f = [];
        foreach (['name', 'hires_here', 'roles', 'chance', 'why'] as $k) $f[$k] = preg_match('~^\s*' . $k . ':\s*(.+)$~im', $block, $mm) ? trim($mm[1]) : '';
        foreach ($batch as $t) {
            if (mb_strtolower($t['name']) !== mb_strtolower($f['name'])) continue;
            $hires = in_array(strtolower($f['hires_here']), ['yes', 'no'], true) ? strtolower($f['hires_here']) : 'unclear';
            $chance = in_array(strtolower($f['chance']), ['reach', 'match', 'safe'], true) ? strtolower($f['chance']) : '';
            $note->execute([$hires, cut($f['roles'], 250), $chance, cut($f['why'], 250), $t['id']]);
        }
    }
    foreach ($batch as $t) {
        $hits = count(array_filter($companies, fn($c) => $c !== '' && (stripos($t['name'], $c) !== false || stripos($c, mb_strtolower(preg_replace('/\s*\(.*$/', '', $t['name']))) !== false)));
        $upd->execute([now(), $hits, $t['id']]);
        $names[] = $t['name'];
    }
    return ['checked' => $names, 'added' => $added];
}

/** Replaces the user's target list. Lines: "Company | note | High", or arrays with name, info, priority. Keeps check history for names that stay. */
function save_targets(array $user, $input): int
{
    $rows = [];
    $prio = ['high' => 3, 'medium' => 2, 'low' => 1];
    foreach (is_array($input) ? $input : preg_split('/\R/', (string) $input) as $item) {
        if (is_string($item)) {
            $parts = array_map('trim', explode('|', $item));
            $item = ['name' => $parts[0] ?? '', 'info' => $parts[1] ?? '', 'priority' => $parts[2] ?? ''];
        }
        $name = cut(trim((string) ($item['name'] ?? '')), 190);
        if ($name === '' || isset($rows[mb_strtolower($name)])) continue;
        $pr = $item['priority'] ?? 2;
        $rows[mb_strtolower($name)] = [$name, cut(trim((string) ($item['info'] ?? '')), 250), is_numeric($pr) ? max(1, min(3, (int) $pr)) : ($prio[strtolower((string) $pr)] ?? 2)];
        if (count($rows) >= 400) break;
    }
    $pdo = db();
    $have = [];
    $st = $pdo->prepare('SELECT id, name FROM targets WHERE user_id = ?');
    $st->execute([$user['id']]);
    foreach ($st->fetchAll() as $t) $have[mb_strtolower($t['name'])] = $t['id'];
    foreach ($rows as $key => [$name, $info, $pr]) {
        if (isset($have[$key])) {
            $pdo->prepare('UPDATE targets SET name = ?, info = ?, priority = ? WHERE id = ?')->execute([$name, $info, $pr, $have[$key]]);
            unset($have[$key]);
        } else {
            $pdo->prepare('INSERT INTO targets (id, user_id, name, info, priority) VALUES (?,?,?,?,?)')->execute([sha1($user['id'] . '|t|' . $key), $user['id'], $name, $info, $pr]);
        }
    }
    foreach ($have as $id) $pdo->prepare('DELETE FROM targets WHERE id = ?')->execute([$id]);
    return count($rows);
}

/** Adds companies to the user's target list without touching the ones already there. Returns how many were new. */
function add_targets(array $user, array $items): int
{
    $pdo = db();
    $st = $pdo->prepare('SELECT name FROM targets WHERE user_id = ?');
    $st->execute([$user['id']]);
    $have = [];
    foreach ($st->fetchAll() as $t) $have[target_key($t['name'])] = true;
    $ins = $pdo->prepare('INSERT INTO targets (id, user_id, name, info, priority) VALUES (?,?,?,?,?)');
    $added = 0;
    foreach ($items as $it) {
        $name = cut(trim((string) ($it['name'] ?? '')), 190);
        $key = target_key($name);
        if ($key === '' || isset($have[$key]) || count($have) >= 400) continue;
        $have[$key] = true;
        try {
            $ins->execute([sha1($user['id'] . '|t|' . mb_strtolower($name)), $user['id'], $name, cut(trim((string) ($it['info'] ?? '')), 250), max(1, min(3, (int) ($it['priority'] ?? 2)))]);
            $added++;
        } catch (Throwable $e) { /* the same name arrived from another request */ }
    }
    return $added;
}

/** "Deloitte India (Consulting)" and "deloitte india" are the same company. */
function target_key(string $name): string
{
    return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(preg_replace('/\s*\(.*$/', '', $name) ?? $name)) ?? '';
}

// The kinds of employer a starting list is drawn from. Each is adapted to the user's own field by the AI.
const TARGET_GROUPS = [
    ['Multinationals', 'large multinational companies and their global capability, technology, operations or shared-service centres'],
    ['Consulting and services', 'consulting, advisory, audit, professional-services and IT-services firms, including the Big 4'],
    ['Financial services', 'banks, insurers, asset managers, payments and other financial-services companies, including their captive centres'],
    ['Own industry', "established companies in the industries this resume shows experience in, and their direct competitors"],
    ['Product and internet', 'established product, software, internet and consumer companies headquartered there or with large teams there'],
    ['Startups and scale-ups', 'venture-funded startups and growth-stage companies (Series A and later)'],
    ['Other employers', 'any other well-known employers that regularly hire this kind of role there, whichever suit this resume: agencies, studios, hospitals, schools, manufacturers, retailers, media, non-profits or public bodies'],
    ['More like these', 'more companies of any of the kinds above that are not on the list yet, mid-sized and less famous ones included'],
    ['More like these', 'more employers in or near these locations that hire this kind of role and are not on the list yet, of any size or kind'],
    ['More like these', 'companies in other industries that still employ people in these roles in these locations and are not on the list yet'],
];
const TARGET_GOAL = 210;       // the list is built until it holds at least this many companies
const TARGET_PER_REQUEST = 2;  // groups asked for side by side in one request

/**
 * Builds part of a starting target list from the user's resume, roles and locations: two groups of employers per call.
 * $from is the first group to ask for. Returns ['added' => n, 'next' => index of the next group, or null when the list is done].
 * No web search: the names come from what the model knows, and the company check later confirms who is hiring.
 */
function build_targets(array $user, int $from): array
{
    $p = $user['prefs'];
    $where = implode(', ', array_merge($p['locations_preferred'], $p['locations_ok'])) ?: $p['country'];
    $st = db()->prepare('SELECT name FROM targets WHERE user_id = ? ORDER BY name');
    $st->execute([$user['id']]);
    $names = array_column($st->fetchAll(), 'name');
    $groups = array_slice(TARGET_GROUPS, $from, TARGET_PER_REQUEST, true);
    if (!$groups || count($names) >= 400) return ['added' => 0, 'next' => null, 'total' => count($names)];
    $system = "You build a list of employers for one job seeker to target. List only real companies that you are confident have an office in the named "
        . "locations, or that hire remotely in the named country. Never invent a company, and leave out any you are unsure about.";
    $asks = [];
    foreach ($groups as [$label, $what]) {
        $asks[] = candidate_block($user) . "\n\n" . roles_block($user) . "Locations: $where" . (!empty($p['remote_ok']) ? ", or fully remote in {$p['country']}" : '') . "\n"
            . "Experience range the candidate applies to: {$p['exp_min']} to {$p['exp_max']} years\n\n"
            . "GROUP TO LIST: $what.\n"
            . "List the employers in this group, in these locations, that employ people in this candidate's kind of role. Fit the group to this person's own field; "
            . "if the group hardly applies to their field, list fewer rather than padding. Mix well-known names with ones that are easier to get into. Leave out the candidate's present employer.\n\n"
            . ($names ? "ALREADY ON THE LIST. Do not repeat any of these:\n" . implode(', ', array_map(fn($n) => cut($n, 50), array_slice($names, 0, 400))) . "\n\n" : '')
            . "Return up to 45 lines inside <companies></companies>, one company per line, exactly as:\n"
            . "Company name | 4 to 9 words: what the company is and why it suits this candidate | High, Medium or Low\n"
            . "The last part is how realistic and relevant the company is for this candidate, weighing their seniority, domain overlap and how selective the company is. "
            . "Use the name people know the company by, with no legal suffix. Nothing outside the tags.";
    }
    $replies = claude_many($user, 'targets', $system, $asks, 6000);
    $prio = ['high' => 3, 'medium' => 2, 'low' => 1];
    $items = [];
    $i = 0;
    foreach ($groups as [$label]) {
        foreach (preg_split('/\R/', tag_of((string) ($replies[$i++] ?? ''), 'companies')) ?: [] as $line) {
            $parts = array_map('trim', explode('|', trim($line, " \t-*•")));
            if (($parts[0] ?? '') === '' || mb_strlen($parts[0]) > 80) continue;
            $items[] = ['name' => $parts[0], 'info' => ($label === 'More like these' ? '' : $label . ' · ') . ($parts[1] ?? ''), 'priority' => $prio[strtolower($parts[2] ?? '')] ?? 2];
        }
    }
    $added = add_targets($user, $items);
    $total = count($names) + $added;
    $next = $from + TARGET_PER_REQUEST;
    // The first seven groups always run; the "more like these" groups only until the list is long enough.
    $done = $next >= count(TARGET_GROUPS) || ($next >= 7 && $total >= TARGET_GOAL) || $total >= 400;
    return ['added' => $added, 'next' => $done ? null : $next, 'total' => $total];
}

function targets_summary(array $user): array
{
    $st = db()->prepare('SELECT name, info, priority, last_checked, found, hires_here, roles_seen, chance, why FROM targets WHERE user_id = ? ORDER BY priority DESC, name ASC');
    $st->execute([$user['id']]);
    $rows = $st->fetchAll();
    $label = [3 => 'High', 2 => 'Medium', 1 => 'Low'];
    return ['total' => count($rows), 'checked' => count(array_filter($rows, fn($r) => $r['last_checked'] !== null)),
        'with_jobs' => count(array_filter($rows, fn($r) => (int) $r['found'] > 0)),
        'lines' => array_map(fn($r) => $r['name'] . ' | ' . $r['info'] . ' | ' . ($label[(int) $r['priority']] ?? 'Medium'), $rows),
        'rows' => array_map(fn($r) => ['name' => $r['name'], 'info' => $r['info'], 'priority' => (int) $r['priority'], 'checked' => $r['last_checked'] !== null, 'found' => (int) $r['found'], 'hires_here' => $r['hires_here'],
            'roles_seen' => $r['roles_seen'], 'chance' => $r['chance'], 'why' => $r['why']], $rows)];
}

/**
 * Reads one public careers board (Greenhouse, Lever or Ashby).
 * Returns null if the board does not exist, else a list of [id, title, loc, when, url, text].
 */
function board_jobs(string $type, string $slug, bool $withText = true): ?array
{
    if (!preg_match('/^[A-Za-z0-9_.-]{1,60}$/', $slug)) return null;
    $out = [];
    if ($type === 'greenhouse') {
        $data = json_decode(safe_fetch("https://boards-api.greenhouse.io/v1/boards/$slug/jobs" . ($withText ? '?content=true' : ''), 25, 12000000), true);
        if (!is_array($data) || !isset($data['jobs'])) return null;
        foreach ((array) $data['jobs'] as $j) {
            $out[] = ['id' => (string) ($j['id'] ?? ''), 'title' => (string) ($j['title'] ?? ''), 'loc' => (string) ($j['location']['name'] ?? ''),
                'when' => strtotime((string) ($j['updated_at'] ?? '')) ?: 0, 'url' => (string) ($j['absolute_url'] ?? ''),
                'text' => $withText ? html_to_text(html_entity_decode((string) ($j['content'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : ''];
        }
    } elseif ($type === 'lever') {
        $data = json_decode(safe_fetch("https://api.lever.co/v0/postings/$slug?mode=json", 25, 12000000), true);
        if (!is_array($data) || isset($data['ok']) || ($data && !isset($data[0]))) return null;
        foreach ($data as $j) {
            if (!is_array($j)) continue;
            $lists = '';
            if ($withText) foreach ((array) ($j['lists'] ?? []) as $l) $lists .= "\n" . ($l['text'] ?? '') . "\n" . html_to_text((string) ($l['content'] ?? ''));
            $out[] = ['id' => (string) ($j['id'] ?? ''), 'title' => (string) ($j['text'] ?? ''),
                'loc' => trim((string) ($j['categories']['location'] ?? '') . ' ' . implode(' ', (array) ($j['categories']['allLocations'] ?? [])) . ' ' . (string) ($j['workplaceType'] ?? '')),
                'when' => (int) (($j['createdAt'] ?? 0) / 1000), 'url' => (string) ($j['hostedUrl'] ?? ''),
                'text' => $withText ? (string) ($j['descriptionPlain'] ?? '') . $lists : ''];
        }
    } elseif ($type === 'ashby') {
        $data = json_decode(safe_fetch("https://api.ashbyhq.com/posting-api/job-board/$slug", 25, 12000000), true);
        if (!is_array($data) || !isset($data['jobs'])) return null;
        foreach ((array) $data['jobs'] as $j) {
            $more = [];
            foreach ((array) ($j['secondaryLocations'] ?? []) as $sl) $more[] = is_array($sl) ? (string) ($sl['location'] ?? '') : (string) $sl;
            $out[] = ['id' => (string) ($j['id'] ?? ''), 'title' => (string) ($j['title'] ?? ''),
                'loc' => trim((string) ($j['location'] ?? '') . ' ' . implode(' ', $more) . (!empty($j['isRemote']) ? ' remote' : '')),
                'when' => strtotime((string) ($j['publishedAt'] ?? '')) ?: 0, 'url' => (string) ($j['jobUrl'] ?? ''),
                'text' => $withText ? (string) ($j['descriptionPlain'] ?? '') : ''];
        }
    } else {
        return null;
    }
    return $out;
}

/** True when a board job's location is one of the user's cities, or remote within the user's country. */
function location_fits(string $loc, array $prefs): bool
{
    foreach (array_merge($prefs['locations_preferred'], $prefs['locations_ok']) as $t) {
        foreach (city_names((string) $t) as $name) if (mb_stripos($loc, $name) !== false) return true;
    }
    $country = (string) ($prefs['country'] ?? '');
    return !empty($prefs['remote_ok']) && $country !== '' && stripos($loc, $country) !== false && stripos($loc, 'remote') !== false;
}

/** Checks the user's company watchlist. Returns the number of new jobs added. */
function watchlist_jobs(array $user): int
{
    $added = 0;
    $cutoff = time() - 21 * 86400;
    foreach (array_slice((array) $user['prefs']['watchlist'], 0, 25) as $w) {
        if (!is_array($w)) continue;
        $name = (string) ($w['name'] ?? $w['slug']);
        $n = 0;
        foreach (board_jobs((string) ($w['type'] ?? ''), (string) ($w['slug'] ?? '')) ?? [] as $j) {
            if ($n >= 12) break;
            if ($j['when'] < $cutoff || !location_fits($j['loc'], $user['prefs'])) continue;
            $text = "{$j['title']}\nCompany: $name\nLocation: {$j['loc']}\n\n" . cut($j['text'], 9000);
            if (add_job($user, "{$w['type']}:{$w['slug']}:{$j['id']}", 'careers', ['url' => $j['url'], 'company' => $name, 'posted' => gmdate('j M', $j['when']), 'text' => $text])) { $added++; $n++; }
        }
    }
    return $added;
}

function parse_watchlist($v): array
{
    $out = [];
    $seen = [];
    foreach (str_list($v, 30, 120) as $line) {
        // "greenhouse:slug Company name", "lever:slug Company name" or "ashby:slug Company name"
        if (preg_match('/^(greenhouse|lever|ashby)\s*:\s*([A-Za-z0-9_.-]{1,60})\s*(.*)$/i', $line, $m) && empty($seen[strtolower($m[1] . $m[2])])) {
            $seen[strtolower($m[1] . $m[2])] = 1;
            $out[] = ['type' => strtolower($m[1]), 'slug' => $m[2], 'name' => trim($m[3]) ?: $m[2]];
        }
    }
    return array_slice($out, 0, 25);
}

/**
 * Suggests companies for the watchlist from the user's resume and locations, then checks each one's live careers board.
 * Only boards that exist and currently list at least one job in the user's locations are kept.
 */
function suggest_watchlist(array $user): array
{
    $p = $user['prefs'];
    $where = implode(', ', array_merge($p['locations_preferred'], $p['locations_ok'])) ?: $p['country'];
    $raw = claude($user, 'watchlist', 'You find companies for a job seeker to watch. Use web search and report only companies whose careers-board address you saw in results.',
        candidate_block($user) . "\n\n" . roles_block($user) . "Locations: $where" . (!empty($p['remote_ok']) ? ", or fully remote in {$p['country']}" : '') . "\n\n"
        . "Find companies, including multinationals, that hire for the kind of roles this resume fits AND have offices in these locations or hire remotely in {$p['country']}, "
        . "AND publish their jobs on Greenhouse, Lever or Ashby. Their board addresses look like boards.greenhouse.io/SLUG, job-boards.greenhouse.io/SLUG, jobs.lever.co/SLUG or jobs.ashbyhq.com/SLUG. "
        . "Search with queries in forms such as \"boards.greenhouse.io <city> <role>\", \"jobs.lever.co <country> remote <role>\", \"jobs.ashbyhq.com <country> <role>\", "
        . "with this candidate's own locations and role names.\n\n"
        . "Return up to 30 lines inside <companies></companies>, one per line, exactly as: type:SLUG Company name (type is greenhouse, lever or ashby; SLUG exactly as in the address).",
        6000, [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 6]]);
    $checked = [];
    foreach (array_slice(parse_watchlist(tag_of($raw, 'companies')), 0, 25) as $w) {
        $jobs = board_jobs($w['type'], $w['slug'], false);
        if ($jobs === null) continue;
        $n = 0;
        foreach ($jobs as $j) if (location_fits($j['loc'], $p)) $n++;
        if ($n > 0) $checked[] = $w + ['open' => $n];
    }
    usort($checked, fn($a, $b) => $b['open'] <=> $a['open']);
    return array_slice($checked, 0, 15);
}

// ---------- Runs the user starts by hand (web search, target company check) ----------
// One small record per user and kind in `meta`, so a run blocks a second one, shows progress
// in every tab and survives a page refresh.
function run_key(string $kind, $uid): string { return "run:$kind:$uid"; }

function run_get(string $kind, $uid, int $staleAfter): ?array
{
    $st = db()->prepare('SELECT v FROM meta WHERE k = ?');
    $st->execute([run_key($kind, $uid)]);
    $r = json_decode((string) $st->fetchColumn(), true);
    if (!is_array($r)) return null;
    if (time() - (int) ($r['touched'] ?? 0) > $staleAfter) { run_clear($kind, $uid); return null; }
    return $r;
}

function run_put(string $kind, $uid, array $r): void
{
    $r['touched'] = time();
    $k = run_key($kind, $uid);
    $pdo = db();
    $pdo->prepare('DELETE FROM meta WHERE k = ?')->execute([$k]);
    $pdo->prepare('INSERT INTO meta (k, v) VALUES (?, ?)')->execute([$k, json_encode($r)]);
}

function run_clear(string $kind, $uid): void
{
    db()->prepare('DELETE FROM meta WHERE k = ?')->execute([run_key($kind, $uid)]);
}

// Claims a run. False when one is already going.
function run_begin(string $kind, $uid, array $r, int $staleAfter): bool
{
    if (run_get($kind, $uid, $staleAfter)) return false;
    $r['touched'] = time();
    try {
        db()->prepare('INSERT INTO meta (k, v) VALUES (?, ?)')->execute([run_key($kind, $uid), json_encode($r)]);
        return true;
    } catch (Throwable $e) {
        return false; // another request claimed it first
    }
}

const WEB_STALE = 600;      // a web search never takes this long; after it the lock is ignored
const TARGETS_STALE = 600;  // no batch for 10 minutes means the tab was closed
const BATCH_BUSY = 260;

function runs_status(array $user): array
{
    $uid = $user['id'];
    $now = time();
    $out = ['web' => null, 'targets' => null, 'last_web' => null];
    if ($w = run_get('web', $uid, WEB_STALE)) {
        $out['web'] = ['step' => $w['step'] ?? 'web', 'elapsed' => $now - (int) $w['started'], 'estimate' => (int) ($w['estimate'] ?? 100)];
    }
    if ($t = run_get('tg', $uid, TARGETS_STALE)) {
        $batches = max(0, (int) ($t['batches'] ?? 0));
        $per = $batches ? (int) round(($t['secs'] ?? 0) / $batches) : 65;
        $left = (int) ceil(max(0, $t['total'] - $t['done']) / 8);
        $out['targets'] = ['total' => (int) $t['total'], 'done' => (int) $t['done'], 'added' => (int) $t['added'],
            'elapsed' => $now - (int) $t['started'], 'remaining' => $left * max(20, $per),
            'busy' => !empty($t['busy']) && $now - (int) $t['busy'] < BATCH_BUSY];
    }
    $st = db()->prepare('SELECT v FROM meta WHERE k = ?');
    $st->execute(["last:web:$uid"]);
    $l = json_decode((string) $st->fetchColumn(), true);
    if (is_array($l)) $out['last_web'] = $l;
    return $out;
}

