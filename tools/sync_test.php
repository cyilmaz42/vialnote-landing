<?php
declare(strict_types=1);
// Selbsttest für sync.php: viele Geräte speichern gleichzeitig. Aufruf: php tools/sync_test.php
$dir = sys_get_temp_dir() . '/vn-sync-' . getmypid();
mkdir($dir);
file_put_contents("$dir/c.php", '<?php return ' . var_export(['db_path' => "$dir/db.sqlite", 'ip_salt' => 'x', 'site_url' => 'http://x', 'mail_log' => true, 'beta_plan' => 'free'], true) . ';');
putenv("VIALNOTE_CONFIG=$dir/c.php");
putenv('PHP_CLI_SERVER_WORKERS=8');
$srv = proc_open(['setsid', PHP_BINARY, '-S', '127.0.0.1:8795', '-t', __DIR__ . '/../web'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', "$dir/err", 'w']], $pipes);
register_shutdown_function(function () use ($srv, $dir) { posix_kill(-proc_get_status($srv)['pid'], SIGTERM); array_map('unlink', glob("$dir/*")); rmdir($dir); });
usleep(600_000);
require __DIR__ . '/../private/app_lib.php';
function check(bool $ok, string $what): void { if (!$ok) { echo "FEHLER: $what\n"; exit(1); } }
$db = app_db();
$tokens = [];
for ($i = 1; $i <= 4; $i++) {
    $db->prepare("INSERT INTO app_users (email, pw_hash, verified) VALUES (?, '', 1)")->execute(["t$i@x.de"]);
    $tokens[] = new_session((int) $db->lastInsertId());
}
/** Alle Anfragen gleichzeitig; [Status, JSON] je Anfrage. */
function burst(array $posts): array
{
    $m = curl_multi_init();
    $hs = array_map(function ($p) use ($m) {
        $ch = curl_init('http://127.0.0.1:8795/api/app/sync.php');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer $p[0]"], CURLOPT_POSTFIELDS => json_encode($p[1])]);
        curl_multi_add_handle($m, $ch);
        return $ch;
    }, $posts);
    do { curl_multi_exec($m, $run); curl_multi_select($m); } while ($run);
    return array_map(fn($ch) => [curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode((string) curl_multi_getcontent($ch), true)], $hs);
}
for ($round = 0; $round < 15; $round++) {
    $posts = [];
    foreach ($tokens as $t) for ($k = 0; $k < 4; $k++) $posts[] = [$t, ['baseVersion' => $round, 'data' => ['wer' => $k, 'fuell' => str_repeat('x', 50000)]]];
    $res = array_chunk(burst($posts), 4);
    foreach ($res as $u => $r) {
        $codes = array_column($r, 0);
        sort($codes);
        check($codes === [200, 409, 409, 409], "Runde $round: genau einer gewinnt, war " . implode(',', $codes));
        $win = array_search(200, array_column($r, 0), true);
        $now = json_decode($db->query("SELECT blob FROM app_data WHERE user_id=" . ($u + 1))->fetchAll()[0]['blob'], true);
        check($now['wer'] === $win, 'gespeichert ist der Stand, der die Zusage bekam');
        foreach ($r as $x) if ($x[0] === 409) check($x[1]['version'] === $round + 1 && $x[1]['data']['wer'] === $win, '409 liefert den neuen Stand');
    }
}
echo "ok\n";
