<?php
declare(strict_types=1);
// Cron alle 5 Min. per PHP-CLI (Timme/ISPConfig): [php] [web_root]/../private/ig_cron.php
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/lib.php';
require __DIR__ . '/admin_ig.php';
date_default_timezone_set('Europe/Berlin');
echo ig_run(), "\n";
