import json, subprocess, sys

BLOCK = """<div id="ddp-pccc-highlight" style="background:#FFF7E8;border:1px solid #F0D9A8;border-radius:12px;padding:16px 18px;margin:0 0 20px;">
<p style="font-size:15px;line-height:1.7;color:#2e2a24;margin:0 0 8px;"><strong>✓ DDP 배송 — 관세·부가세 포함</strong><br>표시 가격 기준으로 배송되며, 미화 150달러 이하 주문은 별도 관세 없이 받으실 수 있습니다. 150달러를 초과하는 주문은 전체 금액(CIF 기준)에 관세·부가세가 부과될 수 있으니 결제 전 주문 금액을 확인해 주세요.</p>
<p style="font-size:14px;line-height:1.8;color:#5c5147;margin:0 0 8px;"><strong>개인통관고유부호(PCCC) 입력 필수</strong> — 한국 주소 주문은 결제 시 P로 시작하는 13자리 PCCC가 필요합니다. 없으시면 <a href="/pages/pccc-guide"><strong>무료 발급 안내(약 1분)</strong></a>를 먼저 확인해 주세요. 성명·전화번호·수령 우편번호가 PCCC 등록 정보와 일치해야 통관이 지연되지 않습니다.</p>
<p style="font-size:13.5px;line-height:1.7;color:#5c5147;margin:0;">출고 1–2영업일 + 배송 5–12영업일 · ₩30,000 이상 무료배송</p>
</div>
"""

def run(tool, args):
    r = subprocess.run(["/opt/hatch/bin/shopify", tool, "--arguments-json", json.dumps(args)],
                       capture_output=True, text=True)
    try:
        d = json.loads(r.stdout)
    except Exception:
        print("RAW", r.stdout[:2000], r.stderr[:500]); raise
    return d

d = run('graphql_query', {"query": "{ pages(first:50){nodes{id title handle body}} products(first:20){nodes{id title handle descriptionHtml}} }", "first": 50})
def find(o):
    if isinstance(o, dict):
        if 'pages' in o: return o
        for v in o.values():
            r = find(v)
            if r: return r
data = find(d)

only_first = len(sys.argv) > 1 and sys.argv[1] == 'first'

# products
for p in data['products']['nodes']:
    body = p['descriptionHtml'] or ''
    if 'ddp-pccc-highlight' in body:
        print('SKIP product', p['handle']); continue
    mut = "mutation($product: ProductUpdateInput!) { productUpdate(product:$product){ product{id handle} userErrors{field message} } }"
    # identifier via product.id in ProductUpdateInput
    res = run('graphql_mutation', {"query": mut, "variables": {"product": {"id": p['id'], "descriptionHtml": BLOCK + body}}})
    print('PRODUCT', p['handle'], json.dumps(res.get('structuredContent', res))[:600])
    if only_first:
        sys.exit(0)

# pages
for handle in ('pccc-guide', 'shipping-return', 'faq'):
    p = next(x for x in data['pages']['nodes'] if x['handle'] == handle)
    body = p['body'] or ''
    if 'ddp-pccc-highlight' in body:
        print('SKIP page', handle); continue
    mut = "mutation($id: ID!, $page: PageUpdateInput!) { pageUpdate(id:$id, page:$page){ page{id handle} userErrors{field message} } }"
    res = run('graphql_mutation', {"query": mut, "variables": {"id": p['id'], "page": {"body": BLOCK + body}}})
    print('PAGE', handle, json.dumps(res.get('structuredContent', res))[:600])
print('DONE')
