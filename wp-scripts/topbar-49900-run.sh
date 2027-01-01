#!/bin/bash
# Migration script: every 30,000 below is the OLD free-shipping threshold
# being replaced by 49,900 (already deployed); the residual check at the
# end FAILs if 30,000 remains. Never use this to write 30,000 back.
set -euo pipefail
SITE=/var/www/wp-test
export WP_CLI_ALLOW_ROOT=1
URL=$(wp option get siteurl --path=$SITE)
[ "$URL" = "https://store.littleyellowflower.com" ] || { echo "ERROR siteurl $URL"; exit 1; }
BK=/root/backups-topbar-49900-$(date +%Y%m%d-%H%M%S); mkdir -p "$BK"; chmod 700 "$BK"
# GPT 629e78f #20: backup failure = stop BEFORE any write (was: cp || true)
cp -a "$SITE/wp-content/mu-plugins" "$BK/" || { echo "ERROR backup cp failed, aborting before any write" >&2; exit 1; }
[ -d "$BK/mu-plugins" ] && [ -n "$(ls -A "$BK/mu-plugins")" ] || { echo "ERROR backup empty, aborting" >&2; exit 1; }
wp db export "$BK/db.sql" --path=$SITE >/dev/null || { echo "ERROR db export failed, aborting before any write" >&2; exit 1; }
[ -s "$BK/db.sql" ] || { echo "ERROR db backup empty, aborting" >&2; exit 1; }
echo "backup $BK"
# On any later failure restore mu-plugins from backup (DB: import $BK/db.sql manually)
trap 'echo "FAILED, restoring mu-plugins + DB from $BK" >&2; cp -a "$BK/mu-plugins/." "$SITE/wp-content/mu-plugins/" && wp db import "$BK/db.sql" --path=$SITE && echo "ROLLBACK OK" || echo "RESTORE FAILED, manual: $BK" >&2' ERR
python3 - <<'PY'
import glob,re
for f in glob.glob('/var/www/wp-test/wp-content/mu-plugins/*.php'):
    s=open(f,encoding='utf-8',errors='ignore').read(); o=s
    s=s.replace("'KRW' => 30000","'KRW' => 49900").replace('"KRW" => 30000','"KRW" => 49900')
    s=s.replace('30,000원','49,900원').replace('₩30,000','₩49,900').replace('30,000 이상','49,900 이상').replace('30,000 or more','49,900 or more')
    if s!=o: open(f,'w',encoding='utf-8').write(s); print('patched',f)
PY
# DB content residual
wp search-replace '30,000원 이상 무료배송' '49,900원 이상 무료배송' --path=$SITE --all-tables-with-prefix --precise
wp search-replace '₩30,000 이상 무료배송' '₩49,900 이상 무료배송' --path=$SITE --all-tables-with-prefix --precise
for f in $SITE/wp-content/mu-plugins/*.php; do php -l "$f" >/dev/null || exit 1; done; echo "php -l OK"
chown -R www-data:www-data $SITE/wp-content/mu-plugins; chmod 644 $SITE/wp-content/mu-plugins/*.php
wp cache flush --path=$SITE >/dev/null 2>&1 || true
echo "--- grep residual ---"; grep -RIn "30,000" $SITE/wp-content/mu-plugins/*.php || echo "mu-plugins 30,000 = 0"
HTML=$(curl -s https://store.littleyellowflower.com/)
echo "curl 30,000 count: $(printf %s "$HTML" | grep -o '30,000' | wc -l)"
echo "curl 49,900 count: $(printf %s "$HTML" | grep -o '49,900' | wc -l)"
[ "$(printf %s "$HTML" | grep -o '30,000' | wc -l)" = "0" ] && echo "VERIFY PASS curl 30,000=0" || { echo "VERIFY FAIL"; false; }
trap - ERR
echo "rollback: cp -a $BK/mu-plugins/. $SITE/wp-content/mu-plugins/"
