<?php
declare(strict_types=1);
require __DIR__ . '/../../private/admin_boot.php';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_POST['action'] ?? '');

// ---------- Login ----------
if (!logged_in()) {
    $error = '';
    if ($method === 'POST' && $action === 'login') {
        $ip = ip_hash();
        $st = $db->prepare("SELECT COUNT(*) FROM admin_logins WHERE ip_hash=? AND ok=0 AND created_at > datetime('now','-1 hour')");
        $st->execute([$ip]);
        if ((int) $st->fetchColumn() >= 8) {
            $error = 'Zu viele Fehlversuche. Bitte in einer Stunde erneut versuchen.';
        } elseif (check_password((string) ($_POST['password'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION = ['ok' => 1, 't' => time(), 'csrf' => bin2hex(random_bytes(16))];
            $db->prepare('INSERT INTO admin_logins (ip_hash, ok) VALUES (?,1)')->execute([$ip]);
            go('');
        } else {
            $db->prepare('INSERT INTO admin_logins (ip_hash, ok) VALUES (?,0)')->execute([$ip]);
            $error = 'Passwort falsch.';
        }
    }
    $db->exec("DELETE FROM admin_logins WHERE created_at < datetime('now','-30 days')");
    ?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>Vialnote Admin</title><link rel="icon" href="/favicon.svg"><link rel="stylesheet" href="admin.css?v=20261226a"><meta name="theme-color" content="#0B1020"><link rel="manifest" href="manifest.webmanifest"><link rel="apple-touch-icon" href="icon-192.png"><meta name="apple-mobile-web-app-capable" content="yes"><script src="theme.js"></script></head>
<body class="login"><div class="bg" aria-hidden="true"></div><form method="post" class="card loginbox">
<div class="brand"><span class="dot"></span>Vialnote <small>Admin</small></div>
<?php if ($error): ?><p class="err"><?= h($error) ?></p><?php endif; ?>
<label>Passwort<input type="password" name="password" autocomplete="current-password" required autofocus></label>
<input type="hidden" name="action" value="login"><button class="btn">Anmelden</button></form></body></html><?php
    exit;
}

// ---------- Eingeloggt ----------
$_SESSION['t'] = time();
$csrf = $_SESSION['csrf'];
if ($method === 'POST' && !hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) { http_response_code(400); exit('Formular abgelaufen. Bitte Seite neu laden.'); }

$p = (string) ($_GET['p'] ?? $_POST['p'] ?? 'overview');
$def = $SCHEMA[$p] ?? null;

// Nebenbei-Cron: falls der echte Cron ausfällt, prüft jeder Dashboard-Aufruf (höchstens alle 2 Min.) nach Antwort an den Browser.
if ($method === 'GET' && ig_get('ig_token') !== '' && (int) ig_get('ig_last_run') < time() - 120) {
    register_shutdown_function(function () { if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); try { ig_run(); } catch (Throwable $e) { ig_log('Fehler: ' . $e->getMessage()); } });
}

if ($method === 'GET' && (int) ig_get('mail_last_run') < time() - 420 && mail_db()->query('SELECT 1 FROM a_postfach')->fetchColumn()) {
    register_shutdown_function(function () { session_write_close(); if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); try { mail_run(); } catch (Throwable $e) { error_log('mail_run: ' . $e->getMessage()); } });
}

if ($method === 'POST') {
    if ($action === 'logout') { $_SESSION = []; session_destroy(); go(''); }

    if (($action === 'save' || $action === 'save_invite') && $def) {
        $vals = [];
        foreach ($def['fields'] as $f => $fd) {
            $v = trim((string) ($_POST[$f] ?? ''));
            $v = mb_substr($v, 0, $fd[1] === 'textarea' ? 20000 : 500);
            if ($v === '') { $vals[$f] = null; continue; }
            if ($fd[1] === 'select' && !isset($fd[2][$v])) $v = null;
            if ($fd[1] === 'number') $v = is_numeric($v) ? (int) $v : null;
            if ($fd[1] === 'date' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) $v = null;
            if ($fd[1] === 'time') $v = preg_match('/^([01]\d|2[0-3]):[0-5]\d/', $v) ? substr($v, 0, 5) : null;
            if ($fd[1] === 'email' && !filter_var($v, FILTER_VALIDATE_EMAIL)) $v = null;
            if ($fd[1] === 'url' && !preg_match('#^https?://#i', $v)) $v = 'https://' . $v;
            $vals[$f] = $v;
        }
        if ($p === 'testers') $vals['status'] ??= 'neu';
        $id = (int) ($_POST['id'] ?? 0);
        $igNote = '';
        if ($p === 'content' && $vals['status'] === 'freigegeben') {
            ig_cols();
            if ($vals['kanal'] !== 'instagram') { $vals['status'] = 'fertig'; $igNote = ' Automatisch posten geht nur bei Kanal Instagram, Status steht auf Fertig.'; }
            elseif ($miss = ig_check($vals)) { $vals['status'] = 'fertig'; $igNote = ' Noch nicht freigegeben, es braucht noch: ' . implode(', ', $miss) . '.'; }
            else {
                $igNote = ' Freigegeben: wird am ' . date('d.m.', strtotime($vals['datum'])) . ' um ' . $vals['uhrzeit'] . ' Uhr gepostet.'
                    . (ig_get('ig_token') === '' ? ' Achtung: Instagram ist noch nicht verbunden.' : '');
            }
        }
        if ($p === 'content' && $id) { // geänderter Text/Medien: alten Instagram-Entwurf verwerfen, Fehlerzähler zurück
            ig_cols();
            $old = db()->prepare('SELECT ig_container FROM a_content WHERE id=? AND ig_media_id IS NULL'); $old->execute([$id]);
            if (($c = (string) $old->fetchColumn()) !== '' && (ig_call('GET', $c, ['fields' => 'status_code'])['status_code'] ?? '') === 'PUBLISHED') {
                db()->prepare("UPDATE a_content SET status='veroeffentlicht', ig_media_id=?, ig_published_at=datetime('now') WHERE id=?")->execute(['container:' . $c, $id]);
                $igNote = ' Hinweis: Der Beitrag ist schon auf Instagram, er wird nicht noch einmal gepostet.';
            }
            db()->prepare('UPDATE a_content SET ig_tries=0, ig_error=NULL, ig_container=NULL WHERE id=? AND ig_media_id IS NULL AND (ig_lock IS NULL OR ig_lock < ?)')->execute([$id, time() - 300]);
        }
        $cols = array_keys($vals);
        if ($id) {
            $db->prepare('UPDATE ' . tbl($p) . ' SET ' . implode(',', array_map(fn($c) => "$c=?", $cols)) . ", updated_at=datetime('now') WHERE id=?")
                ->execute([...array_values($vals), $id]);
        } else {
            $db->prepare('INSERT INTO ' . tbl($p) . ' (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
                ->execute(array_values($vals));
        }
        // Schon vorhandene Mails dieser Adresse dem Kontakt zuordnen
        if (isset($def['outreach']) && $vals['email']) mail_db()->prepare('UPDATE a_mails SET k_art=?, k_id=? WHERE k_art IS NULL AND ? IN (von, an)')->execute([$p, $id ?: (int) $db->lastInsertId(), strtolower($vals['email'])]);
        flash($def['one'] . ' gespeichert.' . ($igNote ?? ''));
        if ($action === 'save_invite' && $p === 'testers') go('p=testers&invite=' . ($id ?: (int) $db->lastInsertId()));
        go("p=$p");
    }

    if ($action === 'delete') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($def) $db->prepare('DELETE FROM ' . tbl($p) . ' WHERE id=?')->execute([$id]);
        if ($p === 'subscribers') $db->prepare('DELETE FROM subscribers WHERE id=?')->execute([$id]);
        if ($p === 'feedback') $db->prepare('DELETE FROM feedback WHERE id=?')->execute([$id]);
        flash('Gelöscht.');
        go("p=$p");
    }

    if (($action === 'suggest' || $action === 'suggest_hide') && $def) {
        $n = 0;
        if ($action === 'suggest') foreach (open_suggestions($db, $p, $SUGGEST) as $r) {
            foreach ($r as $f => $v) if (($def['fields'][$f][1] ?? '') === 'date' && preg_match('/^\+(\d+)$/', (string) $v, $m)) $r[$f] = date('Y-m-d', strtotime("+{$m[1]} days"));
            $r = array_intersect_key($r, $def['fields']);
            $db->prepare('INSERT INTO ' . tbl($p) . ' (' . implode(',', array_keys($r)) . ') VALUES (' . implode(',', array_fill(0, count($r), '?')) . ')')->execute(array_values($r));
            $n++;
        }
        $db->prepare('INSERT OR IGNORE INTO a_flags (k) VALUES (?)')->execute(["suggest:$p"]);
        flash($n ? "$n Vorschläge übernommen. Du kannst jeden einzeln bearbeiten oder löschen." : 'Vorschläge ausgeblendet.');
        go("p=$p");
    }

    if ($action === 'save_key' || $action === 'delete_key') {
        $k = $action === 'save_key' ? trim((string) ($_POST['api_key'] ?? '')) : '';
        if ($action === 'save_key' && !preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,200}$/', $k)) { flash('Das sieht nicht nach einem Anthropic-Schlüssel aus (beginnt mit sk-ant-).'); go('p=keys'); }
        if ($k) { // erst testen, dann speichern: ein schlechter Schlüssel darf den laufenden nicht ersetzen
            [$status, $res] = ai_request('test', ['model' => cfg('ai_model') ?: 'claude-opus-5-5', 'max_tokens' => 1000, 'messages' => [['role' => 'user', 'content' => 'Antworte nur mit: OK']]], 60, 'anthropic', $k);
            if ($status !== 200) { flash('Schlüssel nicht gespeichert, der Test schlug fehl: ' . ($res['error']['message'] ?? ($status ? "HTTP $status" : 'Anthropic nicht erreichbar')) . '.' . (ai_key() !== '' ? ' Der bisherige gilt weiter.' : '')); go('p=keys'); }
        }
        setting('anthropic_api_key', $k);
        flash($k ? 'Schlüssel getestet und gespeichert.' : 'Schlüssel entfernt.');
        go('p=keys');
    }

    if ($action === 'save_bedrock' || ($action === 'delete_bedrock' && ai_provider() !== 'bedrock')) {
        $k = $action === 'save_bedrock' ? trim((string) ($_POST['bedrock_key'] ?? '')) : '';
        if ($action === 'save_bedrock') {
            if (!preg_match('#^ABSK[A-Za-z0-9+/=]{20,400}$#', $k)) { flash('Das sieht nicht nach einem langfristigen Bedrock-Schlüssel aus (beginnt mit ABSK).'); go('p=keys'); }
            $err = bedrock_test($k);
            if ($err !== '') { flash('Schlüssel nicht gespeichert, der Test schlug fehl. ' . $err); go('p=keys'); }
        }
        setting('bedrock_api_key', $k);
        flash($k ? 'Schlüssel gespeichert. Coach, Essens-KI und Assistent haben den Test in der EU bestanden. Umgeschaltet ist noch nichts.' : 'Schlüssel entfernt.');
        go('p=keys');
    }

    if ($action === 'save_rc' || $action === 'delete_rc') {
        $k = $action === 'save_rc' ? trim((string) ($_POST['rc_key'] ?? '')) : '';
        if ($action === 'save_rc' && !preg_match('/^sk_[A-Za-z0-9]{10,200}$/', $k)) { flash('Das sieht nicht nach einem geheimen RevenueCat-Schlüssel aus (beginnt mit sk_).'); go('p=keys'); }
        setting('revenuecat_secret', $k);
        flash($k ? 'RevenueCat-Schlüssel gespeichert. Käufe in der App schalten Pro jetzt frei.' : 'RevenueCat-Schlüssel entfernt.');
        go('p=keys');
    }

    if ($action === 'save_apple' || $action === 'delete_apple') {
        $kid = $action === 'save_apple' ? strtoupper(trim((string) ($_POST['apple_kid'] ?? ''))) : '';
        $p8 = $action === 'save_apple' ? trim(str_replace("\r", '', (string) ($_POST['apple_p8'] ?? ''))) : '';
        if ($action === 'save_apple') {
            $k = @openssl_pkey_get_private($p8);
            if (!preg_match('/^[A-Z0-9]{10}$/', $kid)) { flash('Die Key-ID hat genau 10 Buchstaben und Ziffern.'); go('p=keys'); }
            if (!$k || (openssl_pkey_get_details($k)['ec']['curve_name'] ?? '') !== 'prime256v1') { flash('Das ist kein gültiger Apple-Schlüssel. Bitte den ganzen Inhalt der .p8-Datei einfügen, mit der ersten und letzten Zeile.'); go('p=keys'); }
        }
        setting('apple_kid', $kid);
        setting('apple_p8', $p8);
        flash($p8 ? 'Apple-Schlüssel gespeichert. Beim Löschen eines Kontos wird der Apple-Zugang jetzt widerrufen.' : 'Apple-Schlüssel entfernt.');
        go('p=keys');
    }

    if ($p === 'instagram') {
        if ($action === 'ig_connect') {
            $t = trim((string) ($_POST['ig_token'] ?? ''));
            $res = preg_match('/^[A-Za-z0-9_\-|.]{40,4000}$/', $t) ? ig_connect($t) : ['error' => 'Das sieht nicht nach einem Instagram-Zugangsschlüssel aus (lange Zeichenkette, beginnt meist mit IGAA… oder EAA…).'];
            flash(isset($res['error']) ? 'Nicht verbunden: ' . $res['error'] : 'Verbunden mit @' . $res['username'] . '. Freigegebene Beiträge werden jetzt automatisch gepostet.');
        } elseif ($action === 'ig_disconnect') {
            foreach (['ig_token', 'ig_user_id', 'ig_username', 'ig_token_at', 'ig_host'] as $k) ig_set($k, '');
            ig_log('Verbindung getrennt.');
            flash('Instagram getrennt. Es wird nichts mehr gepostet.');
        } elseif ($action === 'ig_cfg') {
            ig_set('ig_paused', empty($_POST['ig_on']) ? '1' : '');
            ig_set('ig_daily_max', (string) max(1, min(10, (int) ($_POST['ig_daily_max'] ?? 2))));
            flash(empty($_POST['ig_on']) ? 'Automatisches Posten pausiert.' : 'Automatisches Posten ist an.');
        } elseif ($action === 'ig_run') {
            flash('Prüfung: ' . ig_run());
        } elseif ($action === 'ig_newkey') {
            ig_set('ig_cron_key', bin2hex(random_bytes(20)));
            flash('Neue Cron-Adresse erstellt. Die alte funktioniert nicht mehr, bitte beim Cron-Dienst austauschen.');
        }
        go('p=instagram');
    }

    if ($p === 'appusers' && $action === 'konto_del') {
        require_once __DIR__ . '/../../private/app_account.php';
        $id = (int) ($_POST['id'] ?? 0);
        $st = app_db()->prepare('SELECT email FROM app_users WHERE id=?'); $st->execute([$id]);
        $mail = $st->fetchColumn();
        if ($mail !== false) delete_account($id);
        flash($mail !== false ? "Konto $mail gelöscht." : 'Dieses Konto gibt es nicht mehr.');
        go('p=appusers');
    }

    if ($p === 'appusers' && $action === 'comp') {
        $v = in_array($_POST['comp'] ?? '', ['pro', 'lifetime'], true) ? $_POST['comp'] : null;
        comp_cols($db);
        $until = (string) ($_POST['until'] ?? '');
        $until = $v && preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) ? $until : null;
        $db->prepare('UPDATE app_users SET comp_plan=?, comp_until=? WHERE id=?')->execute([$v, $until, (int) ($_POST['id'] ?? 0)]);
        flash($v ? ($v === 'pro' ? 'Pro' : 'Lifetime') . ' freigeschaltet' . ($until ? ' bis ' . date('d.m.Y', strtotime($until)) : '') . '. Gilt in der App, sobald sie den Tarif neu lädt (Coach öffnen oder App neu starten).' : 'Freischaltung entfernt. Es zählt wieder nur ein Store-Kauf.');
        go('p=appusers' . (isset($_POST['q']) && $_POST['q'] !== '' ? '&q=' . rawurlencode((string) $_POST['q']) : ''));
    }

    if ($p === 'mail') {
        $id = (int) ($_POST['id'] ?? 0);
        $one = function (string $t) use ($id) { $st = mail_db()->prepare("SELECT * FROM $t WHERE id=?"); $st->execute([$id]); return $st->fetch() ?: go('p=mail'); };
        if ($action === 'box_save') {
            $old = $id ? $one('a_postfach') : null;
            $b = ['email' => $old['email'] ?? strtolower(trim((string) ($_POST['email'] ?? ''))), 'name' => mb_substr(trim((string) preg_replace('/[\x00-\x1F<>"]+/', ' ', (string) ($_POST['name'] ?? ''))), 0, 40), 'signatur' => mb_substr(str_replace("\r\n", "\n", trim((string) ($_POST['signatur'] ?? ''))), 0, 1000),
                'host' => strtolower(trim((string) ($_POST['host'] ?? ''))) ?: MAIL_HOST, 'login' => trim((string) ($_POST['login'] ?? ''))];
            $b['login'] = $b['login'] ?: $b['email'];
            $pw = (string) ($_POST['pw'] ?? '');
            $err = !filter_var($b['email'], FILTER_VALIDATE_EMAIL) ? 'Bitte eine gültige E-Mail-Adresse eintragen.' : (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $b['host']) ? 'Der Servername ist ungültig.' : ($pw === '' && !$old ? 'Bitte das Passwort des Postfachs eintragen.' : ''));
            if (!$err && !$old) { $st = mail_db()->prepare('SELECT 1 FROM a_postfach WHERE email=?'); $st->execute([$b['email']]); if ($st->fetchColumn()) $err = 'Dieses Postfach gibt es hier schon.'; }
            // Das gespeicherte Passwort nur an den Server schicken, für den es eingegeben wurde
            if (!$err && $old && $pw === '' && ($b['host'] !== $old['host'] || $b['login'] !== $old['login'])) $err = 'Bei geändertem Server oder Benutzernamen bitte auch das Passwort neu eintragen.';
            if (!$err) try { $b['pw'] = $pw === '' ? $old['pw'] : mail_enc($pw); mail_test_box($b); } catch (MailFehler $e) { $err = 'Nicht gespeichert. ' . $e->getMessage(); }
            if ($err) { flash($err); unset($b['pw']); $_SESSION['mbox'] = $b; go('p=mail&box=' . ($id ?: 'new')); }
            if ($old) mail_db()->prepare('UPDATE a_postfach SET ' . implode(',', array_map(fn($c) => "$c=?", array_keys($b))) . ', fehler=NULL, pause=0 WHERE id=?')->execute([...array_values($b), $id]);
            else mail_db()->prepare('INSERT INTO a_postfach (' . implode(',', array_keys($b)) . ') VALUES (?,?,?,?,?,?)')->execute(array_values($b));
            ig_set('mail_last_run', '');
            flash('Postfach ' . $b['email'] . ' verbunden, Lesen und Senden sind geprüft. Die Mails der letzten ' . MAIL_ERST_TAGE . ' Tage werden jetzt geholt. Lade die Seite in einer Minute neu.');
        } elseif ($action === 'box_del') {
            $b = $one('a_postfach');
            mail_db()->prepare('DELETE FROM a_mails WHERE box=?')->execute([$id]);
            mail_db()->exec('DELETE FROM a_mail_html WHERE id NOT IN (SELECT id FROM a_mails)');
            mail_db()->prepare('DELETE FROM a_postfach WHERE id=?')->execute([$id]);
            flash('Postfach ' . $b['email'] . ' hier entfernt. Beim Anbieter ist nichts gelöscht.');
        } elseif ($action === 'fetch') {
            mail_db()->exec('UPDATE a_postfach SET pause=0');
            $res = mail_run();
            $bad = mail_db()->query('SELECT email, fehler FROM a_postfach WHERE fehler IS NOT NULL')->fetchAll();
            flash($bad ? implode(' ', array_map(fn($b) => $b['email'] . ': ' . $b['fehler'], $bad)) : (str_contains($res, 'läuft') ? 'Ein Abruf läuft gerade. Bitte gleich noch einmal schauen.' : 'Abgerufen. ' . substr($res, 6) . '.'));
        } elseif ($action === 'send') {
            $art = (string) ($_POST['k_art'] ?? ''); $kid = (int) ($_POST['k_id'] ?? 0);
            $f = ['an' => strtolower(trim((string) ($_POST['an'] ?? ''))), 'betreff' => mb_substr(trim((string) ($_POST['betreff'] ?? '')), 0, 200), 'text' => mb_substr(str_replace("\r\n", "\n", trim((string) ($_POST['text'] ?? ''))), 0, 20000), 'wann' => (string) ($_POST['wann'] ?? '')];
            $bezug = '';
            $kontakt = null;
            if (in_array($art, ['influencer', 'shops'], true)) { $st = $db->prepare("SELECT * FROM a_$art WHERE id=?"); $st->execute([$kid]); $kontakt = $st->fetch(); }
            if ($id) { $m = $one('a_mails'); $bezug = trim($m['bezug'] . ' ' . $m['msgid']); [$art, $kid] = [$m['k_art'], $m['k_id']]; }
            elseif ($kontakt) $f['an'] = strtolower(trim((string) $kontakt['email']));
            else [$art, $kid] = mail_contact($f['an']);
            $back = $id ? "p=mail&id=$id" : ($kontakt ? "p=$art&contact=$kid" : 'p=mail&neu=1');
            $st = mail_db()->prepare('SELECT * FROM a_postfach WHERE id=?'); $st->execute([(int) ($_POST['box'] ?? 0)]); $b = $st->fetch();
            $t = $f['wann'] === '' ? false : DateTime::createFromFormat('!Y-m-d\TH:i', substr($f['wann'], 0, 16));
            $plan = false;
            if ($art) { $st = mail_db()->prepare("SELECT 1 FROM a_mails WHERE status IN ('geplant','sendet') AND k_art=? AND k_id=? AND COALESCE(nonce,'')!=?"); $st->execute([$art, $kid, (string) ($_POST['nonce'] ?? '')]); $plan = (bool) $st->fetchColumn(); }
            $err = !$b ? 'Bitte erst ein Postfach auswählen.' : (!filter_var($f['an'], FILTER_VALIDATE_EMAIL) ? 'Die E-Mail-Adresse des Empfängers fehlt oder ist ungültig.' : ($f['betreff'] === '' || $f['text'] === '' ? 'Bitte Betreff und Text ausfüllen.' : (preg_match('/\{\w+\}/', $f['betreff'] . $f['text'], $x) ? "Der Platzhalter $x[0] ist noch nicht ausgefüllt." : ($f['wann'] !== '' && (!$t || $t->getTimestamp() < time() - 60 || $t->getTimestamp() > time() + 366 * 86400) ? 'Der Zeitpunkt liegt in der Vergangenheit oder ist ungültig.' : ($plan ? 'Für diesen Kontakt ist schon eine Mail geplant. Stoppe sie zuerst unter E-Mails, Geplant.' : ((string) ($_POST['nonce'] ?? '') === '' ? 'Bitte die Seite neu laden.' : ''))))));
            if ($err) { $_SESSION['mdraft'] = $f + ['back' => $back]; flash('Nicht gesendet. ' . $err); go($back); }
            $new = mail_queue($b, $f['an'], $f['betreff'], $f['text'] . (trim((string) $b['signatur']) !== '' ? "\n\n-- \n" . $b['signatur'] : ''), $bezug, $art ?: null, $kid ?: null, $t ? $t->format('Y-m-d H:i:00') : '', (string) $_POST['nonce']);
            if (!$new) flash('Diese Mail wurde schon abgeschickt, sie geht nicht doppelt raus.');
            elseif ($t && $t->getTimestamp() > time()) flash('Eingeplant: geht am ' . $t->format('d.m.Y') . ' um ' . $t->format('H:i') . ' Uhr an ' . $f['an'] . '. Bis dahin kannst du sie unter „Geplant“ stoppen.');
            else flash(mail_send($new) ?: 'Gesendet an ' . $f['an'] . '.');
            go($t && $t->getTimestamp() > time() ? 'p=mail&t=plan' : ($new ? "p=mail&id=$new" : 'p=mail&t=aus'));
        } elseif ($action === 'stop') {
            $st = mail_db()->prepare("UPDATE a_mails SET status='gestoppt', fehler=NULL WHERE id=? AND status='geplant'");
            $st->execute([$id]);
            flash($st->rowCount() ? 'Gestoppt. Diese Mail wird nicht gesendet.' : 'Zu spät: Die Mail ist nicht mehr geplant.');
        } elseif ($action === 'again') {
            $st = mail_db()->prepare("UPDATE a_mails SET status='geplant', zeit=?, k_status=NULL WHERE id=? AND status IN ('fehler','unklar','gestoppt')");
            $st->execute([date('Y-m-d H:i:s'), $id]);
            flash($st->rowCount() ? (mail_send($id) ?: 'Gesendet.') : 'Diese Mail ist schon gesendet.');
        } elseif ($action === 'mail_del') {
            $st = mail_db()->prepare("DELETE FROM a_mails WHERE id=? AND status!='sendet'"); $st->execute([$id]);
            mail_db()->exec('DELETE FROM a_mail_html WHERE id NOT IN (SELECT id FROM a_mails)');
            flash('Hier gelöscht. Im Postfach selbst liegt die Mail noch, dort bitte im Webmail löschen.');
        }
        go('p=mail');
    }

    if ($p === 'testers' && in_array($action, ['invited', 'play_ok'], true)) {
        $id = (int) ($_POST['id'] ?? 0);
        if ($action === 'invited') $db->prepare("UPDATE a_testers SET status=CASE WHEN status IS NULL OR status='neu' THEN 'eingeladen' ELSE status END, eingeladen_am=date('now','localtime'), updated_at=datetime('now') WHERE id=?")->execute([$id]);
        else $db->prepare("UPDATE a_testers SET play_liste='ja', updated_at=datetime('now') WHERE id=?")->execute([$id]);
        // Steht die Gmail in der Play-Liste, geht die Einladung jetzt automatisch raus (nur einmal, nur bei erlaubter Mail).
        $auto = $action === 'play_ok' ? tester_auto_invite($id) : '';
        if (!empty($_POST['ajax'])) { http_response_code(204); exit; }
        flash($action === 'invited' ? 'Als eingeladen markiert.' : 'Gmail als eingetragen markiert.' . (['gesendet' => ' Einladung automatisch per E-Mail gesendet.', 'fehlgeschlagen' => ' Die Einladungsmail ist fehlgeschlagen, bitte unten von Hand senden.', 'keine E-Mail' => ' Keine Mail rausgegangen: „Neuigkeiten über“ ist leer, bitte erst nachfragen oder per WhatsApp einladen.'][$auto] ?? ''));
        go("p=testers&invite=$id");
    }

    if ($p === 'testers' && $action === 'invite_mail') {
        $id = (int) ($_POST['id'] ?? 0);
        $st = $db->prepare('SELECT * FROM a_testers WHERE id=?'); $st->execute([$id]);
        $t = $st->fetch() ?: go('p=testers');
        $text = str_replace("\r\n", "\n", trim((string) ($_POST['text'] ?? '')));
        if (tester_mail($t) === '' || $text === '') flash('Nicht gesendet: E-Mail-Adresse oder Text fehlt.');
        elseif (!tester_send_mail(tester_mail($t), 'Dein Zugang zum Vialnote-Test', $text)) flash('Der Server hat die Mail nicht angenommen. Bitte später noch einmal versuchen.');
        else {
            $db->prepare("UPDATE a_testers SET status=CASE WHEN status IS NULL OR status='neu' THEN 'eingeladen' ELSE status END, eingeladen_am=date('now','localtime'), einladung_mail=COALESCE(einladung_mail, datetime('now')), updated_at=datetime('now') WHERE id=?")->execute([$id]);
            flash('Einladung per E-Mail gesendet.');
        }
        go("p=testers&invite=$id");
    }

    if ($p === 'testers' && in_array($action, ['tg_connect', 'tg_find', 'tg_link', 'tg_disconnect'], true)) {
        try {
            if ($action === 'tg_connect') {
                $t = trim((string) ($_POST['tg_token'] ?? ''));
                if (!preg_match('/^\d{5,20}:[A-Za-z0-9_-]{30,60}$/', $t)) throw new RuntimeException('Das sieht nicht nach einem Bot-Token aus (Zahlen, Doppelpunkt, lange Zeichenkette).');
                $bot = tg_call('getMe', [], $t);
                ig_set('tg_token', $t);
                ig_set('tg_bot', (string) $bot['username']);
            }
            if ($action === 'tg_disconnect') {
                try { tg_call('deleteWebhook'); } catch (RuntimeException $e) {} // Token evtl. schon ungültig
                foreach (['tg_token', 'tg_bot', 'tg_chat', 'tg_title', 'tg_invite', 'tg_welcome_id', 'tg_secret', 'tg_done'] as $k) ig_set($k, '');
                flash('Telegram getrennt. Kanal und Mitglieder bleiben in Telegram bestehen.');
            } else flash($action === 'tg_link' ? tg_new_link() : tg_find_channel());
        } catch (RuntimeException $e) { flash($e->getMessage()); }
        go('p=testers&msg=1');
    }

    if ($p === 'testers' && $action === 'tg_poll') {
        $q = trim((string) ($_POST['frage'] ?? ''));
        $opts = array_values(array_unique(array_filter(array_map('trim', explode("\n", (string) ($_POST['optionen'] ?? ''))), 'strlen')));
        $err = $q === '' || mb_strlen($q) > 300 ? 'Bitte eine Frage mit höchstens 300 Zeichen schreiben.' : (count($opts) < 2 || count($opts) > 10 ? 'Bitte 2 bis 10 Antworten eintragen, jede in eine eigene Zeile.' : (max(array_map('mb_strlen', $opts)) > 100 ? 'Eine Antwort ist länger als 100 Zeichen.' : ''));
        try { flash($err ?: tg_poll((string) ($_POST['nonce'] ?? ''), $q, $opts, !empty($_POST['mehrfach']))); } catch (RuntimeException $e) { $err = $e->getMessage(); flash('Senden fehlgeschlagen. ' . $err . ' Schau bitte im Kanal nach, bevor du es noch einmal versuchst.'); }
        if ($err) $_SESSION['tpoll'] = [$q, implode("\n", $opts)];
        go('p=testers&poll=1');
    }

    if ($p === 'testers' && $action === 'tg_setup') {
        foreach (TG_DEFAULTS as $k => $d) {
            $v = str_replace("\r\n", "\n", trim((string) ($_POST[$k] ?? '')));
            ig_set($k, $v === $d ? '' : $v); // leer = Startwert
        }
        flash(mb_strlen(tg_text('tg_about')) > 255 ? 'Die Kanal-Beschreibung ist zu lang (höchstens 255 Zeichen). In Telegram ist nichts geändert.' : tg_setup());
        go('p=testers&msg=1');
    }

    if ($p === 'testers' && $action === 'dank') {
        $start = DateTime::createFromFormat('!Y-m-d', (string) ($_POST['start'] ?? ''));
        $ok = $start && $start->format('Y-m-d') === $_POST['start'] && abs($start->getTimestamp() - time()) < 200 * 86400; // Tippfehler beim Jahr abfangen
        if ($ok) setting('tester_dank_start', $_POST['start']);
        flash($ok ? tester_dank($db, $_POST['start']) : 'Bitte ein gültiges Startdatum eintragen (höchstens 200 Tage entfernt).');
        go('p=testers&dank=1');
    }

    if ($p === 'testers' && $action === 'tg_konto') {
        $st = tg_bot_db()->prepare('SELECT text FROM a_tg_inbox WHERE id=?');
        $st->execute([(int) ($_POST['id'] ?? 0)]);
        $mail = tg_email((string) $st->fetchColumn());
        $st = $db->prepare("UPDATE a_testers SET konto_email=?, updated_at=datetime('now') WHERE id=?");
        if ($mail !== '') $st->execute([$mail, (int) ($_POST['tester'] ?? 0)]);
        $ok = $mail !== '' && $st->rowCount();
        if ($ok) $db->prepare("UPDATE a_tg_inbox SET status='erledigt' WHERE id=?")->execute([(int) $_POST['id']]);
        flash($ok ? 'App-E-Mail in der Tester-Liste gespeichert.' : 'Bitte zuerst den Tester auswählen.');
        go('p=testers&inbox=1');
    }

    if ($p === 'testers' && in_array($action, ['tg_reply', 'tg_done', 'tg_del'], true)) {
        $id = (int) ($_POST['id'] ?? 0);
        $text = mb_substr(str_replace("\r\n", "\n", trim((string) ($_POST['text'] ?? ''))), 0, 3500);
        if ($action === 'tg_done') tg_bot_db()->prepare("UPDATE a_tg_inbox SET status=CASE status WHEN 'offen' THEN 'erledigt' ELSE 'offen' END WHERE id=?")->execute([$id]);
        elseif ($action === 'tg_del') { tg_bot_db()->prepare('DELETE FROM a_tg_inbox WHERE id=?')->execute([$id]); flash('Gelöscht.'); }
        else try { flash($text === '' ? 'Bitte erst eine Antwort schreiben.' : tg_reply($id, $text)); } catch (RuntimeException $e) { flash('Nicht gesendet. ' . $e->getMessage()); }
        go('p=testers&inbox=1');
    }

    if ($p === 'testers' && $action === 'broadcast') {
        $text = str_replace("\r\n", "\n", trim((string) ($_POST['text'] ?? '')));
        $subject = mb_substr(trim((string) ($_POST['betreff'] ?? '')), 0, 150) ?: 'Neues zum Vialnote-Test';
        $nonce = (string) ($_POST['nonce'] ?? '');
        $tg = !empty($_POST['tg']) && ig_get('tg_chat') !== '';
        $mail = !empty($_POST['mail']);
        $err = $text === '' || $nonce === '' ? 'Bitte erst einen Text schreiben.' : (mb_strlen($text) > 3500 ? 'Der Text ist zu lang (höchstens 3500 Zeichen).' : (!$tg && !$mail ? 'Bitte Telegram oder E-Mail auswählen.' : ''));
        if ($err !== '') $_SESSION['tmsg'] = [$subject, $text]; // Entwurf behalten
        flash($err ?: tester_broadcast($nonce, $subject, $text, $tg, $mail));
        go('p=testers&msg=1');
    }

    if ($p === 'testers' && $action === 'tester_cfg') {
        $bad = 0;
        foreach (TESTER_DEFAULTS as $k => $d) {
            $v = str_replace("\r\n", "\n", trim((string) ($_POST[$k] ?? '')));
            if ($k === 'tester_max' && $v !== '' && (!ctype_digit($v) || (int) $v < 1)) { $bad++; continue; }
            if (str_starts_with($k, 'tester_link') || $k === 'tester_play_console' || $k === 'tester_gruppe') { if ($v !== '' && !preg_match('#^https://#', $v)) { $bad++; continue; } }
            setting($k, $v === $d ? '' : mb_substr($v, 0, 4000)); // leer = Startwert
        }
        flash($bad ? 'Gespeichert, aber ein Link ohne https:// oder eine ungültige Platzzahl wurde nicht übernommen.' : 'Einladung gespeichert.');
        go('p=testers');
    }

    if ($action === 'contacted' && $def && isset($def['outreach'])) {
        $db->prepare("UPDATE " . tbl($p) . " SET status='angeschrieben', letzter_kontakt=date('now','localtime'), naechster_schritt=date('now','localtime','+7 days'), updated_at=datetime('now') WHERE id=?")
            ->execute([(int) ($_POST['id'] ?? 0)]);
        flash('Als angeschrieben markiert. Nachfassen ist in 7 Tagen vorgemerkt.');
        go("p=$p");
    }
    go("p=$p");
}

// ---------- CSV-Export ----------
if (isset($_GET['csv'])) {
    if ($p === 'subscribers') {
        csv_out('anmeldungen', ['E-Mail', 'Status', 'Quelle', 'Angemeldet', 'Bestätigt'],
            $db->query('SELECT email, status, source, created_at, confirmed_at FROM subscribers ORDER BY id')->fetchAll());
    }
    if ($def) {
        $cols = array_keys($def['fields']);
        $rows = $db->query('SELECT ' . implode(',', $cols) . ' FROM ' . tbl($p) . ' ORDER BY ' . $def['order'])->fetchAll();
        csv_out($p, array_map(fn($c) => $def['fields'][$c][0], $cols), $rows);
    }
}

// ---------- Ansicht ----------
if ($p === 'mail' && isset($_GET['id'])) { $st = mail_db()->prepare('SELECT 1 FROM a_mails WHERE id=?'); $st->execute([(int) $_GET['id']]); if (!$st->fetchColumn()) go('p=mail'); }
// Der Rahmen mit der Mail erbt die Regeln dieser Seite: Netzbilder nur hier und nur nach Klick auf „Bilder laden“
if ($p === 'mail' && isset($_GET['id'], $_GET['bilder'])) header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https:; style-src 'self' 'unsafe-inline'; script-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$NAV = [
    'Start' => ['overview' => 'Übersicht', 'portale' => 'Zugänge', 'keys' => 'Schlüssel'],
    'Community' => ['subscribers' => 'Anmeldungen', 'testers' => 'Tester', 'feedback' => 'Wünsche', 'reviews' => 'Bewertungen'],
    'Marketing' => ['content' => 'Redaktionsplan', 'influencer' => 'Influencer', 'shops' => 'Shops', 'mail' => 'E-Mails', 'instagram' => 'Instagram', 'templates' => 'Mail-Vorlagen', 'ai' => 'KI-Assistent'],
    'App & Umsatz' => ['appusers' => 'App-Konten', 'kosten' => 'KI-Kosten', 'downloads' => 'Downloads', 'plans' => 'Abo-Pläne', 'payments' => 'Zahlungen'],
];
$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);
$titles = array_merge(...array_values($NAV));
$today = date('Y-m-d');

/** Felder zum Absenden einer Mail (Postfach, Zeitpunkt, Knopf). Betreff und Text kommen aus dem Formular $form drumherum. */
function mail_sender(array $boxen, string $wann = ''): string
{
    $o = '';
    foreach ($boxen as $b) $o .= '<option value="' . (int) $b['id'] . '">' . h(($b['name'] ? $b['name'] . ' · ' : '') . $b['email']) . '</option>';
    return '<div class="grid2"><label>Von<select name="box">' . $o . '</select></label><label>Wann (leer = sofort)<input type="datetime-local" name="wann" value="' . h($wann) . '" min="' . date('Y-m-d\TH:i') . '"></label></div>'
        . '<p class="muted small">Die Mail geht mit Vialnote-Logo raus. Unter den Text setzt der Server die Signatur des Postfachs' . (trim((string) $boxen[0]['signatur']) !== '' ? ': <span class="sig">' . nl2br(h($boxen[0]['signatur'])) . '</span>' : '.') . '</p>';
}
function mail_wann(string $z): string { return date('d.m.Y H:i', strtotime($z)); }
/** @param list<array> $rows Zeilen aus a_mails */
function mail_rows(array $rows, string $leer): string
{
    if (!$rows) return '<p class="muted">' . h($leer) . '</p>';
    $o = '<ul class="maillist">';
    foreach ($rows as $m) {
        $ein = $m['richtung'] === 'ein';
        $o .= '<li' . ($m['neu'] ? ' class="neu"' : '') . '><a href="?p=mail&amp;id=' . (int) $m['id'] . '"><span class="mwer">' . ($ein ? '← ' : '→ ') . h($ein ? ($m['von_name'] ?: $m['von']) : $m['an']) . ($m['neu'] ? '<span class="sr"> (ungelesen)</span>' : '') . '</span><span class="mbet">' . h($m['betreff'] ?: '(ohne Betreff)') . '</span></a>'
            . ($m['spam'] ? '<span class="tag s-offen">lag im Spam</span>' : '') . (in_array($m['status'], ['eingang', 'gesendet'], true) ? '' : '<span class="tag ' . (in_array($m['status'], ['fehler', 'unklar', 'unzustellbar'], true) ? 's-absage' : 's-geplant') . '">' . h(MAIL_STATUS[$m['status']] ?? $m['status']) . '</span>')
            . '<time class="mono small muted">' . h(mail_wann($m['zeit'])) . '</time></li>';
    }
    return $o . '</ul>';
}

function del_form(string $p, int $id, string $csrf): string
{
    return '<form method="post" class="inline" data-confirm="Wirklich löschen?"><input type="hidden" name="csrf" value="' . h($csrf) . '">'
        . '<input type="hidden" name="p" value="' . h($p) . '"><input type="hidden" name="id" value="' . $id . '">'
        . '<button name="action" value="delete" class="link danger">Löschen</button></form>';
}
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title><?= h($titles[$p] ?? 'Admin') ?> · Vialnote Admin</title><link rel="icon" href="/favicon.svg"><link rel="stylesheet" href="admin.css?v=20261226a"><meta name="theme-color" content="#0B1020"><link rel="manifest" href="manifest.webmanifest"><link rel="apple-touch-icon" href="icon-192.png"><meta name="apple-mobile-web-app-capable" content="yes"><script src="theme.js"></script><script src="admin.js?v=20261224a" defer></script></head>
<body data-csrf="<?= h($csrf) ?>"><div class="bg" aria-hidden="true"></div><div class="shell">
<nav class="side">
  <div class="brand"><span class="logo"><img src="/favicon.svg" alt=""></span><span class="bt">Vialnote <small>Admin</small></span><button type="button" class="iconbtn sm" data-rail title="Leiste ein-/ausklappen" aria-label="Leiste ein- oder ausklappen"><svg class="ico" viewBox="0 0 24 24"><path d="M4 4h16v16H4zM9 4v16"/></svg></button></div>
  <div class="navtools"><label class="navsearch"><svg class="ico" viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg><input type="search" placeholder="Suche" aria-label="Menü durchsuchen" data-navsearch><kbd>Strg K</kbd></label>
    <details class="newmenu"><summary class="iconbtn" title="Neu anlegen" aria-label="Neu anlegen"><svg class="ico" viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg></summary>
      <div><a href="?p=testers&amp;edit=new"><?= icon('testers') ?>Tester</a><a href="?p=content&amp;edit=new"><?= icon('content') ?>Beitrag</a><a href="?p=influencer&amp;edit=new"><?= icon('influencer') ?>Influencer</a><a href="?p=shops&amp;edit=new"><?= icon('shops') ?>Shop</a><a href="?p=templates&amp;edit=new"><?= icon('templates') ?>Mail-Vorlage</a></div></details></div>
  <div class="navlist"><i class="glide" aria-hidden="true"></i>
  <?php $NC = nav_counts($db); $GC = ['Start' => 'blue', 'Community' => 'green', 'Marketing' => 'violet', 'App & Umsatz' => 'amber'];
  foreach ($NAV as $group => $items): ?><div class="group"><?= h($group) ?></div>
    <?php foreach ($items as $k => $label): ?><a href="?p=<?= $k ?>" class="t-<?= $GC[$group] ?><?= $k === $p ? ' on' : '' ?>"<?= $k === $p ? ' aria-current="page"' : '' ?>><span class="tile"><?= icon($k) ?></span><span class="lbl" data-tip="<?= h($label) ?>"><?= h($label) ?></span><?php if (!empty($NC[$k])): ?><em class="<?= in_array($k, ['reviews', 'mail'], true) ? 'hot' : '' ?>"><?= $NC[$k] ?></em><?php endif; ?></a><?php endforeach; ?>
  <?php endforeach; ?></div>
  <a class="aicard" href="?p=ai"><i class="orb" aria-hidden="true"></i><b>KI-Assistent</b><small>Mails, Posts und Antworten entwerfen lassen</small><span>Öffnen →</span></a>
  <div class="sidefoot"><span class="avatar">C<i class="online"></i></span><span class="who">Cetin<small>LuminexSolutions GbR</small></span>
  <form method="post" class="logout"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button name="action" value="logout" class="iconbtn" title="Abmelden" aria-label="Abmelden"><?= icon('logout') ?></button></form></div>
</nav>
<main>
<header class="topbar card">
  <div><h1><?= h($titles[$p] ?? 'Admin') ?></h1><p class="muted small"><?= $p === 'overview' ? h(strftime_de()) . ' · ' . (int) ($_GET['range'] ?? 30) . ' Tage · Vergleich mit dem Zeitraum davor' : 'Vialnote Steuerzentrale' ?></p></div>
  <div class="topright">
    <span class="muted small hide-sm">Stand <?= date('d.m. H:i') ?></span>
    <?php if ($p === 'overview' || $p === 'kosten'): $rg = in_array((int) ($_GET['range'] ?? 30), [7, 30, 90], true) ? (int) ($_GET['range'] ?? 30) : 30; ?><div class="seg"><?php foreach ([7, 30, 90] as $r): ?><a href="?<?= $p === 'kosten' ? 'p=kosten&amp;' : '' ?>range=<?= $r ?>"<?= $rg === $r ? ' class="on"' : '' ?>><?= $r ?> T</a><?php endforeach; ?></div><?php endif; ?>
    <button type="button" class="iconbtn" data-theme-toggle title="Hell / Dunkel" aria-label="Hell / Dunkel umschalten"><?= icon('theme') ?></button>
  </div>
</header>
<?php if ($flash): ?><div class="flash"><?= h($flash) ?></div><?php endif; ?>
<?php
// ===== Übersicht =====
if ($p === 'overview'):
    $S = admin_stats($db, (int) ($_GET['range'] ?? 30));
    $sub = $S['subscribers'];
    $fbs = $S['feedback'];
    $pct = fn($a, $b) => $b ? (int) round(($a - $b) / $b * 100) : null;
    $badge = function (?int $d, int $now): string {
        if ($d === null) return $now ? '<span class="badge new">neu</span>' : '';
        return '<span class="badge ' . ($d >= 0 ? 'up' : 'down') . '">' . ($d >= 0 ? '▲' : '▼') . ' ' . abs($d) . ' %</span>';
    };
    $topVotes = array_slice(array_filter($fbs['votes']), 0, 6, true);
    $vmax = max(1, ...array_values($topVotes ?: [0]));
    $pipe = $S['outreach']['pipeline'];
    $funnel = outreach_funnel($pipe);
    $zusagen = ($pipe['influencer']['zusage'] ?? 0) + ($pipe['shops']['zusage'] ?? 0);
    $days = $sub['daily'];
    $plans = $db->query("SELECT name, art, preis FROM a_plans WHERE status IS NULL OR status != 'archiv' ORDER BY sortierung, id")->fetchAll();
    $i = 0;
?>
  <?php $ins = admin_insights($S); $rate = (int) ($sub['confirm_rate'] ?? 0); ?>
  <section class="card hero-banner" style="--d:0">
    <div class="hb-text"><span class="pill">Vialnote · Früh-Zugang</span>
      <h2 class="hb-title"><?= ['Hallo', 'Guten Morgen', 'Guten Tag', 'Guten Abend'][(int) date('G') < 5 ? 0 : ((int) date('G') < 11 ? 1 : ((int) date('G') < 18 ? 2 : 3))] ?>, Cetin</h2>
      <p><?= h(preg_replace('/^Kurz gesagt: /', '', $ins[0][1])) ?></p>
      <div class="hb-stats"><span><b data-count="<?= $sub['confirmed'] ?>"><?= $sub['confirmed'] ?></b>auf der Liste</span><span><b data-count="<?= $fbs['count'] ?>"><?= $fbs['count'] ?></b>Abstimmungen</span><span><b data-count="<?= $funnel['Kontakte'] ?>"><?= $funnel['Kontakte'] ?></b>Kontakte</span></div>
    </div>
    <div class="ring" style="--p:<?= $rate ?>" role="img" aria-label="Bestätigungsquote <?= $rate ?> Prozent">
      <svg viewBox="0 0 120 120"><circle cx="60" cy="60" r="52" class="track"/><circle cx="60" cy="60" r="52" class="prog" pathLength="100"/></svg>
      <div><b data-count="<?= $rate ?>"><?= $rate ?></b><small>%</small><em>bestätigt</em></div>
    </div>
  </section>

  <div class="kpis">
    <a class="card kpi hero" href="?p=subscribers" style="--d:<?= ++$i ?>"><span>Neue Anmeldungen</span><div class="kv"><b data-count="<?= $sub['period'] ?>"><?= $sub['period'] ?></b><?= $badge($pct($sub['period'], $sub['previous_period']), $sub['period']) ?></div><em><?= $sub['confirmed'] ?> bestätigt insgesamt</em><?= spark(array_values($days)) ?></a>
    <a class="card kpi" href="?p=subscribers" style="--d:<?= ++$i ?>"><span>Bestätigungsquote</span><div class="kv"><b data-count="<?= (int) $sub['confirm_rate'] ?>"><?= $sub['confirm_rate'] ?? '–' ?></b><small>%</small></div><em><?= $sub['pending'] ?> warten auf Klick</em><div class="meter"><i style="--w:<?= (int) ($sub['confirm_rate'] ?? 0) ?>%"></i></div></a>
    <a class="card kpi" href="?p=feedback" style="--d:<?= ++$i ?>"><span>Abstimmungen</span><div class="kv"><b data-count="<?= $fbs['period'] ?>"><?= $fbs['period'] ?></b><?= $badge($pct($fbs['period'], $fbs['previous_period']), $fbs['period']) ?></div><em><?= $fbs['count'] ?> insgesamt</em><?= spark(array_values($fbs['daily'])) ?></a>
    <a class="card kpi" href="?p=influencer" style="--d:<?= ++$i ?>"><span>Kooperationen</span><div class="kv"><b data-count="<?= $zusagen ?>"><?= $zusagen ?></b><small>Zusagen</small></div><em><?= $funnel['Angeschrieben'] ?> angeschrieben · <?= $funnel['Kontakte'] ?> Kontakte</em></a>
    <a class="card kpi" href="?p=reviews" style="--d:<?= ++$i ?>"><span>Bewertungen</span><div class="kv"><b><?= $S['reviews']['average'] !== null ? number_format($S['reviews']['average'], 1, ',', '') : '–' ?></b><small>★</small></div><em><?= $S['reviews']['count'] ?> gesamt · <?= $S['reviews']['open'] ?> offen</em></a>
  </div>

  <div class="cols wide2">
    <section class="card" style="--d:5"><div class="cardhead"><h2>Anmeldungen je Tag</h2><span class="legend small"><span><i class="lg-now"></i>Zeitraum</span><span><i class="lg-prev"></i>Vorzeitraum<?= $sub['previous_period'] ? '' : ': keine Daten' ?></span></span></div>
      <?= area_chart(array_values($days), $sub['previous_daily']) ?>
      <div class="axis mono"><?php $keys = array_keys($days); foreach ([0, .25, .5, .75, 1] as $f): ?><span><?= h(date('d.m.', strtotime($keys[(int) round($f * (count($keys) - 1))]))) ?></span><?php endforeach; ?></div>
    </section>
    <section class="card" style="--d:6"><div class="cardhead"><h2>Weg zur Kooperation</h2><span class="muted small">Influencer + Shops</span></div>
      <?php $prevN = null; $first = max(1, $funnel['Kontakte']); foreach ($funnel as $stage => $n): $rate = $prevN ? round($n / $prevN * 100) : null; ?>
        <?php if ($prevN !== null && $prevN - $n > 0): ?><p class="lost small">− <?= $prevN - $n ?> unterwegs verloren</p><?php endif; ?>
        <div class="fstep"><span class="fl"><?= h($stage) ?></span><div class="fbar"><i style="--w:<?= max(4, $n / $first * 100) ?>%"><b><?= $n ?></b></i></div>
          <span class="fr <?= $rate !== null && $rate < 30 ? 'late' : '' ?>"><?= $rate === null ? '100 %' : $rate . ' %' ?><small><?= $rate === null ? 'Start' : 'weiter' ?></small></span></div>
      <?php $prevN = $n; endforeach; ?>
      <p class="fsum small"><span class="muted">Kontakt → Zusage</span><b><?= $funnel['Kontakte'] ? round($funnel['Zusage'] / $funnel['Kontakte'] * 100, 1) : 0 ?> %</b></p>
    </section>
  </div>

  <div class="cols three">
    <section class="card" style="--d:7"><div class="cardhead"><h2>Was auffällt</h2><span class="muted small">aus dem Zeitraum berechnet</span></div>
      <ul class="plain insights"><?php foreach (admin_insights($S) as [$lvl, $txt, $link]): ?>
        <li class="i-<?= $lvl ?>"><span class="pin"></span><?php if ($link): ?><a href="<?= h($link) ?>"><?= h($txt) ?><span class="chev">›</span></a><?php else: ?><span><?= h($txt) ?></span><?php endif; ?></li>
      <?php endforeach; ?></ul></section>
    <section class="card" style="--d:8"><div class="cardhead"><h2>Meistgewünscht</h2><a href="?p=feedback" class="small">Alle</a></div>
      <?php if (!$topVotes): ?><p class="muted">Noch keine Stimmen.</p><?php endif; ?>
      <?php foreach ($topVotes as $id => $n): ?><div class="bar"><span><?= h(VOTE_LABELS[$id] ?? $id) ?></span><i style="--w:<?= round($n / $vmax * 100) ?>%"></i><b class="mono"><?= $n ?></b></div><?php endforeach; ?>
    </section>
    <section class="card money" style="--d:9"><h2>Umsatz im Monat</h2>
      <div class="kv"><b>0,00 €</b></div>
      <p class="muted">Abos laufen ab App-Start über Apple und Google, die Zahlen kommen dann über RevenueCat.</p>
      <p class="small"><?php if ($plans): ?><?= h(implode(' · ', array_map(fn($pl) => $pl['name'] . ($pl['preis'] ? ' ' . $pl['preis'] . ' €' : ''), $plans))) ?><?php else: ?><a href="?p=plans&amp;edit=new">Abo-Pläne anlegen</a><?php endif; ?></p>
    </section>
  </div>

  <div class="cols three">
    <section class="card" style="--d:10"><div class="cardhead"><h2>Fällig: Nachfassen</h2><span class="tag"><?= count($S['outreach']['due']) ?></span></div>
      <?php if (!$S['outreach']['due']): ?><p class="muted">Nichts fällig in den nächsten 3 Tagen.</p><?php endif; ?>
      <ul class="plain"><?php foreach ($S['outreach']['due'] as $r): ?>
        <li><a href="?p=<?= $r['bereich'] ?>&amp;contact=<?= (int) $r['id'] ?>"><?= h($r['name']) ?></a>
        <span class="tag"><?= $r['bereich'] === 'shops' ? 'Shop' : 'Influencer' ?></span>
        <span class="mono push <?= $r['naechster_schritt'] < date('Y-m-d') ? 'late' : '' ?>"><?= h(date('d.m.', strtotime($r['naechster_schritt']))) ?></span></li>
      <?php endforeach; ?></ul></section>
    <section class="card" style="--d:11"><div class="cardhead"><h2>Redaktionsplan</h2><a href="?p=content" class="small">Plan</a></div>
      <?php if (!$S['content']['next_14_days']): ?><p class="muted">Nichts geplant. <a href="?p=content&amp;edit=new">Beitrag anlegen</a></p><?php endif; ?>
      <ul class="plain"><?php foreach ($S['content']['next_14_days'] as $r): ?>
        <li><span class="date mono"><?= h(date('d.m.', strtotime($r['datum']))) ?></span>
        <a class="grow" href="?p=content&amp;edit=<?= (int) $r['id'] ?>"><?= h($r['titel'] ?: '(ohne Titel)') ?></a>
        <span class="tag s-<?= h($r['status']) ?>"><?= h(opt_label($SCHEMA['content']['fields']['status'], $r['status'])) ?></span></li>
      <?php endforeach; ?></ul></section>
    <section class="card" style="--d:12"><h2>Letzte Aktivität</h2>
      <?php if (!$S['recent']): ?><p class="muted">Noch nichts passiert.</p><?php endif; ?>
      <ul class="plain feed"><?php foreach ($S['recent'] as $r): ?><li><span class="grow"><?= h(['subscribers' => 'Anmeldung bestätigt', 'feedback' => 'Neue Abstimmung', 'influencer' => 'Influencer', 'shops' => 'Shop', 'content' => 'Beitrag'][$r['bereich']]) ?><?= $r['name'] ? ' <b>' . h($r['name']) . '</b>' : '' ?></span><?php if ($r['status'] && isset($SCHEMA[$r['bereich']])): ?><span class="tag s-<?= h($r['status']) ?>"><?= h(opt_label($SCHEMA[$r['bereich']]['fields']['status'], $r['status'])) ?></span><?php endif; ?><span class="mono muted small"><?= h(date('d.m. H:i', strtotime($r['t'] . ' UTC'))) ?></span></li><?php endforeach; ?></ul>
    </section>
  </div>

<?php
// ===== Anmeldungen =====
elseif ($p === 'subscribers'):
    $rows = $db->query('SELECT id, email, status, source, created_at, confirmed_at FROM subscribers ORDER BY id DESC')->fetchAll();
?>
  <div class="head"><span></span><a class="btn ghost" href="?p=subscribers&amp;csv=1">CSV-Export</a></div>
  <p class="intro">Früh-Zugang von vialnote.de mit Double-Opt-In. Unbestätigte Adressen löscht das System nach 7 Tagen. Löschen hier entfernt die Adresse vollständig (z. B. bei Auskunfts- oder Löschanfrage).</p>
  <div class="card tablewrap"><table><thead><tr><th>E-Mail</th><th>Status</th><th>Quelle</th><th>Angemeldet</th><th>Bestätigt</th><th></th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr><td><?= h($r['email']) ?></td>
    <td><span class="tag s-<?= h($r['status']) ?>"><?= $r['status'] === 'confirmed' ? 'bestätigt' : 'unbestätigt' ?></span></td>
    <td><?= h($r['source']) ?></td><td class="mono"><?= h($r['created_at']) ?></td><td class="mono"><?= h($r['confirmed_at']) ?></td>
    <td><?= del_form('subscribers', (int) $r['id'], $csrf) ?></td></tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="6" class="muted">Noch keine Anmeldungen.</td></tr><?php endif; ?>
  </tbody></table></div>

<?php
// ===== Wünsche & Abstimmung =====
elseif ($p === 'feedback'):
    $rows = $db->query('SELECT * FROM feedback ORDER BY id DESC')->fetchAll();
    $votes = array_fill_keys(array_keys(VOTE_LABELS), 0);
    $tools = [];
    foreach ($rows as $r) {
        foreach ((array) json_decode($r['votes'], true) as $id) $votes[$id] = ($votes[$id] ?? 0) + 1;
        if ($r['current_tool']) $tools[$r['current_tool']] = ($tools[$r['current_tool']] ?? 0) + 1;
    }
    arsort($votes);
    arsort($tools);
    $max = max(1, ...array_values($votes));
?>

  <p class="intro"><?= count($rows) ?> Teilnahmen. Jede Person wählt bis zu 3 Funktionen.</p>
  <div class="cols">
    <section class="card"><h2>Ranking der Funktionen</h2>
      <?php foreach ($votes as $id => $n): ?><div class="bar"><span><?= h(VOTE_LABELS[$id] ?? $id) ?></span><i style="--w:<?= round($n / $max * 100) ?>%"></i><b class="mono"><?= $n ?></b></div><?php endforeach; ?>
    </section>
    <section class="card"><h2>Womit dokumentieren sie heute?</h2>
      <?php if (!$tools): ?><p class="muted">Noch keine Angaben.</p><?php endif; ?>
      <?php $tmax = max(1, ...array_values($tools ?: [0])); foreach ($tools as $id => $n): ?><div class="bar"><span><?= h(TOOL_LABELS[$id] ?? $id) ?></span><i style="--w:<?= round($n / $tmax * 100) ?>%"></i><b class="mono"><?= $n ?></b></div><?php endforeach; ?>
    </section>
  </div>
  <h2 class="sub">Freitext-Wünsche</h2>
  <div class="card tablewrap"><table><thead><tr><th>Datum</th><th>Wunsch</th><th>Gewählt</th><th></th></tr></thead><tbody>
  <?php $n = 0; foreach ($rows as $r): if (!$r['wish']) continue; $n++; ?><tr><td class="mono"><?= h(substr($r['created_at'], 0, 10)) ?></td><td class="pre"><?= h($r['wish']) ?></td>
    <td><?= h(implode(', ', array_map(fn($i) => VOTE_LABELS[$i] ?? $i, (array) json_decode($r['votes'], true)))) ?></td><td><?= del_form('feedback', (int) $r['id'], $csrf) ?></td></tr>
  <?php endforeach; if (!$n): ?><tr><td colspan="4" class="muted">Noch keine Freitext-Wünsche.</td></tr><?php endif; ?>
  </tbody></table></div>

<?php
// ===== Schlüssel und IDs =====
elseif ($p === 'keys'):
    // Wert und Herkunft: config.php geht wie im Backend vor. Angezeigt wird höchstens das Ende.
    $val = fn(string $k) => (string) cfg($k) ?: setting($k);
    $end = fn(string $v) => $v === '' ? '' : 'endet auf …' . substr($v, -4);
    $eu = ai_provider() === 'bedrock';
    $hasApp = (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='app_users'")->fetchColumn(); // created by the first app sign-up
    $users = $hasApp ? (int) $db->query('SELECT COUNT(*) FROM app_users')->fetchColumn() : 0;
    $paid = $hasApp ? (int) $db->query("SELECT COUNT(*) FROM app_users WHERE plan IN ('pro','lifetime')")->fetchColumn() : 0;
    // teile: Bezeichnung => Anzeige, leer = fehlt. link = wird auf einer anderen Seite verwaltet.
    $KEYS = [
        'Künstliche Intelligenz' => [
            'anthropic' => ['name' => 'Anthropic (Claude)', 'zweck' => 'KI-Coach und Essens-KI in der App, KI-Assistent im Dashboard.', 'teile' => ['API-Schlüssel' => $end($val('anthropic_api_key'))],
                'cfg' => (bool) cfg('anthropic_api_key'), 'feld' => 'api_key', 'ph' => 'sk-ant-…', 'action' => 'key', 'optional' => $eu,
                'hilfe' => 'Schlüssel aus <a href="https://platform.claude.com/settings/keys" target="_blank" rel="noopener">platform.claude.com</a> einfügen. Er wird beim Speichern getestet.', 'weg' => 'Ohne diesen Schlüssel stehen Coach, Essens-KI und Assistent still.'],
            'bedrock' => ['name' => 'Amazon Bedrock (KI in der EU)', 'zweck' => $eu ? 'Aktiv: Alle KI-Anfragen laufen über Server in der EU.' : 'Vorbereitet für später. Bis zum Umschalten läuft alles über Anthropic (USA).', 'teile' => ['API-Schlüssel' => $end($val('bedrock_api_key'))],
                'cfg' => (bool) cfg('bedrock_api_key'), 'feld' => 'bedrock_key', 'ph' => 'ABSK…', 'action' => 'bedrock', 'optional' => !$eu, 'fest' => $eu,
                'hilfe' => 'Schlüssel in der <a href="https://console.aws.amazon.com/bedrock/home?region=eu-central-1#/api-keys/long-term/create" target="_blank" rel="noopener">Amazon-Konsole</a> anlegen und hier einfügen. Beim Speichern wird er echt getestet (dauert bis zu eineinhalb Minuten).', 'weg' => ''],
        ],
        'App-Käufe' => [
            'revenuecat' => ['name' => 'RevenueCat', 'zweck' => "Schaltet Pro und Lifetime nach dem Kauf frei. $users App-Konten, davon $paid mit Pro oder Lifetime.", 'teile' => ['Geheimer Schlüssel' => $end($val('revenuecat_secret'))],
                'cfg' => (bool) cfg('revenuecat_secret'), 'feld' => 'rc_key', 'ph' => 'sk_…', 'action' => 'rc',
                'hilfe' => 'In <a href="https://app.revenuecat.com" target="_blank" rel="noopener">RevenueCat</a> unter Project → API keys einen geheimen Schlüssel anlegen und hier einfügen.', 'weg' => 'Ohne diesen Schlüssel werden Käufe in der App nicht mehr freigeschaltet.'],
        ],
        'Anmeldung in der App' => [
            'apple' => ['name' => 'Mit Apple anmelden', 'zweck' => 'Widerruft den Apple-Zugang, wenn jemand sein Konto löscht. Das verlangt Apple.', 'teile' => ['Key-ID' => $val('apple_kid'), 'Schlüssel (.p8)' => $val('apple_p8') !== '' ? 'gespeichert' : ''],
                'cfg' => (bool) cfg('apple_p8'), 'feld' => 'apple_kid', 'ph' => 'Key-ID', 'action' => 'apple',
                'hilfe' => 'Key-ID und den ganzen Inhalt der .p8-Datei einfügen, mit der ersten und letzten Zeile.', 'weg' => 'Apple gibt die .p8-Datei nur einmal heraus. Ohne deine eigene Kopie brauchst du danach einen neuen Schlüssel.'],
        ],
        'Kanäle' => [
            'instagram' => ['name' => 'Instagram', 'zweck' => 'Postet freigegebene Beiträge automatisch.', 'teile' => ['Zugangsschlüssel' => $end(ig_get('ig_token')), 'Konto' => ig_get('ig_username') !== '' ? '@' . ig_get('ig_username') : ''], 'link' => '?p=instagram'],
            'mail' => ['name' => 'E-Mail-Postfächer', 'zweck' => 'Mails lesen, beantworten und Kontakte anschreiben.', 'teile' => ['Postfach' => implode(', ', mail_db()->query('SELECT email FROM a_postfach ORDER BY id')->fetchAll(PDO::FETCH_COLUMN))], 'link' => '?p=mail'],
            'telegram' => ['name' => 'Telegram', 'zweck' => 'Nachrichten an Tester und Rückmeldungen über den Bot.', 'teile' => ['Bot-Token' => $end(ig_get('tg_token')), 'Bot' => ig_get('tg_bot') !== '' ? '@' . ig_get('tg_bot') : '', 'Kanal' => ig_get('tg_chat') !== '' ? (ig_get('tg_title') ?: 'verbunden') : ''], 'link' => '?p=testers&msg=1'],
        ],
    ];
    $state = function (array $k): array {
        $n = count(array_filter($k['teile'], 'strlen'));
        if ($n === count($k['teile'])) return ['ok', 'hinterlegt'];
        if ($n) return ['miss', 'unvollständig'];
        return empty($k['optional']) ? ['miss', 'fehlt'] : ['opt', 'nicht nötig'];
    };
    $all = array_merge(...array_values($KEYS));
    $need = array_filter($all, fn($k) => empty($k['optional']));
    $have = count(array_filter($need, fn($k) => $state($k)[0] === 'ok')); ?>

  <div class="card keysum"><div><b><?= $have ?> von <?= count($need) ?> hinterlegt</b><p class="small muted"><?= $have === count($need) ? 'Alles Nötige ist da.' : 'Was fehlt, ist unten gelb markiert.' ?> Schlüssel liegen geschützt auf dem Server und werden nie ganz angezeigt.</p></div>
    <div class="chips"><?php foreach ($all as $id => $k): $s = $state($k); ?><a class="chip key-<?= $s[0] ?>" href="#k-<?= $id ?>"><i class="keydot" aria-hidden="true"></i><?= h($k['name']) ?><span class="sr">: <?= $s[1] ?></span></a><?php endforeach; ?></div></div>

  <?php foreach ($KEYS as $group => $items): ?><h2 class="sub"><?= h($group) ?></h2>
  <?php foreach ($items as $id => $k): $s = $state($k); $some = (bool) array_filter($k['teile'], 'strlen'); ?>
  <div class="card keycard key-<?= $s[0] ?>" id="k-<?= $id ?>">
    <div class="cardhead"><h3><i class="keydot" aria-hidden="true"></i><?= h($k['name']) ?></h3><span class="tag <?= ['ok' => 's-erledigt', 'miss' => 's-offen', 'opt' => ''][$s[0]] ?>"><?= $s[1] ?></span></div>
    <p class="small muted"><?= h($k['zweck']) ?></p>
    <dl><?php foreach ($k['teile'] as $label => $v): ?><div><dt><?= h($label) ?></dt><dd<?= $v === '' ? ' class="muted"' : '' ?>><?= $v === '' ? 'nicht hinterlegt' : h($v) ?></dd></div><?php endforeach; ?></dl>
    <?php if (isset($k['link'])): ?><a class="btn ghost" href="<?= h($k['link']) ?>"><?= $some ? 'Verwalten' : 'Einrichten' ?></a>
    <?php elseif ($k['cfg']): ?><p class="small muted">Steht fest in der Server-Konfiguration und wird dort geändert.</p>
    <?php else: $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="p" value="keys">'; ?>
    <details<?= $s[0] === 'miss' ? ' open' : '' ?>><summary><?= $some ? 'Ersetzen oder entfernen' : 'Eintragen' ?></summary>
      <p class="small muted"><?= $k['hilfe'] ?></p>
      <form method="post" class="form" data-once><?= $hidden ?>
        <?php if ($id === 'apple'): ?><textarea name="apple_p8" rows="3" placeholder="-----BEGIN PRIVATE KEY----- …" autocomplete="off" spellcheck="false" aria-label="Inhalt der .p8-Datei" required></textarea><?php endif; ?>
        <span class="row wrap"><input type="<?= $id === 'apple' ? 'text' : 'password' ?>" name="<?= $k['feld'] ?>" placeholder="<?= $k['ph'] ?>"<?= $id === 'apple' ? ' maxlength="10"' : '' ?> autocomplete="off" spellcheck="false" aria-label="<?= h($k['name'] . ': ' . array_key_first($k['teile'])) ?>" required><button name="action" value="save_<?= $k['action'] ?>" class="btn"><?= $some ? 'Ersetzen' : 'Speichern' ?></button></span>
      </form>
      <?php if ($some && empty($k['fest'])): ?><form method="post" data-confirm="<?= h(trim($k['name'] . ' wirklich entfernen? ' . $k['weg'])) ?>"><?= $hidden ?><button name="action" value="delete_<?= $k['action'] ?>" class="link danger">Schlüssel entfernen</button></form><?php endif; ?>
    </details><?php endif; ?>
  </div>
  <?php endforeach; if ($group === 'Anmeldung in der App'): ?><p class="small muted">Google-Anmeldung und Passkeys brauchen hier keinen Schlüssel, ihre IDs sind fest eingebaut.</p><?php endif; endforeach; ?>

<?php
// ===== KI-Assistent =====
elseif ($p === 'ai'): ?>

  <p class="intro">Schreibt Mails, Captions, Skripte, Antworten und Ideen im Vialnote-Ton. Feste Regeln: keine Heilversprechen, keine Dosierangaben, keine Werbung für Substanzen oder Shops. Ergebnisse immer gegenlesen.</p>
  <?php if (ai_provider_key() === ''): ?><p class="card warn">Es ist noch kein KI-Schlüssel hinterlegt. <a href="?p=keys#k-anthropic">Unter Schlüssel eintragen</a></p><?php endif; ?>
  <div class="card form ai">
    <div class="chips">
      <?php foreach (['10 Ideen für Instagram-Reels über Vorrat und Nachbestellen, je mit Hook', 'Wochenplan mit 5 Posts für TikTok und Instagram zum Früh-Zugang', 'Newsletter an die Früh-Zugang-Liste: Stand der Entwicklung, Dank fürs Abstimmen', 'Nachfass-Mail an einen Influencer, der nach 7 Tagen nicht geantwortet hat', 'Antwort auf die Frage: Ist Vialnote ein Medizinprodukt?'] as $chip): ?><button type="button" class="chip" data-chip><?= h($chip) ?></button><?php endforeach; ?>
    </div>
    <label>Was soll die KI schreiben?<textarea id="ai-free" rows="4" placeholder="z. B. Schreibe eine Caption zum Thema Spritzstellen-Rotation"></textarea></label>
    <div class="actions"><button type="button" class="btn" data-ai="free" data-ai-extra="ai-free" data-ai-out="ai-out">Schreiben</button><span class="muted small" data-ai-status></span></div>
    <label>Ergebnis<textarea id="ai-out" rows="16"></textarea></label>
    <div class="actions"><button type="button" class="btn ghost" data-copy="ai-out">Kopieren</button></div>
  </div>

<?php
// ===== KI-Kosten =====
elseif ($p === 'kosten'):
    $range = in_array((int) ($_GET['range'] ?? 30), [7, 30, 90], true) ? (int) ($_GET['range'] ?? 30) : 30;
    $K = ai_costs($db, $range);
    $total = array_sum(array_column($K['rows'], 'eur'));
    $eur = fn(float $v) => $v > 0 && $v < 1 ? number_format($v * 100, 2, ',', '.') . ' ct' : number_format($v, 2, ',', '.') . ' €';
    $num = fn($n) => number_format((float) $n, 0, ',', '.');
    $of = fn(string ...$f) => array_filter($K['rows'], fn($r) => in_array($r['feature'], $f, true));
    $coach = $of('coach'); $msgs = array_sum(array_column($coach, 'calls'));
    $perMsg = $msgs ? array_sum(array_column($of('coach', 'coach_check'), 'eur')) / $msgs : 0;
    $cheap = array_sum(array_map(fn($r) => str_starts_with($r['model'], 'claude-haiku') ? $r['calls'] : 0, $coach));
    $in = array_sum(array_map(fn($r) => $r['input'] + $r['cache_write'] + $r['cache_read'], $coach)); $read = array_sum(array_column($coach, 'cache_read'));
    $top = $coach ? max(array_column($coach, 'max_eur')) : 0;
    $dayTotals = array_map(fn($d) => array_sum(array_column($d, 'eur')) * 100, $K['daily']);
    $cols = array_values(array_filter(array_keys(AI_FEATURES), fn($f) => $of($f))); ?>
  <p class="intro">Was die KI bei Anthropic kostet, gerechnet aus den Tokens jeder Antwort. Gespeichert werden nur Tagessummen je Funktion und Modell, keine Chat-Inhalte und keine Nutzer. <?= $K['since'] ? 'Gezählt wird seit ' . h(date('d.m.Y', strtotime($K['since']))) . '.' : 'Noch keine Zahlen: Gezählt wird ab der nächsten KI-Antwort.' ?></p>
  <div class="kpis">
    <div class="card kpi hero"><span>Kosten der letzten <?= $range ?> Tage</span><div class="kv"><b><?= $eur($total) ?></b></div><em><?= $num(array_sum(array_column($K['rows'], 'calls'))) ?> KI-Aufrufe</em></div>
    <div class="card kpi"><span>Coach je Antwort</span><div class="kv"><b><?= $msgs ? $eur($perMsg) : '–' ?></b></div><em><?= $msgs ? '150 im Monat wären ' . $eur($perMsg * 150) . ', das Jahresabo bringt ' . $eur(PRO_NET_MONTH) : 'noch keine Antwort' ?></em></div>
    <div class="card kpi"><span>Teuerste Coach-Antwort</span><div class="kv"><b><?= $msgs ? $eur($top) : '–' ?></b></div><em>Kostet eine Antwort im Schnitt über <?= $eur(PRO_NET_MONTH / 150) ?>, macht ein voll genutztes Jahresabo Verlust</em></div>
    <div class="card kpi"><span>Anteil günstiges Modell</span><div class="kv"><b><?= $msgs ? round($cheap / $msgs * 100) : '–' ?></b><small>%</small></div><em><?= $num($cheap) ?> von <?= $num($msgs) ?> Coach-Antworten</em></div>
    <div class="card kpi"><span>Aus dem Zwischenspeicher</span><div class="kv"><b><?= $in ? round($read / $in * 100) : '–' ?></b><small>%</small></div><em>der Coach-Eingabe, kostet nur 5 bis 10 % des normalen Preises</em></div>
  </div>
  <section class="card"><div class="cardhead"><h2>Kosten je Tag</h2><span class="muted small">in Cent</span></div>
    <?= area_chart(array_values($dayTotals), []) ?>
    <div class="axis mono"><?php $keys = array_keys($K['daily']); foreach ([0, .25, .5, .75, 1] as $f): ?><span><?= h(date('d.m.', strtotime($keys[(int) round($f * (count($keys) - 1))]))) ?></span><?php endforeach; ?></div></section>
  <h2 class="sub">Je Funktion und Modell</h2>
  <div class="card tablewrap"><table><thead><tr><th>Funktion</th><th>Modell</th><th>Aufrufe</th><th>Kosten</th><th>je Aufruf</th><th>Eingabe</th><th>davon Zwischenspeicher</th><th>Ausgabe</th></tr></thead><tbody>
  <?php foreach ($K['rows'] as $r): $all = $r['input'] + $r['cache_write'] + $r['cache_read']; ?><tr><td><?= h(AI_FEATURES[$r['feature']] ?? $r['feature']) ?></td><td><?= h($r['model']) ?></td><td class="mono"><?= $num($r['calls']) ?></td>
    <td class="mono"><?= ai_price($r['model']) ? $eur((float) $r['eur']) : '<span class="tag s-offen">Preis fehlt</span>' ?></td><td class="mono"><?= $r['calls'] && ai_price($r['model']) ? $eur($r['eur'] / $r['calls']) : '–' ?></td>
    <td class="mono"><?= $num($all) ?></td><td class="mono"><?= $num($r['cache_read']) ?></td><td class="mono"><?= $num($r['output']) ?></td></tr>
  <?php endforeach; if (!$K['rows']): ?><tr><td colspan="8" class="muted">Noch keine KI-Aufrufe gezählt.</td></tr><?php endif; ?>
  </tbody></table></div>
  <?php if ($cols): ?><h2 class="sub">Je Tag</h2>
  <div class="card tablewrap"><table><thead><tr><th>Tag</th><?php foreach ($cols as $f): ?><th><?= h(AI_FEATURES[$f]) ?></th><?php endforeach; ?><th>Summe</th></tr></thead><tbody>
  <?php foreach (array_reverse($K['daily'], true) as $day => $d): if (!$d) continue; ?><tr><td class="mono"><?= h(date('d.m.Y', strtotime($day))) ?></td>
    <?php foreach ($cols as $f): ?><td class="mono"><?= isset($d[$f]) ? $eur((float) $d[$f]['eur']) . ' <span class="muted small">' . $num($d[$f]['calls']) . '×</span>' : '–' ?></td><?php endforeach; ?><td class="mono"><b><?= $eur(array_sum(array_column($d, 'eur'))) ?></b></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>
  <p class="muted small">Ohne Steuern, umgerechnet mit 1 $ = <?= number_format(EUR_PER_USD, 2, ',', '') ?> €. Eingabe und Ausgabe sind in Tokens gezählt, das sind Textstücke von etwa 3 bis 4 Zeichen. Die Vorprüfung entscheidet, ob eine Frage an das günstige Modell gehen darf. Im Zwischenspeicher liegt Text, den die KI kurz vorher schon gelesen hat. Verbindlich ist die Abrechnung in der <a href="https://platform.claude.com" target="_blank" rel="noopener">Anthropic-Konsole</a>.</p>

<?php
// ===== Instagram: Verbindung und Automat =====
elseif ($p === 'instagram'):
    ig_cols();
    if (ig_get('ig_cron_key') === '') ig_set('ig_cron_key', bin2hex(random_bytes(20)));
    $igUser = ig_get('ig_username'); $igOn = ig_get('ig_paused') !== '1'; $igMax = (int) (ig_get('ig_daily_max') ?: 2);
    $cronUrl = rtrim((string) (cfg('ig_public_base') ?: 'https://www.vialnote.de'), '/') . '/api/ig.php?k=' . ig_get('ig_cron_key');
    $last = (int) ig_get('ig_last_run');
    $queue = $db->query("SELECT id, datum, uhrzeit, format, titel, status, ig_error, ig_container, link FROM a_content WHERE kanal='instagram' AND (status IN ('freigegeben','fehler') OR (status='veroeffentlicht' AND ig_published_at > datetime('now','-14 days'))) ORDER BY datum, uhrzeit")->fetchAll();
    $log = json_decode(ig_get('ig_log'), true) ?: []; ?>
  <p class="intro">Beiträge im <a href="?p=content">Redaktionsplan</a> mit Kanal Instagram, Datum, Uhrzeit, Caption und Medien bekommen den Status „Freigegeben“. Dann postet der Server sie zur eingetragenen Zeit selbst auf Instagram. Alles andere (Idee, Entwurf, Fertig, Geplant) geht nie automatisch raus.</p>
  <form method="post" class="card form keybox<?= $igUser ? '' : ' warn' ?>"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="instagram">
    <div><b>Verbindung</b><p class="small muted"><?php if ($igUser): ?>Verbunden mit <b>@<?= h($igUser) ?></b>. <?= ig_get('ig_host') === 'facebook' ? 'Verbunden über das Business-Portfolio (verbunden am ' . h(date('d.m.Y', (int) ig_get('ig_token_at'))) . ').' : 'Der Zugang wird jede Woche automatisch verlängert (zuletzt ' . h(date('d.m.Y', (int) ig_get('ig_token_at'))) . ').' ?><?php else: ?>Noch nicht verbunden. Zugangsschlüssel aus der Meta-App „Vialnote Poster“ (Anwendungsfälle → Instagram → Zugangsschlüssel generieren) hier einfügen. Er wird geschützt gespeichert und nie wieder angezeigt.<?php endif; ?></p></div>
    <span class="row"><input type="password" name="ig_token" placeholder="<?= $igUser ? 'Neuen Schlüssel einfügen, um ihn zu ersetzen' : 'IGAA…' ?>" autocomplete="off" spellcheck="false"><button name="action" value="ig_connect" class="btn">Verbinden</button><?php if ($igUser): ?><button name="action" value="ig_disconnect" class="btn ghost">Trennen</button><?php endif; ?></span>
  </form>
  <form method="post" class="card form keybox"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="instagram">
    <div><b>Automatisch posten</b><p class="small muted">Höchstens so viele Beiträge in 24 Stunden. Das neue Konto lieber langsam hochfahren.</p></div>
    <span class="row"><label class="check"><input type="checkbox" name="ig_on" value="1"<?= $igOn ? ' checked' : '' ?>> an</label>
      <label class="check">max. <input type="number" name="ig_daily_max" min="1" max="10" value="<?= $igMax ?>" style="width:70px"> pro Tag</label>
      <button name="action" value="ig_cfg" class="btn ghost">Speichern</button><button name="action" value="ig_run" class="btn ghost">Jetzt prüfen</button></span>
  </form>
  <div class="card form"><div class="cardhead"><h2>Zeitsteuerung (Cron)</h2><span class="muted small">zuletzt geprüft: <?= $last ? h(date('d.m. H:i', $last)) : 'noch nie' ?></span></div>
    <p class="small muted">Diese Adresse muss alle 5 Minuten aufgerufen werden (Cronjob im Timme-Kundenbereich oder cron-job.org). Sie postet nur, was freigegeben und fällig ist. Zusätzlich prüft jeder Besuch hier im Dashboard nebenbei.</p>
    <div class="row wrap"><input id="ig-cron" value="<?= h($cronUrl) ?>" readonly><button type="button" class="btn ghost" data-copy="ig-cron">Kopieren</button>
      <form method="post" class="inline" data-confirm="Neue Adresse erstellen? Die alte hört sofort auf zu funktionieren."><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="instagram"><button name="action" value="ig_newkey" class="btn ghost">Neue Adresse</button></form></div></div>
  <div class="card tablewrap"><table><thead><tr><th>Wann</th><th>Beitrag</th><th>Status</th></tr></thead><tbody>
  <?php foreach ($queue as $r): ?><tr><td class="mono"><?= $r['datum'] ? h(date('d.m.Y', strtotime($r['datum']))) : '' ?> <?= h($r['uhrzeit']) ?></td>
    <td><a href="?p=content&amp;edit=<?= (int) $r['id'] ?>"><?= h($r['titel'] ?: '(ohne Titel)') ?></a><?php if ($r['ig_error']): ?><br><span class="late small"><?= h($r['ig_error']) ?></span><?php endif; ?></td>
    <td><span class="tag s-<?= h($r['status']) ?>"><?= h(opt_label($SCHEMA['content']['fields']['status'], $r['status'])) ?></span><?php if ($r['link']): ?> <a href="<?= h($r['link']) ?>" target="_blank" rel="noopener">ansehen</a><?php elseif ($r['ig_container']): ?> <span class="muted small">wird verarbeitet</span><?php endif; ?></td></tr>
  <?php endforeach; if (!$queue): ?><tr><td colspan="3" class="muted">Nichts freigegeben. Im Redaktionsplan einen Instagram-Beitrag öffnen und Status „Freigegeben“ wählen.</td></tr><?php endif; ?>
  </tbody></table></div>
  <?php if ($log): ?><details class="card"><summary><b>Protokoll</b> <span class="muted small">letzte <?= count($log) ?> Einträge</span></summary><ul class="plain feed"><?php foreach ($log as $l): ?><li><span class="mono muted small"><?= h(date('d.m. H:i', strtotime($l[0]))) ?></span> <span class="grow"><?= h($l[1]) ?></span></li><?php endforeach; ?></ul></details><?php endif; ?>

<?php
// ===== App-Konten: Pro ohne Kauf freischalten (Testkonten) =====
elseif ($p === 'appusers'):
    $hasApp = (bool) $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='app_users'")->fetchColumn();
    if ($hasApp) comp_cols($db);
    $food = $hasApp && in_array('food', array_column($db->query('PRAGMA table_info(app_users)')->fetchAll(), 'name'), true) ? 'food' : '0';
    $q = trim((string) ($_GET['q'] ?? ''));
    $st = $hasApp ? $db->prepare("SELECT id, email, verified, plan, comp_plan, comp_until, created_at, $food AS food FROM app_users WHERE email LIKE ? ESCAPE '\\' ORDER BY comp_plan IS NULL, id DESC LIMIT 200") : null;
    if ($st) $st->execute(['%' . addcslashes($q, '%_\\') . '%']);
    $rows = $st ? $st->fetchAll() : [];
    $PN = ['free' => 'ohne Kauf', 'pro' => 'Pro (Store)', 'lifetime' => 'Lifetime (Store)']; ?>
  <p class="intro">Alle Konten aus der App. Mit „Freischalten“ bekommt ein Konto Pro oder Lifetime ohne Kauf, z. B. deine Testkonten oder Tester als Dankeschön. Mit Datum endet es danach von selbst, ohne Datum gilt es unbefristet. Das gilt sofort für den KI-Coach und alles, was Pro braucht, auch in der App-Version, die schon auf dem Handy ist.</p>
  <p class="intro">„Löschen“ entfernt ein Konto endgültig mit allen Daten auf dem Server. Ein Abo bei Apple oder Google wird dadurch nicht gekündigt, das kann nur die Person selbst im Store.</p>
  <form method="get" class="row"><input type="hidden" name="p" value="appusers"><input type="search" name="q" value="<?= h($q) ?>" placeholder="E-Mail suchen"><button class="btn ghost">Suchen</button></form>
  <div class="card tablewrap"><table><thead><tr><th>E-Mail</th><th class="hide-sm">Angelegt</th><th class="hide-sm">Gekauft</th><th>Freischaltung</th></tr></thead><tbody>
  <?php foreach ($rows as $r): ?><tr>
    <td><?= h($r['email']) ?><?php if (!$r['verified']): ?> <span class="tag s-offen" title="E-Mail noch nicht bestätigt">unbestätigt</span><?php endif; ?><br><form method="post" class="inline" data-confirm="<?= h("Konto {$r['email']} endgültig löschen?\n\nAlle Einträge, Fotos, das KI-Gedächtnis und die Anmeldungen auf dem Server sind dann weg. Das lässt sich nicht rückgängig machen."
        . ($r['plan'] === 'pro' || $r['food'] ? "\n\nACHTUNG: Dieses Konto hat ein laufendes Store-Abo. Es wird hier NICHT gekündigt. Die Person zahlt weiter, bis sie selbst bei Apple oder Google kündigt." : '')
        . ($r['plan'] === 'lifetime' ? "\n\nACHTUNG: Dieses Konto hat Lifetime im Store gekauft. Der Kauf wird dadurch nicht erstattet." : '')) ?>"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="appusers"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><button name="action" value="konto_del" class="link danger" aria-label="Konto <?= h($r['email']) ?> löschen">Löschen</button></form></td>
    <td class="mono hide-sm"><?= h(date('d.m.Y', strtotime($r['created_at'] . ' UTC'))) ?></td>
    <td class="hide-sm"><?= h($PN[$r['plan']] ?? $r['plan']) ?></td>
    <td><form method="post" class="inline" style="display:flex;flex-wrap:wrap;gap:6px;align-items:center"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="appusers"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="q" value="<?= h($q) ?>">
      <select name="comp" aria-label="Freischaltung für <?= h($r['email']) ?>"><option value="">keine</option><option value="pro"<?= $r['comp_plan'] === 'pro' ? ' selected' : '' ?>>Pro</option><option value="lifetime"<?= $r['comp_plan'] === 'lifetime' ? ' selected' : '' ?>>Lifetime</option></select>
      <label class="small check">bis <input type="date" name="until" value="<?= h($r['comp_until']) ?>"></label>
      <button name="action" value="comp" class="btn ghost">Speichern</button><?php if ($r['comp_plan']): $live = !$r['comp_until'] || $r['comp_until'] >= gmdate('Y-m-d'); ?> <span class="tag <?= $live ? 's-zusage' : 's-inaktiv' ?>"><?= $live ? 'aktiv' : 'abgelaufen' ?></span><?php endif; ?></form></td></tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="4" class="muted"><?= $hasApp ? 'Kein Konto gefunden.' : 'Noch keine App-Konten.' ?></td></tr><?php endif; ?>
  </tbody></table></div>

<?php
// ===== Downloads (vorbereitet) =====
elseif ($p === 'downloads'): ?>

  <div class="card prep"><span class="tag">Vorbereitet</span>
    <p>Hier erscheinen Downloads, aktive Nutzer und Länder, sobald die App in den Stores ist. Quellen dafür:</p>
    <ul><li><b>App Store Connect API</b> (Sales and Trends Reports) mit einem API-Schlüssel aus App Store Connect</li>
    <li><b>Google Play Console</b>: Statistik-Export über ein Google-Cloud-Dienstkonto</li>
    <li>Alternativ alles aus einer Hand über <b>RevenueCat</b>, falls ihr das für die Abos nutzt (siehe Zahlungen)</li></ul>
    <p class="muted">Ein Server-Job holt die Zahlen einmal täglich und speichert sie hier. Wird gebaut, wenn die Entwickler-Konten stehen.</p></div>

<?php
// ===== Zahlungen (vorbereitet) =====
elseif ($p === 'payments'): ?>

  <div class="card prep"><span class="tag">Vorbereitet</span>
    <p><b>In der App</b> müssen Abos und Lifetime über Apple und Google abgerechnet werden (In-App-Kauf, 15 % Provision im Small Business Program bzw. bei Abos). Eigene Zahlarten in der App sind dort nicht erlaubt.</p>
    <p><b>Für die Übersicht hier</b> bietet sich RevenueCat an: bündelt beide Stores, liefert Umsatz, aktive Abos, Kündigungen und meldet jede Änderung per Webhook an dieses Dashboard.</p>
    <p><b>Auf der Website</b> (optional, z. B. Lifetime-Vorverkauf) ginge ein Zahlungsanbieter wie Stripe. Wer im Web kauft, muss in der App freigeschaltet werden; das klappt ebenfalls über RevenueCat.</p>
    <p class="muted">Noch nichts festgelegt. Anbieter und Konten entscheidet ihr; danach kommen hier Umsatz, MRR, aktive Abos und Kündigungen hinein. Die Pakete pflegst du unter <a href="?p=plans">Abo-Pläne</a>.</p></div>

<?php
// ===== Kontakt vorbereiten (Outreach) =====
elseif ($def && isset($def['outreach']) && isset($_GET['contact'])):
    $st = $db->prepare('SELECT * FROM ' . tbl($p) . ' WHERE id=?');
    $st->execute([(int) $_GET['contact']]);
    $row = $st->fetch() ?: go("p=$p");
    $tpls = $db->prepare('SELECT * FROM a_templates WHERE zielgruppe=? ORDER BY name');
    $tpls->execute([$def['outreach']]);
    $tpls = $tpls->fetchAll();
    $sel = null;
    foreach ($tpls as $t) if ((int) ($_GET['tpl'] ?? $tpls[0]['id']) === (int) $t['id']) $sel = $t;
    $vars = $row;
    foreach ($def['fields'] as $f => $fd) if ($fd[1] === 'select' && $row[$f] !== null) $vars[$f] = opt_label($fd, $row[$f]);
    $subject = $sel ? fill((string) $sel['betreff'], $vars) : '';
    $body = $sel ? fill((string) $sel['text'], $vars) : '';
    if (!isset($_GET['tpl'])) { // eigener Text dieses Kontakts geht vor
        if (trim((string) ($row['mail_betreff'] ?? '')) !== '') $subject = $row['mail_betreff'];
        if (trim((string) ($row['mail_text'] ?? '')) !== '') $body = $row['mail_text'];
    }
    $draft = $_SESSION['mdraft'] ?? null;
    unset($_SESSION['mdraft']);
    if ($draft && $draft['back'] === "p=$p&contact=" . (int) $row['id']) ['betreff' => $subject, 'text' => $body] = $draft; else $draft = null;
    $boxen = mail_db()->query('SELECT * FROM a_postfach ORDER BY id')->fetchAll();
    $st = mail_db()->prepare("SELECT * FROM a_mails WHERE (k_art=? AND k_id=?) OR (?!='' AND ? IN (von, an)) ORDER BY zeit DESC LIMIT 100");
    $em = strtolower(trim((string) $row['email']));
    $st->execute([$p, $row['id'], $em, $em]);
    $verlauf = $st->fetchAll();
    $schon = array_filter($verlauf, fn($m) => $m['richtung'] === 'aus' && $m['status'] === 'gesendet');
?>
  <div class="head"><h2 class="pagetitle">Kontakt: <?= h($row['name']) ?></h2><a class="btn ghost" href="?p=<?= $p ?>&amp;edit=<?= (int) $row['id'] ?>">Daten bearbeiten</a></div>
  <p class="intro">Status: <span class="tag"><?= h(OUTREACH_STATUS[$row['status']] ?? 'ohne') ?></span>
    <?php if ($row['letzter_kontakt']): ?> · Letzter Kontakt <?= h(date('d.m.Y', strtotime($row['letzter_kontakt']))) ?><?php endif; ?>
    <?php if ($row['email']): ?> · <?= h($row['email']) ?><?php else: ?> · <span class="late">keine E-Mail hinterlegt</span><?php endif; ?></p>
  <div class="card ai-box">
    <div class="cardhead"><h2><span class="dot sm"></span> Mit KI schreiben</h2><span class="muted small">nutzt Plattform, Follower, Notizen und Absprachen</span></div>
    <div class="row"><input id="ai-extra" placeholder="Optional: Wunsch an die KI, z. B. lockerer, kürzer, auf Englisch, Rabattcode erwähnen"><button type="button" class="btn" data-ai="<?= $p ?>" data-ai-id="<?= (int) $row['id'] ?>" data-ai-extra="ai-extra" data-ai-out="m-body" data-ai-subject="m-subject">Entwurf erstellen</button></div>
    <span class="muted small" data-ai-status></span>
  </div>
  <?php if ($tpls): ?>
  <form method="get" class="row"><input type="hidden" name="p" value="<?= $p ?>"><input type="hidden" name="contact" value="<?= (int) $row['id'] ?>">
    <label>Vorlage <select name="tpl" data-autosubmit><?php foreach ($tpls as $t): ?><option value="<?= (int) $t['id'] ?>"<?= $sel && $sel['id'] === $t['id'] ? ' selected' : '' ?>><?= h($t['name']) ?></option><?php endforeach; ?></select></label>
    <noscript><button class="btn ghost">Laden</button></noscript></form>
  <?php endif; ?>
  <div class="card form">
    <label>Betreff<input id="m-subject" name="betreff" form="m-send" value="<?= h($subject) ?>"></label>
    <label>Text<textarea id="m-body" name="text" form="m-send" rows="14"><?= h($body) ?></textarea></label>
    <?php if (preg_match('/\{\w+\}/', $subject . $body)): ?><p class="late">Einige Platzhalter sind noch nicht befüllt. Bitte vor dem Senden ergänzen.</p><?php endif; ?>
    <?php if (!$row['email'] && in_array($row['plattform'] ?? '', ['tiktok', 'instagram'], true)): ?><p role="note"><b class="late">Nicht als Direktnachricht schicken.</b> <?= h($vars['plattform']) ?> kann solche Nachrichten blockieren und unser Konto sperren, und Werbung ohne Einladung kann abgemahnt werden. Nutze den Text nur per E-Mail oder Kontaktformular, wenn das Profil zu Kooperationen einlädt.</p><?php endif; ?>
    <?php if ($row['email'] && $boxen): ?>
    <form method="post" id="m-send" data-once data-confirm="Mail an <?= h($row['email']) ?> absenden? <?= $schon ? 'ACHTUNG: Du hast ' . h($row['name']) . ' am ' . mail_wann(reset($schon)['zeit']) . ' schon geschrieben.' : 'Ohne Zeitpunkt geht sie sofort raus.' ?>"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="mail"><input type="hidden" name="k_art" value="<?= h($p) ?>"><input type="hidden" name="k_id" value="<?= (int) $row['id'] ?>"><input type="hidden" name="nonce" value="<?= bin2hex(random_bytes(12)) ?>">
      <?= mail_sender($boxen, $draft['wann'] ?? '') ?><div class="actions"><button name="action" value="send" class="btn"><?= !empty($draft['wann']) ? 'Einplanen' : 'Jetzt senden' ?></button></div></form>
    <?php elseif ($row['email']): ?><p>Zum Senden von hier aus erst ein <a href="?p=mail&amp;box=new">Postfach verbinden</a>.</p><?php endif; ?>
    <div class="actions">
      <button type="button" class="btn ghost" data-copy="m-body">Text kopieren</button>
      <?php if ($row['email']): ?><a class="btn ghost" id="m-mailto" data-to="<?= h($row['email']) ?>" href="mailto:<?= h(rawurlencode($row['email'])) ?>?subject=<?= h(rawurlencode($subject)) ?>&amp;body=<?= h(rawurlencode($body)) ?>">In Mail-Programm öffnen</a><?php endif; ?>
      <form method="post" class="inline"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="<?= $p ?>"><input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
        <button name="action" value="contacted" class="btn ghost">Als angeschrieben markieren</button></form>
    </div>
    <p class="muted">„Als angeschrieben markieren“ brauchst du nur bei Kontaktformularen und anderen Wegen. Mails von hier und aus dem Webmail werden von selbst erkannt.</p>
  </div>
  <div class="card"><div class="cardhead"><h2>Mailverlauf</h2></div><?= mail_rows($verlauf, 'Noch keine Mails mit diesem Kontakt.') ?></div>

<?php
// ===== E-Mails =====
elseif ($p === 'mail'):
    $mdb = mail_db();
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="p" value="mail">';
    $boxen = $mdb->query('SELECT * FROM a_postfach ORDER BY id')->fetchAll();
    $draft = $_SESSION['mdraft'] ?? null;
    unset($_SESSION['mdraft']);
    if (isset($_GET['box'])):
        $b = $_SESSION['mbox'] ?? [];
        unset($_SESSION['mbox']);
        $bid = (int) $_GET['box'];
        foreach ($boxen as $x) if ((int) $x['id'] === $bid) $b += $x;
        $b += ['email' => $boxen ? '' : 'hallo@vialnote.de', 'name' => 'Cetin von Vialnote', 'signatur' => MAIL_SIGNATUR, 'host' => MAIL_HOST, 'login' => '']; ?>
  <div class="head"><h2 class="pagetitle"><?= $bid ? 'Postfach bearbeiten' : 'Postfach verbinden' ?></h2><a class="btn ghost" href="?p=mail">Zurück</a></div>
  <p class="intro">Für ein Postfach, das es bei Timme schon gibt. Die Zugangsdaten sind dieselben wie im Webmail. Beim Speichern wird geprüft, ob Lesen und Senden klappt; dabei geht keine Mail raus.</p>
  <form method="post" class="card form" data-once autocomplete="off"><?= $hidden ?><input type="hidden" name="id" value="<?= $bid ?>">
    <div class="grid2"><label>E-Mail-Adresse<input type="email" name="email" value="<?= h($b['email']) ?>"<?= $bid ? ' readonly' : '' ?> required></label>
    <label>Passwort des Postfachs<input type="password" name="pw" autocomplete="new-password"<?= $bid ? ' placeholder="unverändert"' : ' required' ?>></label></div>
    <label>Absendername<input name="name" maxlength="40" value="<?= h($b['name']) ?>"></label>
    <label>Signatur unter jeder Mail<textarea name="signatur" rows="5"><?= h($b['signatur']) ?></textarea></label>
    <details><summary>Server und Benutzername (nur ändern, wenn das Postfach woanders liegt)</summary><div class="grid2"><label>Mailserver<input name="host" value="<?= h($b['host']) ?>"></label><label>Benutzername (leer = E-Mail-Adresse)<input name="login" value="<?= h($b['login'] === $b['email'] ? '' : $b['login']) ?>"></label></div></details>
    <div class="actions"><button name="action" value="box_save" class="btn">Prüfen und speichern</button></div>
    <p class="muted small">Das Passwort wird verschlüsselt auf dem Server gespeichert und nie wieder angezeigt.</p>
  </form>
  <?php if ($bid): ?><form method="post" data-confirm="Postfach hier entfernen? Zugangsdaten, geplante Mails und die Kopien der Mails im Dashboard werden gelöscht. Beim Anbieter bleibt alles bestehen."><?= $hidden ?><input type="hidden" name="id" value="<?= $bid ?>"><button name="action" value="box_del" class="link danger">Postfach entfernen</button></form><?php endif; ?>

  <?php elseif (isset($_GET['id']) || isset($_GET['neu'])):
        $m = null;
        if (isset($_GET['id'])) {
            $st = $mdb->prepare('SELECT * FROM a_mails WHERE id=?'); $st->execute([(int) $_GET['id']]);
            $m = $st->fetch();
            if ($m['neu']) $mdb->prepare('UPDATE a_mails SET neu=0 WHERE id=?')->execute([$m['id']]);
        }
        $ein = $m && $m['richtung'] === 'ein';
        if ($draft && $draft['back'] !== ($m ? 'p=mail&id=' . (int) $m['id'] : 'p=mail&neu=1')) $draft = null;
        $kname = '';
        if ($m && isset(MAIL_KONTAKTE[$m['k_art'] ?? ''])) { $st = $db->prepare("SELECT name FROM a_{$m['k_art']} WHERE id=?"); $st->execute([$m['k_id']]); $kname = (string) $st->fetchColumn(); }
        if ($m) usort($boxen, fn($a, $b) => ((int) $b['id'] === (int) $m['box']) <=> ((int) $a['id'] === (int) $m['box']));
        $html = $ein && $boxen ? mail_html($m, $boxen[0]) : '';
        $bilder = isset($_GET['bilder']); ?>
  <div class="head"><h2 class="pagetitle"><?= $m ? h($m['betreff'] ?: '(ohne Betreff)') : 'Neue Mail' ?></h2><a class="btn ghost" href="?p=mail<?= $m ? '&amp;t=' . ($ein ? 'ein' : ($m['status'] === 'geplant' ? 'plan' : 'aus')) : '' ?>">Zurück</a></div>
  <?php if ($m): ?><div class="card"><p class="small">Von <b><?= h($m['von_name'] ?: $m['von']) ?></b><?= $m['von_name'] ? ' &lt;' . h($m['von']) . '&gt;' : '' ?> an <?= h($m['an']) ?><br><span class="muted"><?= $m['status'] === 'geplant' ? 'Geplant für ' : '' ?><?= h(mail_wann($m['zeit'])) ?> Uhr</span>
    <?php if (!in_array($m['status'], ['eingang', 'gesendet'], true)): ?> <span class="tag <?= in_array($m['status'], ['fehler', 'unklar', 'unzustellbar'], true) ? 's-absage' : 's-geplant' ?>"><?= h(MAIL_STATUS[$m['status']] ?? '') ?></span><?php endif; ?>
    <?php if ($kname !== ''): ?> · <a href="?p=<?= h($m['k_art']) ?>&amp;<?= $m['k_art'] === 'testers' ? 'edit' : 'contact' ?>=<?= (int) $m['k_id'] ?>">Kontakt: <?= h($kname) ?></a><?php endif; ?></p>
    <?php if ($m['fehler']): ?><p class="late"><?= h($m['fehler']) ?></p><?php endif; ?>
    <?php if ($m['spam']): ?><p class="late">Diese Mail lag im Spam-Ordner. Sei bei Links und Anhängen vorsichtig.</p><?php endif; ?>
    <?php if ($html): ?>
    <?php if (!$bilder && mail_netzbilder($html)): ?><p class="mailhinweis small"><span>Bilder sind ausgeblendet, weil der Absender sonst sieht, dass du die Mail geöffnet hast.</span> <a class="btn ghost" href="?p=mail&amp;id=<?= (int) $m['id'] ?>&amp;bilder=1">Bilder laden</a></p><?php endif; ?>
    <iframe class="mailrahmen" title="Inhalt der Mail" sandbox="allow-popups allow-popups-to-escape-sandbox" srcdoc="<?= h(mail_rahmen($html, $bilder)) ?>"></iframe>
    <?php else: ?><pre class="mailtext"><?= mail_links((string) $m['text'], 'target="_blank" rel="noopener noreferrer"') ?></pre><?php endif; ?>
    <?php if ($m['anhang']): ?><p class="small muted">Anhänge (im <a href="https://webmail.timmehosting.de" target="_blank" rel="noopener noreferrer">Webmail</a> öffnen): <?= h($m['anhang']) ?></p><?php endif; ?>
    <?php if ($html === null): ?><p class="small muted">Nur als Text: Die gestaltete Fassung war im Postfach gerade nicht zu holen.</p><?php endif; ?>
    <div class="actions"><?php if ($m['status'] === 'geplant'): ?><form method="post" class="inline"><?= $hidden ?><input type="hidden" name="id" value="<?= (int) $m['id'] ?>"><button name="action" value="stop" class="btn">Stoppen</button></form>
      <?php elseif (in_array($m['status'], ['fehler', 'unklar', 'gestoppt'], true)): ?><form method="post" class="inline" data-once data-confirm="Jetzt an <?= h($m['an']) ?> senden? <?= $m['status'] === 'unklar' ? 'ACHTUNG: Die Mail kann schon angekommen sein. Dann bekommt der Empfänger sie doppelt.' : 'Sie geht sofort raus.' ?>"><?= $hidden ?><input type="hidden" name="id" value="<?= (int) $m['id'] ?>"><button name="action" value="again" class="btn">Jetzt senden</button></form><?php endif; ?>
      <?php if ($m['status'] !== 'sendet'): ?><form method="post" class="inline" data-confirm="Mail hier löschen? Im Postfach selbst bleibt sie liegen."><?= $hidden ?><input type="hidden" name="id" value="<?= (int) $m['id'] ?>"><button name="action" value="mail_del" class="link danger">Löschen</button></form><?php endif; ?></div></div><?php endif; ?>
  <?php if (!$boxen): ?><p class="card">Erst ein <a href="?p=mail&amp;box=new">Postfach verbinden</a>.</p>
  <?php elseif (!$m || ($ein && $m['status'] === 'eingang') || $draft): ?>
  <form method="post" class="card form" data-once data-confirm="Mail absenden? Ohne Zeitpunkt geht sie sofort raus."><?php if ($m): ?><div class="cardhead"><h2>Antworten</h2></div><?php endif; ?><?= $hidden ?><input type="hidden" name="id" value="<?= (int) ($m['id'] ?? 0) ?>"><input type="hidden" name="nonce" value="<?= bin2hex(random_bytes(12)) ?>">
    <label>An<input type="email" name="an" value="<?= h($draft['an'] ?? $m['antwort_an'] ?? '') ?>" required></label>
    <?php if ($m && $m['antwort_an'] !== $m['von']): ?><p class="late">Achtung: Die Antwort geht an eine andere Adresse, als die Mail gekommen ist. Das hat der Absender so eingestellt.</p><?php endif; ?>
    <label>Betreff<input name="betreff" maxlength="200" value="<?= h($draft['betreff'] ?? ($m ? (preg_match('/^(re|aw):/i', (string) $m['betreff']) ? '' : 'Re: ') . $m['betreff'] : '')) ?>" required></label>
    <label>Text<textarea name="text" rows="12" required><?= h($draft['text'] ?? '') ?></textarea></label>
    <?= mail_sender($boxen, $draft['wann'] ?? '') ?><div class="actions"><button name="action" value="send" class="btn"><?= !empty($draft['wann']) ? 'Einplanen' : 'Jetzt senden' ?></button></div></form><?php endif; ?>

  <?php else:
        $tab = in_array($_GET['t'] ?? '', ['ein', 'aus', 'plan'], true) ? $_GET['t'] : 'kontakte';
        // Angeschrieben und beantwortet je Kontakt; von Hand markierte (Kontaktformulare) zählen mit
        $k = [];
        foreach (['influencer' => 'Influencer', 'shops' => 'Shop'] as $art => $lbl) foreach ($db->query("SELECT k.id, k.name, k.status, k.letzter_kontakt, '$art' AS art, '$lbl' AS lbl,
            (SELECT MIN(zeit) FROM a_mails m WHERE m.k_art='$art' AND m.k_id=k.id AND richtung='aus' AND status IN ('gesendet','unzustellbar')) AS raus,
            (SELECT MAX(status='unzustellbar') FROM a_mails m WHERE m.k_art='$art' AND m.k_id=k.id) AS tot,
            (SELECT MAX(zeit) FROM a_mails m WHERE m.k_art='$art' AND m.k_id=k.id AND richtung='ein' AND status='eingang') AS rein,
            (SELECT MIN(zeit) FROM a_mails m WHERE m.k_art='$art' AND m.k_id=k.id AND status='geplant') AS plan FROM a_$art k")->fetchAll() as $r)
            if ($r['raus'] || $r['plan'] || in_array($r['status'], ['angeschrieben', 'nachfassen', 'antwort', 'zusage', 'absage'], true)) $k[] = $r;
        usort($k, fn($a, $b) => strcmp(max((string) $b['rein'], (string) $b['raus'], (string) $b['letzter_kontakt']), max((string) $a['rein'], (string) $a['raus'], (string) $a['letzter_kontakt'])));
        $antw = array_filter($k, fn($r) => $r['rein'] || in_array($r['status'], ['antwort', 'zusage'], true));
        $angeschr = array_filter($k, fn($r) => $r['raus'] || in_array($r['status'], ['angeschrieben', 'nachfassen', 'antwort', 'zusage', 'absage'], true));
        $nPlan = (int) $mdb->query("SELECT COUNT(*) FROM a_mails WHERE status='geplant'")->fetchColumn(); ?>
  <div class="head"><span></span><span><?php if ($boxen): ?><form method="post" class="inline" data-once><?= $hidden ?><button name="action" value="fetch" class="btn ghost">Jetzt abrufen</button></form> <a class="btn ghost" href="?p=mail&amp;neu=1">Neue Mail</a> <?php endif; ?><a class="btn<?= $boxen ? ' ghost' : '' ?>" href="?p=mail&amp;box=new">+ Postfach</a></span></div>
  <?php if (!$boxen): ?><div class="card"><h2>Erstes Postfach verbinden</h2><p>Trag hallo@vialnote.de mit dem Passwort aus dem Webmail ein. Danach siehst du hier alle Mails, kannst antworten und Kontakte anschreiben.</p><a class="btn" href="?p=mail&amp;box=new">Postfach verbinden</a></div>
  <?php else: ?><div class="chips mailboxes"><?php foreach ($boxen as $b): ?><a class="chip key-<?= $b['fehler'] ? 'miss' : 'ok' ?>" href="?p=mail&amp;box=<?= (int) $b['id'] ?>"><i class="keydot" aria-hidden="true"></i><?= h($b['email']) ?> <small class="muted"><?= $b['geprueft'] ? 'Stand ' . h(date('d.m. H:i', strtotime($b['geprueft']))) : 'erster Abruf läuft' ?></small></a><?php endforeach; ?></div>
  <?php foreach ($boxen as $b) if ($b['fehler']): ?><p class="late"><?= h($b['email'] . ': ' . $b['fehler']) ?><?= $b['pause'] ? ' Der Abruf ist angehalten, bis du das Passwort neu einträgst.' : '' ?></p><?php endif; ?><?php endif; ?>
  <div class="kpis mailkpis"><?php foreach ([['Angeschrieben', count($angeschr), 'kontakte'], ['Geantwortet', count($antw), 'kontakte'], ['Geplant', $nPlan, 'plan'], ['Ungelesen', $NC['mail'], 'ein']] as [$l, $n, $t]): ?><a class="card kpi" href="?p=mail&amp;t=<?= $t ?>"><span><?= $l ?></span><b><?= (int) $n ?></b></a><?php endforeach; ?></div>
  <div class="seg mailtabs"><?php foreach (['kontakte' => 'Kontakte', 'ein' => 'Eingang', 'aus' => 'Gesendet', 'plan' => 'Geplant'] as $t => $l): ?><a href="?p=mail&amp;t=<?= $t ?>"<?= $tab === $t ? ' class="on" aria-current="page"' : '' ?>><?= $l ?></a><?php endforeach; ?></div>
  <?php if ($tab === 'kontakte'): ?>
  <div class="card tablewrap mailkontakte"><table><thead><tr><th>Kontakt</th><th>Status</th><th>Angeschrieben</th><th>Antwort</th><th>Geplant</th></tr></thead><tbody>
    <?php foreach ($k as $r): ?><tr><td><a href="?p=<?= $r['art'] ?>&amp;contact=<?= (int) $r['id'] ?>"><?= h($r['name'] ?: '(leer)') ?></a><br><span class="muted small"><?= $r['lbl'] ?></span></td><td><span class="tag s-<?= h($r['status']) ?>"><?= h(OUTREACH_STATUS[$r['status']] ?? 'ohne') ?></span></td>
      <td class="mono"><?= $r['raus'] ? h(date('d.m.Y', strtotime($r['raus']))) : ($r['letzter_kontakt'] && $r['status'] !== 'recherche' && $r['status'] !== 'entwurf' ? h(date('d.m.Y', strtotime($r['letzter_kontakt']))) . '<br><span class="muted small">von Hand</span>' : '–') ?><?= $r['tot'] ? '<br><span class="late small">unzustellbar</span>' : '' ?></td>
      <td class="mono"><?= $r['rein'] ? h(date('d.m.Y', strtotime($r['rein']))) : (in_array($r['status'], ['antwort', 'zusage'], true) ? 'ja' : '–') ?></td><td class="mono"><?= $r['plan'] ? h(date('d.m. H:i', strtotime($r['plan']))) : '–' ?></td></tr><?php endforeach; ?>
    <?php if (!$k): ?><tr><td colspan="5" class="muted">Noch niemand angeschrieben. Kontakte legst du unter <a href="?p=influencer">Influencer</a> oder <a href="?p=shops">Shops</a> an.</td></tr><?php endif; ?></tbody></table></div>
  <?php else: $w = ['ein' => "richtung='ein'", 'aus' => "richtung='aus' AND status!='geplant'", 'plan' => "status='geplant'"][$tab]; ?>
  <div class="card"><?= mail_rows($mdb->query("SELECT * FROM a_mails WHERE $w ORDER BY zeit " . ($tab === 'plan' ? 'ASC' : 'DESC') . ' LIMIT 200')->fetchAll(), ['ein' => 'Noch keine Mails.', 'aus' => 'Noch nichts gesendet.', 'plan' => 'Nichts geplant.'][$tab]) ?></div>
  <?php endif; endif; ?>

<?php
// ===== Postfach: was Tester dem Bot schreiben =====
elseif ($p === 'testers' && isset($_GET['inbox'])):
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="p" value="testers">';
    $inbox = tg_bot_db()->query("SELECT * FROM a_tg_inbox ORDER BY status='offen' DESC, id DESC LIMIT 200")->fetchAll();
    $votes = [];
    $leute = $db->query('SELECT id, name, konto_email, gmail FROM a_testers ORDER BY name')->fetchAll();
    foreach ($db->query('SELECT frage, antwort, COUNT(*) AS n FROM a_tg_umfrage GROUP BY frage, antwort')->fetchAll() as $v) $votes[$v['frage']][$v['antwort']] = (int) $v['n'];
?>
  <div class="head"><h2 class="pagetitle">Tester-Postfach</h2><span><a class="btn ghost" href="?p=testers&amp;msg=1">Nachricht an alle</a> <a class="btn ghost" href="?p=testers">Zurück</a></span></div>
  <p class="intro">Was Tester dem Bot schreiben. Deine Antwort geht nur an diese eine Person.</p>
  <?php foreach ($inbox as $m): ?><div class="card form tgmsg"><div class="cardhead"><h2><?= h($m['name']) ?> <span class="muted small"><?= h(TG_ARTEN[$m['art']] ?? 'Nachricht') ?> · <?= h(date('d.m. H:i', strtotime($m['created_at'] . ' UTC'))) ?></span></h2><span class="tag <?= $m['status'] === 'offen' ? 's-offen' : 's-erledigt' ?>"><?= $m['status'] === 'offen' ? 'offen' : 'erledigt' ?></span></div>
    <?php if ($m['text'] !== ''): ?><p><?= nl2br(h($m['text'])) ?></p><?php endif; ?>
    <?php if ($m['file_id']): ?><p><a href="api.php?r=tgfile&amp;id=<?= (int) $m['id'] ?>" target="_blank" rel="noopener">Foto ansehen</a></p><?php endif; ?>
    <?php if ($m['antwort']): ?><p class="muted small"><b>Deine Antwort:</b> <?= nl2br(h($m['antwort'])) ?></p><?php endif; ?>
    <?php if ($m['art'] === 'pro' && ($mail = tg_email($m['text'])) !== ''): $same = array_filter($leute, fn($t) => in_array($mail, [strtolower(trim((string) $t['konto_email'])), strtolower(trim((string) $t['gmail']))], true)); ?>
    <?php if ($same): ?><p class="small">🎁 Steht schon in der Tester-Liste bei <b><?= h(reset($same)['name']) ?></b>.</p><?php else: ?>
    <form method="post" class="row wrap"><?= $hidden ?><input type="hidden" name="id" value="<?= (int) $m['id'] ?>"><select name="tester" required aria-label="Tester zu dieser E-Mail"><option value="">Welcher Tester ist das?</option><?php foreach ($leute as $t): ?><option value="<?= (int) $t['id'] ?>"><?= h($t['name']) ?><?= $t['konto_email'] ? ' (bisher ' . h($t['konto_email']) . ')' : '' ?></option><?php endforeach; ?></select><button name="action" value="tg_konto" class="btn ghost">E-Mail übernehmen</button></form><?php endif; ?><?php endif; ?>
    <form method="post" data-once><?= $hidden ?><input type="hidden" name="id" value="<?= (int) $m['id'] ?>"><textarea name="text" rows="2" maxlength="3500" aria-label="Antwort an <?= h($m['name']) ?>" placeholder="Antwort schreiben …"></textarea>
      <div class="actions"><button name="action" value="tg_reply" class="btn">Antworten</button><button name="action" value="tg_done" class="btn ghost"><?= $m['status'] === 'offen' ? 'Erledigt' : 'Wieder öffnen' ?></button></div></form>
    <form method="post" class="inline" data-confirm="Nachricht wirklich löschen?"><?= $hidden ?><input type="hidden" name="id" value="<?= (int) $m['id'] ?>"><button name="action" value="tg_del" class="link danger">Löschen</button></form></div>
  <?php endforeach; if (!$inbox): ?><div class="card form"><p class="muted">Noch keine Nachrichten.</p></div><?php endif; ?>
  <?php $aktiv = $db->query('SELECT name, COUNT(*) AS n, MAX(created_at) AS last FROM a_tg_inbox GROUP BY chat_id ORDER BY n DESC LIMIT 10')->fetchAll(); if ($aktiv): ?>
  <div class="card tablewrap msghist" style="margin-bottom:18px"><table><thead><tr><th>Aktivste Tester</th><th>Nachrichten</th><th>Zuletzt</th></tr></thead><tbody>
  <?php foreach ($aktiv as $a): ?><tr><td><?= h($a['name']) ?></td><td><?= (int) $a['n'] ?></td><td class="small"><?= h(date('d.m.', strtotime($a['last'] . ' UTC'))) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
  <div class="card tablewrap msghist"><table><thead><tr><th>Umfrage im Bot</th><th>Antworten</th></tr></thead><tbody>
  <?php foreach (TG_UMFRAGE as $k => [$q, $opts]): ?><tr><td class="small"><?= h($q) ?></td><td class="small"><?= h(implode(' · ', array_map(fn($o) => "$o: " . ($votes[$k][$o] ?? 0), $opts))) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>

<?php
// ===== Dankeschön: 1 Jahr Pro für alle Tester =====
elseif ($p === 'testers' && isset($_GET['dank'])):
    $rows = $db->query("SELECT * FROM a_testers WHERE COALESCE(status, 'neu') != 'inaktiv' ORDER BY name")->fetchAll();
    $appOf = tester_app($db, $rows);
    $start = setting('tester_dank_start');
?>
  <div class="head"><h2 class="pagetitle">1 Jahr Pro für Tester</h2><span><a class="btn ghost" href="?p=testers&amp;msg=1&amp;vorlage=dank">Ankündigung</a> <a class="btn ghost" href="?p=testers">Zurück</a></span></div>
  <p class="intro">Vorgemerkt sind alle Tester außer „Inaktiv“, die bis zum Store-Start in der Liste stehen. <?= count($appOf) ?> von <?= count($rows) ?> haben ein App-Konto.</p>
  <form method="post" class="card form" data-confirm="Jetzt allen Testern mit App-Konto ein Jahr Pro freischalten?"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="testers">
    <label>Tag des Store-Starts<input type="date" name="start" required value="<?= h($start) ?>"></label>
    <div class="actions"><button name="action" value="dank" class="btn">Allen freischalten</button></div>
    <p class="muted small">Klick das erst, wenn der Start feststeht. Pro gilt ab dem Klick und endet ein Jahr nach dem Start von selbst, ohne Abo. Wer später ein Konto anlegt: einfach noch einmal klicken. Längere Freischaltungen werden nie gekürzt. Ein selbst gekauftes Abo läuft weiter, das kann nur der Tester im Store kündigen. „Ernährung KI“ ist nicht dabei.</p>
  </form>
  <div class="card tablewrap msghist"><table><thead><tr><th>Tester</th><th>App-E-Mail</th><th>Pro</th></tr></thead><tbody>
  <?php foreach ($rows as $r): $a = $appOf[$r['id']] ?? null; $mail = trim((string) ($r['konto_email'] ?: $r['gmail'])); ?><tr><td><a href="?p=testers&amp;edit=<?= (int) $r['id'] ?>"><?= h($r['name']) ?></a></td>
    <td class="small"><?= $mail === '' ? '<span class="tag s-offen">E-Mail fehlt</span>' : h($mail) . ($a ? '' : '<br><span class="tag s-offen">kein Konto damit</span>') ?></td>
    <td class="small"><?php if (!$a): ?>noch nicht möglich<?php elseif (!$a['comp_plan']): ?><?= $start !== '' && date('Y-m-d', strtotime($r['created_at'] . ' UTC')) > $start ? 'erst nach dem Start eingetragen, nicht dabei' : 'vorgemerkt' ?><?php else: ?><?= $a['comp_plan'] === 'lifetime' ? 'Lifetime' : 'Pro' ?> geschenkt, <?= $a['comp_until'] ? 'bis ' . h(date('d.m.Y', strtotime($a['comp_until']))) : 'unbefristet' ?><?php endif; ?><?= $a && $a['plan'] !== 'free' ? '<br><span class="muted">hat selbst gekauft: ' . ($a['plan'] === 'pro' ? 'Pro-Abo' : 'Lifetime') . '</span>' : '' ?></td></tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="3" class="muted">Noch keine Tester.</td></tr><?php endif; ?>
  </tbody></table></div>

<?php
// ===== Umfrage oder Wunsch-Abstimmung im Kanal =====
elseif ($p === 'testers' && isset($_GET['poll'])):
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="p" value="testers">';
    tg_bot_db();
    $polls = $db->query('SELECT * FROM a_tg_polls WHERE poll_id IS NOT NULL ORDER BY id DESC LIMIT 20')->fetchAll();
    $ideen = $db->query("SELECT text FROM a_tg_inbox WHERE art IN ('idee','umfrage') AND text != '' ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_COLUMN);
    [$pq, $po] = $_SESSION['tpoll'] ?? ['', ''];
    unset($_SESSION['tpoll']);
    if ($pq === '' && $_GET['poll'] === 'wuensche') $pq = 'Was sollen wir als Nächstes bauen?';
?>
  <div class="head"><h2 class="pagetitle">Umfrage im Kanal</h2><a class="btn ghost" href="?p=testers&amp;msg=1">Zurück</a></div>
  <form method="post" class="card form" data-confirm="Umfrage jetzt in den Kanal senden?" data-once><?= $hidden ?><input type="hidden" name="nonce" value="<?= bin2hex(random_bytes(8)) ?>">
    <label>Frage<input name="frage" maxlength="300" required value="<?= h($pq) ?>" placeholder="z. B. Welches Widget nutzt du?"></label>
    <?php if ($_GET['poll'] === 'wuensche' && $ideen): ?><div class="small"><b>Ideen aus dem Postfach, nur für dich sichtbar</b><ul><?php foreach ($ideen as $t): ?><li><?= h($t) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
    <label>Antworten, jede in eine eigene Zeile (2 bis 10)<textarea name="optionen" rows="7" required><?= h($po) ?></textarea></label>
    <div class="row wrap"><label class="check"><input type="checkbox" name="mehrfach" value="1"<?= $_GET['poll'] === 'wuensche' ? ' checked' : '' ?>> Mehrere Antworten erlauben</label></div>
    <div class="actions"><button name="action" value="tg_poll" class="btn"<?= ig_get('tg_chat') === '' ? ' disabled' : '' ?>>In den Kanal senden</button><a class="btn ghost" href="?p=testers&amp;poll=wuensche">Ideen aus dem Postfach ansehen</a></div>
    <p class="muted small">Umfragen sind anonym: Weder du noch andere Tester sehen, wer was gewählt hat. Schreib Ideen in eigenen Worten auf, denn was Tester dem Bot schicken, haben wir ihnen als vertraulich zugesagt. Frag nichts zu Gesundheit oder Dosierung.</p>
  </form>
  <?php if ($polls): ?><div class="card tablewrap msghist" style="margin-top:18px"><table><thead><tr><th>Gesendet</th><th>Frage</th><th>Ergebnis</th></tr></thead><tbody>
  <?php foreach ($polls as $o): ?><tr><td class="small"><?= h(date('d.m. H:i', strtotime($o['created_at'] . ' UTC'))) ?></td><td class="small"><?= h($o['frage']) ?></td><td class="small"><?php foreach (json_decode($o['ergebnis'], true) ?: [] as [$t, $n]): ?><?= h($t) ?>: <b><?= (int) $n ?></b><br><?php endforeach; ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>

<?php
// ===== Nachricht an alle Tester =====
elseif ($p === 'testers' && isset($_GET['msg'])):
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="p" value="testers">';
    $tgOn = ig_get('tg_chat') !== '';
    $members = null;
    if ($tgOn) try { $members = max(0, (int) tg_call('getChatMemberCount', ['chat_id' => ig_get('tg_chat')]) - 2); } catch (RuntimeException $e) { $tgErr = $e->getMessage(); } // ohne dich und den Bot
    $mails = tester_mail_list();
    $open = $db->query("SELECT name FROM a_testers WHERE (kontakt IS NULL OR kontakt='') AND COALESCE(status,'neu') != 'inaktiv'")->fetchAll(PDO::FETCH_COLUMN);
    $hist = tester_msgs()->query('SELECT * FROM a_tester_msgs ORDER BY id DESC LIMIT 20')->fetchAll();
    [$dSub, $dText] = $_SESSION['tmsg'] ?? ['', ''];
    unset($_SESSION['tmsg']);
    if (isset($_GET['version']) && $dText === '') [$dSub, $dText] = ['Neue Version von Vialnote', TG_VERSION . "\n\niPhone: App TestFlight öffnen, Vialnote, „Aktualisieren“\n" . tester_cfg('tester_link_iphone') . "\n\nAndroid: Play Store öffnen, Vialnote, „Aktualisieren“\n" . tester_cfg('tester_link_android') . (ig_get('tg_bot') !== '' ? "\n\nHakt etwas? Schreib unserem Bot: https://t.me/" . ig_get('tg_bot') : '')];
    if (($_GET['vorlage'] ?? '') === 'dank' && $dText === '') [$dSub, $dText] = ['Dein Dankeschön: 1 Jahr Pro', TG_DANK . (ig_get('tg_bot') !== '' ? "\n\nE-Mail schicken: https://t.me/" . ig_get('tg_bot') . ' („1 Jahr Pro“) oder an hallo@vialnote.de' : '')];
    foreach ($hist as $m) if ((int) $m['id'] === (int) ($_GET['from'] ?? 0)) [$dSub, $dText] = [$m['betreff'], $m['text']];
?>
  <div class="head"><h2 class="pagetitle">Nachricht an Tester</h2><a class="btn ghost" href="?p=testers">Zurück</a></div>
  <p class="row wrap"><a class="btn ghost" href="?p=testers&amp;msg=1&amp;version=1">🚀 Vorlage: neue Version</a><a class="btn ghost" href="?p=testers&amp;msg=1&amp;vorlage=dank">🎁 Vorlage: 1 Jahr Pro</a><a class="btn ghost" href="?p=testers&amp;poll=1">📊 Umfrage</a><a class="btn ghost" href="?p=testers&amp;poll=wuensche">🗳 Über Wünsche abstimmen</a><a class="btn ghost" href="?p=testers&amp;inbox=1">📥 Postfach</a></p>
  <form method="post" class="card form" data-confirm="Jetzt an die ausgewählten Tester senden?" data-once><?= $hidden ?><input type="hidden" name="nonce" value="<?= bin2hex(random_bytes(8)) ?>">
    <label>Text<textarea name="text" rows="9" maxlength="3500" required placeholder="z. B. Neue Version ist da: …"><?= h($dText) ?></textarea></label>
    <label>Betreff (nur für E-Mail)<input name="betreff" maxlength="150" value="<?= h($dSub ?: 'Neues zum Vialnote-Test') ?>"></label>
    <div class="row wrap">
      <label class="check"><input type="checkbox" name="tg" value="1"<?= $tgOn ? ' checked' : ' disabled' ?>> Telegram-Kanal <?= $tgOn ? '„' . h(ig_get('tg_title')) . '“' . ($members === null ? '' : " ($members Mitglieder)") : '(noch nicht verbunden)' ?></label>
      <label class="check"><input type="checkbox" name="mail" value="1"<?= $mails ? ' checked' : ' disabled' ?>> E-Mail (<?= count($mails) ?> Tester)</label></div>
    <?php if (isset($tgErr)): ?><p class="late"><?= h($tgErr) ?></p><?php endif; ?>
    <div class="actions"><button name="action" value="broadcast" class="btn">Senden</button></div>
    <p class="muted small">Jede Mail geht einzeln raus, niemand sieht andere Tester. E-Mails bekommen nur eingeladene Tester, bei denen „Neuigkeiten über“ auf E-Mail steht<?= $mails ? ': ' . h(implode(', ', $mails)) : '' ?>.</p>
    <?php if ($open): ?><p class="small">Noch nicht gefragt, ob Telegram oder E-Mail: <?= h(implode(', ', $open)) ?>. Schick ihnen einmal den Kanal-Link<?= $tgOn ? ' (unten)' : '' ?> oder trag beim Tester E-Mail ein, wenn das für sie passt.</p><?php endif; ?>
  </form>

  <div class="card form" style="margin-top:18px"><div class="cardhead"><h2>Telegram-Kanal</h2><span class="tag <?= $tgOn ? 's-erledigt' : 's-offen' ?>"><?= $tgOn ? 'verbunden' : 'offen' ?></span></div>
  <?php if (ig_get('tg_token') === ''): ?>
    <ol class="small"><li>In Telegram <a href="https://t.me/BotFather" target="_blank" rel="noopener">@BotFather</a> öffnen, <b>/newbot</b> schicken und einen Namen vergeben. Du bekommst einen Token.</li><li>In deinem Kanal: Administratoren, „Administrator hinzufügen“, den Bot suchen und bestätigen.</li><li>Token hier einfügen und verbinden.</li></ol>
    <form method="post" class="row wrap"><?= $hidden ?><input name="tg_token" type="password" autocomplete="off" placeholder="123456789:AA…" aria-label="Bot-Token" required><button name="action" value="tg_connect" class="btn">Verbinden</button></form>
  <?php else: ?>
    <p>Bot @<?= h(ig_get('tg_bot')) ?><?= $tgOn ? ' schreibt in „' . h(ig_get('tg_title')) . '“.' : ' ist erkannt, der Kanal fehlt noch.' ?></p>
    <?php if (ig_get('tg_invite') !== ''): ?><div class="row wrap"><input id="tg-inv" value="<?= h(ig_get('tg_invite')) ?>" readonly aria-label="Einladungslink"><button type="button" class="btn ghost" data-copy="tg-inv">Link kopieren</button></div>
    <p class="muted small">Tester, die auf der Anmeldeseite Telegram wählen, sehen diesen Link sofort. In der Einladung steht er auch.</p><?php endif; ?>
    <form method="post" class="actions"><?= $hidden ?><button name="action" value="<?= $tgOn ? 'tg_link' : 'tg_find' ?>" class="btn ghost"><?= $tgOn ? 'Neuer Einladungslink' : 'Kanal suchen' ?></button><button name="action" value="tg_disconnect" class="btn ghost">Trennen</button></form>
  <?php endif; ?></div>

  <?php if ($tgOn): ?><details class="card form testercfg"><summary><b>Kanal und Bot gestalten</b> <span class="muted small"><?= ig_get('tg_welcome_id') !== '' ? 'eingerichtet' : 'noch nicht eingerichtet' ?></span></summary>
    <form method="post" data-once><?= $hidden ?>
      <label>Kanal-Beschreibung (höchstens 255 Zeichen)<textarea name="tg_about" rows="4" maxlength="255"><?= h(ig_get('tg_about') ?: TG_DEFAULTS['tg_about']) ?></textarea></label>
      <label>Willkommenstext (oben im Kanal angeheftet)<textarea name="tg_welcome" rows="16" maxlength="3500"><?= h(ig_get('tg_welcome') ?: TG_DEFAULTS['tg_welcome']) ?></textarea></label>
      <div class="actions"><button name="action" value="tg_setup" class="btn">In Telegram übernehmen</button></div>
      <p class="muted small">Setzt auch das Vialnote-Icon, das Bot-Menü und das Postfach. Ist der Willkommenstext schon im Kanal, wird er still geändert. Feld leeren = Startwert zurück.</p>
    </form></details><?php endif; ?>

  <?php if ($hist): ?><div class="card tablewrap msghist" style="margin-top:18px"><table><thead><tr><th>Gesendet</th><th>Text</th><th>Ergebnis</th><th></th></tr></thead><tbody>
  <?php foreach ($hist as $m): ?><tr><td class="small"><?= h(date('d.m. H:i', strtotime($m['created_at'] . ' UTC'))) ?></td><td class="small"><?= h(mb_strimwidth($m['text'], 0, 120, '…')) ?></td><td class="small"><?= h($m['ergebnis']) ?></td><td class="right"><a href="?p=testers&amp;msg=1&amp;from=<?= (int) $m['id'] ?>" title="Text noch einmal verwenden">Kopie</a></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>

<?php
// ===== Tester einladen =====
elseif ($p === 'testers' && isset($_GET['invite'])):
    $st = $db->prepare('SELECT * FROM a_testers WHERE id=?');
    $st->execute([(int) $_GET['invite']]);
    $row = $st->fetch() ?: go('p=testers');
    $android = $row['geraet'] === 'android';
    $num = wa_number((string) $row['telefon']);
    $msg = tester_message($row);
    $needPlay = tester_needs_play($row);
    $playStep = $android && ($needPlay || $row['play_liste'] === 'ja'); // mit Google-Gruppe entfällt der Play-Schritt
?>
  <div class="head"><h2 class="pagetitle">Einladen: <?= h($row['name']) ?></h2><a class="btn ghost" href="?p=testers&amp;edit=<?= (int) $row['id'] ?>">Daten bearbeiten</a></div>
  <p class="intro"><span class="tag s-<?= h($row['status']) ?>"><?= h(TESTER_STATUS[$row['status']] ?? 'Neu') ?></span>
    · <?= $android ? 'Android' : ($row['geraet'] === 'iphone' ? 'iPhone' : '<span class="late">Gerät fehlt</span>') ?>
    <?= $num ? '· +' . h($num) : '' ?>
    · <?= ($to = tester_mail($row)) !== '' ? h($to) : '<span class="late">keine E-Mail erlaubt</span>' ?>
    <?php if ($row['eingeladen_am']): ?> · eingeladen am <?= h(date('d.m.Y', strtotime($row['eingeladen_am']))) ?><?php endif; ?></p>
  <?php if (!$row['geraet']): ?><p class="late">Bitte erst das Gerät eintragen, sonst weiß ich nicht, welcher Link in die Nachricht gehört (gerade: iPhone).</p><?php endif; ?>
  <?php if ($playStep): ?>
  <div class="card steps<?= $needPlay ? '' : ' done' ?>">
    <div class="cardhead"><h2>Schritt 1: Gmail in die Play-Testerliste</h2><span class="tag <?= $needPlay ? 's-offen' : 's-erledigt' ?>"><?= $needPlay ? 'offen' : 'erledigt' ?></span></div>
    <?php if (!$row['gmail']): ?><p class="late">Noch keine Gmail-Adresse hinterlegt. Ohne sie lässt Google die Person nicht in den Test. <a href="?p=testers&amp;edit=<?= (int) $row['id'] ?>">Jetzt eintragen</a></p>
    <?php else: ?>
    <p>Google lässt nur Konten aus der Liste „Interne Tester“ in den Test. Das geht nur in der Play Console (Google bietet dafür keine Schnittstelle): Liste öffnen, Adresse einfügen, Enter, „Änderungen speichern“.</p>
    <div class="row wrap"><input id="t-gmail" value="<?= h($row['gmail']) ?>" readonly><button type="button" class="btn ghost" data-copy="t-gmail">Gmail kopieren</button>
      <a class="btn ghost" href="<?= h(tester_cfg('tester_play_console')) ?>" target="_blank" rel="noopener">Play Console öffnen</a>
      <?php if ($needPlay): ?><form method="post" class="inline"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="testers"><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><button name="action" value="play_ok" class="btn">Ist eingetragen</button></form><?php endif; ?></div>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <div class="card form">
    <div class="cardhead"><h2><?= $playStep ? 'Schritt 2: ' : '' ?>Einladung senden</h2><span class="muted small">kannst du vor dem Senden ändern</span></div>
    <label>Text<textarea id="t-msg" name="text" form="t-mail" rows="14"><?= h($msg) ?></textarea></label>
    <?php if (preg_match('/\{\w+\}/', $msg)): ?><p class="late">Einige Platzhalter sind noch leer (z. B. Gmail). Bitte ergänzen.</p><?php endif; ?>
    <div class="actions">
      <?php if ($android && !$row['gmail']): ?><span class="late">Erst die Gmail-Adresse eintragen, dann kannst du einladen.</span><?php else: ?><?php if ($to !== ''): ?><form method="post" class="inline" id="t-mail" data-confirm="Einladung jetzt per E-Mail senden?" data-once><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="testers"><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><button name="action" value="invite_mail" class="btn">Per E-Mail einladen</button></form><?php endif; ?>
      <?php if ($num): ?><a class="btn wa" id="t-wa" data-num="<?= h($num) ?>" data-id="<?= (int) $row['id'] ?>" href="https://wa.me/<?= h($num) ?>?text=<?= h(rawurlencode($msg)) ?>" target="_blank" rel="noopener">Per WhatsApp einladen</a><?php endif; ?><?php endif; ?>
      <button type="button" class="btn ghost" data-copy="t-msg">Text kopieren</button>
      <form method="post" class="inline"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="testers"><input type="hidden" name="id" value="<?= (int) $row['id'] ?>"><button name="action" value="invited" class="btn ghost">Als eingeladen markieren</button></form>
    </div>
    <p class="muted"><?= $to !== '' ? 'Die E-Mail kommt von ' . h(cfg('mail_from')) . ', nicht von deinem Handy.' : 'Per E-Mail geht es erst, wenn eine Adresse da ist und bei „Neuigkeiten über“ Telegram oder E-Mail steht.' ?> Nach dem Senden steht der Tester auf „Eingeladen“.</p>
  </div>

<?php
// ===== Formular =====
elseif ($def && isset($_GET['edit'])):
    $row = [];
    if ($_GET['edit'] !== 'new') {
        $st = $db->prepare('SELECT * FROM ' . tbl($p) . ' WHERE id=?');
        $st->execute([(int) $_GET['edit']]);
        $row = $st->fetch() ?: go("p=$p");
    }
?>
  <div class="head"><h2 class="pagetitle"><?= $row ? h($def['one']) . ' bearbeiten' : 'Neu: ' . h($def['one']) ?></h2><a class="btn ghost" href="?p=<?= $p ?>">Zurück</a></div>
  <form method="post" class="card form grid">
    <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="<?= $p ?>"><input type="hidden" name="id" value="<?= (int) ($row['id'] ?? 0) ?>">
    <?php foreach ($def['fields'] as $f => $fd): $v = $row[$f] ?? ($f === 'datum' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['datum'] ?? '') ? $_GET['datum'] : ''); ?>
      <label class="<?= $fd[1] === 'textarea' ? 'wide' : '' ?>"><?= h($fd[0]) ?>
      <?php if ($fd[1] === 'textarea'): ?><textarea name="<?= $f ?>" id="f-<?= $f ?>" rows="<?= in_array($f, ['text', 'antwort'], true) ? 10 : 4 ?>"><?= h($v) ?></textarea>
        <?php if (($def['ai'] ?? '') === $f): ?><span class="row"><input id="ai-extra" placeholder="Optional: Wunsch an die KI"><button type="button" class="btn ghost" data-ai="<?= $p ?>" data-ai-id="<?= (int) ($row['id'] ?? 0) ?>" data-ai-extra="ai-extra" data-ai-out="f-<?= $f ?>" data-ai-form>Mit KI schreiben</button></span><span class="muted small" data-ai-status></span><?php endif; ?>
      <?php elseif ($fd[1] === 'select'): ?><select name="<?= $f ?>"><option value="">–</option><?php foreach ($fd[2] as $k => $l): ?><option value="<?= h($k) ?>"<?= (string) $v === (string) $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select>
      <?php else: ?><input name="<?= $f ?>" type="<?= ['url' => 'text', 'email' => 'email', 'date' => 'date', 'time' => 'time', 'number' => 'number'][$fd[1]] ?? 'text' ?>" value="<?= h($v) ?>">
      <?php endif; ?></label>
    <?php endforeach; ?>
    <div class="actions wide"><button name="action" value="save" class="btn">Speichern</button>
      <?php if (isset($def['outreach']) && $row): ?><a class="btn ghost" href="?p=<?= $p ?>&amp;contact=<?= (int) $row['id'] ?>">Mail vorbereiten</a><?php endif; ?>
      <?php if ($p === 'testers'): ?><button name="action" value="save_invite" class="btn ghost">Speichern und einladen</button><?php endif; ?></div>
  </form>
  <?php if ($p === 'content' && $row): ig_cols(); $mu = ig_urls($row['medien'] ?? ''); ?>
  <div class="card form igmedia"><div class="cardhead"><h2>Medien für Instagram</h2><span class="muted small">Bild hochladen (JPG oder PNG, wird zu JPG; 4:5 oder 1:1) oder MP4 für Reels (9:16). Eingetragene Links müssen auf .jpg oder .mp4 enden.</span></div>
    <?php if ($mu): ?><div class="thumbs"><?php foreach ($mu as $u): ?><?php if (ig_is_video($u)): ?><video src="<?= h($u) ?>" muted controls preload="metadata"></video><?php else: ?><img src="<?= h($u) ?>" alt="" loading="lazy"><?php endif; ?><?php endforeach; ?></div><?php endif; ?>
    <div class="row wrap"><input type="file" id="ig-file" accept=".jpg,.jpeg,.png,.mp4,.mov"><button type="button" class="btn ghost" data-upload="ig-file" data-row="<?= (int) $row['id'] ?>">Hochladen und anhängen</button><span class="muted small" data-upload-status></span></div>
    <?php if (($row['ig_error'] ?? '') !== '' && $row['ig_error'] !== null): ?><p class="late">Letzter Fehler: <?= h($row['ig_error']) ?></p><?php endif; ?>
    <?php if ($row['kanal'] === 'instagram' && $row['status'] === 'freigegeben'): ?><p class="small">Freigegeben: wird am <?= h(date('d.m.Y', strtotime((string) $row['datum']))) ?> um <?= h($row['uhrzeit']) ?> Uhr automatisch gepostet. Zum Stoppen Status ändern.</p>
    <?php elseif ($row['kanal'] === 'instagram' && $row['status'] !== 'veroeffentlicht'): $miss = ig_check($row); ?><p class="small <?= $miss ? 'muted' : '' ?>"><?= $miss ? 'Für „Freigegeben“ braucht es noch: ' . h(implode(', ', $miss)) : 'Bereit: Status auf „Freigegeben“ setzen, dann wird der Beitrag zur eingetragenen Zeit gepostet.' ?></p><?php endif; ?>
  </div>
  <?php endif; ?>
  <?php if ($row): ?><p><?= del_form($p, (int) $row['id'], $csrf) ?></p><?php endif; ?>

<?php
// ===== Liste =====
elseif ($def):
    $rows = $db->query('SELECT * FROM ' . tbl($p) . ' ORDER BY ' . $def['order'])->fetchAll();
    $appOf = $p === 'testers' ? tester_app($db, $rows) : [];
?>
  <div class="head"><span></span><span><?php if ($p === 'testers'): $offen = (int) tg_bot_db()->query("SELECT COUNT(*) FROM a_tg_inbox WHERE status='offen'")->fetchColumn(); ?><a class="btn<?= $offen ? '' : ' ghost' ?>" href="?p=testers&amp;inbox=1">Postfach<?= $offen ? " ($offen)" : '' ?></a> <a class="btn" href="?p=testers&amp;msg=1">Nachricht an Tester</a> <a class="btn ghost" href="?p=testers&amp;dank=1">🎁 1 Jahr Pro</a> <?php endif; ?><a class="btn ghost" href="?p=<?= $p ?>&amp;csv=1">CSV</a> <a class="btn" href="?p=<?= $p ?>&amp;edit=new">+ <?= h($def['one']) ?></a></span></div>
  <p class="intro"><?= h($def['intro']) ?></p>
  <?php if ($p === 'testers'):
    $aktiv = array_filter($rows, fn($r) => ($r['status'] ?? '') !== 'inaktiv');
    $tmax = (int) tester_cfg('tester_max') ?: 20;
    $byDay = [];
    foreach ($rows as $r) $byDay[date('Y-m-d', strtotime($r['created_at'] . ' UTC'))][] = $r;
    $days = []; for ($i = 13; $i >= 0; $i--) $days[] = date('Y-m-d', strtotime("-$i days"));
    $n7 = 0; foreach (array_slice($days, -7) as $d) $n7 += count($byDay[$d] ?? []);
    $wartet = count(array_filter($aktiv, fn($r) => tester_needs_play($r)));
    $ohneMail = count(array_filter($aktiv, fn($r) => (string) ($r['einladung_mail'] ?? '') === '' && in_array($r['status'] ?? 'neu', ['neu', null], true)));
    $peak = max(1, ...array_map(fn($d) => count($byDay[$d] ?? []), $days)); ?>
  <div class="kpis"><?php foreach ([['Tester', count($aktiv)], ['Plätze frei', max(0, $tmax - count($aktiv)) . ' von ' . $tmax], ['iPhone / Android', count(array_filter($aktiv, fn($r) => $r['geraet'] === 'iphone')) . ' / ' . count(array_filter($aktiv, fn($r) => $r['geraet'] === 'android'))], ['Neu heute / 7 Tage', count($byDay[date('Y-m-d')] ?? []) . ' / ' . $n7], ['Wartet auf Play', $wartet], ['Noch nicht eingeladen', $ohneMail]] as [$l, $v]): ?><div class="card kpi"><span><?= h($l) ?></span><b><?= h((string) $v) ?></b></div><?php endforeach; ?></div>
  <div class="card" style="margin:14px 0"><div class="cardhead"><h2>Anmeldungen, letzte 14 Tage</h2><span class="muted small">Einladungen gehen nach der Anmeldung automatisch per E-Mail raus: iPhone sofort, <?= tester_gruppe_an() ? 'Android auch sofort (Google-Gruppe).' : 'Android sobald du „Ist eingetragen“ (Play-Liste) klickst.' ?></span></div>
    <div style="display:flex;align-items:flex-end;gap:6px;height:110px;padding-top:8px"><?php foreach ($days as $d): $c = count($byDay[$d] ?? []); ?><div style="flex:1;display:flex;flex-direction:column;align-items:center;gap:4px;min-width:0" title="<?= h(date('d.m.', strtotime($d))) ?>: <?= $c ?>"><span class="small"><?= $c ?: '' ?></span><div style="width:100%;max-width:26px;border-radius:6px 6px 2px 2px;background:linear-gradient(180deg,#22D3EE,#4C82FF);height:<?= $c ? max(6, round($c / $peak * 70)) : 2 ?>px;opacity:<?= $c ? 1 : .25 ?>"></div><span class="muted small" style="font-size:10px"><?= date('d.', strtotime($d)) ?></span></div><?php endforeach; ?></div></div>
  <?php endif; ?>
  <?php $sug = open_suggestions($db, $p, $SUGGEST); if ($sug): $sk = $SUGGEST[$p]['key']; ?>
  <div class="card suggest"><div><span class="eyebrow">Vorschlag von Claude</span><h3><?= h($SUGGEST[$p]['label']) ?> · <?= count($sug) ?> Einträge</h3>
    <p class="small muted"><?= h(implode(' · ', array_slice(array_column($sug, $sk), 0, 6))) ?><?= count($sug) > 6 ? ' …' : '' ?></p></div>
    <form method="post" class="suggest-actions"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="<?= h($p) ?>">
    <button name="action" value="suggest" class="btn">Alle übernehmen</button><button name="action" value="suggest_hide" class="btn ghost">Ausblenden</button></form></div>
  <?php endif; ?>
  <?php if ($p === 'content'): $cm = preg_match('/^\d{4}-\d{2}$/', $_GET['m'] ?? '') ? $_GET['m'] : date('Y-m'); $first = strtotime("$cm-01");
    $byDay = []; foreach ($rows as $r) if ($r['datum']) $byDay[$r['datum']][] = $r;
    $mn = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember']; ?>
  <div class="card cal"><div class="cal-head"><a class="iconbtn sm" href="?p=content&amp;m=<?= date('Y-m', strtotime('-1 month', $first)) ?>" aria-label="Voriger Monat">‹</a>
    <h3><?= $mn[(int) date('n', $first) - 1] ?> <?= date('Y', $first) ?></h3><a class="iconbtn sm" href="?p=content&amp;m=<?= date('Y-m', strtotime('+1 month', $first)) ?>" aria-label="Nächster Monat">›</a></div>
    <div class="cal-grid"><?php foreach (['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'] as $wd): ?><b><?= $wd ?></b><?php endforeach; ?>
    <?php for ($i = 1; $i < (int) date('N', $first); $i++): ?><span class="cal-day off"></span><?php endfor;
    for ($d = 1, $dim = (int) date('t', $first); $d <= $dim; $d++): $ds = date('Y-m-', $first) . sprintf('%02d', $d); ?>
      <div class="cal-day<?= $ds === $today ? ' today' : '' ?>"><a class="cal-n" href="?p=content&amp;edit=new&amp;datum=<?= $ds ?>" title="Beitrag an diesem Tag anlegen"><?= $d ?></a>
      <?php foreach ($byDay[$ds] ?? [] as $r): ?><a class="cal-item k-<?= h($r['kanal']) ?> s-<?= h($r['status']) ?>" href="?p=content&amp;edit=<?= (int) $r['id'] ?>"><?= h(opt_label($def['fields']['kanal'], $r['kanal'])) ?> · <?= h($r['titel'] ?: '(ohne Titel)') ?></a><?php endforeach; ?></div>
    <?php endfor; ?></div></div>
  <?php endif; ?>
  <div class="card tablewrap"><table><thead><tr><?php foreach ($def['list'] as $c): ?><th><?= h($def['fields'][$c][0]) ?></th><?php endforeach; ?><?php if ($p === 'testers'): ?><th>Angemeldet</th><th>App</th><?php endif; ?><th></th></tr></thead><tbody>
  <?php $grp = null; foreach ($rows as $r): if ($p === 'portale' && $grp !== ($g = PORTAL_BEREICH[$r['kategorie'] ?? ''] ?? 'Weitere')): $grp = $g; ?><tr class="grp"><th colspan="<?= count($def['list']) + 1 ?>" scope="colgroup"><?= h($g) ?></th></tr><?php endif; ?><tr>
    <?php foreach ($def['list'] as $i => $c): $fd = $def['fields'][$c]; $v = $r[$c]; ?><td class="<?= in_array($fd[1], ['date', 'number'], true) ? 'mono' : '' ?>">
      <?php if ($i === 0): ?><a href="?p=<?= $p ?>&amp;edit=<?= (int) $r['id'] ?>"><?= h(($fd[1] === 'date' && $v ? date('d.m.Y', strtotime($v)) : opt_label($fd, $v)) ?: '(leer)') ?></a>
      <?php elseif ($c === 'status'): ?><span class="tag s-<?= h($v) ?>"><?= h(opt_label($fd, $v)) ?></span>
      <?php elseif ($fd[1] === 'url'): if ($v): ?><a class="ext" href="<?= h($v) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= h($r['name'] ?? '') ?> öffnen">Öffnen ↗</a><?php endif; ?>
      <?php elseif ($p === 'portale' && $c === 'login' && !$v && $r['status'] === 'aktiv'): ?><a href="?p=portale&amp;edit=<?= (int) $r['id'] ?>" class="tag s-offen">offen</a>
      <?php elseif ($fd[1] === 'date' && $v): ?><span class="<?= $c === 'naechster_schritt' && $v < $today ? 'late' : '' ?>"><?= h(date('d.m.Y', strtotime($v))) ?></span>
      <?php else: ?><?= h(opt_label($fd, $v)) ?><?php endif; ?></td>
    <?php endforeach; ?>
    <?php if ($p === 'testers'): $a = $appOf[$r['id']] ?? null; $em = (string) ($r['einladung_mail'] ?? ''); ?><td class="small"><?= h(date('d.m. H:i', strtotime($r['created_at'] . ' UTC'))) ?><br><span class="muted"><?= $em !== '' ? 'Einladung gemailt ' . h(date('d.m. H:i', strtotime($em . ' UTC'))) : (tester_needs_play($r) ? 'Mail wartet auf Play' : (in_array($r['status'] ?? 'neu', ['neu', null], true) ? 'noch nicht eingeladen' : 'eingeladen ohne Mail')) ?></span></td><td class="small"><?php if ($a): ?>Konto seit <?= h(date('d.m.', strtotime($a['created_at'] . ' UTC'))) ?><br><span class="muted">zuletzt aktiv <?= h(date('d.m. H:i', strtotime($a['last'] . ' UTC'))) ?><?= $a['synced'] ? '' : ' · noch nichts gesichert' ?></span><?php elseif (trim($r['konto_email'] . $r['gmail']) === ''): ?><span class="tag s-offen" title="Ohne die E-Mail des App-Kontos kein geschenktes Pro">E-Mail fehlt</span><?php else: ?><span class="muted" title="Kein App-Konto mit der E-Mail dieses Testers gefunden">kein Konto</span><?php endif; ?></td><?php endif; ?>
    <td class="right"><?php if (isset($def['outreach'])): ?><a href="?p=<?= $p ?>&amp;contact=<?= (int) $r['id'] ?>">Mail</a><?php elseif ($p === 'testers'): ?><a class="walink" href="?p=testers&amp;invite=<?= (int) $r['id'] ?>">Einladen</a><?php if (tester_needs_play($r)): ?> <span class="tag s-offen" title="Gmail noch nicht in der Play-Testerliste">Play</span><?php endif; ?><?php endif; ?></td></tr>
  <?php endforeach; if (!$rows): ?><tr><td colspan="<?= count($def['list']) + ($p === 'testers' ? 3 : 1) ?>" class="muted">Noch keine Einträge.</td></tr><?php endif; ?>
  </tbody></table></div>
  <?php if ($p === 'testers'): ?>
  <details class="card form testercfg"><summary><b>Links und Einladungstexte</b> <span class="muted small">Platzhalter: {vorname}, {name}, {link}, {gmail}, {gruppe}</span></summary>
    <form method="post" class="grid"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="p" value="testers">
      <label>Plätze auf der Tester-Seite (inaktive zählen nicht)<input name="tester_max" type="number" min="1" value="<?= h(tester_cfg('tester_max')) ?>"></label>
      <label>iPhone: TestFlight-Link<input name="tester_link_iphone" value="<?= h(tester_cfg('tester_link_iphone')) ?>"></label>
      <label>Android: Play-Testlink<input name="tester_link_android" value="<?= h(tester_cfg('tester_link_android')) ?>"></label>
      <label class="wide">Play Console: Seite mit der Testerliste<input name="tester_play_console" value="<?= h(tester_cfg('tester_play_console')) ?>"></label>
      <label>Android ohne Play-Liste: Google-Gruppe (Beitreten-Link)<input name="tester_gruppe" placeholder="https://groups.google.com/g/…" value="<?= h(tester_cfg('tester_gruppe')) ?>"></label>
      <label>Android ohne Play-Liste: Link des geschlossenen Tests<input name="tester_link_geschlossen" placeholder="https://play.google.com/apps/testing/…" value="<?= h(tester_cfg('tester_link_geschlossen')) ?>"></label>
      <p class="wide muted small" style="margin:0">Sind beide Links eingetragen, bekommen neue Android-Tester die Einladung sofort und treten der Gruppe selbst bei. Du musst dann keine Adresse mehr in die Play Console eintragen. Wer schon in der Play-Liste steht, behält den alten Link.</p>
      <label class="wide">Text für iPhone<textarea name="tester_text_iphone" rows="9"><?= h(tester_cfg('tester_text_iphone')) ?></textarea></label>
      <label class="wide">Text für Android<textarea name="tester_text_android" rows="9"><?= h(tester_cfg('tester_text_android')) ?></textarea></label>
      <label class="wide">Text für Android mit Google-Gruppe<textarea name="tester_text_android_gruppe" rows="9"><?= h(tester_cfg('tester_text_android_gruppe')) ?></textarea></label>
      <div class="actions wide"><button name="action" value="tester_cfg" class="btn">Speichern</button><span class="muted small">Feld leeren und speichern = Startwert zurück</span></div>
    </form></details>
  <?php endif; ?>

<?php else: ?><h1>Nicht gefunden</h1><?php endif; ?>
</main></div></body></html>
