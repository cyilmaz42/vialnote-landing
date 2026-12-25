<?php
declare(strict_types=1);
// Gemeinsamer Start für /admin/index.php und /admin/api.php: Config, Session, Tabellen, Helfer.
require __DIR__ . '/lib.php';
date_default_timezone_set('Europe/Berlin');
$SCHEMA = require __DIR__ . '/admin_schema.php';

const VOTE_LABELS = ['ki_coach' => 'KI-Coach mit Gedächtnis', 'vorrat' => 'Vorrat & Nachbestell-Erinnerung', 'rotation' => 'Stellen-Rotation',
    'koerperwerte' => 'Körperwerte', 'health_sync' => 'Apple Health / Health Connect', 'blutwerte' => 'Laborwerte erfassen',
    'fotos' => 'Fortschrittsfotos', 'arzt_pdf' => 'PDF-Bericht für den Arzt', 'widget_watch' => 'Widget & Smartwatch',
    'training' => 'Training & Ernährung', 'ohne_konto' => 'Ohne Konto nutzbar', 'wissen' => 'Wissensdatenbank',
    'arzt_link' => 'Mit dem Arzt teilen', 'health_write' => 'In Apple Health schreiben', 'wochenbericht' => 'Wochen-Rückblick',
    'pausen' => 'Pausen im Plan', 'kalender' => 'Kalender-Export', 'partner' => 'Partner-Konto', 'termine' => 'Termin-Erinnerungen'];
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
        // Formulare speichern Zeilenumbrüche als \r\n, deshalb ohne \r vergleichen.
        foreach ($def['ersetzt'] ?? [] as [$f, $alt, $neu]) $db->prepare("UPDATE $t SET $f=? WHERE replace($f, char(13), '')=?")->execute([$neu, $alt]);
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
require __DIR__ . '/admin_ai.php';
require __DIR__ . '/admin_ig.php';
require __DIR__ . '/admin_tg.php';
require __DIR__ . '/tg_bot.php';
require __DIR__ . '/mailbox.php';
ig_cols();

// API-Schlüssel: aus config.php oder im Dashboard hinterlegt (liegt in der SQLite-Datei außerhalb des Web-Ordners)
function setting(string $k, ?string $set = null): string
{
    global $db;
    $db->exec('CREATE TABLE IF NOT EXISTS a_settings (k TEXT PRIMARY KEY, v TEXT)');
    if ($set !== null) {
        if ($set === '') $db->prepare('DELETE FROM a_settings WHERE k=?')->execute([$k]);
        else $db->prepare('INSERT OR REPLACE INTO a_settings (k, v) VALUES (?, ?)')->execute([$k, $set]);
        return $set;
    }
    $st = $db->prepare('SELECT v FROM a_settings WHERE k=?'); $st->execute([$k]);
    return (string) $st->fetchColumn();
}
function ai_key(): string { return (string) cfg('anthropic_api_key') ?: setting('anthropic_api_key'); }

// Tester-Einladung: Links und Texte sind im Dashboard änderbar, das hier sind die Startwerte.
const TESTER_DEFAULTS = [
    'tester_max' => '20', // Plätze auf vialnote.de/tester (inaktive Tester zählen nicht)
    'tester_link_iphone' => 'https://testflight.apple.com/join/ZavQbuHC',
    'tester_link_android' => 'https://play.google.com/apps/internaltest/4700016886326301625',
    'tester_play_console' => 'https://play.google.com/console/u/1/developers/5245828836886194965/app/4976092659472400499/tracks/internal-testing?tab=testers',
    'tester_text_iphone' => "Hey {vorname}! 👋\n\nIch hab eine App gebaut: Vialnote, ein Tagebuch für Peptide, Vials und Körperwerte. Hast du Lust, sie vor dem Start zu testen?\n\nSo geht's auf dem iPhone:\n1. TestFlight aus dem App Store laden: https://apps.apple.com/app/testflight/id899247664\n2. Diesen Link öffnen: {link}\n3. „Akzeptieren“ und „Installieren“ tippen.\n\n🎁 Als Dankeschön schenken wir dir ab dem Store-Start das erste Jahr Pro. Es endet von selbst, ohne Abo. Leg dafür in der App ein Konto an (Einstellungen, Konto) und antworte mir kurz mit der E-Mail dazu.\n\nFeedback gern einfach als Antwort auf diese Nachricht. Danke dir! 🙏\nCetin",
    'tester_text_android' => "Hey {vorname}! 👋\n\nIch hab eine App gebaut: Vialnote, ein Tagebuch für Peptide, Vials und Körperwerte. Hast du Lust, sie vor dem Start zu testen?\n\nSo geht's auf Android:\n1. Diesen Link öffnen, angemeldet mit deinem Google-Konto {gmail}: {link}\n2. „Tester werden“ tippen.\n3. Dann „Bei Google Play herunterladen“ tippen und installieren.\n\n🎁 Als Dankeschön schenken wir dir ab dem Store-Start das erste Jahr Pro. Es endet von selbst, ohne Abo. Leg dafür in der App ein Konto an (Einstellungen, Konto) und antworte mir kurz mit der E-Mail dazu.\n\nFalls der Link „nicht verfügbar“ sagt: kurz Bescheid geben, dann trage ich dich nach. Feedback gern einfach als Antwort auf diese Nachricht. Danke dir! 🙏\nCetin",
];
function tester_cfg(string $k): string { return setting($k) ?: TESTER_DEFAULTS[$k]; }

/** WhatsApp will die Nummer international ohne + und ohne führende Nullen; 0170… wird als deutsche Nummer gelesen. */
function wa_number(string $raw): string
{
    $d = preg_replace('/\D+/', '', str_replace('(0)', '', $raw));
    if (str_starts_with($d, '00')) return substr($d, 2);
    if (!str_starts_with(trim($raw), '+') && str_starts_with($d, '0')) return '49' . substr($d, 1);
    return $d;
}

// App-Konto zu jedem Tester (über konto_email, sonst gmail). Wer ein Konto hat, rückt von „Neu“/„Eingeladen“ auf „Installiert“.
function tester_app(PDO $db, array &$rows): array
{
    if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='app_users'")->fetchColumn()) return [];
    comp_cols($db);
    $st = $db->prepare("SELECT u.id, u.plan, u.comp_plan, u.comp_until, u.created_at, (SELECT updated_at FROM app_data WHERE user_id=u.id) AS synced,
        MAX(u.created_at, COALESCE((SELECT MAX(last_used) FROM app_sessions WHERE user_id=u.id), ''), COALESCE((SELECT replace(replace(updated_at, 'T', ' '), 'Z', '') FROM app_data WHERE user_id=u.id), '')) AS last
        FROM app_users u WHERE u.email = ?");
    $out = [];
    foreach ($rows as &$r) {
        $mail = strtolower(trim((string) ($r['konto_email'] ?: $r['gmail'])));
        if ($mail === '') continue;
        $st->execute([$mail]);
        if (!$a = $st->fetch()) continue;
        $out[$r['id']] = $a;
        if (in_array($r['status'] ?? 'neu', ['neu', 'eingeladen', null], true)) {
            $db->prepare("UPDATE a_testers SET status='installiert', updated_at=datetime('now') WHERE id=?")->execute([$r['id']]);
            $r['status'] = 'installiert';
        }
    }
    return $out;
}

/** Spalten für geschenkte Tarife; die App-API legt comp_plan sonst selbst an. */
function comp_cols(PDO $db): void
{
    $have = array_column($db->query('PRAGMA table_info(app_users)')->fetchAll(), 'name');
    foreach (['comp_plan', 'comp_until'] as $c) if (!in_array($c, $have, true)) $db->exec("ALTER TABLE app_users ADD COLUMN $c TEXT");
}

/** Letzter Tag des geschenkten Jahres. */
function dank_ende(string $start): string { return date('Y-m-d', strtotime("$start +1 year -1 day")); }

/** Dankeschön: allen Testern, die bis zum Store-Start eingetragen waren, ein Jahr Pro. Wiederholbar; kürzt nie eine längere Freischaltung. */
function tester_dank(PDO $db, string $start): string
{
    $end = dank_ende($start);
    $st = $db->prepare("SELECT * FROM a_testers WHERE COALESCE(status, 'neu') != 'inaktiv' AND date(created_at, 'localtime') <= ?");
    $st->execute([$start]);
    $rows = $st->fetchAll();
    $app = tester_app($db, $rows);
    $n = $keep = 0;
    $miss = [];
    foreach ($rows as $r) {
        if (!$a = $app[$r['id']] ?? null) { $miss[] = $r['name']; continue; }
        if ($a['comp_plan'] && (!$a['comp_until'] || $a['comp_until'] >= $end)) { $keep++; continue; }
        $db->prepare("UPDATE app_users SET comp_plan='pro', comp_until=? WHERE id=?")->execute([$end, $a['id']]);
        $n++;
    }
    return "$n Tester haben jetzt Pro bis " . date('d.m.Y', strtotime($end)) . '.' . ($keep ? " $keep unverändert, weil schon mindestens so lange freigeschaltet." : '') . ($miss ? ' Noch ohne App-Konto: ' . implode(', ', $miss) . '. Klick später einfach noch einmal.' : '');
}

function tester_message(array $t): string
{
    $dev = ($t['geraet'] ?? '') === 'android' ? 'android' : 'iphone';
    return fill(tester_cfg("tester_text_$dev"), [
        'vorname' => trim(explode(' ', trim((string) $t['name']))[0] ?? ''), 'name' => (string) $t['name'],
        'link' => tester_cfg("tester_link_$dev"), 'gmail' => $t['gmail'] ?? null,
    ]) . (ig_get('tg_invite') !== '' && ($t['kontakt'] ?? '') !== 'mail' ? "\n\nPS: Neuigkeiten zum Test gibt es im Telegram-Kanal: " . ig_get('tg_invite') : '');
}

$SUGGEST = require __DIR__ . '/admin_suggest.php';

// Vorschläge, die noch nicht übernommen oder verworfen wurden
function open_suggestions(PDO $db, string $p, array $SUGGEST): array
{
    if (empty($SUGGEST[$p])) return [];
    $db->exec('CREATE TABLE IF NOT EXISTS a_flags (k TEXT PRIMARY KEY)');
    if ($db->query("SELECT 1 FROM a_flags WHERE k=" . $db->quote("suggest:$p"))->fetchColumn()) return [];
    $key = $SUGGEST[$p]['key'];
    $have = array_flip($db->query("SELECT $key FROM " . tbl($p))->fetchAll(PDO::FETCH_COLUMN));
    return array_values(array_filter($SUGGEST[$p]['rows'], fn($r) => !isset($have[$r[$key]])));
}

function strftime_de(): string
{
    $t = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'][(int) date('w')];
    $m = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'][(int) date('n') - 1];
    return "$t, " . date('j') . ". $m " . date('Y');
}

/** Kleine Verlaufslinie als SVG. */
function spark(array $v): string
{
    $n = count($v);
    if ($n < 2) return '';
    $max = max(1, ...$v);
    $pts = [];
    foreach ($v as $i => $y) $pts[] = round($i / ($n - 1) * 100, 1) . ',' . round(28 - $y / $max * 26, 1);
    $line = implode(' ', $pts);
    return '<svg class="spark" viewBox="0 0 100 30" preserveAspectRatio="none" aria-hidden="true"><polygon points="0,30 ' . $line . ' 100,30"/><polyline points="' . $line . '"/></svg>';
}

/** Kennzahlen für Übersicht und App-Schnittstelle (/admin/api.php?r=stats). */
function admin_stats(PDO $db, int $days = 30): array
{
    $today = date('Y-m-d');
    $days = in_array($days, [7, 30, 90], true) ? $days : 30;
    $subs = $db->query('SELECT status, COUNT(*) FROM subscribers GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $confirmed = (int) ($subs['confirmed'] ?? 0);
    $pending = (int) ($subs['pending'] ?? 0);
    // Tagesreihen über Zeitraum + Vorzeitraum (bestätigte Anmeldungen nach Bestätigungsdatum, Abstimmungen nach Datum)
    $series = function (string $sql) use ($db, $days): array {
        $all = array_fill_keys(array_map(fn($i) => date('Y-m-d', strtotime("-$i days")), range(2 * $days - 1, 0)), 0);
        $st = $db->prepare($sql);
        $st->execute(['-' . (2 * $days) . ' days']);
        foreach ($st as $r) if (isset($all[$r['d']])) $all[$r['d']] = (int) $r['n'];
        return [array_slice($all, $days, null, true), array_slice($all, 0, $days, true)];
    };
    [$daily, $prevDaily] = $series("SELECT date(confirmed_at, 'localtime') d, COUNT(*) n FROM subscribers WHERE status='confirmed' AND confirmed_at > datetime('now', ?) GROUP BY d");
    [$fbDaily, $fbPrev] = $series("SELECT date(created_at, 'localtime') d, COUNT(*) n FROM feedback WHERE created_at > datetime('now', ?) GROUP BY d");
    $last7 = array_sum(array_slice($daily, -7));
    $prev7 = array_sum(array_slice(array_merge($prevDaily, $daily), -14, 7));
    $sources = $db->query("SELECT COALESCE(source,'sonstige'), COUNT(*) FROM subscribers WHERE status='confirmed' GROUP BY 1")->fetchAll(PDO::FETCH_KEY_PAIR);

    $votes = array_fill_keys(array_keys(VOTE_LABELS), 0);
    $tools = [];
    $fb = $db->query('SELECT votes, current_tool FROM feedback')->fetchAll();
    foreach ($fb as $r) {
        foreach ((array) json_decode($r['votes'], true) as $id) $votes[$id] = ($votes[$id] ?? 0) + 1;
        if ($r['current_tool']) $tools[$r['current_tool']] = ($tools[$r['current_tool']] ?? 0) + 1;
    }
    arsort($votes);
    arsort($tools);

    $pipeline = [];
    $due = [];
    foreach (['influencer', 'shops'] as $k) {
        $pipeline[$k] = array_map('intval', $db->query('SELECT status, COUNT(*) FROM ' . tbl($k) . ' GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR));
        $st = $db->prepare('SELECT id, name, status, naechster_schritt FROM ' . tbl($k) . " WHERE naechster_schritt <= date(?, '+3 days') AND status NOT IN ('zusage','absage','pausiert') ORDER BY naechster_schritt");
        $st->execute([$today]);
        foreach ($st->fetchAll() as $r) $due[] = $r + ['bereich' => $k];
    }
    usort($due, fn($a, $b) => strcmp($a['naechster_schritt'], $b['naechster_schritt']));
    $st = $db->prepare("SELECT id, datum, kanal, format, titel, status FROM a_content WHERE datum BETWEEN ? AND date(?, '+13 days') ORDER BY datum, id");
    $st->execute([$today, $today]);
    $content = $st->fetchAll();
    $contentStatus = array_map('intval', $db->query('SELECT status, COUNT(*) FROM a_content GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR));
    $rev = $db->query("SELECT COUNT(*) n, AVG(sterne) avg, SUM(CASE WHEN status='offen' OR status IS NULL THEN 1 ELSE 0 END) offen FROM a_reviews")->fetch();
    $recent = $db->query("SELECT 'subscribers' AS bereich, 'confirmed' AS status, NULL AS name, confirmed_at AS t FROM subscribers WHERE status='confirmed'
        UNION ALL SELECT 'feedback', NULL, NULL, created_at FROM feedback
        UNION ALL SELECT 'influencer', status, name, COALESCE(updated_at, created_at) FROM a_influencer
        UNION ALL SELECT 'shops', status, name, COALESCE(updated_at, created_at) FROM a_shops
        UNION ALL SELECT 'content', status, titel, COALESCE(updated_at, created_at) FROM a_content
        ORDER BY t DESC LIMIT 8")->fetchAll();

    return [
        'generated_at' => gmdate('c'),
        'subscribers' => [
            'confirmed' => $confirmed, 'pending' => $pending,
            'confirm_rate' => $confirmed + $pending ? round($confirmed / ($confirmed + $pending) * 100) : null,
            'last_7_days' => $last7, 'previous_7_days' => $prev7, 'sources' => $sources,
            'period_days' => $days, 'period' => array_sum($daily), 'previous_period' => array_sum($prevDaily), 'daily' => $daily, 'previous_daily' => array_values($prevDaily),
        ],
        'feedback' => ['count' => count($fb), 'period' => array_sum($fbDaily), 'previous_period' => array_sum($fbPrev), 'daily' => $fbDaily, 'votes' => $votes, 'current_tools' => $tools],
        'outreach' => ['pipeline' => $pipeline, 'due' => $due],
        'content' => ['next_14_days' => $content, 'by_status' => $contentStatus],
        'reviews' => ['count' => (int) $rev['n'], 'average' => $rev['avg'] !== null ? round((float) $rev['avg'], 1) : null, 'open' => (int) $rev['offen']],
        'recent' => $recent,
        'downloads' => null, // ab App-Start (App Store Connect / Google Play / RevenueCat)
        'revenue' => null,   // ab App-Start (RevenueCat)
    ];
}

const EUR_PER_USD = 0.93; // Referenzkurs 18.12.2026: 1 € = 1,0704 $
const AI_FEATURES = ['coach' => 'Coach', 'coach_check' => 'Coach: Vorprüfung', 'food' => 'Ernährung KI', 'admin' => 'KI-Assistent', 'test' => 'Schlüsseltest'];
const PRO_NET_MONTH = 4.17; // € je Monat aus dem Jahresabo: 69,99 / 1,19 (MwSt.) * 0,85 (Store-Gebühr) / 12

/** KI-Kosten in Euro aus den Tagessummen von ai_log(), ohne Nutzerbezug. */
function ai_costs(PDO $db, int $days): array
{
    ai_usage_table();
    $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $sum = 'SUM(calls) calls, SUM(input) input, SUM(cache_write) cache_write, SUM(cache_read) cache_read, SUM(output) output, SUM(usd)*' . EUR_PER_USD . ' eur, MAX(max_usd)*' . EUR_PER_USD . ' max_eur';
    $q = function (string $sql) use ($db, $from): array { $st = $db->prepare($sql); $st->execute([$from]); return $st->fetchAll(); };
    $daily = [];
    for ($i = $days - 1; $i >= 0; $i--) $daily[date('Y-m-d', strtotime("-$i days"))] = [];
    foreach ($q('SELECT day, feature, SUM(calls) calls, SUM(usd)*' . EUR_PER_USD . ' eur FROM a_ai_usage WHERE day >= ? GROUP BY day, feature') as $r) if (isset($daily[$r['day']])) $daily[$r['day']][$r['feature']] = $r;
    return ['daily' => $daily, 'rows' => $q("SELECT feature, model, $sum FROM a_ai_usage WHERE day >= ? GROUP BY feature, model ORDER BY eur DESC"),
        'since' => $db->query('SELECT MIN(day) FROM a_ai_usage')->fetchColumn() ?: null];
}

/** Zähler für die Seitenleiste. */
function nav_counts(PDO $db): array
{
    $one = fn(string $sql) => (int) $db->query($sql)->fetchColumn();
    return [
        'subscribers' => $one("SELECT COUNT(*) FROM subscribers WHERE status='confirmed'"),
        'feedback' => $one('SELECT COUNT(*) FROM feedback'),
        'reviews' => $one("SELECT COUNT(*) FROM a_reviews WHERE status='offen' OR status IS NULL"),
        'content' => $one("SELECT COUNT(*) FROM a_content WHERE datum >= date('now','localtime') AND status != 'veroeffentlicht'"),
        'influencer' => $one("SELECT COUNT(*) FROM a_influencer WHERE status NOT IN ('absage') OR status IS NULL"),
        'shops' => $one("SELECT COUNT(*) FROM a_shops WHERE status NOT IN ('absage') OR status IS NULL"),
        'templates' => $one('SELECT COUNT(*) FROM a_templates'),
        'plans' => $one('SELECT COUNT(*) FROM a_plans'),
        'testers' => $one("SELECT COUNT(*) FROM a_testers WHERE status IS NULL OR status != 'inaktiv'"),
        'mail' => (int) mail_db()->query("SELECT COUNT(*) FROM a_mails WHERE richtung='ein' AND neu=1")->fetchColumn(),
    ];
}

/** Trichter Outreach: wie viele Kontakte haben welche Stufe mindestens erreicht. */
function outreach_funnel(array $pipeline): array
{
    $stage = ['recherche' => 0, 'entwurf' => 0, 'angeschrieben' => 1, 'nachfassen' => 1, 'pausiert' => 1, 'antwort' => 2, 'absage' => 2, 'zusage' => 3];
    $reach = [0, 0, 0, 0];
    foreach ($pipeline as $byStatus) foreach ($byStatus as $st => $n) for ($i = 0; $i <= ($stage[$st] ?? 0); $i++) $reach[$i] += $n;
    return array_combine(['Kontakte', 'Angeschrieben', 'Antwort', 'Zusage'], $reach);
}

/** Automatische Hinweise für "Was auffällt". @return list<array{0:string,1:string,2:?string}> [Stufe, Text, Link] */
function admin_insights(array $S): array
{
    $sub = $S['subscribers'];
    $out = [];
    $d = $sub['period_days'];
    $delta = $sub['previous_period'] ? round(($sub['period'] - $sub['previous_period']) / $sub['previous_period'] * 100) : null;
    $out[] = ['info', "Kurz gesagt: {$sub['period']} neue Anmeldungen in $d Tagen" . ($delta !== null ? ' (' . ($delta >= 0 ? '+' : '') . "$delta % zum Vorzeitraum)" : '') . ", {$S['feedback']['period']} Abstimmungen.", null];
    if ($sub['pending'] >= 3 && ($sub['confirm_rate'] ?? 100) < 70) $out[] = ['bad', "Nur {$sub['confirm_rate']} % bestätigen ihre Anmeldung. Landet die Bestätigungsmail im Spam?", '?p=subscribers'];
    if ($sub['last_7_days'] === 0) $out[] = ['warn', 'Keine neue Anmeldung in den letzten 7 Tagen. Zeit für einen Post mit Link auf vialnote.de.', '?p=content&edit=new'];
    foreach (mail_db()->query('SELECT email, fehler FROM a_postfach WHERE fehler IS NOT NULL')->fetchAll() as $b) $out[] = ['bad', "Postfach {$b['email']}: {$b['fehler']}", '?p=mail'];
    if ($n = (int) mail_db()->query("SELECT COUNT(*) FROM a_mails WHERE status IN ('fehler','unklar','unzustellbar')")->fetchColumn()) $out[] = ['bad', $n . ($n > 1 ? ' Mails brauchen' : ' Mail braucht') . ' deinen Blick: nicht gesendet, unklar oder unzustellbar.', '?p=mail&t=aus'];
    $late = array_filter($S['outreach']['due'], fn($r) => $r['naechster_schritt'] < date('Y-m-d'));
    if ($late) $out[] = ['bad', count($late) . ' Kontakt' . (count($late) > 1 ? 'e' : '') . ' überfällig zum Nachfassen, zuerst ' . reset($late)['name'] . '.', '?p=' . reset($late)['bereich'] . '&contact=' . reset($late)['id']];
    $next7 = array_filter($S['content']['next_14_days'], fn($r) => $r['datum'] <= date('Y-m-d', strtotime('+6 days')));
    if (!$next7) $out[] = ['warn', 'Für die nächsten 7 Tage ist kein Beitrag geplant.', '?p=content&edit=new'];
    if ($S['reviews']['open']) $out[] = ['warn', $S['reviews']['open'] . ' Bewertung' . ($S['reviews']['open'] > 1 ? 'en warten' : ' wartet') . ' auf eine Antwort.', '?p=reviews'];
    $top = array_key_first(array_filter($S['feedback']['votes']));
    if ($top) $out[] = ['info', 'Meistgewünscht ist „' . (VOTE_LABELS[$top] ?? $top) . '“ mit ' . $S['feedback']['votes'][$top] . ' Stimmen.', '?p=feedback'];
    if (!ai_provider_key()) $out[] = ['info', 'KI-Assistent wartet noch auf den API-Schlüssel.', '?p=keys#k-anthropic'];
    return $out;
}

/** Strich-Icons für die Seitenleiste (24er Raster). */
function icon(string $k): string
{
    $d = [
        'overview' => 'M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z',
        'subscribers' => 'M16 19v-1a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v1M9 10a3 3 0 1 0 0-6 3 3 0 0 0 0 6M22 19v-1a4 4 0 0 0-3-3.9M16 4.1a3 3 0 0 1 0 5.8',
        'feedback' => 'M4 20V10M10 20V4M16 20v-7M22 20H2',
        'reviews' => 'M12 3l2.8 5.7 6.2.9-4.5 4.4 1 6.2L12 17.3 6.5 20.2l1-6.2L3 9.6l6.2-.9z',
        'content' => 'M8 2v4M16 2v4M3 9h18M5 4h14a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2',
        'influencer' => 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8M4 21a8 8 0 0 1 16 0M19 3l1 2 2 .5-1.5 1.5.5 2-2-1-2 1 .5-2L16 5.5l2-.5z',
        'shops' => 'M3 9l1.5-5h15L21 9M3 9h18M3 9v11h18V9M9 20v-6h6v6',
        'templates' => 'M4 6h16v12H4zM4 7l8 6 8-6',
        'mail' => 'M3 13l3-8h12l3 8v6H3zM3 13h5l1.5 3h5L16 13h5',
        'instagram' => 'M7 3h10a4 4 0 0 1 4 4v10a4 4 0 0 1-4 4H7a4 4 0 0 1-4-4V7a4 4 0 0 1 4-4M12 16a4 4 0 1 0 0-8 4 4 0 0 0 0 8M17.5 6.5h.01',
        'ai' => 'M12 3l1.8 4.7L18.5 9.5l-4.7 1.8L12 16l-1.8-4.7L5.5 9.5l4.7-1.8zM19 15l.8 2.2L22 18l-2.2.8L19 21l-.8-2.2L16 18l2.2-.8z',
        'keys' => 'M6 11h12v10H6zM8.5 11V7a3.5 3.5 0 0 1 7 0v4M12 15v2',
        'downloads' => 'M12 3v12M7 10l5 5 5-5M4 21h16',
        'kosten' => 'M4 20V4M4 20h16M8 16v-4M12 16V8M16 16v-6',
        'plans' => 'M3 7h18v12H3zM3 11h18M7 15h4',
        'payments' => 'M17 7a5 5 0 1 0 0 10M4 10h9M4 14h9',
        'theme' => 'M21 13A9 9 0 1 1 11 3a7 7 0 0 0 10 10',
        'logout' => 'M15 4h4a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1h-4M10 17l-5-5 5-5M5 12h11',
        'appusers' => 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8M4 21a8 8 0 0 1 16 0M17 14l2 2 4-4',
        'testers' => 'M7 2h10a2 2 0 0 1 2 2v16a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2M11 18h2M9 9l2 2 4-4',
        'portale' => 'M15 3a6 6 0 1 0 0 12 6 6 0 0 0 0-12M10.8 13.2 3 21M6 18l2.5 2.5M16 8h.01',
        'calendar' => 'M8 2v4M16 2v4M3 9h18M5 4h14a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2',
    ][$k] ?? '';
    return '<svg class="ico" viewBox="0 0 24 24" aria-hidden="true"><path d="' . $d . '"/></svg>';
}

/** Flächendiagramm als SVG mit Vorzeitraum gestrichelt. */
function area_chart(array $vals, array $prev): string
{
    $n = count($vals);
    $max = max(1, ...$vals, ...$prev);
    $max = $max <= 4 ? 4 : (int) ceil($max / 4) * 4;
    $pt = fn($i, $v) => round($i / max(1, $n - 1) * 600, 1) . ',' . round(190 - $v / $max * 175, 1);
    $line = implode(' ', array_map($pt, array_keys(array_values($vals)), array_values($vals)));
    $pline = implode(' ', array_map($pt, array_keys($prev), $prev));
    $grid = '';
    foreach ([0, .25, .5, .75, 1] as $g) {
        $y = round(190 - $g * 175, 1);
        $grid .= "<line x1=\"0\" x2=\"600\" y1=\"$y\" y2=\"$y\"/><text x=\"-6\" y=\"" . ($y + 3) . '">' . round($max * $g) . '</text>';
    }
    return '<svg class="area" viewBox="-24 0 630 200" preserveAspectRatio="none" role="img" aria-label="Verlauf pro Tag">'
        . '<defs><linearGradient id="ag" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="var(--blue)" stop-opacity=".45"/><stop offset="1" stop-color="var(--blue)" stop-opacity="0"/></linearGradient></defs>'
        . '<g class="grid">' . $grid . '</g>'
        . ($prev && array_sum($prev) ? '<polyline class="prev" points="' . $pline . '"/>' : '')
        . '<polygon class="fill" points="0,190 ' . $line . ' 600,190"/>'
        . '<polyline class="line" points="' . $line . '"/></svg>';
}
