<?php
// Job sources outside LinkedIn: AI web search and company career boards.
declare(strict_types=1);
require_once __DIR__ . '/ai.php';

/** Fetches a public web page. Refuses private or local addresses. */
function safe_fetch(string $url, int $timeout = 12): string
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
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buf) {
            $buf .= $chunk;
            return strlen($buf) > 1500000 ? 0 : strlen($chunk);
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

function location_terms(array $prefs): array
{
    $terms = array_merge($prefs['locations_preferred'], $prefs['locations_ok']);
    if (!empty($prefs['remote_ok'])) $terms[] = 'remote';
    foreach ($terms as $t) if (stripos($t, 'gurugram') !== false) $terms[] = 'Gurgaon';
    return array_values(array_unique(array_filter(array_map('trim', $terms))));
}

/** Daily AI web search for recent openings that fit the resume. Returns the number of new jobs added. */
function websearch_jobs(array $user): int
{
    $p = $user['prefs'];
    $where = implode(', ', array_merge($p['locations_preferred'], $p['locations_ok'])) ?: $p['country'];
    if (!empty($p['remote_ok'])) $where .= ', or fully remote for people in ' . $p['country'];
    $system = "You find current job openings for one job seeker using web search. Only report openings you saw in search results, with their real URLs. Never invent a job or a link.";
    $ask = candidate_block($user) . "\n\nLocations: $where\nExperience range the candidate applies to: {$p['exp_min']} to {$p['exp_max']} years\nToday: " . gmdate('Y-m-d') . "\n\n"
        . "Search for job openings posted in the last 7 days that this person could do well, judged by the work described, not only the job title. "
        . "Run several different searches (different role names the resume supports, each location, remote). Prefer company career pages and applicant-tracking pages "
        . "(greenhouse, lever, ashby, workday, smartrecruiters and similar). Skip aggregators that hide the description behind a login.\n\n"
        . "Return up to 10 openings, each in this exact form, and nothing else:\n<job>\ntitle: \ncompany: \nlocation: \nposted: (date or \"3 days ago\", or unknown)\nurl: \nabout: (2-4 sentences on responsibilities and requirements, from the page)\n</job>";
    $tools = [['type' => 'web_search_20250305', 'name' => 'web_search', 'max_uses' => 6, 'blocked_domains' => ['linkedin.com', 'naukri.com']]];
    $raw = claude($user, 'websearch', $system, $ask, 10000, $tools);
    preg_match_all('~<job>(.*?)</job>~s', $raw, $m);
    $added = 0;
    foreach (array_slice($m[1], 0, 10) as $block) {
        $f = [];
        foreach (['title', 'company', 'location', 'posted', 'url', 'about'] as $k) {
            $f[$k] = preg_match('~^\s*' . $k . ':\s*(.+?)\s*(?=^\s*(?:title|company|location|posted|url|about):|\z)~ims', $block, $mm) ? trim($mm[1]) : '';
        }
        if (!preg_match('~^https?://~i', $f['url']) || $f['title'] === '') continue;
        if (preg_match('~(^|\.)(linkedin|naukri)\.com$~i', (string) parse_url($f['url'], PHP_URL_HOST))) continue;
        $page = html_to_text(safe_fetch($f['url']));
        $bodyText = mb_strlen($page) > 800 ? cut($page, 9000) : $f['about'];
        $text = "{$f['title']}\nCompany: {$f['company']}\nLocation: {$f['location']}\nPosted: {$f['posted']}\n\n$bodyText";
        if (add_job($user, 'web:' . sha1($f['url']), 'web', ['url' => $f['url'], 'company' => $f['company'], 'posted' => $f['posted'], 'text' => $text])) $added++;
    }
    return $added;
}

/** Checks the user's company watchlist (Greenhouse and Lever public job boards). Returns the number of new jobs added. */
function watchlist_jobs(array $user): int
{
    $terms = location_terms($user['prefs']);
    $country = (string) ($user['prefs']['country'] ?? 'India');
    $fits = function (string $loc) use ($terms, $country): bool {
        foreach ($terms as $t) if (stripos($loc, $t) !== false) return true;
        return $country !== '' && stripos($loc, $country) !== false;
    };
    $added = 0;
    $cutoff = time() - 14 * 86400;
    foreach (array_slice((array) $user['prefs']['watchlist'], 0, 25) as $w) {
        if (!is_array($w) || !preg_match('/^[A-Za-z0-9_-]{1,60}$/', (string) ($w['slug'] ?? ''))) continue;
        $name = (string) ($w['name'] ?? $w['slug']);
        $n = 0;
        if (($w['type'] ?? '') === 'greenhouse') {
            $data = json_decode(safe_fetch("https://boards-api.greenhouse.io/v1/boards/{$w['slug']}/jobs?content=true", 25), true);
            foreach ((array) ($data['jobs'] ?? []) as $j) {
                if ($n >= 15) break;
                $loc = (string) ($j['location']['name'] ?? '');
                $when = strtotime((string) ($j['updated_at'] ?? '')) ?: 0;
                if (!$fits($loc) || $when < $cutoff) continue;
                $text = "{$j['title']}\nCompany: $name\nLocation: $loc\n\n" . cut(html_to_text(html_entity_decode((string) ($j['content'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')), 9000);
                if (add_job($user, "gh:{$w['slug']}:{$j['id']}", 'careers', ['url' => (string) ($j['absolute_url'] ?? ''), 'company' => $name, 'posted' => gmdate('j M', $when), 'text' => $text])) { $added++; $n++; }
            }
        } elseif (($w['type'] ?? '') === 'lever') {
            $data = json_decode(safe_fetch("https://api.lever.co/v0/postings/{$w['slug']}?mode=json", 25), true);
            foreach ((array) $data as $j) {
                if ($n >= 15 || !is_array($j)) break;
                $loc = (string) ($j['categories']['location'] ?? '') . ' ' . (string) ($j['workplaceType'] ?? '');
                $when = (int) (($j['createdAt'] ?? 0) / 1000);
                if (!$fits($loc) || $when < $cutoff) continue;
                $lists = '';
                foreach ((array) ($j['lists'] ?? []) as $l) $lists .= "\n" . ($l['text'] ?? '') . "\n" . html_to_text((string) ($l['content'] ?? ''));
                $text = "{$j['text']}\nCompany: $name\nLocation: $loc\n\n" . cut((string) ($j['descriptionPlain'] ?? '') . $lists, 9000);
                if (add_job($user, "lv:{$w['slug']}:{$j['id']}", 'careers', ['url' => (string) ($j['hostedUrl'] ?? ''), 'company' => $name, 'posted' => gmdate('j M', $when), 'text' => $text])) { $added++; $n++; }
            }
        }
    }
    return $added;
}

function parse_watchlist($v): array
{
    $out = [];
    foreach (str_list($v, 25, 120) as $line) {
        // "greenhouse:slug Company name" or "lever:slug Company name"
        if (preg_match('/^(greenhouse|lever)\s*:\s*([A-Za-z0-9_-]{1,60})\s*(.*)$/i', $line, $m)) {
            $out[] = ['type' => strtolower($m[1]), 'slug' => $m[2], 'name' => trim($m[3]) ?: $m[2]];
        }
    }
    return $out;
}
