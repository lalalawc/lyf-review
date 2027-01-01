#!/bin/bash
# Read-only frontend checks for the WP store (called by visual-audit-run.sh).
# Free-shipping threshold is KRW 49,900 (deployed 2026-12-31): any residual
# 30,000 on the homepage is a FAIL, not a warning.
pass=0; fail=0
chk(){ if eval "$2"; then echo "PASS $1"; pass=$((pass+1)); else echo "FAIL $1"; fail=$((fail+1)); fi; }
# fetch via temp files: $(fetch) runs in a subshell and would lose the
# status code variable (caught in local run 2027-01-01).
fetch(){ # $1 url, $2 body-var, $3 code-var
  local tmp; tmp=$(mktemp)
  local code; code=$(curl -sL --max-time 25 -o "$tmp" -w "%{http_code}" "$1") || code=000
  printf -v "$2" '%s' "$(cat "$tmp")"; printf -v "$3" '%s' "$code"; rm -f "$tmp"
}
fetch https://store.littleyellowflower.com/ HOME_HTML HOME_CODE
fetch https://store.littleyellowflower.com/shop/ SHOP_HTML SHOP_CODE
fetch "https://store.littleyellowflower.com/product/%ed%81%ac%eb%a6%bc-%ed%81%b4%eb%9d%bc%ec%9a%b0%eb%93%9c-%ec%8a%a4%ed%80%b4%ec%8b%9c/" SINGLE_HTML SINGLE_CODE
chk "home HTTP 200 (got $HOME_CODE)" "[ \"$HOME_CODE\" = 200 ]"
chk "shop HTTP 200 (got $SHOP_CODE)" "[ \"$SHOP_CODE\" = 200 ]"
chk "single HTTP 200 (got $SINGLE_CODE)" "[ \"$SINGLE_CODE\" = 200 ]"
for v in 29,900 31,900 32,900 34,900 59,900; do
  chk "home price $v" "echo \"\$HOME_HTML\" | grep -q '$v'"
  chk "shop price $v" "echo \"\$SHOP_HTML\" | grep -q '$v'"
done
chk "home 49,900 present" "echo \"\$HOME_HTML\" | grep -q '49,900'"
chk "home 30,000 absent (old threshold)" "! echo \"\$HOME_HTML\" | grep -q '30,000'"
chk "DDP absent home" "! echo \"\$HOME_HTML\" | grep -q 'DDP'"
chk "DDP absent single" "! echo \"\$SINGLE_HTML\" | grep -q 'DDP'"
chk "visible Array absent single" "! echo \"\$SINGLE_HTML\" | grep -q '크기: Array'"
chk "N/A cm absent single" "! echo \"\$SINGLE_HTML\" | grep -q 'N/A cm'"
CUST=$(echo "$SINGLE_HTML" | grep -o '한국 배송 관세 안내' | wc -l)
chk "customs block x1 single (now $CUST)" "[ \"$CUST\" = \"1\" ]"
chk "qty plus JS" "echo \"\$HOME_HTML\" | grep -q 'lyf-qty-plus'"
chk "qty 44px touch" "echo \"\$HOME_HTML\" | grep -q 'lyf-qty button{width:44px'"
chk "drawer checkout toggle" "echo \"\$HOME_HTML\" | grep -q 'toggle.hasItems'"
chk "drawer PayPal USD note script" "echo \"\$HOME_HTML\" | grep -q 'lyf-pp-usd-note'"
chk "drawer error handling" "echo \"\$HOME_HTML\" | grep -q 'r.error'"
echo "PASS=$pass FAIL=$fail"
[ "$fail" -eq 0 ]
