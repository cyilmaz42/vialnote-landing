#!/usr/bin/env python3
"""Upload files to vialnote.de via web/api/deploy.php.
Usage: VIALNOTE_DEPLOY_KEY=... python3 tools/deploy.py [--dry] [--url URL] web/konto/konto.js web/index.html ...
A folder uploads every file in it. Paths are relative to the repo root (web/... or private/...)."""
import base64, json, os, sys, urllib.request
from pathlib import Path

args = sys.argv[1:]
dry = '--dry' in args
url = 'https://www.vialnote.de/api/deploy.php'
if '--url' in args:
    url = args[args.index('--url') + 1]
paths = [a for i, a in enumerate(args) if not a.startswith('--') and (i == 0 or args[i - 1] != '--url')]
key = os.environ.get('VIALNOTE_DEPLOY_KEY', '')
if not key or not paths:
    sys.exit('need VIALNOTE_DEPLOY_KEY and at least one path')
root = Path(__file__).resolve().parent.parent
files = []
for p in paths:
    full = root / p
    for f in ([full] if full.is_file() else sorted(x for x in full.rglob('*') if x.is_file())):
        files.append({'path': f.relative_to(root).as_posix(), 'b64': base64.b64encode(f.read_bytes()).decode()})
# shortcut: batches of ~600 KB raw, because nginx often limits request bodies to 1 MB; a single bigger file would fail
batch, size, batches = [], 0, []
for f in files:
    n = len(f['b64'])
    if batch and size + n > 800_000:
        batches.append(batch); batch, size = [], 0
    batch.append(f); size += n
if batch: batches.append(batch)
for b in batches:
    req = urllib.request.Request(url, data=json.dumps({'files': b, 'dry': dry}).encode(), method='POST',
                                 headers={'Content-Type': 'application/json', 'Authorization': 'Bearer ' + key, 'User-Agent': 'vialnote-deploy'})
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            res = json.load(r)
    except urllib.error.HTTPError as e:
        sys.exit(f'HTTP {e.code}: {e.read().decode()[:300]}')
    for f in res['files']:
        print(f"{f['status']:8} {f['path']}")
    print('backup:', res.get('backup'))
