<?php
declare(strict_types=1);
require __DIR__ . '/../../private/admin_boot.php';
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
<title>Vialnote Admin</title><link rel="icon" href="/favicon.svg"><link rel="stylesheet" href="admin.css"><meta name="theme-color" content="#0B1020"><link rel="manifest" href="manifest.webmanifest"><link rel="apple-touch-icon" href="icon-192.png"><meta name="apple-mobile-web-app-capable" content="yes"><script src="theme.js"></script></head>
<body class="login"><div class="bg" aria-hidden="true"></div><form method="post" class="card loginbox">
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
    'Marketing' => ['content' => 'Redaktionsplan', 'influencer' => 'Influencer', 'shops' => 'Shop-Kooperationen', 'templates' => 'Mail-Vorlagen', 'ai' => 'KI-Assistent'],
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
<title><?= h($titles[$p] ?? 'Admin') ?> · Vialnote Admin</title><link rel="icon" href="/favicon.svg"><link rel="stylesheet" href="admin.css"><meta name="theme-color" content="#0B1020"><link rel="manifest" href="manifest.webmanifest"><link rel="apple-touch-icon" href="icon-192.png"><meta name="apple-mobile-web-app-capable" content="yes"><script src="theme.js"></script><script src="admin.js" defer></script></head>
<body data-csrf="<?= h($csrf) ?>"><div class="bg" aria-hidden="true"></div><div class="shell">
<nav class="side">
  <div class="brand"><span class="dot"></span>Vialnote <small>Admin</small></div>
  <?php foreach ($NAV as $group => $items): ?><div class="group"><?= h($group) ?></div>
    <?php foreach ($items as $k => $label): ?><a href="?p=<?= $k ?>"<?= $k === $p ? ' class="on"' : '' ?>><?= h($label) ?></a><?php endforeach; ?>
  <?php endforeach; ?>
  <div class="sidefoot"><button type="button" class="link" data-theme-toggle>Hell / Dunkel</button>
  <form method="post" class="logout"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button name="action" value="logout" class="link">Abmelden</button></form></div>
</nav>
<main>
<?php if ($flash): ?><div class="flash"><?= h($flash) ?></div><?php endif; ?>
<?php
// ===== Übersicht =====
if ($p === 'overview'):
    $S = admin_stats($db);
    $sub = $S['subscribers'];
    $trend = $sub['previous_7_days'] ? round(($sub['last_7_days'] - $sub['previous_7_days']) / $sub['previous_7_days'] * 100) : null;
    $topVotes = array_slice(array_filter($S['feedback']['votes']), 0, 5, true);
    $vmax = max(1, ...array_values($topVotes ?: [0]));
    $pipe = $S['outreach']['pipeline'];
    $active = fn($k) => array_sum($pipe[$k]) - ($pipe[$k]['absage'] ?? 0);
    $wishes = $db->query("SELECT wish, created_at FROM feedback WHERE wish IS NOT NULL ORDER BY id DESC LIMIT 4")->fetchAll();
    $days = $sub['daily_30'];
    $dmax = max(1, ...array_values($days));
?>
  <div class="head"><div><h1>Guten <?= (int) date('G') < 12 ? 'Morgen' : ((int) date('G') < 18 ? 'Tag' : 'Abend') ?>, Cetin</h1><p class="muted"><?= h(strftime_de()) ?> · Stand <?= date('H:i') ?> Uhr</p></div>
    <span class="actions"><a class="btn ghost" href="?p=ai">KI-Assistent</a><a class="btn" href="?p=content&amp;edit=new">+ Beitrag</a></span></div>

  <div class="kpis">
    <a class="card kpi" href="?p=subscribers"><span>Früh-Zugang bestätigt</span><b><?= $sub['confirmed'] ?></b>
      <em><?= $sub['last_7_days'] ?> in 7 Tagen<?php if ($trend !== null): ?> · <i class="<?= $trend >= 0 ? 'up' : 'down' ?>"><?= $trend >= 0 ? '▲' : '▼' ?> <?= abs($trend) ?> %</i><?php endif; ?></em>
      <?= spark(array_values($days)) ?></a>
    <a class="card kpi" href="?p=subscribers"><span>Bestätigungsquote</span><b><?= $sub['confirm_rate'] ?? '–' ?><small><?= $sub['confirm_rate'] !== null ? ' %' : '' ?></small></b>
      <em><?= $sub['pending'] ?> warten auf Bestätigung</em><div class="meter"><i style="--w:<?= (int) ($sub['confirm_rate'] ?? 0) ?>%"></i></div></a>
    <a class="card kpi" href="?p=feedback"><span>Abstimmungen</span><b><?= $S['feedback']['count'] ?></b><em><?= $topVotes ? 'Vorne: ' . h(VOTE_LABELS[array_key_first($topVotes)] ?? '') : 'noch keine' ?></em></a>
    <a class="card kpi" href="?p=influencer"><span>Outreach aktiv</span><b><?= $active('influencer') + $active('shops') ?></b>
      <em><?= $active('influencer') ?> Influencer · <?= $active('shops') ?> Shops · <?= ($pipe['influencer']['zusage'] ?? 0) + ($pipe['shops']['zusage'] ?? 0) ?> Zusagen</em></a>
    <a class="card kpi" href="?p=reviews"><span>Bewertungen</span><b><?= $S['reviews']['average'] ?? '–' ?><small><?= $S['reviews']['average'] !== null ? ' ★' : '' ?></small></b><em><?= $S['reviews']['count'] ?> gesamt · <?= $S['reviews']['open'] ?> offen</em></a>
    <a class="card kpi soon" href="?p=downloads"><span>Downloads</span><b>–</b><em>ab App-Start</em></a>
  </div>

  <div class="cols wide2">
    <section class="card"><div class="cardhead"><h2>Anmeldungen, letzte 30 Tage</h2><span class="muted mono"><?= array_sum($days) ?> gesamt</span></div>
      <div class="chart" role="img" aria-label="Bestätigte Anmeldungen pro Tag">
        <?php foreach ($days as $d => $n): ?><i style="--h:<?= max(2, round($n / $dmax * 100)) ?>%" title="<?= h(date('d.m.', strtotime($d))) ?>: <?= $n ?>"><?php if ($n): ?><b><?= $n ?></b><?php endif; ?></i><?php endforeach; ?>
      </div>
      <div class="axis mono"><span><?= h(date('d.m.', strtotime(array_key_first($days)))) ?></span><span>heute</span></div>
      <?php if ($sub['sources']): ?><p class="muted small">Quelle: <?php foreach ($sub['sources'] as $k => $n): ?><span class="tag"><?= h(['hero' => 'Oben auf der Seite', 'footer' => 'Seitenende'][$k] ?? $k) ?> · <?= (int) $n ?></span> <?php endforeach; ?></p><?php endif; ?>
    </section>
    <section class="card"><div class="cardhead"><h2>Meistgewünscht</h2><a href="?p=feedback" class="small">Alle</a></div>
      <?php if (!$topVotes): ?><p class="muted">Noch keine Stimmen.</p><?php endif; ?>
      <?php foreach ($topVotes as $id => $n): ?><div class="bar"><span><?= h(VOTE_LABELS[$id] ?? $id) ?></span><i style="--w:<?= round($n / $vmax * 100) ?>%"></i><b class="mono"><?= $n ?></b></div><?php endforeach; ?>
      <?php if ($wishes): ?><h3>Neueste Wünsche</h3><ul class="plain quotes"><?php foreach ($wishes as $w): ?><li>„<?= h(mb_strimwidth($w['wish'], 0, 110, '…')) ?>“</li><?php endforeach; ?></ul><?php endif; ?>
    </section>
  </div>

  <div class="cols three">
    <section class="card"><div class="cardhead"><h2>Fällig: Nachfassen</h2><span class="tag"><?= count($S['outreach']['due']) ?></span></div>
      <?php if (!$S['outreach']['due']): ?><p class="muted">Nichts fällig in den nächsten 3 Tagen.</p><?php endif; ?>
      <ul class="plain"><?php foreach ($S['outreach']['due'] as $r): ?>
        <li><a href="?p=<?= $r['bereich'] ?>&amp;contact=<?= (int) $r['id'] ?>"><?= h($r['name']) ?></a>
        <span class="tag"><?= $r['bereich'] === 'shops' ? 'Shop' : 'Influencer' ?></span>
        <span class="mono push <?= $r['naechster_schritt'] < date('Y-m-d') ? 'late' : '' ?>"><?= h(date('d.m.', strtotime($r['naechster_schritt']))) ?></span></li>
      <?php endforeach; ?></ul></section>
    <section class="card"><div class="cardhead"><h2>Pipeline</h2><a href="?p=influencer" class="small">Öffnen</a></div>
      <?php foreach (['influencer' => 'Influencer', 'shops' => 'Shops'] as $k => $label): $tot = max(1, array_sum($pipe[$k])); ?>
        <p class="small muted"><?= $label ?></p>
        <div class="stack"><?php foreach (OUTREACH_STATUS as $st => $l): if (empty($pipe[$k][$st])) continue; ?><i class="s-<?= $st ?>" style="--w:<?= $pipe[$k][$st] / $tot * 100 ?>%" title="<?= h($l) ?>: <?= $pipe[$k][$st] ?>"></i><?php endforeach; ?></div>
        <p class="legend small"><?php foreach (OUTREACH_STATUS as $st => $l): if (empty($pipe[$k][$st])) continue; ?><span><i class="s-<?= $st ?>"></i><?= h($l) ?> <?= $pipe[$k][$st] ?></span><?php endforeach; ?><?php if (!$pipe[$k]): ?><span class="muted">Noch keine Kontakte</span><?php endif; ?></p>
      <?php endforeach; ?></section>
    <section class="card"><div class="cardhead"><h2>Redaktionsplan, 14 Tage</h2><a href="?p=content" class="small">Plan</a></div>
      <?php if (!$S['content']['next_14_days']): ?><p class="muted">Nichts geplant. <a href="?p=content&amp;edit=new">Beitrag anlegen</a></p><?php endif; ?>
      <ul class="plain"><?php foreach ($S['content']['next_14_days'] as $r): ?>
        <li><span class="date mono"><?= h(date('d.m.', strtotime($r['datum']))) ?></span>
        <a href="?p=content&amp;edit=<?= (int) $r['id'] ?>"><?= h($r['titel'] ?: '(ohne Titel)') ?></a>
        <span class="tag s-<?= h($r['status']) ?> push"><?= h(opt_label($SCHEMA['content']['fields']['status'], $r['status'])) ?></span></li>
      <?php endforeach; ?></ul></section>
  </div>

  <section class="card"><h2>Letzte Aktivität</h2>
    <?php if (!$S['recent']): ?><p class="muted">Noch nichts passiert.</p><?php endif; ?>
    <ul class="plain feed"><?php foreach ($S['recent'] as $r): ?><li><span class="dot sm"></span><?= h(['subscribers' => 'Anmeldung bestätigt', 'feedback' => 'Neue Abstimmung', 'influencer' => 'Influencer', 'shops' => 'Shop', 'content' => 'Beitrag'][$r['bereich']]) ?><?php if ($r['status'] && isset($SCHEMA[$r['bereich']])): ?> <span class="tag s-<?= h($r['status']) ?>"><?= h(opt_label($SCHEMA[$r['bereich']]['fields']['status'], $r['status'])) ?></span><?php endif; ?><?= $r['name'] ? '<b>' . h($r['name']) . '</b>' : '' ?><span class="mono muted push"><?= h(date('d.m. H:i', strtotime($r['t'] . ' UTC'))) ?></span></li><?php endforeach; ?></ul>
  </section>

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
// ===== KI-Assistent =====
elseif ($p === 'ai'): ?>
  <h1>KI-Assistent</h1>
  <p class="intro">Schreibt Mails, Captions, Skripte, Antworten und Ideen im Vialnote-Ton. Feste Regeln: keine Heilversprechen, keine Dosierangaben, keine Werbung für Substanzen oder Shops. Ergebnisse immer gegenlesen.</p>
  <?php if (!cfg('anthropic_api_key')): ?><div class="card warn">Noch kein KI-Schlüssel hinterlegt. Sobald <code>anthropic_api_key</code> in der Server-Konfiguration steht, ist der Assistent aktiv.</div><?php endif; ?>
  <div class="card form ai">
    <div class="chips">
      <?php foreach (['10 Ideen für Instagram-Reels über Vorrat und Nachbestellen, je mit Hook', 'Wochenplan mit 5 Posts für TikTok und Instagram zum Früh-Zugang', 'Newsletter an die Früh-Zugang-Liste: Stand der Entwicklung, Dank fürs Abstimmen', 'Nachfass-Mail an einen Influencer, der nach 7 Tagen nicht geantwortet hat', 'Antwort auf die Frage: Ist Vialnote ein Medizinprodukt?'] as $chip): ?><button type="button" class="chip" data-chip><?= h($chip) ?></button><?php endforeach; ?>
    </div>
    <label>Was soll die KI schreiben?<textarea id="ai-free" rows="4" placeholder="z. B. Schreibe eine Caption zum Thema Spritzstellen-Rotation"></textarea></label>
    <div class="actions"><button type="button" class="btn" data-ai="free" data-ai-extra="ai-free" data-ai-out="ai-out">Schreiben</button><span class="muted small" data-ai-status></span></div>
    <label>Ergebnis<textarea id="ai-out" rows="16"></textarea></label>
    <div class="actions"><button type="button" class="btn ghost" data-copy="ai-out">Kopieren</button></div>
  </div>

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
  <div class="card ai-box">
    <div class="cardhead"><h2><span class="dot sm"></span> Mit KI schreiben</h2><span class="muted small">nutzt Plattform, Follower, Notizen und Absprachen</span></div>
    <div class="row"><input id="ai-extra" placeholder="Optional: Wunsch an die KI, z. B. lockerer, kürzer, auf Englisch, Rabattcode erwähnen"><button type="button" class="btn" data-ai="<?= $p ?>" data-ai-id="<?= (int) $row['id'] ?>" data-ai-extra="ai-extra" data-ai-out="m-body" data-ai-subject="m-subject">Entwurf erstellen</button></div>
    <span class="muted small" data-ai-status></span>
  </div>
  <?php if ($tpls): ?>
  <form method="get" class="row"><input type="hidden" name="p" value="<?= $p ?>"><input type="hidden" name="contact" value="<?= (int) $row['id'] ?>">
    <label>Vorlage <select name="tpl" data-autosubmit><?php foreach ($tpls as $t): ?><option value="<?= (int) $t['id'] ?>"<?= $sel && $sel['id'] === $t['id'] ? ' selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach; ?></select></label>
    <noscript><button class="btn ghost">Laden</button></noscript></form>
  <?php endif; ?>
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
      <?php if ($fd[1] === 'textarea'): ?><textarea name="<?= $f ?>" id="f-<?= $f ?>" rows="<?= in_array($f, ['text', 'antwort'], true) ? 10 : 4 ?>"><?= h($v) ?></textarea>
        <?php if (($def['ai'] ?? '') === $f): ?><span class="row"><input id="ai-extra" placeholder="Optional: Wunsch an die KI"><button type="button" class="btn ghost" data-ai="<?= $p ?>" data-ai-id="<?= (int) ($row['id'] ?? 0) ?>" data-ai-extra="ai-extra" data-ai-out="f-<?= $f ?>" data-ai-form>Mit KI schreiben</button></span><span class="muted small" data-ai-status></span><?php endif; ?>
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
