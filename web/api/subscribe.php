<?php
require __DIR__ . '/../../private/lib.php';

$body = require_post();
if (!empty($body['website'])) respond(['ok' => true]); // honeypot

$email = strtolower(trim((string) ($body['email'] ?? '')));
if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) respond(['ok' => false, 'error' => 'email'], 400);
if (($body['consent'] ?? null) !== true) respond(['ok' => false, 'error' => 'consent'], 400);
$source = in_array($body['source'] ?? null, ['hero', 'footer'], true) ? $body['source'] : null;

$hash = ip_hash();
if (too_many('subscribers', $hash, 5)) respond(['ok' => false, 'error' => 'rate'], 429);

$db = db();
// Unconfirmed sign-ups are kept at most 7 days.
$db->exec("DELETE FROM subscribers WHERE status='pending' AND created_at < datetime('now','-7 days')");

$st = $db->prepare('SELECT status FROM subscribers WHERE email = ?');
$st->execute([$email]);
$existing = $st->fetchColumn();
if ($existing === 'confirmed') respond(['ok' => true]); // don't reveal who is on the list

$confirm = new_token();
$unsub = new_token();
if ($existing) {
    $db->prepare("UPDATE subscribers SET confirm_token=?, unsub_token=?, consent_text=?, source=?, ip_hash=?, created_at=datetime('now') WHERE email=?")
        ->execute([$confirm, $unsub, CONSENT_TEXT, $source, $hash, $email]);
} else {
    $db->prepare('INSERT INTO subscribers (email, confirm_token, unsub_token, consent_text, source, ip_hash) VALUES (?,?,?,?,?,?)')
        ->execute([$email, $confirm, $unsub, CONSENT_TEXT, $source, $hash]);
}

$link = cfg('site_url') . '/bestaetigen.html?t=' . $confirm;
$text = "Hallo,\n\nbitte bestätige deine Anmeldung für den Früh-Zugang zu Vialnote:\n$link\n\n"
    . "Wenn du dich nicht eingetragen hast, ignoriere diese Mail einfach. Ohne Bestätigung löschen wir deine Adresse nach 7 Tagen.\n\nVialnote";
$html = '<div style="font-family:Arial,sans-serif;font-size:16px;line-height:1.5;color:#111">'
    . '<p>Hallo,</p><p>bitte bestätige deine Anmeldung für den Früh-Zugang zu Vialnote:</p>'
    . '<p><a href="' . $link . '" style="display:inline-block;padding:12px 22px;border-radius:999px;background:#4C82FF;color:#fff;text-decoration:none;font-weight:bold">Anmeldung bestätigen</a></p>'
    . '<p style="font-size:13px;color:#555">Wenn du dich nicht eingetragen hast, ignoriere diese Mail einfach. Ohne Bestätigung löschen wir deine Adresse nach 7 Tagen.</p>'
    . '<p>Vialnote</p></div>';
if (!send_mail($email, 'Bitte bestätige deine Anmeldung bei Vialnote', $html, $text)) respond(['ok' => false, 'error' => 'mail'], 502);
respond(['ok' => true]);
