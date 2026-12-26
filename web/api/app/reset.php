<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
require __DIR__ . '/../../../private/mail_design.php';
// {email}: Mail mit Link zu /passwort.html. {token, password}: neues Passwort setzen, alle Sitzungen beenden.
$b = read_json();
$db = app_db();
if (isset($b['token'])) {
    limit_attempts('reset_set', 20);
    $st = $db->prepare("SELECT id, email FROM app_users WHERE reset_hash=? AND reset_until > datetime('now')");
    $st->execute([hash('sha256', (string) $b['token'])]);
    $u = $st->fetch();
    if (!$u) respond(['ok' => false, 'error' => 'Der Link ist abgelaufen. Bitte fordere einen neuen an.'], 400);
    $id = $u['id'];
    check_password((string) ($b['password'] ?? ''), $u['email']);
    $db->prepare('UPDATE app_users SET pw_hash=?, reset_hash=NULL, reset_until=NULL, verified=1 WHERE id=?')->execute([password_hash((string) $b['password'], PASSWORD_DEFAULT), $id]);
    $db->prepare('DELETE FROM app_sessions WHERE user_id=?')->execute([$id]);
    // Zurücksetzen sperrt jeden anderen aus, auch wer sich einen Passkey zu diesem Konto angelegt hat
    $db->prepare('DELETE FROM app_passkeys WHERE user_id=?')->execute([$id]);
    // Apple-/Google-Zugänge mit derselben Adresse gehören dem Postfach-Besitzer und bleiben, andere fliegen raus
    $db->prepare('DELETE FROM app_identities WHERE user_id=? AND email<>?')->execute([$id, $u['email']]);
    respond(['ok' => true]);
}
limit_attempts('reset_mail', 5);
$email = clean_email((string) ($b['email'] ?? ''));
$st = $db->prepare('SELECT id FROM app_users WHERE email=?');
$st->execute([$email]);
if ($id = $st->fetchColumn()) {
    $t = new_token();
    $db->prepare("UPDATE app_users SET reset_hash=?, reset_until=datetime('now','+1 hour') WHERE id=?")->execute([hash('sha256', $t), $id]);
    $link = rtrim((string) cfg('site_url'), '/') . '/passwort.html?t=' . rawurlencode($t);
    $note = 'Du hast kein neues Passwort angefordert? Dann ignoriere diese E-Mail einfach. Dein altes Passwort gilt weiter.';
    site_mail($email, 'Neues Passwort für Vialnote',
        vn_mail_html('Neues Passwort festlegen', 'Du möchtest dein Passwort für Vialnote ändern. Tippe auf den Knopf und leg ein neues fest. Der Link gilt 1 Stunde.', 'Neues Passwort festlegen', $link, $note),
        "Hier kannst du ein neues Passwort für Vialnote festlegen (1 Stunde gültig):\n$link\n\n$note\n\nVialnote");
}
respond(['ok' => true]); // gleiche Antwort, ob es die Adresse gibt oder nicht
