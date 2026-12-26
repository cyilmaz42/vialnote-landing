<?php
// Öffentliche Tester-Anmeldung (vialnote.de/tester/). Landet in der Tester-Liste im Dashboard mit Status „Neu“.
require __DIR__ . '/../../private/lib.php';
require __DIR__ . '/../../private/admin_ig.php';
require __DIR__ . '/../../private/admin_tg.php';
$SCHEMA = require __DIR__ . '/../../private/admin_schema.php';

const TESTER_CONSENT = 'Ich bin einverstanden, dass Vialnote meine Angaben speichert und mich per E-Mail, über eine freiwillig angegebene Handynummer (Anruf oder WhatsApp) und, wenn ich das wähle, über den Telegram-Kanal zum Test kontaktiert. '
    . 'Bei Android wird meine Google-Adresse in die Testerliste bei Google Play eingetragen. Widerruf jederzeit per Mail an hallo@vialnote.de.';

// Plätze: Höchstzahl im Dashboard (Tester → Links und Einladungstexte), inaktive Tester zählen nicht.
function tester_places(): array
{
    $db = db();
    $max = ig_get('tester_max');
    $max = ctype_digit($max) && (int) $max > 0 ? (int) $max : 30;
    $used = $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='a_testers'")->fetchColumn()
        ? (int) $db->query("SELECT COUNT(*) FROM a_testers WHERE COALESCE(status, '') != 'inaktiv'")->fetchColumn() : 0;
    return ['max' => $max, 'frei' => max(0, $max - $used)];
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') respond(['ok' => true] + tester_places());

$body = require_post();
foreach (['name', 'kontakt', 'geraet', 'gmail', 'konto_email', 'telefon'] as $k) if (isset($body[$k]) && !is_string($body[$k])) respond(['ok' => false, 'error' => 'bad_request'], 400);
if (!empty($body['website'])) respond(['ok' => true]); // honeypot

$name = trim(preg_replace('/\s+/u', ' ', (string) ($body['name'] ?? '')));
$kontakt = $body['kontakt'] ?? '';
$dev = $body['geraet'] ?? '';
$gmail = strtolower(trim((string) ($body['gmail'] ?? '')));

if ($name === '' || mb_strlen($name) > 60) respond(['ok' => false, 'error' => 'name'], 400);
if (!in_array($dev, ['iphone', 'android'], true)) respond(['ok' => false, 'error' => 'geraet'], 400);
if ($dev === 'android' && (strlen($gmail) > 254 || !filter_var($gmail, FILTER_VALIDATE_EMAIL))) respond(['ok' => false, 'error' => 'gmail'], 400);
if ($dev !== 'android') $gmail = '';
$konto = strtolower(trim((string) ($body['konto_email'] ?? '')));
if ($konto === '' && $dev === 'iphone') respond(['ok' => false, 'error' => 'konto_email'], 400);
if ($konto !== '' && (strlen($konto) > 254 || !filter_var($konto, FILTER_VALIDATE_EMAIL))) respond(['ok' => false, 'error' => 'konto_email'], 400);
// Handynummer ist freiwillig; landet im Dashboard-Feld „WhatsApp-Nummer“.
$tel = trim((string) ($body['telefon'] ?? ''));
if ($tel !== '' && (!preg_match('~^\+?[0-9 ()/-]{6,24}$~', $tel) || strlen(preg_replace('/\D/', '', $tel)) < 6)) respond(['ok' => false, 'error' => 'telefon'], 400);
if (!in_array($kontakt, ['telegram', 'mail'], true)) respond(['ok' => false, 'error' => 'kontakt'], 400);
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

$note = 'eingetragen über vialnote.de/tester am ' . (new DateTime('now', new DateTimeZone('Europe/Berlin')))->format('d.m.Y H:i')
    . ', Neuigkeiten per ' . ($kontakt === 'mail' ? 'E-Mail' : 'Telegram') . '. Einwilligung: „' . TESTER_CONSENT . '“ 18+ bestätigt.';
$done = ['ok' => true, 'kanal' => $kontakt === 'telegram' ? ig_get('tg_invite') : ''];

// Dieselbe Adresse nur einmal. Vorhandene Angaben bleiben, weil jeder eine fremde Adresse eintippen kann. Wurde ein Tester
// noch nicht nach Telegram/E-Mail gefragt, kommt der Wunsch einmal in die Notiz, freischalten muss ihn Cetin.
$db->exec('BEGIN IMMEDIATE'); // Dublettenprüfung, Zählen und Eintragen am Stück, sonst rutschen gleichzeitige Anmeldungen doppelt durch
$st = $db->prepare("SELECT id, kontakt, notiz FROM a_testers WHERE lower(trim(konto_email)) IN (:k, :g) OR lower(trim(gmail)) IN (:k, :g) ORDER BY COALESCE(kontakt, '') = '' DESC LIMIT 1");
$st->execute(['k' => $konto ?: $gmail, 'g' => $gmail ?: $konto]);
$t = $st->fetch(); $st->closeCursor();
if ($t) {
    if ((string) $t['kontakt'] === '' && !str_contains((string) $t['notiz'], 'Erneut eingetragen')) {
        $db->prepare("UPDATE a_testers SET notiz=?, updated_at=datetime('now') WHERE id=?")
            ->execute([trim($t['notiz'] . "\nErneut $note Bitte kurz nachfragen und dann „Neuigkeiten über“ setzen."), $t['id']]);
        $db->exec('COMMIT');
        send_mail((string) cfg('mail_from'), 'Tester möchte Neuigkeiten', '<p>Ein bekannter Tester hat sich erneut eingetragen. Der Wunsch steht in seiner Notiz: <a href="' . cfg('site_url') . '/admin/?p=testers">Tester-Liste</a></p>',
            "Ein bekannter Tester hat sich erneut eingetragen. Der Wunsch steht in seiner Notiz:\n" . cfg('site_url') . '/admin/?p=testers');
    }
    if ($db->inTransaction()) $db->exec('COMMIT');
    respond($done);
}

if (tester_places()['frei'] < 1) respond(['ok' => false, 'error' => 'voll'], 409); // Bekannte Tester (oben) kommen trotzdem durch

$db->prepare("INSERT INTO a_testers (name, telefon, geraet, gmail, konto_email, kontakt, play_liste, status, notiz, ip_hash) VALUES (?,?,?,?,?,?,?,?,?,?)")
    ->execute([$name, $tel ?: null, $dev, $gmail ?: null, $konto ?: null, $kontakt, $dev === 'android' ? 'nein' : null, 'neu', 'Selbst ' . $note, $hash]);
$db->exec('COMMIT');
// iPhone bekommt den TestFlight-Link sofort; Android auch, wenn die Google-Gruppe eingerichtet ist, sonst erst nach „Ist eingetragen“ (Play-Liste).
$invite = tester_auto_invite((int) $db->lastInsertId());

// Kurze Info an uns, ohne Name/Adresse in der Mail.
$devName = $dev === 'android' ? 'Android' : 'iPhone';
$info = $invite === 'gesendet' ? 'Die Einladung mit dem Link ist automatisch rausgegangen.'
    : ($invite === 'wartet auf Play' ? 'Bitte die Gmail in die Play-Testerliste eintragen und im Dashboard „Ist eingetragen“ klicken, dann geht die Einladung automatisch raus.'
    : 'Die Einladung ist NICHT rausgegangen (' . $invite . '), bitte im Dashboard einladen.');
send_mail((string) cfg('mail_from'), "Neuer Tester: $devName",
    '<p>Neue Tester-Anmeldung (' . $devName . ').</p><p>' . htmlspecialchars($info) . '</p><p><a href="' . cfg('site_url') . '/admin/?p=testers">Tester-Liste</a></p>',
    "Neue Tester-Anmeldung ($devName).\n$info\nTester-Liste: " . cfg('site_url') . '/admin/?p=testers');
respond($done);
