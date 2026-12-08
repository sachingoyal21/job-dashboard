<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/bootstrap.php';
$user = require_user();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);

$b = body();
$id = (string) ($b['id'] ?? '');
$pdo = db();
$own = $pdo->prepare('SELECT 1 FROM jobs2 WHERE id = ? AND user_id = ?');
$own->execute([$id, $user['id']]);
if (!$own->fetchColumn()) json_out(['error' => 'Job not found'], 404);

if (isset($b['status'])) {
    $ok = ['new', 'to_apply', 'applied', 'followed_up', 'interview', 'offer', 'rejected', 'skipped'];
    if (!in_array($b['status'], $ok, true)) json_out(['error' => 'Unknown status'], 400);
    $pdo->prepare('UPDATE jobs2 SET status = ?, updated_at = ? WHERE id = ?')->execute([$b['status'], now(), $id]);
    if ($b['status'] === 'applied') {
        $pdo->prepare('UPDATE jobs2 SET applied_at = ? WHERE id = ? AND applied_at IS NULL')->execute([now(), $id]);
        // Remember which resume went out: the recommended one, unless the user says otherwise below.
        $pdo->prepare('UPDATE jobs2 SET applied_resume = apply_resume WHERE id = ? AND applied_resume IS NULL')->execute([$id]);
    }
}
if (array_key_exists('applied_resume', $b)) {
    $rid = is_string($b['applied_resume']) ? $b['applied_resume'] : '';
    $mine = $pdo->prepare('SELECT 1 FROM resumes WHERE id = ? AND user_id = ?');
    $mine->execute([$rid, $user['id']]);
    $pdo->prepare('UPDATE jobs2 SET applied_resume = ?, updated_at = ? WHERE id = ?')->execute([$mine->fetchColumn() ? $rid : null, now(), $id]);
}
foreach (['notes' => 5000, 'draft_subject' => 300, 'draft_body' => 6000, 'dm_body' => 2000] as $field => $max) {
    if (isset($b[$field]) && is_string($b[$field])) {
        $pdo->prepare("UPDATE jobs2 SET $field = ?, updated_at = ? WHERE id = ?")->execute([cut($b[$field], $max), now(), $id]);
    }
}
json_out(['ok' => true]);
