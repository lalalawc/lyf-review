import json,subprocess,sys,time,os,hashlib
# GPT四审修复: pages cursor 分页全量查 handle
# GPT审查修复(2026-12-30): 已存在则跳过(防重复建页)、errors/userErrors 检查、失败退出码1
# GPT 629e78f #16: 更新保留原 isPublished, 草稿不擅自发布; 显式 --publish-draft 才发布。
# GPT 629e78f #23: PCCC 续期文案三处统一中性口径(生日±30天续期、逾期可能注销)。
# GPT P2-14: subprocess timeout (SHOPIFY_CLI_TIMEOUT, default 60s) +
# nonzero-exit handling; plan ALL pages before any mutation (a blocked
# page aborts with zero writes); one batch backup journal (old
# title/body/isPublished per update, absence per create) written +
# read-back hash-verified BEFORE the first mutation; every create/
# update body read-back verified via a follow-up page query (exact
# title/body/handle/isPublished); any failure rolls back ALL actions
# already done this run in reverse (created pages pageDelete'd,
# updated pages restored), rollback itself read-back verified, exit 1.
# Backup journal: delete within 30 days / after visitor verify.
TIMEOUT=float(os.environ.get('SHOPIFY_CLI_TIMEOUT','60'))
def call(tool,query,variables=None):
    args={"query":query}
    if variables: args["variables"]=variables
    try:
        r=subprocess.run(["/opt/hatch/bin/shopify",tool,"--arguments-json",json.dumps(args)],
                         capture_output=True,text=True,timeout=TIMEOUT)
    except subprocess.TimeoutExpired:
        print('FAIL shopify CLI timeout after %ss tool=%s'%(TIMEOUT,tool)); return None
    except OSError as e:
        print('FAIL shopify CLI cannot run tool=%s err=%s'%(tool,e)); return None
    if r.returncode!=0:
        print('FAIL shopify CLI exit=%d tool=%s stderr=%s'%(r.returncode,tool,(r.stderr or '')[:300]))
        return None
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
def returned_page(res,handle):
    found=[]
    def walk(o):
        if isinstance(o,dict):
            if o.get('handle')==handle and o.get('id'): found.append(o)
            for v in o.values(): walk(v)
        elif isinstance(o,list):
            for v in o: walk(v)
    walk(res or {}); return found[0] if found else None
def fetch_page(page_id):
    """Read-back query for one page; None on error, {} if absent."""
    q="query($id: ID!){ page(id:$id){id title handle body isPublished} }"
    res=call("graphql_query",q,{"id":page_id})
    if res is None or has_errors(res): return None
    found=[]
    def walk(o):
        if isinstance(o,dict):
            if o.get('id')==page_id and 'handle' in o: found.append(o)
            for v in o.values(): walk(v)
        elif isinstance(o,list):
            for v in o: walk(v)
    walk(res)
    if found: return found[0]
    # Explicit null page = absent (deleted); anything else is unknown.
    def has_null_page(o):
        if isinstance(o,dict):
            if 'page' in o and o['page'] is None: return True
            return any(has_null_page(v) for v in o.values())
        if isinstance(o,list): return any(has_null_page(v) for v in o)
        return False
    return {} if has_null_page(res) else None
def body_matches(page,title,handle,body,want_published):
    if not page: return False
    return (page.get('title')==title and page.get('handle')==handle
            and (page.get('body') or '').strip()==body.strip()
            and page.get('isPublished')==want_published)
def sha(s): return hashlib.sha256((s or '').encode()).hexdigest()[:12]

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
<li>개인통관고유부호(PCCC)가 없는 외국인 수령인은 여권번호를 입력해 주세요. 결제 단계에서는 입력값의 형식만 확인하며, 실제 통관 시에는 세관이 본인 정보와 대조해 확인하므로 정보가 다르면 통관이 지연될 수 있습니다.</li>
<li>PCCC는 매년 본인 생일 전후 30일 이내에 갱신해 주세요. 갱신 기간이 지나면 PCCC가 해지될 수 있으니, 주문 전에 유효한지 확인해 주세요.</li>
<li>갱신·정보 변경 후에는 관세청이 이메일로 보내는 일회성 인증번호 입력이 필요할 수 있습니다. 인증 메일을 받으시면 안내에 따라 입력해 주세요.</li>
<li>PCCC는 통관 용도로만 사용되며, 마케팅에 사용하지 않습니다.</li>
</ul>
<p>문의: support@littleyellowflower.com (평일 10:00–18:00 KST, 영업일 이내 답변)</p>"""
tactile_body="""<p>실리콘 소재의 쫀득한 촉감과 천천히 돌아오는 슬로우 리턴을 즐기는 만 14세 이상 성인용 말랑이입니다. 무향 제품입니다.</p>
<table>
<thead><tr><th>촉감</th><th>느낌</th><th>이런 분께</th></tr></thead>
<tbody>
<tr><td>부드럽고 느리게</td><td>크림처럼 쫀득하고 천천히 돌아오는 슬로우 리턴</td><td>하루 끝 긴장을 부드럽게 풀고 싶은 분</td></tr>
<tr><td>묵직하게 감기는</td><td>손에 착 붙는 존재감과 묵직한 무게감</td><td>손바닥을 채우는 느낌을 좋아하는 분</td></tr>
<tr><td>가볍게 매일</td><td>부담 없이 손이 가는 가벼운 촉감</td><td>책상 위나 가방 속에 두고 가볍게 쥐고 싶은 분</td></tr>
</tbody>
</table>
<p>제품마다 디자인과 질감이 조금씩 다릅니다. 상품 페이지의 사진과 설명을 확인해 취향에 맞는 디자인을 골라 주세요.</p>
<h3>관리 방법</h3>
<ul>
<li>물세척은 하지 마세요. 오염 시 마른 천으로 가볍게 닦아 주세요.</li>
<li>직사광선과 40°C 이상의 열을 피해 보관해 주세요. 가열하지 마세요.</li>
<li>식품이 아닙니다. 입에 넣지 마세요. 표면이 찢어지면 사용을 중단해 주세요.</li>
</ul>
<p>문의: support@littleyellowflower.com</p>"""

UPDATE_EXISTING='--update-existing' in sys.argv
CONFIRM_OVERWRITE='--confirm-overwrite-manual' in sys.argv
PUBLISH_DRAFT='--publish-draft' in sys.argv
CREATE_DRAFT='--create-draft' in sys.argv  # 新建默认发布(原意图); 加此参数则建草稿
BACKUP_DIR=os.path.abspath(os.environ.get('SHOPIFY_PAGE_BACKUP_DIR','shopify-page-backups'))
PAGES=[("개인통관고유부호(PCCC) 안내","pccc-guide",pccc_body),
       ("촉감 비교 가이드","tactile-guide",tactile_body)]
CREATE_Q="mutation($page: PageCreateInput!){ pageCreate(page:$page){ page{id title handle body isPublished} userErrors{field message} } }"
UPDATE_Q="mutation($id: ID!, $page: PageUpdateInput!){ pageUpdate(id:$id, page:$page){ page{id title handle body isPublished} userErrors{field message} } }"
DELETE_Q="mutation($id: ID!){ pageDelete(id:$id){ deletedPageId userErrors{field message} } }"

# ---- fetch all existing pages (cursor pagination, bounded) ----
handles=set(); existing_pages={}; after=None
for _page_no in range(100):
    q="query($after: String){ pages(first:50, after:$after){nodes{id handle title body isPublished} pageInfo{hasNextPage endCursor}} }"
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
else:
    print('FAIL pages pagination exceeded 100 pages, 未建页'); sys.exit(1)
print('fetched pages=%d'%len(handles))

# ---- plan ALL actions before any mutation ----
plan=[]; blocked=0
for title,handle,body in PAGES:
    if handle in handles:
        if not UPDATE_EXISTING:
            print('SKIP exists (use --update-existing to update)',handle); continue
        old=existing_pages.get(handle) or {}
        if old.get('body')==body and old.get('title')==title \
                and not (PUBLISH_DRAFT and not old.get('isPublished')):
            print('SKIP unchanged',handle,'isPublished=',old.get('isPublished')); continue
        print('DIFF %s old_len=%d new_len=%d old_sha=%s new_sha=%s'%(handle,
            len(old.get('body') or ''),len(body),sha(old.get('body')),sha(body)))
        if not old.get('id'):
            print('FAIL %s existing page has no id, cannot update safely'%handle)
            blocked+=1; continue
        if not CONFIRM_OVERWRITE:
            print('FAIL %s body differs; re-run with --update-existing --confirm-overwrite-manual after checking manual edits'%handle)
            blocked+=1; continue
        want_published=True if PUBLISH_DRAFT else bool(old.get('isPublished'))
        if not want_published:
            print('NOTE %s is a draft; updating body only, staying unpublished (use --publish-draft to publish)'%handle)
        plan.append({'action':'update','title':title,'handle':handle,'body':body,
                     'old':old,'want_published':want_published})
    else:
        plan.append({'action':'create','title':title,'handle':handle,'body':body,
                     'old':None,'want_published':not CREATE_DRAFT})
if blocked:
    print('FAIL blocked=%d; aborting before any mutation, no writes made'%blocked)
    sys.exit(1)
if not plan:
    print('DONE fail=0 nothing to do'); sys.exit(0)

# ---- batch backup journal, read-back verified, before mutation ----
os.makedirs(BACKUP_DIR,exist_ok=True)
journal={'created_at':int(time.time()),'actions':[
    {'action':a['action'],'handle':a['handle'],
     'old':a['old']} for a in plan]}
bak=os.path.join(BACKUP_DIR,'shopify-page-backup-batch-%d.json'%int(time.time()))
journal_json=json.dumps(journal,ensure_ascii=False)
try:
    with open(bak,'w') as f: f.write(journal_json)
    with open(bak) as f: back=f.read()
    if hashlib.sha256(back.encode()).hexdigest()!=hashlib.sha256(journal_json.encode()).hexdigest() \
            or json.loads(back)!=journal:
        raise ValueError('readback mismatch')
except Exception as e:
    print('BACKUP FAIL %s (%s); aborting, no writes made'%(bak,e)); sys.exit(1)
print('BACKUP batch journal saved+verified',bak)
print('RESTORE: pageUpdate each old id with title/body/isPublished from %s; pageDelete pages created this run'%bak)

# ---- execute plan; global rollback on any failure ----
done=[]  # completed actions, for rollback (reverse order)
fail=0
for a in plan:
    title,handle,body=a['title'],a['handle'],a['body']
    if a['action']=='update':
        old=a['old']
        res=mut(UPDATE_Q,{"id":old.get('id'),"page":{"title":title,"body":body,
                                                     "isPublished":a['want_published']}})
        errs=has_errors(res); page=returned_page(res,handle)
        # Record for rollback as soon as the mutation may have landed.
        done.append(dict(a,page_id=old.get('id')))
        readback=fetch_page(old.get('id')) if page else None
        if res is None or errs or not page or page.get('id')!=old.get('id') \
                or not body_matches(readback,title,handle,body,a['want_published']):
            print('FAIL update body readback unverified',handle,
                  'returned_sha=%s readback_sha=%s want_sha=%s errs=%s'%(
                      sha((page or {}).get('body')),sha((readback or {}).get('body')),
                      sha(body),json.dumps(errs,ensure_ascii=False)[:300]))
            fail+=1; break
        print('OK updated',handle,page.get('id'),'isPublished=',page.get('isPublished'),'body readback verified')
    else:
        res=mut(CREATE_Q,{"page":{"title":title,"handle":handle,"body":body,
                                  "isPublished":a['want_published']}})
        errs=has_errors(res); page=returned_page(res,handle)
        if page and page.get('id'):
            done.append(dict(a,page_id=page.get('id')))
        readback=fetch_page(page.get('id')) if page and page.get('id') else None
        if res is None or errs or not page \
                or not body_matches(readback,title,handle,body,a['want_published']):
            print('FAIL create body readback unverified',handle,
                  'readback_sha=%s want_sha=%s errs=%s'%(
                      sha((readback or {}).get('body')),sha(body),
                      json.dumps(errs,ensure_ascii=False)[:300]))
            fail+=1; break
        print('OK created',handle,page.get('id'),'body readback verified')

if fail:
    rb_errors=[]
    for a in reversed(done):
        handle=a['handle']
        if a['action']=='create':
            res=mut(DELETE_Q,{"id":a['page_id']})
            errs=has_errors(res)
            readback=fetch_page(a['page_id'])
            if res is None or errs or readback!={}:
                rb_errors.append('rollback delete created %s (%s) unverified'%(handle,a['page_id']))
            else:
                print('ROLLBACK deleted created',handle,a['page_id'])
        else:
            old=a['old']
            res=mut(UPDATE_Q,{"id":old.get('id'),"page":{
                "title":old.get('title'),"body":old.get('body'),
                "isPublished":bool(old.get('isPublished'))}})
            errs=has_errors(res)
            readback=fetch_page(old.get('id'))
            if res is None or errs or not body_matches(
                    readback,old.get('title'),handle,old.get('body'),
                    bool(old.get('isPublished'))):
                rb_errors.append('rollback restore %s (%s) body readback unverified'%(handle,old.get('id')))
            else:
                print('ROLLBACK restored',handle,old.get('id'),'body readback verified')
    if rb_errors:
        for e in rb_errors: print('ROLLBACK FAIL ALARM',e,file=sys.stderr)
        print('FAIL ROLLBACK NOT VERIFIED errors=%d manual restore required from %s'%(
            len(rb_errors),bak),file=sys.stderr)
        sys.exit(1)
    print('ROLLBACK VERIFIED %d actions undone (created deleted, updated restored, body readback)'%len(done))
    print('DONE fail=%d rolled back and verified'%fail)
    sys.exit(1)
print('DONE fail=0')
sys.exit(0)
