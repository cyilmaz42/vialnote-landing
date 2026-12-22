<?php
declare(strict_types=1);
// Selbsttest für Passwortregeln und Passkeys: startet die API lokal und spielt ein Handy mit eigenem Schlüssel. Aufruf: php tools/passkey_test.php
$dir = sys_get_temp_dir() . '/vn-pk-' . getmypid();
mkdir($dir);
file_put_contents("$dir/c.php", '<?php return ' . var_export(['db_path' => "$dir/db.sqlite", 'ip_salt' => 'x', 'site_url' => 'http://x', 'mail_log' => true, 'beta_plan' => 'free'], true) . ';');
putenv("VIALNOTE_CONFIG=$dir/c.php");
$srv = proc_open([PHP_BINARY, '-S', '127.0.0.1:8793', '-t', __DIR__ . '/../web'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', "$dir/err", 'w']], $pipes);
register_shutdown_function(function () use ($srv, $dir) { proc_terminate($srv); array_map('unlink', glob("$dir/*")); rmdir($dir); });
usleep(600_000);
function api(string $path, array $body, string $token = ''): array
{
    $ch = curl_init("http://127.0.0.1:8793/api/app/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_POSTFIELDS => json_encode($body), CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer $token"]]);
    $raw = curl_exec($ch);
    return json_decode((string) $raw, true) ?? exit("FEHLER $path: $raw\n" . file_get_contents($GLOBALS['dir'] . '/err'));
}
$n = 0;
function check(bool $ok, string $what): void { global $n; $n++; if (!$ok) { echo "FEHLER: $what\n"; exit(1); } }
function b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function client(string $type, string $challenge, string $origin): string { return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $origin, 'crossOrigin' => false]); }
const RP = 'www.vialnote.de';
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$ec = openssl_pkey_get_details($key)['ec'];
[$x, $y] = [str_pad($ec['x'], 32, "\0", STR_PAD_LEFT), str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)];
$credId = random_bytes(20);
$create = function (string $challenge, string $origin = 'https://' . RP, int $flags = 0x45, ?string $id = null) use ($x, $y, $credId): array {
    $id ??= $credId;
    $cose = "\xa5\x01\x02\x03\x26\x20\x01\x21\x58\x20$x\x22\x58\x20$y";
    $auth = hash('sha256', RP, true) . chr($flags) . "\0\0\0\0" . str_repeat("\0", 16) . pack('n', strlen($id)) . $id . $cose;
    return ['id' => b64($id), 'response' => ['clientDataJSON' => b64(client('webauthn.create', $challenge, $origin)),
        'attestationObject' => b64("\xa3\x63fmt\x64none\x67attStmt\xa0\x68authData\x58" . chr(strlen($auth)) . $auth)]];
};
$get = function (string $challenge, string $origin = 'https://' . RP, int $flags = 0x05, string $rp = RP) use ($key, $credId): array {
    $auth = hash('sha256', $rp, true) . chr($flags) . "\0\0\0\0";
    $client = client('webauthn.get', $challenge, $origin);
    openssl_sign($auth . hash('sha256', $client, true), $sig, $key, OPENSSL_ALGO_SHA256);
    return ['id' => b64($credId), 'response' => ['clientDataJSON' => b64($client), 'authenticatorData' => b64($auth), 'signature' => b64($sig)]];
};
$challenge = fn(string $op = 'options_get', string $t = '') => api('passkey.php', ['op' => $op], $t)['options']['challenge'];
$login = fn(array $c) => api('passkey.php', ['op' => 'login', 'credential' => $c]);

// Passwortregeln direkt (die API begrenzt Registrierungen auf 10 je Stunde)
ob_start();
require __DIR__ . '/../private/app_lib.php';
ob_end_clean();
foreach (['1234567890', 'aaaaaaaaaaaa', 'Passwort123!', 'P4ssw0rt2026', 'qwertz12345', 'abcdefghij', 'hallohallo1', 'mustermann99', 'Vialnote2026!', 'Sommer2026!!'] as $p) check(weak_password($p, 'max.mustermann@example.com'), "zu schwach erkannt: $p");
foreach (['Tisch-Wolke-Banane', 'xK9#2!7$4?q8', 'rufus-gukpi1-ziqRoc', 'korrekt pferd batterie', 'Kj8mNp2xQw', 'моята парола тук'] as $p) check(!weak_password($p, 'max.mustermann@example.com'), "gut erlaubt: $p");

$reg = fn(string $mail, string $pw) => api('register.php', ['email' => $mail, 'password' => $pw, 'healthConsent' => true]);
check(!$reg('a@example.com', 'kurz1234')['ok'], '8 Zeichen reichen nicht mehr');
check(!$reg('a@example.com', 'Passwort123!')['ok'], 'schwaches Passwort abgelehnt');
$a = $reg('a@example.com', 'Tisch-Wolke-Banane');
$b = $reg('b@example.com', 'Lampe-Hafen-Zitrone');
check($a['ok'] && $b['ok'], 'Konten angelegt');
app_db()->prepare('UPDATE app_users SET pw_hash=? WHERE id=?')->execute([password_hash('alt12345', PASSWORD_DEFAULT), $b['user']['id']]);
check(api('login.php', ['email' => 'b@example.com', 'password' => 'alt12345'])['ok'], 'altes kurzes Passwort meldet weiter an');

// Einrichten
check((api('passkey.php', ['op' => 'options_create'])['error'] ?? '') === 'login', 'Einrichten nur angemeldet');
$opt = api('passkey.php', ['op' => 'options_create'], $a['token'])['options'];
check($opt['rp']['id'] === RP && !str_contains(base64_decode($opt['user']['id']), '@'), 'Vorgaben');
$add = fn(array $c, string $t) => api('passkey.php', ['op' => 'create', 'credential' => $c], $t)['ok'];
check(!$add($create($opt['challenge']), $b['token']), 'Aufgabe eines anderen Kontos');
check(!$add($create($opt['challenge'], 'https://evil.example'), $a['token']), 'fremde Herkunft');
check(!$add($create($opt['challenge'], flags: 0x41), $a['token']), 'ohne Face ID / Code');
check($add($create($challenge('options_create', $a['token'])), $a['token']), 'Einrichten klappt');
check(!$add($create($challenge('options_create', $b['token'])), $b['token']), 'gleicher Passkey nicht für zweites Konto');
check(!$add(['response' => ['clientDataJSON' => b64(client('webauthn.create', $challenge('options_create', $a['token']), 'https://' . RP)), 'attestationObject' => b64("\xbf\xff")]], $a['token']), 'kaputtes CBOR');
check(count(api('passkey.php', ['op' => 'options_create'], $a['token'])['options']['excludeCredentials']) === 1, 'vorhandener Passkey ausgeschlossen');

// Anmelden
$c = $challenge();
$ok = $get($c);
$r = $login($ok);
check($r['ok'] && $r['user']['email'] === 'a@example.com', 'Anmelden klappt');
$links = json_decode(file_get_contents(__DIR__ . '/../web/.well-known/assetlinks.json'), true)[0]['target']['sha256_cert_fingerprints'];
foreach ($links as $h) check($login($get($challenge(), 'android:apk-key-hash:' . b64(hex2bin(str_replace(':', '', $h)))))['ok'], "Android-App mit Signatur $h");
check(!$login($get($challenge(), 'android:apk-key-hash:' . b64(random_bytes(32))))['ok'], 'fremde Android-App');
check(!$login($ok)['ok'], 'zweites Mal dieselbe Antwort');
check(!$login($get('selbst-ausgedacht'))['ok'], 'erfundene Aufgabe');
check(!$login($get($challenge(), 'https://evil.example'))['ok'], 'fremde Herkunft beim Anmelden');
check(!$login($get($challenge(), rp: 'evil.example'))['ok'], 'fremde rpId');
check(!$login($get($challenge(), flags: 0x01))['ok'], 'Anmelden ohne Prüfung der Person');
$bad = $get($challenge()); $bad['response']['signature'] = $get($challenge())['response']['signature'];
check(!$login($bad)['ok'], 'falsche Unterschrift');
check(!$login($get($challenge('options_create', $a['token'])))['ok'], 'Aufgabe fürs Einrichten gilt nicht zum Anmelden');
$old = $challenge(); app_db()->exec("UPDATE app_challenges SET created_at=datetime('now','-6 minutes')");
check(!$login($get($old))['ok'], 'abgelaufene Aufgabe');

// Entfernen, Zurücksetzen, Löschen
$ch = curl_init('http://127.0.0.1:8793/api/app/me.php');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => ["Authorization: Bearer {$a['token']}"]]);
check(json_decode((string) curl_exec($ch), true)['passkeys'] === 1, 'me.php zählt Passkeys');
app_db()->exec("UPDATE app_users SET verified=1, reset_hash='" . hash('sha256', 'T') . "', reset_until=datetime('now','+1 hour') WHERE id={$a['user']['id']}");
check(!api('reset.php', ['token' => 'T', 'password' => 'Passwort123!'])['ok'], 'Zurücksetzen prüft das Passwort');
check(api('reset.php', ['token' => 'T', 'password' => 'Kerze-Museum-Banane'])['ok'], 'Zurücksetzen klappt danach mit demselben Link');
check(!$login($get($challenge()))['ok'], 'Passkey ist nach dem Zurücksetzen weg, auch bei bestätigter Adresse');
$a = api('login.php', ['email' => 'a@example.com', 'password' => 'Kerze-Museum-Banane']);
check($add($create($challenge('options_create', $a['token'])), $a['token']), 'neu eingerichtet');
check(!api('delete.php', ['passkey' => $get($challenge())], $b['token'])['ok'], 'fremder Passkey löscht nicht');
check(!api('delete.php', [], $a['token'])['ok'], 'Löschen ohne Nachweis');
check(api('passkey.php', ['op' => 'remove'], $a['token'])['ok'] && !$login($get($challenge()))['ok'], 'entfernt');
check($add($create($challenge('options_create', $a['token'])), $a['token']), 'wieder eingerichtet');
check(api('delete.php', ['passkey' => $get($challenge())], $a['token'])['ok'], 'Löschen per Passkey');
check((int) app_db()->query('SELECT COUNT(*) FROM app_passkeys')->fetchColumn() === 0, 'Passkey mit dem Konto gelöscht');
check(api('delete.php', ['password' => 'alt12345'], $b['token'])['ok'], 'Löschen per Passwort');
check(trim((string) preg_replace('/^.*(Accepted|Closing|\[\d+\]:|Development Server).*$/m', '', file_get_contents("$dir/err"))) === '', 'keine PHP-Warnungen: ' . file_get_contents("$dir/err"));
echo "ok ($n Prüfungen)\n";
