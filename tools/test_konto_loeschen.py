#!/usr/bin/env python3
"""Testet das Löschen von App-Konten im Dashboard lokal (php -S): alles vom Konto ist weg, das andere Konto bleibt unberührt.
Usage: python3 tools/test_konto_loeschen.py [--serve]"""
import http.cookiejar, os, re, sqlite3, subprocess, sys, tempfile, time, urllib.error, urllib.parse, urllib.request
from pathlib import Path
ROOT, PW, PORT = Path(__file__).resolve().parent.parent, 'lokales-testpasswort-123', 8797
tmp = Path(tempfile.mkdtemp())
(tmp / 'config.php').write_text(f"""<?php return ['site_url'=>'http://localhost:{PORT}','mail_from'=>'hallo@vialnote.de','mail_name'=>'Vialnote','admin_token'=>'{PW}',
 'ip_salt'=>'x','db_path'=>'{tmp}/d/db.sqlite','mail_log'=>true];""")
php = subprocess.Popen(['php', '-S', f'localhost:{PORT}', '-t', str(ROOT / 'web')], env={**os.environ, 'VIALNOTE_CONFIG': str(tmp / 'config.php')}, stderr=open(tmp / 'php.log', 'w'))
time.sleep(1)
web = urllib.request.build_opener(urllib.request.ProxyHandler({}), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def sql(q, *a):
    c = sqlite3.connect(tmp / 'd/db.sqlite'); r = c.execute(q, a).fetchall(); c.commit(); c.close(); return r
def get(q=''): return web.open(f'http://localhost:{PORT}/admin/?{q}').read().decode()
def post(**kw): return web.open(f'http://localhost:{PORT}/admin/', urllib.parse.urlencode(kw).encode()).read().decode()

try:
    get(); post(action='login', password=PW)
    assert 'Noch keine App-Konten' in get('p=appusers')
    subprocess.run(['php', '-r', f"require '{ROOT}/private/lib.php'; require '{ROOT}/private/app_account.php'; app_db();"], env={**os.environ, 'VIALNOTE_CONFIG': str(tmp / 'config.php')}, check=True)
    tables = [t for (t,) in sql("SELECT name FROM sqlite_master WHERE type='table' AND sql LIKE '%REFERENCES app_users(id)%'")]
    assert len(tables) == 8, tables
    for i, (mail, plan, food) in enumerate([('tippfehler@example.com', 'free', 0), ('abo@example.com', 'pro', 0), ('kauf@example.com', 'lifetime', 0), ('food@example.com', 'free', 1)], 1):
        sql('INSERT INTO app_users (id, email, pw_hash, plan, food) VALUES (?, ?, ?, ?, ?)', i, mail, 'x', plan, food)
        for t in tables: # jede Tabelle mit einer Zeile je Konto, Pflichtfelder mit Platzhaltern
            cols = [(c[1], c[2]) for c in sql(f'PRAGMA table_info({t})') if c[3] or c[5]]
            sql(f"INSERT INTO {t} ({','.join(c for c, _ in cols)}) VALUES ({','.join('?' * len(cols))})", *[i if c == 'user_id' or ty == 'INTEGER' else f'{t}{i}' for c, ty in cols])
        (tmp / f'd/photos/{i}').mkdir(parents=True); (tmp / f'd/photos/{i}/foto123').write_text('x')
    h = get('p=appusers')
    asks = {m.group(1): m.group(0) for m in re.finditer(r'data-confirm="Konto (\S+) endgültig[^"]*"', h)}
    assert len(asks) == 4
    assert 'ACHTUNG' not in asks['tippfehler@example.com'] and 'Lifetime' in asks['kauf@example.com']
    assert all('laufendes Store-Abo' in asks[m] for m in ('abo@example.com', 'food@example.com'))
    csrf = re.search(r'data-csrf="(\w+)"', h).group(1)
    try: post(p='appusers', action='konto_del', id=1, csrf='falsch'); assert False
    except urllib.error.HTTPError as e: assert e.code == 400
    assert len(sql('SELECT 1 FROM app_users')) == 4
    if '--serve' in sys.argv: print(f'http://localhost:{PORT}/admin/  Passwort: {PW}', flush=True); php.wait()

    assert 'Konto tippfehler@example.com gelöscht.' in post(p='appusers', action='konto_del', id=1, csrf=csrf)
    assert sorted(sql('SELECT id FROM app_users')) == [(2,), (3,), (4,)]
    for t in tables: assert sorted(sql(f'SELECT user_id FROM {t}')) == [(2,), (3,), (4,)], t
    assert sorted(d.name for d in (tmp / 'd/photos').iterdir()) == ['2', '3', '4']
    assert 'gibt es nicht mehr' in post(p='appusers', action='konto_del', id=1, csrf=csrf)
    assert len(sql('SELECT 1 FROM app_users')) == 3
    log = (tmp / 'php.log').read_text()
    assert not re.search(r'PHP (Warning|Notice|Fatal|Deprecated)', log), log[-1500:]
    print('ok')
finally:
    php.kill()
