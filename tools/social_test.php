<?php
declare(strict_types=1);
// Selbsttest für „Mit Apple / Google anmelden“: startet die API lokal und spielt Apple und Google mit eigenen Schlüsseln. Aufruf: php tools/social_test.php
$dir = sys_get_temp_dir() . '/vn-so-' . getmypid();
mkdir($dir);
file_put_contents("$dir/c.php", '<?php return ' . var_export(['db_path' => "$dir/db.sqlite", 'ip_salt' => 'x', 'site_url' => 'http://x', 'mail_log' => true, 'beta_plan' => 'free', 'google_aud' => ['web-id']], true) . ';');
putenv("VIALNOTE_CONFIG=$dir/c.php");
$srv = proc_open([PHP_BINARY, '-S', '127.0.0.1:8794', '-t', __DIR__ . '/../web'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', "$dir/err", 'w']], $pipes);
register_shutdown_function(function () use ($srv, $dir) { proc_terminate($srv); array_map('unlink', glob("$dir/*")); rmdir($dir); });
usleep(600_000);
function api(string $path, ?array $body, string $token = ''): array
{
    $ch = curl_init("http://127.0.0.1:8794/api/app/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer $token"]] + ($body === null ? [] : [CURLOPT_POSTFIELDS => json_encode($body)]));
    $raw = curl_exec($ch);
    app_db()->exec('DELETE FROM app_attempts');
    return json_decode((string) $raw, true) ?? exit("FEHLER $path: $raw\n" . file_get_contents($GLOBALS['dir'] . '/err'));
}
require __DIR__ . '/../private/app_lib.php';
require __DIR__ . '/../private/passkey_lib.php';
require_once __DIR__ . '/../private/social_lib.php';
$n = 0;
function check(bool $ok, string $what): void { global $n; $n++; if (!$ok) { echo "FEHLER: $what\n"; exit(1); } }

// Schlüssel der falschen Anbieter; die Kopie neben der Datenbank ist frisch, also fragt der Server nicht im Netz nach
$keys = [];
foreach (['apple', 'google'] as $p) {
    $keys[$p] = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $d = openssl_pkey_get_details($keys[$p])['rsa'];
    file_put_contents("$dir/jwks-$p.json", json_encode(['keys' => [['kty' => 'RSA', 'kid' => "$p-1", 'alg' => 'RS256', 'n' => b64u($d['n']), 'e' => b64u($d['e'])]]]));
}
$jwt = function (string $p, array $claims, array $head = [], ?OpenSSLAsymmetricKey $key = null) use ($keys): string {
    $m = b64u(json_encode($head + ['alg' => 'RS256', 'kid' => "$p-1"])) . '.' . b64u(json_encode($claims));
    openssl_sign($m, $s, $key ?? $keys[$p], OPENSSL_ALGO_SHA256);
    return "$m." . b64u($s);
};
$nonce = fn(): string => api('social.php', ['op' => 'nonce'])['nonce'];
$apple = fn(string $sub, string $mail, array $o = []) => ['provider' => 'apple', 'token' => $jwt('apple', $o + ['iss' => 'https://appleid.apple.com', 'aud' => 'de.vialnote.app', 'exp' => time() + 600, 'sub' => $sub, 'email' => $mail, 'email_verified' => 'true', 'nonce' => $nonce()])];
$google = fn(string $sub, string $mail, array $o = []) => ['provider' => 'google', 'token' => $jwt('google', $o + ['iss' => 'https://accounts.google.com', 'aud' => 'web-id', 'exp' => time() + 600, 'sub' => $sub, 'email' => $mail, 'email_verified' => true])];
$login = fn(array $s, bool $agree = false) => api('social.php', ['op' => 'login', 'healthConsent' => $agree] + $s);
$db = app_db();
$reg = fn(string $mail) => api('register.php', ['email' => $mail, 'password' => 'Kerze-Museum-Banane', 'healthConsent' => true]);
$reset = function (string $mail) use ($db): void {
    $db->prepare("UPDATE app_users SET reset_hash=?, reset_until=datetime('now','+1 hour') WHERE email=?")->execute([hash('sha256', 'T'), $mail]);
    check(api('reset.php', ['token' => 'T', 'password' => 'Kerze-Museum-Banane'])['ok'], "Passwort setzen für $mail");
};

// Neues Konto
$r = $login($apple('a1', 'x1@privaterelay.appleid.com'));
check(!$r['ok'] && $r['code'] === 'consent', 'neues Konto nur mit Einwilligung');
$a = $login($apple('a1', 'x1@privaterelay.appleid.com'), true);
check($a['ok'] && $a['user']['verified'] && $a['user']['email'] === 'x1@privaterelay.appleid.com', 'neues Apple-Konto');
check((bool) $db->query("SELECT health_consent_at FROM app_users WHERE id={$a['user']['id']}")->fetchColumn(), 'Einwilligung gespeichert');
$r = $login($apple('a1', ''));
check($r['ok'] && $r['user']['id'] === $a['user']['id'], 'zweite Anmeldung, auch ohne E-Mail im Ausweis');
check(($login($apple('a1', '', ['aud' => 'de.vialnote.web']))['user']['id'] ?? 0) === $a['user']['id'], 'Anmeldung im Browser trifft dasselbe Konto');
$me = api('me.php', null, $a['token']);
check($me['password'] === false && $me['social'] === ['apple'], 'me.php nennt die Zugänge');
foreach (['', ' ', 'Kerze-Museum-Banane'] as $pw) check(!api('login.php', ['email' => 'x1@privaterelay.appleid.com', 'password' => $pw])['ok'], 'ohne gesetztes Passwort passt keines');
check(!api('delete.php', ['password' => ''], $a['token'])['ok'], 'Löschen mit leerem Passwort');
$g = $login($google('g1', 'Neu@Gmail.com'), true);
check($g['ok'] && $g['user']['email'] === 'neu@gmail.com', 'neues Google-Konto');
check(!$login($google('g2', 'ohne@gmail.com', ['email_verified' => false]), true)['ok'], 'unbestätigte Adresse');

// Gefälschte Ausweise
$bad = ['fremde App' => ['aud' => 'com.evil'], 'fremder Aussteller' => ['iss' => 'https://evil.example'], 'abgelaufen' => ['exp' => time() - 1], 'erfundene Aufgabe' => ['nonce' => 'x'], 'ohne Kennung' => ['sub' => '']];
foreach ($bad as $what => $o) check(!$login($apple('a1', '', $o))['ok'], "Apple: $what");
foreach (array_diff_key($bad, ['erfundene Aufgabe' => 1]) as $what => $o) check(!$login($google('g1', '', $o))['ok'], "Google: $what");
$once = $apple('a1', '');
check($login($once)['ok'] && !$login($once)['ok'], 'Apple-Ausweis gilt nur einmal');
$c = ['iss' => 'https://accounts.google.com', 'aud' => 'web-id', 'exp' => time() + 600, 'sub' => 'g1', 'email' => 'neu@gmail.com', 'email_verified' => true];
check(!$login(['provider' => 'google', 'token' => $jwt('google', $c, [], $keys['apple'])])['ok'], 'mit fremdem Schlüssel unterschrieben');
check(!$login(['provider' => 'google', 'token' => $jwt('google', $c, ['alg' => 'HS256'])])['ok'], 'anderes Verfahren');
check(!$login(['provider' => 'google', 'token' => b64u('{"alg":"none","kid":"google-1"}') . '.' . b64u(json_encode($c)) . '.'])['ok'], 'ohne Unterschrift');
check(!$login(['provider' => 'google', 'token' => $jwt('google', $c, ['kid' => 'unbekannt'])])['ok'], 'unbekannter Schlüssel');
check(!$login(['provider' => 'apple', 'token' => $jwt('google', $c)])['ok'] && !$login(['provider' => 'x', 'token' => 'a.b.c'])['ok'] && !$login(['provider' => 'google', 'token' => ['x']])['ok'], 'falscher Anbieter');

// Gleiche Adresse wie ein bestehendes Konto
$p = $reg('max@gmail.com');
check($login($google('m1', 'max@gmail.com'), true)['code'] === 'exists', 'unbestätigtes Konto wird nicht übernommen');
$db->exec("UPDATE app_users SET verified=1 WHERE email='max@gmail.com'");
check($login($apple('m2', 'max@gmail.com'), true)['code'] === 'exists', 'Apple verwaltet Gmail nicht: kein stilles Zusammenlegen');
$r = $login($google('m1', 'max@gmail.com'));
check($r['ok'] && $r['user']['id'] === $p['user']['id'], 'bestätigtes Gmail-Konto wird mit Google verbunden');
check(api('login.php', ['email' => 'max@gmail.com', 'password' => 'Kerze-Museum-Banane'])['ok'], 'Passwort gilt weiter');
$f = $reg('chef@firma.de');
$db->exec("UPDATE app_users SET verified=1 WHERE email='chef@firma.de'");
check($login($google('f1', 'chef@firma.de'))['code'] === 'exists', 'Google-Konto mit fremdem Postfach');
check($login($google('f1', 'chef@firma.de', ['hd' => 'andere.de']))['code'] === 'exists', 'andere Google-Organisation');
check($login($google('f1', 'chef@firma.de', ['hd' => 'firma.de']))['user']['id'] === $f['user']['id'], 'Postfach bei Google Workspace');

// Von Hand verbinden
check((api('social.php', ['op' => 'link'] + $apple('m2', 'max@gmail.com'))['error'] ?? '') === 'login', 'Verbinden nur angemeldet');
check(api('social.php', ['op' => 'link'] + $apple('m2', 'max@gmail.com'), $p['token'])['ok'], 'Apple verbinden');
check($login($apple('m2', ''))['user']['id'] === $p['user']['id'], 'danach Anmelden mit Apple');
check(!api('social.php', ['op' => 'link'] + $apple('m2', ''), $f['token'])['ok'], 'Zugang gehört schon zu anderem Konto');

// Zurücksetzen wirft fremde Zugänge raus, eigene bleiben
check(api('social.php', ['op' => 'link'] + $google('evil', 'angreifer@gmail.com'), $p['token'])['ok'], 'Angreifer verbindet sich');
$reset('max@gmail.com');
check($login($google('evil', 'angreifer@gmail.com'))['ok'] === false, 'nach dem Zurücksetzen ist der Angreifer draußen');
check($login($google('m1', 'max@gmail.com'))['ok'] && $login($apple('m2', ''))['ok'], 'eigene Zugänge bleiben');
$reset('x1@privaterelay.appleid.com');
check(api('login.php', ['email' => 'x1@privaterelay.appleid.com', 'password' => 'Kerze-Museum-Banane'])['ok'], 'Apple-Konto kann ein Passwort bekommen');

// Löschen
$a = $login($apple('a1', ''));
check(!api('delete.php', ['social' => $google('m1', '')], $a['token'])['ok'], 'fremder Zugang löscht nicht');
check(!api('delete.php', ['social' => $apple('neu', '')], $a['token'])['ok'], 'unbekannter Zugang löscht nicht');
check(api('delete.php', ['social' => $apple('a1', '')], $a['token'])['ok'], 'Löschen mit Apple');
check((int) $db->query("SELECT COUNT(*) FROM app_identities WHERE sub='a1'")->fetchColumn() === 0, 'Zugang mit dem Konto gelöscht');
check($login($apple('a1', 'x1@privaterelay.appleid.com'))['code'] === 'consent', 'danach wieder unbekannt');

// Nachweis für Apple: gültige ES256-Unterschrift
$ec = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_pkey_export($ec, $p8);
check(apple_secret() === '', 'ohne Schlüssel kein Nachweis');
$db->prepare("INSERT INTO a_settings (k, v) VALUES ('apple_p8', ?), ('apple_kid', 'ABCDE12345')")->execute([$p8]);
for ($i = 0; $i < 200; $i++) { // oft genug, um kurze und lange r/s-Werte zu treffen
    [$h, $b, $s] = explode('.', apple_secret());
    $raw = social_b64($s);
    $int = fn(string $x) => der(0x02, ord((ltrim($x, "\0") ?: "\0")[0]) > 127 ? "\0" . ltrim($x, "\0") : (ltrim($x, "\0") ?: "\0"));
    if (strlen($raw) !== 64 || openssl_verify("$h.$b", der(0x30, $int(substr($raw, 0, 32)) . $int(substr($raw, 32))), openssl_pkey_get_details($ec)['key'], OPENSSL_ALGO_SHA256) !== 1) check(false, 'Apple-Nachweis');
}
check(json_decode(social_b64($h), true)['kid'] === 'ABCDE12345', 'Key-ID im Nachweis');
check(json_decode(social_b64(explode('.', apple_secret('de.vialnote.web'))[1]), true)['sub'] === 'de.vialnote.web', 'Nachweis für die Web-Kennung');
check(apple_tokens('') === [] && apple_tokens('r.alt.x') === ['de.vialnote.app' => 'r.alt.x'] && apple_tokens('{"de.vialnote.web":"w"}') === ['de.vialnote.web' => 'w'], 'Widerrufs-Schlüssel je Client');
$err = trim((string) preg_replace('/^.*(Accepted|Closing|\[\d+\]:|Development Server).*$/m', '', file_get_contents("$dir/err")));
check($err === '', "keine PHP-Warnungen: $err");
echo "ok ($n Prüfungen)\n";
