<?php
declare(strict_types=1);
// Rückweg der Apple-Anmeldung im Web-Konto: Apple schickt den Ausweis per POST. Er geht als #-Anhang an /konto/ (landet in keinem Protokoll);
// geprüft wird er erst in social.php, die Aufgabe (state) in konto.js.
$q = [];
foreach (['id_token', 'code', 'state', 'error'] as $k) if (is_string($_POST[$k] ?? null)) $q[$k] = $_POST[$k];
header('Cache-Control: no-store');
header('Location: /konto/#' . http_build_query($q), true, 303);
