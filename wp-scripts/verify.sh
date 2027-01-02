#!/bin/bash
# Read-only frontend checks for the WP store (called by visual-audit-run.sh).
# Updated 2027-01-02 for the 14 real SKUs: prices KRW 31,900-39,900,
# free-shipping threshold KRW 49,900, single = cheese-ramen-squishy (YF-14-01).
# Old expectations (29,900/32,900/59,900, cream-cloud single, customs-block
# title) are gone; residual old prices/threshold are FAILs.
pass=0; fail=0
chk(){ if eval "$2"; then echo "PASS $1"; pass=$((pass+1)); else echo "FAIL $1"; fail=$((fail+1)); fi; }
fetch(){ # $1 url, $2 body-var, $3 code-var
  local tmp; tmp=$(mktemp)
  local code; code=$(curl -sL --max-time 25 -o "$tmp" -w "%{http_code}" "$1") || code=000
  printf -v "$2" '%s' "$(cat "$tmp")"; printf -v "$3" '%s' "$code"; rm -f "$tmp"
}
fetch https://store.littleyellowflower.com/ HOME_HTML HOME_CODE
fetch https://store.littleyellowflower.com/shop/ SHOP_HTML SHOP_CODE
fetch "https://store.littleyellowflower.com/product/cheese-ramen-squishy/" SINGLE_HTML SINGLE_CODE
chk "home HTTP 200 (got $HOME_CODE)" "[ \"$HOME_CODE\" = 200 ]"
chk "shop HTTP 200 (got $SHOP_CODE)" "[ \"$SHOP_CODE\" = 200 ]"
chk "single HTTP 200 (got $SINGLE_CODE)" "[ \"$SINGLE_CODE\" = 200 ]"
for v in 31,900 33,900 34,900 36,900 39,900; do
  chk "home price $v" "echo \"\$HOME_HTML\" | grep -q '$v'"
  chk "shop price $v" "echo \"\$SHOP_HTML\" | grep -q '$v'"
done
for v in 29,900 32,900 59,900 30,000; do
  chk "home old price/threshold $v absent" "! echo \"\$HOME_HTML\" | grep -q '$v'"
done
chk "home 49,900 present" "echo \"\$HOME_HTML\" | grep -q '49,900'"
chk "home tax copy new (generally exempt)" "echo \"\$HOME_HTML\" | grep -q '150달러 이하 주문은 일반적으로 관부가세 면제'"
chk "home no unconditional-exempt claim" "! echo \"\$HOME_HTML\" | grep -q '무조건 면세'"
chk "DDP absent home" "! echo \"\$HOME_HTML\" | grep -q 'DDP'"
chk "DDP absent single" "! echo \"\$SINGLE_HTML\" | grep -q 'DDP'"
chk "visible Array absent single" "! echo \"\$SINGLE_HTML\" | grep -q '크기: Array'"
chk "N/A cm absent single" "! echo \"\$SINGLE_HTML\" | grep -q 'N/A cm'"
chk "qty plus JS" "echo \"\$HOME_HTML\" | grep -q 'lyf-qty-plus'"
chk "qty 44px touch" "echo \"\$HOME_HTML\" | grep -q 'lyf-qty button{width:44px'"
chk "drawer checkout toggle" "echo \"\$HOME_HTML\" | grep -q 'toggle.hasItems\|toggle(hasItems'"
chk "drawer PayPal USD note script" "echo \"\$HOME_HTML\" | grep -q 'lyf-pp-usd-note'"
chk "drawer error handling" "echo \"\$HOME_HTML\" | grep -q 'r.error'"
echo "PASS=$pass FAIL=$fail"
[ "$fail" -eq 0 ]
