<?php
declare(strict_types=1);
// Nachrichten an Tester: Telegram-Kanal (Bot ist dort Admin) und E-Mail. Braucht lib.php und admin_ig.php (ig_get/ig_set = a_settings).

/** @return mixed Feld "result" der Bot API; bei Fehlern RuntimeException mit deutschem Text (nie mit Token) */
function tg_call(string $method, array $params = [], ?string $token = null)
{
    $token ??= ig_get('tg_token');
    if ($token === '') throw new RuntimeException('Telegram ist nicht verbunden.');
    $ch = curl_init((string) (cfg('tg_api_base') ?: 'https://api.telegram.org') . "/bot$token/$method"); // tg_api_base nur für lokale Tests
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($params)]);
    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException("Keine Verbindung zu Telegram (Fehler $errno).");
    $j = json_decode((string) $raw, true);
    if (empty($j['ok'])) throw new RuntimeException('Telegram meldet: ' . ($j['description'] ?? 'unerwartete Antwort'));
    return $j['result'];
}

/** Sucht den Kanal, in dem der Bot zuletzt Admin wurde oder einen Beitrag gesehen hat (Telegram hält das 24 Stunden vor). */
function tg_find_channel(): string
{
    $found = null;
    foreach (tg_call('getUpdates', ['allowed_updates' => '["my_chat_member","channel_post"]']) as $u) {
        $m = $u['my_chat_member'] ?? null;
        $chat = $m['chat'] ?? $u['channel_post']['chat'] ?? [];
        if (($chat['type'] ?? '') !== 'channel') continue;
        if (!$m || ($m['new_chat_member']['status'] ?? '') === 'administrator') $found = $chat;
        elseif ($found && $found['id'] === $chat['id']) $found = null; // Bot wurde wieder entfernt
    }
    if (!$found) return 'Bot erkannt, aber noch in keinem Kanal. Füge ihn im Kanal als Administrator hinzu und klick dann auf „Kanal suchen“. Ist er schon drin, schreib kurz etwas in den Kanal und such noch einmal.';
    ig_set('tg_chat', (string) $found['id']);
    ig_set('tg_title', (string) ($found['title'] ?? 'Kanal'));
    return 'Verbunden mit dem Kanal „' . ig_get('tg_title') . '“. ' . tg_new_link();
}

/** Neuer Einladungslink für Tester; der alte wird ungültig. */
function tg_new_link(): string
{
    $old = ig_get('tg_invite');
    try {
        $new = tg_call('createChatInviteLink', ['chat_id' => ig_get('tg_chat'), 'name' => 'Vialnote Tester'])['invite_link'];
    } catch (RuntimeException $e) {
        return 'Der Einladungslink fehlt noch: Gib dem Bot im Kanal das Recht „Abonnenten hinzufügen“ und klick auf „Neuer Einladungslink“. (' . $e->getMessage() . ')';
    }
    ig_set('tg_invite', $new);
    if ($old !== '') try { tg_call('revokeChatInviteLink', ['chat_id' => ig_get('tg_chat'), 'invite_link' => $old]); }
    catch (RuntimeException $e) { return 'Neuer Einladungslink erstellt, aber der alte gilt noch. (' . $e->getMessage() . ')'; }
    return 'Einladungslink erstellt.';
}

/** Adresse, unter der wir dem Tester schreiben dürfen; leer, solange der Weg nicht geklärt ist. */
function tester_mail(array $t): string
{
    $mail = trim((string) ($t['konto_email'] ?: $t['gmail']));
    return in_array($t['kontakt'], ['telegram', 'mail'], true) && filter_var($mail, FILTER_VALIDATE_EMAIL) ? $mail : '';
}

/** Tester, die Rundnachrichten per E-Mail bekommen: eingeladen, nicht inaktiv, Weg = E-Mail. Jede Adresse nur einmal. */
function tester_mail_list(): array
{
    $out = [];
    foreach (db()->query("SELECT * FROM a_testers WHERE kontakt='mail' AND status IN ('eingeladen','installiert','feedback')") as $t) {
        if (($m = tester_mail($t)) !== '') $out[strtolower($m)] = $t['name'];
    }
    return $out;
}

/** Eine Mail an genau einen Empfänger, damit niemand fremde Adressen sieht. */
function tester_send_mail(string $to, string $subject, string $text): bool
{
    $text .= "\n\n--\nDu bekommst diese Mail, weil du Vialnote testest. Keine Mails mehr? Antworte einfach mit „Stopp“.\nLuminexSolutions GbR, Kleiststr. 31a, 53757 Sankt Augustin · " . cfg('site_url') . '/datenschutz.html#tester';
    $html = preg_replace('#https?://[^\s<]*[^\s<.,;:!?)]#', '<a href="$0">$0</a>', htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8'));
    return send_mail($to, trim(preg_replace('/\s+/u', ' ', $subject)), '<div style="font-family:sans-serif;font-size:15px;line-height:1.5">' . nl2br($html) . '</div>', $text);
}

function tester_msgs(): PDO
{
    db()->exec("CREATE TABLE IF NOT EXISTS a_tester_msgs (id INTEGER PRIMARY KEY AUTOINCREMENT, nonce TEXT UNIQUE, betreff TEXT, text TEXT, ergebnis TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    return db();
}

/** Rundnachricht senden. $nonce verhindert, dass ein Doppelklick zweimal sendet. */
function tester_broadcast(string $nonce, string $subject, string $text, bool $tg, bool $mail): string
{
    $db = tester_msgs();
    $st = $db->prepare('INSERT OR IGNORE INTO a_tester_msgs (nonce, betreff, text, ergebnis) VALUES (?,?,?,?)');
    $st->execute([$nonce, $subject, $text, 'Senden abgebrochen']);
    if (!$st->rowCount()) return 'Diese Nachricht wurde schon gesendet.';
    $id = (int) $db->lastInsertId();
    ignore_user_abort(true);
    set_time_limit(300);
    $res = [];
    $failed = [];
    if ($tg) {
        try { tg_call('sendMessage', ['chat_id' => ig_get('tg_chat'), 'text' => $text]); $res[] = 'Telegram: gesendet'; }
        catch (RuntimeException $e) { $res[] = 'Telegram: NICHT gesendet. ' . $e->getMessage(); }
    }
    if ($mail) {
        $list = tester_mail_list();
        // shortcut: alle Mails in einem Aufruf, ab etwa 100 Mail-Testern besser per Cron verteilen
        foreach ($list as $to => $name) if (!tester_send_mail((string) $to, $subject, $text)) $failed[] = $name;
        $res[] = 'E-Mail: ' . (count($list) - count($failed)) . ' von ' . count($list) . ' gesendet';
    }
    $db->prepare('UPDATE a_tester_msgs SET ergebnis=? WHERE id=?')->execute([implode(' · ', $res), $id]);
    return implode(' · ', $res) . ($failed ? ' (nicht zugestellt: ' . implode(', ', $failed) . ')' : '');
}
