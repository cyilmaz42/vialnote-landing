<?php
declare(strict_types=1);
require __DIR__ . '/../../../private/app_lib.php';
$u = auth_user();
if (!empty($_GET['refresh'])) $u['plan_checked_at'] = null; // nach einem Kauf sofort neu bei RevenueCat nachsehen
$plan = user_plan($u);
respond(['ok' => true, 'user' => ['id' => (int) $u['id'], 'email' => $u['email'], 'verified' => (bool) $u['verified']],
    'plan' => $plan, 'ai' => ['consent' => (bool) $u['ai_consent_at'], 'eu' => ai_provider() === 'bedrock', 'used' => ai_used((int) $u['id']), 'limit' => ai_limit($plan)], 'food' => array_diff_key(food_status($u), ['month' => 1])]);
