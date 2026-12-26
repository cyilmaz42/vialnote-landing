<?php
declare(strict_types=1);
// Alter Name der Vorlage, bleibt für Aufrufer wie den Monatsbericht. Neue Aufrufer nehmen mail_design.php (vn_mail_html, site_mail).
require_once __DIR__ . '/mail_design.php';

function mail_html(string $title, string $lead, string $button, string $link, string $note): string
{
    return vn_mail_html($title, $lead, $button, $link, $note);
}
