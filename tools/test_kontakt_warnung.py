#!/usr/bin/env python3
"""Testet die Warnung auf der Kontaktseite: nur bei TikTok/Instagram ohne E-Mail. Usage: python3 tools/test_kontakt_warnung.py [--serve]"""
import http.cookiejar, os, re, sqlite3, subprocess, sys, tempfile, time, urllib.parse, urllib.request
from pathlib import Path
ROOT, PW, PORT = Path(__file__).resolve().parent.parent, 'lokales-testpasswort-123', 8799
tmp = Path(tempfile.mkdtemp())
(tmp / 'config.php').write_text(f"<?php return ['site_url'=>'http://localhost:{PORT}','admin_token'=>'{PW}','ip_salt'=>'x','db_path'=>'{tmp}/d/db.sqlite'];")
php = subprocess.Popen(['php', '-S', f'localhost:{PORT}', '-t', str(ROOT / 'web')], env={**os.environ, 'VIALNOTE_CONFIG': str(tmp / 'config.php')}, stderr=open(tmp / 'php.log', 'w'))
time.sleep(1)
web = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def get(q='', data=None): return web.open(f'http://localhost:{PORT}/admin/?{q}', data).read().decode()
try:
    get(); get(data=urllib.parse.urlencode({'action': 'login', 'password': PW}).encode())
    c = sqlite3.connect(tmp / 'd/db.sqlite')
    for i, (pl, mail) in enumerate([('tiktok', None), ('instagram', ''), ('tiktok', 'a@example.com'), ('youtube', None), (None, None)], 1):
        c.execute("INSERT INTO a_influencer (id, name, plattform, email) VALUES (?, 'Test', ?, ?)", (i, pl, mail))
    c.execute("INSERT INTO a_shops (id, name) VALUES (1, 'Shop')"); c.commit()
    if '--serve' in sys.argv: print(f'http://localhost:{PORT}/admin/  Passwort: {PW}', flush=True); php.wait()
    warn = lambda q: 'Nicht als Direktnachricht schicken' in get(q)
    assert [warn(f'p=influencer&contact={i}') for i in range(1, 6)] == [True, True, False, False, False]
    assert not warn('p=shops&contact=1')
    assert not re.search(r'PHP (Warning|Notice|Fatal|Deprecated)', (tmp / 'php.log').read_text())
    print('ok')
finally:
    php.kill()
