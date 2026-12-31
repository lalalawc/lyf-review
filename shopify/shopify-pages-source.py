import json,subprocess,sys,time,os,hashlib
# GPT四审修复: pages cursor 分页全量查 handle
# GPT审查修复(2026-12-30): 已存在则跳过(防重复建页)、errors/userErrors 检查、失败退出码1
def call(tool,query,variables=None):
    args={"query":query}
    if variables: args["variables"]=variables
    r=subprocess.run(["/opt/hatch/bin/shopify",tool,"--arguments-json",json.dumps(args)],capture_output=True,text=True)
    try: return json.loads(r.stdout)
    except Exception:
        print('FAIL 非JSON输出', r.stdout[:500], r.stderr[:300]); return None
def has_errors(res):
    found=[]
    def walk(o):
        if isinstance(o,dict):
            for k,v in o.items():
                if k in ('errors','userErrors') and v: found.append(v)
                else: walk(v)
        elif isinstance(o,list):
            for v in o: walk(v)
    walk(res or {}); return found
def mut(query,variables):
    return call("graphql_mutation",query,variables)

pccc_body="""<h2>개인통관고유부호(PCCC) 안내</h2>
<p>한국 주소로 배송받는 주문은 결제 시 개인통관고유부호(PCCC) 입력이 필수입니다. P로 시작하는 13자리 번호이며, 입력하지 않으면 결제가 진행되지 않습니다. 주민등록번호 대신 통관에만 사용하는 번호입니다.</p>
<h3>발급 방법 (무료, 약 1분)</h3>
<ol>
<li>한국 관세청 UNI-PASS(<a href="https://unipass.customs.go.kr" target="_blank" rel="noopener">unipass.customs.go.kr</a>) 또는 모바일 관세청 앱에 접속합니다.</li>
<li>본인 인증(휴대폰·공동인증서 등) 후 개인통관고유부호 발급을 신청합니다.</li>
<li>발급된 P로 시작하는 13자리 번호를 주문 시 정확히 입력해 주세요.</li>
</ol>
<h3>꼭 확인해 주세요</h3>
<ul>
<li>주문자 성명·전화번호·수령 우편번호가 PCCC 등록 정보와 일치해야 통관이 원활합니다. 정보가 다르면 통관이 지연될 수 있습니다.</li>
<li>PCCC 유효기간은 발급 시점에 따라 다릅니다. 2026년 이후 신규 발급분은 발급일로부터 1년, 2026년 이전 발급분은 2027년 본인 생일이 최초 만료일입니다. 정보 변경·재발급 시에는 그 시점부터 유효기간이 다시 계산됩니다. 만료일 전후 갱신 기간 내에 갱신하지 않으면 자동 해지될 수 있으니, 주문 전에 본인 PCCC의 만료일을 확인해 주세요.</li>
<li>갱신·정보 변경 후에는 관세청이 이메일로 보내는 일회성 인증번호 입력이 필요할 수 있습니다. 인증 메일을 받으시면 안내에 따라 입력해 주세요.</li>
<li>PCCC는 통관 용도로만 사용되며, 마케팅에 사용하지 않습니다.</li>
</ul>
<p>문의: support@littleyellowflower.com (평일 10:00–18:00 KST, 영업일 이내 답변)</p>"""

tactile_body="""<h2>촉감 비교 가이드</h2>
<p>같은 실리콘 소재라도 밀도와 표면이 달라 손맛이 다릅니다. 무향, 만 14세 이상 성인용 스트레스 해소 용품입니다.</p>
<table>
<thead><tr><th>제품</th><th>촉감</th><th>소리(ASMR)</th><th>크기·무게</th><th>이런 분께</th></tr></thead>
<tbody>
<tr><td>크림 클라우드 스퀴시</td><td>가장 부드러운 저반발. 손바닥 모양대로 자국이 남고 약 3초에 걸쳐 천천히 돌아옵니다.</td><td>낮고 둥근 "사각", 놓을 때 짧은 "보글"</td><td>지름 9cm × 높이 5.5cm, 약 180g</td><td>부드럽게 감싸 쥐는 느낌을 좋아하는 분</td></tr>
<tr><td>미스트 블루 라운드 스퀴시</td><td>밀도를 높여 묵직하게 가라앉는 촉감. 손바닥 전체가 천천히 가라앉는 느낌이 오래 남습니다.</td><td>낮은 진동의 둔탁한 소리</td><td>지름 10cm × 높이 4cm, 약 220g</td><td>묵직한 무게감을 좋아하는 분</td></tr>
<tr><td>허니 버블 사운드 스퀴시</td><td>표면 미세 버블 요철이 손끝을 또각또각 자극합니다.</td><td>가장 선명한 소리. 천천히 "보글보글", 빠르게 "톡톡"</td><td>지름 8.5cm × 높이 6cm, 약 200g</td><td>소리와 요철 자극을 좋아하는 분</td></tr>
<tr><td>소프트 터치 미니 세트 (2개입)</td><td>한 손에 쏙 들어오는 작은 크기, 복원이 조금 더 빠릅니다.</td><td>작고 담백한 소리, 사무실에서도 부담 없음</td><td>개당 지름 6cm × 높이 3.5cm, 합계 약 150g</td><td>책상 위에 두고 가볍게 쥐고 싶은 분</td></tr>
<tr><td>노란꽃 리추얼 세트 (3종)</td><td>크림·미스트·허니 세 가지 밀도를 번갈아 비교할 수 있습니다.</td><td>세 모델 소리 비교 가능</td><td>박스 22 × 16 × 8cm, 약 600g</td><td>선물 구성, 촉감을 골라 쓰고 싶은 분</td></tr>
</tbody>
</table>
<h3>관리 방법</h3>
<ul>
<li>물세척은 하지 마세요. 오염 시 마른 천으로 가볍게 닦아 주세요.</li>
<li>직사광선과 40°C 이상의 열을 피해 보관해 주세요. 가열하지 마세요.</li>
<li>입에 넣지 마세요. 표면이 찢어져 내용물이 보이면 사용을 중단해 주세요.</li>
</ul>
<p>문의: support@littleyellowflower.com</p>"""

mq="""mutation($page: PageCreateInput!){ pageCreate(page:$page){ page{id title handle isPublished body} userErrors{field message} } }"""
def norm_body(b):
    return (b or "").replace("\r\n","\n").strip()
def body_matches(page,body):
    return bool(page) and norm_body(page.get("body"))==norm_body(body)
handles=set(); existing_pages={}; after=None
UPDATE_EXISTING='--update-existing' in sys.argv
CONFIRM_OVERWRITE='--confirm-overwrite-manual' in sys.argv
BACKUP_DIR=os.path.abspath(os.environ.get('SHOPIFY_PAGE_BACKUP_DIR','shopify-page-backups'))
def returned_page(res,handle):
    found=[]
    def walk(o):
        if isinstance(o,dict):
            if o.get('handle')==handle and o.get('id'): found.append(o)
            for v in o.values(): walk(v)
        elif isinstance(o,list):
            for v in o: walk(v)
    walk(res or {}); return found[0] if found else None
while True:
    q="query($after: String){ pages(first:50, after:$after){nodes{id handle title body} pageInfo{hasNextPage endCursor}} }"
    existing=call("graphql_query",q,{"after":after})
    if existing is None or has_errors(existing):
        print('FAIL 查现有页面失败, 未建页'); sys.exit(1)
    conn=None
    def find_conn(o):
        global conn
        if isinstance(o,dict):
            if 'pages' in o and isinstance(o['pages'],dict) and 'nodes' in o['pages']: conn=o['pages']; return
            for v in o.values(): find_conn(v)
        elif isinstance(o,list):
            for v in o: find_conn(v)
    find_conn(existing)
    if conn is None:
        print('FAIL 查现有页面无数据, 未建页'); sys.exit(1)
    handles.update(n['handle'] for n in conn['nodes'])
    existing_pages.update({n['handle']:n for n in conn['nodes']})
    pi=conn.get('pageInfo') or {}
    if not pi.get('hasNextPage'): break
    after=pi.get('endCursor')
    if not after:
        print('FAIL hasNextPage 但无 endCursor'); sys.exit(1)
print('fetched pages=%d'%len(handles))
fail=0
for title,handle,body in [("개인통관고유부호(PCCC) 안내","pccc-guide",pccc_body),("촉감 비교 가이드","tactile-guide",tactile_body)]:
    if handle in handles:
        if not UPDATE_EXISTING:
            print('SKIP exists (use --update-existing to update)',handle); continue
        old=existing_pages.get(handle) or {}
        if old.get('body')==body:
            print('SKIP unchanged',handle); continue
        # Manual-content guard: differing body may contain hand edits.
        # Require explicit confirmation; show diff summary first.
        print('DIFF %s old_len=%d new_len=%d old_sha=%s new_sha=%s'%(handle,
            len(old.get('body') or ''),len(body),
            hashlib.sha256((old.get('body') or '').encode()).hexdigest()[:12],
            hashlib.sha256(body.encode()).hexdigest()[:12]))
        if not CONFIRM_OVERWRITE:
            print('FAIL %s body differs; re-run with --update-existing --confirm-overwrite-manual after checking manual edits'%handle)
            fail+=1; continue
        os.makedirs(BACKUP_DIR,exist_ok=True)
        bak=os.path.join(BACKUP_DIR,'shopify-page-backup-%s-%d.json'%(handle,int(time.time())))
        with open(bak,'w') as f: json.dump(old,f,ensure_ascii=False)
        # Verify backup integrity by re-reading before any overwrite.
        try:
            with open(bak) as f: bak_data=json.load(f)
        except Exception as e:
            print('FAIL backup unreadable, not overwriting',handle,e); fail+=1; continue
        if bak_data.get('id')!=old.get('id') or bak_data.get('handle')!=handle or bak_data.get('body')!=old.get('body'):
            print('FAIL backup content mismatch, not overwriting',handle); fail+=1; continue
        print('BACKUP verified',bak)
        print('RESTORE: pageUpdate id=%s with body/title from %s (JSON fields body/title/isPublished)'%(old.get('id'),bak))
        uq="mutation($id: ID!, $page: PageUpdateInput!){ pageUpdate(id:$id, page:$page){ page{id title handle isPublished body} userErrors{field message} } }"
        res=mut(uq,{"id":old.get('id'),"page":{"title":title,"body":body,"isPublished":True}})
        errs=has_errors(res)
        page=returned_page(res,handle)
        if res is None or errs or not old.get('id') or not page or page.get('id')!=old.get('id') or not body_matches(page,body):
            print('FAIL update (returned page/body not verified)',handle,json.dumps(errs,ensure_ascii=False)[:500]); fail+=1
        else:
            print('OK updated',handle,page.get('id'))
        continue
    res = mut(mq,{"page":{"title":title,"handle":handle,"body":body,"isPublished":True}})
    errs = has_errors(res)
    page=returned_page(res,handle)
    if res is None or errs or not page or not body_matches(page,body):
        print('FAIL (returned page/body not verified)',handle,json.dumps(errs,ensure_ascii=False)[:500]); fail+=1
    else:
        print('OK created',handle,page.get('id'))
print('DONE fail=%d'%fail)
sys.exit(1 if fail else 0)
