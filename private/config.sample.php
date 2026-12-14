<?php
// Kopie als private/config.php anlegen und Werte setzen. Liegt außerhalb des Web-Ordners.
return [
    'site_url'    => 'https://vialnote.de',
    'mail_from'   => 'hallo@vialnote.de',
    'mail_name'   => 'Vialnote',
    'admin_token' => 'HIER-LANGES-ZUFALLSPASSWORT',   // für /api/admin/export.php
    'admin_password_hash' => '',  // Login /admin/; leer = admin_token gilt als Passwort (siehe README)
    'ip_salt'     => 'HIER-ZUFALLSWERT',
    'db_path'     => __DIR__ . '/data/vialnote.sqlite',
    'mail_log'    => false,  // true: Mails nur in private/data/mail.log schreiben (zum Testen)
];
