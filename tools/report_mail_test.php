<?php
// Selbsttest Monatsmail: nur mit Einwilligung, nur bestätigte Adressen, einmal im Monat, Abmelden. Aufruf: php tools/report_mail_test.php
declare(strict_types=1);
$dir = sys_get_temp_dir() . '/vn' . bin2hex(random_bytes(4));
mkdir($dir);
register_shutdown_function(function () use ($dir) { array_map('unlink', glob("$dir/*")); rmdir($dir); });
file_put_contents("$dir/c.php", "<?php return ['db_path'=>'$dir/db.sqlite','ip_salt'=>'x','mail_log'=>true,'site_url'=>'https://example.test','mail_from'=>'a@example.test','mail_name'=>'V'];");
putenv("VIALNOTE_CONFIG=$dir/c.php");
require __DIR__ . '/../private/app_lib.php';
require __DIR__ . '/../private/report_mail.php';
function same($a, $b): void { if ($a !== $b) { echo 'FEHLER: ', json_encode($a), ' statt ', json_encode($b), "\n"; exit(1); } }
$db = app_db();
$db->exec("INSERT INTO app_users (id, email, pw_hash, verified, report_mail_at, report_token) VALUES
  (1, 'ja@example.test', '', 1, datetime('now'), 'tok1'), (2, 'nein@example.test', '', 1, NULL, NULL), (3, 'unbestaetigt@example.test', '', 0, datetime('now'), 'tok3')");
$at = fn(string $s) => new DateTimeImmutable($s, new DateTimeZone('Europe/Berlin'));
same(report_run($at('2027-01-15 09:00')), 'Monatsmail: nichts fällig');
same(report_run($at('2027-01-01 07:00')), 'Monatsmail: nichts fällig');
same(report_run($at('2027-01-01 08:05')), 'Monatsmail: 1 gesendet');
same(report_run($at('2027-01-02 08:05')), 'Monatsmail: 0 gesendet'); // einmal im Monat
$log = file_get_contents("$dir/mail.log");
same(substr_count($log, '[to '), 1);
same(str_contains($log, '[to ja@example.test] Dein Monatsbericht liegt bereit'), true);
same(str_contains($log, 'https://example.test/api/app/report_off.php?t=tok1'), true);
same((bool) preg_match('/kg|mg|Gewicht|Blutdruck/', $log), false); // keine Gesundheitsdaten in der Mail
$db->exec("UPDATE app_users SET report_mail_at=NULL WHERE id=1"); // abgemeldet
same(report_run($at('2027-02-01 08:05')), 'Monatsmail: 0 gesendet');
echo "ok\n";
