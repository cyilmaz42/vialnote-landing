<?php
// Selbsttest: Tarif und Kaufangaben aus der Antwort von RevenueCat, Anzeige im Web-Konto. Aufruf: php tools/plan_test.php
declare(strict_types=1);
$dir = sys_get_temp_dir() . '/vn' . bin2hex(random_bytes(4));
mkdir($dir);
register_shutdown_function(function () use ($dir) { array_map('unlink', glob("$dir/*")); rmdir($dir); });
file_put_contents("$dir/c.php", "<?php return ['db_path'=>'$dir/db.sqlite','ip_salt'=>'x','revenuecat_secret'=>'x'];");
putenv("VIALNOTE_CONFIG=$dir/c.php");
require __DIR__ . '/../private/app_lib.php';
function same($a, $b): void { if ($a !== $b) { echo 'FEHLER: ', json_encode($a), ' statt ', json_encode($b), "\n"; exit(1); } }
$z = '2099-01-06T10:00:00Z';
$pro = fn(array $e, array $s) => ['entitlements' => ['pro' => $e + ['expires_date' => $z]], 'subscriptions' => [$e['product_identifier'] => $s]];
same(store_info([]), ['free', 0, []]);
same(store_info($pro(['product_identifier' => 'vialnote_pro_yearly'], ['period_type' => 'trial'])), ['pro', 0, ['until' => $z, 'trial' => true, 'ends' => false, 'period' => 'year']]); // Apple
same(store_info($pro(['product_identifier' => 'vialnote_pro', 'product_plan_identifier' => 'monthly'], ['period_type' => 'normal', 'unsubscribe_detected_at' => $z])), ['pro', 0, ['until' => $z, 'trial' => false, 'ends' => true, 'period' => 'month']]); // Google
same(store_info(['entitlements' => ['pro' => ['expires_date' => '2020-01-01T00:00:00Z', 'product_identifier' => 'x'], 'food' => ['expires_date' => $z], 'lifetime' => ['expires_date' => null]]]), ['lifetime', 1, []]);
$db = app_db();
$db->exec('ALTER TABLE app_users ADD COLUMN comp_until TEXT'); // legt sonst das Dashboard an
$db->exec("INSERT INTO app_users (id, email, pw_hash, plan, plan_info, plan_checked_at) VALUES (1, 'a@b.de', '', 'pro', '{\"until\":\"$z\",\"trial\":true}', datetime('now'))");
$u = fn() => $db->query('SELECT * FROM app_users')->fetchAll()[0];
same(plan_info($u(), user_plan($u())), ['source' => 'store', 'until' => $z, 'trial' => true]);
$db->exec("UPDATE app_users SET plan='free', plan_info='[]', comp_plan='pro', comp_until='2099-01-01'");
same(plan_info($u(), user_plan($u())), ['source' => 'gift', 'until' => '2099-01-01']);
$db->exec("UPDATE app_users SET comp_until='2020-01-01'");
same(plan_info($u(), user_plan($u())), ['source' => null]);
echo "ok\n";
