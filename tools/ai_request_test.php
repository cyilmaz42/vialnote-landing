<?php
declare(strict_types=1);
// Selbsttest des KI-Wegs ohne Netz: ein lokaler PHP-Server spielt Bedrock. Aufruf: php tools/ai_request_test.php
if (PHP_SAPI === 'cli-server') { // Ersatz-Bedrock: gibt die Anfrage als Text zurück; „NEIN“ lehnt Sonnet 5.5 ab
    $b = json_decode(file_get_contents('php://input'), true);
    header('content-type: application/json');
    $refuse = str_contains(json_encode($b['messages']), 'NEIN') && str_ends_with($b['model'], 'sonnet-5-5');
    if (str_contains(json_encode($b['messages']), 'KAPUTT')) { http_response_code(429); exit('{"error":{"message":"Too many tokens per day"}}'); }
    exit(json_encode(['stop_reason' => $refuse ? 'refusal' : 'end_turn', 'content' => $refuse ? [] : [['type' => 'text', 'text' => json_encode(['body' => $b, 'key' => $_SERVER['HTTP_X_API_KEY'], 'beta' => $_SERVER['HTTP_ANTHROPIC_BETA'] ?? null])]]]));
}
$dir = sys_get_temp_dir() . '/vn-ai-' . getmypid();
mkdir($dir);
$srv = proc_open([PHP_BINARY, '-S', '127.0.0.1:8791', __FILE__], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
file_put_contents("$dir/c.php", '<?php return ' . var_export(['db_path' => "$dir/db.sqlite", 'bedrock_url' => 'http://127.0.0.1:8791/', 'ip_salt' => 'x'], true) . ';');
putenv("VIALNOTE_CONFIG=$dir/c.php");
putenv('no_proxy=127.0.0.1');
register_shutdown_function(function () use ($srv, $dir) { proc_terminate($srv); array_map('unlink', glob("$dir/*")); rmdir($dir); });
usleep(500_000);
require __DIR__ . '/../private/lib.php';
require __DIR__ . '/../private/ai_request.php';
function ok(bool $c, string $m): void { echo $c ? "ok   $m\n" : "FAIL $m\n"; if (!$c) exit(1); }
$ask = fn(array $b) => ai_request('test', $b, 5, 'bedrock');
$sent = fn(array $r) => json_decode($r[1]['content'][0]['text'], true);

ok(in_array(ai_provider(), ['anthropic', 'bedrock'], true), 'Weg ist gültig');
db()->exec("CREATE TABLE a_settings (k TEXT PRIMARY KEY, v TEXT)");
db()->exec("INSERT INTO a_settings VALUES ('bedrock_api_key','ABSKtest'),('anthropic_api_key','sk-ant-test')");
$base = ['model' => 'claude-sonnet-5-5', 'max_tokens' => 9, 'fallbacks' => 'default', 'system' => 'S'];

$r = $sent($ask($base + ['messages' => [['role' => 'user', 'content' => 'a'], ['role' => 'assistant', 'content' => 'b'], ['role' => 'user', 'content' => 'c']], 'cache_control' => ['type' => 'ephemeral']]));
ok($r['body']['model'] === 'eu.anthropic.claude-sonnet-5-5', 'EU-Profil');
ok($r['key'] === 'ABSKtest' && $r['beta'] === null, 'Bedrock-Schlüssel, kein Anthropic-Beta-Header');
ok(!isset($r['body']['fallbacks'], $r['body']['cache_control']) && !isset($r['body']['fallbacks']) && !isset($r['body']['cache_control']), 'nicht unterstützte Felder entfernt');
ok($r['body']['messages'][2]['content'] === [['type' => 'text', 'text' => 'c', 'cache_control' => ['type' => 'ephemeral']]] && $r['body']['messages'][0]['content'] === 'a', 'Cache-Marke nur am letzten Block');

$photo = [['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => 'AAAA']], ['type' => 'text', 'text' => 'NEIN']];
$r = $sent($ask($base + ['messages' => [['role' => 'user', 'content' => $photo]], 'thinking' => ['type' => 'between_tools'], 'output_config' => ['effort' => 'low']]));
ok($r['body']['model'] === 'eu.anthropic.claude-sonnet-5' && $r['body']['thinking'] === ['type' => 'disabled'] && $r['body']['messages'][0]['content'] === $photo, 'Ablehnung: einmal Sonnet 5 in der EU, Foto unverändert');

[$st, $res] = $ask($base + ['messages' => [['role' => 'user', 'content' => 'KAPUTT']]]);
ok($st === 429 && $res['error']['message'] === 'Too many tokens per day', 'Fehler kommt durch, kein Ausweichen in die USA');
ok(bedrock_test('ABSKneu') === '', 'Schlüsseltest läuft durch alle drei Wege');
