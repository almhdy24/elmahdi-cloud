#!/usr/bin/env python3
"""Fails when a zip contains a live-site secret or state file (finding F-18).

Usage: tools/zip-guard.py a.zip [b.zip ...]      exit 0 = clean, 1 = forbidden entry, 2 = unreadable
Forbidden anywhere in a zip: owner.php (exact name, so app/Cloud/Owner.php is fine), .env and .env.*, anything under private/,
data under writable/ (only writable/**/index.html and writable/.htaccess placeholders may exist), SQLite and backup files,
logs, key and keystore files, service-account and Firebase config files, .state.json, PRIVATE-credentials files, and the
test-only sync interop harness (interop/, waraqatak_sync/, .dart_tool/, *.dart, pubspec files).
"""
import re, sys, zipfile

FORBIDDEN = [
    (re.compile(r'(^|/)owner\.php$'), 'owner.php (password hash, TOTP secret, signing key)'),
    (re.compile(r'(^|/)\.env($|\.)'), '.env file'),
    (re.compile(r'(^|/)private/'), 'private/ folder'),
    (re.compile(r'\.(sqlite|sqlite-wal|sqlite-shm|db|backup|bak|log)$', re.I), 'database, backup or log file'),
    (re.compile(r'\.(pem|key|p12|pfx|jks|keystore)$', re.I), 'key or keystore file'),
    (re.compile(r'(^|/)(service-account[^/]*\.json|google-services\.json|GoogleService-Info\.plist)$', re.I), 'provider credential file'),
    (re.compile(r'(^|/)\.state\.json$'), 'license-admin session state'),
    (re.compile(r'(^|/)PRIVATE-credentials', re.I), 'credentials file'),
    # The sync interop harness (test/interop: vendored waraqatak_sync, Dart driver, php -S router and control script) is test only.
    (re.compile(r'(^|/)(interop|waraqatak_sync|interop_driver|\.dart_tool)/|\.dart$|(^|/)pubspec\.(yaml|lock)$'), 'test-only interop code'),
]
WRITABLE_OK = re.compile(r'^(.*/)?writable/((.*/)?index\.html|\.htaccess|)$')

def scan(path):
    problems = []
    with zipfile.ZipFile(path) as z:
        for info in z.infolist():
            mode = (info.external_attr >> 16) & 0o7777
            if mode and not info.filename.startswith(('writable/', '.env')) and info.filename != '.env':
                need = 0o005 if info.is_dir() else 0o004
                if mode & need != need: problems.append((info.filename, f'permissions {oct(mode)}: the web server user could not read it (use 755 for folders, 644 for files)'))
        for n in z.namelist():
            for rx, why in FORBIDDEN:
                if rx.search(n): problems.append((n, why))
            m = re.search(r'(^|/)writable/(.*)$', n)
            if m and m.group(2) and not n.endswith('/') and not WRITABLE_OK.match(n):
                problems.append((n, 'data file under writable/'))
    return problems

def main(paths):
    code = 0
    for p in paths:
        try:
            problems = scan(p)
        except (OSError, zipfile.BadZipFile) as e:
            print(f'GUARD ERROR {p}: {e}'); code = max(code, 2); continue
        if problems:
            code = max(code, 1)
            for n, why in problems: print(f'GUARD FAIL {p}: {n}  [{why}]')
        else:
            with zipfile.ZipFile(p) as z: count = len(z.namelist())
            print(f'GUARD OK   {p}: {count} entries, no secret or state file')
    return code

if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]) if len(sys.argv) > 1 else 2)
