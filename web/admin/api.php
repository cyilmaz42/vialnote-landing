<?php
declare(strict_types=1);
// JSON-Schnittstelle für Dashboard und spätere Admin-App.
// Auth: Dashboard-Session, oder Header "Authorization: Bearer <admin_token>" (nur lesend, für die App).
require __DIR__ . '/../../private/admin_boot.php';

$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$token = (string) cfg('admin_token');
$viaToken = strlen($token) >= 20 && hash_equals("Bearer $token", $auth);
if (!$viaToken && !logged_in()) respond(['ok' => false, 'error' => 'unauthorized'], 401);

$r = (string) ($_GET['r'] ?? '');
if ($r === 'stats' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') respond(['ok' => true] + admin_stats($db));

if ($r === 'ai') {
    // Nur aus dem Dashboard (Session + CSRF), damit der KI-Schlüssel nicht über den App-Token nutzbar ist.
    if ($viaToken || !hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) ($_SERVER['HTTP_X_CSRF'] ?? ''))) respond(['ok' => false, 'error' => 'forbidden'], 403);
    $body = require_post();
    $kind = (string) ($body['kind'] ?? '');
    $extra = mb_substr(trim((string) ($body['extra'] ?? '')), 0, 2000);
    if ($kind === 'free') {
        $prompt = $extra;
    } elseif (isset($SCHEMA[$kind])) {
        $st = $db->prepare('SELECT * FROM ' . tbl($kind) . ' WHERE id=?');
        $st->execute([(int) ($body['id'] ?? 0)]);
        // Formularwerte (noch nicht gespeichert) haben Vorrang vor der Datenbank
        $row = array_merge($st->fetch() ?: [], array_intersect_key((array) ($body['fields'] ?? []), $SCHEMA[$kind]['fields']));
        $prompt = ai_prompt($kind, $row, $extra, $SCHEMA[$kind]);
    } else {
        respond(['ok' => false, 'error' => 'bad_request'], 400);
    }
    if ($prompt === '') respond(['ok' => false, 'error' => 'Bitte beschreibe, was die KI schreiben soll.'], 400);
    $_SESSION['t'] = time();
    session_write_close(); // KI braucht ein paar Sekunden; andere Tabs nicht blockieren
    $res = ai_generate($prompt);
    respond($res, $res['ok'] ? 200 : 502);
}
respond(['ok' => false, 'error' => 'not_found'], 404);
