<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
// GET: gespeicherter Stand. POST {data, baseVersion}: speichern, wenn baseVersion zum Server passt, sonst 409 mit Serverstand.
$u = auth_user();
$db = app_db();
$load = function () use ($db, $u): array {
    $st = $db->prepare('SELECT blob, version, updated_at FROM app_data WHERE user_id=?');
    $st->execute([$u['id']]);
    $row = $st->fetch();
    $st->closeCursor(); // siehe auth_user
    return $row ? ['data' => json_decode($row['blob'], true), 'version' => (int) $row['version'], 'updatedAt' => $row['updated_at']] : ['data' => null, 'version' => 0, 'updatedAt' => null];
};
$cur = $load();
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') respond(['ok' => true] + $cur);
$b = read_json();
if (!is_array($b['data'] ?? null)) respond(['ok' => false, 'error' => 'bad_request'], 400);
$blob = json_encode($b['data'], JSON_UNESCAPED_UNICODE);
if (strlen($blob) > MAX_BLOB) respond(['ok' => false, 'error' => 'Deine Daten sind zu groß für den Sync.'], 413);
if ((int) ($b['baseVersion'] ?? -1) !== $cur['version']) respond(['ok' => false, 'error' => 'conflict'] + $cur, 409);
$v = $cur['version'] + 1;
$now = gmdate('Y-m-d\TH:i:s\Z');
// Version beim Schreiben noch einmal prüfen: Speichern zwei Geräte im selben Moment, gewinnt genau eines, das andere bekommt 409.
$w = $db->prepare($cur['version'] ? 'UPDATE app_data SET blob=?, version=?, updated_at=? WHERE user_id=? AND version=?' : 'INSERT OR IGNORE INTO app_data (blob, version, updated_at, user_id) VALUES (?, ?, ?, ?)');
$w->execute([$blob, $v, $now, $u['id'], ...($cur['version'] ? [$cur['version']] : [])]);
if (!$w->rowCount()) respond(['ok' => false, 'error' => 'conflict'] + $load(), 409);
respond(['ok' => true, 'version' => $v, 'updatedAt' => $now]);
