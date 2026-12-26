<?php
// Kopie als private/config.php anlegen und Werte setzen. Liegt außerhalb des Web-Ordners.
return [
    'site_url'    => 'https://vialnote.de',
    'mail_from'   => 'hallo@vialnote.de',
    'mail_name'   => 'Vialnote',
    'admin_token' => 'HIER-LANGES-ZUFALLSPASSWORT',   // für /api/admin/export.php
    'admin_password_hash' => '',  // Login /admin/; leer = admin_token gilt als Passwort (siehe README)
    'anthropic_api_key' => '',     // KI-Assistent im Dashboard (console.anthropic.com → API Keys); leer = KI aus
    'bedrock_api_key' => '',       // Amazon Bedrock (EU-Weg); leer = der im Dashboard hinterlegte
    // App-Backend (web/api/app): Konten, Sync, KI-Coach
    'revenuecat_secret' => '',     // RevenueCat → Project → API Keys → Secret key (sk_…); leer = Tarif aus beta_plan
    'beta_plan'   => 'free',       // ohne RevenueCat: 'pro' schaltet den Coach für alle Konten frei (nur für Tests!)
    'coach_model' => 'claude-sonnet-5-5',
    // 'coach_cheap_model' => '',    // schaltet das günstige Modell für einfache Fragen ab (Grenzwerte: private/coach_lib.php)
    // 'ai_limits' => ['pro' => 150, 'lifetime' => 30, 'free' => 0],  // Coach-Nachrichten pro Monat
    'ip_salt'     => 'HIER-ZUFALLSWERT',
    'db_path'     => __DIR__ . '/data/vialnote.sqlite',
    'mail_log'    => false,  // true: Mails nur in private/data/mail.log schreiben (zum Testen)
];
