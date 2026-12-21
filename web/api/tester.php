<?php
// Öffentliche Tester-Anmeldung (vialnote.de/tester/). Landet in der Tester-Liste im Dashboard mit Status „Neu“.
require __DIR__ . '/../../private/lib.php';
$SCHEMA = require __DIR__ . '/../../private/admin_schema.php';

const TESTER_CONSENT = 'Ich bin einverstanden, dass Vialnote meine Angaben speichert und mich per WhatsApp zum Test kontaktiert. '
    . 'Bei Android wird meine Google-Adresse in die Testerliste bei Google Play eingetragen. Widerruf jederzeit per Mail an hallo@vialnote.de.';

$body = require_post();
foreach (['name', 'telefon', 'geraet', 'gmail', 'konto_email'] as $k) if (isset($body[$k]) && !is_string($body[$k])) respond(['ok' => false, 'error' => 'bad_request'], 400);
if (!empty($body['website'])) respond(['ok' => true]); // honeypot

$name = trim(preg_replace('/\s+/u', ' ', (string) ($body['name'] ?? '')));
$tel = trim((string) ($body['telefon'] ?? ''));
$digits = preg_replace('/\D/', '', $tel);
$dev = $body['geraet'] ?? '';
$gmail = strtolower(trim((string) ($body['gmail'] ?? '')));

if ($name === '' || mb_strlen($name) > 60) respond(['ok' => false, 'error' => 'name'], 400);
if (!preg_match('/^\+?[0-9 ()\/.-]{6,25}$/', $tel) || strlen($digits) < 7 || strlen($digits) > 15) respond(['ok' => false, 'error' => 'telefon'], 400);
if (!in_array($dev, ['iphone', 'android'], true)) respond(['ok' => false, 'error' => 'geraet'], 400);
if ($dev === 'android' && (strlen($gmail) > 254 || !filter_var($gmail, FILTER_VALIDATE_EMAIL))) respond(['ok' => false, 'error' => 'gmail'], 400);
if ($dev !== 'android') $gmail = '';
$konto = strtolower(trim((string) ($body['konto_email'] ?? '')));
if ($konto !== '' && (strlen($konto) > 254 || !filter_var($konto, FILTER_VALIDATE_EMAIL))) respond(['ok' => false, 'error' => 'konto_email'], 400);
if (($body['adult'] ?? null) !== true) respond(['ok' => false, 'error' => 'adult'], 400);
if (($body['consent'] ?? null) !== true) respond(['ok' => false, 'error' => 'consent'], 400);

$db = db();
// Tabelle wie im Dashboard (admin_db), plus ip_hash für die Sperre gegen Massen-Einträge.
$db->exec("CREATE TABLE IF NOT EXISTS a_testers (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT)");
$have = array_column($db->query('PRAGMA table_info(a_testers)')->fetchAll(), 'name');
foreach ([...array_keys($SCHEMA['testers']['fields']), 'ip_hash'] as $f) {
    if (!in_array($f, $have, true)) $db->exec("ALTER TABLE a_testers ADD COLUMN $f TEXT");
}

$hash = ip_hash();
if (too_many('a_testers', $hash, 5)) respond(['ok' => false, 'error' => 'rate'], 429);

// Dieselbe Nummer nur einmal (ohne Änderung, damit Fremde keine Google-Adresse austauschen können).
foreach ($db->query('SELECT telefon FROM a_testers')->fetchAll(PDO::FETCH_COLUMN) as $t) {
    $d = preg_replace('/\D/', '', (string) $t);
    if ($d !== '' && substr($d, -9) === substr($digits, -9)) respond(['ok' => true]); // +49 171… und 0171… sind dieselbe Nummer
}

$note = 'Selbst eingetragen über vialnote.de/tester am ' . (new DateTime('now', new DateTimeZone('Europe/Berlin')))->format('d.m.Y H:i')
    . '. Einwilligung: „' . TESTER_CONSENT . '“ 18+ bestätigt.';
$db->prepare("INSERT INTO a_testers (name, telefon, geraet, gmail, konto_email, play_liste, status, notiz, ip_hash) VALUES (?,?,?,?,?,?,?,?,?)")
    ->execute([$name, $tel, $dev, $gmail ?: null, $konto ?: null, $dev === 'android' ? 'nein' : null, 'neu', $note, $hash]);

// Kurze Info an uns, ohne Telefonnummer/Adresse in der Mail.
$devName = $dev === 'android' ? 'Android' : 'iPhone';
send_mail((string) cfg('mail_from'), "Neuer Tester: $devName",
    '<p>Neue Tester-Anmeldung (' . $devName . ').</p><p><a href="' . cfg('site_url') . '/admin/?p=testers">Im Dashboard einladen</a></p>',
    "Neue Tester-Anmeldung ($devName).\nIm Dashboard einladen: " . cfg('site_url') . '/admin/?p=testers');
respond(['ok' => true]);
