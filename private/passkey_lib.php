<?php
declare(strict_types=1);
// Passkeys (WebAuthn) ohne Fremdbibliothek: nur ES256, ohne Herkunftsnachweis des Geräts (attestation "none").
// Die rpId ist die www-Adresse, weil vialnote.de dorthin weiterleitet und Apple/Google keine Weiterleitung folgen.
// Sie darf sich nie ändern: alle eingerichteten Passkeys hängen daran.
const PASSKEY_RP = 'www.vialnote.de';
// SHA-256 der App-Signaturschlüssel aus der Play Console (App-Signatur); dieselben Werte stehen in web/.well-known/assetlinks.json
const PASSKEY_ANDROID_CERTS = [
    '85:55:1C:C4:30:81:15:50:A3:10:7A:C8:5B:8A:95:43:8E:B5:21:18:FF:F5:A1:A5:91:F2:B2:C8:B0:E0:3C:44', // klassisch, in Verwendung
    '55:24:D2:E1:9E:AF:98:A7:17:1E:5A:7E:3E:CF:3B:06:A3:1B:0F:77:3D:BE:F1:6F:0B:F7:D6:01:59:0A:C5:35', // Post-Quanten, in Verwendung
    '00:86:E4:5C:30:87:C5:60:C5:57:AD:24:FD:23:F9:D7:07:EA:83:E1:AA:A9:18:27:7C:3F:71:14:BA:4C:68:80', // bisheriger, vom 19.12.2026
];

function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

function b64u_dec(mixed $s): string
{
    $r = is_string($s) ? base64_decode(strtr(rtrim($s, '='), '-_', '+/'), true) : false;
    if ($r === false || $r === '') passkey_fail();
    return $r;
}

function passkey_fail(): never { respond(['ok' => false, 'error' => 'Der Passkey konnte nicht geprüft werden. Bitte noch einmal versuchen.'], 400); }

/** Neue Aufgabe zum Unterschreiben, 5 Minuten und nur einmal gültig. */
function passkey_challenge(int $userId = 0): string
{
    $c = b64u(random_bytes(32));
    app_db()->exec("DELETE FROM app_challenges WHERE created_at < datetime('now','-5 minutes')");
    app_db()->prepare('INSERT INTO app_challenges (challenge, user_id) VALUES (?, ?)')->execute([$c, $userId]);
    return $c;
}

/** Prüft clientDataJSON (Art, Herkunft, offene Aufgabe) und gibt dessen Bytes zurück. */
function passkey_client(mixed $b64, string $type, int $userId): string
{
    $raw = b64u_dec($b64);
    $c = json_decode($raw, true);
    $origins = ['https://' . PASSKEY_RP, ...array_map(fn($h) => 'android:apk-key-hash:' . b64u(hex2bin(str_replace(':', '', $h))), PASSKEY_ANDROID_CERTS)];
    if (!is_array($c) || ($c['type'] ?? '') !== $type || !in_array($c['origin'] ?? '', $origins, true) || !empty($c['crossOrigin'])) passkey_fail();
    $st = app_db()->prepare("DELETE FROM app_challenges WHERE challenge=? AND user_id=? AND created_at >= datetime('now','-5 minutes')");
    $st->execute([(string) ($c['challenge'] ?? ''), $userId]);
    if ($st->rowCount() !== 1) passkey_fail();
    return $raw;
}

/** Richtige Seite, Person anwesend und per Face ID, Fingerabdruck oder Gerätecode geprüft. */
function passkey_auth_data(string $d): void
{
    if (strlen($d) < 37 || !hash_equals(hash('sha256', PASSKEY_RP, true), substr($d, 0, 32)) || (ord($d[32]) & 0x05) !== 0x05) passkey_fail();
}

/** Neuen Passkey eines angemeldeten Nutzers prüfen und speichern. */
function passkey_store(array $cred, int $userId): void
{
    $r = is_array($cred['response'] ?? null) ? $cred['response'] : [];
    passkey_client($r['clientDataJSON'] ?? null, 'webauthn.create', $userId);
    $i = 0;
    $d = cbor(b64u_dec($r['attestationObject'] ?? null), $i)['authData'] ?? '';
    passkey_auth_data($d);
    if (!(ord($d[32]) & 0x40) || strlen($d) < 55) passkey_fail(); // 0x40: Schlüssel liegt bei
    $len = unpack('n', $d, 53)[1];
    $id = substr($d, 55, $len);
    $i = 55 + $len;
    $k = cbor($d, $i);
    [$x, $y] = [$k[-2] ?? '', $k[-3] ?? ''];
    if (($k[1] ?? 0) !== 2 || ($k[3] ?? 0) !== -7 || ($k[-1] ?? 0) !== 1 || !is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) passkey_fail();
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    if (!openssl_pkey_get_public($pem)) passkey_fail();
    $st = app_db()->prepare('INSERT OR IGNORE INTO app_passkeys (cred_id, user_id, pem) VALUES (?, ?, ?)');
    $st->execute([b64u($id), $userId, $pem]);
    if ($st->rowCount() !== 1) passkey_fail();
}

/** Prüft eine Anmeldung per Passkey und gibt die Nutzer-ID zurück. */
function passkey_user(array $cred): int
{
    $r = is_array($cred['response'] ?? null) ? $cred['response'] : [];
    $client = passkey_client($r['clientDataJSON'] ?? null, 'webauthn.get', 0);
    $d = b64u_dec($r['authenticatorData'] ?? null);
    passkey_auth_data($d);
    $st = app_db()->prepare('SELECT user_id, pem FROM app_passkeys WHERE cred_id=?');
    $st->execute([b64u(b64u_dec($cred['id'] ?? null))]);
    $k = $st->fetch();
    if (!$k) respond(['ok' => false, 'error' => 'Dieser Passkey ist hier nicht (mehr) hinterlegt. Bitte mit Passwort anmelden.'], 400);
    if (openssl_verify($d . hash('sha256', $client, true), b64u_dec($r['signature'] ?? null), $k['pem'], OPENSSL_ALGO_SHA256) !== 1) passkey_fail();
    return (int) $k['user_id']; // Zähler (signCount) bewusst ungeprüft: synchronisierte Passkeys melden immer 0
}

/** Kleiner CBOR-Leser für das, was WebAuthn liefert; $i wandert mit. */
function cbor(string $s, int &$i, int $depth = 0): mixed
{
    if ($depth > 8 || $i >= strlen($s)) passkey_fail();
    $b = ord($s[$i++]);
    [$major, $n] = [$b >> 5, $b & 31];
    if ($n > 26) passkey_fail(); // 64-Bit-Zahlen und offene Längen kommen hier nicht vor
    if ($n > 23) {
        $w = 1 << ($n - 24);
        if ($i + $w > strlen($s)) passkey_fail();
        $n = (int) hexdec(bin2hex(substr($s, $i, $w)));
        $i += $w;
    }
    if ($major === 0) return $n;
    if ($major === 1) return -1 - $n;
    if ($major === 2 || $major === 3) {
        if ($n > strlen($s) - $i) passkey_fail();
        $i += $n;
        return substr($s, $i - $n, $n);
    }
    if ($major === 4 || $major === 5) {
        $out = [];
        for ($j = 0; $j < $n; $j++) {
            $k = $major === 5 ? cbor($s, $i, $depth + 1) : $j;
            if (!is_int($k) && !is_string($k)) passkey_fail();
            $out[$k] = cbor($s, $i, $depth + 1);
        }
        return $out;
    }
    if ($major === 7) return $n === 21; // true; alles andere braucht hier niemand
    passkey_fail();
}
