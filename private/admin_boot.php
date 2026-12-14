<?php
declare(strict_types=1);
// Gemeinsamer Start für /admin/index.php und /admin/api.php: Config, Session, Tabellen, Helfer.
require __DIR__ . '/lib.php';
date_default_timezone_set('Europe/Berlin');
$SCHEMA = require __DIR__ . '/admin_schema.php';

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
require __DIR__ . '/admin_ai.php';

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
function admin_stats(PDO $db): array
{
    $today = date('Y-m-d');
    $subs = $db->query('SELECT status, COUNT(*) FROM subscribers GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
    $confirmed = (int) ($subs['confirmed'] ?? 0);
    $pending = (int) ($subs['pending'] ?? 0);
    // Tagesreihe der letzten 30 Tage (bestätigte Anmeldungen nach Bestätigungsdatum)
    $daily = array_fill_keys(array_map(fn($i) => date('Y-m-d', strtotime("-$i days")), range(29, 0)), 0);
    foreach ($db->query("SELECT date(confirmed_at, 'localtime') d, COUNT(*) n FROM subscribers WHERE status='confirmed' AND confirmed_at > datetime('now','-31 days') GROUP BY d") as $r) {
        if (isset($daily[$r['d']])) $daily[$r['d']] = (int) $r['n'];
    }
    $last7 = array_sum(array_slice($daily, -7));
    $prev7 = array_sum(array_slice($daily, -14, 7));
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
            'last_7_days' => $last7, 'previous_7_days' => $prev7, 'daily_30' => $daily, 'sources' => $sources,
        ],
        'feedback' => ['count' => count($fb), 'votes' => $votes, 'current_tools' => $tools],
        'outreach' => ['pipeline' => $pipeline, 'due' => $due],
        'content' => ['next_14_days' => $content, 'by_status' => $contentStatus],
        'reviews' => ['count' => (int) $rev['n'], 'average' => $rev['avg'] !== null ? round((float) $rev['avg'], 1) : null, 'open' => (int) $rev['offen']],
        'recent' => $recent,
        'downloads' => null, // ab App-Start (App Store Connect / Google Play / RevenueCat)
        'revenue' => null,   // ab App-Start (RevenueCat)
    ];
}
