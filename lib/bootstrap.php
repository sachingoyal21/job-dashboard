<?php
declare(strict_types=1);

// ---------- Config ----------
// Secrets live in config.php on the server (blocked by .htaccess, never in Git).
function cfg(): array
{
    static $c = null;
    if ($c !== null) return $c;
    $paths = [(string) getenv('JOBS_CONFIG'), dirname(__DIR__, 2) . '/jobs-config.php', dirname(__DIR__) . '/config.php'];
    foreach ($paths as $p) {
        if ($p !== '' && is_file($p)) {
            $c = require $p;
            // Password and AI key entered on the one-time setup screen.
            $local = dirname($p) . '/local-secrets.php';
            if (is_file($local)) $c = array_merge($c, (array) require $local);
            $c['_dir'] = dirname($p);
            return $c;
        }
    }
    http_response_code(500);
    exit('Setup incomplete: config.php is missing.');
}

// ---------- Database ----------
function db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $c = cfg();
    $pdo = new PDO($c['db_dsn'], $c['db_user'] ?? null, $c['db_pass'] ?? null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $pdo->exec('CREATE TABLE IF NOT EXISTS jobs (
        post_id VARCHAR(190) NOT NULL PRIMARY KEY,
        url TEXT, author VARCHAR(255), headline TEXT, author_url TEXT, posted_ago VARCHAR(40),
        post_text TEXT, card_text TEXT, emails TEXT, phones TEXT, links TEXT, job_links TEXT,
        source VARCHAR(20), job_score INT, captured_at DATETIME,
        ai_done INT NOT NULL DEFAULT 0, ai_tries INT NOT NULL DEFAULT 0,
        is_job INT, role VARCHAR(255), company VARCHAR(255), title_match VARCHAR(20),
        exp_min FLOAT, exp_max FLOAT, location_text VARCHAR(255), location_class VARCHAR(20),
        work_mode VARCHAR(20), working_days VARCHAR(10), apply_methods VARCHAR(100),
        apply_email VARCHAR(255), apply_link TEXT, domain_match INT, summary TEXT,
        tag VARCHAR(20), reasons TEXT,
        status VARCHAR(20) NOT NULL DEFAULT \'new\', notes TEXT, applied_at DATETIME,
        draft_subject TEXT, draft_body TEXT, dm_body TEXT, updated_at DATETIME
    )' . ($mysql ? ' DEFAULT CHARSET=utf8mb4' : ''));
    return $pdo;
}

function now(): string
{
    return gmdate('Y-m-d H:i:s');
}

// ---------- HTTP helpers ----------
function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function body(): array
{
    $d = json_decode((string) file_get_contents('php://input'), true);
    return is_array($d) ? $d : [];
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

function logged_in(): bool
{
    start_session();
    return !empty($_SESSION['ok']);
}

// Dashboard API calls: must be logged in, and POSTs must come from this site.
function require_login(): void
{
    if (!logged_in()) json_out(['error' => 'Not logged in'], 401);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
        if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]) {
            json_out(['error' => 'Bad origin'], 403);
        }
    }
}

// Dashboard login, or the extension token (used for maintenance checks).
function require_login_or_token(): void
{
    $token = (string) ($_SERVER['HTTP_X_API_TOKEN'] ?? '');
    $expected = (string) (cfg()['api_token'] ?? '');
    if ($token !== '' && $expected !== '' && hash_equals($expected, $token)) return;
    require_login();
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
