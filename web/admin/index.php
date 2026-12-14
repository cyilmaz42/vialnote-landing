<?php
declare(strict_types=1);
require __DIR__ . '/../../private/lib.php';
$SCHEMA = require __DIR__ . '/../../private/admin_schema.php';

const VOTE_LABELS = ['ki_coach' => 'KI-Coach mit Gedächtnis', 'vorrat' => 'Vorrat & Nachbestell-Erinnerung', 'rotation' => 'Stellen-Rotation',
    'koerperwerte' => 'Körperwerte', 'health_sync' => 'Apple Health / Health Connect', 'blutwerte' => 'Laborwerte erfassen',
    'fotos' => 'Fortschrittsfotos', 'arzt_pdf' => 'PDF-Bericht für den Arzt', 'widget_watch' => 'Widget & Smartwatch',
    'training' => 'Training & Ernährung', 'ohne_konto' => 'Ohne Konto nutzbar', 'wissen' => 'Wissensdatenbank'];
const TOOL_LABELS = ['notizen' => 'Notizen-App', 'tabelle' => 'Tabelle', 'andere_app' => 'Andere App', 'papier' => 'Papier', 'nichts' => 'Gar nicht', 'sonstiges' => 'Sonstiges'];
const SESSION_HOURS = 12;

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

$https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_name('vn_admin');
session_set_cookie_params(['lifetime' => 0, 'path' => '/admin/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function go(string $qs): void { header('Location: ./' . ($qs ? "?$qs" : '')); exit; }
function flash(string $m): void { $_SESSION['flash'] = $m; }
function tbl(string $key): string { return 'a_' . $key; }

function admin_db(array $schema): PDO
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS admin_logins (ip_hash TEXT, ok INTEGER, created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    foreach ($schema as $key => $def) {
        $t = tbl($key);
        $isNew = !$db->query("PRAGMA table_info($t)")->fetchAll();
        $db->exec("CREATE TABLE IF NOT EXISTS $t (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT)");
        $have = array_column($db->query("PRAGMA table_info($t)")->fetchAll(), 'name');
        foreach (array_keys($def['fields']) as $f) {
            if (!in_array($f, $have, true)) $db->exec("ALTER TABLE $t ADD COLUMN $f " . ($def['fields'][$f][1] === 'number' ? 'INTEGER' : 'TEXT'));
        }
        if ($isNew && !empty($def['seed'])) {
            foreach ($def['seed'] as $r) $db->prepare("INSERT INTO $t (" . implode(',', array_keys($r)) . ') VALUES (' . implode(',', array_fill(0, count($r), '?')) . ')')->execute(array_values($r));
        }
    }
    return $db;
}

function logged_in(): bool
{
    return !empty($_SESSION['ok']) && ($_SESSION['t'] ?? 0) > time() - SESSION_HOURS * 3600;
}

function check_password(string $pw): bool
{
    $hash = (string) cfg('admin_password_hash');
    if ($hash !== '') return password_verify($pw, $hash);
    $token = (string) cfg('admin_token'); // Fallback, bis ein eigenes Passwort gesetzt ist
    return strlen($token) >= 20 && hash_equals($token, $pw);
}

function opt_label(array $field, $v): string { return $field[1] === 'select' ? ($field[2][$v] ?? (string) $v) : (string) $v; }

function fill(string $tpl, array $row): string
{
    return preg_replace_callback('/\{(\w+)\}/', fn($m) => array_key_exists($m[1], $row) && $row[$m[1]] !== null ? (string) $row[$m[1]] : $m[0], $tpl);
}

function csv_out(string $name, array $head, array $rows): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // Excel erkennt so UTF-8
    fputcsv($out, $head, ';');
    foreach ($rows as $r) fputcsv($out, array_map(fn($v) => preg_match('/^[=+\-@]/', (string) $v) ? "'" . $v : $v, array_values($r)), ';');
    exit;
}

$db = admin_db($SCHEMA);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_POST['action'] ?? '');

// ---------- Login ----------
if (!logged_in()) {
    $error = '';
    if ($method === 'POST' && $action === 'login') {
        $ip = ip_hash();
        $st = $db->prepare("SELECT COUNT(*) FROM admin_logins WHERE ip_hash=? AND ok=0 AND created_at > datetime('now','-1 hour')");
        $st->execute([$ip]);
        if ((int) $st->fetchColumn() >= 8) {
            $error = 'Zu viele Fehlversuche. Bitte in einer Stunde erneut versuchen.';
        } elseif (check_password((string) ($_POST['password'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION = ['ok' => 1, 't' => time(), 'csrf' => bin2hex(random_bytes(16))];
            $db->prepare('INSERT INTO admin_logins (ip_hash, ok) VALUES (?,1)')->execute([$ip]);
            go('');
        } else {
            $db->prepare('INSERT INTO admin_logins (ip_hash, ok) VALUES (?,0)')->execute([$ip]);
            $error = 'Passwort falsch.';
        }
    }
    $db->exec("DELETE FROM admin_logins WHERE created_at < datetime('now','-30 days')");
    ?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>Vialnote Admin</title><link rel="icon" href="/favicon.svg"><link rel="stylesheet" href="admin.css"></head>
<body class="login"><form method="post" class="card loginbox">
<div class="brand"><span class="dot"></span>Vialnote <small>Admin</small></div>
<?php if ($error): ?><p class="err"><?= h($error) ?></p><?php endif; ?>
<label>Passwort<input type="password" name="password" autocomplete="current-password" required autofocus></label>
<input type="hidden" name="action" value="login"><button class="btn">Anmelden</button></form></body></html><?php
    exit;
}

// ---------- Eingeloggt ----------
$_SESSION['t'] = time();
$csrf = $_SESSION['csrf'];
if ($method === 'POST' && !hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Formular abgelaufen. Bitte Seite neu laden.'); }

$p = (string) ($_GET['p'] ?? $_POST['p'] ?? 'overview');
$def = $SCHEMA[$p] ?? null;

if ($method === 'POST') {
    if ($action === 'logout') { $_SESSION = []; session_destroy(); go(''); }

    if ($action === 'save' && $def) {
        $vals = [];
        foreach ($def['fields'] as $f => $fd) {
            $v = trim((string) ($_POST[$f] ?? ''));
            $v = mb_substr($v, 0, $fd[1] === 'textarea' ? 20000 : 500);
            if ($v === '') { $vals[$f] = null; continue; }
            if ($fd[1] === 'select' && !isset($fd[2][$v])) $v = null;
            if ($fd[1] === 'number') $v = is_numeric($v) ? (int) $v : null;
            if ($fd[1] === 'date' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $v = null;
            if ($fd[1] === 'email' && !filter_var($v, FILTER_VALIDATE_EMAIL)) $v = null;
            if ($fd[1] === 'url' && !preg_match('#^https?://#i', $v)) $v = 'https://' . $v;
            $vals[$f] = $v;
        }
        $id = (int) ($_POST['id'] ?? 0);
        $cols = array_keys($vals);
        if ($id) {
            $db->prepare('UPDATE ' . tbl($p) . ' SET ' . implode(',', array_map(fn($c) => "$c=?", $cols)) . ", updated_at=datetime('now') WHERE id=?")
                ->execute([...array_values($vals), $id]);
        } else {
            $db->prepare('INSERT INTO ' . tbl($p) . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
                ->execute(array_values($vals));
        }
        flash($def['one'] . ' gespeichert.');
        go("p=$p");
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($def) $db->prepare('DELETE FROM ' . tbl($p) . ' WHERE id=?')->execute([$id]);
        if ($p === 'subscribers') $db->prepare('DELETE FROM subscribers WHERE id=?')->execute([$id]);
        if ($p === 'feedback') $db->prepare('DELETE FROM feedback WHERE id=?')->execute([$id]);
        flash('Gelöscht.');
        go("p=$p");
    }

    if ($action === 'contacted' && $def && isset($def['outreach'])) {
        $db->prepare("UPDATE " . tbl($p) . " SET status='angeschrieben', letzter_kontakt=date('now','localtime'), naechster_schritt=date('now','localtime','+7 days'), updated_at=datetime('now') WHERE id=?")
            ->execute([(int) ($_POST['id'] ?? 0)]);
        flash('Als angeschrieben markiert. Nachfassen ist in 7 Tagen vorgemerkt.');
        go("p=$p");
    }
    go("p=$p");
}

// ---------- CSV-Export ----------
if (isset($_GET['csv'])) {
    if ($p === 'subscribers') {
        csv_out('anmeldungen', ['E-Mail', 'Status', 'Quelle', 'Angemeldet', 'Bestätigt'],
            $db->query('SELECT email, status, source, created_at, confirmed_at FROM subscribers ORDER BY id')->fetchAll());
    }
    if ($def) {
        $cols = array_keys($def['fields']);
        $rows = $db->query('SELECT ' . implode(',', $cols) . ' FROM ' . tbl($p) . ' ORDER BY ' . $def['order'])->fetchAll();
        csv_out($p, array_map(fn($c) => $def['fields'][$c][0], $cols), $rows);
    }
}

// ---------- Ansicht ----------
$NAV = [
    'Start' => ['overview' => 'Übersicht'],
    'Community' => ['subscribers' => 'Anmeldungen', 'feedback' => 'Wünsche & Abstimmung', 'reviews' => 'Bewertungen'],
    'Marketing' => ['content' => 'Redaktionsplan', 'influencer' => 'Influencer', 'shops' => 'Shop-Kooperationen', 'templates' => 'Mail-Vorlagen'],
    'App & Umsatz' => ['downloads' => 'Downloads', 'plans' => 'Abo-Pläne', 'payments' => 'Zahlungen'],
];
$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);
$titles = array_merge(...array_values($NAV));
$today = date('Y-m-d');

function del_form(string $p, int $id, string $csrf): string
{
    return '<form method="post" class="inline" data-confirm="Wirklich löschen?"><input type="hidden" name="csrf" value="' . h($csrf) . '">'
        . '<input type="hidden" name="p" value="' . h($p) . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<button name="action" value="delete" class="link danger">Löschen</button></form>';
}
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title><?= h($titles[$p] ?? 'Admin') ?> · Vialnote Admin</title><link rel="icon" href="/favicon.svg"><link rel="stylesheet" href="admin.css"><script src="admin.js" defer></script></head>
<body><div class="shell">
<nav class="side">
  <div class="brand"><span class="dot"></span>Vialnote <small>Admin</small></div>
  <?php foreach ($NAV as $group => $items): ?><div class="group"><?= h($group) ?></div>
    <?php foreach ($items as $k => $label): ?><a href="?p=<?= $k ?>"<?= $k === $p ? ' class="on"' : '' ?>><?= h($label) ?></a><?php endforeach; ?>
  <?php endforeach; ?>
  <form method="post" class="logout"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button name="action" value="logout" class="link">Abmelden</button></form>
</nav>
<main>
<?php if ($flash): ?><div class="flash"><?= h($flash) ?></div><?php endif; ?>
<?php
// ===== Übersicht =====
if ($p === 'overview'):
    $subs = $db->query('SELECT status, COUNT(*) FROM subscribers GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $new7 = (int) $db->query("SELECT COUNT(*) FROM subscribers WHERE status='confirmed' AND confirmed_at > datetime('now','-7 days')")->fetchColumn();
    $fbn = (int) $db->query('SELECT COUNT(*) FROM feedback')->fetchColumn();
    $votes = [];
    foreach ($db->query('SELECT votes FROM feedback')->fetchAll(PDO::FETCH_COLUMN) as $v) foreach ((array) json_decode($v, true) as $id) $votes[$id] = ($votes[$id] ?? 0) + 1;
    arsort($votes);
    $posts = $db->prepare("SELECT * FROM a_content WHERE datum BETWEEN ? AND date(?, '+13 days') AND status != 'veroeffentlicht' ORDER BY datum");
    $posts->execute([$today, $today]);
    $posts = $posts->fetchAll();
    $due = [];
    foreach (['influencer', 'shops'] as $k) {
        $st = $db->prepare('SELECT id, name, status, naechster_schritt FROM ' . tbl($k) . " WHERE naechster_schritt <= date(?, '+3 days') AND status NOT IN ('zusage','absage','pausiert') ORDER BY naechster_schritt");
        $st->execute([$today]);
        foreach ($st->fetchAll() as $r) $due[] = $r + ['k' => $k];
    }
    $pipe = [];
    foreach (['influencer', 'shops'] as $k) $pipe[$k] = $db->query('SELECT status, COUNT(*) FROM ' . tbl($k) . ' GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $openReviews = (int) $db->query("SELECT COUNT(*) FROM a_reviews WHERE status='offen' OR status IS NULL")->fetchColumn();
?>
  <h1>Übersicht</h1>
  <div class="kpis">
    <a class="card kpi" href="?p=subscribers"><span>Bestätigte Anmeldungen</span><b><?= (int) ($subs['confirmed'] ?? 0) ?></b><em>+<?= $new7 ?> in 7 Tagen · <?= (int) ($subs['pending'] ?? 0) ?> unbestätigt</em></a>
    <a class="card kpi" href="?p=feedback"><span>Abstimmungen</span><b><?= $fbn ?></b><em><?= $votes ? 'Vorne: ' . h(VOTE_LABELS[array_key_first($votes)] ?? array_key_first($votes)) : 'noch keine' ?></em></a>
    <a class="card kpi" href="?p=influencer"><span>Influencer in Arbeit</span><b><?= array_sum($pipe['influencer']) - ($pipe['influencer']['absage'] ?? 0) ?></b><em><?= (int) ($pipe['influencer']['zusage'] ?? 0) ?> Zusagen</em></a>
    <a class="card kpi" href="?p=shops"><span>Shops in Arbeit</span><b><?= array_sum($pipe['shops']) - ($pipe['shops']['absage'] ?? 0) ?></b><em><?= (int) ($pipe['shops']['zusage'] ?? 0) ?> Zusagen</em></a>
    <a class="card kpi" href="?p=downloads"><span>Downloads</span><b>–</b><em>ab App-Start</em></a>
    <a class="card kpi" href="?p=reviews"><span>Offene Bewertungen</span><b><?= $openReviews ?></b><em>unbeantwortet</em></a>
  </div>
  <div class="cols">
    <section class="card"><h2>Fällig: Nachfassen</h2>
      <?php if (!$due): ?><p class="muted">Nichts fällig in den nächsten 3 Tagen.</p><?php endif; ?>
      <ul class="plain"><?php foreach ($due as $r): ?>
        <li><a href="?p=<?= $r['k'] ?>&amp;contact=<?= (int) $r['id'] ?>"><?= h($r['name']) ?></a>
        <span class="tag"><?= h(OUTREACH_STATUS[$r['status']] ?? $r['status']) ?></span>
        <span class="mono <?= $r['naechster_schritt'] < $today ? 'late' : '' ?>"><?= h(date('d.m.', strtotime($r['naechster_schritt']))) ?></span></li>
      <?php endforeach; ?></ul></section>
    <section class="card"><h2>Redaktionsplan: nächste 14 Tage</h2>
      <?php if (!$posts): ?><p class="muted">Keine Beiträge geplant. <a href="?p=content&amp;edit=new">Beitrag anlegen</a></p><?php endif; ?>
      <ul class="plain"><?php foreach ($posts as $r): ?>
        <li><span class="mono"><?= h(date('d.m.', strtotime($r['datum']))) ?></span>
        <a href="?p=content&amp;edit=<?= (int) $r['id'] ?>"><?= h($r['titel'] ?: '(ohne Titel)') ?></a>
        <span class="tag"><?= h(opt_label($SCHEMA['content']['fields']['kanal'], $r['kanal'])) ?></span>
        <span class="tag s-<?= h($r['status']) ?>"><?= h(opt_label($SCHEMA['content']['fields']['status'], $r['status'])) ?></span></li>
      <?php endforeach; ?></ul></section>
  </div>

<?php
// ===== Anmeldungen =====
elseif ($p === 'subscribers'):
    $rows = $db->query('SELECT id, email, status, source, created_at, confirmed_at FROM subscribers ORDER BY id DESC')->fetchAll();
?>
  <div class="head"><h1>Anmeldungen</h1><a class="btn ghost" href="?p=subscribers&amp;csv=1">CSV-Export</a></div>
  <p class="intro">Früh-Zugang von vialnote.de mit Double-Opt-In. Unbestätigte Adressen löscht das System nach 7 Tagen. Löschen hier entfernt die Adresse vollständig (z. B. bei Auskunfts- oder Löschanfrage).</p>
  <div class="card tablewrap"><table><thead><tr><th>E-Mail</th><th>Status</th><th>Quelle</th><th>Angemeldet</th><th>Bestätigt</th><th></th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td><?= h($r['email']) ?></td>
    <td><span class="tag s-<?= h($r['status']) ?>"><?= $r['status'] === 'confirmed' ? 'bestätigt' : 'unbestätigt' ?></span></td>
    <td><?= h($r['source']) ?></td><td class="mono"><?= h($r['created_at']) ?></td><td class="mono"><?= h($r['confirmed_at']) ?></td>
    <td><?= del_form('subscribers', (int) $r['id'], $csrf) ?></td></tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="6" class="muted">Noch keine Anmeldungen.</td></tr><?php endif; ?>
  </tbody></table></div>

<?php
// ===== Wünsche & Abstimmung =====
elseif ($p === 'feedback'):
    $rows = $db->query('SELECT * FROM feedback ORDER BY id DESC')->fetchAll();
    $votes = array_fill_keys(array_keys(VOTE_LABELS), 0);
    $tools = [];
    foreach ($rows as $r) {
        foreach ((array) json_decode($r['votes'], true) as $id) $votes[$id] = ($votes[$id] ?? 0) + 1;
        if ($r['current_tool']) $tools[$r['current_tool']] = ($tools[$r['current_tool']] ?? 0) + 1;
    }
    arsort($votes);
    arsort($tools);
    $max = max(1, ...array_values($votes));
?>
  <h1>Wünsche & Abstimmung</h1>
  <p class="intro"><?= count($rows) ?> Teilnahmen. Jede Person wählt bis zu 3 Funktionen.</p>
  <div class="cols">
    <section class="card"><h2>Ranking der Funktionen</h2>
      <?php foreach ($votes as $id => $n): ?><div class="bar"><span><?= h(VOTE_LABELS[$id] ?? $id) ?></span><i style="--w:<?= round($n / $max * 100) ?>%"></i><b class="mono"><?= $n ?></b></div><?php endforeach; ?>
    </section>
    <section class="card"><h2>Womit dokumentieren sie heute?</h2>
      <?php if (!$tools): ?><p class="muted">Noch keine Angaben.</p><?php endif; ?>
      <?php $tmax = max(1, ...array_values($tools ?: [0])); foreach ($tools as $id => $n): ?><div class="bar"><span><?= h(TOOL_LABELS[$id] ?? $id) ?></span><i style="--w:<?= round($n / $tmax * 100) ?>%"></i><b class="mono"><?= $n ?></b></div><?php endforeach; ?>
    </section>
  </div>
  <h2 class="sub">Freitext-Wünsche</h2>
  <div class="card tablewrap"><table><thead><tr><th>Datum</th><th>Wunsch</th><th>Gewählt</th><th></th></tr></thead><tbody>
  <?php $n = 0; foreach ($rows as $r): if (!$r['wish']) continue; $n++; ?><tr><td class="mono"><?= h(substr($r['created_at'], 0, 10)) ?></td><td class="pre"><?= h($r['wish']) ?></td>
    <td><?= h(implode(', ', array_map(fn($i) => VOTE_LABELS[$i] ?? $i, (array) json_decode($r['votes'], true)))) ?></td><td><?= del_form('feedback', (int) $r['id'], $csrf) ?></td></tr>
  <?php endforeach; if (!$n): ?><tr><td colspan="4" class="muted">Noch keine Freitext-Wünsche.</td></tr><?php endif; ?>
  </tbody></table></div>

<?php
// ===== Downloads (vorbereitet) =====
elseif ($p === 'downloads'): ?>
  <h1>Downloads</h1>
  <div class="card prep"><span class="tag">Vorbereitet</span>
    <p>Hier erscheinen Downloads, aktive Nutzer und Länder, sobald die App in den Stores ist. Quellen dafür:</p>
    <ul><li><b>App Store Connect API</b> (Sales and Trends Reports) mit einem API-Schlüssel aus App Store Connect</li>
    <li><b>Google Play Console</b>: Statistik-Export über ein Google-Cloud-Dienstkonto</li>
    <li>Alternativ alles aus einer Hand über <b>RevenueCat</b>, falls ihr das für die Abos nutzt (siehe Zahlungen)</li></ul>
    <p class="muted">Ein Server-Job holt die Zahlen einmal täglich und speichert sie hier. Wird gebaut, wenn die Entwickler-Konten stehen.</p></div>

<?php
// ===== Zahlungen (vorbereitet) =====
elseif ($p === 'payments'): ?>
  <h1>Zahlungen</h1>
  <div class="card prep"><span class="tag">Vorbereitet</span>
    <p><b>In der App</b> müssen Abos und Lifetime über Apple und Google abgerechnet werden (In-App-Kauf, 15 % Provision im Small Business Program bzw. bei Abos). Eigene Zahlarten in der App sind dort nicht erlaubt.</p>
    <p><b>Für die Übersicht hier</b> bietet sich RevenueCat an: bündelt beide Stores, liefert Umsatz, aktive Abos, Kündigungen und meldet jede Änderung per Webhook an dieses Dashboard.</p>
    <p><b>Auf der Website</b> (optional, z. B. Lifetime-Vorverkauf) ginge ein Zahlungsanbieter wie Stripe. Wer im Web kauft, muss in der App freigeschaltet werden; das klappt ebenfalls über RevenueCat.</p>
    <p class="muted">Noch nichts festgelegt. Anbieter und Konten entscheidet ihr; danach kommen hier Umsatz, MRR, aktive Abos und Kündigungen hinein. Die geplanten Pakete pflegst du unter <a href="?p=plans">Abo-Pläne</a>.</p></div>

<?php
// ===== Kontakt vorbereiten (Outreach) =====
elseif ($def && isset($def['outreach']) && isset($_GET['contact'])):
    $st = $db->prepare('SELECT * FROM ' . tbl($p) . ' WHERE id=?');
    $st->execute([(int) $_GET['contact']]);
    $row = $st->fetch() ?: go("p=$p");
    $tpls = $db->prepare('SELECT * FROM a_templates WHERE zielgruppe=? ORDER BY name');
    $tpls->execute([$def['outreach']]);
    $tpls = $tpls->fetchAll();
    $sel = null;
    foreach ($tpls as $t) if ((int) ($_GET['tpl'] ?? $tpls[0]['id']) === (int) $t['id']) $sel = $t;
    $vars = $row;
    foreach ($def['fields'] as $f => $fd) if ($fd[1] === 'select' && $row[$f] !== null) $vars[$f] = opt_label($fd, $row[$f]);
    $subject = $sel ? fill((string) $sel['betreff'], $vars) : '';
    $body = $sel ? fill((string) $sel['text'], $vars) : '';
?>
  <div class="head"><h1>Kontakt: <?= h($row['name']) ?></h1><a class="btn ghost" href="?p=<?= $p ?>&amp;edit=<?= (int) $row['id'] ?>">Daten bearbeiten</a></div>
  <p class="intro">Status: <span class="tag"><?= h(OUTREACH_STATUS[$row['status']] ?? 'ohne') ?></span>
    <?php if ($row['letzter_kontakt']): ?> · Letzter Kontakt <?= h(date('d.m.Y', strtotime($row['letzter_kontakt']))) ?><?php endif; ?>
    <?php if ($row['email']): ?> · <?= h($row['email']) ?><?php else: ?> · <span class="late">keine E-Mail hinterlegt</span><?php endif; ?></p>
  <?php if (!$tpls): ?><div class="card"><p>Noch keine Vorlage für diese Gruppe. <a href="?p=templates&amp;edit=new">Vorlage anlegen</a></p></div>
  <?php else: ?>
  <form method="get" class="row"><input type="hidden" name="p" value="<?= $p ?>"><input type="hidden" name="contact" value="<?= (int) $row['id'] ?>">
    <label>Vorlage <select name="tpl" data-autosubmit><?php foreach ($tpls as $t): ?><option value="<?= (int) $t['id'] ?>"<?= $sel && $sel['id'] === $t['id'] ? ' selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach; ?></select></label>
    <noscript><button class="btn ghost">Laden</button></noscript></form>
  <div class="card form">
    <label>Betreff<input id="m-subject" value="<?= h($subject) ?>"></label>
    <label>Text<textarea id="m-body" rows="14"><?= h($body) ?></textarea></label>
    <?php if (preg_match('/\{\w+\}/', $subject . $body)): ?><p class="late">Einige Platzhalter sind noch nicht befüllt. Bitte vor dem Senden ergänzen.</p><?php endif; ?>
    <div class="actions">
      <button type="button" class="btn ghost" data-copy="m-body">Text kopieren</button>
      <?php if ($row['email']): ?><a class="btn ghost" id="m-mailto" data-to="<?= h($row['email']) ?>" href="mailto:<?= h(rawurlencode($row['email'])) ?>?subject=<?= h(rawurlencode($subject)) ?>&amp;body=<?= h(rawurlencode($body)) ?>">In Mail-Programm öffnen</a><?php endif; ?>
      <form method="post" class="inline"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="<?= $p ?>"><input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
        <button name="action" value="contacted" class="btn">Als angeschrieben markieren</button></form>
    </div>
    <p class="muted">Nichts wird automatisch verschickt. Du sendest selbst aus deinem Postfach und markierst den Kontakt danach.</p>
  </div>
  <?php endif; ?>

<?php
// ===== Formular =====
elseif ($def && isset($_GET['edit'])):
    $row = [];
    if ($_GET['edit'] !== 'new') {
        $st = $db->prepare('SELECT * FROM ' . tbl($p) . ' WHERE id=?');
        $st->execute([(int) $_GET['edit']]);
        $row = $st->fetch() ?: go("p=$p");
    }
?>
  <div class="head"><h1><?= $row ? h($def['one']) . ' bearbeiten' : 'Neu: ' . h($def['one']) ?></h1><a class="btn ghost" href="?p=<?= $p ?>">Zurück</a></div>
  <form method="post" class="card form grid">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="<?= $p ?>"><input type="hidden" name="id" value="<?= (int) ($row['id'] ?? 0) ?>">
    <?php foreach ($def['fields'] as $f => $fd): $v = $row[$f] ?? ''; ?>
      <label class="<?= $fd[1] === 'textarea' ? 'wide' : '' ?>"><?= h($fd[0]) ?>
      <?php if ($fd[1] === 'textarea'): ?><textarea name="<?= $f ?>" rows="<?= $f === 'text' ? 10 : 4 ?>"><?= h($v) ?></textarea>
      <?php elseif ($fd[1] === 'select'): ?><select name="<?= $f ?>"><option value="">–</option><?php foreach ($fd[2] as $k => $l): ?><option value="<?= h($k) ?>"<?= (string) $v === (string) $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select>
      <?php else: ?><input name="<?= $f ?>" type="<?= ['url' => 'text', 'email' => 'email', 'date' => 'date', 'number' => 'number'][$fd[1]] ?? 'text' ?>" value="<?= h($v) ?>">
      <?php endif; ?></label>
    <?php endforeach; ?>
    <div class="actions wide"><button name="action" value="save" class="btn">Speichern</button>
      <?php if (isset($def['outreach']) && $row): ?><a class="btn ghost" href="?p=<?= $p ?>&amp;contact=<?= (int) $row['id'] ?>">Mail vorbereiten</a><?php endif; ?></div>
  </form>
  <?php if ($row): ?><p><?= del_form($p, (int) $row['id'], $csrf) ?></p><?php endif; ?>

<?php
// ===== Liste =====
elseif ($def):
    $rows = $db->query('SELECT * FROM ' . tbl($p) . ' ORDER BY ' . $def['order'])->fetchAll();
?>
  <div class="head"><h1><?= h($def['title']) ?></h1><span><a class="btn ghost" href="?p=<?= $p ?>&amp;csv=1">CSV</a> <a class="btn" href="?p=<?= $p ?>&amp;edit=new">+ <?= h($def['one']) ?></a></span></div>
  <p class="intro"><?= h($def['intro']) ?></p>
  <div class="card tablewrap"><table><thead><tr><?php foreach ($def['list'] as $c): ?><th><?= h($def['fields'][$c][0]) ?></th><?php endforeach; ?><th></th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr>
    <?php foreach ($def['list'] as $i => $c): $fd = $def['fields'][$c]; $v = $r[$c]; ?><td class="<?= in_array($fd[1], ['date', 'number'], true) ? 'mono' : '' ?>">
      <?php if ($i === 0): ?><a href="?p=<?= $p ?>&amp;edit=<?= (int) $r['id'] ?>"><?= h(($fd[1] === 'date' && $v ? date('d.m.Y', strtotime($v)) : opt_label($fd, $v)) ?: '(leer)') ?></a>
      <?php elseif ($c === 'status'): ?><span class="tag s-<?= h($v) ?>"><?= h(opt_label($fd, $v)) ?></span>
      <?php elseif ($fd[1] === 'date' && $v): ?><span class="<?= $c === 'naechster_schritt' && $v < $today ? 'late' : '' ?>"><?= h(date('d.m.Y', strtotime($v))) ?></span>
      <?php else: ?><?= h(opt_label($fd, $v)) ?><?php endif; ?></td>
    <?php endforeach; ?>
    <td class="right"><?php if (isset($def['outreach'])): ?><a href="?p=<?= $p ?>&amp;contact=<?= (int) $r['id'] ?>">Mail</a><?php endif; ?></td></tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="<?= count($def['list']) + 1 ?>" class="muted">Noch keine Einträge.</td></tr><?php endif; ?>
  </tbody></table></div>

<?php else: ?><h1>Nicht gefunden</h1><?php endif; ?>
</main></div></body></html>
