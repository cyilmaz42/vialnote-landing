#!/usr/bin/env python3
"""Testet die Mail-Vorlagen: alter Startwert wird ersetzt (auch mit \\r\\n), eigene Texte bleiben. Usage: python3 tools/test_vorlagen.py"""
import os, subprocess, tempfile
from pathlib import Path
ROOT = Path(__file__).resolve().parent.parent
tmp = Path(tempfile.mkdtemp())
(tmp / 'config.php').write_text(f"<?php return ['site_url'=>'http://localhost','ip_salt'=>'x','db_path'=>'{tmp}/d/db.sqlite'];")
code = r"""
require $argv[1] . '/private/admin_boot.php';
$db = admin_db($SCHEMA);
$q = fn() => $db->query("SELECT betreff, text FROM a_templates WHERE zielgruppe='influencer' ORDER BY id")->fetchAll(PDO::FETCH_NUM);
[[, $altB, $neuB], [, $altT, $neuT]] = $SCHEMA['templates']['ersetzt'];
$ok = $q() === [[$neuB, $neuT]];
$ins = $db->prepare("INSERT INTO a_templates (name, zielgruppe, betreff, text) VALUES ('x', 'influencer', ?, ?)");
$ins->execute([$altB, str_replace("\n", "\r\n", $altT)]);
$ins->execute(['Eigener Betreff', $altT . ' PS']);
admin_db($SCHEMA); admin_db($SCHEMA);
$ok = $ok && $q() === [[$neuB, $neuT], [$neuB, $neuT], ['Eigener Betreff', $altT . ' PS']];
$ok = $ok && !preg_match('/beim Nutzer|ohne Tracking|Community/', $neuB . $neuT);
echo $ok ? 'ok' : 'FEHLER ' . print_r($q(), true);
"""
out = subprocess.run(['php', '-r', code, '--', str(ROOT)], env={**os.environ, 'VIALNOTE_CONFIG': str(tmp / 'config.php')}, capture_output=True, text=True)
print(out.stdout, out.stderr)
raise SystemExit(out.stdout != 'ok')
