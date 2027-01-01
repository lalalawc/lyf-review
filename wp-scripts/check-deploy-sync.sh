#!/bin/bash
# Deployment-package <-> repo consistency check (run from anywhere).
#   bash wp-scripts/check-deploy-sync.sh           verify only
#   bash wp-scripts/check-deploy-sync.sh --write   regenerate SHA256SUMS first
# Checks: manifest hashes, run.sh package-file references resolve in repo
# layout, no active 30,000 free-shipping threshold outside the two named
# migration scripts, Code Snippets .php copies match their .json exports,
# README lists snippet #9.
set -uo pipefail
SRC="$(cd "$(dirname "$0")/.." && pwd)"
cd "$SRC" || exit 1
python3 - "$@" <<'PY'
import hashlib, json, pathlib, re, sys
src = pathlib.Path('.')
manifest = src / 'SHA256SUMS'
def files():
    return sorted(p for p in src.rglob('*') if p.is_file() and p.name != 'SHA256SUMS')
def digest(p):
    return hashlib.sha256(p.read_bytes()).hexdigest()
if '--write' in sys.argv[1:]:
    manifest.write_text(''.join(f"{digest(p)}  {p.as_posix()}\n" for p in files()), encoding='utf-8')
    print(f"wrote SHA256SUMS ({len(files())} files)")
fail = []
# 1) manifest matches tree exactly (no missing / extra / changed files)
listed = {}
if manifest.exists():
    for line in manifest.read_text(encoding='utf-8').splitlines():
        if line.strip():
            h, _, name = line.partition('  ')
            listed[name] = h
else:
    fail.append('SHA256SUMS missing (run with --write)')
for p in files():
    name = p.as_posix()
    if name not in listed:
        fail.append(f'not in SHA256SUMS: {name}')
    elif listed[name] != digest(p):
        fail.append(f'hash differs from SHA256SUMS: {name}')
for name in listed:
    if not (src / name).is_file():
        fail.append(f'in SHA256SUMS but missing on disk: {name}')
# 2) files referenced by run scripts exist in repo layout
refs = {
    'wp-scripts/visual-audit-run.sh': ['wp-scripts/dedupe-product-blocks.php',
        'wp-scripts/verify.sh', 'wp-mu-plugins/lyf-visual-audit-fix.php'],
    'wp-scripts/price-fix3-run.sh': ['wp-mu-plugins/lyf-paypal-usd.php'],
}
for script, needed in refs.items():
    for n in needed:
        if not (src / n).is_file():
            fail.append(f'{script} needs missing package file: {n}')
# 3) 30,000 only as old value inside migration scripts / verify residual check
allowed = {'wp-scripts/topbar-49900-run.sh', 'wp-scripts/price-fix3-run.sh',
           'wp-scripts/verify.sh', 'wp-scripts/check-deploy-sync.sh',
           'README-20270101.md'}
for p in files():
    if p.suffix in ('.php', '.sh', '.js', '.liquid', '.py') and p.as_posix() not in allowed:
        if re.search(r'30,?000', p.read_text(encoding='utf-8', errors='ignore')):
            fail.append(f'active 30,000 threshold outside migration scripts: {p}')
# 4) snippet .php copies match .json exports
for jf in sorted((src / 'wp-code-snippets').glob('*.json')):
    pf = jf.with_suffix('.php')
    code = json.loads(jf.read_text(encoding='utf-8'))['snippets'][0]['code'].rstrip()
    if not pf.is_file():
        fail.append(f'snippet php copy missing: {pf}')
    elif code not in pf.read_text(encoding='utf-8'):
        fail.append(f'snippet php copy out of sync with json export: {pf}')
# 5) README lists snippet #9
readme = (src / 'README-20270101.md').read_text(encoding='utf-8')
if 'lyf-home-multi-add' not in readme:
    fail.append('README does not list snippet #9 (lyf-home-multi-add)')
for f in fail:
    print('FAIL', f)
print(f"check-deploy-sync: {'PASS' if not fail else 'FAIL'} ({len(files())} files, {len(fail)} problems)")
sys.exit(1 if fail else 0)
PY
