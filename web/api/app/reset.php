<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
// {email}: Mail mit Link zu /passwort.html. {token, password}: neues Passwort setzen, alle Sitzungen beenden.
$b = read_json();
$db = app_db();
if (isset($b['token'])) {
    limit_attempts('reset_set', 20);
    check_password((string) ($b['password'] ?? ''));
    $st = $db->prepare("SELECT id FROM app_users WHERE reset_hash=? AND reset_until > datetime('now')");
    $st->execute([hash('sha256', (string) $b['token'])]);
    $id = $st->fetchColumn();
    if (!$id) respond(['ok' => false, 'error' => 'Der Link ist abgelaufen. Bitte fordere einen neuen an.'], 400);
    $db->prepare('UPDATE app_users SET pw_hash=?, reset_hash=NULL, reset_until=NULL, verified=1 WHERE id=?')->execute([password_hash((string) $b['password'], PASSWORD_DEFAULT), $id]);
    $db->prepare('DELETE FROM app_sessions WHERE user_id=?')->execute([$id]);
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
    send_mail($email, 'Neues Passwort für Vialnote', '<p>Hier kannst du ein neues Passwort setzen (1 Stunde gültig):</p><p><a href="' . htmlspecialchars($link) . '">Neues Passwort</a></p><p>Wenn du das nicht angefordert hast, ignoriere diese Mail.</p>',
        "Hier kannst du ein neues Passwort setzen (1 Stunde gültig):\n$link\n\nWenn du das nicht angefordert hast, ignoriere diese Mail.");
}
respond(['ok' => true]); // gleiche Antwort, ob es die Adresse gibt oder nicht
