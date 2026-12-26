<?php
declare(strict_types=1);
// E-Mail-Postfächer: Abruf per IMAP (nur lesend), Versand per SMTP, Zuordnung zu Kontakten.
// Läuft aus dem Dashboard und alle 5 Min. aus ig_cron.php. Braucht lib.php und admin_ig.php (ig_set). Zeiten stehen als deutsche Ortszeit in der Tabelle.
// Eigene Verbindung statt ext-imap, die es ab PHP 8.4 nicht mehr mitgeliefert gibt. Mail-Inhalte gehen nie an die KI.

const MAIL_HOST = 'k19j61.meinserver.io'; // Timme: nur dieser Name steht im Zertifikat, nicht mail.vialnote.de
const MAIL_SIGNATUR = "LuminexSolutions GbR\nGesellschafter: Cetin Yilmaz, Selma Inal Yilmaz\nKleiststr. 31a, 53757 Sankt Augustin\nhttps://www.vialnote.de/impressum.html";
const MAIL_MAX = 300000;      // so viele Bytes je Mail werden geladen, Anhänge bleiben im Postfach
const MAIL_HTML_MAX = 3000000; // dasselbe beim Öffnen einer Mail, damit eingebettete Bilder dabei sind
const MAIL_ERST_TAGE = 90;    // so weit reicht der erste Abruf zurück
const MAIL_SPAET_STD = 24;    // geplante Mails, die später dran wären, gehen nicht mehr von selbst raus
const MAIL_KONTAKTE = ['influencer' => ['email'], 'shops' => ['email'], 'testers' => ['konto_email', 'gmail']];
const MAIL_STATUS = ['geplant' => 'Geplant', 'sendet' => 'Wird gesendet', 'gesendet' => 'Gesendet', 'fehler' => 'Nicht gesendet', 'unklar' => 'Unklar, bitte prüfen',
    'gestoppt' => 'Gestoppt', 'unzustellbar' => 'Unzustellbar', 'eingang' => 'Eingang', 'automatisch' => 'Automatische Antwort'];

/** Fehlerarten: vorübergehend (später noch einmal), Anmeldung falsch, endgültig abgelehnt, unklar ob angekommen. */
class MailFehler extends RuntimeException
{
    const KURZ = 1; const LOGIN = 2; const ENDE = 3; const UNKLAR = 4;
}

function mail_db(): PDO
{
    static $ok = false;
    $db = db();
    if ($ok) return $db;
    $db->exec("CREATE TABLE IF NOT EXISTS a_postfach (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE, name TEXT, signatur TEXT, host TEXT NOT NULL, login TEXT NOT NULL,
        pw TEXT NOT NULL, stand TEXT NOT NULL DEFAULT '{}', geprueft TEXT, fehler TEXT, pause INTEGER NOT NULL DEFAULT 0)");
    // status siehe MAIL_STATUS; zeit = Eingang, Versand oder geplanter Versand
    $db->exec("CREATE TABLE IF NOT EXISTS a_mails (id INTEGER PRIMARY KEY AUTOINCREMENT, box INTEGER NOT NULL, richtung TEXT NOT NULL, msgid TEXT NOT NULL, bezug TEXT, von_name TEXT, von TEXT, an TEXT, antwort_an TEXT,
        betreff TEXT, text TEXT, anhang TEXT, zeit TEXT NOT NULL, status TEXT NOT NULL, fehler TEXT, neu INTEGER NOT NULL DEFAULT 0, spam INTEGER NOT NULL DEFAULT 0,
        k_art TEXT, k_id INTEGER, k_status TEXT, nonce TEXT UNIQUE, claimed INTEGER, UNIQUE (box, richtung, msgid))");
    // Gestaltete Fassung, erst beim Öffnen geholt; leer = die Mail ist reiner Text
    $db->exec('CREATE TABLE IF NOT EXISTS a_mail_html (id INTEGER PRIMARY KEY, html TEXT NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mails_k ON a_mails(k_art, k_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_mails_zeit ON a_mails(richtung, zeit)');
    $ok = true;
    return $db;
}

// ---------- Passwort: verschlüsselt in der Datenbank, der Schlüssel liegt als eigene Datei daneben ----------
// Schützt Kopien der Datenbank, nicht vor jemandem mit vollem Zugriff auf den Server.
function mail_key(): string
{
    $f = dirname((string) cfg('db_path')) . '/mail.key';
    if (!is_file($f)) {
        $h = @fopen($f, 'x');
        if ($h) { chmod($f, 0600); fwrite($h, base64_encode(random_bytes(32))); fclose($h); }
    }
    $k = base64_decode((string) @file_get_contents($f), true);
    if (!is_string($k) || strlen($k) !== 32) throw new MailFehler('Der Schlüssel für die Postfach-Passwörter ist auf dem Server nicht lesbar. Das liegt nicht am Passwort, bitte Claude Bescheid geben.', MailFehler::KURZ);
    return $k;
}
function mail_enc(string $pw): string
{
    $iv = random_bytes(12);
    $c = openssl_encrypt($pw, 'aes-256-gcm', mail_key(), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $c);
}
function mail_dec(string $v): string
{
    $b = (string) base64_decode($v, true);
    $pw = openssl_decrypt(substr($b, 28), 'aes-256-gcm', mail_key(), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16));
    if ($pw === false) throw new MailFehler('Das gespeicherte Passwort ist nicht lesbar. Bitte neu eingeben.', MailFehler::LOGIN);
    return $pw;
}

// ---------- Verbindung ----------
/** @return resource */
function mail_open(string $host, int $port)
{
    // mail_test: unverschlüsselter Testserver, nur für tools/test_mail.py
    $test = cfg('mail_test');
    $s = @stream_socket_client($test ? 'tcp://127.0.0.1:' . $test[$port] : "ssl://$host:$port", $no, $err, 15, STREAM_CLIENT_CONNECT,
        stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]));
    if (!$s) throw new MailFehler("Keine sichere Verbindung zu $host (Port $port). Stimmt der Servername?", MailFehler::KURZ);
    stream_set_timeout($s, 25);
    return $s;
}
function mail_line($s): string
{
    $l = fgets($s, 65536);
    if ($l === false) throw new MailFehler('Der Mailserver hat die Verbindung beendet oder antwortet nicht.', MailFehler::KURZ);
    return $l;
}
function mail_write($s, string $data): void
{
    for ($i = 0, $n = strlen($data); $i < $n; $i += $w) {
        $w = @fwrite($s, substr($data, $i, 8192));
        if (!$w) throw new MailFehler('Die Verbindung zum Mailserver ist abgebrochen.', MailFehler::KURZ);
    }
}

/** IMAP-Befehl senden. @return array{0:string,1:list<string>} Antwortzeilen und Datenblöcke */
function imap_do($s, string $cmd, ?string $data = null): array
{
    static $n = 0;
    $tag = 'v' . ++$n;
    mail_write($s, "$tag $cmd\r\n");
    $out = '';
    $blocks = [];
    while (true) {
        $l = mail_line($s);
        if ($data !== null && str_starts_with($l, '+')) { mail_write($s, "$data\r\n"); $data = null; continue; }
        if (str_starts_with($l, "$tag ")) {
            if (preg_match('/^\S+ OK/i', $l)) return [$out . $l, $blocks];
            throw new MailFehler('Postfach meldet: ' . mb_scrub(mb_substr(trim(substr($l, strlen($tag))), 0, 200)), stripos($l, 'UNAVAILABLE') ? MailFehler::KURZ : MailFehler::ENDE);
        }
        $out .= $l;
        if (preg_match('/\{(\d+)\}\r?\n$/', $l, $m)) {
            for ($b = '', $want = min((int) $m[1], 5_000_000); strlen($b) < $want; $b .= $r) {
                $r = fread($s, min(65536, $want - strlen($b)));
                if ($r === false || $r === '') throw new MailFehler('Die Verbindung zum Mailserver ist abgebrochen.', MailFehler::KURZ);
            }
            $blocks[] = $b;
        }
    }
}
function imap_open_box(array $box)
{
    $pw = mail_dec($box['pw']);
    $s = mail_open($box['host'], 993);
    mail_line($s);
    try { imap_do($s, 'AUTHENTICATE PLAIN', base64_encode("\0{$box['login']}\0$pw")); }
    catch (MailFehler $e) {
        if ($e->getCode() === MailFehler::ENDE) throw new MailFehler('Benutzername oder Passwort stimmt nicht.', MailFehler::LOGIN);
        throw $e;
    }
    return $s;
}
/** @return array{gesendet:?string,spam:?string} Ordnernamen, wie der Server sie nennt */
function imap_folders($s): array
{
    $f = ['gesendet' => null, 'spam' => null];
    $byName = $f;
    preg_match_all('/^\* LIST \(([^)]*)\) (?:"[^"]*"|NIL) "?([^"\r\n]+)"?\r?$/m', imap_do($s, 'LIST "" "*"')[0], $m, PREG_SET_ORDER);
    foreach ($m as [, $flags, $name]) {
        if (stripos($flags, '\Sent') !== false) $f['gesendet'] ??= $name;
        if (stripos($flags, '\Junk') !== false) $f['spam'] ??= $name;
        if (preg_match('/^(INBOX[.\/])?(Sent|Sent Items|Sent Messages|Gesendet)$/i', $name)) $byName['gesendet'] ??= $name;
        if (preg_match('/^(INBOX[.\/])?(Junk|Spam)$/i', $name)) $byName['spam'] ??= $name;
    }
    return ['gesendet' => $f['gesendet'] ?? $byName['gesendet'], 'spam' => $f['spam'] ?? $byName['spam']];
}

function smtp_cmd($s, ?string $cmd): array
{
    if ($cmd !== null) mail_write($s, "$cmd\r\n");
    $all = '';
    do { $l = mail_line($s); $all .= $l; } while (($l[3] ?? '') === '-');
    return [(int) $l, mb_scrub(mb_substr(trim((string) preg_replace('/\s+/', ' ', $all)), 0, 200))];
}
function smtp_expect($s, ?string $cmd, int $code): void
{
    [$c, $txt] = smtp_cmd($s, $cmd);
    if (intdiv($c, 100) !== $code) throw new MailFehler("Mailserver meldet: $txt", $c >= 500 ? MailFehler::ENDE : MailFehler::KURZ);
}
function smtp_open_box(array $box)
{
    $pw = mail_dec($box['pw']);
    $s = mail_open($box['host'], 465);
    smtp_expect($s, null, 2);
    smtp_expect($s, 'EHLO www.vialnote.de', 2);
    try { smtp_expect($s, 'AUTH PLAIN ' . base64_encode("\0{$box['login']}\0$pw"), 2); }
    catch (MailFehler $e) {
        if ($e->getCode() === MailFehler::ENDE) throw new MailFehler('Versand: Benutzername oder Passwort stimmt nicht.', MailFehler::LOGIN);
        throw $e;
    }
    return $s;
}

/** Prüft Lesen und Senden, ohne etwas zu verschicken. */
function mail_test_box(array $box): void
{
    imap_do(imap_open_box($box), 'LOGOUT');
    smtp_cmd(smtp_open_box($box), 'QUIT');
}

// ---------- Mail lesen ----------
function mime_split(string $raw): array
{
    $p = preg_split('/\r?\n\r?\n/', $raw, 2);
    $h = [];
    foreach (explode("\n", str_replace("\r", '', (string) preg_replace('/\r?\n[ \t]+/', ' ', $p[0]))) as $l) {
        if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/', $l, $m)) $h[strtolower($m[1])] ??= $m[2];
    }
    return [$h, $p[1] ?? ''];
}
function mime_words(string $v): string
{
    $d = str_contains($v, '=?') ? @iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : $v; // ungekürzt, falls Umlaute roh im Kopf stehen
    return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', mb_scrub($d === false ? $v : $d)));
}
function mime_param(string $header, string $k): string
{
    if (preg_match('/;\s*' . $k . '\*?=\s*(?:"([^"]*)"|([^;\s]+))/i', $header, $m)) return ($m[1] ?? '') !== '' ? $m[1] : ($m[2] ?? '');
    return '';
}
/** @return array{0:string,1:string} [Name, Adresse] */
function mime_addr(string $v): array
{
    if (preg_match('/^(.*?)<([^<>\s]+@[^<>\s]+)>/', $v, $m)) return [trim(mime_words($m[1]), ' "'), strtolower(mb_scrub($m[2]))];
    return ['', preg_match('/[^\s<>,;"]+@[^\s<>,;"]+/', $v, $m) ? strtolower(mb_scrub($m[0])) : ''];
}
function mime_text(string $html): string
{
    $t = (string) preg_replace(['#<(style|script|title)\b(?:[^<]++|<(?!/\1))*+(?:</\1[^>]*>)?#i', '#\s+#', '#<br\b[^>]*(?:>|\z)|</(p|div|tr|li|h\d|blockquote)\s*>#i'], ['', ' ', "\n"], $html);
    return html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}
/** Sammelt Text, Anhangsnamen, rohes HTML und dessen eingebettete Bilder. Das rohe HTML darf nur durch mail_rahmen() auf eine Seite. */
function mime_walk(string $raw, array &$o, int $tiefe = 0): void
{
    if ($tiefe > 6 || ++$o['teile'] > 60) return;
    [$h, $body] = mime_split($raw);
    $type = $h['content-type'] ?? 'text/plain';
    $kind = strtolower(trim(explode(';', $type)[0]));
    if (str_starts_with($kind, 'multipart/') && ($b = mime_param($type, 'boundary')) !== '') {
        foreach (array_slice(explode("\n--$b", "\n" . $body), 1) as $part) if (!str_starts_with($part, '--')) mime_walk(ltrim($part, "\r\n"), $o, $tiefe + 1);
        return;
    }
    $disp = $h['content-disposition'] ?? '';
    $file = mime_param($disp, 'filename') ?: mime_param($type, 'name');
    if (preg_match('#^image/(png|jpe?g|gif|webp)$#', $kind) && preg_match('/<([^<>]+)>/', $h['content-id'] ?? '', $c) && stripos($h['content-transfer-encoding'] ?? '', 'base64') !== false)
        $o['bilder']['cid:' . $c[1]] = "data:$kind;base64," . preg_replace('#[^A-Za-z0-9+/=]+#', '', $body);
    if ($file !== '' || stripos($disp, 'attachment') === 0 || !in_array($kind, ['text/plain', 'text/html'], true)) {
        if (!str_starts_with($kind, 'message/delivery') && $kind !== 'text/rfc822-headers') $o['anhang'][] = mb_substr(mime_words(preg_match("/^[\w-]*'[\w-]*'(.*)$/", $file, $m) ? rawurldecode($m[1]) : $file) ?: $kind, 0, 120);
        return;
    }
    $enc = strtolower(trim($h['content-transfer-encoding'] ?? ''));
    if ($enc === 'base64') $body = (string) base64_decode($body);
    elseif ($enc === 'quoted-printable') $body = quoted_printable_decode($body);
    $cs = mime_param($type, 'charset') ?: ($kind === 'text/html' && preg_match('/<meta\b[^>]{0,200}?charset\s*=\s*["\']?([\w-]+)/i', $body, $c) ? $c[1] : 'UTF-8');
    if (strcasecmp($cs, 'UTF-8') !== 0) {
        try { $body = mb_convert_encoding($body, 'UTF-8', $cs); }
        catch (ValueError $e) { $body = @iconv($cs, 'UTF-8//IGNORE', $body) ?: mb_convert_encoding($body, 'UTF-8', 'Windows-1252'); }
    }
    $body = mb_scrub($body);
    if ($kind === 'text/html') { $o['html'] .= mime_text($body); $o['roh'] .= $body; } else $o['text'] .= $body;
}
function mail_parse(string $raw): array
{
    [$h] = mime_split($raw);
    $o = ['text' => '', 'html' => '', 'roh' => '', 'bilder' => [], 'anhang' => [], 'teile' => 0];
    mime_walk($raw, $o);
    $text = trim($o['text']) !== '' ? $o['text'] : $o['html'];
    $text = trim((string) preg_replace(["/\r\n?/", '/[\x00-\x08\x0B-\x1F\x7F]/', "/[ \t]+\n/", "/\n{4,}/"], ["\n", '', "\n", "\n\n\n"], $text));
    [$name, $von] = mime_addr($h['from'] ?? '');
    preg_match_all('/<[^<>\s]{1,250}>/', ($h['in-reply-to'] ?? '') . ' ' . ($h['references'] ?? ''), $ref);
    $bounce = stripos($h['content-type'] ?? '', 'multipart/report') === 0 || preg_match('/^(mailer-daemon|postmaster)@/', $von);
    $auto = $bounce || !in_array(strtolower(trim(explode(';', $h['auto-submitted'] ?? 'no')[0])), ['no', ''], true) || isset($h['x-autoreply']) || in_array(strtolower($h['precedence'] ?? ''), ['auto_reply', 'bulk', 'junk'], true);
    return ['html' => strtr($o['roh'], $o['bilder']), 'msgid' => preg_match('/<[^<>\s]{1,250}>/', $h['message-id'] ?? '', $m) ? mb_scrub($m[0]) : '', 'bezug' => array_slice(array_unique(array_map('mb_scrub', $ref[0])), 0, 50),
        'von_name' => mb_substr($name, 0, 150), 'von' => $von, 'an' => mime_addr($h['to'] ?? '')[1], 'antwort_an' => mime_addr($h['reply-to'] ?? '')[1] ?: $von,
        'betreff' => mb_substr(mime_words($h['subject'] ?? ''), 0, 300), 'text' => mb_substr($text, 0, 50000), 'anhang' => implode(', ', array_slice($o['anhang'], 0, 20)), 'auto' => $auto, 'bounce' => (bool) $bounce];
}

// ---------- Kontakte ----------
/** @return array{0:?string,1:?int} Bereich und ID des Kontakts mit dieser Adresse */
function mail_contact(string $addr): array
{
    if ($addr !== '') foreach (MAIL_KONTAKTE as $art => $cols) foreach ($cols as $c) {
        $st = db()->prepare("SELECT id FROM a_$art WHERE lower(trim($c))=? ORDER BY id LIMIT 1");
        $st->execute([$addr]);
        if ($id = $st->fetchColumn()) return [$art, (int) $id];
    }
    return [null, null];
}
/** Status am Kontakt nachziehen. Zusage, Absage und Pausiert setzt nur ein Mensch, sie bleiben stehen. */
function mail_mark(?string $art, ?int $id, bool $antwort, string $zeit): void
{
    if (!in_array($art, ['influencer', 'shops'], true)) return;
    $tag = substr($zeit, 0, 10);
    if ($antwort) db()->prepare("UPDATE a_$art SET status='antwort', naechster_schritt=date('now','localtime'), updated_at=datetime('now') WHERE id=? AND COALESCE(status,'') NOT IN ('antwort','zusage','absage','pausiert')")->execute([$id]);
    else db()->prepare("UPDATE a_$art SET naechster_schritt=CASE WHEN COALESCE(status,'') IN ('','recherche','entwurf','angeschrieben','nachfassen') THEN date(?, '+7 days') ELSE naechster_schritt END,
        status=CASE WHEN COALESCE(status,'') IN ('','recherche','entwurf') THEN 'angeschrieben' ELSE status END, updated_at=datetime('now') WHERE id=? AND COALESCE(letzter_kontakt,'') <= ?")->execute([$tag, $id, $tag]);
    db()->prepare("UPDATE a_$art SET letzter_kontakt=? WHERE id=? AND COALESCE(letzter_kontakt,'') < ?")->execute([$tag, $id, $tag]);
}

// ---------- Abruf ----------
/** Eine geladene Mail ablegen. $richtung ein|aus. */
function mail_store(array $box, string $raw, string $richtung, bool $spam, string $zeit, bool $neu, string $ersatzId): bool
{
    $db = mail_db();
    $m = mail_parse($raw);
    $bezug = null;
    if ($richtung === 'ein') foreach ($m['bezug'] as $id) {
        $st = $db->prepare("SELECT * FROM a_mails WHERE richtung='aus' AND msgid=?");
        $st->execute([$id]);
        if ($bezug = $st->fetch()) break;
    }
    if ($m['bounce'] && !$bezug && preg_match_all('/^Message-ID:\s*(<[^<>\s]+>)/im', $raw, $ids)) foreach ($ids[1] as $id) {
        $st = $db->prepare("SELECT * FROM a_mails WHERE richtung='aus' AND msgid=?");
        $st->execute([$id]);
        if ($bezug = $st->fetch()) break;
    }
    [$art, $kid] = !empty($bezug['k_art']) ? [$bezug['k_art'], (int) $bezug['k_id']] : mail_contact($richtung === 'ein' ? $m['von'] : $m['an']);
    if ($spam && !$art) return false; // aus dem Spam-Ordner nur, was zu einem Kontakt gehört
    $st = $db->prepare('INSERT OR IGNORE INTO a_mails (box, richtung, msgid, bezug, von_name, von, an, antwort_an, betreff, text, anhang, zeit, status, neu, spam, k_art, k_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $st->execute([$box['id'], $richtung, $m['msgid'] ?: $ersatzId, implode(' ', $m['bezug']), $m['von_name'], $m['von'], $m['an'], $m['antwort_an'], $m['betreff'], $m['text'], $m['anhang'], $zeit,
        $richtung === 'aus' ? 'gesendet' : ($m['auto'] ? 'automatisch' : 'eingang'), (int) $neu, (int) $spam, $art, $kid]);
    if (!$st->rowCount()) return false;
    if ($m['bounce'] && $bezug) $db->prepare("UPDATE a_mails SET status='unzustellbar' WHERE id=?")->execute([$bezug['id']]);
    if ($richtung === 'aus') mail_mark($art, $kid, false, $zeit);
    elseif (!$m['auto']) {
        // Als Antwort zählt nur, wer vorher angeschrieben wurde
        $war = $art ? $db->query("SELECT 1 FROM a_mails WHERE richtung='aus' AND status='gesendet' AND k_art=" . $db->quote($art) . " AND k_id=$kid AND zeit <= " . $db->quote($zeit))->fetchColumn() : false;
        if (!$war && in_array($art, ['influencer', 'shops'], true)) $war = (bool) $db->query("SELECT 1 FROM a_$art WHERE id=$kid AND status IN ('angeschrieben','nachfassen') AND COALESCE(letzter_kontakt,'') <= " . $db->quote(substr($zeit, 0, 10)))->fetchColumn();
        if ($war) mail_mark($art, $kid, true, $zeit);
    }
    return true;
}

/** Neue Mails eines Postfachs holen. EXAMINE öffnet nur lesend: im Webmail bleibt alles ungelesen und an seinem Platz.
 * @return array{0:int,1:bool} [neue Mails, alles geholt?] */
function mail_fetch_box(array $box): array
{
    $s = imap_open_box($box);
    $f = imap_folders($s);
    $stand = json_decode($box['stand'], true) ?: [];
    $n = 0;
    $alles = true;
    // Gesendet zuerst, damit Antworten ihre Mail schon finden
    foreach ([[$f['gesendet'], 'aus', false], ['INBOX', 'ein', false], [$f['spam'], 'ein', true]] as [$ordner, $richtung, $spam]) {
        if ($ordner === null) continue;
        $v = preg_match('/UIDVALIDITY (\d+)/i', imap_do($s, 'EXAMINE "' . $ordner . '"')[0], $m) ? $m[1] : '0';
        $last = ($stand[$ordner]['v'] ?? '') === $v ? (int) $stand[$ordner]['u'] : 0;
        $res = imap_do($s, 'UID SEARCH ' . ($last ? 'UID ' . ($last + 1) . ':*' : 'SINCE ' . date('j-M-Y', strtotime('-' . MAIL_ERST_TAGE . ' days'))))[0];
        $uids = preg_match('/^\* SEARCH([ \d]*)/mi', $res, $m) ? array_filter(array_map('intval', explode(' ', $m[1])), fn($u) => $u > $last) : [];
        sort($uids);
        if (count($uids) > 60) $alles = false;
        foreach (array_slice($uids, 0, 60) as $uid) { // Rest beim nächsten Abruf
            try { [$zeile, $blocks] = imap_do($s, "UID FETCH $uid (FLAGS INTERNALDATE BODY.PEEK[]<0." . MAIL_MAX . '>)'); }
            catch (MailFehler $e) { // verweigert der Server genau diese Mail, geht es mit der nächsten weiter
                if ($e->getCode() !== MailFehler::ENDE) throw $e;
                error_log("UID $uid: " . $e->getMessage());
                [$zeile, $blocks] = ['', []];
            }
            if ($blocks) {
                $t = preg_match('/INTERNALDATE "([^"]+)"/i', $zeile, $m) ? strtotime($m[1]) : false;
                $zeit = date('Y-m-d H:i:s', $t ?: time());
                try { $n += (int) mail_store($box, $blocks[0], $richtung, $spam, $zeit, $richtung === 'ein' && stripos($zeile, '\Seen') === false, "<ohne-id.$v.$uid@$ordner>"); }
                catch (PDOException $e) { throw $e; } // Datenbank gesperrt: nicht als gelesen abhaken
                catch (Throwable $e) { error_log("mail $uid: " . $e->getMessage()); } // eine kaputte Mail darf den Abruf nicht aufhalten
            }
            $stand[$ordner] = ['v' => $v, 'u' => $uid];
            mail_db()->prepare('UPDATE a_postfach SET stand=? WHERE id=?')->execute([json_encode($stand, JSON_UNESCAPED_UNICODE), $box['id']]);
        }
    }
    imap_do($s, 'LOGOUT');
    return [$n, $alles];
}

/** Gestaltete Fassung einer eingegangenen Mail, beim ersten Öffnen aus dem Postfach geholt. '' = reiner Text, null = im Postfach nicht (mehr) zu finden. */
function mail_html(array $m, array $box): ?string
{
    $st = mail_db()->prepare('SELECT html FROM a_mail_html WHERE id=?');
    $st->execute([$m['id']]);
    if (($html = $st->fetchColumn()) !== false) return $html;
    if ($box['pause'] || !preg_match('/^<[\x21-\x7E]+>$/', $m['msgid'])) return null; // nur druckbares ASCII darf in den IMAP-Befehl
    try {
        $s = imap_open_box($box);
        $ordner = $m['spam'] ? imap_folders($s)['spam'] : 'INBOX';
        if ($ordner === null) return null;
        imap_do($s, 'EXAMINE "' . $ordner . '"');
        if (!preg_match('/^\* SEARCH (\d+)/mi', imap_do($s, 'UID SEARCH HEADER Message-ID "' . addcslashes($m['msgid'], '"\\') . '"')[0], $u)) return null;
        $neu = mail_parse(imap_do($s, "UID FETCH $u[1] (BODY.PEEK[]<0." . MAIL_HTML_MAX . '>)')[1][0] ?? '');
        if ($neu['von'] !== $m['von']) return null; // fremde Mail mit derselben Kennung
        mail_db()->prepare('INSERT OR REPLACE INTO a_mail_html (id, html) VALUES (?,?)')->execute([$m['id'], $neu['html']]);
        return $neu['html'];
    } catch (MailFehler $e) { error_log("Mail {$m['id']}: " . $e->getMessage()); return null; }
}
/** Lädt die Mail Bilder aus dem Netz? Dann sähe der Absender, dass sie geöffnet wurde. */
function mail_netzbilder(string $html): bool { return (bool) preg_match('~\b(?:src|srcset|background)\s*=\s*["\']?\s*(?:https?:)?//|url\(\s*(?:["\']|&quot;|&#39;)?\s*(?:https?:)?//~i', html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8')); }
/** Fremdes HTML für <iframe sandbox srcdoc>. Schutz: Der Rahmen hat keine Skripte und keine Herkunft (kein Zugriff auf Admin und Sitzung), die CSP hier sperrt alles außer Stilen und Bildern. */
function mail_rahmen(string $html, bool $bilder): string
{
    // link/meta/base der Mail könnten Verbindungen aufbauen oder Regeln ändern, target würde Links im Rahmen öffnen
    $html = (string) preg_replace(['#<(?:link|meta|base)\b[^>]*(?:>|\z)#i', '#(<a(?:rea)?\b[^<>]*?)\starget\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)#i'], ['', '$1'], $html);
    return '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:' . ($bilder ? ' https:; upgrade-insecure-requests' : '')
        . '"><meta name="referrer" content="no-referrer"><meta name="viewport" content="width=device-width,initial-scale=1"><base target="_blank"><style>body{margin:16px;background:#fff;color:#1C2238;font:16px/1.5 -apple-system,\'Segoe UI\',Roboto,Arial,sans-serif;overflow-wrap:break-word}img,table{max-width:100%!important}input,button,select,textarea,video,audio,iframe,object,embed{display:none!important}</style></head>' . $html;
}
/** Text maskieren und Internetadressen anklickbar machen. Links im Rohtext suchen und erst danach maskieren, sonst zerschneidet das Satzzeichen-Ende ein &amp; */
function mail_links(string $t, string $attr): string
{
    return implode('', array_map(function (string $x, int $i) use ($attr): string {
        $x = htmlspecialchars($x, ENT_QUOTES, 'UTF-8');
        return $i % 2 ? "<a href=\"$x\" $attr>$x</a>" : $x;
    }, $p = preg_split('#(https?://[^\s<>"]*[^\s<>".,;:!?)])#', $t, -1, PREG_SPLIT_DELIM_CAPTURE), array_keys($p)));
}

// ---------- Versand ----------
/** HTML-Fassung: gleicher Wortlaut wie die Textfassung, dazu Logo und abgesetzte Signatur. Bewusst schlicht, damit es ein persönlicher Brief bleibt.
 *  $knoepfe (Tester-Mails): Endet ein nummerierter Schritt mit einem Link, wird daraus ein Knopf, der Link steht klein darunter. */
function mail_brief(string $text, bool $knoepfe = false): string
{
    $font = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Arial,sans-serif";
    $w = fn(string $t) => nl2br(mail_links(trim($t), 'style="color:#2F66F0"'));
    $text = mb_scrub($text, 'UTF-8');
    // Eingerückter Hinweis in Klammern unter einem Schritt gehört zum Schritt, also vor dessen Knopf
    if ($knoepfe) $text = (string) preg_replace('#^(\d+\.\s.*?):?[ \t]*(https?://\S+)\n[ \t]+(\(.*\))[ \t]*$#mu', '$1 $3: $2', $text);
    $t = explode("\n-- \n", $text);
    $sig = count($t) > 1 ? $w((string) array_pop($t)) : '';
    $body = implode("<br />\n", array_map(function (string $z) use ($w, $knoepfe, $font): string {
        if (!$knoepfe || !preg_match('#^(\d+\.\s.*?[^\s(:]):?\s+(https?://[^\s<>"]*[^\s<>".,;:!?)])[.,;:!?)]*$#u', trim($z), $m)) return $w($z);
        $u = htmlspecialchars($m[2], ENT_QUOTES, 'UTF-8');
        $name = ['apps.apple.com' => 'TestFlight laden', 'testflight.apple.com' => 'Vialnote in TestFlight öffnen', 'groups.google.com' => 'Testgruppe beitreten', 'play.google.com' => 'Bei Google Play öffnen'][parse_url($m[2], PHP_URL_HOST)] ?? 'Link öffnen';
        return htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . "<table role=\"presentation\" cellpadding=\"0\" cellspacing=\"0\" border=\"0\" style=\"margin:10px 0 6px\"><tr><td bgcolor=\"#2F66F0\" style=\"border-radius:999px;background:#2F66F0\">"
            . "<a href=\"$u\" style=\"display:inline-block;padding:12px 24px;$font;font-size:16px;font-weight:700;color:#FFFFFF;text-decoration:none;border-radius:999px\">$name</a></td></tr></table>"
            . "<span style=\"display:block;padding-bottom:10px;font-size:13px;line-height:1.5;color:#636A88\">Knopf geht nicht? <a href=\"$u\" style=\"color:#636A88;word-break:break-all\">$u</a></span>";
    }, explode("\n", trim(implode("\n-- \n", $t)))));
    $body = str_replace("</span><br />\n", "</span>\n", $body); // der Knopf-Block bringt seinen Abstand selbst mit
    $sig = $sig === '' ? '' : "<tr><td style=\"padding:0 28px\"><div style=\"border-top:1px solid #E3E7F2;font-size:0;line-height:0\">&nbsp;</div></td></tr><tr><td style=\"padding:16px 28px 26px;$font;font-size:13px;line-height:1.6;color:#636A88;word-break:break-word\">$sig</td></tr>";
    return <<<HTML
<!doctype html>
<html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background:#F1F4FA">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#F1F4FA"><tr><td align="center" style="padding:20px 10px">
<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#FFFFFF" style="max-width:600px;border-radius:18px;overflow:hidden">
<tr><td style="padding:22px 28px 4px"><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>
<td style="padding-right:13px"><img src="cid:logo@vialnote" width="52" height="52" alt="" style="display:block;width:52px;height:52px;border:0;border-radius:13px"></td>
<td style="$font;font-size:20px;line-height:1.25;font-weight:700;color:#0B0F22">Vialnote<div style="font-size:13px;font-weight:400;color:#636A88">Dein digitales Vial-Tagebuch</div></td></tr></table></td></tr>
<tr><td style="padding:18px 28px 26px;$font;font-size:16px;line-height:1.6;color:#1C2238;word-break:break-word">$body</td></tr>
$sig</table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr></table></body></html>
HTML;
}

function mail_build(array $box, array $m): string
{
    $text = str_replace("\r", '', (string) $m['text']);
    $teil = fn(string $kopf, string $inhalt) => "$kopf\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($inhalt));
    [$a, $r] = ['a' . bin2hex(random_bytes(12)), 'r' . bin2hex(random_bytes(12))];
    // Logo hängt in der Mail statt im Netz: Es erscheint sofort, und wir erfahren nicht, wer die Mail öffnet
    $logo = (string) file_get_contents(dirname(__DIR__) . '/web/admin/icon-192.png');
    $w = fn(string $v) => mb_encode_mimeheader(trim((string) preg_replace('/[\r\n\0]+/', ' ', $v)), 'UTF-8', 'B', "\r\n");
    $bezug = trim((string) $m['bezug']);
    return implode("\r\n", array_filter([
        'Date: ' . date('r'), 'From: ' . ($box['name'] ? implode("\r\n ", array_map(fn($x) => '=?UTF-8?B?' . base64_encode($x) . '?=', mb_str_split($box['name'], 10))) . ' ' : '') . "<{$box['email']}>", "To: <{$m['an']}>",
        'Subject: ' . $w((string) $m['betreff']), "Message-ID: {$m['msgid']}",
        $bezug !== '' ? 'In-Reply-To: ' . substr($bezug, (int) strrpos(' ' . $bezug, ' ')) : '', $bezug !== '' ? 'References: ' . str_replace(' ', "\r\n ", $bezug) : '',
        'MIME-Version: 1.0', "Content-Type: multipart/alternative; boundary=\"$a\"",
    ])) . "\r\n\r\n--$a\r\n" . $teil('Content-Type: text/plain; charset=UTF-8', str_replace("\n", "\r\n", $text))
        . "--$a\r\nContent-Type: multipart/related; type=\"text/html\"; boundary=\"$r\"\r\n\r\n--$r\r\n" . $teil('Content-Type: text/html; charset=UTF-8', mail_brief($text, ($m['k_art'] ?? '') === 'testers'))
        . "--$r\r\n" . $teil("Content-Type: image/png\r\nContent-ID: <logo@vialnote>\r\nContent-Disposition: inline; filename=\"vialnote.png\"", $logo) . "--$r--\r\n--$a--\r\n";
}

/** Mail vormerken. $wann leer = sofort fällig. $nonce verhindert Doppelklicks. @return int ID oder 0, wenn dieses Formular schon abgeschickt wurde */
function mail_queue(array $box, string $an, string $betreff, string $text, string $bezug, ?string $art, ?int $kid, string $wann, string $nonce): int
{
    $db = mail_db();
    $ks = in_array($art, ['influencer', 'shops'], true) ? (string) $db->query("SELECT status FROM a_$art WHERE id=" . (int) $kid)->fetchColumn() : null;
    $st = $db->prepare("INSERT OR IGNORE INTO a_mails (box, richtung, msgid, bezug, von, von_name, an, betreff, text, zeit, status, k_art, k_id, k_status, nonce) VALUES (?,'aus',?,?,?,?,?,?,?,?,'geplant',?,?,?,?)");
    $st->execute([$box['id'], '<' . bin2hex(random_bytes(16)) . '@' . explode('@', $box['email'])[1] . '>', $bezug, $box['email'], $box['name'], $an, $betreff, $text, $wann ?: date('Y-m-d H:i:s'), $art, $kid, $ks, $nonce]);
    return $st->rowCount() ? (int) $db->lastInsertId() : 0;
}

/** Eine vorgemerkte Mail senden. Der Wechsel geplant -> sendet gelingt nur einem Aufruf, danach wird nie von selbst wiederholt. */
function mail_send(int $id): string
{
    $db = mail_db();
    ignore_user_abort(true);
    $end = function (string $status, string $fehler) use ($db, $id): string {
        $db->prepare('UPDATE a_mails SET status=?, fehler=? WHERE id=?')->execute([$status, $fehler, $id]);
        return $fehler;
    };
    $st = $db->prepare("UPDATE a_mails SET status='sendet', claimed=?, fehler=NULL WHERE id=? AND status='geplant'");
    $st->execute([time(), $id]);
    if (!$st->rowCount()) return 'Diese Mail ist schon verschickt oder nicht mehr geplant.';
    $m = $db->query("SELECT * FROM a_mails WHERE id=$id")->fetch();
    $box = $db->query('SELECT * FROM a_postfach WHERE id=' . (int) $m['box'])->fetch();
    if (!$box) return $end('fehler', 'Das Postfach gibt es nicht mehr.');
    if (in_array($m['k_art'], ['influencer', 'shops'], true)) {
        $jetzt = $db->query("SELECT status FROM a_{$m['k_art']} WHERE id=" . (int) $m['k_id'])->fetch();
        if (!$jetzt) return $end('gestoppt', 'Nicht gesendet: Der Kontakt wurde gelöscht.');
        if ((string) $jetzt['status'] !== (string) $m['k_status'] && in_array($jetzt['status'], ['antwort', 'zusage', 'absage', 'pausiert'], true)) return $end('gestoppt', 'Nicht gesendet: Der Kontakt steht inzwischen auf „' . $jetzt['status'] . '“.');
    }
    if ($m['zeit'] < date('Y-m-d H:i:s', time() - MAIL_SPAET_STD * 3600)) return $end('fehler', 'Nicht gesendet: Der geplante Zeitpunkt ist über ' . MAIL_SPAET_STD . ' Stunden her.' . ($box['fehler'] ? ' Zuletzt: ' . $box['fehler'] : ''));
    $raw = mail_build($box, $m);
    $daten = false;
    try {
        if ($box['pause']) throw new MailFehler((string) $box['fehler'], MailFehler::KURZ);
        $s = smtp_open_box($box);
        smtp_expect($s, "MAIL FROM:<{$box['email']}>", 2);
        smtp_expect($s, "RCPT TO:<{$m['an']}>", 2);
        smtp_expect($s, 'DATA', 3);
        $daten = true;
        mail_write($s, $raw);
        [$c, $txt] = smtp_cmd($s, '.');
        if (intdiv($c, 100) !== 2) { $daten = false; throw new MailFehler("Mailserver meldet: $txt", $c >= 500 ? MailFehler::ENDE : MailFehler::KURZ); }
    } catch (MailFehler $e) {
        if ($daten) return $end('unklar', 'Die Verbindung brach beim Senden ab. Die Mail kann angekommen sein. Bitte erst im Postfach und beim Empfänger prüfen, sie wird nicht von selbst wiederholt.');
        if ($e->getCode() === MailFehler::LOGIN) mail_box_error($box, $e);
        if ($e->getCode() === MailFehler::ENDE) return $end('fehler', 'Nicht gesendet. ' . $e->getMessage());
        return $end('geplant', 'Noch nicht gesendet, der Server versucht es alle 5 Minuten weiter. ' . $e->getMessage());
    }
    $zeit = date('Y-m-d H:i:s');
    $db->prepare("UPDATE a_mails SET status='gesendet', zeit=?, fehler=NULL WHERE id=?")->execute([$zeit, $id]);
    mail_mark($m['k_art'], (int) $m['k_id'], false, $zeit);
    try {
        @fwrite($s, "QUIT\r\n");
        $i = imap_open_box($box);
        imap_do($i, 'APPEND "' . (imap_folders($i)['gesendet'] ?? 'Sent') . '" (\Seen) {' . strlen($raw) . '}', $raw);
        imap_do($i, 'LOGOUT');
    } catch (MailFehler $e) {
        $db->prepare('UPDATE a_mails SET fehler=? WHERE id=?')->execute(['Gesendet, aber nicht im Ordner „Gesendet“ des Postfachs abgelegt.', $id]);
    }
    return '';
}

/** Nach falscher Anmeldung pausiert das Postfach, sonst sperrt der Mailserver unseren Webserver aus. */
function mail_box_error(array $box, MailFehler $e): void
{
    mail_db()->prepare('UPDATE a_postfach SET fehler=?, pause=CASE WHEN ? THEN 1 ELSE pause END WHERE id=?')->execute([$e->getMessage(), (int) ($e->getCode() === MailFehler::LOGIN), $box['id']]);
}

/** Fällige Mails senden, dann alle Postfächer abrufen. */
function mail_run(): string
{
    $db = mail_db();
    if (!$db->query('SELECT 1 FROM a_postfach')->fetchColumn()) return 'Mail: kein Postfach';
    $lock = fopen(dirname((string) cfg('db_path')) . '/mail.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return 'Mail: läuft schon';
    set_time_limit(280);
    ig_set('mail_last_run', (string) time());
    $db->prepare("UPDATE a_mails SET status='unklar', fehler='Der Versand wurde unterbrochen. Die Mail kann angekommen sein, bitte prüfen.' WHERE status='sendet' AND claimed < ?")->execute([time() - 600]);
    // Erst abrufen: Wer nach dem Planen geantwortet hat, bekommt die Mail nicht mehr. Ohne vollständigen Abruf wartet sie.
    $n = 0;
    $frei = [0];
    foreach ($db->query('SELECT * FROM a_postfach WHERE pause=0')->fetchAll() as $box) {
        try {
            [$neu, $alles] = mail_fetch_box($box);
            $n += $neu;
            if ($alles) $frei[] = (int) $box['id'];
            $db->prepare('UPDATE a_postfach SET geprueft=?, fehler=NULL WHERE id=?')->execute([date('Y-m-d H:i:s'), $box['id']]);
        } catch (MailFehler $e) { mail_box_error($box, $e); }
    }
    $st = $db->prepare("SELECT id FROM a_mails WHERE status='geplant' AND zeit <= ? AND (zeit < ? OR box IN (" . implode(',', $frei) . ')) ORDER BY zeit LIMIT 20');
    $st->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s', time() - MAIL_SPAET_STD * 3600)]);
    $g = 0;
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $g += (int) (mail_send((int) $id) === '');
    return "Mail: $n neu, $g gesendet";
}
