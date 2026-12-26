<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
// Das Token bleibt stehen: Mail-Scanner rufen den Link oft vorab auf, und die Seite lädt neu, wenn man aus der App zurückkommt.
$t = (string) ($_GET['t'] ?? '');
$ok = false;
if ($t !== '') {
    $st = app_db()->prepare('UPDATE app_users SET verified=1 WHERE verify_token=?');
    $st->execute([$t]);
    $ok = $st->rowCount() > 0;
    // Tester bekommen jetzt gleich Pro geschenkt; ein Fehler dabei darf die Bestätigung nicht stören, der Cron holt es nach.
    if ($ok) try { require __DIR__ . '/../../../private/admin_ig.php'; require __DIR__ . '/../../../private/admin_tg.php'; tester_pro_auto(); } catch (Throwable $e) { error_log('tester_pro_auto: ' . $e->getMessage()); }
}
// Diese Schemata kennen die schon installierten Versionen: iOS die Bundle-ID, Android „vialnote“ (app.json).
$ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
$app = preg_match('/iPhone|iPad|iPod/', $ua) ? 'de.vialnote.app://konto' : (stripos($ua, 'Android') !== false ? 'vialnote://konto' : '');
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
<meta name="theme-color" content="#05060F">
<title><?= $ok ? 'E-Mail-Adresse bestätigt' : 'Link ungültig' ?> · Vialnote</title>
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="stylesheet" href="/style.css?v=8">
<style>
body{min-height:100vh;min-height:100svh;display:grid;place-items:center;padding:24px 18px;box-sizing:border-box;overflow-x:hidden}
.glow{position:fixed;width:70vmax;height:70vmax;border-radius:50%;filter:blur(70px);pointer-events:none}
main{position:relative;width:100%;max-width:440px;box-sizing:border-box;padding:36px 26px 30px;border-radius:32px;text-align:center}
.logo{display:inline-flex;gap:10px;align-items:center;font-family:var(--head);font-weight:600;font-size:17px}
.badge{display:block;margin:30px auto 24px}
.ring{stroke-dasharray:340;animation:draw .9s ease-out both}
.tick{stroke-dasharray:70;animation:draw70 .45s .7s ease-out both}
@keyframes draw{from{stroke-dashoffset:340}to{stroke-dashoffset:0}}
@keyframes draw70{from{stroke-dashoffset:70}to{stroke-dashoffset:0}}
h1{margin:0 0 12px;font-family:var(--head);font-size:25px;font-weight:600;line-height:1.2;letter-spacing:-.02em}
p{margin:0;color:#A3A8C3;font-size:16px;line-height:1.6}
.go{display:flex;align-items:center;justify-content:center;height:58px;margin-top:28px;font-size:17px;text-decoration:none;box-shadow:0 14px 40px -12px rgba(var(--k-rgb),.8)}
.hint{margin-top:16px;font-size:14px}
.alt{display:inline-block;margin-top:14px;padding:10px;font-size:15px;color:#9DB8FF}
[hidden]{display:none!important}
</style>
</head>
<body>
<div class="glow drift" style="left:-30vmax;top:-35vmax;background:rgba(var(--k-rgb),.34)"></div>
<div class="glow drift2" style="right:-35vmax;bottom:-35vmax;background:rgba(var(--em-rgb),.22)"></div>
<main class="glass">
<div class="logo"><svg width="28" height="28" viewBox="0 0 64 64" aria-hidden="true"><defs><linearGradient id="lg" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#4C82FF"/><stop offset="0.6" stop-color="#22D3EE"/><stop offset="1" stop-color="#10E0A0"/></linearGradient></defs><rect x="20" y="6" width="24" height="52" rx="12" fill="none" stroke="url(#lg)" stroke-width="4"/><circle cx="32" cy="40" r="7" fill="url(#lg)"/><path d="M32 16v8M28 20h8" stroke="#F2F3FA" stroke-width="2.5" stroke-linecap="round"/></svg>vialnote</div>
<svg class="badge" width="116" height="116" viewBox="0 0 116 116" fill="none" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
<circle cx="58" cy="58" r="54" fill="rgba(255,255,255,.05)"/>
<?php if ($ok): ?>
<circle class="ring" cx="58" cy="58" r="54" stroke="url(#lg)" stroke-width="6" transform="rotate(-90 58 58)"/><path class="tick" d="M37 60l15 15 28-32" stroke="#F2F3FA" stroke-width="8"/>
<?php else: ?>
<circle cx="58" cy="58" r="54" stroke="#FFB547" stroke-width="6"/><path d="M58 34v28M58 79v.5" stroke="#F2F3FA" stroke-width="8"/>
<?php endif ?>
</svg>
<?php if ($ok): ?>
<h1>Alles bestätigt</h1>
<p>Deine E-Mail-Adresse gehört jetzt fest zu deinem Vialnote-Konto.</p>
<?php else: ?>
<h1>Dieser Link geht nicht mehr</h1>
<p>Vielleicht hast du deine Adresse schon bestätigt, dann ist alles erledigt. Du kannst Vialnote ganz normal weiter nutzen.</p>
<?php endif ?>
<a class="btn go" id="app" href="<?= $app ?>"<?= $app ? '' : ' hidden' ?>>Vialnote öffnen</a>
<p class="hint" id="appHint"<?= $app ? '' : ' hidden' ?>>Es passiert nichts? Dann öffne Vialnote direkt über das App-Symbol auf deinem Gerät.</p>
<p class="hint" id="pcHint"<?= $app ? ' hidden' : '' ?>>Weiter geht es in der App auf deinem Handy oder hier am Computer:</p>
<a class="<?= $app ? 'alt' : 'btn go' ?>" id="web" href="/konto/"><?= $app ? 'Lieber im Browser weitermachen' : 'Konto im Browser öffnen' ?></a>
</main>
<script>
// Ein iPad meldet sich als Mac, nur der Touchscreen verrät es.
if (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1) {
  const $ = (id) => document.getElementById(id);
  $('app').href = 'de.vialnote.app://konto';
  $('app').hidden = $('appHint').hidden = false;
  $('pcHint').hidden = true;
  $('web').className = 'alt';
  $('web').textContent = 'Lieber im Browser weitermachen';
}
</script>
</body>
</html>
