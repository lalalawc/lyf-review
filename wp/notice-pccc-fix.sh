#!/bin/bash
# WP通知条 PCCC 重复修复: "PCCC 필수 <a>PCCC 안내</a>" -> "<a>PCCC 입력 필수 · 안내</a>"
set -e
F=/var/www/wp-test/wp-content/mu-plugins/lyf-notice.php
cp "$F" "$F.bak-20261230-pccc"
# 先看原文确认
grep -n "PCCC" "$F"
python3 - "$F" <<'PY'
import sys
p=sys.argv[1]; s=open(p,encoding='utf-8').read()
old='PCCC 필수 <a href="/pccc-guide/" style="color:#ffd94d">PCCC 안내</a>'
new='<a href="/pccc-guide/" style="color:#ffd94d">PCCC 입력 필수 · 안내</a>'
assert old in s, "原文未匹配,未改动"
open(p,'w',encoding='utf-8').write(s.replace(old,new))
print("replaced")
PY
php -l "$F"
grep -n "PCCC" "$F"
