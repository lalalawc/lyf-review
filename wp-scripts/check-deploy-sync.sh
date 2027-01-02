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
SKIP_DIRS = {'.git', '.github', '__pycache__', 'node_modules'}
def files():
    # Exclude VCS/CI internals: in a GitHub Actions checkout .git exists
    # and must not be treated as repo files (GPT 21ece76).
    return sorted(p for p in src.rglob('*') if p.is_file()
                  and p.name != 'SHA256SUMS'
                  and not (set(p.parts) & SKIP_DIRS))
def digest(p):
    return hashlib.sha256(p.read_bytes()).hexdigest()
# CI run 4 (05c8b44, 2027-01-02): the GitHub repo also carries 18 legacy
# files from before the 20270101 src layout (old READMEs, the disabled
# 20261231 deploy pack, root copies of MU plugins, old wp/ exports).
# They are kept in git history/repo for review but are NOT part of the
# current deployment package, so they must not be required in
# SHA256SUMS. They still go through the content scans below (files()).
# Any NEW file not listed here still fails the manifest check.
LEGACY_NOT_IN_MANIFEST = {
    '.gitattributes',
    'README-20261230.md',
    'README-full-audit-20261231.md',
    'README-p0-fix-20261231.md',
    'deploy-20261231-v2/README-DISABLED.md',
    'deploy-20261231-v2/README-部署验证清单.md',
    'deploy-20261231-v2/deploy.sh',
    'lyf-fix-20261227.php',
    'lyf-notice.php',
    'lyf-pccc-confirm-20261227.php',
    'lyf-pccc-confirm.php',
    'lyf-pccc-crypto.php',
    'lyf-store-custom-20261227.php',
    'wp/notice-pccc-fix.sh',
    'wp/pccc-guide.html',
    'wp/tactile-guide.html',
    'wp/wp-ko-descriptions.json',
    'wp/wp-sync.php',
}
def manifest_files():
    return [p for p in files() if p.as_posix() not in LEGACY_NOT_IN_MANIFEST]
if '--write' in sys.argv[1:]:
    manifest.write_text(''.join(f"{digest(p)}  {p.as_posix()}\n" for p in manifest_files()), encoding='utf-8')
    print(f"wrote SHA256SUMS ({len(manifest_files())} files)")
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
for p in manifest_files():
    name = p.as_posix()
    if name not in listed:
        fail.append(f'not in SHA256SUMS: {name}')
    elif listed[name] != digest(p):
        fail.append(f'hash differs from SHA256SUMS: {name}')
for name in listed:
    if not (src / name).is_file():
        fail.append(f'in SHA256SUMS but missing on disk: {name}')
# 1b) root copies of MU plugins (synced by push tooling) must match source
for name in ('lyf-fix-20261227.php', 'lyf-notice.php', 'lyf-pccc-confirm.php',
             'lyf-pccc-crypto.php', 'lyf-store-custom-20261227.php'):
    root_copy, source = src / name, src / 'wp-mu-plugins' / name
    if root_copy.is_file() and source.is_file() \
            and root_copy.read_bytes() != source.read_bytes():
        fail.append(f'root copy differs from wp-mu-plugins source: {name}')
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
    snip = json.loads(jf.read_text(encoding='utf-8'))['snippets'][0]
    code = snip['code'].rstrip()
    # GPT 629e78f #26: inert/superseded snippet exports must not be
    # active=true (importing them must not enable anything; online #8
    # must stay disabled/deleted, deploy-20270101/README.md).
    if ('SUPERSEDED' in code or 'intentionally registers nothing' in code) and snip.get('active'):
        fail.append(f'inert snippet export has active=true: {jf}')
    if not pf.is_file():
        fail.append(f'snippet php copy missing: {pf}')
    elif code not in pf.read_text(encoding='utf-8'):
        fail.append(f'snippet php copy out of sync with json export: {pf}')
# 5) README lists snippet #9
readme = (src / 'README-20270101.md').read_text(encoding='utf-8')
if 'lyf-home-multi-add' not in readme:
    fail.append('README does not list snippet #9 (lyf-home-multi-add)')

# 6) deploy pack truly matches source: deploy-20270101 FILES == wp-mu-plugins
mu = sorted(x.name for x in (src/'wp-mu-plugins').glob('lyf-*.php'))
deploy = src/'deploy-20270101'/'deploy.sh'
if not deploy.is_file():
    fail.append('deploy-20270101/deploy.sh missing')
else:
    m = re.search(r'^FILES="([^"]+)"', deploy.read_text(encoding='utf-8'), re.M)
    listed_files = sorted(m.group(1).split()) if m else []
    if listed_files != mu:
        fail.append(f'deploy FILES {listed_files} != wp-mu-plugins {mu}')
    if 'wp-mu-plugins' not in deploy.read_text(encoding='utf-8'):
        fail.append('deploy.sh does not deploy from wp-mu-plugins source of truth')
# 7) legacy one-off scripts carry current threshold only (covered by #3 scan
#    over shopify/ and wp/ too); old deploy pack must stay disabled marker
for rel in ('shopify/shopify-apply.py', 'wp/wp-ddp-pccc.php'):
    if not (src/rel).is_file():
        fail.append(f'legacy script missing from repo layout: {rel}')
for f in fail:
    print('FAIL', f)
print(f"check-deploy-sync: {'PASS' if not fail else 'FAIL'} ({len(manifest_files())} manifest files, {len(files())} total files, {len(fail)} problems)")
sys.exit(1 if fail else 0)
PY
# 8) Migration-script safety tests (GPT f7532a3 P2-5): dependency files
# ship beside scripts, copies identical, preflight/backup/rollback
# guards present. CI has php; local boxes without php skip with notice.
if command -v php >/dev/null 2>&1; then
  php wp-scripts/migration-scripts-test.php || exit 1
else
  echo "migration-scripts-test: SKIP (no php on this box, CI runs it)"
fi
