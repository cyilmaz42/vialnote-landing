<?php
require __DIR__ . '/../../private/lib.php';

const TOOLS = ['notizen', 'tabelle', 'andere_app', 'papier', 'nichts', 'sonstiges'];

$body = require_post();
if (!empty($body['website'])) respond(['ok' => true]); // honeypot

$votes = is_array($body['votes'] ?? null) ? $body['votes'] : [];
$votes = array_values(array_unique(array_filter($votes, fn($v) => is_string($v) && preg_match('/^[a-z_]{2,30}$/', $v))));
if (count($votes) > 3) respond(['ok' => false, 'error' => 'max3'], 400);
$wish = is_string($body['wish'] ?? null) ? mb_substr(trim($body['wish']), 0, 1000) : '';
$tool = in_array($body['current_tool'] ?? null, TOOLS, true) ? $body['current_tool'] : null;
if (!$votes && $wish === '') respond(['ok' => false, 'error' => 'empty'], 400);

$hash = ip_hash();
if (too_many('feedback', $hash, 5)) respond(['ok' => false, 'error' => 'rate'], 429);

db()->prepare('INSERT INTO feedback (votes, wish, current_tool, ip_hash) VALUES (?,?,?,?)')
    ->execute([json_encode($votes), $wish !== '' ? $wish : null, $tool, $hash]);
respond(['ok' => true]);
