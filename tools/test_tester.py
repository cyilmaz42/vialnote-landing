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
        q = {k: v[0] for k, v in urllib.parse.parse_qs(self.rfile.read(int(self.headers['content-length'])).decode()).items()}
        token, m = self.path[4:].split('/')
        calls.append((m, q))
        res = {'getMe': {'username': 'vialnote_test_bot'}, 'getUpdates': updates, 'getChatMemberCount': 5,
               'createChatInviteLink': {'invite_link': f'https://t.me/+link{len(calls)}'}}.get(m, True)
        ok = token == TOKEN and m not in fail
        self.send_response(200 if ok else 401); self.end_headers()
        self.wfile.write(json.dumps({'ok': True, 'result': res} if ok else {'ok': False, 'description': 'Unauthorized'}).encode())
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
