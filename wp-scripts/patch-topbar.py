import pathlib,sys
base=pathlib.Path('/var/www/wp-test/wp-content/mu-plugins')
p=base/'lyf-fix-20261227.php'
if not p.exists(): p=base/'lyf-fix.php'
s=p.read_text()
reps=[
 ("sprintf('주문 후 1–2영업일 이내 출고 · 배송 5–12영업일 · %s원 이상 무료배송 · 만 14세 이상 성인용', lyf_fix_format_amount($thresholds['KRW']))",
  "sprintf('주문 후 1–2영업일 이내 출고 · 배송 5–12영업일 · %s원 이상 무료배송 · 만 14세 이상 성인용 · 미화 150달러 이하 목록통관 시 별도 관세 없음(품목별 상이) · 초과 시 관세·부가세 수령인 부담 가능 · PCCC 필수 안내', lyf_fix_format_amount($thresholds['KRW']))"),
 ("sprintf('ご注文後1–2営業日以内に発送 · 配送5–12営業日 · %s円以上で送料無料 · 14歳以上対象', lyf_fix_format_amount($thresholds['JPY']))",
  "sprintf('ご注文後1–2営業日以内に発送 · 配送5–12営業日 · %s円以上で送料無料 · 14歳以上対象 · 米ドル150ドル以下の簡易通関では別途関税なし（品目により異なる）', lyf_fix_format_amount($thresholds['JPY']))"),
 ("sprintf('Ships in 1–2 business days · Delivery 5–12 business days · Free shipping on orders $%s+ · Ages 14+', lyf_fix_format_amount($thresholds['USD']))",
  "sprintf('Ships in 1–2 business days · Delivery 5–12 business days · Free shipping on orders $%s+ · Ages 14+ · Orders up to US$150: no separate customs duty (varies by item)', lyf_fix_format_amount($thresholds['USD']))"),
]
for a,b in reps:
 if b in s: continue
 if a not in s: print('MISS',a[:60]); sys.exit(1)
 s=s.replace(a,b)
p.write_text(s); print('topbar patched')
