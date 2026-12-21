#!/usr/bin/env python3
"""Turns the verified full API zip of tools/make-plesk-release into a zip that is safe for a live site (finding F-18).

Input  (OUT = release/plesk): api.almhdy24.com-plesk.zip (verified, holds .env and writable/cloud/owner.php)
Output: api.almhdy24.com-upgrade.zip   app, system, vendor, public only: no .env, no writable/, no root .htaccess, no owner.php
        first-install/.env and first-install/owner.php   loose files, mode 600, NEVER zipped
        SHA256SUMS rewritten; the full zip is deleted; every remaining zip must pass tools/zip-guard.py.
"""
import hashlib, importlib.util, os, stat, sys, zipfile
from pathlib import Path

out = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(__file__).resolve().parents[1] / 'release' / 'plesk'
spec = importlib.util.spec_from_file_location('zipguard', Path(__file__).with_name('zip-guard.py'))
guard = importlib.util.module_from_spec(spec); spec.loader.exec_module(guard)

full = out / 'api.almhdy24.com-plesk.zip'
upgrade = out / 'api.almhdy24.com-upgrade.zip'
first = out / 'first-install'
KEEP = ('app/', 'system/', 'vendor/', 'public/')

first.mkdir(mode=0o700, exist_ok=True)
with zipfile.ZipFile(full) as src, zipfile.ZipFile(upgrade, 'w', zipfile.ZIP_DEFLATED) as dst:
    for info in src.infolist():
        n = info.filename
        if n == '.env': (first / '.env').write_bytes(src.read(n)); os.chmod(first / '.env', 0o600)
        elif n == 'writable/cloud/owner.php': (first / 'owner.php').write_bytes(src.read(n)); os.chmod(first / 'owner.php', 0o600)
        if n.startswith(KEEP): dst.writestr(info, src.read(n))   # keeps the stored mode and timestamp
(first / 'README.txt').write_text(
    "FIRST INSTALL ONLY. These two files are secrets and are deliberately not inside any zip.\n"
    "- .env goes to the API root (mode 600). owner.php goes to writable/cloud/owner.php (mode 640).\n"
    "- Never copy them onto a site that is already running: owner.php holds the signing secret, and replacing it breaks every license seat,\n"
    "  trial, feedback and push link and every stored provider credential. Upgrades use api.almhdy24.com-upgrade.zip only.\n", encoding='utf-8')
os.chmod(first / 'README.txt', 0o600)
full.unlink()

sums = ''
for name in ('api.almhdy24.com-upgrade.zip', 'panel.almhdy24.com-plesk.zip', 'control-mysql.sql'):
    sums += hashlib.sha256((out / name).read_bytes()).hexdigest() + '  ' + name + '\n'
(out / 'SHA256SUMS').write_text(sums)
rc = guard.main([str(upgrade), str(out / 'panel.almhdy24.com-plesk.zip')])
if rc: sys.exit(rc)
print('SPLIT OK: upgrade zip is safe for a live site; first-install secrets are loose files in', first)
