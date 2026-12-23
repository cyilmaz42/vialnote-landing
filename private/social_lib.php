<?php
declare(strict_types=1);
// Mit Apple / Google anmelden: prüft die signierten Ausweise (ID-Token) ohne Fremdbibliothek.
const SOCIAL = [
    // de.vialnote.web ist die Services ID für die Anmeldung im Browser (/konto/).
    'apple' => ['iss' => ['https://appleid.apple.com'], 'aud' => ['de.vialnote.app', 'de.vialnote.web'], 'keys' => 'https://appleid.apple.com/auth/keys'],
    // aud: Client-IDs aus der Google Cloud (Web und iOS), dieselben Werte wie in src/social.ts der App.
    'google' => ['iss' => ['https://accounts.google.com', 'accounts.google.com'], 'aud' => ['515684019714-elkoo5lhmtgfvragdteioclau1ad87q3.apps.googleusercontent.com', '515684019714-cgqri7stqck6o2j1rhhm4f4a0dtu0jok.apps.googleusercontent.com'], 'keys' => 'https://www.googleapis.com/oauth2/v3/certs'],
];

function social_fail(): never { respond(['ok' => false, 'error' => 'Die Anmeldung konnte nicht geprüft werden. Bitte noch einmal versuchen.'], 400); }

function social_b64(string $s): string { return (string) base64_decode(strtr($s, '-_', '+/')); }

/** POST (oder GET ohne $form) an Apple/Google. [Status, JSON]; Status 0 = keine Verbindung. */
function social_http(string $url, ?array $form = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10] + ($form === null ? [] : [CURLOPT_POSTFIELDS => http_build_query($form)]));
    $raw = curl_exec($ch);
    return [$raw === false ? 0 : curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode((string) $raw, true) ?: []];
}

function der(int $tag, string $s): string
{
    $n = strlen($s);
    return chr($tag) . ($n < 128 ? chr($n) : ($n < 256 ? "\x81" . chr($n) : "\x82" . pack('n', $n))) . $s;
}

/** Öffentlicher RSA-Schlüssel des Anbieters; Kopie neben der Datenbank, neu geholt nach einem Tag oder bei unbekannter Nummer. */
function social_key(string $provider, string $kid): string
{
    $file = dirname((string) cfg('db_path')) . "/jwks-$provider.json";
    $find = function () use ($file, $kid): ?array {
        foreach (json_decode((string) @file_get_contents($file), true)['keys'] ?? [] as $k)
            if (($k['kid'] ?? '') === $kid && ($k['kty'] ?? '') === 'RSA') return $k;
        return null;
    };
    $age = is_file($file) ? time() - filemtime($file) : PHP_INT_MAX;
    $k = $find();
    if ($age > 86400 || (!$k && $age > 60)) { // 60 s: erfundene Nummern dürfen nicht jedes Mal eine Abfrage auslösen
        [$status, $j] = social_http(SOCIAL[$provider]['keys']);
        if ($status === 200 && !empty($j['keys'])) { file_put_contents($file, json_encode($j), LOCK_EX); $k = $find(); }
        elseif (!$k) respond(['ok' => false, 'error' => 'Die Anmeldung ist gerade nicht erreichbar. Bitte versuch es gleich noch einmal.'], 503);
    }
    if (!$k) social_fail();
    $int = fn(string $b) => der(0x02, (ord($n = ltrim(social_b64($b), "\0")) > 127 ? "\0" : '') . $n);
    $rsa = der(0x30, $int($k['n']) . $int($k['e']));
    $spki = der(0x30, hex2bin('300d06092a864886f70d0101010500') . der(0x03, "\0" . $rsa));
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
}

/** Prüft {provider, token} und gibt ['provider', 'sub', 'aud', 'email', 'sure'] zurück. sure = der Anbieter verwaltet dieses Postfach selbst. */
function social_check(array $b): array
{
    $p = is_string($b['provider'] ?? null) ? $b['provider'] : '';
    $parts = explode('.', is_string($b['token'] ?? null) ? $b['token'] : '');
    if (!isset(SOCIAL[$p]) || count($parts) !== 3) social_fail();
    $head = json_decode(social_b64($parts[0]), true);
    $t = json_decode(social_b64($parts[1]), true);
    if (!is_array($t) || ($head['alg'] ?? '') !== 'RS256' || !is_string($head['kid'] ?? null)) social_fail();
    if (openssl_verify("$parts[0].$parts[1]", social_b64($parts[2]), social_key($p, $head['kid']), OPENSSL_ALGO_SHA256) !== 1) social_fail();
    if (!in_array($t['iss'] ?? '', SOCIAL[$p]['iss'], true) || !in_array($t['aud'] ?? '', [...SOCIAL[$p]['aud'], ...(array) cfg("{$p}_aud")], true)) social_fail();
    if (!is_string($t['email'] ?? '') || !is_string($t['nonce'] ?? '')) social_fail();
    if ((int) ($t['exp'] ?? 0) < time() || !is_string($t['sub'] ?? null) || $t['sub'] === '') social_fail();
    if ($p === 'apple') { // Apple gibt unsere Einmal-Aufgabe zurück; Googles freie Bibliothek kann das nicht, dort begrenzt nur exp (1 Stunde)
        $st = app_db()->prepare("DELETE FROM app_challenges WHERE challenge=? AND user_id=0 AND created_at > datetime('now','-5 minutes')");
        $st->execute([(string) ($t['nonce'] ?? '')]);
        if ($st->rowCount() !== 1) social_fail();
    }
    $email = in_array($t['email_verified'] ?? false, [true, 'true'], true) ? mb_strtolower(trim((string) ($t['email'] ?? ''))) : '';
    $domain = substr((string) strrchr($email, '@'), 1);
    $sure = $p === 'apple' ? in_array($domain, ['icloud.com', 'me.com', 'mac.com', 'privaterelay.appleid.com'], true)
        : in_array($domain, ['gmail.com', 'googlemail.com'], true) || ($domain !== '' && ($t['hd'] ?? '') === $domain);
    return ['provider' => $p, 'sub' => $t['sub'], 'aud' => $t['aud'], 'email' => $email, 'sure' => $sure];
}

/** Konto-Nummer zu diesem Apple-/Google-Zugang oder 0. */
function social_owner(array $s): int
{
    $st = app_db()->prepare('SELECT user_id FROM app_identities WHERE provider=? AND sub=?');
    $st->execute([$s['provider'], $s['sub']]);
    return (int) $st->fetchColumn();
}

function social_link(array $s, int $userId): void
{
    app_db()->prepare('INSERT OR IGNORE INTO app_identities (provider, sub, user_id, email) VALUES (?, ?, ?, ?)')->execute([$s['provider'], $s['sub'], $userId, $s['email']]);
    if (social_owner($s) !== $userId) respond(['ok' => false, 'error' => 'Dieser Zugang gehört schon zu einem anderen Vialnote-Konto.'], 409);
}

/** Kurzlebiger Nachweis für Apples Server, unterschrieben mit dem .p8-Schlüssel aus dem Dashboard. '' = nicht hinterlegt oder unbrauchbar. */
function apple_secret(string $client = 'de.vialnote.app'): string
{
    $key = @openssl_pkey_get_private(server_secret('apple_p8'));
    if (!$key || (openssl_pkey_get_details($key)['ec']['curve_name'] ?? '') !== 'prime256v1') return '';
    $b = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $msg = $b(json_encode(['alg' => 'ES256', 'kid' => server_secret('apple_kid')])) . '.'
        . $b(json_encode(['iss' => '33P9A49Y9P', 'iat' => time(), 'exp' => time() + 300, 'aud' => 'https://appleid.apple.com', 'sub' => $client], JSON_UNESCAPED_SLASHES));
    if (!openssl_sign($msg, $d, $key, OPENSSL_ALGO_SHA256)) return '';
    $n = ord($d[3]); // DER (r, s) -> je 32 Bytes hintereinander
    $raw = '';
    foreach ([substr($d, 4, $n), substr($d, 6 + $n)] as $i) $raw .= str_pad(ltrim($i, "\0"), 32, "\0", STR_PAD_LEFT);
    return "$msg." . $b($raw);
}

/** Gespeicherte Widerrufs-Schlüssel je Client (App und Web haben eigene); ältere Einträge sind der nackte Schlüssel der App. */
function apple_tokens(string $refresh): array
{
    return $refresh === '' ? [] : (json_decode($refresh, true) ?: ['de.vialnote.app' => $refresh]);
}

/** Tauscht Apples Einmalcode gegen einen Widerrufs-Schlüssel. Apple verlangt, dass wir beim Löschen des Kontos damit den Zugang widerrufen. */
function apple_keep_code(array $s, mixed $code): void
{
    if (!is_string($code) || $code === '' || ($secret = apple_secret($s['aud'])) === '') return;
    [$status, $j] = social_http('https://appleid.apple.com/auth/token', ['client_id' => $s['aud'], 'client_secret' => $secret, 'code' => $code, 'grant_type' => 'authorization_code']
        + ($s['aud'] === 'de.vialnote.web' ? ['redirect_uri' => 'https://www.vialnote.de/api/app/apple.php'] : []));
    if ($status === 200 && is_string($j['refresh_token'] ?? null)) {
        $st = app_db()->prepare("SELECT refresh FROM app_identities WHERE provider='apple' AND sub=?");
        $st->execute([$s['sub']]);
        app_db()->prepare("UPDATE app_identities SET refresh=? WHERE provider='apple' AND sub=?")->execute([json_encode([$s['aud'] => $j['refresh_token']] + apple_tokens((string) $st->fetchColumn())), $s['sub']]);
    }
    else error_log("Apple-Code nicht eingelöst: $status " . ($j['error'] ?? ''));
}

/** Vor dem Löschen eines Kontos: Apple-Zugang widerrufen. Klappt es nicht, wird trotzdem gelöscht. */
function apple_revoke(int $userId): void
{
    $st = app_db()->prepare("SELECT refresh FROM app_identities WHERE provider='apple' AND user_id=? AND refresh IS NOT NULL");
    $st->execute([$userId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $refresh) foreach (apple_tokens($refresh) as $client => $r) {
        if (($secret = apple_secret($client)) === '') return;
        [$status] = social_http('https://appleid.apple.com/auth/revoke', ['client_id' => $client, 'client_secret' => $secret, 'token' => $r, 'token_type_hint' => 'refresh_token']);
        if ($status !== 200) error_log("Apple-Widerruf: $status");
    }
}
