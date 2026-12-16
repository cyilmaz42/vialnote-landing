<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
// {ai: true} Einwilligung für den KI-Coach. {ai: false} widerruft sie und löscht das Gedächtnis.
$u = auth_user();
$b = read_json();
$db = app_db();
if (!empty($b['ai'])) $db->prepare("UPDATE app_users SET ai_consent_at=datetime('now') WHERE id=?")->execute([$u['id']]);
else {
    $db->prepare('UPDATE app_users SET ai_consent_at=NULL WHERE id=?')->execute([$u['id']]);
    $db->prepare('DELETE FROM app_memory WHERE user_id=?')->execute([$u['id']]);
}
respond(['ok' => true, 'consent' => !empty($b['ai'])]);
