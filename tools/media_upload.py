#!/usr/bin/env python3
"""Upload a picture or video for Instagram to vialnote.de/media/ig/ and attach it to a content-plan post.
Usage: VIALNOTE_DEPLOY_KEY=... python3 tools/media_upload.py FILE [--row ID | --date YYYY-MM-DD] [--url URL]
--date attaches to the single Instagram post on that day. Prints the public URL."""
import json, os, secrets, sys, urllib.parse, urllib.request

args = sys.argv[1:]
def opt(name):
    return args[args.index(name) + 1] if name in args else ''
url = opt('--url') or 'https://www.vialnote.de/api/ig.php?r=upload'
path = next(a for i, a in enumerate(args) if not a.startswith('--') and (i == 0 or not args[i - 1].startswith('--')))
key = os.environ['VIALNOTE_DEPLOY_KEY']
data = open(path, 'rb').read()
uid = secrets.token_hex(12)
CH = 700 * 1024
off = 0
while True:
    part = data[off:off + CH]
    last = off + CH >= len(data)
    h = {'Authorization': 'Bearer ' + key, 'X-Upload-Id': uid, 'X-Name': urllib.parse.quote(os.path.basename(path)), 'X-Offset': str(off),
         'X-Final': '1' if last else '0', 'X-Row': opt('--row') or '0', 'Content-Type': 'application/octet-stream', 'User-Agent': 'vialnote-media'}
    if opt('--date'): h['X-Date'] = opt('--date')
    try:
        with urllib.request.urlopen(urllib.request.Request(url, data=part, headers=h, method='POST'), timeout=120) as r:
            res = json.load(r)
    except urllib.error.HTTPError as e:
        sys.exit(f'HTTP {e.code}: {e.read().decode()[:300]}')
    if last:
        print(json.dumps(res, ensure_ascii=False)); break
    off += CH
