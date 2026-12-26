<?php
declare(strict_types=1);
// Instagram: freigegebene Beiträge aus dem Redaktionsplan zur geplanten Zeit posten.
// Instagram API mit Instagram-Login (graph.instagram.com, keine Facebook-Seite nötig). Läuft aus
// /api/ig.php (Cron) und nebenbei beim Öffnen des Dashboards. Braucht nur lib.php (db, cfg).

// Zwei Anmeldearten: Instagram-Login-Token (graph.instagram.com) oder System-User-Token aus "Unified Login" mit Business-Portfolio (graph.facebook.com).
const IG_API = 'https://graph.instagram.com/v27.0/';
const IG_API_FB = 'https://graph.facebook.com/v27.0/';
const IG_LATE_HOURS = 12;          // später als das wird nicht mehr gepostet (z. B. Cron war aus)
const IG_MEDIA_DIR = '/media/ig/'; // unter web/, öffentlich erreichbar (Instagram lädt die Datei per URL)

function ig_get(string $k): string
{
    $db = db();
    $db->exec('CREATE TABLE IF NOT EXISTS a_settings (k TEXT PRIMARY KEY, v TEXT)');
    $st = $db->prepare('SELECT v FROM a_settings WHERE k=?');
    $st->execute([$k]);
    return (string) $st->fetchColumn();
}

function ig_set(string $k, string $v): void
{
    $db = db();
    $db->exec('CREATE TABLE IF NOT EXISTS a_settings (k TEXT PRIMARY KEY, v TEXT)');
    if ($v === '') $db->prepare('DELETE FROM a_settings WHERE k=?')->execute([$k]);
    else $db->prepare('INSERT OR REPLACE INTO a_settings (k, v) VALUES (?, ?)')->execute([$k, $v]);
}

function ig_log(string $msg): void
{
    $log = json_decode(ig_get('ig_log'), true) ?: [];
    array_unshift($log, [date('Y-m-d H:i'), mb_substr($msg, 0, 400)]);
    ig_set('ig_log', json_encode(array_slice($log, 0, 30), JSON_UNESCAPED_UNICODE));
}

/** Spalten, die nur der Poster nutzt (nicht im Formular). */
function ig_cols(): void
{
    static $done = false;
    if ($done) return;
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS a_content (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT)");
    $have = array_column($db->query('PRAGMA table_info(a_content)')->fetchAll(), 'name');
    foreach (['datum', 'uhrzeit', 'kanal', 'format', 'titel', 'text', 'status', 'link', 'medien', 'ki', 'ig_container', 'ig_container_at', 'ig_media_id', 'ig_published_at', 'ig_error', 'ig_tries', 'ig_lock'] as $c) {
        if (!in_array($c, $have, true)) $db->exec("ALTER TABLE a_content ADD COLUMN $c " . (in_array($c, ['ig_tries', 'ig_lock'], true) ? 'INTEGER' : 'TEXT'));
    }
    $done = true;
}

/** @return array decoded JSON or ['error' => text] */
function ig_call(string $method, string $path, array $params = [], ?string $token = null): array
{
    $token ??= ig_get('ig_token');
    if ($token === '') return ['error' => 'Instagram ist nicht verbunden.'];
    $base = (string) (cfg('ig_api_base') ?: (ig_get('ig_host') === 'facebook' ? IG_API_FB : IG_API)); // ig_api_base nur für lokale Tests
    $url = str_starts_with($path, 'https://') ? $path : $base . ltrim($path, '/');
    $ch = curl_init();
    $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token]];
    if ($method === 'POST') { $opt[CURLOPT_POST] = true; $opt[CURLOPT_POSTFIELDS] = http_build_query($params); $opt[CURLOPT_URL] = $url; }
    else $opt[CURLOPT_URL] = $url . ($params ? (str_contains($url, '?') ? '&' : '?') . http_build_query($params) : '');
    curl_setopt_array($ch, $opt);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) return ['error' => 'Keine Verbindung zu Instagram: ' . $err];
    $j = json_decode((string) $raw, true);
    if (!is_array($j)) return ['error' => "Instagram antwortet unerwartet (HTTP $code)."];
    if (isset($j['error'])) {
        $e = $j['error'];
        return ['error' => is_array($e) ? trim(($e['error_user_msg'] ?? '') ?: ($e['message'] ?? 'Fehler')) . (isset($e['code']) ? ' (Code ' . $e['code'] . ')' : '') : (string) $e];
    }
    return $j;
}

/** Token prüfen und speichern. */
function ig_connect(string $token): array
{
    $old = ig_get('ig_host');
    ig_set('ig_host', 'instagram');
    $me = ig_call('GET', 'me', ['fields' => 'user_id,username'], $token);
    if (isset($me['error'])) { // kein Instagram-Login-Token: als System-User-Token (Unified Login) versuchen
        ig_set('ig_host', 'facebook');
        $acc = ig_call('GET', 'me/assigned_instagram_accounts', ['fields' => 'id,username'], $token);
        if (isset($acc['error'])) { ig_set('ig_host', $old); return $me; }
        $list = $acc['data'] ?? [];
        $pick = array_values(array_filter($list, fn($a) => ($a['username'] ?? '') === 'vialnote.app')) ?: $list;
        if (!$pick) { ig_set('ig_host', $old); return ['error' => 'Der Schlüssel hat Zugriff auf kein Instagram-Konto. In Meta beim Erzeugen @vialnote.app auswählen.']; }
        $me = ['user_id' => $pick[0]['id'], 'username' => $pick[0]['username'] ?? ''];
    }
    $uid = (string) ($me['user_id'] ?? $me['id'] ?? '');
    if ($uid === '') return ['error' => 'Instagram hat keine Konto-ID geliefert.'];
    ig_set('ig_token', $token);
    ig_set('ig_user_id', $uid);
    ig_set('ig_username', (string) ($me['username'] ?? ''));
    ig_set('ig_token_at', (string) time());
    ig_log('Verbunden mit @' . ($me['username'] ?? '?'));
    return ['ok' => true, 'username' => $me['username'] ?? ''];
}

/** Langlebige Tokens gelten 60 Tage; wöchentlich verlängern (geht erst ab 24 h Alter). */
function ig_refresh(): void
{
    $at = (int) ig_get('ig_token_at');
    if (ig_get('ig_token') === '' || ig_get('ig_host') === 'facebook' || $at > time() - 7 * 86400) return; // System-User-Tokens laufen je nach Meta-Konfiguration nicht ab
    $r = ig_call('GET', 'https://graph.instagram.com/refresh_access_token', ['grant_type' => 'ig_refresh_token', 'access_token' => ig_get('ig_token')]);
    if (!empty($r['access_token'])) { ig_set('ig_token', (string) $r['access_token']); ig_set('ig_token_at', (string) time()); ig_log('Zugang automatisch verlängert.'); }
    else { ig_set('ig_token_at', (string) ($at + 86400)); ig_log('Zugang verlängern fehlgeschlagen: ' . ($r['error'] ?? '?')); } // morgen erneut
}

function ig_urls(?string $medien): array
{
    return array_values(array_filter(array_map('trim', preg_split('/\R/', (string) $medien)), fn($u) => $u !== ''));
}

function ig_is_video(string $url): bool { return (bool) preg_match('/\.(mp4|mov)(\?|$)/i', $url); }

/** Was einem Beitrag zur Freigabe fehlt (leer = ok). */
function ig_check(array $r): array
{
    $miss = [];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r['datum'])) $miss[] = 'Datum';
    if (!preg_match('/^\d{2}:\d{2}$/', (string) $r['uhrzeit'])) $miss[] = 'Uhrzeit';
    if (trim((string) $r['text']) === '') $miss[] = 'Caption';
    elseif (mb_strlen((string) $r['text']) > 2200) $miss[] = 'kürzere Caption (max. 2.200 Zeichen)';
    elseif (substr_count((string) $r['text'], '#') > 30) $miss[] = 'weniger Hashtags (max. 30)';
    $urls = ig_urls($r['medien'] ?? '');
    if (!$urls) $miss[] = 'Medien (Bild oder Video)';
    foreach ($urls as $u) {
        if (!preg_match('#^https://\S+$#', $u)) { $miss[] = 'Medien-Links mit https://'; break; }
        if (!ig_is_video($u) && !preg_match('/\.jpe?g(\?|$)/i', $u)) { $miss[] = 'Bilder als JPG (Instagram nimmt kein PNG)'; break; }
    }
    if (count($urls) > 10) $miss[] = 'höchstens 10 Medien';
    if (($r['format'] ?? '') === 'reel' && (count($urls) !== 1 || !ig_is_video($urls[0]))) $miss[] = 'Reel braucht genau ein Video (MP4)';
    if (($r['format'] ?? '') === 'story') $miss[] = 'anderes Format (Storys werden nicht automatisch gepostet)';
    if (count($urls) > 1 && array_filter($urls, 'ig_is_video')) $miss[] = 'Karussell nur mit Bildern';
    if (!$miss && $r['datum'] . ' ' . $r['uhrzeit'] < date('Y-m-d H:i', time() - IG_LATE_HOURS * 3600) && empty($r['ig_container'])) $miss[] = 'ein Datum in der Zukunft'; // shortcut: Video im Karussell bräuchte Status-Abfrage je Teil; bauen, wenn gewünscht
    return $miss;
}

function ig_fail(int $id, string $msg): void
{
    db()->prepare("UPDATE a_content SET status='fehler', ig_error=?, ig_lock=NULL, updated_at=datetime('now') WHERE id=?")->execute([$msg, $id]);
    ig_log("Beitrag #$id: $msg");
}

/** Einen fälligen Beitrag weiterbringen. Gibt eine kurze Meldung zurück. */
function ig_run(): string
{
    ig_cols();
    if (ig_get('ig_token') === '' || ig_get('ig_user_id') === '') return 'nicht verbunden';
    ig_set('ig_last_run', (string) time());
    ig_refresh();
    if (ig_get('ig_paused') === '1') return 'pausiert';
    $db = db();
    $uid = ig_get('ig_user_id');
    $now = date('Y-m-d H:i');
    $rows = $db->query("SELECT * FROM a_content WHERE kanal='instagram' AND status='freigegeben' AND ig_media_id IS NULL AND datum IS NOT NULL AND uhrzeit IS NOT NULL ORDER BY datum, uhrzeit, id")->fetchAll();
    $max = max(1, (int) (ig_get('ig_daily_max') ?: 2));
    $done24 = (int) $db->query("SELECT COUNT(*) FROM a_content WHERE ig_published_at > datetime('now','-1 day')")->fetchColumn();
    foreach ($rows as $r) {
        $when = $r['datum'] . ' ' . $r['uhrzeit'];
        if ($when > $now) continue;
        $id = (int) $r['id'];
        if (strtotime($when) < time() - IG_LATE_HOURS * 3600 && !$r['ig_container']) { ig_fail($id, 'Zeitpunkt verpasst (über ' . IG_LATE_HOURS . ' Std. zu spät). Neues Datum setzen und wieder freigeben.'); continue; }
        if ($miss = ig_check($r)) { ig_fail($id, 'Nicht postbar, es braucht noch: ' . implode(', ', $miss)); continue; }
        if (!$r['ig_container'] && $done24 >= $max) return "Tageslimit erreicht ($max pro 24 Std.), nächster Versuch später";
        // Sperre, damit Cron und Dashboard nicht gleichzeitig posten
        $lock = $db->prepare('UPDATE a_content SET ig_lock=? WHERE id=? AND (ig_lock IS NULL OR ig_lock < ?)');
        $lock->execute([time(), $id, time() - 300]);
        if (!$lock->rowCount()) return 'läuft gerade';
        return ig_step($r, $uid);
    }
    return 'nichts fällig';
}

function ig_step(array $r, string $uid): string
{
    $db = db();
    $id = (int) $r['id'];
    $urls = ig_urls($r['medien']);
    $container = (string) $r['ig_container'];
    if ($container === '') {
        $caption = (string) $r['text'];
        $ai = ($r['ki'] ?? '') === '1' ? ['is_ai_generated' => 'true'] : []; // KI-Etikett; auf Karussell-Teilen lehnt Instagram es ab
        if (count($urls) > 1) {
            $kids = [];
            foreach ($urls as $u) {
                $c = ig_call('POST', "$uid/media", ['image_url' => $u, 'is_carousel_item' => 'true']);
                if (isset($c['error'])) return ig_retry($r, 'Bild ' . (count($kids) + 1) . ': ' . $c['error']);
                if (empty($c['id'])) return ig_retry($r, 'Instagram hat keine ID geliefert.');
                $kids[] = $c['id'];
            }
            $c = ig_call('POST', "$uid/media", ['media_type' => 'CAROUSEL', 'children' => implode(',', $kids), 'caption' => $caption] + $ai);
        } elseif (ig_is_video($urls[0])) {
            $c = ig_call('POST', "$uid/media", ['media_type' => 'REELS', 'video_url' => $urls[0], 'caption' => $caption, 'share_to_feed' => 'true'] + $ai);
        } else {
            $c = ig_call('POST', "$uid/media", ['image_url' => $urls[0], 'caption' => $caption] + $ai);
        }
        if (isset($c['error']) || empty($c['id'])) return ig_retry($r, $c['error'] ?? 'Instagram hat keine ID geliefert.');
        $container = (string) $c['id'];
        $db->prepare("UPDATE a_content SET ig_container=?, ig_container_at=datetime('now') WHERE id=?")->execute([$container, $id]);
        $r['ig_container_at'] = gmdate('Y-m-d H:i:s');
    }
    $s = ig_call('GET', $container, ['fields' => 'status_code,status']);
    if (isset($s['error'])) return ig_retry($r, $s['error']);
    $code = (string) ($s['status_code'] ?? '');
    if ($code === 'IN_PROGRESS') {
        if (strtotime($r['ig_container_at'] . ' UTC') < time() - 1800) { ig_fail($id, 'Instagram verarbeitet das Video seit über 30 Min. nicht. Video prüfen (MP4, H.264, 9:16, 3–90 s).'); return 'Fehler'; }
        $db->prepare('UPDATE a_content SET ig_lock=NULL WHERE id=?')->execute([$id]);
        return "Beitrag #$id: Instagram verarbeitet noch";
    }
    if ($code === 'PUBLISHED') { // schon draußen (z. B. Antwort beim letzten Mal verloren): nicht noch einmal posten
        $db->prepare("UPDATE a_content SET status='veroeffentlicht', ig_media_id=?, ig_published_at=datetime('now'), ig_error=NULL, ig_lock=NULL, updated_at=datetime('now') WHERE id=?")->execute(['container:' . $container, $id]);
        ig_log("Beitrag #$id war schon gepostet.");
        return "Beitrag #$id war schon gepostet";
    }
    if ($code !== 'FINISHED') {
        $db->prepare('UPDATE a_content SET ig_container=NULL WHERE id=?')->execute([$id]);
        ig_fail($id, 'Instagram lehnt die Datei ab (' . ($code ?: '?') . ($s['status'] ?? '' ? ': ' . $s['status'] : '') . ').');
        return 'Fehler';
    }
    $p = ig_call('POST', "$uid/media_publish", ['creation_id' => $container]);
    if (isset($p['error']) || empty($p['id'])) return ig_retry($r, $p['error'] ?? 'Instagram hat keine ID geliefert.');
    $mid = (string) $p['id'];
    $link = (string) (ig_call('GET', $mid, ['fields' => 'permalink'])['permalink'] ?? '');
    $db->prepare("UPDATE a_content SET status='veroeffentlicht', ig_media_id=?, ig_published_at=datetime('now'), link=COALESCE(NULLIF(?, ''), link), ig_error=NULL, ig_lock=NULL, updated_at=datetime('now') WHERE id=?")
        ->execute([$mid, $link, $id]);
    ig_log("Beitrag #$id gepostet: " . ($r['titel'] ?: '(ohne Titel)') . ($link ? " $link" : ''));
    return "Beitrag #$id gepostet";
}

/** Fehler bei Instagram: bis zu 3 Versuche (alle paar Minuten), dann Status Fehler. */
function ig_retry(array $r, string $msg): string
{
    $id = (int) $r['id'];
    $tries = (int) $r['ig_tries'] + 1;
    if ($tries >= 3) { ig_fail($id, $msg); return 'Fehler'; }
    db()->prepare('UPDATE a_content SET ig_tries=?, ig_error=?, ig_lock=NULL WHERE id=?')->execute([$tries, $msg, $id]);
    ig_log("Beitrag #$id, Versuch $tries: $msg");
    return "Beitrag #$id: Versuch $tries fehlgeschlagen";
}

/**
 * Datei in Teilen empfangen (Webspace-Grenze für eine Anfrage ~1 MB). Teile werden an private/data/upload-<id>.part
 * angehängt; beim letzten Teil wird geprüft, PNG zu JPG umgewandelt und nach web/media/ig/ verschoben.
 * @return array ['ok'=>true,'url'=>...] | ['ok'=>true,'next'=>offset] | ['ok'=>false,'error'=>...]
 */
function ig_upload_chunk(string $uploadId, string $name, int $offset, bool $final, string $data): array
{
    if (!preg_match('/^[a-f0-9]{16,40}$/', $uploadId)) return ['ok' => false, 'error' => 'bad_id'];
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'mp4', 'mov'], true)) return ['ok' => false, 'error' => 'Nur JPG, PNG, MP4 oder MOV.'];
    $dir = dirname((string) cfg('db_path'));
    $part = "$dir/upload-$uploadId.part";
    foreach (glob("$dir/upload-*.part") ?: [] as $old) if (filemtime($old) < time() - 86400) @unlink($old);
    $fh = fopen($part, 'c+');
    if (!$fh || !flock($fh, LOCK_EX)) return ['ok' => false, 'error' => 'Speichern nicht möglich.'];
    $size = (int) fstat($fh)['size'];
    if ($offset !== $size) { fclose($fh); return ['ok' => false, 'error' => 'offset', 'next' => $size]; }
    if ($size + strlen($data) > 300 * 1024 * 1024) { fclose($fh); @unlink($part); return ['ok' => false, 'error' => 'Datei zu groß (max. 300 MB).']; }
    fseek($fh, 0, SEEK_END);
    fwrite($fh, $data);
    fflush($fh);
    fclose($fh);
    if (!$final) return ['ok' => true, 'next' => $size + strlen($data)];

    $head = (string) file_get_contents($part, false, null, 0, 16);
    $kind = str_starts_with($head, "\xFF\xD8\xFF") ? 'jpg' : (str_starts_with($head, "\x89PNG") ? 'png' : (substr($head, 4, 4) === 'ftyp' ? 'video' : ''));
    if ($kind === '' || ($kind === 'video') !== in_array($ext, ['mp4', 'mov'], true)) { @unlink($part); return ['ok' => false, 'error' => 'Dateiinhalt passt nicht zur Endung.']; }
    $web = dirname(__DIR__) . '/web';
    if (!is_dir($web . IG_MEDIA_DIR)) mkdir($web . IG_MEDIA_DIR, 0755, true);
    $base = date('Ymd') . '-' . substr($uploadId, 0, 10) . '-' . (preg_replace('/[^a-z0-9]+/', '-', strtolower(pathinfo($name, PATHINFO_FILENAME))) ?: 'datei');
    $base = substr(trim($base, '-'), 0, 80);
    if ($kind === 'png') {
        if (!function_exists('imagecreatefrompng')) { @unlink($part); return ['ok' => false, 'error' => 'Der Server kann PNG nicht umwandeln. Bitte als JPG hochladen.']; }
        $im = @imagecreatefrompng($part);
        if (!$im) { @unlink($part); return ['ok' => false, 'error' => 'PNG kann nicht gelesen werden.']; }
        $bg = imagecreatetruecolor(imagesx($im), imagesy($im)); // Transparenz auf Weiß, JPG kennt keine
        imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255));
        imagecopy($bg, $im, 0, 0, 0, 0, imagesx($im), imagesy($im));
        $okJpg = imagejpeg($bg, $web . IG_MEDIA_DIR . "$base.jpg", 92);
        @unlink($part);
        if (!$okJpg) return ['ok' => false, 'error' => 'Bild konnte nicht gespeichert werden.'];
        $file = "$base.jpg";
    } else {
        $file = $base . '.' . ($kind === 'jpg' ? 'jpg' : $ext);
        if (!rename($part, $web . IG_MEDIA_DIR . $file)) { @unlink($part); return ['ok' => false, 'error' => 'Datei konnte nicht gespeichert werden.']; }
    }
    @chmod($web . IG_MEDIA_DIR . $file, 0644);
    return ['ok' => true, 'url' => rtrim((string) (cfg('ig_public_base') ?: 'https://www.vialnote.de'), '/') . IG_MEDIA_DIR . $file];
}

/** URL an die Medien eines Beitrags anhängen. Freigegebene oder gepostete Beiträge bleiben unverändert (Freigabe gilt für das, was Ceto gesehen hat). */
function ig_attach(int $id, string $url): bool
{
    ig_cols();
    $st = db()->prepare("UPDATE a_content SET medien=TRIM(COALESCE(medien,'') || CHAR(10) || ?, CHAR(10)), updated_at=datetime('now') WHERE id=? AND COALESCE(status,'') NOT IN ('freigegeben','veroeffentlicht')");
    $st->execute([$url, $id]);
    return $st->rowCount() > 0;
}
