<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
// Das KI-Gedächtnis gehört dem Nutzer: ansehen, ändern, löschen. POST {add} | {id, text} | {delete: id} | {clear: true}
$u = auth_user();
$id = (int) $u['id'];
$db = app_db();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $b = read_json();
    $text = fn($t) => trim(mb_substr(strip_tags((string) $t), 0, 200));
    if (!empty($b['clear'])) $db->prepare('DELETE FROM app_memory WHERE user_id=?')->execute([$id]);
    elseif (isset($b['delete'])) $db->prepare('DELETE FROM app_memory WHERE id=? AND user_id=?')->execute([(int) $b['delete'], $id]);
    elseif (isset($b['id']) && $text($b['text'] ?? '') !== '') $db->prepare('UPDATE app_memory SET text=? WHERE id=? AND user_id=?')->execute([$text($b['text']), (int) $b['id'], $id]);
    elseif ($text($b['add'] ?? '') !== '' && count(memory_of($id)) < 100) $db->prepare('INSERT INTO app_memory (user_id, text) VALUES (?, ?)')->execute([$id, $text($b['add'])]);
}
respond(['ok' => true, 'memory' => memory_of($id)]);
