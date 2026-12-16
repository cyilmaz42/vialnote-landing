<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
// GET: gespeicherter Stand. POST {data, baseVersion}: speichern, wenn baseVersion zum Server passt, sonst 409 mit Serverstand.
$u = auth_user();
$db = app_db();
$st = $db->prepare('SELECT blob, version, updated_at FROM app_data WHERE user_id=?');
$st->execute([$u['id']]);
$row = $st->fetch();
$cur = $row ? ['data' => json_decode($row['blob'], true), 'version' => (int) $row['version'], 'updatedAt' => $row['updated_at']] : ['data' => null, 'version' => 0, 'updatedAt' => null];
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') respond(['ok' => true] + $cur);
$b = read_json();
if (!is_array($b['data'] ?? null)) respond(['ok' => false, 'error' => 'bad_request'], 400);
$blob = json_encode($b['data'], JSON_UNESCAPED_UNICODE);
if (strlen($blob) > MAX_BLOB) respond(['ok' => false, 'error' => 'Deine Daten sind zu groß für den Sync.'], 413);
if ((int) ($b['baseVersion'] ?? -1) !== $cur['version']) respond(['ok' => false, 'error' => 'conflict'] + $cur, 409);
$v = $cur['version'] + 1;
$now = gmdate('Y-m-d\TH:i:s\Z');
$db->prepare('INSERT OR REPLACE INTO app_data (user_id, blob, version, updated_at) VALUES (?, ?, ?, ?)')->execute([$u['id'], $blob, $v, $now]);
respond(['ok' => true, 'version' => $v, 'updatedAt' => $now]);
