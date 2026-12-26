<?php
declare(strict_types=1);
// Selbsttest: ein Beitrag mit „Mit KI erstellt“ schickt is_ai_generated=true an Instagram, einer ohne nicht. Aufruf: php tools/ig_ki_test.php
$dir = sys_get_temp_dir() . '/vn-ig-' . getmypid();
mkdir($dir);
file_put_contents("$dir/r.php", '<?php file_put_contents(__DIR__ . "/log", $_SERVER["REQUEST_METHOD"] . " " . file_get_contents("php://input") . "\n", FILE_APPEND); echo json_encode(["id" => "1", "status_code" => "IN_PROGRESS"]);');
file_put_contents("$dir/c.php", '<?php return ' . var_export(['db_path' => "$dir/db.sqlite", 'ip_salt' => 'x', 'site_url' => 'http://x', 'ig_api_base' => 'http://127.0.0.1:8795/'], true) . ';');
putenv("VIALNOTE_CONFIG=$dir/c.php");
$srv = proc_open([PHP_BINARY, '-S', '127.0.0.1:8795', "$dir/r.php"], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
register_shutdown_function(function () use ($srv, $dir) { proc_terminate($srv); array_map('unlink', glob("$dir/*")); rmdir($dir); });
usleep(600_000);
require __DIR__ . '/../private/lib.php';
require __DIR__ . '/../private/admin_ig.php';
ig_cols();
ig_set('ig_token', 't');
$ins = db()->prepare("INSERT INTO a_content (datum, uhrzeit, kanal, format, text, status, medien, ki) VALUES ('2026-01-01', '18:00', 'instagram', ?, 'x', 'freigegeben', ?, ?)");
foreach ([['reel', 'http://x/a.mp4', '1'], ['reel', 'http://x/a.mp4', null], ['post', 'http://x/a.jpg', '1'], ['karussell', "http://x/a.jpg\nhttp://x/b.jpg", '1']] as $row) $ins->execute($row);
foreach (db()->query('SELECT * FROM a_content ORDER BY id')->fetchAll() as $r) ig_step($r, '1');
$posts = array_values(array_filter(explode("\n", (string) file_get_contents("$dir/log")), fn($l) => str_starts_with($l, 'POST')));
$has = fn(int $i) => str_contains($posts[$i] ?? '', 'is_ai_generated=true');
$ok = count($posts) === 6 && $has(0) && !$has(1) && $has(2) && !$has(3) && !$has(4) && $has(5); // 3 und 4 sind die Karussell-Teile
echo $ok ? "OK\n" : "FEHLER\n" . implode("\n", $posts) . "\n";
exit($ok ? 0 : 1);
