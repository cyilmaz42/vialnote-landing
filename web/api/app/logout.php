<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
auth_user();
app_db()->prepare('DELETE FROM app_sessions WHERE token_hash=?')->execute([hash('sha256', bearer())]);
respond(['ok' => true]);
