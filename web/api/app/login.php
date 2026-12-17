<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
$b = read_json();
limit_attempts('login', 20);
$email = clean_email((string) ($b['email'] ?? ''));
$st = app_db()->prepare('SELECT * FROM app_users WHERE email=?');
$st->execute([$email]);
$u = $st->fetch();
if (!$u || !password_verify((string) ($b['password'] ?? ''), $u['pw_hash'])) respond(['ok' => false, 'error' => 'E-Mail oder Passwort stimmt nicht.'], 401);
if (password_needs_rehash($u['pw_hash'], PASSWORD_DEFAULT)) app_db()->prepare('UPDATE app_users SET pw_hash=? WHERE id=?')->execute([password_hash((string) $b['password'], PASSWORD_DEFAULT), $u['id']]);
respond(['ok' => true, 'token' => new_session((int) $u['id']), 'user' => ['id' => (int) $u['id'], 'email' => $u['email'], 'verified' => (bool) $u['verified']]]);
