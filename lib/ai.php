<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/rules.php';

function profile(): array
{
    static $p = null;
    return $p ??= require __DIR__ . '/profile.php';
}

function claude(string $system, string $user, int $maxTokens = 4000): string
{
    $c = cfg();
    $ch = curl_init($c['ai_endpoint'] ?? 'https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => [
            'content-type: application/json',
            'x-api-key: ' . ($c['anthropic_key'] ?? ''),
            'anthropic-version: 2023-06-01',
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => $c['ai_model'] ?? 'claude-haiku-5-5',
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('AI request failed: ' . $err);
    $data = json_decode((string) $raw, true);
    if ($code !== 200) throw new RuntimeException('AI error ' . $code . ': ' . ($data['error']['message'] ?? cut((string) $raw, 200)));
    $text = '';
    foreach ($data['content'] ?? [] as $block) if (($block['type'] ?? '') === 'text') $text .= $block['text'];
    return $text;
}

// Pulls the first JSON array/object out of a model reply.
function extract_json(string $text, string $open, string $close)
{
    $a = strpos($text, $open);
    $b = strrpos($text, $close);
    if ($a === false || $b === false || $b <= $a) return null;
    return json_decode(substr($text, $a, $b - $a + 1), true);
}

function pending_count(): int
{
    return (int) db()->query('SELECT COUNT(*) FROM jobs WHERE ai_done = 0')->fetchColumn();
}

/** Scores one batch of unscored posts. Returns ['scored' => n, 'remaining' => n]. */
function score_batch(int $limit = 8): array
{
    $pdo = db();
    $rows = $pdo->query('SELECT * FROM jobs WHERE ai_done = 0 ORDER BY captured_at ASC LIMIT ' . $limit)->fetchAll();
    if (!$rows) return ['scored' => 0, 'remaining' => 0];
    $p = profile();

    $system = "You screen LinkedIn posts for one job seeker. Read every post completely, including the full job description, "
        . "then return facts about it. Be literal: report only what the post says, use null or \"unknown\" when it does not say.\n\n"
        . "The candidate's target titles (title_match = \"exact\"):\n- " . implode("\n- ", $p['titles_exact']) . "\n"
        . "Related titles (title_match = \"related\"):\n- " . implode("\n- ", $p['titles_related']) . "\n"
        . "Anything else (engineering, sales, marketing, design, HR, project manager in non-tech, internships, etc.) is \"unrelated\".\n"
        . "Candidate's domains: " . $p['domains'] . "\n\n"
        . "Return ONLY a JSON array, one object per post, with these keys:\n"
        . "id (string, copied exactly), is_job (true only if the post advertises an open position someone can apply to; "
        . "false for job seekers, new-job announcements, advice, course ads),\n"
        . "role (the job title; if several roles are listed pick the one closest to the candidate's titles), company (string or null),\n"
        . "title_match (\"exact\" | \"related\" | \"unrelated\"),\n"
        . "exp_min, exp_max (numbers in years or null; \"5+ years\" -> 5 and null; \"3-6 yrs\" -> 3 and 6; not stated -> null and null),\n"
        . "location_text (as written, or null),\n"
        . "location_class (\"gurugram\" for Gurugram/Gurgaon; \"delhi_noida\" for Delhi, New Delhi, Noida, Greater Noida or a bare \"Delhi NCR\"; "
        . "\"remote\" for fully remote / work from home; \"other\" for any other city or country, including hybrid there; \"unknown\" if not stated. "
        . "If several locations are listed, choose the best one for the candidate in this order: gurugram, remote, delhi_noida, other),\n"
        . "work_mode (\"office\" | \"hybrid\" | \"remote\" | \"unknown\"),\n"
        . "working_days (\"5\" | \"6\" | \"unknown\"; \"6\" also for Mon-Sat or alternate Saturdays working),\n"
        . "apply_methods (array containing any of \"email\", \"dm\", \"link\": email = send CV to an email address; "
        . "dm = message / DM / comment on the post; link = a URL, careers page, form or LinkedIn job link),\n"
        . "apply_email (string or null), apply_link (string or null), domain_match (true if the role is in the candidate's domains),\n"
        . "summary (one sentence, max 25 words).";

    $user = "Posts:\n";
    foreach ($rows as $row) {
        $user .= "\n<post id=\"" . $row['post_id'] . "\">\n"
            . 'Posted by: ' . $row['author'] . ' — ' . cut($row['headline'], 200) . "\n"
            . 'Emails found: ' . implode(', ', arr($row['emails'])) . "\n"
            . 'Links found: ' . implode(', ', array_merge(arr($row['job_links']), arr($row['links']))) . "\n"
            . "Text:\n" . cut($row['post_text'], 6000) . "\n"
            . ($row['card_text'] ? "Attached card:\n" . cut($row['card_text'], 600) . "\n" : '')
            . "</post>\n";
    }

    $byId = [];
    $error = null;
    try {
        $out = extract_json(claude($system, $user), '[', ']');
        foreach (is_array($out) ? $out : [] as $o) if (is_array($o) && isset($o['id'])) $byId[(string) $o['id']] = $o;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
    if ($error !== null) {
        // The AI call itself failed (key, model, network): leave the posts untouched so they are retried.
        @file_put_contents(cfg()['_dir'] . '/last-ai-error.txt', now() . ' ' . $error . "\n");
        return ['scored' => 0, 'remaining' => pending_count(), 'error' => $error];
    }

    $upd = $pdo->prepare('UPDATE jobs SET ai_done = 1, is_job = ?, role = ?, company = ?, title_match = ?, exp_min = ?, exp_max = ?,
        location_text = ?, location_class = ?, work_mode = ?, working_days = ?, apply_methods = ?, apply_email = ?, apply_link = ?,
        domain_match = ?, summary = ?, tag = ?, reasons = ?, updated_at = ? WHERE post_id = ?');
    $fail = $pdo->prepare('UPDATE jobs SET ai_tries = ai_tries + 1, ai_done = CASE WHEN ai_tries >= 2 THEN -1 ELSE 0 END WHERE post_id = ?');
    $scored = 0;
    foreach ($rows as $row) {
        $o = $byId[$row['post_id']] ?? null;
        if (!$o) {
            $fail->execute([$row['post_id']]);
            continue;
        }
        $emails = arr($row['emails']);
        $links = array_merge(arr($row['job_links']), arr($row['links']));
        $methods = array_values(array_intersect(['email', 'dm', 'link'], is_array($o['apply_methods'] ?? null) ? $o['apply_methods'] : []));
        $applyEmail = is_string($o['apply_email'] ?? null) && filter_var($o['apply_email'], FILTER_VALIDATE_EMAIL) ? $o['apply_email'] : ($emails[0] ?? null);
        $applyLink = is_string($o['apply_link'] ?? null) && preg_match('~^https?://~i', $o['apply_link']) ? $o['apply_link'] : ($links[0] ?? null);
        if ($applyEmail && !in_array('email', $methods, true)) $methods[] = 'email';
        if (in_array('email', $methods, true) && !$applyEmail) $methods = array_values(array_diff($methods, ['email']));
        if (in_array('link', $methods, true) && !$applyLink) $methods = array_values(array_diff($methods, ['link']));
        [$tag, $reasons] = tag_job($o, $p);
        $num = fn($v) => is_numeric($v) ? (float) $v : null;
        $upd->execute([
            empty($o['is_job']) ? 0 : 1, cut((string) ($o['role'] ?? ''), 250), cut((string) ($o['company'] ?? ''), 250),
            cut((string) ($o['title_match'] ?? ''), 20), $num($o['exp_min'] ?? null), $num($o['exp_max'] ?? null),
            cut((string) ($o['location_text'] ?? ''), 250), cut((string) ($o['location_class'] ?? 'unknown'), 20),
            cut((string) ($o['work_mode'] ?? 'unknown'), 20), cut((string) ($o['working_days'] ?? 'unknown'), 10),
            json_encode($methods), $applyEmail, $applyLink, empty($o['domain_match']) ? 0 : 1,
            cut((string) ($o['summary'] ?? ''), 500), $tag, json_encode($reasons, JSON_UNESCAPED_UNICODE), now(), $row['post_id'],
        ]);
        $scored++;
    }
    return ['scored' => $scored, 'remaining' => pending_count(), 'error' => $error];
}

/** Writes an application email or LinkedIn DM for one job. */
function draft_message(array $job, string $type): array
{
    $p = profile();
    $system = "You write short job-application messages for {$p['name']}. Plain, specific, human. No flattery, no buzzwords, "
        . "no \"I hope this finds you well\", no exclamation marks. Use only facts from the candidate profile; never invent experience. "
        . "Mention the one or two achievements most relevant to this role.\n\nCandidate profile:\n{$p['summary']}\n"
        . "Phone: {$p['phone']} · LinkedIn: {$p['linkedin']}";
    $post = "Job post by {$job['author']} ({$job['headline']}):\n" . cut($job['post_text'], 5000)
        . "\n\nRole: {$job['role']}\nCompany: {$job['company']}";
    if ($type === 'dm') {
        $user = $post . "\n\nWrite a LinkedIn message to the poster: max 70 words, greet them by first name, say which role, "
            . "one relevant line about the candidate, offer to share the resume. Return ONLY the message text, nothing before or after it.";
    } else {
        $user = $post . "\n\nWrite an application email: 90-130 words, greet the poster by first name if known, state the role, "
            . "2 short paragraphs on fit, say the resume is attached, sign off with name, phone and LinkedIn. "
            . "Subject format: \"Application – <role> – {$p['name']}\" (follow any subject format the post asks for instead). "
            . "Return ONLY this, with nothing before or after it:\nSubject: <subject line>\n\n<email body>";
    }
    $raw = claude($system, $user, 2000);
    $text = trim(preg_replace('/^```\w*\s*|\s*```$/', '', trim($raw)));
    $subject = '';
    if ($type !== 'dm' && preg_match('/^\s*\**Subject:\**\s*(.+)\R+/i', $text, $m)) {
        $subject = trim($m[1], " *\t");
        $text = trim(substr($text, strlen($m[0])));
    }
    if ($text === '') {
        @file_put_contents(cfg()['_dir'] . '/last-ai-error.txt', now() . ' empty draft; raw reply: ' . cut($raw, 500) . "\n");
        throw new RuntimeException('The AI returned an empty draft. Try again.');
    }
    return ['subject' => $subject, 'body' => $text];
}
