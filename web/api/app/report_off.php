<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
// Abmeldelink aus der Monatsmail. Der Aufruf zeigt nur einen Knopf: Mail-Scanner öffnen Links vorab und sollen niemanden abmelden.
// Erst der Knopf (POST) meldet ab. Das Token bleibt stehen, ein zweiter Klick zeigt dieselbe Seite.
$t = (string) ($_GET['t'] ?? '');
$ok = false;
$done = false;
if ($t !== '') {
    $st = app_db()->prepare('SELECT id FROM app_users WHERE report_token=?');
    $st->execute([$t]);
    $id = $st->fetchColumn();
    $st->closeCursor();
    $ok = (bool) $id;
    if ($id && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') { app_db()->prepare('UPDATE app_users SET report_mail_at=NULL WHERE id=?')->execute([$id]); $done = true; }
}
if (!$ok) http_response_code(404);
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= !$ok ? 'Link ungültig' : ($done ? 'Abgemeldet' : 'Monatsmail abbestellen') ?> · Vialnote</title>
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="/style.css?v=8">
<style>body{min-height:100vh;display:grid;place-items:center;padding:24px 18px;box-sizing:border-box}main{max-width:440px;text-align:center}h1{font-family:var(--head);font-size:25px;margin:0 0 12px}p{color:#A3A8C3;font-size:16px;line-height:1.6;margin:0}</style>
</head>
<body>
<main>
<?php if (!$ok): ?>
<h1>Dieser Link ist ungültig</h1>
<p>Schalte die Monatsmail bitte in der App unter „Konto“ aus.</p>
<?php elseif ($done): ?>
<h1>Du bist abgemeldet</h1>
<p>Du bekommst keine Monatsmail mehr. In der App kannst du sie unter „Konto“ jederzeit wieder einschalten.</p>
<?php else: ?>
<h1>Monatsmail abbestellen?</h1>
<p>Danach bekommst du keine Monatsmail mehr von Vialnote.</p>
<form method="post" style="margin-top:24px"><button type="submit" style="font:inherit;font-weight:600;padding:14px 28px;border-radius:999px;border:0;background:#2F66F0;color:#fff;cursor:pointer">Abbestellen</button></form>
<?php endif; ?>
</main>
</body>
</html>
