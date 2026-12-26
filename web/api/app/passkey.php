<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
require __DIR__ . '/../../../private/passkey_lib.php';
// {op}: options_create | create | remove (angemeldet), options_get | login (ohne Anmeldung). Konto löschen per Passkey: delete.php.
$b = read_json();
$cred = is_array($b['credential'] ?? null) ? $b['credential'] : [];
$db = app_db();
switch ($b['op'] ?? '') {
    case 'options_create':
        $u = auth_user();
        $st = $db->prepare('SELECT cred_id FROM app_passkeys WHERE user_id=?');
        $st->execute([$u['id']]);
        respond(['ok' => true, 'options' => [
            'rp' => ['id' => PASSKEY_RP, 'name' => 'Vialnote'],
            'user' => ['id' => b64u('u' . $u['id']), 'name' => $u['email'], 'displayName' => $u['email']],
            'challenge' => passkey_challenge((int) $u['id']),
            'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7]],
            'excludeCredentials' => array_map(fn($id) => ['type' => 'public-key', 'id' => $id], $st->fetchAll(PDO::FETCH_COLUMN)),
            'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
            'attestation' => 'none',
            'timeout' => 300000,
        ]]);
    case 'create':
        passkey_store($cred, (int) auth_user()['id']);
        respond(['ok' => true]);
    case 'remove':
        $db->prepare('DELETE FROM app_passkeys WHERE user_id=?')->execute([auth_user()['id']]);
        respond(['ok' => true]);
    case 'options_get':
        limit_attempts('passkey', 60);
        respond(['ok' => true, 'options' => ['rpId' => PASSKEY_RP, 'challenge' => passkey_challenge(), 'userVerification' => 'required', 'timeout' => 300000]]);
    case 'login':
        limit_attempts('login', 20);
        $id = passkey_user($cred);
        $st = $db->prepare('SELECT id, email, verified FROM app_users WHERE id=?');
        $st->execute([$id]);
        $u = $st->fetch();
        respond(['ok' => true, 'token' => new_session($id), 'user' => ['id' => $id, 'email' => $u['email'], 'verified' => (bool) $u['verified']]]);
}
respond(['ok' => false, 'error' => 'bad_request'], 400);
