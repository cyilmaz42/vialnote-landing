<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
require __DIR__ . '/../../../private/mail_design.php';
// Neues Konto. Antwort enthält sofort ein Token; die Bestätigungsmail ist nur für Passwort-Reset/Sicherheit nötig.
$b = read_json();
limit_attempts('register', 10);
$email = clean_email((string) ($b['email'] ?? ''));
$pw = (string) ($b['password'] ?? '');
check_password($pw, $email);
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
$note = 'Du hast kein Konto angelegt? Dann ignoriere diese E-Mail einfach.';
site_mail($email, 'Bitte bestätige dein Vialnote-Konto',
    vn_mail_html('Bestätige deine Adresse', 'Schön, dass du dabei bist! Bestätige kurz, dass diese Adresse zu deinem Vialnote-Konto gehört. Danach geht es direkt in der App weiter.', 'E-Mail-Adresse bestätigen', $link, $note),
    "Schön, dass du dabei bist!\n\nBestätige kurz, dass diese Adresse zu deinem Vialnote-Konto gehört:\n$link\n\n$note\n\nVialnote");
respond(['ok' => true, 'token' => new_session($id), 'user' => ['id' => $id, 'email' => $email, 'verified' => false]]);
