<?php
require __DIR__ . '/../../private/lib.php';

// Unsubscribing deletes the address completely.
$t = (string) (require_post()['t'] ?? '');
if ($t === '' || strlen($t) > 64) respond(['ok' => false], 400);
$st = db()->prepare('DELETE FROM subscribers WHERE unsub_token = ?');
$st->execute([$t]);
respond(['ok' => true, 'deleted' => $st->rowCount() > 0]);
