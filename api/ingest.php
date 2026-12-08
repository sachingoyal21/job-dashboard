<?php
// Receives job posts from the Chrome extension (identified by the user's extension token).
declare(strict_types=1);
require_once __DIR__ . '/../lib/bootstrap.php';

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, X-Api-Token');
header('Access-Control-Allow-Methods: POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit;
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);
if (($_SERVER['HTTP_X_API_TOKEN'] ?? '') === '') json_out(['error' => 'Bad token'], 401);
$user = current_user();
if (!$user) json_out(['error' => 'Bad token'], 401);

$jobs = body()['jobs'] ?? [];
if (!is_array($jobs)) json_out(['error' => 'jobs must be a list'], 400);
$jobs = array_slice($jobs, 0, 50);

$pdo = db();
$find = $pdo->prepare('SELECT post_text FROM jobs2 WHERE id = ?');
$same = $pdo->prepare('SELECT id, post_text FROM jobs2 WHERE user_id = ? AND fp = ? AND dup_of IS NULL AND id <> ? LIMIT 1');
$ins = $pdo->prepare('INSERT INTO jobs2 (id, user_id, post_id, url, author, headline, author_url, posted_ago, post_text, card_text,
    emails, phones, links, job_links, source, job_score, captured_at, updated_at, fp) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$upd = $pdo->prepare('UPDATE jobs2 SET post_text = ?, emails = ?, phones = ?, links = ?, job_links = ?, ai_done = 0, ai_tries = 0, depth_state = NULL, depth_reqs = NULL, updated_at = ? WHERE id = ?');
$added = 0;
$updated = 0;
$dupes = 0;
$tooOld = 0;
$url = fn($u) => is_string($u) && preg_match('~^https?://~i', $u) ? cut($u, 2000) : '';
foreach ($jobs as $j) {
    if (!is_array($j) || empty($j['id']) || !is_string($j['id']) || empty($j['text']) || !is_string($j['text'])) continue;
    // Freshness rule: a post that says it was published too long ago is not kept at all.
    if (too_old((string) ($j['postedAgo'] ?? ''), now(), $user['prefs'])) { $tooOld++; continue; }
    $postId = cut($j['id'], 190);
    $id = sha1($user['id'] . '|' . $postId);
    $text = cut($j['text'], 12000);
    $lists = [];
    foreach (['emails', 'phones', 'links', 'jobLinks'] as $k) $lists[$k] = json_encode(array_slice(arr($j[$k] ?? []), 0, 20));
    $find->execute([$id]);
    $old = $find->fetchColumn();
    $fp = fingerprint((string) ($j['author'] ?? ''), $text);
    if ($old === false) {
        // The same post seen earlier under a different id (LinkedIn gives no stable id on the new layout).
        $same->execute([$user['id'], $fp, $id]);
        if ($twin = $same->fetch()) {
            $dupes++;
            // A post first saved without its link gets the link once the extension can read it.
            if ($url($j['url'] ?? '') !== '') $pdo->prepare("UPDATE jobs2 SET url = ? WHERE id = ? AND (url IS NULL OR url = '')")->execute([$url($j['url']), $twin['id']]);
            if (mb_strlen($text) > mb_strlen((string) $twin['post_text']) + 40) {
                $upd->execute([$text, $lists['emails'], $lists['phones'], $lists['links'], $lists['jobLinks'], now(), $twin['id']]);
                $updated++;
            }
            continue;
        }
    }
    if ($old === false) {
        $ins->execute([
            $id, $user['id'], $postId, $url($j['url'] ?? ''), cut((string) ($j['author'] ?? ''), 250), cut((string) ($j['headline'] ?? ''), 500),
            $url($j['authorUrl'] ?? ''), cut((string) ($j['postedAgo'] ?? ''), 40), $text, cut((string) ($j['cardText'] ?? ''), 2000),
            $lists['emails'], $lists['phones'], $lists['links'], $lists['jobLinks'], in_array($j['source'] ?? '', ['search', 'naukri'], true) ? $j['source'] : 'feed',
            (int) ($j['jobScore'] ?? 0), now(), now(), $fp,
        ]);
        $added++;
    } elseif (mb_strlen($text) > mb_strlen((string) $old) + 40) {
        // The fuller text arrived later (after "see more"): store it and let the AI read it again.
        $upd->execute([$text, $lists['emails'], $lists['phones'], $lists['links'], $lists['jobLinks'], now(), $id]);
        $updated++;
    }
}
json_out(['ok' => true, 'added' => $added, 'updated' => $updated, 'duplicates' => $dupes]);
