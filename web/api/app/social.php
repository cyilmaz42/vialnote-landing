<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
require __DIR__ . '/../../../private/passkey_lib.php';
require_once __DIR__ . '/../../../private/social_lib.php';
// {op}: nonce (Einmal-Aufgabe für Apple) | login {provider, token, code?, healthConsent?} | link (angemeldet: Zugang mit dem Konto verbinden)
$b = read_json();
$db = app_db();
switch ($b['op'] ?? '') {
    case 'nonce':
        limit_attempts('passkey', 60);
        respond(['ok' => true, 'nonce' => passkey_challenge()]);
    case 'link':
        $u = auth_user();
        limit_attempts('login', 20);
        $s = social_check($b);
        social_link($s, (int) $u['id']);
        if ($s['provider'] === 'apple') apple_keep_code($s['sub'], $b['code'] ?? null);
        respond(['ok' => true]);
    case 'login':
        limit_attempts('login', 20);
        $s = social_check($b);
        $id = social_owner($s);
        $new = false;
        if (!$id) {
            if (!filter_var($s['email'], FILTER_VALIDATE_EMAIL)) respond(['ok' => false, 'error' => 'Wir haben keine bestätigte E-Mail-Adresse bekommen. Bitte melde dich mit E-Mail und Passwort an.'], 400);
            $st = $db->prepare('SELECT id, verified FROM app_users WHERE email=?');
            $st->execute([$s['email']]);
            if ($u = $st->fetch()) {
                // Nur zusammenlegen, wenn beide Seiten sicher derselben Person gehören: Adresse hier bestätigt und Postfach beim Anbieter selbst
                if (!$u['verified'] || !$s['sure']) respond(['ok' => false, 'code' => 'exists', 'error' => 'Für diese Adresse gibt es schon ein Konto. Melde dich bitte mit deinem Passwort an, danach kannst du den Zugang unter „Konto“ verbinden. Passwort vergessen? Lass dir einen Link schicken.'], 409);
                $id = (int) $u['id'];
            } else {
                // Gesundheitsdaten (Art. 9 DSGVO): ohne ausdrückliche Einwilligung kein Konto
                if (($b['healthConsent'] ?? false) !== true) respond(['ok' => false, 'code' => 'consent', 'error' => 'Du hast noch kein Konto. Bestätige kurz die Einwilligung und tippe dann noch einmal.'], 409);
                $db->beginTransaction();
                $db->prepare("INSERT INTO app_users (email, pw_hash, verified, health_consent_at) VALUES (?, '', 1, CURRENT_TIMESTAMP)")->execute([$s['email']]); // '' = kein Passwort, kein Passwort passt darauf
                $id = (int) $db->lastInsertId();
                $new = true;
            }
            social_link($s, $id);
            if ($new) $db->commit();
        }
        if ($s['provider'] === 'apple') apple_keep_code($s['sub'], $b['code'] ?? null);
        $st = $db->prepare('SELECT email, verified FROM app_users WHERE id=?');
        $st->execute([$id]);
        $u = $st->fetch();
        respond(['ok' => true, 'token' => new_session($id), 'user' => ['id' => $id, 'email' => $u['email'], 'verified' => (bool) $u['verified']]]);
}
respond(['ok' => false, 'error' => 'bad_request'], 400);
