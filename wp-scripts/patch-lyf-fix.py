#!/usr/bin/env python3
"""Patch lyf-fix.php dimension formatting so empty/non-numeric dimensions
fall back to the 'to be updated' text instead of 'N/A cm'.
Anchored + idempotent; not fatal if anchors differ (mu-plugin backstop
and meta cleanup still apply), but prints what happened."""
import sys

def _lyf_safe_write(path, new_text, orig_text):
    """GPT 8e483a2 #9: backup (verified) -> atomic write -> php -l ->
    readback; any failure restores the backup and exits nonzero."""
    import os, subprocess, tempfile, time
    bk = f"{path}.bak-{time.strftime('%Y%m%d-%H%M%S')}"
    with open(bk, 'w', encoding='utf-8') as fh: fh.write(orig_text)
    if open(bk, encoding='utf-8').read() != orig_text:
        print('FAIL backup verify', bk); raise SystemExit(1)
    fd, tmp = tempfile.mkstemp(dir=os.path.dirname(path) or '.')
    try:
        with os.fdopen(fd, 'w', encoding='utf-8') as fh: fh.write(new_text)
        r = subprocess.run(['php', '-l', tmp], capture_output=True, text=True)
        if r.returncode != 0:
            print('FAIL php -l', r.stdout, r.stderr); raise SystemExit(1)
        os.replace(tmp, path)
        if open(path, encoding='utf-8').read() != new_text:
            raise IOError('readback mismatch')
    except BaseException:
        with open(path, 'w', encoding='utf-8') as fh: fh.write(orig_text)
        print('ROLLED BACK', path, 'backup', bk)
        raise
    print('backup', bk)

import os
_base = '/var/www/wp-test/wp-content/mu-plugins'
f = os.path.join(_base, 'lyf-fix-20261227.php')
if not os.path.exists(f):
    f = os.path.join(_base, 'lyf-fix.php')
try:
    s = open(f, encoding='utf-8').read()
except FileNotFoundError:
    print('WARN lyf-fix(-20261227).php not found, skip patch')
    sys.exit(0)

orig = s

# 1) Array branch: only keep numeric dimension parts
old1 = "if (isset($dim[$dim_key]) && $dim[$dim_key] !== '' && $dim[$dim_key] !== null"
new1 = "if (isset($dim[$dim_key]) && is_numeric($dim[$dim_key])"
if new1 in s:
    print('lyf-fix array-branch guard already present')
elif old1 in s:
    s = s.replace(old1, new1)
    print('patched lyf-fix array-branch numeric guard')
else:
    print('WARN lyf-fix array-branch anchor not found')

# 2) Scalar branch: drop WooCommerce N/A strings (ko/en/ja)
old2 = "} elseif (is_scalar($dim) && (string) $dim !== '') {"
new2 = ("} elseif (is_scalar($dim) && trim((string) $dim) !== '' "
        "&& !preg_match('/^(N\\/A|該当なし|해당 없음|없음)(\\s*cm)?$/iu', trim((string) $dim))) {")
if '該当なし|해당 없음' in s:
    print('lyf-fix scalar-branch guard already present')
elif old2 in s:
    s = s.replace(old2, new2)
    print('patched lyf-fix scalar-branch N/A guard')
else:
    print('WARN lyf-fix scalar-branch anchor not found')

if s != orig:
    _lyf_safe_write(f, s, orig)
    print('lyf-fix.php updated')
else:
    print('lyf-fix.php unchanged')
