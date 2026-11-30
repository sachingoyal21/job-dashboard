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
    if (too_old((string) ($j['posted'] ?? ''), now(), $user['prefs'])) return false; // freshness rule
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

/** Daily AI web search for recent openings that fit the resume. Returns the number of new jobs added. */
function websearch_jobs(array $user): int
{
    $p = $user['prefs'];
    $where = implode(', ', array_merge($p['locations_preferred'], $p['locations_ok'])) ?: $p['country'];
    if (!empty($p['remote_ok'])) $where .= ', or fully remote for people in ' . $p['country'];
    $system = "You find current job openings for one job seeker using web search. Only report openings you saw in search results, with their real URLs. Never invent a job or a link.";
    $ask = candidate_block($user) . "\n\nLocations: $where\nExperience range the candidate applies to: {$p['exp_min']} to {$p['exp_max']} years\nToday: " . gmdate('Y-m-d') . "\n\n"
        . "Search for job openings posted in the last 14 days that this person could do well, judged by the work described, not only the job title. "
        . "Run several different searches (different role names the resume supports, each location, remote; add words like \"careers\", \"greenhouse\", \"lever\", \"ashby\" to reach company pages). "
        . "Report an opening ONLY if the result is the company's own careers page or an applicant-tracking page for one specific job (greenhouse, lever, ashby, workday, smartrecruiters, darwinbox, keka and similar). "
        . "Do not report job-board or aggregator listings, search-result pages, or pages listing many jobs. Leave out anything whose location does not match.\n\n"
        . "Return up to 10 openings, each in this exact form, and nothing else:\n<job>\ntitle: \ncompany: \nlocation: \nposted: (a date or \"3 days ago\" if the page shows it, otherwise the single word unknown)\nurl: \nabout: (2-4 sentences on responsibilities and requirements, from the page)\n</job>";
    $tools = [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 6, 'blocked_domains' => ['linkedin.com', 'naukri.com', 'jooble.org', 'jobsfrontrunner.com', 'talent.com', 'jobrapido.com', 'simplyhired.co.in', 'glassdoor.co.in', 'indeed.com']]];
    $raw = claude($user, 'websearch', $system, $ask, 10000, $tools);
    return store_found_jobs($user, $raw, 'web', 10);
}

/** Saves the <job> blocks from a search reply. Returns [number added, company names seen]. */
function store_found(array $user, string $raw, string $source, int $max): array
{
    preg_match_all('~<job>(.*?)</job>~s', $raw, $m);
    $added = 0;
    $companies = [];
    foreach (array_slice($m[1], 0, $max) as $block) {
        $f = [];
        foreach (['title', 'company', 'location', 'posted', 'url', 'about'] as $k) {
            $f[$k] = preg_match('~^\s*' . $k . ':\s*(.+?)\s*(?=^\s*(?:title|company|location|posted|url|about):|\z)~ims', $block, $mm) ? trim($mm[1]) : '';
        }
        if (!preg_match('~^https?://~i', $f['url']) || $f['title'] === '') continue;
        if (preg_match('~(^|\.)(linkedin\.com|naukri\.com|jooble\.org|talent\.com|indeed\.com)$~i', (string) parse_url($f['url'], PHP_URL_HOST))) continue;
        if (mb_strlen($f['posted']) > 30) $f['posted'] = 'unknown';
        $page = html_to_text(safe_fetch($f['url']));
        $bodyText = mb_strlen($page) > 800 ? cut($page, 9000) : $f['about'];
        $text = "{$f['title']}\nCompany: {$f['company']}\nLocation: {$f['location']}\nPosted: {$f['posted']}\n\n$bodyText";
        if (add_job($user, 'web:' . sha1($f['url']), $source, ['url' => $f['url'], 'company' => $f['company'], 'posted' => $f['posted'], 'text' => $text])) $added++;
        $companies[] = mb_strtolower($f['company']);
    }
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
    $list = '';
    foreach ($batch as $t) $list .= '- ' . $t['name'] . ($t['info'] ? ' (' . $t['info'] . ')' : '') . "\n";
    $system = "You check specific companies' careers pages for one job seeker using web search. Only report openings you saw in search results, with their real URLs. Never invent a job or a link.";
    $ask = candidate_block($user) . "\n\nLocations: $where\nExperience range the candidate applies to: {$p['exp_min']} to {$p['exp_max']} years\nToday: " . gmdate('Y-m-d') . "\n\n"
        . "COMPANIES TO CHECK:\n$list\n"
        . "For each company, search for its current openings in these locations that this person could do well, judged by the work described "
        . "(for example \"<company> careers <city> product manager\"; vary the role words to what the resume supports). One or two searches per company. "
        . "Report an opening ONLY if the result is that company's own careers site or its applicant-tracking page for one specific job, in a matching location. "
        . "No job boards or aggregators. At most 2 openings per company; skip a company where you find nothing suitable.\n\n"
        . "Return each opening in this exact form:\n<job>\ntitle: \ncompany: (the name exactly as in the list above)\nlocation: \nposted: (a date or \"3 days ago\" if the page shows it, otherwise the single word unknown)\nurl: \nabout: (2-4 sentences on responsibilities and requirements, from the page)\n</job>\n\n"
        . "Then, for EVERY company in the list, one block in this exact form:\n<company>\nname: (exactly as in the list above)\n"
        . "hires_here: (yes if your results show product, program, AI or similar roles the candidate fits at this company in these locations, on any site; no if they show roles here but none of that kind; unclear if you found nothing either way)\n"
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
        if ($t !== '' && stripos($loc, $t) !== false) return true;
        if (stripos($t, 'gurugram') !== false && stripos($loc, 'gurgaon') !== false) return true;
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
        candidate_block($user) . "\n\nLocations: $where" . (!empty($p['remote_ok']) ? ", or fully remote in {$p['country']}" : '') . "\n\n"
        . "Find companies, including multinationals, that hire for the kind of roles this resume fits AND have offices in these locations or hire remotely in {$p['country']}, "
        . "AND publish their jobs on Greenhouse, Lever or Ashby. Their board addresses look like boards.greenhouse.io/SLUG, job-boards.greenhouse.io/SLUG, jobs.lever.co/SLUG or jobs.ashbyhq.com/SLUG. "
        . "Search with queries such as \"boards.greenhouse.io Gurugram product manager\", \"jobs.lever.co India remote\", \"jobs.ashbyhq.com India\".\n\n"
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

const WEB_STALE = 420;      // a web search never takes this long; after it the lock is ignored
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

