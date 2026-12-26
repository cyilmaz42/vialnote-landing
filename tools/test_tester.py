#!/usr/bin/env python3
"""Testet Tester-Anmeldung, Einladung und Rundnachricht lokal: php -S plus nachgebaute Telegram-API, Mails landen im Log.
Usage: python3 tools/test_tester.py [--serve]   (--serve lässt den Server danach laufen, Login: siehe PW)"""
import http.cookiejar, http.server, json, os, re, sqlite3, subprocess, sys, tempfile, threading, time, urllib.parse, urllib.request
from pathlib import Path
ROOT, PW = Path(__file__).resolve().parent.parent, 'lokales-testpasswort-123'
TOKEN = '123456789:' + 'A' * 35
PORT, TG = 8791, 8792
calls, updates, fail = [], [], set()

class Bot(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        body = self.rfile.read(int(self.headers.get('content-length', 0)))
        q = {'multipart': len(body)} if 'multipart' in self.headers.get('content-type', '') else {k: v[0] for k, v in urllib.parse.parse_qs(body.decode()).items()}
        token, m = self.path[4:].split('/')
        calls.append((m, q))
        res = {'getMe': {'username': 'vialnote_test_bot'}, 'getUpdates': updates, 'getChatMemberCount': 5, 'getChatMember': {'status': 'member' if q.get('user_id') != '666' else 'left'}, 'sendMessage': {'message_id': 7},
               'sendPoll': {'poll': {'id': 'P1'}}, 'getFile': {'file_path': 'photos/a.jpg'},
               'createChatInviteLink': {'invite_link': f'https://t.me/+link{len(calls)}'}}.get(m, True)
        ok = token == TOKEN and m not in fail
        self.send_response(200 if ok else 401); self.end_headers()
        self.wfile.write(json.dumps({'ok': True, 'result': res} if ok else {'ok': False, 'description': 'Unauthorized'}).encode())
    def do_GET(self):
        self.send_response(200); self.end_headers(); self.wfile.write(b'JPEGDATA')
    def log_message(self, *a): pass

tmp = Path(tempfile.mkdtemp())
(tmp / 'config.php').write_text(f"""<?php return ['site_url'=>'http://localhost:{PORT}','mail_from'=>'hallo@vialnote.de','mail_name'=>'Vialnote','admin_token'=>'{PW}',
 'ip_salt'=>'x','db_path'=>'{tmp}/d/db.sqlite','mail_log'=>true,'tg_api_base'=>'http://127.0.0.1:{TG}'];""")
threading.Thread(target=http.server.ThreadingHTTPServer(('127.0.0.1', TG), Bot).serve_forever, daemon=True).start()
env = {**os.environ, 'VIALNOTE_CONFIG': str(tmp / 'config.php'), 'no_proxy': '127.0.0.1,localhost'}
php = subprocess.Popen(['php', '-S', f'localhost:{PORT}', '-t', str(ROOT / 'web')], env=env, stderr=open(tmp / 'php.log', 'w'))
time.sleep(1)
web = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
sql = lambda q, *a: (lambda c: (c.execute(q, a).fetchall(), c.commit())[0])(sqlite3.connect(tmp / 'd/db.sqlite'))
mails = lambda: (tmp / 'd/mail.log').read_text() if (tmp / 'd/mail.log').exists() else ''

def signup(**kw):
    d = {'name': 'Anna', 'geraet': 'iphone', 'konto_email': 'anna@example.com', 'kontakt': 'mail', 'adult': True, 'consent': True, **kw}
    req = urllib.request.Request(f'http://localhost:{PORT}/api/tester.php', json.dumps(d).encode(), {'content-type': 'application/json'})
    try: return json.load(web.open(req))
    except urllib.error.HTTPError as e: return json.load(e)
def hook(update, secret=None):
    secret = secret or sql("SELECT v FROM a_settings WHERE k='tg_secret'")[0][0]
    req = urllib.request.Request(f'http://localhost:{PORT}/api/tg.php', json.dumps(update).encode(), {'content-type': 'application/json', 'X-Telegram-Bot-Api-Secret-Token': secret})
    try: return web.open(req).status
    except urllib.error.HTTPError as e: return e.code
def write(text=None, chat=42, name='Bea', **kw):
    n = len(calls); assert hook({'message': {'chat': {'id': chat, 'type': 'private', 'first_name': name}, **({'text': text} if text else {}), **kw}}) == 200
    return ' '.join(q.get('text', '') for m, q in calls[n:] if m == 'sendMessage')
def tap(data, chat=42):
    n = len(calls); assert hook({'callback_query': {'id': '1', 'data': data, 'message': {'chat': {'id': chat, 'type': 'private', 'first_name': 'Bea'}}}}) == 200
    return ' '.join(q.get('text', '') for m, q in calls[n:] if m == 'sendMessage')
def get(q=''): return web.open(f'http://localhost:{PORT}/admin/?{q}').read().decode()
def post(action, **kw):
    d = {'action': action, 'p': 'testers', 'csrf': csrf, **kw}
    return web.open(f'http://localhost:{PORT}/admin/', urllib.parse.urlencode(d).encode()).read().decode()

try:
    csrf = ''
    csrf = re.search(r'data-csrf="(\w+)"', post('login', password=PW))[1]
    # Alter Tester aus der WhatsApp-Zeit: keine Zustimmung zu Mails
    sql("INSERT INTO a_testers (name, telefon, geraet, gmail, status) VALUES ('Alt','0171 1','android','alt@gmail.com','installiert')")
    assert signup(kontakt='')['error'] == 'kontakt' and signup(konto_email='')['error'] == 'konto_email'
    assert signup() == {'ok': True, 'kanal': ''} and signup(name='Fremd', kontakt='telegram')['ok']
    assert sql("SELECT name, kontakt FROM a_testers WHERE konto_email='anna@example.com'") == [('Anna', 'mail')], 'Doppelte Adresse ändert nichts'
    # Handynummer ist freiwillig, wird geprüft und nur bei neuen Testern gespeichert
    assert signup(konto_email='tel@example.com', telefon='12')['error'] == 'telefon' and signup(konto_email='tel@example.com', telefon='ruf 0171 234567')['error'] == 'telefon'
    assert signup(konto_email='tel@example.com', telefon='+49 171 2345678')['ok'] and signup(telefon='0171 999999')['ok']
    assert sql("SELECT telefon FROM a_testers WHERE konto_email IN ('tel@example.com', 'anna@example.com') ORDER BY id") == [(None,), ('+49 171 2345678',)]
    sql("DELETE FROM a_testers WHERE konto_email='tel@example.com'")

    assert 'nicht nach einem Bot-Token' in post('tg_connect', tg_token='quatsch')
    assert 'Unauthorized' in post('tg_connect', tg_token='1' + TOKEN) and not sql("SELECT 1 FROM a_settings WHERE k='tg_token'")
    assert 'noch in keinem Kanal' in post('tg_connect', tg_token=TOKEN)
    updates[:] = [{'my_chat_member': {'chat': {'id': -100, 'type': 'channel', 'title': 'Vialnote Beta'}, 'new_chat_member': {'status': 'administrator'}}}]
    page = post('tg_find')
    assert 'Verbunden mit dem Kanal' in page and '(3 Mitglieder)' in page and TOKEN not in page
    kanal = signup(name='Tim', konto_email='tim@example.com', kontakt='telegram')['kanal']
    assert kanal.startswith('https://t.me/+')
    old = kanal; post('tg_link')
    assert ('revokeChatInviteLink', {'chat_id': '-100', 'invite_link': old}) in calls

    # Rundnachricht: Anna ist noch nicht eingeladen, Alt hat Mails nicht zugestimmt
    m0 = mails()
    post('broadcast', nonce='a', text='Hallo\nKanal', betreff='B', tg='1', mail='1')
    assert calls[-2] == ('sendMessage', {'chat_id': '-100', 'text': 'Hallo\nKanal'}) and mails() == m0
    anna = sql("SELECT id FROM a_testers WHERE name='Anna'")[0][0]
    post('invite_mail', id=anna, text='Dein Link')
    assert '[to anna@example.com] Dein Zugang' in mails() and sql('SELECT status FROM a_testers WHERE id=?', anna) == [('eingeladen',)]
    alt = sql("SELECT id FROM a_testers WHERE name='Alt'")[0][0]
    assert 'Nicht gesendet' in post('invite_mail', id=alt, text='x') and 'alt@gmail.com' not in mails()
    assert 'E-Mail: 1 von 1 gesendet' in post('broadcast', nonce='b', text='Neu', betreff='B', mail='1')
    n = len(mails())
    assert 'schon gesendet' in post('broadcast', nonce='b', text='Neu', betreff='B', mail='1') and len(mails()) == n
    assert signup(name='Alt', geraet='android', gmail='ALT@gmail.com', konto_email='')['ok']
    k, notiz = sql('SELECT kontakt, notiz FROM a_testers WHERE id=?', alt)[0]
    assert k is None and 'Erneut eingetragen' in notiz, 'fremde Adresse schaltet keine Mails frei'
    sql("UPDATE a_testers SET kontakt='mail' WHERE id=?", alt)
    post('broadcast', nonce='c', text='Zwei', betreff='B', mail='1')
    assert '[to alt@gmail.com] B' in mails() and 'tim@example.com' not in mails()
    fail.add('sendMessage')
    assert 'NICHT gesendet' in post('broadcast', nonce='d', text='x', tg='1')
    page = post('broadcast', nonce='e', text='Mein Entwurf')
    assert 'Bitte Telegram oder E-Mail' in page and '>Mein Entwurf</textarea>' in page
    fail.clear()

    # Kanal und Bot einrichten, Postfach, Umfragen
    n = len(calls)
    assert 'Kanal und Bot sind eingerichtet' in post('tg_setup', tg_about='', tg_welcome='')
    done = {m: q for m, q in calls[n:]}
    assert done['setWebhook']['url'].endswith('/api/tg.php') and done['setChatPhoto']['multipart'] > 10000 and done['pinChatMessage']['message_id'] == '7'
    assert '@vialnote_test_bot' in done['setChatDescription']['description'] and '{bot}' not in done['sendMessage']['text']
    assert len(done['setMyDescription']['description']) <= 512 and len(done['setMyShortDescription']['short_description']) <= 120
    n = len(calls); post('tg_setup', tg_about='', tg_welcome='Neu')
    assert 'editMessageText' in [m for m, _ in calls[n:]] and 'sendMessage' not in [m for m, _ in calls[n:]]
    assert 'setChatPhoto' not in [m for m, _ in calls[n:]], 'Bild nur einmal setzen'
    assert 'zu lang' in post('tg_setup', tg_about='x' * 256, tg_welcome='')
    post('tg_setup', tg_about='', tg_welcome='')

    assert hook({}, 'falsch') == 403
    assert 'nur für Tester' in write('Spam', chat=666) and not sql('SELECT 1 FROM a_tg_inbox')
    assert 'Hallo Bea' in write('/start kanal') and 'Datenschutz' in write('/datenschutz', chat=666)
    assert 'Screenshot' in tap('m:fehler')
    m0 = mails().count('Neue Nachricht von einem Tester')
    assert 'angekommen' in write('Absturz <b>beim</b> Start') and 'Dosierungen geben wir keine' in write('Wie viel mg soll ich nehmen, 5 mg?')
    write(photo=[{'file_id': 'klein'}, {'file_id': 'gross'}], caption='Bild')
    assert mails().count('Neue Nachricht von einem Tester') == m0 + 1, 'nur eine Mail, solange etwas offen ist'
    rows = sql('SELECT id, art, text, file_id FROM a_tg_inbox ORDER BY id')
    assert [r[1] for r in rows] == ['fehler'] * 3 and rows[2][3] == 'gross'
    page = get('p=testers&inbox=1')
    assert 'Absturz &lt;b&gt;beim' in page and 'Postfach (3)' in get('p=testers')
    assert web.open(f'http://localhost:{PORT}/admin/api.php?r=tgfile&id={rows[2][0]}').read() == b'JPEGDATA'
    assert 'Antwort gesendet' in post('tg_reply', id=rows[0][0], text='Danke!') and calls[-1][1]['chat_id'] == '42'
    assert '1 von 5' in tap('u:0') and '2 von 5' in tap('u:0:1') and 'Danke' in tap('u:4:0') and tap('u:0:9') == '' and tap('u:9:0') == ''
    assert dict(sql('SELECT frage, antwort FROM a_tg_umfrage')) == {'einrichten': 'Ging so', 'empfehlen': 'Ja'}
    tap('m:idee'); write('Dunkles Widget')
    page = get('p=testers&poll=wuensche')
    assert '<li>Dunkles Widget' in page and re.search(r'name="optionen"[^>]*></textarea>', page), 'Tester-Texte nie vorausfüllen, sie gingen sonst an alle'
    assert '2 bis 10 Antworten' in post('tg_poll', nonce='p0', frage='Q', optionen='A')
    assert 'Umfrage ist im Kanal' in post('tg_poll', nonce='p1', frage='Welches Widget?', optionen='Klein\r\nGroß')
    assert 'schon gesendet' in post('tg_poll', nonce='p1', frage='Welches Widget?', optionen='Klein\r\nGroß')
    hook({'poll': {'id': 'P1', 'options': [{'text': 'Klein', 'voter_count': 0}, {'text': 'Groß', 'voter_count': 4}]}})
    assert 'Groß: <b>4</b>' in get('p=testers&poll=1') and 'Neue Version von Vialnote ist da' in get('p=testers&msg=1&version=1')
    assert 'Einstellungen, Konto' in tap('m:pro') and 'genau eine' in write('habe keins') and 'genau eine' in write('a@example.com oder b@example.com')
    assert 'ist notiert' in write('Meine ist: Alt.App@Example.com.')
    assert 'ist notiert' in write('nur.adresse@example.com')
    pid = sql("SELECT id FROM a_tg_inbox WHERE art='pro'")[0][0]
    assert 'Welcher Tester' in get('p=testers&inbox=1') and 'zuerst den Tester' in post('tg_konto', id=pid)
    assert 'gespeichert' in post('tg_konto', id=pid, tester=alt) and sql('SELECT konto_email FROM a_testers WHERE id=?', alt) == [('alt.app@example.com',)]
    write('/loeschen')
    assert not sql('SELECT 1 FROM a_tg_inbox') and not sql('SELECT 1 FROM a_tg_umfrage') and not sql('SELECT 1 FROM a_tg_users')

    # Pro als Dankeschön mit Enddatum
    code = 'require "%s/private/app_lib.php"; foreach ([[null], ["2020-01-01"], [gmdate("Y-m-d")]] as [$d]) echo user_plan(["id"=>0,"email"=>"x@example.com","plan"=>"free","plan_checked_at"=>null,"comp_plan"=>"pro","comp_until"=>$d]), " "; app_db();' % ROOT
    assert subprocess.run(['php', '-r', code], env=env, capture_output=True, text=True).stdout.split() == ['pro', 'free', 'pro']
    post('dank', start=time.strftime('%Y-%m-%d'))  # ohne Tabelle app_users kein Absturz
    get('p=appusers')  # legt die Spalten an
    for m, plan, until in (('anna@example.com', None, None), ('alt.app@example.com', 'pro', None), ('tim@example.com', 'pro', '2020-01-01')):
        sql("INSERT INTO app_users (email, verified, plan, pw_hash) VALUES (?, 1, 'free', 'x')", m)
        sql('UPDATE app_users SET comp_plan=?, comp_until=? WHERE email=?', plan, until, m)
    sql("INSERT INTO a_testers (name, status) VALUES ('Ohne <Mail>', 'neu')")
    sql("INSERT INTO a_testers (name, status, konto_email, created_at) VALUES ('Spät', 'neu', 'spaet@example.com', '2099-01-01')")
    sql("INSERT INTO app_users (email, verified, plan, pw_hash) VALUES ('spaet@example.com', 1, 'free', 'x')")
    assert 'gültiges Startdatum' in post('dank', start='2020-01-01') and 'gültiges Startdatum' in post('dank', start='x')
    today = time.strftime('%Y-%m-%d')
    page = post('dank', start=today)
    end = subprocess.run(['php', '-r', f'echo date("Y-m-d", strtotime("{today} +1 year -1 day"));'], capture_output=True, text=True).stdout
    assert '2 Tester haben jetzt Pro' in page and '1 unverändert' in page and 'nach dem Start eingetragen' in page and 'Ohne &lt;Mail&gt;' in page and 'E-Mail fehlt' in page
    got = dict((e, (p, u)) for e, p, u in sql('SELECT email, comp_plan, comp_until FROM app_users'))
    assert got['anna@example.com'] == got['tim@example.com'] == ('pro', end) and got['alt.app@example.com'] == ('pro', None) and got['spaet@example.com'] == (None, None)
    assert '0 Tester haben' in post('dank', start=today)
    assert 'Ein Dankeschön an euch' in get('p=testers&msg=1&vorlage=dank')
    assert '1 Jahr Pro' in get(f'p=testers&invite={alt}') or 'erste Jahr Pro' in get(f'p=testers&invite={alt}')
    for q in ('p=testers&dank=1', 'p=testers&inbox=1', 'p=testers&poll=1', 'p=appusers'): assert not re.search(r'<b>(Warning|Notice|Deprecated|Fatal)', get(q)), q
    assert not re.search(r'Warning|Notice|Deprecated|Fatal', (tmp / 'php.log').read_text() + get('p=testers') + get('p=testers&msg=1') + get(f'p=testers&invite={anna}') + get(f'p=testers&invite={alt}'))
    # Zugänge: Startliste nur einmal, Links anklickbar und nur http(s), fehlende Anmeldung als „offen“
    page = get('p=portale')
    n = page.count('class="ext"')
    assert n > 15 and 'RevenueCat' in page and 's-offen' in page and '<tr class="grp">' in page
    post('save', p='portale', name='<b>Neu</b>', kategorie='andere', link='javascript:alert(1)', status='aktiv', login='x@example.com')
    page = get('p=portale')
    assert page.count('class="ext"') == n + 1 and '<b>Neu' not in page and 'href="javascript' not in page
    assert not re.search(r'Warning|Notice|Deprecated|Fatal', (tmp / 'php.log').read_text() + page + get('p=portale&edit=1'))
    sql("DELETE FROM a_portale WHERE kategorie='andere'")
    print('alles ok')
    if '--serve' in sys.argv: fail.clear(); print(f'http://localhost:{PORT}/admin/  Passwort: {PW}', flush=True); php.wait()
finally:
    php.kill()
