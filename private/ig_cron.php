<?php
declare(strict_types=1);
// Cron alle 5 Min. per PHP-CLI (Timme/ISPConfig): [php] [web_root]/../private/ig_cron.php
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/lib.php';
require __DIR__ . '/admin_ig.php';
date_default_timezone_set('Europe/Berlin');
require __DIR__ . '/mailbox.php';
try { echo ig_run(), "\n"; } catch (Throwable $e) { echo $e->getMessage(), "\n"; } // ein Fehler hier darf die Mails nicht aufhalten
echo mail_run(), "\n";
// Monatsmail (Branch qr47l9) kann auf dem Server schon liegen: mitlaufen lassen, statt sie mit dieser Datei abzuschalten.
if (is_file(__DIR__ . '/report_mail.php')) try { require __DIR__ . '/report_mail.php'; echo report_run(), "\n"; } catch (Throwable $e) { echo $e->getMessage(), "\n"; }
try { require __DIR__ . '/admin_tg.php'; echo tester_pro_auto(), " Tester freigeschaltet\n"; } catch (Throwable $e) { echo $e->getMessage(), "\n"; }
