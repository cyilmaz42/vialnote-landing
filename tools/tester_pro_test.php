<?php
// Selbsttest: Tester mit bestätigtem App-Konto bekommen automatisch Pro und genau eine Mail. Aufruf: php tools/tester_pro_test.php
declare(strict_types=1);
$dir = sys_get_temp_dir() . '/vn' . bin2hex(random_bytes(4));
mkdir($dir);
register_shutdown_function(function () use ($dir) { array_map('unlink', glob("$dir/*")); rmdir($dir); });
file_put_contents("$dir/c.php", "<?php return ['db_path'=>'$dir/db.sqlite','ip_salt'=>'x','mail_log'=>true,'mail_from'=>'hallo@vialnote.de','site_url'=>'https://x'];");
putenv("VIALNOTE_CONFIG=$dir/c.php");
require __DIR__ . '/../private/app_lib.php';
require __DIR__ . '/../private/admin_ig.php';
require __DIR__ . '/../private/admin_tg.php';
function same($a, $b): void { if ($a !== $b) { echo 'FEHLER: ', json_encode($a), ' statt ', json_encode($b), "\n"; exit(1); } }
$db = app_db();
same(tester_pro_auto(), 0); // noch keine Tester-Tabelle
$db->exec("CREATE TABLE a_testers (id INTEGER PRIMARY KEY, name TEXT, geraet TEXT, gmail TEXT, konto_email TEXT, kontakt TEXT, status TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT)");
$db->exec("INSERT INTO a_testers (id, name, gmail, konto_email, kontakt, status, created_at) VALUES
    (1, 'Anna Neu', NULL, 'Anna@x.de', 'mail', 'neu', '2027-01-01 10:00:00'),
    (2, 'Ben Unbestaetigt', 'ben@gmail.com', NULL, 'mail', 'neu', '2027-01-01 10:00:00'),
    (3, 'Cem Alt', NULL, 'cem@x.de', 'mail', 'installiert', '2026-12-20 10:00:00'),
    (4, 'Dana Inaktiv', NULL, 'dana@x.de', 'mail', 'inaktiv', '2027-01-01 10:00:00'),
    (5, 'Emre Laenger', NULL, 'emre@x.de', 'mail', 'neu', '2027-01-01 10:00:00'),
    (6, 'Fee Android', 'fee@gmail.com', NULL, 'telegram', 'eingeladen', '2027-01-01 10:00:00'),
    (8, 'Gero Altandroid', 'gero@gmail.com', NULL, 'mail', 'eingeladen', '2026-12-20 10:00:00')");
$db->exec("UPDATE a_testers SET geraet = CASE WHEN gmail IS NULL THEN 'iphone' ELSE 'android' END");
$db->exec("INSERT INTO app_users (id, email, pw_hash, verified) VALUES (1,'anna@x.de','',1),(2,'ben@gmail.com','',0),(3,'cem@x.de','',1),(4,'dana@x.de','',1),(5,'emre@x.de','',1),(6,'fee@gmail.com','',1),(7,'fremd@x.de','',1),(8,'gero@gmail.com','',1)");
$db->exec("UPDATE app_users SET comp_plan='pro' WHERE id=5"); // unbefristet geschenkt
same(tester_pro_auto(), 3); // Anna, Emre (Mail ja, Freischaltung bleibt unbefristet), Fee
$comp = fn() => $db->query("SELECT id, comp_plan || ':' || COALESCE(comp_until, '') FROM app_users ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
same($comp(), [1 => 'pro:2027-03-31', 2 => null, 3 => null, 4 => null, 5 => 'pro:', 6 => 'pro:2027-03-31', 7 => null, 8 => 'pro:2027-03-31'] /* 8: alter Android-Tester, still */);
same(tester_pro_auto(), 0); // jede Mail nur einmal
$db->exec('UPDATE app_users SET verified=1 WHERE id=2');
same(tester_pro_auto(), 1); // Ben hat bestätigt
$log = file_get_contents("$dir/mail.log");
same(substr_count($log, 'Pro ist für dich freigeschaltet'), 4);
same(substr_count($log, '[to cem@x.de]') + substr_count($log, '[to dana@x.de]') + substr_count($log, '[to fremd@x.de]') + substr_count($log, '[to gero@gmail.com]'), 0);
same(str_contains($log, 'Hey Anna!') && str_contains($log, 'für die ganze Testzeit'), true);
$u = $db->query('SELECT * FROM app_users WHERE id=1')->fetch();
same(user_plan($u), 'pro');
echo "ok\n";
