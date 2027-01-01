#!/bin/bash
set -e
WP=/var/www/wp-test
DIR="$(cd "$(dirname "$0")" && pwd)"
# Migration script: 30,000 below is the OLD threshold being replaced by
# 49,900 (already deployed); re-running must never write 30,000 back.
# Repo layout: mu-plugin source in ../wp-mu-plugins; package layout: sibling.
PAYPAL_USD="$DIR/lyf-paypal-usd.php"
[ -f "$PAYPAL_USD" ] || PAYPAL_USD="$DIR/../wp-mu-plugins/lyf-paypal-usd.php"
[ -f "$PAYPAL_USD" ] || { echo "MISSING package file: lyf-paypal-usd.php"; exit 1; }
[ "$(wp --path=$WP option get siteurl)" = "https://store.littleyellowflower.com" ] || { echo "siteurl mismatch"; exit 1; }
BK=/root/backups-price-fix3-$(date +%Y%m%d-%H%M%S); mkdir -p $BK
wp --path=$WP db export $BK/db-before.sql
cp -a $WP/wp-content/mu-plugins $BK/mu-plugins-before
echo "BACKUP $BK"
[ -s "$BK/db-before.sql" ] && [ -d "$BK/mu-plugins-before" ] || { echo "ERROR backup incomplete, aborting"; exit 1; }
# GPT 8e483a2 #9: any failure auto-restores mu-plugins + DB, verified.
trap 'echo "FAILED, auto-rolling back mu-plugins + DB from $BK" >&2; cp -a "$BK/mu-plugins-before/." $WP/wp-content/mu-plugins/ && wp --path=$WP db import $BK/db-before.sql && echo "ROLLBACK OK" || echo "ROLLBACK FAILED, manual: $BK" >&2' ERR
php -l "$PAYPAL_USD"
# 1) Patch source of truth: lyf-fix fixed-price table (ko IDs 10-14) in every mu-plugin containing it
python3 - <<'PY'
import glob,re,sys
new={10:'29900',11:'31900',12:'32900',13:'34900',14:'59900'}
patched=[]
for f in glob.glob('/var/www/wp-test/wp-content/mu-plugins/*.php'):
    s=open(f,encoding='utf-8',errors='ignore').read()
    if 'lyf_fixed_price_config' not in s: continue
    orig=s
    # only inside the 'ko' => array(... prices=>array(...)) segment
    def repl(m):
        seg=m.group(0)
        for i,p in new.items():
            seg=re.sub(r"(%d\s*=>\s*')[0-9.]+(')"%i, r"\g<1>%s\g<2>"%p, seg)
        return seg
    s=re.sub(r"'ko'\s*=>\s*array\('currency'=>'KRW'.*?\)\)", repl, s, count=1, flags=re.S)
    s=s.replace('₩30,000','₩49,900').replace('30,000원','49,900원')
    if s!=orig:
        open(f,'w',encoding='utf-8').write(s); patched.append(f)
    print('CHECK',f, [ (i, bool(re.search(r"%d\s*=>\s*'%s'"%(i,p),s))) for i,p in new.items()])
print('PATCHED',patched)
if not patched: print('WARN no file changed (already new?)')
PY
grep -RIn "10=>'29900'\|10 => '29900'" $WP/wp-content/mu-plugins/*.php || { echo "FAIL ko fixed table not patched"; grep -RIn "'ko'.*prices" $WP/wp-content/mu-plugins/*.php; exit 1; }
for f in $WP/wp-content/mu-plugins/*.php; do php -l "$f" >/dev/null || { php -l "$f"; exit 1; }; done; echo "php -l all mu-plugins OK"
# 2) DB meta direct (bypass getter filters)
wp --path=$WP eval '
$map=[10=>"29900",11=>"31900",12=>"32900",13=>"34900",14=>"59900"];
foreach($map as $id=>$p){ update_post_meta($id,"_regular_price",$p); update_post_meta($id,"_price",$p); delete_post_meta($id,"_sale_price"); delete_transient("wc_product_".$id); wc_delete_product_transients($id); echo "META $id -> $p ".get_the_title($id)."\n"; }
'
cp "$PAYPAL_USD" $WP/wp-content/mu-plugins/lyf-paypal-usd.php
chown www-data:www-data $WP/wp-content/mu-plugins/*.php; chmod 644 $WP/wp-content/mu-plugins/*.php
wp --path=$WP cache flush || true
wp --path=$WP transient delete --all || true
echo "== VERIFY DB meta + filtered price =="
wp --path=$WP eval '
$map=[10=>"29900",11=>"31900",12=>"32900",13=>"34900",14=>"59900"]; $fail=0;
foreach($map as $id=>$exp){ $meta=get_post_meta($id,"_price",true); $p=wc_get_product($id); $gp=$p?$p->get_price():""; $ok=($meta===$exp && (string)$gp===$exp); if(!$ok)$fail++; echo ($ok?"PASS":"FAIL")." id=$id meta=$meta get_price=$gp expect=$exp ".get_the_title($id)."\n"; }
if($fail) exit(1);
'
echo "== VERIFY PayPal breakdown incl tax =="
wp --path=$WP eval '
$body=["purchase_units"=>[["amount"=>["currency_code"=>"KRW","value"=>"64400","breakdown"=>["item_total"=>["currency_code"=>"KRW","value"=>"54900"],"shipping"=>["currency_code"=>"KRW","value"=>"5000"],"tax_total"=>["currency_code"=>"KRW","value"=>"4500"],"discount"=>["currency_code"=>"KRW","value"=>"0"]]],"items"=>[["unit_amount"=>["currency_code"=>"KRW","value"=>"54900"]]]]]];
$out=apply_filters("woocommerce_paypal_payments_create_order_request_body_data",$body);
$j=json_encode($out); echo $j."\n"; $fail=0;
if(strpos($j,"KRW")!==false){echo "FAIL KRW remains\n";$fail++;}
$a=$out["purchase_units"][0]["amount"]; $b=$a["breakdown"];
$sum=(float)$b["item_total"]["value"]+(float)($b["shipping"]["value"]??0)+(float)($b["tax_total"]["value"]??0)-(float)($b["discount"]["value"]??0);
echo "amount={$a["value"]} item={$b["item_total"]["value"]} ship={$b["shipping"]["value"]} tax={$b["tax_total"]["value"]} sum=".number_format($sum,2)."\n";
echo (abs((float)$a["value"]-$sum)<0.005?"PASS":"FAIL")." breakdown item+shipping+tax-discount = total\n";
if(abs((float)$a["value"]-$sum)>=0.005)$fail++;
if($fail)exit(1);
'
echo "== VERIFY frontend curl =="
HTML=$(curl -s https://store.littleyellowflower.com/)
for v in 29,900 31,900 32,900 34,900 59,900; do echo "$HTML" | grep -q "$v" && echo "PASS frontend $v" || { echo "FAIL frontend missing $v"; exit 1; }; done
for v in 12,900 13,900 14,900 16,900; do echo "$HTML" | grep -q "$v" && { echo "FAIL frontend old $v remains"; exit 1; } || echo "PASS frontend old $v gone"; done
echo "$HTML" | grep -oE '29,900|31,900|32,900|34,900|59,900|49,900' | sort | uniq -c
echo "ROLLBACK: wp --path=$WP db import $BK/db-before.sql && cp -a $BK/mu-plugins-before/. $WP/wp-content/mu-plugins/"
trap - ERR
echo "deployed price-fix3"
