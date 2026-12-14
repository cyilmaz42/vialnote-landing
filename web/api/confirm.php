<?php
require __DIR__ . '/../../private/lib.php';

$t = (string) (require_post()['t'] ?? '');
if ($t === '' || strlen($t) > 64) respond(['ok' => false], 400);
$db = db();
$st = $db->prepare('SELECT email, status, unsub_token FROM subscribers WHERE confirm_token = ?');
$st->execute([$t]);
$row = $st->fetch();
if (!$row) respond(['ok' => false], 404);
if ($row['status'] !== 'confirmed') {
    $db->prepare("UPDATE subscribers SET status='confirmed', confirmed_at=datetime('now') WHERE confirm_token=?")->execute([$t]);
    $site = cfg('site_url');
    $unsub = "$site/abmelden.html?t={$row['unsub_token']}";
    send_mail(
        $row['email'],
        'Du bist auf der Vialnote-Liste',
        "<div style=\"font-family:Arial,sans-serif;font-size:16px;line-height:1.5;color:#111\"><p>Danke, du bist dabei. Wir melden uns, sobald der Früh-Zugang startet.</p><p>Was soll Vialnote unbedingt können? Stimm ab: <a href=\"$site/#mitbestimmen\">$site/#mitbestimmen</a></p><p style=\"font-size:13px;color:#555\">Keine Mails mehr? <a href=\"$unsub\">Hier abmelden</a>.</p></div>",
        "Danke, du bist dabei. Wir melden uns, sobald der Früh-Zugang startet.\n\nStimm ab, was Vialnote können soll: $site/#mitbestimmen\n\nAbmelden: $unsub"
    );
}
respond(['ok' => true]);
