<?php
declare(strict_types=1);
// Instagram-Automat.
//  GET  /api/ig.php?k=<Cron-Schlüssel>  -> fällige freigegebene Beiträge posten (Cron alle 5 Min.; ohne &, damit die Cron-Shell die URL nicht zerlegt)
//  POST /api/ig.php?r=upload  (Bearer Deploy-Schlüssel, Rohdaten als Body, Header X-Upload-Id, X-Name, X-Offset, X-Final, optional X-Row)
require __DIR__ . '/../../private/lib.php';
require __DIR__ . '/../../private/admin_ig.php';
date_default_timezone_set('Europe/Berlin');
header('X-Robots-Tag: noindex, nofollow');

$r = (string) ($_GET['r'] ?? (isset($_GET['k']) ? 'cron' : ''));
if ($r === 'cron') {
    $key = ig_get('ig_cron_key');
    if ($key === '' || !hash_equals($key, (string) ($_GET['k'] ?? ''))) respond(['ok' => false, 'error' => 'auth'], 403);
    respond(['ok' => true, 'result' => ig_run()]);
}

if ($r === 'upload' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $hashFile = dirname(__DIR__, 2) . '/private/deploy_key.sha256';
    $hash = is_file($hashFile) ? strtolower(trim((string) file_get_contents($hashFile))) : '';
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    $key = preg_match('/^Bearer\s+(\S{32,})$/', $auth, $m) ? $m[1] : '';
    if (!preg_match('/^[0-9a-f]{64}$/', $hash) || $key === '' || !hash_equals($hash, hash('sha256', $key))) { sleep(2); respond(['ok' => false, 'error' => 'auth'], 401); }
    $res = ig_upload_chunk((string) ($_SERVER['HTTP_X_UPLOAD_ID'] ?? ''), rawurldecode((string) ($_SERVER['HTTP_X_NAME'] ?? '')),
        (int) ($_SERVER['HTTP_X_OFFSET'] ?? -1), ($_SERVER['HTTP_X_FINAL'] ?? '') === '1', (string) file_get_contents('php://input'));
    $row = (int) ($_SERVER['HTTP_X_ROW'] ?? 0);
    if (!empty($res['url']) && !$row && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_SERVER['HTTP_X_DATE'] ?? ''))) {
        // Zuordnung über das Datum: nur wenn genau ein Instagram-Beitrag an dem Tag steht
        ig_cols();
        $st = db()->prepare("SELECT id FROM a_content WHERE kanal='instagram' AND datum=?");
        $st->execute([$_SERVER['HTTP_X_DATE']]);
        $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($ids) === 1) $row = (int) $ids[0]; else $res['attach'] = count($ids) . ' Beiträge an dem Tag, nicht angehängt';
    }
    if (!empty($res['url']) && $row > 0) { if (ig_attach($row, $res['url'])) $res['row'] = $row; else $res['attach'] = 'Beitrag ist freigegeben oder gepostet, nicht angehängt'; }
    respond($res, $res['ok'] ? 200 : 400);
}
respond(['ok' => false, 'error' => 'not_found'], 404);
