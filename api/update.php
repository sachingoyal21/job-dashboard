<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/bootstrap.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'POST only'], 405);

$b = body();
$id = (string) ($b['id'] ?? '');
$pdo = db();
if ($id === '') json_out(['error' => 'id missing'], 400);

if (isset($b['status'])) {
    $ok = ['new', 'to_apply', 'applied', 'followed_up', 'interview', 'offer', 'rejected', 'skipped'];
    if (!in_array($b['status'], $ok, true)) json_out(['error' => 'Unknown status'], 400);
    $pdo->prepare('UPDATE jobs SET status = ?, updated_at = ? WHERE post_id = ?')->execute([$b['status'], now(), $id]);
    if ($b['status'] === 'applied') {
        $pdo->prepare('UPDATE jobs SET applied_at = ? WHERE post_id = ? AND applied_at IS NULL')->execute([now(), $id]);
    }
}
foreach (['notes' => 5000, 'draft_subject' => 300, 'draft_body' => 6000, 'dm_body' => 2000] as $field => $max) {
    if (isset($b[$field]) && is_string($b[$field])) {
        $pdo->prepare("UPDATE jobs SET $field = ?, updated_at = ? WHERE post_id = ?")->execute([cut($b[$field], $max), now(), $id]);
    }
}
json_out(['ok' => true]);
