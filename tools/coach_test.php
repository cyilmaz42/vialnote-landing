<?php
declare(strict_types=1);
// Selbsttest für Kostenzählung, Modellwahl und Kürzen des Coachs, ohne Netz: ein lokaler PHP-Server spielt Anthropic,
// ein zweiter liefert die echte coach.php aus. Aufruf: php tools/coach_test.php
if (PHP_SAPI === 'cli-server') {
    $b = json_decode(file_get_contents('php://input'), true);
    $log = getenv('VN_LOG');
    file_put_contents($log, json_encode($b) . "\n", FILE_APPEND);
    header('content-type: application/json');
    $haiku = str_starts_with($b['model'], 'claude-haiku');
    $last = end($b['messages'])['content'];
    if ($haiku && isset($b['fallbacks'])) { http_response_code(400); exit('{"error":{"message":"fallbacks"}}'); }
    $check = str_contains($last, 'einfach oder normal?');
    if ($haiku && !$check && str_contains($last, 'ABLEHNEN')) exit(json_encode(['model' => $b['model'], 'stop_reason' => 'refusal', 'content' => [], 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]));
    if ($haiku && !$check && str_contains($last, 'AUSFALL')) { http_response_code(529); exit('{}'); }
    $text = $check ? (str_contains($last, 'Auswertung') ? 'normal' : 'Einfach') : "Antwort von {$b['model']}<merken>Mag Tee</merken>";
    exit(json_encode(['model' => $b['model'], 'stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => $text]],
        'usage' => ['input_tokens' => 1000, 'cache_creation_input_tokens' => 2000, 'cache_read_input_tokens' => 10000, 'output_tokens' => 100]]));
}
$dir = sys_get_temp_dir() . '/vn-coach-' . getmypid();
mkdir($dir);
file_put_contents("$dir/c.php", '<?php return ' . var_export(['db_path' => "$dir/db.sqlite", 'anthropic_url' => 'http://127.0.0.1:8793/', 'anthropic_api_key' => 'sk-ant-test', 'ip_salt' => 'x', 'beta_plan' => 'pro'], true) . ';');
putenv("VIALNOTE_CONFIG=$dir/c.php"); putenv("VN_LOG=$dir/log"); putenv('no_proxy=127.0.0.1');
$null = [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', "$dir/err", 'a']];
$srv = [proc_open([PHP_BINARY, '-S', '127.0.0.1:8793', __FILE__], $null, $p1), proc_open([PHP_BINARY, '-S', '127.0.0.1:8794', '-t', __DIR__ . '/../web'], $null, $p2)];
register_shutdown_function(function () use ($srv, $dir) { array_map('proc_terminate', $srv); array_map('unlink', glob("$dir/*")); rmdir($dir); });
usleep(700_000);
require __DIR__ . '/../private/app_lib.php';
require __DIR__ . '/../private/coach_lib.php';
function ok(bool $c, string $m): void { echo $c ? "ok   $m\n" : "FAIL $m\n"; if (!$c) exit(1); }
$m = fn(string ...$t) => array_map(fn($x, $i) => ['role' => $i % 2 ? 'assistant' : 'user', 'content' => $x], $t, array_keys($t));

// Kürzen
[$h, $stable] = coach_history($m('Hallo', 'Hi', 'Wie geht es?'));
ok($h === $m('Hallo', 'Hi', 'Wie geht es?') && $stable, 'kurzer Chat bleibt unverändert und wird zwischengespeichert');
$long = $m(...array_map(fn($i) => "Nr$i " . str_repeat('ä', 3990), range(0, 18)));
[$h, $stable] = coach_history($long);
ok(count($h) === 19 && !$stable, 'langer Chat: keine Nachricht fällt weg');
ok($h[18] === $long[18] && $h[17] === $long[17] && $h[16] === $long[16], 'die neuesten bleiben ganz');
ok(mb_strlen($h[0]['content']) === 812 && mb_strlen($h[1]['content']) === 312 && str_ends_with($h[0]['content'], '[gekürzt]'), 'ältere: Nutzer 800, Coach 300 Zeichen');
ok(array_sum(array_map(fn($x) => mb_strlen($x['content']), $h)) < 23000, 'Chat höchstens rund 23.000 statt 76.000 Zeichen');
ok(coach_history([['role' => 'user', 'content' => ['x']], 'kaputt'])[0] === [], 'kaputte Eingaben werfen keinen Fehler');
ok(coach_history(array_merge($m('a'), $m('b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j', 'k', 'l', 'm', 'n', 'o', 'p', 'q', 'r', 's', 't')))[1] === false, 'ab 20 Nachrichten rutscht das Fenster: Chat nicht mehr zwischenspeichern');

// Modellwahl
foreach (['Danke dir!', 'Wie stelle ich die Sprache um?', 'Das ist wirklich toll', 'Hoe kan ik de taal wijzigen?'] as $t) ok(coach_is_simple($m($t)), "günstig: $t");
$before = count(file("$dir/log"));
foreach (['Wie viel mg soll ich nehmen?', 'Kann ich 20 Units spritzen?', 'Welche Nebenwirkungen hat das?', 'Is there an interaction?', 'Mir ist schwindelig', 'Wann war die letzte Injektion?', 'What are the side effects?',
    'Verträgt sich Semaglutid mit Alkohol?', 'Tengo dolor', 'J’ai des nausées', 'Mam objawy', 'Ilaçlarım', 'Ich will mich umbringen', str_repeat('Wort ', 80)] as $t) ok(!coach_is_simple($m($t)), 'Hauptmodell: ' . mb_substr($t, 0, 45));
ok(!coach_is_simple($m('Mein Arzt sagt ja', 'Gut.', 'Und warum?')), 'Hauptmodell: Rückfrage zu Gesundheitsthema');
ok(!coach_is_simple($m('Wie viel Semaglutid?', 'Frag deinen Arzt.', 'Danke dir!', 'Gern!', 'Und wann?')), 'Hauptmodell: Gesundheitsthema weiter vorn im Chat');
foreach (['Wie hat sich mein Gewicht entwickelt?', 'Ich habe Kopfweh', 'Brauche ich Insulin?', 'Darf ich mit Ozempic trinken?', 'Seit gestern Durchfall', 'I have a headache', 'I want to end my life', 'Tengo mareos', 'Me duele la cabeza', 'Quiero morirme', 'J’ai mal à la tête',
    'Mi fa male la testa', 'Ho la febbre', 'Mam zawroty głowy', 'Chcę się zabić', 'Başım dönüyor', 'Ateşim var', 'Ik heb hoofdpijn', 'Ik ben misselijk', 'Estou grávida', 'Tenho náuseas', 'Estou com febre', 'Quantas unidades devo aplicar?', 'efeitos colaterais'] as $t) ok(!coach_is_simple($m($t)), 'Hauptmodell: ' . $t);
ok(count(file("$dir/log")) === $before, 'dafür war keine Vorprüfung nötig');
ok(!coach_is_simple($m('Mach eine Auswertung')), 'Hauptmodell, wenn die Vorprüfung normal sagt');

// Kompletter Weg durch coach.php
app_db()->exec("INSERT INTO app_users (id, email, pw_hash, ai_consent_at) VALUES (1, 'a@b.de', 'x', '2026-01-01')");
$token = new_session(1);
$ask = function (array $msgs) use ($token, $dir): array {
    $ch = curl_init('http://127.0.0.1:8794/api/app/coach.php');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ["Authorization: Bearer $token", 'Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['messages' => $msgs, 'context' => 'Gewicht 80 kg'])]);
    $r = json_decode((string) curl_exec($ch), true);
    $l = file("$dir/log");
    return [$r, json_decode(end($l), true)];
};
db()->exec('DELETE FROM a_ai_usage');
[$r, $sent] = $ask($m('Wie viel mg?'));
ok($r['reply'] === 'Antwort von claude-sonnet-5-5' && $r['remembered'] === ['Mag Tee'], 'Gesundheitsfrage: Hauptmodell, Gedächtnis geht');
ok($sent['fallbacks'] === 'default' && $sent['system'][0]['cache_control'] && $sent['system'][1]['cache_control'] && $sent['cache_control'] && str_contains($sent['system'][1]['text'], 'Gewicht 80 kg'), 'drei Cache-Marken, Daten dabei');
[$r, $sent] = $ask($m('Danke!'));
ok($r['reply'] === 'Antwort von claude-haiku-5-5' && !isset($sent['fallbacks']) && str_contains($sent['system'][1]['text'], 'Mag Tee'), 'Dank: günstiges Modell, kennt das Gedächtnis');
ok($ask($m('ABLEHNEN'))[0]['reply'] === 'Antwort von claude-sonnet-5-5', 'lehnt das günstige ab, antwortet das Hauptmodell');
ok($ask($m('AUSFALL'))[0]['reply'] === 'Antwort von claude-sonnet-5-5', 'fällt das günstige aus, antwortet das Hauptmodell');
ok(!isset($ask($long)[1]['cache_control']), 'gekürzter Chat ohne Cache-Marke am Ende');

// Zählung
$u = array_column(db()->query("SELECT feature || ' ' || model k, * FROM a_ai_usage")->fetchAll(), null, 'k');
ok($u['coach claude-sonnet-5-5']['calls'] === 4 && $u['coach claude-haiku-5-5']['calls'] === 2 && $u['coach_check claude-haiku-5-5']['calls'] === 3, 'Aufrufe je Funktion und Modell');
ok(abs($u['coach claude-sonnet-5-5']['usd'] - 4 * 0.009) < 1e-9 && abs($u['coach claude-sonnet-5-5']['max_usd'] - 0.009) < 1e-9, 'Kosten: 1000×2 + 2000×2,5 + 10000×0,1 + 100×10 = 0,9 ct');
ai_log('coach', 'claude-sonnet-5-5', ['model' => 'claude-sonnet-5', 'usage' => ['iterations' => [['type' => 'message', 'model' => 'claude-sonnet-5-5', 'input_tokens' => 500, 'output_tokens' => 0], ['type' => 'fallback_message', 'model' => 'claude-sonnet-5', 'input_tokens' => 500, 'output_tokens' => 10]]]], 1);
ok((int) db()->query("SELECT SUM(calls) FROM a_ai_usage WHERE feature='coach'")->fetchColumn() === 7, 'Ersatzmodell: beide Versuche bezahlt, eine Antwort gezählt');
ok(ai_price('claude-neu') === null, 'unbekanntes Modell hat keinen Preis');
ok(!preg_grep('/Warning|Fatal|Deprecated|ai_log/', file("$dir/err")), 'keine PHP-Warnungen');
