#!/usr/bin/env python3
"""Testet die Seite Schlüssel lokal (php -S, nachgebaute Claude-API): Status, Speichern, und dass nichts Gespeichertes verloren geht.
Usage: python3 tools/test_keys.py [--serve]   (--serve lässt den Server danach laufen, Login: siehe PW)"""
import http.cookiejar, http.server, os, re, sqlite3, subprocess, sys, tempfile, threading, time, urllib.parse, urllib.request
from pathlib import Path
ROOT, PW, PORT, AI = Path(__file__).resolve().parent.parent, 'lokales-testpasswort-123', 8795, 8796

class Claude(http.server.BaseHTTPRequestHandler):
    def do_POST(self):
        self.rfile.read(int(self.headers.get('content-length', 0)))
        ok = 'gut' in self.headers.get('x-api-key', '')
        self.send_response(200 if ok else 401); self.end_headers()
        self.wfile.write(b'{"content":[{"type":"text","text":"OK"}],"usage":{}}' if ok else b'{"error":{"message":"invalid x-api-key"}}')
    def log_message(self, *a): pass

tmp = Path(tempfile.mkdtemp())
(tmp / 'config.php').write_text(f"""<?php return ['site_url'=>'http://localhost:{PORT}','mail_from'=>'hallo@vialnote.de','mail_name'=>'Vialnote','admin_token'=>'{PW}',
 'ip_salt'=>'x','db_path'=>'{tmp}/d/db.sqlite','mail_log'=>true,'anthropic_url'=>'http://127.0.0.1:{AI}'];""")
threading.Thread(target=http.server.ThreadingHTTPServer(('127.0.0.1', AI), Claude).serve_forever, daemon=True).start()
php = subprocess.Popen(['php', '-S', f'localhost:{PORT}', '-t', str(ROOT / 'web')], env={**os.environ, 'VIALNOTE_CONFIG': str(tmp / 'config.php'), 'no_proxy': '127.0.0.1,localhost'}, stderr=open(tmp / 'php.log', 'w'))
time.sleep(1)
web = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def rows():
    c = sqlite3.connect(tmp / 'd/db.sqlite'); r = dict(c.execute('SELECT k, v FROM a_settings')); c.close(); return r
def put(k, v):
    c = sqlite3.connect(tmp / 'd/db.sqlite'); c.execute('INSERT OR REPLACE INTO a_settings VALUES (?, ?)', (k, v)); c.commit(); c.close()
def get(q=''): return web.open(f'http://localhost:{PORT}/admin/?{q}').read().decode()
def post(action, **kw):
    r = web.open(f'http://localhost:{PORT}/admin/', urllib.parse.urlencode({'action': action, 'p': 'keys', 'csrf': csrf, **kw}).encode())
    if action != 'login': assert r.url.endswith('?p=keys'), r.url
    return r.read().decode()
def status(html, i): return re.search(rf'id="k-{i}">.*?<span class="tag[^"]*">([^<]+)<', html, re.S)[1]

try:
    csrf = ''
    csrf = re.search(r'data-csrf="(\w+)"', post('login', password=PW))[1]
    h = get('p=keys')
    assert '0 von 5 hinterlegt' in h and status(h, 'apple') == 'fehlt' and status(h, 'bedrock') == 'nicht nötig'
    assert 'p=keys#k-anthropic' in get('p=ai')

    old, p8 = 'sk-ant-gut-' + 'A' * 30 + 'alt1', subprocess.run(['openssl', 'genpkey', '-algorithm', 'EC', '-pkeyopt', 'ec_paramgen_curve:P-256'], capture_output=True, text=True, check=True).stdout.strip()
    assert 'getestet' in post('save_key', api_key=old)
    post('save_rc', rc_key='sk_' + 'r' * 20 + 'RCRC')
    post('save_apple', apple_kid='abcde12345', apple_p8=p8.replace('\n', '\r\n'))
    for k, v in {'ig_token': 'IG' + 'x' * 40, 'ig_username': 'vialnote.app', 'ig_last_run': str(int(time.time())), 'tg_token': '1:' + 'y' * 35, 'tg_bot': 'testbot'}.items(): put(k, v)
    h = get('p=keys')
    assert '4 von 5 hinterlegt' in h and status(h, 'telegram') == 'unvollständig', status(h, 'telegram')
    assert [status(h, i) for i in ('anthropic', 'revenuecat', 'apple', 'instagram')] == ['hinterlegt'] * 4
    assert 'ABCDE12345' in h and 'endet auf …alt1' in h
    before = rows()
    assert before['apple_p8'] == p8

    # Nichts Geheimes im Quelltext, auf keiner der beiden Seiten
    for page in (h, get('p=ai')):
        for k in ('anthropic_api_key', 'revenuecat_secret', 'ig_token', 'tg_token'): assert before[k] not in page, k
        assert p8.split('\n')[1] not in page

    # Leere, falsche oder abgelehnte Eingaben lassen alles, wie es war
    post('save_key'); post('save_rc'); post('save_apple'); post('save_bedrock')
    post('save_apple', apple_kid='ZZZZZ99999'); post('save_apple', apple_p8=p8); post('save_apple', apple_kid='ZZZZZ99999', apple_p8='kaputt')
    assert 'bisherige gilt weiter' in post('save_key', api_key='sk-ant-' + 'B' * 30)
    assert rows() == before

    # Entfernen trifft nur den einen Schlüssel
    post('delete_rc')
    assert rows() == {k: v for k, v in before.items() if k != 'revenuecat_secret'}
    put('revenuecat_secret', before['revenuecat_secret'])
    log = (tmp / 'php.log').read_text()
    assert not re.search(r'PHP (Warning|Notice|Fatal|Deprecated)', log), log[-1500:]
    print('ok')
    if '--serve' in sys.argv: print(f'http://localhost:{PORT}/admin/  Passwort: {PW}', flush=True); php.wait()
finally:
    php.kill()
