<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
// Neues Konto. Antwort enthält sofort ein Token; die Bestätigungsmail ist nur für Passwort-Reset/Sicherheit nötig.
$b = read_json();
limit_attempts('register', 10);
$email = clean_email((string) ($b['email'] ?? ''));
$pw = (string) ($b['password'] ?? '');
check_password($pw);
// Gesundheitsdaten (Art. 9 DSGVO): ohne ausdrückliche Einwilligung kein Konto
if (($b['healthConsent'] ?? false) !== true) respond(['ok' => false, 'error' => 'Bitte bestätige die Einwilligung zur Speicherung deiner Gesundheitsdaten.'], 400);
$db = app_db();
$st = $db->prepare('SELECT id FROM app_users WHERE email=?');
$st->execute([$email]);
if ($st->fetchColumn()) respond(['ok' => false, 'error' => 'Für diese Adresse gibt es schon ein Konto. Bitte anmelden.'], 409);
$verify = new_token();
$db->prepare('INSERT INTO app_users (email, pw_hash, verify_token, health_consent_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)')->execute([$email, password_hash($pw, PASSWORD_DEFAULT), $verify]);
$id = (int) $db->lastInsertId();
$link = rtrim((string) cfg('site_url'), '/') . '/api/app/verify.php?t=' . rawurlencode($verify);
send_mail($email, 'Bitte bestätige dein Vialnote-Konto',
    '<p>Hallo,</p><p>bitte bestätige dein Vialnote-Konto mit einem Klick:</p><p><a href="' . htmlspecialchars($link) . '">Konto bestätigen</a></p><p>Wenn du kein Konto angelegt hast, ignoriere diese Mail einfach.</p>',
    "Hallo,\n\nbitte bestätige dein Vialnote-Konto:\n$link\n\nWenn du kein Konto angelegt hast, ignoriere diese Mail einfach.");
respond(['ok' => true, 'token' => new_session($id), 'user' => ['id' => $id, 'email' => $email, 'verified' => false]]);
