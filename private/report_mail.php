<?php
declare(strict_types=1);
// Monatsmail an App-Konten, die sie in der App eingeschaltet haben: „Dein Monatsbericht liegt bereit“ mit Link ins Web-Konto.
// In der Mail stehen keine Gesundheitsdaten, nur der Hinweis und der Abmeldelink. Läuft im Cron (ig_cron.php).
require_once __DIR__ . '/app_account.php';
require_once __DIR__ . '/mail_tpl.php';

/** Vom 1. bis 3. des Monats ab 8 Uhr, höchstens 20 Mails pro Lauf (Cron alle 5 Min.), jede Adresse einmal im Monat. */
function report_run(?DateTimeImmutable $now = null): string
{
    $now ??= new DateTimeImmutable('now', new DateTimeZone('Europe/Berlin'));
    if ((int) $now->format('j') > 3 || (int) $now->format('G') < 8) return 'Monatsmail: nichts fällig';
    $db = app_db();
    $month = $now->format('Y-m');
    $st = $db->prepare("SELECT id, email, report_token FROM app_users WHERE report_mail_at IS NOT NULL AND verified=1 AND report_token IS NOT NULL AND COALESCE(report_sent,'') <> ? LIMIT 20");
    $st->execute([$month]);
    $rows = $st->fetchAll();
    $site = rtrim((string) cfg('site_url'), '/');
    $n = 0;
    foreach ($rows as $u) {
        // Erst merken, dann senden: bricht der Lauf ab oder laufen zwei zugleich, bekommt niemand die Mail doppelt.
        // shortcut: schlägt mail() fehl, fällt der Hinweis diesen Monat aus; ein Protokoll lohnt erst, wenn das vorkommt.
        $mark = $db->prepare("UPDATE app_users SET report_sent=? WHERE id=? AND COALESCE(report_sent,'') <> ?");
        $mark->execute([$month, $u['id'], $month]);
        if (!$mark->rowCount()) continue;
        $off = "$site/api/app/report_off.php?t=" . $u['report_token'];
        $link = "$site/konto/";
        $note = "Du bekommst diese Mail einmal im Monat, weil du sie in der Vialnote-App eingeschaltet hast. Abmelden: $off";
        if (send_mail($u['email'], 'Dein Monatsbericht liegt bereit',
            mail_html('Dein Monatsbericht liegt bereit', 'Im Web-Konto siehst du deinen Verlauf der letzten Wochen in Ruhe am großen Bildschirm und kannst ihn als Bericht drucken.', 'Zum Web-Konto', $link, $note),
            "Dein Monatsbericht liegt bereit.\n\nIm Web-Konto siehst du deinen Verlauf der letzten Wochen: $link\n\n$note\n")) $n++;
    }
    return "Monatsmail: $n gesendet";
}
