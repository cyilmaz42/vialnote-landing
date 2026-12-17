<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
// Konto samt allen Daten, Sitzungen und KI-Gedächtnis löschen (Passwort zur Sicherheit).
$u = auth_user();
$b = read_json();
if (!password_verify((string) ($b['password'] ?? ''), $u['pw_hash'])) respond(['ok' => false, 'error' => 'Das Passwort stimmt nicht.'], 401);
app_db()->prepare('DELETE FROM app_users WHERE id=?')->execute([$u['id']]); // Rest per ON DELETE CASCADE
$dir = photo_dir((int) $u['id']);
foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
@rmdir($dir);
respond(['ok' => true]);
