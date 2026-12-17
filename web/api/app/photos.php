<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
// Fortschrittsfotos im Konto (nur wenn der Nutzer das in der App oder im Web-Konto einschaltet).
// GET: Liste. GET ?id=: das Bild. POST {id, data(base64)}: speichern. POST {delete: id}: löschen.
// Dateien liegen außerhalb des Webroots in data/photos/<user>/, das Bild gibt es nur mit gültigem Token.
const PHOTO_MAX = 2_500_000; // Bytes je Foto
const PHOTO_COUNT = 500;     // Fotos je Konto
$u = auth_user();
$dir = photo_dir((int) $u['id']);
$db = app_db();
$id = (string) ($_GET['id'] ?? '');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    if ($id === '') {
        $st = $db->prepare('SELECT id, at, bytes FROM app_photos WHERE user_id=? ORDER BY at DESC');
        $st->execute([$u['id']]);
        respond(['ok' => true, 'photos' => $st->fetchAll()]);
    }
    $st = $db->prepare('SELECT mime FROM app_photos WHERE user_id=? AND id=?');
    $st->execute([$u['id'], $id]);
    $mime = $st->fetchColumn();
    $file = $dir . '/' . $id;
    if (!$mime || !preg_match('/^[a-z0-9]{6,40}$/', $id) || !is_file($file)) respond(['ok' => false, 'error' => 'not_found'], 404);
    header('Content-Type: ' . $mime);
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

$b = read_json();
if (isset($b['delete'])) {
    $del = (string) $b['delete'];
    if (!preg_match('/^[a-z0-9]{6,40}$/', $del)) respond(['ok' => false, 'error' => 'bad_request'], 400);
    $db->prepare('DELETE FROM app_photos WHERE user_id=? AND id=?')->execute([$u['id'], $del]);
    @unlink($dir . '/' . $del);
    respond(['ok' => true]);
}
$id = (string) ($b['id'] ?? '');
if (!preg_match('/^[a-z0-9]{6,40}$/', $id)) respond(['ok' => false, 'error' => 'bad_request'], 400);
$raw = base64_decode((string) ($b['data'] ?? ''), true);
if ($raw === false || $raw === '') respond(['ok' => false, 'error' => 'bad_request'], 400);
if (strlen($raw) > PHOTO_MAX) respond(['ok' => false, 'error' => 'Das Foto ist zu groß (höchstens 2,5 MB).'], 413);
$info = @getimagesizefromstring($raw);
$mime = $info['mime'] ?? '';
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) respond(['ok' => false, 'error' => 'Nur JPG, PNG oder WebP.'], 415);
$st = $db->prepare('SELECT COUNT(*) FROM app_photos WHERE user_id=?');
$st->execute([$u['id']]);
if ((int) $st->fetchColumn() >= PHOTO_COUNT) respond(['ok' => false, 'error' => 'Höchstens 500 Fotos im Konto.'], 413);
if (!is_dir($dir)) mkdir($dir, 0700, true);
file_put_contents($dir . '/' . $id, $raw);
$at = preg_match('/^\d{4}-\d\d-\d\dT[\d:.]+Z$/', (string) ($b['at'] ?? '')) ? $b['at'] : gmdate('Y-m-d\TH:i:s\Z');
$db->prepare('INSERT OR REPLACE INTO app_photos (id, user_id, at, mime, bytes) VALUES (?, ?, ?, ?, ?)')->execute([$id, $u['id'], $at, $mime, strlen($raw)]);
respond(['ok' => true]);
