<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
$u = auth_user();
if (!empty($_GET['refresh'])) $u['plan_checked_at'] = null; // nach einem Kauf sofort neu bei RevenueCat nachsehen
$plan = user_plan($u);
$pk = app_db()->prepare('SELECT COUNT(*) FROM app_passkeys WHERE user_id=?');
$pk->execute([$u['id']]);
$ids = app_db()->prepare('SELECT provider FROM app_identities WHERE user_id=?');
$ids->execute([$u['id']]);
respond(['ok' => true, 'user' => ['id' => (int) $u['id'], 'email' => $u['email'], 'verified' => (bool) $u['verified']],
    'passkeys' => (int) $pk->fetchColumn(), 'password' => $u['pw_hash'] !== '', 'social' => array_values(array_unique($ids->fetchAll(PDO::FETCH_COLUMN))), 'plan' => $plan, 'planInfo' => plan_info($u, $plan), 'ai' => ['consent' => (bool) $u['ai_consent_at'], 'eu' => ai_provider() === 'bedrock', 'used' => ai_used((int) $u['id']), 'limit' => ai_limit($plan)], 'food' => array_diff_key(food_status($u), ['month' => 1]), 'report' => !empty($u['report_mail_at'])]);
