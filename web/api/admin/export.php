<?php
require __DIR__ . '/../../../private/lib.php';

// GET /api/admin/export.php  (Header: Authorization: Bearer <admin_token>)
// ?emails=1 adds the confirmed addresses (only needed for the launch mail).
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$token = (string) cfg('admin_token');
if (strlen($token) < 20 || !hash_equals("Bearer $token", $auth)) respond(['error' => 'unauthorized'], 401);

$db = db();
$subs = $db->query('SELECT status, COUNT(*) AS n FROM subscribers GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
$rows = $db->query('SELECT votes, wish, current_tool, created_at FROM feedback ORDER BY id')->fetchAll();

$votes = [];
$tools = [];
$wishes = [];
foreach ($rows as $r) {
    $v = json_decode($r['votes'], true);
    foreach ($v as $id) $votes[$id] = ($votes[$id] ?? 0) + 1;
    if ($r['current_tool']) $tools[$r['current_tool']] = ($tools[$r['current_tool']] ?? 0) + 1;
    if ($r['wish']) $wishes[] = ['text' => $r['wish'], 'votes' => $v, 'created_at' => $r['created_at']];
}
arsort($votes);
$out = [
    'generated_at' => gmdate('c'),
    'subscribers' => (object) $subs,
    'feedback_count' => count($rows),
    'votes_ranking' => array_map(fn($k, $n) => ['feature' => $k, 'count' => $n], array_keys($votes), $votes),
    'current_tools' => (object) $tools,
    'wishes' => $wishes,
];
if (($_GET['emails'] ?? '') === '1') {
    $out['confirmed_emails'] = $db->query("SELECT email, confirmed_at FROM subscribers WHERE status='confirmed' ORDER BY confirmed_at")->fetchAll();
}
respond($out);
