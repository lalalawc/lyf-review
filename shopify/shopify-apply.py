import json, subprocess, sys, time
# GPT审查修复(2026-12-30): errors/userErrors 检查、逐条结果、改前备份、失败退出码1、--dry-run
# GPT四审修复: products/pages cursor 分页全量拉取; only_first 参数位置无关
# GPT二审修复: 只更新下面 5 款白名单商品, 白名单外一律跳过; 任一白名单商品查不到则中止不改

BLOCK = """<div id="ddp-pccc-highlight" style="background:#FFF7E8;border:1px solid #F0D9A8;border-radius:12px;padding:16px 18px;margin:0 0 20px;">
<p style="font-size:15px;line-height:1.7;color:#2e2a24;margin:0 0 8px;"><strong>배송·통관 안내</strong><br>표시 가격 기준으로 배송되며, 일반 자가사용 물품 기준 미화 150달러 이하 주문은 목록통관으로 별도 관세 없이 받으실 수 있습니다(품목·발송국에 따라 적용이 다를 수 있습니다). 150달러를 초과하는 주문은 전체 금액(CIF 기준)에 관세·부가세가 부과될 수 있으며, 이 초과분은 결제 가격에 포함되지 않아 수령인이 부담하실 수 있습니다. 결제 전 주문 금액을 확인해 주세요.</p>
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

def check_errors(res, label):
    txt = json.dumps(res, ensure_ascii=False)
    errs = []
    def walk(o):
        if isinstance(o, dict):
            for k, v in o.items():
                if k in ('errors','userErrors') and v: errs.append((k, v))
                else: walk(v)
        elif isinstance(o, list):
            for v in o: walk(v)
    walk(res)
    if errs:
        print('FAIL', label, json.dumps(errs, ensure_ascii=False)[:800]); return False
    return True

ALLOWED_PRODUCT_HANDLES = (
    'cream-cloud-squishy',
    'mist-blue-round-squishy',
    'honey-bubble-sound-squishy',
    'soft-touch-mini-set',
    'yellow-flower-ritual-set',
)
results = {'ok': [], 'skip': [], 'fail': []}
dry = '--dry-run' in sys.argv

def find_conn(o, name):
    if isinstance(o, dict):
        if name in o and isinstance(o[name], dict) and 'nodes' in o[name]: return o[name]
        for v in o.values():
            r = find_conn(v, name)
            if r: return r
def fetch_all(name, fields):
    nodes, after = [], None
    while True:
        q = "query($after: String){ %s(first:50, after:$after){nodes{%s} pageInfo{hasNextPage endCursor}} }" % (name, fields)
        d = run('graphql_query', {"query": q, "variables": {"after": after}})
        if not check_errors(d, name+'-query'):
            print('FAIL %s 分页查询失败, 未改动任何内容' % name); sys.exit(1)
        conn = find_conn(d, name)
        if conn is None:
            print('FAIL %s 查询无数据, 未改动' % name); sys.exit(1)
        nodes += conn['nodes']
        pi = conn.get('pageInfo') or {}
        if not pi.get('hasNextPage'): return nodes
        after = pi.get('endCursor')
        if not after:
            print('FAIL %s hasNextPage 但无 endCursor' % name); sys.exit(1)
data = {'pages': {'nodes': fetch_all('pages', 'id title handle body')},
        'products': {'nodes': fetch_all('products', 'id title handle descriptionHtml')}}
print('fetched pages=%d products=%d' % (len(data['pages']['nodes']), len(data['products']['nodes'])))
# 改前备份全部原文, 部分失败可按此恢复
bak='shopify-backup-%d.json' % int(time.time())
with open(bak, 'w') as f:
    json.dump(data, f, ensure_ascii=False)
try:
    with open(bak) as f: bak_data=json.load(f)
    for kind, body_key in (('pages','body'), ('products','descriptionHtml')):
        orig = {n['id']: n for n in data[kind]['nodes']}
        backed = {n['id']: n for n in bak_data[kind]['nodes']}
        assert set(orig) == set(backed), kind+' id set mismatch'
        for nid, n in orig.items():
            b = backed[nid]
            assert b.get('handle') == n.get('handle'), kind+' handle mismatch '+str(nid)
            assert (b.get(body_key) or '') == (n.get(body_key) or ''), kind+' body mismatch '+str(n.get('handle'))
except Exception as e:
    print('FAIL backup verify, 未改动任何内容', e); sys.exit(1)
print('backup verified', bak)
def returned_node(res, handle):
    found=[]
    def walk(o):
        if isinstance(o, dict):
            if o.get('handle')==handle and o.get('id'): found.append(o)
            for v in o.values(): walk(v)
        elif isinstance(o, list):
            for v in o: walk(v)
    walk(res or {}); return found[0] if found else None
def norm(b): return (b or '').replace('\r\n','\n').strip()

only_first = 'first' in sys.argv[1:]

# products: 白名单过滤 + 执行前清单核对
found = {p['handle'] for p in data['products']['nodes']}
missing = [h for h in ALLOWED_PRODUCT_HANDLES if h not in found]
print('TARGET products:', ', '.join(ALLOWED_PRODUCT_HANDLES))
if missing:
    print('FAIL 白名单商品未查到, 中止未改动:', missing); sys.exit(1)
for p in data['products']['nodes']:
    if p['handle'] not in ALLOWED_PRODUCT_HANDLES:
        print('SKIP not-in-whitelist', p['handle']); continue
    body = p['descriptionHtml'] or ''
    if 'ddp-pccc-highlight' in body or 'DDP 배송' in body:
        print('SKIP product', p['handle']); results['skip'].append(p['handle']); continue
    if dry: print('DRY product', p['handle']); results['ok'].append(p['handle']); continue
    mut = "mutation($product: ProductUpdateInput!) { productUpdate(product:$product){ product{id handle descriptionHtml} userErrors{field message} } }"
    # identifier via product.id in ProductUpdateInput
    res = run('graphql_mutation', {"query": mut, "variables": {"product": {"id": p['id'], "descriptionHtml": BLOCK + body}}})
    node = returned_node(res, p['handle'])
    ok = check_errors(res, 'product '+p['handle']) and bool(node) and node.get('id')==p['id'] and norm(node.get('descriptionHtml'))==norm(BLOCK + body)
    print('PRODUCT', p['handle'], 'ok' if ok else 'FAIL')
    results['ok' if ok else 'fail'].append(p['handle'])
    if only_first:
        sys.exit(0 if ok else 1)

# pages
for handle in ('pccc-guide', 'shipping-return', 'faq'):
    p = next((x for x in data['pages']['nodes'] if x['handle'] == handle), None)
    if p is None:
        print('FAIL page not found', handle); results['fail'].append(handle); continue
    body = p['body'] or ''
    if 'ddp-pccc-highlight' in body or 'DDP 배송' in body:
        print('SKIP page', handle); results['skip'].append(handle); continue
    if dry: print('DRY page', handle); results['ok'].append(handle); continue
    mut = "mutation($id: ID!, $page: PageUpdateInput!) { pageUpdate(id:$id, page:$page){ page{id handle body} userErrors{field message} } }"
    res = run('graphql_mutation', {"query": mut, "variables": {"id": p['id'], "page": {"body": BLOCK + body}}})
    node = returned_node(res, handle)
    ok = check_errors(res, 'page '+handle) and bool(node) and node.get('id')==p['id'] and norm(node.get('body'))==norm(BLOCK + body)
    print('PAGE', handle, 'ok' if ok else 'FAIL')
    results['ok' if ok else 'fail'].append(handle)
print('DONE', json.dumps(results, ensure_ascii=False))
sys.exit(1 if results['fail'] else 0)
