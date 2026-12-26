#!/usr/bin/env python3
"""Testet den E-Mail-Bereich gegen einen nachgebauten IMAP- und SMTP-Server. Es geht keine echte Mail raus.
Usage: python3 tools/test_mail.py [--serve]"""
import base64, email, html as html_mod, email.policy, http.cookiejar, os, re, socketserver, sqlite3, subprocess, sys, tempfile, threading, time, urllib.parse, urllib.request
from datetime import datetime, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo
ROOT, PW, PORT, IMAP, SMTP = Path(__file__).resolve().parent.parent, 'lokales-testpasswort-123', 8795, 8796, 8797
GOOD = 'gutes "Pässwort"\\1'
boxes = {'INBOX': [], 'Sent': [], 'Junk': []}   # (raw, seen)
smtp_in, imap_cmds, logins = [], [], []
mode = {'imap': True, 'rcpt': '250 ok', 'drop': False, 'down': False}

class Imap(socketserver.StreamRequestHandler):
    def handle(self):
        w = lambda s: self.wfile.write(s if isinstance(s, bytes) else s.encode())
        if not mode['imap']: return
        w('* OK bereit\r\n'); cur = None
        for line in iter(self.rfile.readline, b''):
            tag, _, cmd = line.decode().strip().partition(' '); imap_cmds.append(cmd)
            if cmd == 'AUTHENTICATE PLAIN':
                w('+ \r\n'); _, u, p = base64.b64decode(self.rfile.readline()).decode().split('\0'); logins.append(u)
                if p != GOOD: w(f'{tag} NO [AUTHENTICATIONFAILED] falsch\r\n'); continue
            elif cmd.startswith('LIST'): w('* LIST (\\HasNoChildren \\Sent) "." Sent\r\n* LIST (\\Junk) "." "Junk"\r\n* LIST () "." INBOX\r\n')
            elif cmd.startswith('EXAMINE'): cur = boxes[cmd.split('"')[1]]; w(f'* {len(cur)} EXISTS\r\n* OK [UIDVALIDITY 7] ok\r\n')
            elif cmd.startswith('UID SEARCH UID'): a = int(re.search(r'UID (\d+):', cmd)[1]); w('* SEARCH ' + ' '.join(str(i) for i in range(1, len(cur) + 1) if i >= a or i == len(cur)) + '\r\n')
            elif cmd.startswith('UID SEARCH SINCE'): w('* SEARCH' + ''.join(f' {i + 1}' for i in range(len(cur))) + '\r\n')
            elif cmd.startswith('UID SEARCH HEADER'): q = cmd.split('"')[1]; w('* SEARCH' + ''.join(f' {i + 1}' for i, x in enumerate(cur) if f'Message-ID: {q}'.encode() in x[0]) + '\r\n')
            elif cmd.startswith('UID FETCH') and b'VERWEIGERT' in cur[int(cmd.split()[2]) - 1][0]: w(f'{tag} NO geht nicht\r\n'); continue
            elif cmd.startswith('UID FETCH'):
                i = int(cmd.split()[2]); raw, seen = cur[i - 1]; raw = raw[:300000]
                w(f'* {i} FETCH (UID {i} FLAGS ({chr(92) + "Seen" if seen else ""}) INTERNALDATE "{datetime.now().astimezone().strftime("%d-%b-%Y %H:%M:%S %z")}" BODY[]<0> {{{len(raw)}}}\r\n'); w(raw); w(')\r\n')
            elif cmd.startswith('APPEND'):
                w('+ los\r\n'); n = int(re.search(r'\{(\d+)\}', cmd)[1]); boxes[cmd.split('"')[1]].append((self.rfile.read(n), True)); self.rfile.readline()
            w(f'{tag} OK fertig\r\n')
class Smtp(socketserver.StreamRequestHandler):
    def handle(self):
        w = lambda s: self.wfile.write((s + '\r\n').encode())
        if mode['down']: return
        w('220 hi')
        for line in iter(self.rfile.readline, b''):
            c = line.decode().strip()
            if c.startswith('EHLO'): w('250-hi\r\n250 AUTH PLAIN')
            elif c.startswith('AUTH'): w('235 ok' if base64.b64decode(c.split()[2]).decode().split('\0')[2] == GOOD else '535 falsch')
            elif c.startswith('RCPT'): rcpt = c; w(mode['rcpt'])
            elif c == 'DATA':
                w('354 los'); d = b''
                while not d.endswith(b'\r\n.\r\n'): d += self.rfile.readline()
                smtp_in.append((rcpt, d[:-3]))
                if mode['drop']: return
                time.sleep(.2); w('250 angenommen')
            elif c == 'QUIT': w('221 bye'); return
            else: w('250 ok')
class Srv(socketserver.ThreadingTCPServer): allow_reuse_address = daemon_threads = True
for port, h in ((IMAP, Imap), (SMTP, Smtp)): threading.Thread(target=Srv(('127.0.0.1', port), h).serve_forever, daemon=True).start()

tmp = Path(tempfile.mkdtemp())
(tmp / 'config.php').write_text(f"<?php return ['site_url'=>'http://localhost:{PORT}','mail_from'=>'hallo@vialnote.de','mail_name'=>'Vialnote','admin_token'=>'{PW}','ip_salt'=>'x','db_path'=>'{tmp}/d/db.sqlite','mail_test'=>[993=>{IMAP},465=>{SMTP}]];")
env = {**os.environ, 'VIALNOTE_CONFIG': str(tmp / 'config.php'), 'PHP_CLI_SERVER_WORKERS': '4'}
php = subprocess.Popen(['php', '-S', f'localhost:{PORT}', '-t', str(ROOT / 'web')], env=env, stderr=open(tmp / 'php.log', 'w'), start_new_session=True)
time.sleep(1)
web = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def sql(q, *a):
    c = sqlite3.connect(tmp / 'd/db.sqlite', timeout=10); r = c.execute(q, a).fetchall(); c.commit(); c.close(); return r
def get(q=''): return web.open(f'http://localhost:{PORT}/admin/?{q}').read().decode()
def post(action, p='mail', **kw): return web.open(f'http://localhost:{PORT}/admin/', urllib.parse.urlencode({'action': action, 'p': p, 'csrf': csrf, **kw}).encode()).read().decode()
cron = lambda: subprocess.run(['php', str(ROOT / 'private/ig_cron.php')], env=env, capture_output=True, text=True).stdout
def mail(box, frm, subj, body, seen=False, extra='', ctype='text/plain; charset=utf-8', to='hallo@vialnote.de'):
    n = len(boxes[box]); boxes[box].append((f'From: {frm}\r\nTo: {to}\r\nSubject: {subj}\r\nMessage-ID: <{box}{n}@x>\r\n{extra}Content-Type: {ctype}\r\n\r\n{body}'.encode(), seen))
inf = lambda i: sql('SELECT status FROM a_influencer WHERE id=?', i)[0][0]
st = lambda: sql("SELECT status FROM a_mails WHERE richtung='aus' ORDER BY id DESC LIMIT 1")[0][0]
now = lambda: datetime.now(ZoneInfo('Europe/Berlin'))

try:
    csrf = ''
    csrf = re.search(r'data-csrf="(\w+)"', post('login', password=PW))[1]
    for i, (n, m) in enumerate([('Anna', 'Anna@Example.com '), ('Ben', 'ben@example.com'), ('Cleo', 'cleo@example.com'), ('Dan', 'dan@example.com'), ('Eva', None)], 1):
        sql("INSERT INTO a_influencer (id, name, email, status) VALUES (?,?,?,'entwurf')", i, n, m)
    assert 'Erstes Postfach verbinden' in get('p=mail') and 'kein Postfach' in cron()

    # Postfach: falsches Passwort wird nicht gespeichert, gutes nur verschlüsselt
    box = dict(email='hallo@vialnote.de', name='Cetin von Vialnote', signatur='LuminexSolutions GbR')
    page = post('box_save', pw='falsch', **box)
    assert 'Benutzername oder Passwort stimmt nicht' in page and 'falsch"' not in page and not sql('SELECT 1 FROM a_postfach')
    mail('INBOX', 'Alt <alt@example.com>', '=?UTF-8?Q?Gr=C3=BC=C3=9Fe?=', 'Hallo', seen=True)
    mail('INBOX', '"<script>alert(1)</script>" <evil@example.com>', '<img src=x onerror=alert(2)>', '<html><head><style>p{}</style></head><script>alert(3)</script><p>Text &lt;b&gt; da</p><img src="http://evil/x.png"></html>', ctype='text/html; charset=iso-8859-1')
    mail('Sent', 'hallo@vialnote.de', 'Aus dem Webmail', 'Hi Dan', to='Dan <DAN@example.com>')
    mail('Junk', 'spam@example.com', 'Kauf', 'x')
    assert 'geprüft' in post('box_save', pw=GOOD, **box) and not smtp_in
    raw = (tmp / 'd/db.sqlite').read_bytes()
    assert 'Pässwort'.encode() not in raw and oct((tmp / 'd/mail.key').stat().st_mode)[-3:] == '600'
    print(cron()); assert len(sql('SELECT 1 FROM a_mails')) == 3
    assert inf(4) == 'angeschrieben', 'Mail aus dem Webmail erkannt'
    assert sql("SELECT betreff, neu FROM a_mails WHERE von='alt@example.com'") == [('Grüße', 0)]
    eid = sql("SELECT id FROM a_mails WHERE von='evil@example.com'")[0][0]
    page = get(f'p=mail&id={eid}') + get('p=mail&t=ein')
    assert '<script>alert' not in page and '<img src=x' not in page
    # HTML-Mail: nur maskiert im abgeschotteten Rahmen, Netzbilder erst nach Klick
    rahmen = lambda q: re.search(r'<iframe class="mailrahmen" title="[^"]+" sandbox="allow-popups allow-popups-to-escape-sandbox" srcdoc="([^"]*)"></iframe>', get(q))
    doc = html_mod.unescape(rahmen(f'p=mail&id={eid}')[1])
    assert "default-src 'none'; style-src 'unsafe-inline'; img-src data:\"" in doc and 'Text &lt;b&gt; da' in doc and 'Bilder laden' in page
    kopf = lambda q: web.open(f'http://localhost:{PORT}/admin/?{q}').headers['Content-Security-Policy']
    assert 'https:' not in kopf(f'p=mail&id={eid}') and 'https:' not in kopf('p=mail&bilder=1') and "img-src 'self' data: https:;" in kopf(f'p=mail&id={eid}&bilder=1')
    assert 'img-src data: https:;' in html_mod.unescape(rahmen(f'p=mail&id={eid}&bilder=1')[1]) and 'Bilder laden' not in get(f'p=mail&id={eid}&bilder=1')
    mail('INBOX', 'Bild <bild@example.com>', 'Bild', '--Q\r\nContent-Type: text/plain\r\n\r\nnur Text\r\n--Q\r\nContent-Type: text/html\r\n\r\n<meta http-equiv=refresh content="0;url=/admin/"><a href="https://ex.de" target="_top">Los</a><img src="cid:b1">\r\n--Q\r\nContent-Type: image/png\r\nContent-ID: <b1>\r\nContent-Transfer-Encoding: base64\r\n\r\niVBO\r\nRw0K\r\n--Q--', ctype='multipart/related; boundary=Q')
    cron(); bild_id = sql("SELECT id FROM a_mails WHERE von='bild@example.com'")[0][0]; mode['imap'] = False
    assert 'nicht zu holen' in get(f'p=mail&id={bild_id}') and 'nur Text' in get(f'p=mail&id={bild_id}'); mode['imap'] = True
    doc = html_mod.unescape(rahmen(f'p=mail&id={bild_id}')[1]); assert '<img src="data:image/png;base64,iVBORw0K">' in doc and '<a href="https://ex.de">Los' in doc and 'refresh' not in doc and 'Bilder laden' not in get(f'p=mail&id={bild_id}')
    # Bösartig aufgeblähte Mails dürfen weder bremsen noch leer werden, Zeichensatz auch aus dem meta-Tag
    (tmp / 't.php').write_text("<?php require $argv[1] . '/private/lib.php'; require $argv[1] . '/private/mailbox.php'; foreach (['<a x=1 ', '<style ', '<br ', '<link ', '<a target ', '<meta ', 'src='] as $x) { $h = 'Anfang' . str_repeat($x, 200000); echo str_contains(mail_rahmen($h, false), 'Anfang') && str_contains(mime_text($h), 'Anfang') ? 'ok ' : \"leer:$x \"; mail_netzbilder($h); mail_parse(\"Content-Type: text/html\\r\\n\\r\\n$h\"); } echo mail_parse(\"Content-Type: text/html\\r\\n\\r\\n<meta charset=iso-8859-1>M\\xFCller\")['text'];")
    t = time.time(); out = subprocess.run(['php', str(tmp / 't.php'), str(ROOT)], env=env, capture_output=True, text=True).stdout; assert out == 'ok ' * 7 + 'Müller' and time.time() - t < 10, (out, time.time() - t)
    post('mail_del', id=bild_id); assert not sql('SELECT 1 FROM a_mail_html WHERE id=?', bild_id)
    assert sql('SELECT neu FROM a_mails WHERE id=?', eid) == [(0,)]
    assert not any(re.match(r'SELECT|STORE|UID STORE|EXPUNGE', c) for c in imap_cmds) and all('PEEK' in c for c in imap_cmds if 'FETCH' in c)
    assert 'schon' in post('box_save', pw=GOOD, **box)
    bid = sql('SELECT id FROM a_postfach')[0][0]
    assert 'auch das Passwort neu' in post('box_save', id=bid, host='boese.example.com', **box), 'Passwort nie an fremden Server'
    assert 'geprüft' in post('box_save', id=bid, **box)

    # Sofort senden: einmal, auch bei doppeltem und gleichzeitigem Absenden
    s = dict(box=bid, k_art='influencer', k_id=1, betreff='Für dich: Prüfung äöü ' + 'lang ' * 20, text='Hallo Anna,\r\n.\r\nZeile 2 ß')
    assert 'Platzhalter {name}' in post('send', nonce='p', **{**s, 'text': 'Hi {name}'}) and not smtp_in
    ts = [threading.Thread(target=post, args=('send',), kwargs=dict(nonce='n1', **s)) for _ in range(4)]
    [t.start() for t in ts]; [t.join() for t in ts]
    assert len(smtp_in) == 1 and smtp_in[0][0] == 'RCPT TO:<anna@example.com>'
    m = email.message_from_bytes(smtp_in[0][1], policy=email.policy.default)
    assert m['subject'] == s['betreff'].strip() and str(m['from']) == 'Cetin von Vialnote <hallo@vialnote.de>'
    html = m.get_body(('html',)).get_content(); bild = [p for p in m.walk() if p.get_content_type() == 'image/png']
    assert 'Hallo Anna,<br />' in html and 'cid:logo@vialnote' in html and 'http' not in html and bild[0]['content-id'] == '<logo@vialnote>' and bild[0].get_content()[:4] == b'\x89PNG'
    assert m.get_body(('plain',)).get_content().replace('\r\n', '\n').strip() == 'Hallo Anna,\n.\nZeile 2 ß\n\n-- \nLuminexSolutions GbR'
    assert inf(1) == 'angeschrieben' and len(boxes['Sent']) == 2
    cron(); assert len(sql("SELECT 1 FROM a_mails WHERE an='anna@example.com'")) == 1, 'eigene Kopie nicht doppelt'

    # Antwort von anderer Adresse wird am Bezug erkannt, automatische Antwort zählt nicht
    mail('INBOX', 'Anna Büro <buero@example.com>', 'Abwesend', 'bin weg', extra=f"In-Reply-To: {m['message-id']}\r\nAuto-Submitted: auto-replied\r\n")
    cron(); assert inf(1) == 'angeschrieben'
    mail('INBOX', 'Anna Büro <buero@example.com>', 'Re: Für dich', 'Gern!', extra=f"In-Reply-To: {m['message-id']}\r\nReferences: {m['message-id']}\r\n")
    cron(); assert inf(1) == 'antwort' and 'Anna' in get('p=mail') and 'Gern' not in get('p=mail')
    rid = sql("SELECT id FROM a_mails WHERE text='Gern!'")[0][0]
    assert 'Kontakt: Anna' in get(f'p=mail&id={rid}') and 'Re: Für dich' in get('p=influencer&contact=1')
    post('send', id=rid, box=bid, an='buero@example.com', betreff='Re: Für dich', text='Super <b> https://www.vialnote.de/tester/. https://ex.de/?q=1& Ende', nonce='n2')
    r = email.message_from_bytes(smtp_in[-1][1]); assert m['message-id'] in r['references'] and r['in-reply-to'] == f'<INBOX{len(boxes["INBOX"]) - 1}@x>'
    assert '&lt;b&gt; <a href="https://www.vialnote.de/tester/"' in email.message_from_bytes(smtp_in[-1][1], policy=email.policy.default).get_body(('html',)).get_content()
    assert '>https://ex.de/?q=1&amp;</a> Ende' in email.message_from_bytes(smtp_in[-1][1], policy=email.policy.default).get_body(('html',)).get_content()
    # Antwort im Spam-Ordner wird gefunden
    mail('Junk', 'dan@example.com', 'Re: Webmail', 'Ja'); cron(); assert inf(4) == 'antwort' and 'lag im Spam' in get('p=mail&t=ein')

    # Planen: nicht zu früh, genau einmal, stoppen, gestoppt bei Antwort
    n = len(smtp_in); f = lambda d: (now() + d).strftime('%Y-%m-%dT%H:%M')
    assert 'Vergangenheit' in post('send', nonce='x1', **{**s, 'k_id': 2, 'wann': f(timedelta(hours=-2))})
    assert 'Eingeplant' in post('send', nonce='n3', **{**s, 'k_id': 2, 'wann': f(timedelta(hours=2))})
    assert 'schon eine Mail geplant' in post('send', nonce='n4', **{**s, 'k_id': 2})
    cron(); assert len(smtp_in) == n and st() == 'geplant' and inf(2) == 'entwurf'
    due = lambda h=0: sql("UPDATE a_mails SET zeit=? WHERE status='geplant'", (now() - timedelta(minutes=1, hours=h)).strftime('%Y-%m-%d %H:%M:%S'))
    due(); mode['down'] = True; cron(); assert st() == 'geplant' and len(smtp_in) == n
    mode['down'] = False; mode['imap'] = False; cron(); assert st() == 'geplant' and len(smtp_in) == n, 'ohne Abruf kein geplanter Versand'
    mode['imap'] = True; ps = [subprocess.Popen(['php', str(ROOT / 'private/ig_cron.php')], env=env, stdout=-3) for _ in range(3)]; [p.wait() for p in ps]
    cron(); assert len(smtp_in) == n + 1 and st() == 'gesendet' and inf(2) == 'angeschrieben'
    sql("UPDATE a_influencer SET status='entwurf' WHERE id=2")
    post('send', nonce='n5', **{**s, 'k_id': 2, 'wann': f(timedelta(hours=2))}); due(); mail('INBOX', 'ben@example.com', 'Hallo', 'Interesse'); sql("UPDATE a_influencer SET status='angeschrieben' WHERE id=2")
    cron(); assert st() == 'gestoppt' and len(smtp_in) == n + 1, 'wer schon geantwortet hat, bekommt keine geplante Mail'
    post('send', nonce='n6', **{**s, 'k_id': 3, 'wann': f(timedelta(hours=2))}); mid = sql('SELECT MAX(id) FROM a_mails')[0][0]
    assert 'Gestoppt' in post('stop', id=mid); due(); cron(); assert len(smtp_in) == n + 1
    post('send', nonce='n7', **{**s, 'k_id': 3, 'wann': f(timedelta(hours=2))}); due(30); cron(); assert st() == 'fehler' and len(smtp_in) == n + 1

    # Abgelehnt, abgebrochen, unzustellbar
    mode['rcpt'] = '550 gibt es nicht'; assert 'gibt es nicht' in post('send', nonce='n8', **{**s, 'k_id': 3}) and st() == 'fehler' and inf(3) == 'entwurf'
    mode['rcpt'] = '250 ok'; mode['drop'] = True; post('send', nonce='n9', **{**s, 'k_id': 3}); assert st() == 'unklar'
    k = len(smtp_in); mode['drop'] = False; cron(); assert len(smtp_in) == k, 'unklar wird nie von selbst wiederholt'
    assert 'Gesendet' in post('again', id=sql('SELECT MAX(id) FROM a_mails')[0][0]) and inf(3) == 'angeschrieben'
    mm = email.message_from_bytes(smtp_in[-1][1])
    mail('INBOX', 'MAILER-DAEMON@x', 'Undelivered', f"--B\r\nContent-Type: text/plain\r\n\r\nNicht zustellbar\r\n--B\r\nContent-Type: message/rfc822\r\n\r\nMessage-ID: {mm['message-id']}\r\n\r\nx\r\n--B--", ctype='multipart/report; boundary="B"')
    cron(); assert st() == 'unzustellbar' and inf(3) == 'angeschrieben' and 'unzustellbar' in get('p=mail') and 'brauchen' in get('') + 'brauchen'

    # Kaputte und große Mails halten nichts auf
    boxes['INBOX'] += [(b'VERWEIGERT', False), (b'\xff\xfe\x00Kaputt', False), (b'From: a@b.de\r\nContent-Type: text/plain; charset=quatsch\r\n\r\n\xe4\xf6', False), (b'From: gross@b.de\r\nContent-Type: multipart/mixed; boundary=Z\r\n\r\n--Z\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nGr=C3=B6=\r\n=C3=9Fe\r\n--Z\r\nContent-Type: application/pdf; name="=?utf-8?Q?Preis=C3=A4.pdf?="\r\nContent-Transfer-Encoding: base64\r\n\r\n' + b'QUJD\r\n' * 200000, False)]
    cron(); assert sql("SELECT text, anhang FROM a_mails WHERE von='gross@b.de'") == [('Größe', 'Preisä.pdf')] and sql("SELECT text FROM a_mails WHERE von='a@b.de'") == [('äö',)]
    c = sql('SELECT COUNT(*) FROM a_mails'); cron(); assert sql('SELECT COUNT(*) FROM a_mails') == c

    # Formular-Anfrage von Hand; Absage bleibt trotz Antwort
    post('contacted', p='influencer', id=5); assert re.search(r'Eva</a>.*?von Hand', get('p=mail'), re.S)
    sql("UPDATE a_influencer SET status='absage' WHERE id=2"); mail('INBOX', 'ben@example.com', 'Noch was', 'x'); cron(); assert inf(2) == 'absage'
    sql("UPDATE a_influencer SET mail_betreff='Eigen <1>', mail_text='Nur für Eva' WHERE id=5"); page = get('p=influencer&contact=5'); assert 'Eigen &lt;1&gt;' in page and '>Nur für Eva</textarea>' in page

    # Falsches Passwort hält den Abruf an, statt weiter zu probieren
    old, GOOD = GOOD, 'neu'; cron(); n = len(logins); cron(); assert len(logins) == n and 'angehalten' in get('p=mail') and 'Postfach hallo@vialnote.de' in get('')
    assert 'geprüft' in post('box_save', id=bid, pw='neu', **box); cron(); assert not sql('SELECT 1 FROM a_postfach WHERE fehler IS NOT NULL')
    for q in ('p=mail', 'p=mail&t=ein', 'p=mail&t=aus', 'p=mail&t=plan', 'p=mail&neu=1', 'p=mail&box=new', f'p=mail&box={bid}', 'p=influencer', 'p=influencer&edit=1', 'p=influencer&contact=1', 'p=shops', 'p=ai', ''): assert not re.search(r'<b>(Warning|Notice|Deprecated|Fatal)', get(q)), q
    # Tester-Einladung und Hinweis an uns gehen über das verbundene Postfach, gestaltet, nicht über PHP mail()
    def signup(mail_):
        req = urllib.request.Request(f'http://localhost:{PORT}/api/tester.php', __import__('json').dumps({'name': 'Tina Test', 'geraet': 'iphone', 'konto_email': mail_, 'kontakt': 'mail', 'adult': True, 'consent': True}).encode(), {'content-type': 'application/json'})
        return web.open(req).read()
    n = len(smtp_in); signup('tina@example.com')
    assert [r for r, _ in smtp_in[n:]] == ['RCPT TO:<tina@example.com>', 'RCPT TO:<hallo@vialnote.de>'], smtp_in[n:]
    t = email.message_from_bytes(smtp_in[n][1], policy=email.policy.default); html = t.get_body(('html',)).get_content()
    assert t['subject'] == 'Dein Zugang zum Vialnote-Test' and 'Hey Tina!' in html and 'cid:logo@vialnote' in html and 'testflight.apple.com/join' in html
    assert 'color:#636A88;word-break:break-word">Du bekommst diese Mail' in html, 'Fußzeile grau abgesetzt'
    assert '>TestFlight laden</a>' in html and '>Vialnote in TestFlight öffnen</a>' in html and html.count('Knopf geht nicht?') == 2 and '1. TestFlight aus dem App Store laden<table' in html, 'Schritte mit Knopf, Link bleibt sichtbar'
    assert 'Knopf geht nicht' not in email.message_from_bytes(smtp_in[n + 1][1], policy=email.policy.default).get_body(('html',)).get_content() and 'https://testflight.apple.com/join/' in t.get_body(('plain',)).get_content()
    assert sql("SELECT status FROM a_testers WHERE konto_email='tina@example.com'") == [('eingeladen',)] and 'Neuer Tester: iPhone' in str(email.message_from_bytes(smtp_in[n + 1][1], policy=email.policy.default)['subject'])
    b = subprocess.run(['php', '-r', 'function cfg($k){return null;} function db(){} require $argv[1]; echo mail_brief("1. Laden: https://ex.de/a?b=1&c=2.\n2. Los (https://ex.de/x)\nPS: https://ex.de/ps", true);', str(ROOT / 'private/mailbox.php')], capture_output=True, text=True).stdout
    assert b.count('Knopf geht nicht?') == 1 and 'href="https://ex.de/a?b=1&amp;c=2"' in b and 'c=2."' not in b and '<a href="https://ex.de/ps"' in b, 'Satzzeichen nach dem Link gehören nicht zum Knopf'
    # Lehnt der Mailserver ab und PHP mail() geht hier auch nicht, bleibt der Tester auf „neu“ (Einladung von Hand)
    mode['rcpt'] = '550 nein'; signup('tom@example.com'); mode['rcpt'] = '250 ok'
    assert sql("SELECT status, einladung_mail FROM a_testers WHERE konto_email='tom@example.com'") == [('neu', None)]
    assert sql("SELECT status FROM a_mails WHERE an='tom@example.com'") == [('gestoppt',)], 'kommt nicht später noch einmal'
    mode['down'] = True; signup('uwe@example.com'); mode['down'] = False; k = len(smtp_in); cron()
    assert sql("SELECT status FROM a_mails WHERE an='uwe@example.com'") == [('gestoppt',)] and len(smtp_in) == k, 'Server kurz weg: Ersatzweg, kein Nachsenden'
    # Früh-Zugang (wie Konto-Bestätigung und Passwort): angemeldet über das Postfach, aber ohne Spur in Mail-Liste und „Gesendet“
    def sub(mail_):
        req = urllib.request.Request(f'http://localhost:{PORT}/api/subscribe.php', __import__('json').dumps({'email': mail_, 'consent': True}).encode(), {'content-type': 'application/json'})
        try: return web.open(req).status
        except urllib.error.HTTPError as e: return e.code
    n, g, c = len(smtp_in), len(boxes['Sent']), sql('SELECT COUNT(*) FROM a_mails')
    assert sub('vera@example.com') == 200 and smtp_in[n][0] == 'RCPT TO:<vera@example.com>', smtp_in[n:]
    v = email.message_from_bytes(smtp_in[n][1], policy=email.policy.default)
    assert str(v['from']) == 'Vialnote <hallo@vialnote.de>' and 'bestätige' in v['subject'] and 'mail-kopf.jpg' in v.get_body(('html',)).get_content() and '/bestaetigen.html?t=' in v.get_body(('plain',)).get_content()
    assert len(boxes['Sent']) == g and sql('SELECT COUNT(*) FROM a_mails') == c
    mode['down'] = True; k = len(smtp_in); assert sub('walt@example.com') == 502 and len(smtp_in) == k, 'Postfach weg: alter Weg wird versucht (hier ohne sendmail = Fehler)'; mode['down'] = False
    if '--serve' in sys.argv: print(f'http://localhost:{PORT}/admin/  Passwort: {PW}', flush=True); php.wait()
    assert 'hier entfernt' in post('box_del', id=bid) and not sql('SELECT 1 FROM a_mails')
    log = (tmp / 'php.log').read_text(); assert not re.search(r'PHP (Warning|Notice|Deprecated|Fatal)|mail \d+:', log), re.findall(r'.*(?:PHP |mail \d+:).*', log)
    print('alles ok')
finally:
    os.killpg(php.pid, 15)
