<?php
// Webhook des Tester-Bots: Telegram schickt hierher, was Tester dem Bot schreiben.
require __DIR__ . '/../../private/lib.php';
require __DIR__ . '/../../private/admin_ig.php';
require __DIR__ . '/../../private/admin_tg.php';
require __DIR__ . '/../../private/tg_bot.php';

$secret = ig_get('tg_secret');
if ($secret === '' || ig_get('tg_chat') === '' || !hash_equals($secret, (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) respond(['ok' => false], 403);
tg_handle(require_post());
respond(['ok' => true]);
