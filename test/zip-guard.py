#!/usr/bin/env python3
"""The zip guard and the release splitter (finding F-18). Uses only synthetic zips in a temp folder."""
import hashlib, os, stat, subprocess, sys, tempfile, zipfile
from pathlib import Path
ROOT = Path(__file__).resolve().parents[1]
G = ROOT / 'tools' / 'zip-guard.py'; S = ROOT / 'tools' / 'split-plesk-release.py'
def guard(*z): return subprocess.run([sys.executable, str(G), *map(str, z)], capture_output=True, text=True)
def ok(n):
    i = zipfile.ZipInfo(n); i.external_attr = 0o100644 << 16; return i
def mk(path, names):
    with zipfile.ZipFile(path, 'w') as z:
        for n in names: z.writestr(ok(n), 'x')
t = Path(tempfile.mkdtemp())
clean = t / 'clean.zip'; mk(clean, ['app/Cloud/Owner.php', 'app/Cloud/control-mysql.sql', 'public/index.php', 'writable/index.html', 'writable/cloud/index.html', 'writable/.htaccess', 'assets/index.js'])
assert guard(clean).returncode == 0, guard(clean).stdout
for bad in ['writable/cloud/owner.php', 'owner.php', 'x/.env', '.env.production', 'private/test/x', 'writable/cloud/control.sqlite', 'writable/logs/a.log',
            'writable/cloud/p.backup', 'k/signing.pem', 'a/service-account-x.json', 'license-admin/.state.json', 'PRIVATE-credentials.txt', 'writable/cloud/data.bin',
            'test/interop/router.php', 'interop/ctl.php', 'waraqatak_sync/lib/waraqatak_sync.dart', 'x/bin/interop.dart', 'driver/pubspec.yaml', 'd/.dart_tool/x']:
    z = t / 'bad.zip'; mk(z, ['app/a.php', bad]); r = guard(z)
    assert r.returncode == 1 and bad in r.stdout, (bad, r.stdout)
assert guard(t / 'missing.zip').returncode == 2
# Permissions: files that only the owner can read are refused (Plesk extracts with the stored modes).
z = t / 'perm.zip'
with zipfile.ZipFile(z, 'w') as zf:
    i = zipfile.ZipInfo('index.html'); i.external_attr = 0o100600 << 16; zf.writestr(i, 'x')
r = guard(z); assert r.returncode == 1 and 'permissions' in r.stdout, r.stdout
with zipfile.ZipFile(z, 'w') as zf:
    i = zipfile.ZipInfo('index.html'); i.external_attr = 0o100644 << 16; zf.writestr(i, 'x')
    d = zipfile.ZipInfo('assets/'); d.external_attr = (0o040755 << 16) | 0x10; zf.writestr(d, '')
assert guard(z).returncode == 0
# The splitter: the full zip has secrets, the output must not, and the secrets must be loose private files.
out = t / 'plesk'; out.mkdir()
full = out / 'api.almhdy24.com-plesk.zip'
with zipfile.ZipFile(full, 'w') as z:
    for n, body in [('app/Cloud/Owner.php', 'code'), ('system/Boot.php', 'fw'), ('vendor/autoload.php', 'v'), ('public/index.php', 'i'), ('.htaccess', 'h'),
                    ('.env', 'SECRET=1'), ('writable/cloud/owner.php', '<?php return ["sign"=>"s"];'), ('writable/index.html', 'x')]: z.writestr(ok(n), body)
mk(out / 'panel.almhdy24.com-plesk.zip', ['index.html', 'assets/a.js']); (out / 'control-mysql.sql').write_text('--')
r = subprocess.run([sys.executable, str(S), str(out)], capture_output=True, text=True); assert r.returncode == 0, r.stdout + r.stderr
assert not full.exists()
names = zipfile.ZipFile(out / 'api.almhdy24.com-upgrade.zip').namelist()
assert sorted(names) == ['app/Cloud/Owner.php', 'public/index.php', 'system/Boot.php', 'vendor/autoload.php'], names
assert guard(out / 'api.almhdy24.com-upgrade.zip').returncode == 0
assert (out / 'first-install' / 'owner.php').read_text().startswith('<?php') and (out / 'first-install' / '.env').read_text() == 'SECRET=1'
assert stat.S_IMODE((out / 'first-install' / 'owner.php').stat().st_mode) == 0o600
sums = dict(l.split()[::-1] for l in (out / 'SHA256SUMS').read_text().splitlines())
assert sums['api.almhdy24.com-upgrade.zip'] == hashlib.sha256((out / 'api.almhdy24.com-upgrade.zip').read_bytes()).hexdigest() and 'api.almhdy24.com-plesk.zip' not in sums
# The builder calls the splitter and fails the build if it fails.
src = (ROOT / 'tools' / 'make-plesk-release').read_text()
assert 'split-plesk-release.py' in src and "fail('the zip secret guard failed" in src
print('PASS zip guard: forbidden names caught, clean zip passes, split removes secrets from the zip and writes them as private loose files')
