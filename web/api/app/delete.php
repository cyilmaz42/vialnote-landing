<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
require __DIR__ . '/../../../private/passkey_lib.php';
// Konto samt allen Daten, Sitzungen und KI-Gedächtnis löschen (Passwort oder Passkey zur Sicherheit).
$u = auth_user();
$b = read_json();
limit_attempts('delete', 10);
if (is_array($b['passkey'] ?? null)) {
    if (passkey_user($b['passkey']) !== (int) $u['id']) respond(['ok' => false, 'error' => 'Dieser Passkey gehört zu einem anderen Konto.'], 400);
} elseif (!password_verify((string) ($b['password'] ?? ''), $u['pw_hash'])) respond(['ok' => false, 'error' => 'Das Passwort stimmt nicht.'], 401);
app_db()->prepare('DELETE FROM app_users WHERE id=?')->execute([$u['id']]); // Rest per ON DELETE CASCADE
$dir = photo_dir((int) $u['id']);
foreach (glob($dir . '/*') ?: [] as $f) @unlink($f);
@rmdir($dir);
respond(['ok' => true]);
