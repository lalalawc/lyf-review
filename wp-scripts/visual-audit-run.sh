#!/bin/bash
# Deploy AFTER wp-topbar-49900-20261231 (both touch mu-plugins; avoid race).
set -euo pipefail
WP=/var/www/wp-test
DIR="$(cd "$(dirname "$0")" && pwd)"
export WP_CLI_ALLOW_ROOT=1
# Repo layout: mu-plugin source lives in ../wp-mu-plugins; deployment
# package layout: sibling file. Resolve either, fail before any backup/write.
VISUAL_FIX="$DIR/lyf-visual-audit-fix.php"
[ -f "$VISUAL_FIX" ] || VISUAL_FIX="$DIR/../wp-mu-plugins/lyf-visual-audit-fix.php"
for f in "$VISUAL_FIX" "$DIR/dedupe-product-blocks.php" "$DIR/verify.sh"; do
  [ -f "$f" ] || { echo "MISSING package file: $f"; exit 1; }
done
[ "$(wp --path=$WP option get siteurl)" = "https://store.littleyellowflower.com" ] || { echo "siteurl mismatch"; exit 1; }
BK=/root/backups-visual-audit-$(date +%Y%m%d-%H%M%S); mkdir -p "$BK"; chmod 700 "$BK"
wp --path=$WP db export "$BK/db-before.sql" >/dev/null || { echo "ERROR db export failed, aborting before any write" >&2; exit 1; }
[ -s "$BK/db-before.sql" ] || { echo "ERROR db backup empty, aborting" >&2; exit 1; }
cp -a "$WP/wp-content/mu-plugins" "$BK/mu-plugins-before" || { echo "ERROR backup cp failed, aborting before any write" >&2; exit 1; }
[ -d "$BK/mu-plugins-before" ] || { echo "ERROR backup missing, aborting" >&2; exit 1; }
HAD_VISUAL_FIX=0; [ -f "$WP/wp-content/mu-plugins/lyf-visual-audit-fix.php" ] && HAD_VISUAL_FIX=1
echo "BACKUP $BK"
# GPT 629e78f #20: mid-run failure auto-rolls back DB + mu-plugins
# (armed only after backup verified; disarmed on success at the end).
lyf_rollback() {
  echo "FAILED mid-run, auto-rolling back from $BK" >&2
  wp --path=$WP db import "$BK/db-before.sql" || echo "DB ROLLBACK FAILED, manual: wp --path=$WP db import $BK/db-before.sql" >&2
  cp -a "$BK/mu-plugins-before/." "$WP/wp-content/mu-plugins/" || echo "MU ROLLBACK FAILED, manual: cp -a $BK/mu-plugins-before/. $WP/wp-content/mu-plugins/" >&2
  if [ "$HAD_VISUAL_FIX" = "0" ]; then rm -f "$WP/wp-content/mu-plugins/lyf-visual-audit-fix.php"; fi
  wp --path=$WP cache flush >/dev/null 2>&1 || true
}
trap lyf_rollback ERR
php -l "$VISUAL_FIX"
php -l "$DIR/dedupe-product-blocks.php"

# 1) Dedupe product blocks: dry-run first, show counts, then apply
echo "== dedupe dry-run =="
LYF_DRY_RUN=1 wp --path=$WP eval-file "$DIR/dedupe-product-blocks.php"
echo "== dedupe apply =="
wp --path=$WP eval-file "$DIR/dedupe-product-blocks.php"

# 2) Drawer single-product AJAX: only open drawer on success (was: opens even on error)
python3 - <<'PY'
f = '/var/www/wp-test/wp-content/mu-plugins/lyf-cart-drawer.php'
try:
    s = open(f, encoding='utf-8').read()
except FileNotFoundError:
    print('WARN lyf-cart-drawer.php not found, skip patch'); raise SystemExit(0)
old = "if(r&&r.fragments){$.each(r.fragments,function(k,v){$(k).replaceWith(v);});}open();"
new = "if(r&&r.error){window.location.href=f.attr('action')||window.location.href;return;}if(r&&r.fragments){$.each(r.fragments,function(k,v){$(k).replaceWith(v);});}open();"
if new in s:
    print('drawer error-handling already patched')
elif old in s:
    open(f, 'w', encoding='utf-8').write(s.replace(old, new))
    print('patched drawer error-handling')
else:
    print('WARN drawer submit handler pattern not found (newer version?), NOT patched - check manually')
PY

# 3) Install visual fix mu-plugin
cp "$VISUAL_FIX" "$WP/wp-content/mu-plugins/lyf-visual-audit-fix.php"
chown www-data:www-data "$WP/wp-content/mu-plugins/lyf-visual-audit-fix.php"
chmod 644 "$WP/wp-content/mu-plugins/lyf-visual-audit-fix.php"
for f in "$WP"/wp-content/mu-plugins/*.php; do php -l "$f" >/dev/null || { php -l "$f"; exit 1; }; done
echo "php -l all mu-plugins OK"
wp --path=$WP cache flush >/dev/null 2>&1 || true
wp --path=$WP transient delete --all >/dev/null 2>&1 || true
bash "$DIR/verify.sh"
trap - ERR
echo "ROLLBACK: wp --path=$WP db import $BK/db-before.sql && cp -a $BK/mu-plugins-before/. $WP/wp-content/mu-plugins/ && rm -f $WP/wp-content/mu-plugins/lyf-visual-audit-fix.php"
