<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
$t = (string) ($_GET['t'] ?? '');
$ok = false;
if ($t !== '') {
    $st = app_db()->prepare('UPDATE app_users SET verified=1, verify_token=NULL WHERE verify_token=?');
    $st->execute([$t]);
    $ok = $st->rowCount() > 0;
}
header('Content-Type: text/html; charset=utf-8');
$msg = $ok ? 'Danke! Dein Vialnote-Konto ist bestätigt. Du kannst dieses Fenster schließen.' : 'Dieser Link ist ungültig oder wurde schon benutzt.';
echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Vialnote</title>'
   . '<body style="margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#05060F;color:#F2F3FA;font:16px/1.5 system-ui,sans-serif;padding:24px">'
   . '<p style="max-width:420px;text-align:center">' . htmlspecialchars($msg) . '</p></body>';
