<?php
declare(strict_types=1);

/** Vialnote-Mail mit einem Knopf. Tabellen und Inline-Styles, weil Outlook und Gmail kein modernes CSS können.
 *  Heller Körper mit dunklem Bildkopf: Ganz dunkle Mails färbt Gmail im Dunkelmodus um. */
function mail_html(string $title, string $lead, string $button, string $link, string $note): string
{
    [$title, $lead, $button, $link, $note] = array_map(fn($s) => htmlspecialchars($s, ENT_QUOTES), [$title, $lead, $button, $link, $note]);
    $site = htmlspecialchars(rtrim((string) cfg('site_url'), '/'), ENT_QUOTES);
    $font = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif";
    return <<<HTML
<!doctype html>
<html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>$title</title></head>
<body style="margin:0;padding:0;background:#E9EDF6">
<div style="display:none;max-height:0;overflow:hidden">$lead</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#E9EDF6"><tr><td align="center" style="padding:28px 14px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#FFFFFF" style="max-width:560px;border-radius:24px;overflow:hidden">
<tr><td bgcolor="#05060F" align="center" style="border-radius:24px 24px 0 0;color:#F2F3FA;$font;font-size:24px;font-weight:700"><img src="$site/img/mail-kopf.jpg?v=1" width="560" alt="vialnote" style="display:block;width:100%;height:auto;border:0;border-radius:24px 24px 0 0"></td></tr>
<tr><td align="center" style="padding:34px 28px 8px;$font;font-size:25px;line-height:1.25;font-weight:700;color:#0B0F22">$title</td></tr>
<tr><td align="center" style="padding:6px 32px 26px;$font;font-size:16px;line-height:1.6;color:#4A5170">$lead</td></tr>
<tr><td align="center" style="padding:0 24px 30px"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td bgcolor="#2F66F0" align="center" style="border-radius:999px;background:#2F66F0"><a href="$link" style="display:inline-block;padding:16px 34px;$font;font-size:17px;font-weight:700;color:#FFFFFF;text-decoration:none;border-radius:999px">$button</a></td></tr></table></td></tr>
<tr><td style="padding:0 32px"><div style="border-top:1px solid #E3E7F2;font-size:0;line-height:0">&nbsp;</div></td></tr>
<tr><td align="center" style="padding:20px 32px 30px;$font;font-size:13px;line-height:1.6;color:#636A88">$note<br><br>Der Knopf geht nicht? Öffne diesen Link:<br><a href="$link" style="color:#2F66F0;word-break:break-all">$link</a></td></tr>
</table>
<div style="padding:20px 12px 0;$font;font-size:12px;line-height:1.6;color:#636A88">Vialnote · LuminexSolutions GbR · Kleiststr. 31a, 53757 Sankt Augustin<br><a href="$site/impressum.html" style="color:#636A88">Impressum</a> · <a href="$site/datenschutz.html" style="color:#636A88">Datenschutz</a></div>
</td></tr></table>
</body></html>
HTML;
}
