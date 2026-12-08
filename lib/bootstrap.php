<?php
declare(strict_types=1);

// ---------- Config ----------
// Secrets live in config.php and local-secrets.php on the server (blocked by .htaccess, never in Git).
function cfg(): array
{
    static $c = null;
    if ($c !== null) return $c;
    $paths = [(string) getenv('JOBS_CONFIG'), dirname(__DIR__, 2) . '/jobs-config.php', dirname(__DIR__) . '/config.php'];
    foreach ($paths as $p) {
        if ($p !== '' && is_file($p)) {
            $c = require $p;
            $local = dirname($p) . '/local-secrets.php';
            if (is_file($local)) $c = array_merge($c, (array) require $local);
            $c['_dir'] = dirname($p);
            return $c;
        }
    }
    http_response_code(500);
    exit('Setup incomplete: config.php is missing.');
}

function now(): string
{
    return gmdate('Y-m-d H:i:s');
}

function uid(): string
{
    return bin2hex(random_bytes(8));
}

function default_prefs(): array
{
    return [
        'locations_preferred' => [], 'locations_ok' => [], 'remote_ok' => true, 'country' => 'India',
        'exp_min' => 0, 'exp_max' => 40, 'reject_six_day' => false, 'min_match' => 50, 'best_match' => 70,
        'searches' => [], 'watchlist' => [], 'feed_minutes' => 10, 'search_minutes' => 20, 'web_search' => true,
        'max_age_days' => 5, 'max_age_days_web' => 10, 'naukri_searches' => [], 'naukri_pages' => 3, 'naukri_experience' => null,
        // Job titles the user is looking for, and differently titled ones they are open to. Empty means "work it out from the resume".
        'roles' => [], 'roles_adjacent' => [],
    ];
}

// ---------- Job age ----------
/**
 * When a job was published, as a Unix time, from the "posted" text a source gave ("3d", "2 weeks ago",
 * "27 Nov", "2026-08-09") and the time we collected it. With no usable text, the collection time stands in.
 */
function published_ts(?string $posted, ?string $capturedAt): int
{
    $cap = strtotime((string) $capturedAt . ' UTC') ?: time();
    $p = strtolower(trim((string) $posted));
    if ($p === '' || str_starts_with($p, 'unknown')) return $cap;
    if (preg_match('~just now|today|few hours|moments?~', $p)) return $cap;
    if (str_contains($p, 'yesterday')) return $cap - 86400;
    if (preg_match('~^(\d+)\s*\+?\s*(mo|month|min|m|hr|hour|h|day|d|week|wk|w|year|yr|y)s?\b(\s*ago)?~', $p, $m)) {
        $unit = ['mo' => 2592000, 'month' => 2592000, 'min' => 60, 'm' => 60, 'hr' => 3600, 'hour' => 3600, 'h' => 3600, 'day' => 86400, 'd' => 86400,
            'week' => 604800, 'wk' => 604800, 'w' => 604800, 'year' => 31536000, 'yr' => 31536000, 'y' => 31536000][$m[2]];
        return $cap - (int) $m[1] * $unit;
    }
    // "27 Nov" with no year: the most recent such date before we collected it.
    if (preg_match('~^(\d{1,2})\s+([a-z]{3,9})\.?$~', $p, $m)) {
        $t = strtotime("$m[1] $m[2] " . gmdate('Y', $cap) . ' UTC');
        if ($t && $t > $cap + 2 * 86400) $t = strtotime("$m[1] $m[2] " . (gmdate('Y', $cap) - 1) . ' UTC');
        return $t ? min($cap, $t + 86399) : $cap; // a bare date counts to the end of that day
    }
    $t = strtotime(str_replace('.', '', $p) . ' UTC');
    return $t && $t <= $cap + 2 * 86400 ? min($cap, $t + 86399) : $cap;
}

/**
 * The age limit in days for one source. Openings on a company's own pages (web search, career boards, target companies)
 * stay open longer than a LinkedIn post or a Naukri listing, so they get their own, longer limit. 0 means no limit.
 */
function max_age_for(array $prefs, ?string $source = ''): float
{
    $days = (float) ($prefs['max_age_days'] ?? 5);
    if ($days <= 0) return 0.0;
    if (in_array((string) $source, ['web', 'careers', 'target'], true)) return max($days, (float) ($prefs['max_age_days_web'] ?? 10));
    return $days;
}

/** True when the job was published more than the user's limit of days ago for that source. */
function too_old(?string $posted, ?string $capturedAt, array $prefs, ?string $source = ''): bool
{
    $days = max_age_for($prefs, $source);
    return $days > 0 && time() - published_ts($posted, $capturedAt) > $days * 86400;
}

// ---------- Database ----------
function db(): PDO
{
    static $pdo = null, $last = 0, $migrated = false;
    // Shared hosting drops idle database connections; after a long AI or web call, check and reconnect.
    if ($pdo !== null && time() - $last > 8) {
        try { $pdo->query('SELECT 1'); } catch (Throwable $e) { $pdo = null; }
    }
    $last = time();
    if ($pdo !== null) return $pdo;
    $c = cfg();
    $pdo = new PDO($c['db_dsn'], $c['db_user'] ?? null, $c['db_pass'] ?? null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    if (!$migrated) { migrate($pdo); $migrated = true; }
    return $pdo;
}

function migrate(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $tail = $mysql ? ' DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec('CREATE TABLE IF NOT EXISTS meta (k VARCHAR(40) NOT NULL PRIMARY KEY, v TEXT)' . $tail);
    $ver = (int) $pdo->query("SELECT v FROM meta WHERE k = 'schema'")->fetchColumn();
    if ($ver >= 9) return;
    if ($ver >= 8) { migrate_v9($pdo); return; }
    if ($ver >= 7) { migrate_v8($pdo); return; }
    if ($ver >= 6) { migrate_v7($pdo); return; }
    if ($ver >= 5) { migrate_v6($pdo); return; }
    if ($ver >= 4) { migrate_v5($pdo); return; }
    if ($ver >= 3) { migrate_v4($pdo, $tail); return; }
    if ($ver >= 2) { migrate_v3($pdo, $tail); return; }

    $pdo->exec('CREATE TABLE IF NOT EXISTS users (
        id VARCHAR(32) NOT NULL PRIMARY KEY, username VARCHAR(60) NOT NULL, name VARCHAR(120), password_hash VARCHAR(255),
        is_admin INT NOT NULL DEFAULT 0, api_token VARCHAR(80), invite_code VARCHAR(80), status VARCHAR(20) NOT NULL DEFAULT \'invited\',
        resume_text TEXT, profile TEXT, prefs TEXT, cap_usd FLOAT, risk_accepted_at DATETIME, created_at DATETIME
    )' . $tail);
    $pdo->exec('CREATE TABLE IF NOT EXISTS jobs2 (
        id VARCHAR(40) NOT NULL PRIMARY KEY, user_id VARCHAR(32) NOT NULL, post_id VARCHAR(190) NOT NULL,
        url TEXT, author VARCHAR(255), headline TEXT, author_url TEXT, posted_ago VARCHAR(40),
        post_text TEXT, card_text TEXT, emails TEXT, phones TEXT, links TEXT, job_links TEXT,
        source VARCHAR(20), job_score INT, captured_at DATETIME,
        ai_done INT NOT NULL DEFAULT 0, ai_tries INT NOT NULL DEFAULT 0, claimed_at DATETIME,
        is_job INT, role VARCHAR(255), company VARCHAR(255), exp_min FLOAT, exp_max FLOAT,
        location_text VARCHAR(255), location_class VARCHAR(20), work_mode VARCHAR(20), working_days VARCHAR(10),
        apply_methods VARCHAR(100), apply_email VARCHAR(255), apply_link TEXT,
        match_score INT, strengths TEXT, gaps TEXT, jd_detail VARCHAR(10), summary TEXT, tag VARCHAR(20), reasons TEXT,
        status VARCHAR(20) NOT NULL DEFAULT \'new\', notes TEXT, applied_at DATETIME,
        draft_subject TEXT, draft_body TEXT, dm_body TEXT, resume_points TEXT, company_note TEXT, updated_at DATETIME
    )' . $tail);
    $pdo->exec('CREATE TABLE IF NOT EXISTS usage_log (
        id VARCHAR(32) NOT NULL PRIMARY KEY, user_id VARCHAR(32) NOT NULL, at DATETIME, kind VARCHAR(20), model VARCHAR(60),
        tokens_in INT, tokens_out INT, searches INT, cost FLOAT
    )' . $tail);
    foreach (['CREATE INDEX jobs2_user ON jobs2 (user_id, ai_done)', 'CREATE INDEX usage_user ON usage_log (user_id, at)',
        'CREATE UNIQUE INDEX users_name ON users (username)'] as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) { /* already there */ }
    }

    // First admin: carried over from the single-user version so the old password and extension token keep working.
    $c = cfg();
    $admin = $pdo->query('SELECT id FROM users WHERE is_admin = 1 LIMIT 1')->fetchColumn();
    if (!$admin) {
        $seedFile = $c['_dir'] . '/local-seed.php';
        $seed = is_file($seedFile) ? (array) require $seedFile : [];
        $admin = uid();
        $pdo->prepare('INSERT INTO users (id, username, name, password_hash, is_admin, api_token, status, resume_text, profile, prefs, risk_accepted_at, created_at)
            VALUES (?,?,?,?,1,?,?,?,?,?,?,?)')->execute([
            $admin, $seed['username'] ?? 'admin', $seed['name'] ?? 'Admin', (string) ($c['dashboard_password_hash'] ?? ''),
            (string) ($c['api_token'] ?? bin2hex(random_bytes(24))), 'active', (string) ($seed['resume_text'] ?? ''),
            json_encode($seed['profile'] ?? new stdClass(), JSON_UNESCAPED_UNICODE),
            json_encode(array_merge(default_prefs(), $seed['prefs'] ?? []), JSON_UNESCAPED_UNICODE), now(), now(),
        ]);
    }

    // Copy jobs from the old single-user table. The old table is left untouched as a backup.
    $old = [];
    try { $old = $pdo->query('SELECT * FROM jobs')->fetchAll(); } catch (Throwable $e) { /* fresh install */ }
    if ($old) {
        $cols = ['id', 'user_id', 'post_id', 'url', 'author', 'headline', 'author_url', 'posted_ago', 'post_text', 'card_text', 'emails', 'phones',
            'links', 'job_links', 'source', 'job_score', 'captured_at', 'ai_done', 'ai_tries', 'is_job', 'role', 'company', 'exp_min', 'exp_max',
            'location_text', 'location_class', 'work_mode', 'working_days', 'apply_methods', 'apply_email', 'apply_link', 'summary', 'tag',
            'reasons', 'status', 'notes', 'applied_at', 'draft_subject', 'draft_body', 'dm_body', 'updated_at'];
        $ins = $pdo->prepare('INSERT INTO jobs2 (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
        $has = $pdo->prepare('SELECT 1 FROM jobs2 WHERE id = ?');
        $map = ['gurugram' => 'preferred', 'delhi_noida' => 'acceptable'];
        foreach ($old as $r) {
            $r['id'] = sha1($admin . '|' . $r['post_id']);
            $has->execute([$r['id']]);
            if ($has->fetchColumn()) continue;
            $r['user_id'] = $admin;
            $r['location_class'] = $map[$r['location_class'] ?? ''] ?? ($r['location_class'] ?? null);
            // Re-read with the new resume-based matching, except posts the hard rules reject anyway.
            $done = (int) $r['ai_done'];
            $hardNo = $done === 1 && ((int) $r['is_job'] === 0 || $r['location_class'] === 'other' || $r['working_days'] === '6');
            if (!$hardNo) { $r['ai_done'] = 0; $r['ai_tries'] = 0; }
            $ins->execute(array_map(fn($k) => $r[$k] ?? null, $cols));
        }
    }
    $pdo->exec("DELETE FROM meta WHERE k = 'schema'");
    $pdo->exec("INSERT INTO meta (k, v) VALUES ('schema', '2')");
    migrate_v3($pdo, $tail);
}

/** Same post collected twice (short and expanded text, or two sessions) gets the same fingerprint. */
function fingerprint(?string $author, ?string $text): string
{
    $norm = fn($s) => preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower((string) $s)) ?? '';
    return sha1($norm($author) . '|' . mb_substr($norm($text), 0, 70));
}

function migrate_v3(PDO $pdo, string $tail): void
{
    foreach (['ALTER TABLE jobs2 ADD COLUMN fp VARCHAR(40)', 'ALTER TABLE jobs2 ADD COLUMN dup_of VARCHAR(40)', 'CREATE INDEX jobs2_fp ON jobs2 (user_id, fp)'] as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) { /* already there */ }
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS company_notes (ckey VARCHAR(190) NOT NULL PRIMARY KEY, note TEXT, at DATETIME)' . $tail);
    // Fingerprint existing LinkedIn posts and fold duplicates into one (the applied or longest copy is kept).
    $groups = [];
    $setFp = $pdo->prepare('UPDATE jobs2 SET fp = ? WHERE id = ?');
    foreach ($pdo->query("SELECT id, user_id, author, post_text, status FROM jobs2 WHERE fp IS NULL AND source IN ('feed', 'search')")->fetchAll() as $r) {
        $fp = fingerprint($r['author'], $r['post_text']);
        $setFp->execute([$fp, $r['id']]);
        $groups[$r['user_id'] . '|' . $fp][] = $r;
    }
    $dup = $pdo->prepare('UPDATE jobs2 SET dup_of = ? WHERE id = ?');
    foreach ($groups as $rows) {
        if (count($rows) < 2) continue;
        usort($rows, fn($a, $b) => [$b['status'] !== 'new', mb_strlen((string) $b['post_text'])] <=> [$a['status'] !== 'new', mb_strlen((string) $a['post_text'])]);
        foreach (array_slice($rows, 1) as $r) $dup->execute([$rows[0]['id'], $r['id']]);
    }
    // Same opening posted by different people: same company and role. Keep the applied or best-scored copy.
    $groups = [];
    foreach ($pdo->query("SELECT id, user_id, company, role, status, match_score FROM jobs2 WHERE ai_done = 1 AND is_job = 1 AND dup_of IS NULL AND company <> '' AND role <> ''")->fetchAll() as $r) {
        $groups[$r['user_id'] . '|' . mb_strtolower(trim($r['company'])) . '|' . mb_strtolower(trim($r['role']))][] = $r;
    }
    foreach ($groups as $rows) {
        if (count($rows) < 2) continue;
        usort($rows, fn($a, $b) => [$b['status'] !== 'new', (int) $b['match_score']] <=> [$a['status'] !== 'new', (int) $a['match_score']]);
        foreach (array_slice($rows, 1) as $r) if ($r['status'] === 'new') $dup->execute([$rows[0]['id'], $r['id']]);
    }
    $pdo->exec("DELETE FROM meta WHERE k = 'schema'");
    $pdo->exec("INSERT INTO meta (k, v) VALUES ('schema', '3')");
    migrate_v4($pdo, $tail);
}

/** Target companies: a per-user list the daily search works through, a few companies at a time. */
function migrate_v4(PDO $pdo, string $tail): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS targets (
        id VARCHAR(40) NOT NULL PRIMARY KEY, user_id VARCHAR(32) NOT NULL, name VARCHAR(190) NOT NULL, info VARCHAR(255),
        priority INT NOT NULL DEFAULT 2, last_checked DATETIME, found INT NOT NULL DEFAULT 0
    )' . $tail);
    try { $pdo->exec('CREATE INDEX targets_user ON targets (user_id, last_checked)'); } catch (Throwable $e) { /* already there */ }
    $pdo->exec("DELETE FROM meta WHERE k = 'schema'");
    $pdo->exec("INSERT INTO meta (k, v) VALUES ('schema', '4')");
    migrate_v5($pdo);
}

/** Per-company findings from the target check: does it hire fitting roles here, which ones, and how realistic it is. */
function migrate_v5(PDO $pdo): void
{
    foreach (['hires_here VARCHAR(10)', 'roles_seen VARCHAR(255)', 'chance VARCHAR(10)', 'why VARCHAR(255)'] as $col) {
        try { $pdo->exec('ALTER TABLE targets ADD COLUMN ' . $col); } catch (Throwable $e) { /* already there */ }
    }
    $pdo->exec("DELETE FROM meta WHERE k = 'schema'");
    $pdo->exec("INSERT INTO meta (k, v) VALUES ('schema', '5')");
    migrate_v6($pdo);
}

/** A stored requirement-by-requirement fit check per job. */
function migrate_v6(PDO $pdo): void
{
    try { $pdo->exec('ALTER TABLE jobs2 ADD COLUMN fit_check TEXT'); } catch (Throwable $e) { /* already there */ }
    $pdo->exec("DELETE FROM meta WHERE k = 'schema'");
    $pdo->exec("INSERT INTO meta (k, v) VALUES ('schema', '6')");
    migrate_v7($pdo);
}

/** Best fit now starts at 70% (a setting). Open jobs already scored 70 to 74 in a preferred or remote location move up, at no AI cost. */
function migrate_v7(PDO $pdo): void
{
    $pdo->exec("UPDATE jobs2 SET tag = 'best_fit' WHERE tag = 'close_fit' AND match_score >= 70 AND location_class IN ('preferred', 'remote')
        AND (jd_detail IS NULL OR jd_detail <> 'thin') AND status IN ('new', 'to_apply')");
    $pdo->exec("DELETE FROM meta WHERE k = 'schema'");
    $pdo->exec("INSERT INTO meta (k, v) VALUES ('schema', '7')");
    migrate_v8($pdo);
}

/**
 * First-time setup. `onboarded_at` is empty until a user finishes the setup screens; people who were already
 * using the dashboard are marked as done so they are never sent through it. `ext_seen_at` is the last time
 * that user's extension contacted the dashboard.
 */
function migrate_v8(PDO $pdo): void
{
    foreach (['onboarded_at DATETIME', 'ext_seen_at DATETIME'] as $col) {
        try { $pdo->exec('ALTER TABLE users ADD COLUMN ' . $col); } catch (Throwable $e) { /* already there */ }
    }
    $pdo->prepare("UPDATE users SET onboarded_at = ? WHERE onboarded_at IS NULL AND status = 'active' AND (is_admin = 1 OR (resume_text IS NOT NULL AND resume_text <> ''))")
        ->execute([now()]);
    $pdo->exec("DELETE FROM meta WHERE k = 'schema'");
    $pdo->exec("INSERT INTO meta (k, v) VALUES ('schema', '8')");
    migrate_v9($pdo);
}

/**
 * Depth matching. A user keeps up to three named resumes (one is the main one, a copy of users.resume_text).
 * Each real job gets its requirements listed once (jobs2.depth_reqs) and graded against every resume (table depth_grades,
 * one row per job, resume and resume version, so scores before and after a resume change can be compared).
 * Jobs matched before this version are not queued here: nothing is spent until the user asks for a re-check.
 */
function migrate_v9(PDO $pdo): void
{
    $tail = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec('CREATE TABLE IF NOT EXISTS resumes (
        id VARCHAR(32) NOT NULL PRIMARY KEY, user_id VARCHAR(32) NOT NULL, name VARCHAR(80) NOT NULL, body TEXT,
        version INT NOT NULL DEFAULT 1, is_main INT NOT NULL DEFAULT 0, created_at DATETIME, updated_at DATETIME
    )' . $tail);
    $pdo->exec('CREATE TABLE IF NOT EXISTS depth_grades (
        id VARCHAR(40) NOT NULL PRIMARY KEY, job_id VARCHAR(40) NOT NULL, user_id VARCHAR(32) NOT NULL, resume_id VARCHAR(32) NOT NULL,
        resume_version INT NOT NULL DEFAULT 1, depth_score INT, kw_score INT, grades TEXT, missing_kw TEXT, graded_at DATETIME
    )' . $tail);
    foreach (['CREATE INDEX resumes_user ON resumes (user_id)', 'CREATE INDEX depth_job ON depth_grades (job_id)', 'CREATE INDEX depth_user ON depth_grades (user_id, resume_id)'] as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) { /* already there */ }
    }
    // depth_state: NULL never queued, 0 waiting, 2 being graded, 1 graded, 3 not graded (a hard rule rejects the job), -1 failed three times.
    foreach (['depth_state INT', 'depth_tries INT NOT NULL DEFAULT 0', 'depth_claimed DATETIME', 'depth_reqs TEXT', 'depth_score INT', 'kw_score INT',
        'depth_scores TEXT', 'apply_resume VARCHAR(32)', 'applied_resume VARCHAR(32)', 'depth_at DATETIME', 'role_fit VARCHAR(12)'] as $col) {
        try { $pdo->exec('ALTER TABLE jobs2 ADD COLUMN ' . $col); } catch (Throwable $e) { /* already there */ }
    }
    try { $pdo->exec('CREATE INDEX jobs2_depth ON jobs2 (user_id, depth_state)'); } catch (Throwable $e) { /* already there */ }
    // Everyone's present resume becomes their main resume.
    $has = $pdo->prepare('SELECT 1 FROM resumes WHERE user_id = ? LIMIT 1');
    $ins = $pdo->prepare('INSERT INTO resumes (id, user_id, name, body, version, is_main, created_at, updated_at) VALUES (?,?,?,?,1,1,?,?)');
    foreach ($pdo->query("SELECT id, resume_text FROM users WHERE resume_text IS NOT NULL AND resume_text <> ''")->fetchAll() as $u) {
        $has->execute([$u['id']]);
        if (!$has->fetchColumn()) $ins->execute([uid(), $u['id'], 'Main resume', $u['resume_text'], now(), now()]);
    }
    $pdo->exec("DELETE FROM meta WHERE k = 'schema'");
    $pdo->exec("INSERT INTO meta (k, v) VALUES ('schema', '9')");
}

// ---------- HTTP helpers ----------
function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function body(): array
{
    static $d = null;
    if ($d === null) {
        $d = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($d)) $d = [];
    }
    return $d;
}

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_set_cookie_params([
        'lifetime' => 60 * 60 * 24 * 30,
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_name('jobsdash');
    session_start();
}

function user_by(string $col, string $val): ?array
{
    if ($val === '' || !in_array($col, ['id', 'username', 'api_token', 'invite_code'], true)) return null;
    $st = db()->prepare("SELECT * FROM users WHERE $col = ?");
    $st->execute([$val]);
    $u = $st->fetch();
    if (!$u) return null;
    $u['prefs'] = array_merge(default_prefs(), (array) json_decode((string) $u['prefs'], true));
    $u['profile'] = (array) json_decode((string) $u['profile'], true);
    return $u;
}

/** The signed-in user: dashboard session, or the extension token header. */
function current_user(): ?array
{
    static $u = false;
    if ($u !== false) return $u;
    $u = null;
    $token = (string) ($_SERVER['HTTP_X_API_TOKEN'] ?? '');
    if ($token !== '') {
        $u = user_by('api_token', $token);
        // Remember that this person's extension is connected (at most one write every ten minutes).
        if ($u && $u['status'] === 'active' && (empty($u['ext_seen_at']) || time() - (int) strtotime($u['ext_seen_at'] . ' UTC') > 600)) {
            try { db()->prepare('UPDATE users SET ext_seen_at = ? WHERE id = ?')->execute([now(), $u['id']]); } catch (Throwable $e) { /* not worth failing a request */ }
        }
    } else {
        start_session();
        if (!empty($_SESSION['uid'])) {
            $u = user_by('id', (string) $_SESSION['uid']);
            if ($u && $_SERVER['REQUEST_METHOD'] === 'POST') {
                $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
                if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]) json_out(['error' => 'Bad origin'], 403);
            }
        }
    }
    if ($u && $u['status'] !== 'active') $u = null;
    return $u;
}

function require_user(): array
{
    $u = current_user();
    if (!$u) json_out(['error' => 'Not logged in'], 401);
    return $u;
}

function require_admin(): array
{
    $u = require_user();
    if (empty($u['is_admin'])) json_out(['error' => 'Admins only'], 403);
    return $u;
}

/**
 * A city and the other names it goes by, lower case, so "Gurgaon" matches a user who wrote "Gurugram".
 */
function city_names(string $city): array
{
    $c = mb_strtolower(trim($city));
    if ($c === '') return [];
    foreach ([['gurugram', 'gurgaon'], ['bengaluru', 'bangalore'], ['mumbai', 'bombay'], ['chennai', 'madras'], ['kolkata', 'calcutta'], ['pune', 'poona'],
        ['kochi', 'cochin'], ['mysuru', 'mysore'], ['vadodara', 'baroda'], ['thiruvananthapuram', 'trivandrum'], ['puducherry', 'pondicherry'],
        ['new york', 'nyc'], ['ho chi minh city', 'saigon']] as $group) {
        foreach ($group as $name) if (str_contains($c, $name)) return array_values(array_unique(array_merge([$c], $group)));
    }
    return [$c];
}

function arr($v): array
{
    if (is_string($v)) $v = json_decode($v, true);
    return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
}

function cut(?string $s, int $n): string
{
    return mb_substr((string) $s, 0, $n);
}

function str_list($v, int $max = 12, int $len = 80): array
{
    if (is_string($v)) $v = preg_split('/[\r\n,]+/', $v);
    $out = [];
    foreach ((array) $v as $x) {
        if (!is_string($x)) continue;
        $x = trim($x);
        if ($x !== '') $out[] = cut($x, $len);
    }
    return array_slice(array_values(array_unique($out)), 0, $max);
}
