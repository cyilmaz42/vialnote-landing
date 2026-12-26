<?php
declare(strict_types=1);
// Bot-Chat mit Testern: Fehler, Ideen und Fragen annehmen, kurze Umfrage, häufige Fragen. Läuft aus web/api/tg.php (Webhook).
// Braucht lib.php, admin_ig.php und admin_tg.php. Fragen und Texte stehen hier oben.

const TG_ARTEN = ['fehler' => 'Fehler', 'idee' => 'Idee', 'frage' => 'Frage', 'umfrage' => 'Umfrage', 'pro' => 'App-E-Mail', 'nachricht' => 'Nachricht'];
// Punkte unter „Neu“ vor jeder Version anpassen, Stand: iOS 50 / Android 36, alles Neue seit iOS 44 / Android 31.
const TG_VERSION = "🚀 Neue Version von Vialnote! (iPhone 51, Android 37 nach und nach)\n\nNeu:\n• 📅 Wochen- und Monatsrückblick auf „Heute“, mit deinen eigenen Zahlen. Mit Pro und eingeschaltetem KI-Coach steht im Wochenrückblick auch eine kurze Notiz vom Coach.\n• ⏰ Eigene Erinnerungen für Gewicht, Blutdruck, Befinden, Maße und Fotos. Tipp auf die Erinnerung und du bist direkt beim Eintragen.\n• 🩸 Blutwerte aus deinem Laborbericht (unter „Ich“) mit Verlauf als Kurve. Die App bewertet sie nicht.\n• 🗓 Arzt- und Labortermine mit Erinnerung am Vorabend und 2 Stunden vorher.\n• 📆 Dein Plan im Kalender deines Handys. Namen und Mengen stehen dort nur, wenn du das einschaltest.\n• 👆 Schnellzugriff: App-Symbol gedrückt halten für „Eintragen“, „Wert“ und „Essen“.\n• 📦 Hinweis 30 und 7 Tage vor dem Ablaufdatum eines Vorrats.\n• 📧 Monatsmail: Mit Konto kannst du sie in den Einstellungen unter „Konto“ einschalten.\n\nRückblick und Ablauf-Hinweis kannst du einzeln abschalten: „Heute“, Zahnrad oben rechts, „Rückblick und Hinweise“.\n\n🙏 Hilf uns beim Testen, diese drei Dinge brauchen echte Handys:\n1. Leg in den Einstellungen unter „Eigene Erinnerungen für Werte“ eine Erinnerung an, die in ein paar Minuten kommt (Mitteilungen müssen erlaubt sein). Kommt sie an, und öffnet sich beim Antippen die richtige Stelle?\n2. Schalte in den Einstellungen den Kalender ein. Erscheint in deiner Kalender-App ein Kalender „Vialnote“?\n3. Halte das App-Symbol gedrückt. Öffnet jeder Punkt die richtige Stelle?\n\nSchreib uns, was nicht klappt, und ob du iPhone oder Android hast. Bitte schick keine Gesundheitsdaten, auch nicht auf Screenshots.\n\nAndroid: Version 37 kommt nicht bei allen gleichzeitig an. Siehst du noch kein Update, wartet es auf die Freigabe von Google. Schau dann in den nächsten Tagen noch mal nach.";
const TG_DANK = "🎁 Ein Dankeschön an euch\n\nAlle, die Vialnote jetzt testen, bekommen von uns ab dem Store-Start das erste Jahr Pro geschenkt. Es endet von selbst, ohne Abo und ohne Kosten.\n\nSo bist du dabei:\n1. Leg in der App ein Konto an (Einstellungen, Konto).\n2. Schick uns die E-Mail dazu.\n\nDanke, dass ihr mithelft! 🙏";
const TG_BITTE = "\n\nBitte schick keine Gesundheitsdaten, Mengen oder Dosierungen, auch nicht auf Screenshots.";
const TG_PROMPTS = [
    'fehler' => "🐞 Danke, dass du das meldest! Schreib mir in einer Nachricht:\n1. Was wolltest du tun?\n2. Was ist stattdessen passiert?\n3. iPhone oder Android?\n\nEin Screenshot hilft sehr, schick ihn einfach als Foto." . TG_BITTE,
    'idee' => '💡 Was fehlt dir, was nervt, was würdest du anders machen? Schreib einfach drauflos.' . TG_BITTE,
    'frage' => '❓ Was möchtest du zur App oder zum Test wissen? Das Team antwortet dir hier im Chat.' . TG_BITTE,
    'pro' => "🎁 Als Dankeschön schenken wir dir ab dem Store-Start das erste Jahr Pro. Es endet von selbst, ohne Abo.\n\nSo geht's:\n1. Leg in der App ein Konto an (Einstellungen, Konto).\n2. Schreib mir hier die E-Mail-Adresse dieses Kontos.\n\n🔒 Damit wissen wir, welches App-Konto zu deinem Telegram-Profil gehört. Wir nutzen das nur, um dir Pro freizuschalten. Lieber ohne Telegram? Dann schick die Adresse an hallo@vialnote.de.",
];
const TG_UMFRAGE = [
    'einrichten' => ['Wie leicht war das Einrichten der App?', ['Sehr leicht', 'Ging so', 'Schwierig']],
    'eintragen' => ['Wie schnell klappt das Eintragen?', ['Schnell', 'Geht so', 'Zu umständlich']],
    'stabil' => ['Läuft die App ohne Abstürze?', ['Ja, immer', 'Meistens', 'Nein']],
    'design' => ['Wie gefällt dir das Design?', ['Richtig gut', 'Okay', 'Nicht mein Fall']],
    'empfehlen' => ['Würdest du Vialnote weiterempfehlen?', ['Ja', 'Vielleicht', 'Nein']],
];
const TG_FAQ = [
    'update' => ['Wie bekomme ich die neue Version?', "iPhone: Öffne die App TestFlight, tippe auf Vialnote und dann auf „Aktualisieren“.\nAndroid: Öffne Vialnote im Play Store und tippe auf „Aktualisieren“. Manchmal dauert es ein paar Stunden, bis das Update dort erscheint."],
    'zugang' => ['Der Test-Link geht nicht', "iPhone: Installiere zuerst die App TestFlight und öffne dann den Link.\nAndroid: Der Link klappt nur mit dem Google-Konto, das du uns genannt hast. Prüf im Play Store oben rechts, welches Konto aktiv ist.\nKlappt es trotzdem nicht, melde es über „Fehler melden“."],
    'pro' => ['Wie bekomme ich 1 Jahr Pro?', "Leg in der App ein Konto an (Einstellungen, Konto) und schick uns die E-Mail dazu über „1 Jahr Pro“ im Menü. Zum Store-Start schalten wir dich frei.\n\nNach dem Jahr endet Pro von selbst. Es ist kein Abo und kostet nichts. Deine Einträge bleiben lesbar.\n\nHast du selbst ein Abo gekauft, läuft es normal weiter. Kündige es dann im App Store oder bei Google Play, sonst zahlst du doppelt. Das Zusatz-Abo „Ernährung KI“ ist nicht dabei."],
    'sichtbar' => ['Wer sieht, dass ich hier bin?', 'Andere Tester sehen dich weder im Kanal noch hier. Nur das Vialnote-Team sieht dein Telegram-Profil und was du dem Bot schreibst.'],
    'dosis' => ['Könnt ihr mir bei Dosierungen helfen?', 'Nein. Vialnote ist ein Tagebuch, kein Medizinprodukt. Zu Mengen und Dosierungen geben wir keine Auskunft, frag dazu bitte deinen Arzt oder deine Ärztin.'],
    'ende' => ['Wie höre ich mit dem Test auf?', 'Verlass einfach den Kanal und lösch die App. Mit /loeschen entfernst du deine Nachrichten bei uns. Sollen wir auch deine Tester-Anmeldung löschen, schreib an hallo@vialnote.de.'],
];

function tg_datenschutz(): string
{
    return "🔒 Datenschutz\n\nWenn du dem Bot schreibst, speichern wir deine Telegram-ID, deinen Vornamen, deine Nachrichten und deine Umfrage-Antworten auf unserem Server in Deutschland. Wir nutzen sie nur, um die App zu verbessern und dir zu antworten. Schickst du uns für das Dankeschön die E-Mail deines App-Kontos, wissen wir, welches App-Konto zu deinem Telegram-Profil gehört. Das nutzen wir nur, um dir Pro freizuschalten. Fotos bleiben bei Telegram und werden von uns nur angesehen. Nach Ende der Testphase und der Pro-Freischaltung löschen wir alles.\n\n"
        . "Chats mit Bots sind nicht Ende-zu-Ende verschlüsselt, Telegram verarbeitet sie auch außerhalb der EU. Schick deshalb bitte keine Gesundheitsdaten.\n\nMit /loeschen entfernst du alles, was wir von dir aus diesem Chat gespeichert haben. Deine Angaben in der Tester-Liste löschen wir auf Nachricht an hallo@vialnote.de.\n\nVerantwortlich: LuminexSolutions GbR, hallo@vialnote.de\n" . cfg('site_url') . '/datenschutz.html#tester';
}

function tg_bot_db(): PDO
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS a_tg_users (chat_id TEXT PRIMARY KEY, name TEXT, modus TEXT)");
    $db->exec("CREATE TABLE IF NOT EXISTS a_tg_inbox (id INTEGER PRIMARY KEY AUTOINCREMENT, chat_id TEXT NOT NULL, name TEXT, art TEXT, text TEXT, file_id TEXT, antwort TEXT, status TEXT NOT NULL DEFAULT 'offen', created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    $db->exec("CREATE TABLE IF NOT EXISTS a_tg_umfrage (chat_id TEXT NOT NULL, frage TEXT NOT NULL, antwort TEXT, PRIMARY KEY (chat_id, frage))");
    $db->exec("CREATE TABLE IF NOT EXISTS a_tg_polls (id INTEGER PRIMARY KEY AUTOINCREMENT, nonce TEXT UNIQUE, poll_id TEXT UNIQUE, frage TEXT, ergebnis TEXT NOT NULL DEFAULT '[]', created_at TEXT NOT NULL DEFAULT (datetime('now')))");
    return $db;
}

/** Anonyme Umfrage in den Kanal; $nonce verhindert doppeltes Senden. Stimmen kommen über den Webhook. */
function tg_poll(string $nonce, string $q, array $opts, bool $multi): string
{
    $db = tg_bot_db();
    $st = $db->prepare('INSERT OR IGNORE INTO a_tg_polls (nonce, frage, ergebnis) VALUES (?,?,?)');
    $st->execute([$nonce, $q, json_encode(array_map(fn($o) => [$o, 0], $opts), JSON_UNESCAPED_UNICODE)]);
    if (!$st->rowCount()) return 'Diese Umfrage wurde schon gesendet.';
    $r = tg_call('sendPoll', ['chat_id' => ig_get('tg_chat'), 'question' => $q, 'options' => json_encode(array_map(fn($o) => ['text' => $o], $opts), JSON_UNESCAPED_UNICODE), 'is_anonymous' => 'true', 'allows_multiple_answers' => $multi ? 'true' : 'false']);
    $db->prepare('UPDATE a_tg_polls SET poll_id=? WHERE nonce=?')->execute([$r['poll']['id'], $nonce]);
    return 'Umfrage ist im Kanal.';
}

/** Antwort an den Tester; $rows = Reihen aus [Text, callback_data]. Ein Sendefehler darf den Webhook nicht abbrechen. */
function tg_say(string $chat, string $text, array $rows = []): void
{
    $p = ['chat_id' => $chat, 'text' => $text, 'link_preview_options' => '{"is_disabled":true}'];
    if ($rows) $p['reply_markup'] = json_encode(['inline_keyboard' => array_map(fn($r) => array_map(fn($b) => ['text' => $b[0], 'callback_data' => $b[1]], $r), $rows)]);
    try { tg_call('sendMessage', $p); } catch (RuntimeException $e) { error_log('tg_bot: ' . $e->getMessage()); }
}

const TG_MENU = [[['🎁 1 Jahr Pro', 'm:pro']], [['🐞 Fehler melden', 'm:fehler'], ['💡 Idee', 'm:idee']], [['📝 5 kurze Fragen', 'u:0'], ['❓ Frage stellen', 'm:frage']], [['📖 Häufige Fragen', 'faq'], ['🔒 Datenschutz', 'privat']]];

/** Nur Mitglieder des Tester-Kanals dürfen schreiben, sonst landet Spam im Postfach. */
function tg_is_member(string $user): bool
{
    try { $m = tg_call('getChatMember', ['chat_id' => ig_get('tg_chat'), 'user_id' => $user]); }
    catch (RuntimeException $e) { return false; }
    return in_array($m['status'], ['creator', 'administrator', 'member'], true) || ($m['status'] === 'restricted' && !empty($m['is_member']));
}

function tg_handle(array $u): void
{
    if (isset($u['poll'])) { // neuer Zwischenstand einer Kanal-Umfrage
        tg_bot_db()->prepare('UPDATE a_tg_polls SET ergebnis=? WHERE poll_id=?')->execute([json_encode(array_map(fn($o) => [$o['text'], $o['voter_count']], $u['poll']['options']), JSON_UNESCAPED_UNICODE), $u['poll']['id']]);
        return;
    }
    $cb = $u['callback_query'] ?? null;
    $msg = $cb ? ($cb['message'] ?? []) : ($u['message'] ?? []);
    if (($msg['chat']['type'] ?? '') !== 'private') return;
    $chat = (string) $msg['chat']['id'];
    $db = tg_bot_db();
    $data = $cb ? (string) ($cb['data'] ?? '') : '';
    $text = $cb ? '' : trim((string) ($msg['text'] ?? $msg['caption'] ?? ''));
    $cmd = preg_match('#^/(\w+)#', $text, $m) ? strtolower($m[1]) : '';
    if ($cb) try { tg_call('answerCallbackQuery', ['callback_query_id' => $cb['id']]); } catch (RuntimeException $e) {}

    if ($cmd === 'datenschutz' || $data === 'privat') { tg_say($chat, tg_datenschutz()); return; }
    if ($cmd === 'loeschen') {
        foreach (['a_tg_inbox', 'a_tg_umfrage', 'a_tg_users'] as $t) $db->prepare("DELETE FROM $t WHERE chat_id=?")->execute([$chat]);
        tg_say($chat, 'Erledigt. Deine Nachrichten und Umfrage-Antworten sind bei uns gelöscht. Deine Tester-Anmeldung und das Dankeschön bleiben bestehen, auch die löschen wir auf Nachricht an hallo@vialnote.de. Den Chat selbst kannst du in Telegram löschen.');
        return;
    }
    if (!tg_is_member($chat)) { tg_say($chat, 'Dieser Bot ist nur für Tester von Vialnote. Tritt zuerst dem Tester-Kanal bei und schreib mir dann noch einmal. Deine Nachricht haben wir nicht gespeichert.'); return; }

    $name = mb_substr((string) ($msg['chat']['first_name'] ?? 'Tester'), 0, 60);
    $mode = function (string $modus) use ($db, $chat, $name): void {
        $db->prepare('INSERT INTO a_tg_users (chat_id, name, modus) VALUES (?,?,?) ON CONFLICT(chat_id) DO UPDATE SET name=excluded.name, modus=excluded.modus')->execute([$chat, $name, $modus]);
    };

    if ($cb) {
        if (preg_match('/^m:(\w+)$/', $data, $m) && isset(TG_PROMPTS[$m[1]])) { $mode($m[1]); tg_say($chat, TG_PROMPTS[$m[1]]); return; }
        if ($data === 'faq') { tg_say($chat, 'Häufige Fragen:', array_map(fn($k) => [[TG_FAQ[$k][0], "f:$k"]], array_keys(TG_FAQ))); return; }
        if (preg_match('/^f:(\w+)$/', $data, $m) && isset(TG_FAQ[$m[1]])) { tg_say($chat, TG_FAQ[$m[1]][0] . "\n\n" . TG_FAQ[$m[1]][1], [[['Andere Frage', 'faq'], ['❓ Frage stellen', 'm:frage']]]); return; }
        // Umfrage: u:<Nr> zeigt Frage Nr, u:<Nr>:<Antwort> speichert und zeigt die nächste
        if (preg_match('/^u:(\d)(?::(\d))?$/', $data, $m)) {
            $keys = array_keys(TG_UMFRAGE);
            $i = (int) $m[1];
            if (isset($m[2])) {
                if (!isset($keys[$i], TG_UMFRAGE[$keys[$i]][1][(int) $m[2]])) return;
                $db->prepare('INSERT OR REPLACE INTO a_tg_umfrage (chat_id, frage, antwort) VALUES (?,?,?)')->execute([$chat, $keys[$i], TG_UMFRAGE[$keys[$i]][1][(int) $m[2]]]);
                $i++;
            }
            if (isset($keys[$i])) tg_say($chat, ($i + 1) . ' von ' . count($keys) . ': ' . TG_UMFRAGE[$keys[$i]][0], array_map(fn($a, $n) => [[$a, "u:$i:$n"]], TG_UMFRAGE[$keys[$i]][1], array_keys(TG_UMFRAGE[$keys[$i]][1])));
            else { $mode('umfrage'); tg_say($chat, 'Danke! 🙏 Letzte Frage, wenn du magst: Was sollen wir als Erstes verbessern? Schreib es mir einfach.' . TG_BITTE); }
        }
        return;
    }
    if ($cmd !== '') {
        tg_say($chat, "Hallo $name! 👋 Hier erreichst du das Vialnote-Team: Fehler melden, Ideen schicken, Fragen stellen. Andere Tester sehen das nicht.\n\nWir speichern deinen Vornamen, deine Telegram-ID und was du schreibst, mehr dazu unter „Datenschutz“." . TG_BITTE . "\n\nWas möchtest du tun?", TG_MENU);
        return;
    }
    $file = !empty($msg['photo']) ? (string) end($msg['photo'])['file_id'] : null; // letzte Größe = größte
    if ($text === '' && !$file) { tg_say($chat, 'Ich kann nur Text und Fotos lesen. Screenshots schick bitte als Foto, nicht als Datei.', TG_MENU); return; }

    $st = $db->prepare("SELECT COUNT(*) FROM a_tg_inbox WHERE chat_id=? AND created_at > datetime('now','-1 hour')");
    $st->execute([$chat]);
    if ((int) $st->fetchColumn() >= 30) { tg_say($chat, 'Das waren sehr viele Nachrichten auf einmal. Bitte mach in einer Stunde weiter.'); return; }
    $st = $db->prepare('SELECT modus FROM a_tg_users WHERE chat_id=?');
    $st->execute([$chat]);
    $art = (string) $st->fetchColumn() ?: 'nachricht';
    if (filter_var($text, FILTER_VALIDATE_EMAIL)) $art = 'pro'; // nur eine Adresse geschickt, ohne vorher den Knopf zu tippen
    if ($art === 'pro') {
        if (!tg_email($text)) { tg_say($chat, 'Ich brauche genau eine E-Mail-Adresse. Schreib mir bitte nur die Adresse deines App-Kontos, zum Beispiel name@beispiel.de. Oder wähl etwas anderes:', TG_MENU); return; }
        $mode('nachricht');
    }
    $first = !(int) $db->query("SELECT COUNT(*) FROM a_tg_inbox WHERE status='offen'")->fetchColumn();
    $db->prepare('INSERT INTO a_tg_inbox (chat_id, name, art, text, file_id) VALUES (?,?,?,?,?)')->execute([$chat, $name, $art, mb_substr($text, 0, 4000), $file]);
    if ($first) send_mail((string) cfg('mail_from'), 'Neue Nachricht von einem Tester', '<p>Im Tester-Postfach liegt eine neue Nachricht: <a href="' . cfg('site_url') . '/admin/?p=testers&amp;inbox=1">öffnen</a></p>',
        'Im Tester-Postfach liegt eine neue Nachricht: ' . cfg('site_url') . '/admin/?p=testers&inbox=1'); // nur eine Mail, solange noch etwas offen ist
    if ($art === 'pro') { tg_say($chat, 'Danke, ist notiert! 🎁 Zum Store-Start schalten wir dir das erste Jahr Pro frei. Sollte etwas nicht passen, melden wir uns hier.', TG_MENU); return; }
    tg_say($chat, preg_match('/\d\s*(mg|mcg|µg|ug|iu|ie|i\.e\.|einheiten|units)\b|dosi/iu', $text)
        ? 'Danke, ist angekommen. Wichtig: Zu Mengen und Dosierungen geben wir keine Auskunft, frag dazu bitte deinen Arzt oder deine Ärztin. Deine Nachrichten löschst du bei uns mit /loeschen.'
        : 'Danke, ist angekommen! 🙌 Du kannst direkt weiterschreiben oder etwas anderes auswählen:', TG_MENU);
}

/** Die E-Mail-Adresse im Text; '' wenn keine oder mehrere verschiedene drinstehen, sonst bekäme das falsche Konto Pro. */
function tg_email(string $text): string
{
    $mails = [];
    foreach (preg_split('/[\s<>,;:()]+/u', $text) as $w) if (filter_var($w = rtrim($w, '.!?'), FILTER_VALIDATE_EMAIL)) $mails[strtolower($w)] = 1;
    return count($mails) === 1 ? (string) key($mails) : '';
}

/** Antwort aus dem Dashboard an den Tester. */
function tg_reply(int $id, string $text): string
{
    $st = tg_bot_db()->prepare('SELECT chat_id FROM a_tg_inbox WHERE id=?');
    $st->execute([$id]);
    $chat = (string) $st->fetchColumn();
    if ($chat === '') return 'Diese Nachricht gibt es nicht mehr.';
    tg_call('sendMessage', ['chat_id' => $chat, 'text' => "Antwort vom Vialnote-Team:\n\n$text"]);
    db()->prepare("UPDATE a_tg_inbox SET antwort=trim(COALESCE(antwort, '') || char(10) || ?), status='erledigt' WHERE id=?")->execute([$text, $id]);
    return 'Antwort gesendet.';
}

/** Foto aus dem Postfach von Telegram holen; wird nicht auf unserem Server gespeichert. */
function tg_photo(int $id): string
{
    $st = tg_bot_db()->prepare('SELECT file_id FROM a_tg_inbox WHERE id=?');
    $st->execute([$id]);
    if (!$f = (string) $st->fetchColumn()) throw new RuntimeException('Kein Foto.');
    $ch = curl_init((string) (cfg('tg_api_base') ?: 'https://api.telegram.org') . '/file/bot' . ig_get('tg_token') . '/' . tg_call('getFile', ['file_id' => $f])['file_path']);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code !== 200) throw new RuntimeException('Telegram liefert das Foto nicht mehr.');
    return $raw;
}

/** Kanal und Bot einrichten: Bild, Beschreibungen, Menü, Postfach-Anbindung, angehefteter Willkommenstext. Mehrfach ausführbar. */
function tg_setup(): string
{
    $chat = ig_get('tg_chat');
    if (ig_get('tg_secret') === '') ig_set('tg_secret', bin2hex(random_bytes(24)));
    $icon = fn() => new CURLFile(__DIR__ . '/tg-icon.jpg', 'image/jpeg', 'icon.jpg');
    $welcome = ['chat_id' => $chat, 'text' => tg_text('tg_welcome'), 'link_preview_options' => '{"is_disabled":true}',
        'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '💬 Fehler melden oder Idee schicken', 'url' => 'https://t.me/' . ig_get('tg_bot') . '?start=kanal']]]])];
    $steps = [
        'Postfach' => fn() => tg_call('setWebhook', ['url' => cfg('site_url') . '/api/tg.php', 'secret_token' => ig_get('tg_secret'), 'allowed_updates' => '["message","callback_query","poll"]']),
        'Bot-Name' => fn() => tg_call('setMyName', ['name' => 'Vialnote Feedback']),
        'Bot-Menü' => fn() => tg_call('setMyCommands', ['commands' => json_encode([['command' => 'start', 'description' => 'Menü öffnen'], ['command' => 'datenschutz', 'description' => 'Was wir speichern'], ['command' => 'loeschen', 'description' => 'Meine Nachrichten löschen']])]),
        'Bot-Beschreibung' => fn() => tg_call('setMyDescription', ['description' => "Hier erreichst du als Tester das Vialnote-Team: Fehler melden, Ideen schicken, Fragen stellen.\n\nBitte keine Gesundheitsdaten, Mengen oder Dosierungen schicken. Wir speichern deinen Vornamen, deine Telegram-ID und deine Nachrichten. Mehr unter /datenschutz, löschen mit /loeschen."]),
        'Bot-Kurztext' => fn() => tg_call('setMyShortDescription', ['short_description' => 'Fehler, Ideen und Fragen zum Vialnote-Test. Keine Beratung zu Dosierungen.']),
        'Bot-Bild' => fn() => tg_call('setMyProfilePhoto', ['photo' => '{"type":"static","photo":"attach://icon"}', 'icon' => $icon()]),
        'Kanal-Bild' => fn() => tg_call('setChatPhoto', ['chat_id' => $chat, 'photo' => $icon()]),
        'Kanal-Beschreibung' => fn() => tg_call('setChatDescription', ['chat_id' => $chat, 'description' => tg_text('tg_about')]),
        'Willkommenstext' => function () use ($chat, $welcome) {
            if (($id = ig_get('tg_welcome_id')) !== '') {
                try { return tg_call('editMessageText', $welcome + ['message_id' => $id]); }
                catch (RuntimeException $e) { if (!str_contains($e->getMessage(), 'not found')) throw $e; } // im Kanal gelöscht: neu senden
            }
            ig_set('tg_welcome_id', (string) tg_call('sendMessage', $welcome)['message_id']);
        },
        'Willkommenstext anheften' => fn() => tg_call('pinChatMessage', ['chat_id' => $chat, 'message_id' => ig_get('tg_welcome_id'), 'disable_notification' => 'true']),
    ];
    $bad = [];
    $done = json_decode(ig_get('tg_done') ?: '[]', true); // nur einmal: neues Bild meldet Telegram im Kanal, Name ist stark ratenbegrenzt
    foreach ($steps as $label => $run) {
        if (in_array($label, $done, true)) continue;
        try { $run(); if (in_array($label, ['Bot-Name', 'Bot-Bild', 'Kanal-Bild'], true)) ig_set('tg_done', json_encode($done = [...$done, $label])); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(), 'not modified')) $bad[] = "$label (" . $e->getMessage() . ')'; }
    }
    return $bad ? 'Teilweise eingerichtet. Offen: ' . implode(' · ', $bad) . '. Fehlen Rechte, gib dem Bot im Kanal „Kanalinfo ändern“ und „Nachrichten anderer bearbeiten“ und klick noch einmal.' : 'Kanal und Bot sind eingerichtet.';
}
