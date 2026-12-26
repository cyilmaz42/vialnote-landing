<?php
declare(strict_types=1);
// Nachrichten an Tester: Telegram-Kanal (Bot ist dort Admin) und E-Mail. Braucht lib.php und admin_ig.php (ig_get/ig_set = a_settings).

// Startwerte, im Dashboard änderbar. {bot} wird ersetzt.
const TG_DEFAULTS = [
    'tg_about' => 'Neues zum Vialnote-Test: neue Versionen, Änderungen, kurze Umfragen. Andere Tester sehen dich hier nicht. Keine Beratung zu Dosierungen. Fehler und Ideen an @{bot}. Datenschutz: vialnote.de/datenschutz.html#tester',
    'tg_welcome' => "👋 Willkommen beim Vialnote-Test!\n\nSchön, dass du dabei bist. Hier erfährst du als Erstes, wenn eine neue Version da ist und was sich geändert hat.\n\n💬 So hilfst du uns\nSchreib unserem Bot @{bot}, wenn etwas hakt, dir etwas fehlt oder du eine Frage hast. Ein Screenshot hilft sehr.\n\n🎁 Unser Dankeschön\nAb dem Store-Start schenken wir dir das erste Jahr Pro. Es endet von selbst, ohne Abo. Dafür brauchst du ein Konto in der App. Schick dem Bot die E-Mail dazu über „1 Jahr Pro“.\n\n🔒 Datenschutz\n• Andere Tester sehen dich hier nicht. Nur wir sehen dein Telegram-Profil.\n• Bitte schick keine Gesundheitsdaten, Mengen oder Dosierungen.\n• Du kannst den Kanal jederzeit verlassen.\n• Alles Weitere: https://www.vialnote.de/datenschutz.html#tester\n\nℹ️ Vialnote ist ein Tagebuch, kein Medizinprodukt. Wir geben keine Dosierungsempfehlungen. Ab 18 Jahren.\n\nDanke, dass du mitmachst! 🙏\nDein Vialnote-Team",
];
function tg_text(string $k): string { return str_replace('{bot}', ig_get('tg_bot'), ig_get($k) ?: TG_DEFAULTS[$k]); }

/** @return mixed Feld "result" der Bot API; bei Fehlern RuntimeException mit deutschem Text (nie mit Token) */
function tg_call(string $method, array $params = [], ?string $token = null)
{
    $token ??= ig_get('tg_token');
    if ($token === '') throw new RuntimeException('Telegram ist nicht verbunden.');
    $ch = curl_init((string) (cfg('tg_api_base') ?: 'https://api.telegram.org') . "/bot$token/$method"); // tg_api_base nur für lokale Tests
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15, CURLOPT_POST => true, CURLOPT_POSTFIELDS => array_filter($params, 'is_object') ? $params : http_build_query($params)]);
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
    tg_call('deleteWebhook'); // sonst verweigert Telegram getUpdates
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

/** Versand über das im Dashboard verbundene Postfach: angemeldet am Mailserver, gestaltet (mail_brief), danach unter „Gesendet“ zu sehen.
 *  PHP mail() wird vom Spamfilter schlechter bewertet und bleibt nur der Ersatz, wenn kein Postfach verbunden ist oder der Server ablehnt. */
function tester_post(string $to, string $subject, string $text): bool
{
    $id = 0;
    try {
        require_once __DIR__ . '/mailbox.php';
        $st = mail_db()->prepare('SELECT * FROM a_postfach WHERE lower(email)=? AND pause=0');
        $st->execute([strtolower((string) cfg('mail_from'))]);
        $box = $st->fetch(); $st->closeCursor();
        if ($box && ($id = mail_queue($box, $to, $subject, $text, '', ...[...mail_contact(strtolower($to)), '', bin2hex(random_bytes(8))]))) mail_send($id);
    } catch (Throwable $e) { error_log('tester_post: ' . $e->getMessage()); }
    if ($id) try {
        // sendet/unklar = kann angekommen sein, also nicht doppelt schicken
        if (in_array(mail_db()->query("SELECT status FROM a_mails WHERE id=$id")->fetchColumn(), ['gesendet', 'sendet', 'unklar'], true)) return true;
        // Nicht rausgegangen: vorgemerkte Mail anhalten, damit sie nicht später zusätzlich zum Ersatzweg kommt
        mail_db()->exec("UPDATE a_mails SET status='gestoppt', fehler='Über das Postfach nicht gesendet, stattdessen direkt vom Webserver verschickt. ' || COALESCE(fehler, '') WHERE id=$id AND status IN ('geplant', 'fehler')");
    } catch (Throwable $e) { error_log('tester_post: ' . $e->getMessage()); return true; } // Datenbank klemmt: lieber keine zweite Mail
    $html = preg_replace('#https?://[^\s<]*[^\s<.,;:!?)]#', '<a href="$0">$0</a>', htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
    return send_mail($to, $subject, '<div style="font-family:sans-serif;font-size:15px;line-height:1.5">' . nl2br($html) . '</div>', $text);
}

/** Eine Mail an genau einen Empfänger, damit niemand fremde Adressen sieht. */
function tester_send_mail(string $to, string $subject, string $text): bool
{
    // "-- " mit Leerzeichen: mail_brief setzt alles danach grau als Fußzeile ab
    $text .= "\n\n-- \nDu bekommst diese Mail, weil du Vialnote testest. Keine Mails mehr? Antworte einfach mit „Stopp“.\nLuminexSolutions GbR, Kleiststr. 31a, 53757 Sankt Augustin · " . cfg('site_url') . '/datenschutz.html#tester';
    return tester_post($to, trim(preg_replace('/\s+/u', ' ', $subject)), $text);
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

// Tester-Einladung: Links und Texte sind im Dashboard änderbar, das hier sind die Startwerte.
const TESTER_DEFAULTS = [
    'tester_max' => '30', // Plätze auf vialnote.de/tester (inaktive Tester zählen nicht)
    'tester_link_iphone' => 'https://testflight.apple.com/join/ZavQbuHC',
    'tester_link_android' => 'https://play.google.com/apps/internaltest/4700016886326301625',
    'tester_play_console' => 'https://play.google.com/console/u/1/developers/5245828836886194965/app/4976092659472400499/tracks/internal-testing?tab=testers',
    'tester_gruppe' => '', // Google-Gruppe des geschlossenen Tests: Beitreten-Link. Mit Testlink unten = Android ohne Play-Liste
    'tester_link_geschlossen' => '', // Teilnahme-Link des geschlossenen Tests (Play Console, Geschlossener Test, Tester)
    'tester_text_iphone' => "Hey {vorname}! 👋\n\nIch hab eine App gebaut: Vialnote, dein digitales Vial-Tagebuch für Plan, Vorrat, Körperwerte, Ernährung und Training. Hast du Lust, sie vor dem Start zu testen?\n\nSo geht's auf dem iPhone:\n1. TestFlight aus dem App Store laden: https://apps.apple.com/app/testflight/id899247664\n2. Diesen Link öffnen: {link}\n3. „Akzeptieren“ und „Installieren“ tippen.\n4. Vialnote öffnen und der Einrichtung folgen.\n5. Konto anlegen: „Neu hier“ wählen, dieselbe E-Mail-Adresse wie bei deiner Tester-Anmeldung und ein Passwort mit mindestens 10 Zeichen eintragen, das Häkchen setzen und „Konto anlegen“ tippen. Danach den Link in der Bestätigungs-Mail öffnen.\n6. Bei „Pro“ auf „Später“ tippen. Du musst nichts kaufen: Sobald du den Link in der Bestätigungs-Mail geöffnet hast, schalten wir dir Pro automatisch und kostenlos frei. Du bekommst dazu eine Mail.\n\n💡 Gut zu wissen: Ist Pro nicht gleich aktiv, tippe in der App auf der Seite „Heute“ auf das Zahnrad und unter „Konto“ auf deine E-Mail-Adresse. Hast du in der App eine andere E-Mail-Adresse genommen, antworte mir kurz mit ihr.\n\n🎁 Als Dankeschön schenken wir dir ab dem Store-Start das erste Jahr Pro. Es endet von selbst, ohne Abo.\n\nFeedback gern einfach als Antwort auf diese Nachricht. Danke dir! 🙏\nCetin",
    'tester_text_android' => "Hey {vorname}! 👋\n\nIch hab eine App gebaut: Vialnote, dein digitales Vial-Tagebuch für Plan, Vorrat, Körperwerte, Ernährung und Training. Hast du Lust, sie vor dem Start zu testen?\n\nSo geht's auf Android:\n1. Diesen Link öffnen, angemeldet mit deinem Google-Konto {gmail}: {link}\n2. „Tester werden“ tippen.\n3. Dann „Bei Google Play herunterladen“ tippen und installieren.\n4. Vialnote öffnen und der Einrichtung folgen.\n5. Konto anlegen: „Neu hier“ wählen, dieselbe E-Mail-Adresse wie bei deiner Tester-Anmeldung (deine Google-Adresse geht auch) und ein Passwort mit mindestens 10 Zeichen eintragen, das Häkchen setzen und „Konto anlegen“ tippen. Danach den Link in der Bestätigungs-Mail öffnen.\n6. Bei „Pro“ auf „Später“ tippen, nicht auf „Kostenlos testen“ oder „Kaufen“. Google würde dir sonst echtes Geld berechnen. Sobald du den Link in der Bestätigungs-Mail geöffnet hast, schalten wir dir Pro automatisch und kostenlos frei. Du bekommst dazu eine Mail.\n\n💡 Gut zu wissen: Ist Pro nicht gleich aktiv, tippe in der App auf der Seite „Heute“ auf das Zahnrad und unter „Konto“ auf deine E-Mail-Adresse. Hast du in der App eine andere E-Mail-Adresse genommen, antworte mir kurz mit ihr.\n\n🎁 Als Dankeschön schenken wir dir ab dem Store-Start das erste Jahr Pro. Es endet von selbst, ohne Abo.\n\nFalls der Link „nicht verfügbar“ sagt: kurz Bescheid geben, dann trage ich dich nach. Feedback gern einfach als Antwort auf diese Nachricht. Danke dir! 🙏\nCetin",
    'tester_text_android_gruppe' => "Hey {vorname}! 👋\n\nIch hab eine App gebaut: Vialnote, dein digitales Vial-Tagebuch für Plan, Vorrat, Körperwerte, Ernährung und Training. Hast du Lust, sie vor dem Start zu testen?\n\nSo geht's auf Android, alles mit deinem Google-Konto {gmail}:\n1. Der Testgruppe beitreten: {gruppe}\n   (oben rechts mit {gmail} angemeldet sein, dann „Gruppe beitreten“ tippen. Dort steht „Sie sind nicht berechtigt, auf diese Inhalte zuzugreifen“, auch nach dem Beitreten. Das ist richtig so, die Gruppe hat keine Inhalte. Die anderen Tester sehen deine Adresse nicht.)\n2. Danach diesen Link öffnen: {link}\n3. „Tester werden“ tippen, dann „Bei Google Play herunterladen“ und installieren.\n4. Vialnote öffnen und der Einrichtung folgen.\n5. Konto anlegen: „Neu hier“ wählen, dieselbe E-Mail-Adresse wie bei deiner Tester-Anmeldung (deine Google-Adresse geht auch) und ein Passwort mit mindestens 10 Zeichen eintragen, das Häkchen setzen und „Konto anlegen“ tippen. Danach den Link in der Bestätigungs-Mail öffnen.\n6. Bei „Pro“ auf „Später“ tippen, nicht auf „Kostenlos testen“ oder „Kaufen“. Google würde dir sonst echtes Geld berechnen. Sobald du den Link in der Bestätigungs-Mail geöffnet hast, schalten wir dir Pro automatisch und kostenlos frei. Du bekommst dazu eine Mail.\n\n💡 Gut zu wissen: Ist Pro nicht gleich aktiv, tippe in der App auf der Seite „Heute“ auf das Zahnrad und unter „Konto“ auf deine E-Mail-Adresse. Hast du in der App eine andere E-Mail-Adresse genommen, antworte mir kurz mit ihr.\n\n🎁 Als Dankeschön schenken wir dir ab dem Store-Start das erste Jahr Pro. Es endet von selbst, ohne Abo.\n\nFalls der Link „nicht verfügbar“ sagt: ein paar Minuten nach dem Beitreten nochmal öffnen. Feedback gern einfach als Antwort auf diese Nachricht. Danke dir! 🙏\nCetin",
];
/** Tester und App-Konto finden sich über die E-Mail: Wer als Tester eingetragen ist und ein bestätigtes Konto mit derselben Adresse hat,
 *  bekommt Pro geschenkt und einmal eine Mail dazu. Läuft nach der Kontobestätigung, nach der Tester-Anmeldung und im Cron (Apple-/Google-Anmeldung).
 *  Nur bestätigte Adressen, sonst könnte man sich mit einer fremden Adresse Pro holen. Kürzt nie eine längere Freischaltung. */
const TESTER_PRO_BIS = '2027-03-31';
const TESTER_PRO_AB = '2026-12-26 23:00:00'; // UTC. Ältere Tester bekommen keine Mail (Nachrichten an sie gibt nur Cetin frei). Ältere Android-Tester werden still freigeschaltet, weil ein Kauf dort echtes Geld kostet.
function tester_pro_auto(): int
{
    $db = db();
    foreach (['a_testers' => ['pro_mail'], 'app_users' => ['comp_plan', 'comp_until']] as $tab => $cols) {
        $have = array_column($db->query("PRAGMA table_info($tab)")->fetchAll(), 'name');
        if (!$have) return 0; // Tabelle gibt es noch nicht
        foreach ($cols as $c) if (!in_array($c, $have, true)) $db->exec("ALTER TABLE $tab ADD COLUMN $c TEXT");
    }
    $st = $db->prepare("SELECT t.id, t.name, t.geraet, t.created_at, u.id AS uid, u.email, u.comp_plan, u.comp_until FROM a_testers t
        JOIN app_users u ON u.verified=1 AND u.email IN (lower(trim(t.konto_email)), lower(trim(t.gmail)))
        WHERE COALESCE(t.pro_mail, '')='' AND COALESCE(t.status, 'neu') != 'inaktiv'");
    $st->execute();
    $n = 0;
    foreach ($st->fetchAll() as $r) {
        $alt = $r['created_at'] < TESTER_PRO_AB;
        if ($alt && $r['geraet'] !== 'android') continue;
        if (!$r['comp_plan'] || ($r['comp_until'] && $r['comp_until'] < TESTER_PRO_BIS))
            $db->prepare("UPDATE app_users SET comp_plan='pro', comp_until=? WHERE id=?")->execute([TESTER_PRO_BIS, $r['uid']]);
        if ($alt) { $db->prepare("UPDATE a_testers SET pro_mail='still' WHERE id=?")->execute([$r['id']]); continue; }
        // Erst vormerken, damit ein gleichzeitiger Aufruf nicht doppelt schickt.
        $mark = $db->prepare("UPDATE a_testers SET pro_mail=datetime('now') WHERE id=? AND COALESCE(pro_mail,'')=''");
        $mark->execute([$r['id']]);
        if (!$mark->rowCount()) continue;
        $text = 'Hey ' . trim(explode(' ', trim((string) $r['name']))[0]) . "! 🎉\n\nDein Vialnote-Konto ist bestätigt, und Pro ist jetzt kostenlos für dich freigeschaltet, für die ganze Testzeit. Du musst nichts kaufen.\n\n"
            . "Öffne einfach Vialnote, dann kannst du alles eintragen. Ist Pro nicht gleich aktiv, tippe auf der Seite „Heute“ auf das Zahnrad und unter „Konto“ auf deine E-Mail-Adresse.\n\nViel Spaß beim Testen! Feedback gern einfach als Antwort auf diese Mail. Danke dir! 🙏\nCetin";
        $sent = false;
        try { $sent = tester_send_mail($r['email'], 'Pro ist für dich freigeschaltet', $text); } catch (Throwable $e) { error_log('tester_pro_auto: ' . $e->getMessage()); }
        if ($sent) $n++;
        else $db->prepare('UPDATE a_testers SET pro_mail=NULL WHERE id=?')->execute([$r['id']]); // nächster Lauf versucht es wieder
    }
    return $n;
}
function tester_cfg(string $k): string { return ig_get($k) ?: TESTER_DEFAULTS[$k]; }

/** Android über Google-Gruppe + geschlossenen Test: Tester tritt selbst bei, kein Eintrag in der Play-Liste nötig. */
function tester_gruppe_an(): bool { return tester_cfg('tester_gruppe') !== '' && tester_cfg('tester_link_geschlossen') !== ''; }
function tester_needs_play(array $t): bool { return ($t['geraet'] ?? '') === 'android' && ($t['play_liste'] ?? '') !== 'ja' && !tester_gruppe_an(); }

function tester_message(array $t): string
{
    $dev = ($t['geraet'] ?? '') === 'android' ? 'android' : 'iphone';
    $gr = $dev === 'android' && ($t['play_liste'] ?? '') !== 'ja' && tester_gruppe_an(); // schon in der Play-Liste = alter Weg
    $vals = [
        'vorname' => trim(explode(' ', trim((string) $t['name']))[0] ?? ''), 'name' => (string) $t['name'],
        'link' => $gr ? tester_cfg('tester_link_geschlossen') : tester_cfg("tester_link_$dev"), 'gmail' => $t['gmail'] ?? null, 'gruppe' => tester_cfg('tester_gruppe'),
    ];
    return preg_replace_callback('/\{(\w+)\}/', fn($m) => isset($vals[$m[1]]) ? (string) $vals[$m[1]] : $m[0], tester_cfg($gr ? 'tester_text_android_gruppe' : "tester_text_$dev")) . (ig_get('tg_invite') !== '' && ($t['kontakt'] ?? '') !== 'mail' ? "\n\nPS: Neuigkeiten zum Test gibt es im Telegram-Kanal: " . ig_get('tg_invite') : '');
}

/** Einladung per Mail, einmal pro Tester. Android erst, wenn die Gmail in der Play-Testerliste steht, außer die Google-Gruppe ist eingerichtet. Gibt zurück, was passiert ist. */
function tester_auto_invite(int $id): string
{
    $db = db();
    $st = $db->prepare('SELECT * FROM a_testers WHERE id=?'); $st->execute([$id]);
    $t = $st->fetch(); $st->closeCursor(); // sonst hält die offene Abfrage die Datenbank fest ("database is locked")
    if (!$t) return '';
    if ((string) ($t['einladung_mail'] ?? '') !== '') return 'schon gesendet';
    if (!in_array($t['status'] ?? 'neu', ['neu', null], true)) return 'schon eingeladen'; // z. B. früher per WhatsApp
    if (tester_needs_play($t)) return 'wartet auf Play';
    if (($to = tester_mail($t)) === '') return 'keine E-Mail';
    // Erst als gesendet vormerken, damit ein zweiter gleichzeitiger Aufruf nicht doppelt schickt.
    $mark = $db->prepare("UPDATE a_testers SET einladung_mail=datetime('now') WHERE id=? AND COALESCE(einladung_mail,'')=''");
    $mark->execute([$id]);
    if (!$mark->rowCount()) return 'schon gesendet';
    if (!tester_send_mail($to, 'Dein Zugang zum Vialnote-Test', tester_message($t))) {
        $db->prepare('UPDATE a_testers SET einladung_mail=NULL WHERE id=?')->execute([$id]);
        return 'fehlgeschlagen';
    }
    $db->prepare("UPDATE a_testers SET status=CASE WHEN status IS NULL OR status='neu' THEN 'eingeladen' ELSE status END, eingeladen_am=date('now','localtime'), updated_at=datetime('now') WHERE id=?")->execute([$id]);
    return 'gesendet';
}
