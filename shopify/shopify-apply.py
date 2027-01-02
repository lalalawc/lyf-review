# REMEDIATED 2027-01-01: free-shipping threshold corrected to 49,900; do not reintroduce old threshold.
import json, subprocess, sys, time
# GPT审查修复(2026-12-30): errors/userErrors 检查、逐条结果、改前备份、失败退出码1、--dry-run
# GPT四审修复: products/pages cursor 分页全量拉取; only_first 参数位置无关
# GPT二审修复: 只更新下面 5 款白名单商品, 白名单外一律跳过; 任一白名单商品查不到则中止不改
# GPT 629e78f #18/#19: --first 失败必须非零退出; 每条写入后逐条回读核对
#   (回读 body 与预期逐字一致才算 ok); 任一条失败自动回滚本轮已成功项
#   (用改前备份原文逐条写回+回读验证), 回滚失败逐条报出, 退出码1。

BLOCK = """<div id="ddp-pccc-highlight" style="background:#FFF7E8;border:1px solid #F0D9A8;border-radius:12px;padding:16px 18px;margin:0 0 20px;">
<p style="font-size:15px;line-height:1.7;color:#2e2a24;margin:0 0 8px;"><strong>배송·통관 안내</strong><br>표시 가격 기준으로 배송되며, 미화 150달러 이하 주문은 별도 관세 없이 받으실 수 있습니다. 150달러를 초과하는 주문은 전체 금액(CIF 기준)에 관세·부가세가 부과될 수 있으며, 이 초과분은 결제 가격에 포함되지 않아 수령인이 부담하실 수 있습니다. 결제 전 주문 금액을 확인해 주세요.</p>
<p style="font-size:14px;line-height:1.8;color:#5c5147;margin:0 0 8px;"><strong>개인통관고유부호(PCCC) 입력 필수</strong> — 한국 주소 주문은 결제 시 P로 시작하는 13자리 PCCC가 필요합니다. 없으시면 <a href="/pages/pccc-guide"><strong>무료 발급 안내(약 1분)</strong></a>를 먼저 확인해 주세요. 성명·전화번호·수령 우편번호가 PCCC 등록 정보와 일치해야 통관이 지연되지 않습니다.</p>
<p style="font-size:13.5px;line-height:1.7;color:#5c5147;margin:0;">출고 1–2영업일 + 배송 5–10영업일 · ₩49,900 이상 무료배송</p>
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
PAGE_HANDLES = ('pccc-guide', 'shipping-return', 'faq')
results = {'ok': [], 'skip': [], 'fail': [], 'rolled_back': [], 'rollback_fail': []}
dry = '--dry-run' in sys.argv
only_first = '--first' in sys.argv or 'first' in sys.argv[1:]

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

# applied: 本轮已写入(或可能已写入)项, 失败时按逆序回滚到备份原文
applied = []  # dicts: kind('product'/'page'), id, handle, original

def write_body(kind, node_id, body):
    if kind == 'product':
        mut = "mutation($product: ProductUpdateInput!) { productUpdate(product:$product){ product{id handle} userErrors{field message} } }"
        res = run('graphql_mutation', {"query": mut, "variables": {"product": {"id": node_id, "descriptionHtml": body}}})
    else:
        mut = "mutation($id: ID!, $page: PageUpdateInput!) { pageUpdate(id:$id, page:$page){ page{id handle} userErrors{field message} } }"
        res = run('graphql_mutation', {"query": mut, "variables": {"id": node_id, "page": {"body": body}}})
    return check_errors(res, '%s %s write' % (kind, node_id))

def read_body(kind, node_id):
    """回读单条 body; 查不到/出错返回 None。"""
    if kind == 'product':
        q = "query($id: ID!){ product(id:$id){ id handle descriptionHtml } }"
        field = 'descriptionHtml'
    else:
        q = "query($id: ID!){ page(id:$id){ id handle body } }"
        field = 'body'
    try:
        d = run('graphql_query', {"query": q, "variables": {"id": node_id}})
    except Exception:
        return None
    if not check_errors(d, '%s %s readback' % (kind, node_id)):
        return None
    found = []
    def walk(o):
        if isinstance(o, dict):
            if o.get('id') == node_id and field in o: found.append(o[field])
            for v in o.values(): walk(v)
        elif isinstance(o, list):
            for v in o: walk(v)
    walk(d)
    return found[0] if found else None

def rollback():
    """部分失败自动回滚已成功项(逆序, 写回备份原文+回读验证)。"""
    for item in reversed(applied):
        label = '%s %s' % (item['kind'], item['handle'])
        try:
            # If the failed write never landed, current body already is
            # the original: that is a successful rollback, do not rewrite.
            if read_body(item['kind'], item['id']) == item['original']:
                ok = True
            else:
                ok = write_body(item['kind'], item['id'], item['original'])
                back = read_body(item['kind'], item['id']) if ok else None
                ok = ok and back == item['original']
        except Exception as e:
            ok = False
            print('ROLLBACK EXC', label, repr(e)[:300])
        print('ROLLBACK', label, 'ok' if ok else 'FAIL (人工按备份文件恢复)')
        results['rolled_back' if ok else 'rollback_fail'].append(item['handle'])

def apply_one(kind, node, original):
    """写入 BLOCK+原文并回读核对; 成功 True, 失败 False(已登记待回滚)。"""
    expected = BLOCK + original
    # 先登记再写: 写请求超时/异常时服务端可能已落库, 回滚必须覆盖它
    applied.append({'kind': kind, 'id': node['id'], 'handle': node['handle'],
                    'original': original})
    try:
        if not write_body(kind, node['id'], expected):
            return False
    except Exception as e:
        print('FAIL %s %s write exc %r' % (kind, node['handle'], e)[:400])
        return False
    back = read_body(kind, node['id'])
    if back != expected:
        print('FAIL %s %s 回读不一致 (len expected=%d got=%s)' % (
            kind, node['handle'], len(expected),
            'None' if back is None else len(back)))
        return False
    return True

def finish(code):
    print('DONE', json.dumps(results, ensure_ascii=False))
    sys.exit(code)

data = {'pages': {'nodes': fetch_all('pages', 'id title handle body')},
        'products': {'nodes': fetch_all('products', 'id title handle descriptionHtml')}}
print('fetched pages=%d products=%d' % (len(data['pages']['nodes']), len(data['products']['nodes'])))
# 改前备份全部原文, 部分失败可按此恢复; 备份写失败即停, 不带病改
backup_path = 'shopify-backup-%d.json' % int(time.time())
try:
    with open(backup_path, 'w') as f:
        json.dump(data, f, ensure_ascii=False)
except Exception as e:
    print('FAIL 备份写入失败, 未改动:', repr(e)); sys.exit(1)
print('backup written', backup_path)

# products: 白名单过滤 + 执行前清单核对
found = {p['handle'] for p in data['products']['nodes']}
missing = [h for h in ALLOWED_PRODUCT_HANDLES if h not in found]
print('TARGET products:', ', '.join(ALLOWED_PRODUCT_HANDLES))
if missing:
    print('FAIL 白名单商品未查到, 中止未改动:', missing); sys.exit(1)

attempted = 0
for p in data['products']['nodes']:
    if p['handle'] not in ALLOWED_PRODUCT_HANDLES:
        print('SKIP not-in-whitelist', p['handle']); continue
    body = p['descriptionHtml'] or ''
    if 'ddp-pccc-highlight' in body or 'DDP 배송' in body:
        print('SKIP product', p['handle']); results['skip'].append(p['handle']); continue
    if dry:
        print('DRY product', p['handle']); results['ok'].append(p['handle'])
        attempted += 1
        if only_first: finish(0)
        continue
    attempted += 1
    ok = apply_one('product', p, body)
    print('PRODUCT', p['handle'], 'ok' if ok else 'FAIL')
    results['ok' if ok else 'fail'].append(p['handle'])
    if not ok:
        rollback()
        finish(1)  # #18: --first 失败同样非零, 不再 sys.exit(0)
    if only_first:
        finish(0)

# pages
for handle in PAGE_HANDLES:
    p = next((x for x in data['pages']['nodes'] if x['handle'] == handle), None)
    if p is None:
        print('FAIL page not found', handle); results['fail'].append(handle)
        rollback(); finish(1)
    body = p['body'] or ''
    if 'ddp-pccc-highlight' in body or 'DDP 배송' in body:
        print('SKIP page', handle); results['skip'].append(handle); continue
    if dry: print('DRY page', handle); results['ok'].append(handle); continue
    ok = apply_one('page', p, body)
    print('PAGE', handle, 'ok' if ok else 'FAIL')
    results['ok' if ok else 'fail'].append(handle)
    if not ok:
        rollback(); finish(1)

finish(1 if results['fail'] or results['rollback_fail'] else 0)
