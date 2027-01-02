# 全仓问题总清单（历轮 GPT 审查合并，2027-01-01 晚）

状态口径：✅代码已修（待部署实测）/ 🟢已部署实测 / ⏳须真机验收（代码无法代替）/
👤须 tan 或外部（合规/后台/付款决定）/ ❌未修。部署后把 ✅ 改 🟢 并写证据，
不要把「写了方案」当「已修复」。

## P1 库存
- 🟢 双语言各卖1少扣（9,9,10→8）、批量补货虚增（15,15,15→15 不再25）
- 🟢 基线损坏/撕裂写/last-map不一致取最小值不虚增；16组计算测试
- 🟢 预留锁内重读、清理加锁、多组回滚、回读验证 expires 精确核对
- 🟢 匿名 token 同 IP 冲突→随机 cookie；同请求 static 缓存+$_COOKIE 回写
- ⏳ 并发抢最后一件真机、同 IP 双访客、DB 写入失败注入：须 VM 真机测
- ⏳ 预留/绑定/释放/回滚真实订单路径：须真实下单验收（不付款测不到）

## P1 PCCC / PayPal Express
- ✅ WP Express：购物车 PCCC 字段+JS 按钮门禁、AJAX 加密存 session、
  PPCP create/patch 建单前服务端校验（KR 无有效 PCCC 抛错拦截）、
  订单创建 backstop（session 取 PCCC 加密存储否则拒绝）、USD 转换覆盖
  create/patch body（breakdown 对齐）。待部署后三场景实测：
  KR 空/错格式必须拦截、正确正常继续（普通+Express 两路）。
- ✅ Shopify 主题侧：购物车 PCCC 必填输入+结账/动态按钮门禁+cart
  attribute 保存。❌ 结账页顶部 Express 主题无法拦截：👤 须后台关
  accelerated checkout 或装 checkout validation 扩展，二选一 tan 定。
- ⏳ PayPal 真实建单/capture/退款/金额核对：须真卡小额实测
- ✅ 固定汇率1450→自动抓取 USD/KRW（frankfurter，12h缓存，900-2200
   sanity，+2% buffer，失败回退1450，filter 可手动覆盖）

## P2 部署/CI/测试
- 🟢 deploy.sh 自动回滚、冒烟内容检查、备份目录 fail-closed、删旧 mu
- ✅ CI 模板 ci/ci.yml.example（php -l 全量、库存16组、PayPal测试、check-deploy-sync、Shopify JSON 解析）；推仓 token 无 workflow 权限无法直接建 .github/workflows，须网页粘贴启用后看首次运行
- ✅ PayPal USD 单元测试新增（转换/零金额/Express KR 拦截/US 放行）
- ⏳ Snippet #9 后台版本核对（deploy.sh 不更新 Snippet，须后台对版）
- ⏳ 16组 PHP 测试 VM 实跑（CI 跑通后以 CI 为据）

## P2 体验/两店同步
- ✅ WP 满免邮后付费配送选项移除（只剩免费，防误选多付）
- ✅ WP Fixed rate→배송비/送料、优惠券不存在提示韩/日文
- ⏳ 日英结账跳韩文、抽屉韩文、PayPal 按钮中文、CusRev 多语言：
  须访客实测逐项确认现状后再改（勿凭记忆改）
- ⏳ WP 抽屉免邮进度条与 Shopify 同步、页眉购物车角标、英文导航拥挤
- 👤 Shopify 加购后保持 /cart 还是直达 /checkout（tan 定，未擅自改）
- 👤 首页数量初始0（多选带全部，tan 定）与商店页默认1不一致：按店规保留

## 合规/外部（代码修不了，不编造）
- 👤 韩国通信销售业申报号空缺（海外主体适用性须核实）
- 👤 成品检测报告 0 份（工厂报告 tan 自己问；禁宣称 KC/食品级）
- 👤 HS 编码空（等货代定）；济州附加费金额未定
- 👤 韩国钱包 Kakao/Naver/Toss 未开（UseePay 称预计1月底）
- 👤 主体双轨等 UseePay 通知改回；货代书面确认（ECB/PCCC/9610）
- 👤 Judge.me 0评价启用与否；Shopify 税设置「含税」口径确认

## 开售判断（与 GPT 一致）
国际卡已接通≠可全面开售。顺序：部署本轮→CI绿→两店 Express 三场景
实测→真卡小额付款/退款→并发真机→小范围试营业人工盯单→合规闭环后
正式开售。真实韩国订单仍 0。

## 2027-01-01 晚 GPT 261f06e 复审销账
- 🟢 261f06e 已部署首尔 VM 实测（DEPLOY OK、14 mu diff 一致、各页 200）
- ✅ bind-retry 提前清 pending→全组绑定回读后才清、失败保留重排；
  注册表加锁防并发覆盖；取消/失败订单释放不清延长（待部署实测）
- ✅ Shopify 国家切换 saved=false、saved 与已存 attribute 逐项核对
  （待主题发布访客实测）；❌ 顶部 Express 服务器端仍须扩展/关加速
- ✅ bind-retry 三场景测试入 stock-sync-test.php（待 CI/VM 实跑）
- ❌ CI 本次尝试入仓 .github/workflows/ci.yml 被 GitHub 404 拒（token 无 workflow 权限，实证）；仍模板，须网页粘贴启用

## 2027-01-01 晚 GPT PR#1 销账
- 🟢 6ff6437 已部署首尔 VM 实测
- ✅ PR#1 库存补丁合入 main（registry 完整回读、clear/release 失败保留+重试、取消单双验证才清）；待部署+php测试实跑
- ⏳ CI 启用、并发抢最后一件、PayPal 真实建单/capture/退款、Shopify Express 服务器端 PCCC、Snippet #9 核对

## 2027-01-01 晚 GPT 21ece76 复审销账
- 🟢 21ece76 已部署首尔 VM 实测（DEPLOY OK、14 mu diff/sha256 一致、php 测试全 PASS、各页 200）
- ✅ WP PCCC session 订单后清除+30min TTL+旧值拒绝（待部署实测）
- ✅ 库存 token 绑定后轮换，两笔待付款订单独立预留+回归测试（待部署实测）
- ✅ check-deploy-sync 排除 .git（本地模拟验证 PASS）
- ✅ Shopify PCCC 不再明文回填、掩码提示、KR 每次重输（待主题发布）；❌ attribute 明文与顶部 Express 服务器端仍须扩展/关加速，待 tan 定
- ⏳ CI 启用、并发真机、PayPal 真实交易、Snippet #9、合规项

## 2027-01-01 晚全仓自查销账
- 🟢 629e78f 已部署实测
- ✅ 上列自查 P1/P2 代码已修待部署；⏳ 真机/CI/Express 服务器端仍未闭环

## 2027-01-01 晚 GPT 629e78f 复审销账（27项）
- 🟢 29840b3 已部署实测
- ✅ WP：PayPal舍入/charged时点、库存写入验证/ManageStock初始化/补偿token释放、固定价限前台、PCCC买家确认口径、OTP清理验证、免费配送保留自提（待部署+php测试）
- ✅ Shopify/脚本：保存竞态、结账表单收窄、空车清attribute、deploy密钥校验、草稿不擅自发布、apply回读回滚、一次性脚本备份统一、续期文案统一、CI模板补全、#8 active=false、历史文档统一（待主题发布/VM实跑）
- ❌ Shopify PCCC明文+Express服务器端：👤 Checkout Validation扩展或关accelerated checkout，tan定
- ⏳ CI启用、PayPal真实交易、并发真机、Snippet#9、合规项

## GPT 8e483a2 19项销账（代码待部署）
- ✅ #1购物车明文去除 #3串行保存 #4未增强不拦 #5capture证据 #6结账fail-closed #7全配置核对 #8预留保护 #9脚本自动回滚 #10分类回读 #11格式口径 #12清理回读 #13非KR清全字段 #16 CI模板补测试 #17 pycache清理 #18 README汇率 #19 verify HTTP断言
- ✅代码/👤部署 #2 validation Function已入仓，须Shopify CLI部署+后台启用；#14 URL token残余风险（单次/哈希/POST/no-store）；#15 session清理cron复核已存在
- ⏳ VM部署实测、主题发布、CI启用、真实capture、并发真机、Snippet#9、合规

## GPT 44c7219 10项销账（代码待部署）
- ✅代码 #1原生字段校验弃attributes #2 target单数形 #4补偿回读protected #5 capture响应+fee对账接入 #7 CI模板加Function测试
- ✅文档/脚本 #3原生落库与权限保留口径 #8/#10 ACCEPTANCE-CHECKLIST #9 prod-hash-compare
- 👤部署启用 #6 Function CLI部署+后台激活+绕过测；CI网页启用；VM部署php实跑；主题发布
- ⏳ 真实PayPal capture/退款、并发抢最后一件、Snippet#9 DB diff、合规

## GPT 3dbd1f7 销账（代码待部署）
- ✅ P1-1 src/index.js 入口+模板别名；P1-2 护照两店放行；P1-3 PayPal
  币种显式 USD 才 verified；P2-1/P2-2 购物车去重复收集/自选国家；
  P2-3/P2-4 capture+compensate 失败注入测试入仓；P2-5 pycache 删除
- 👤 P2-6 CI 网页启用；P2-7 VM/主题/Function/PayPal/并发真实验收

## GPT 8a659d 复审销账（2027-01-02）
- ✅代码 P2-1 注册表锁续租+fencing（registry+pp-attempts 写前验权，
  锁丢不写走重试）；P2-2 completed 终态（确认减库存才释放残留，
  未确认不盲放保留保护重试）；P2-3 deploy 回滚逐文件 cmp 备份
  后才撤维护模式；README v5→v8 文档同步。回归断言已入
  stock-sync-test，待 VM php 实跑（本地 wasm 未跑起，不冒充）。
- 👤后台 P2-4 PCCC token URL 日志权限/保存期；P2-5 Shopify 原生
  PCCC 员工/应用订单权限与保留删除流程。
- ⏳生产验收：WP 部署+线上 SHA256+访客、主题 v8、Function
  deploy/启用/绕过、CI 启用、PayPal 真实交易、并发真机、Snippet#9。

## 2027-01-02 下午销账（ae0aa07 之后入仓）
- 🟢 CI 启用首绿，后续提交 CI 全绿
- 🟢 WP b88b093/ae0aa07 已部署 VM，配送5-10/税文案/韩化/
  Snippet#9/页脚8项/无系列/材料只硅胶/IP标题一次，访客实测
- 🟢 Shopify 税文案/8页韩化/系列导航删/3秒删/材料只硅胶/
  配送5-10 已上线访客实测；❌ 发货政策仍5~12待手改
- ⏳ PayPal 建单到填卡、授权失败停测已恢复原价；capture/退款未测
- ⏳ Function 鉴权部署启用绕过、并发真机、韩国钱包、检测/货代

## GPT f7532a3 review remediation (2027-01-02)
P1-1 wp-sync-korean-pages: dependency cleaned.json ships in wp-scripts/ (identical copy, CI-enforced), preflight file/JSON/8 keys/8 pages before any write, backup option lyf_korean_pages_backup_20270102, title+body hash verify, rollback all on failure.
P1-2 wp-footer-shopify-sync: preflight all 24 page IDs publish + Polylang language match + menu language resolution before deleting any menu item; IP pages get pll_set_post_language + pll_save_post_translations; full menu snapshot backup (lyf_footer_backup_20270102 + _latest), rebuild failure restores snapshot, nonzero exit.
P1-3 wp-tax-korean-sync: both JSON dependencies ship in wp-scripts/, preflight pages+snippet table/row before writes (no partial page/snippet state), rollback pages+snippet on failure.
P2-4 wp-shipping-5-10: posts+postmeta (incl. serialized)+Woo options originals backed up, verify remain across all three scopes, rollback all on failure.
P2-5 CI: wp-scripts/migration-scripts-test.php added, run by existing check-deploy-sync CI step + explicit step in ci/ci.yml.example (live workflow edit needs web UI, token has no workflow scope). Real Function build/deploy + concurrency + PayPal capture remain production acceptance, not CI.

## GPT 65c2e91 second review remediation (2027-01-02)
P1-1 migration backups: all four scripts persist + DB read-back verify backup before any data write, abort no-writes on failure; wp-shipping-5-10 restructured plan->verified backup->apply.
P1-2 PCCC plaintext purge: lyf_purge_plaintext_pccc_verified re-reads postmeta/HPOS wc_orders_meta/usermeta, direct-row retry, flag _lyf_pccc_purge_failed + log + scheduled retry; Store API finally + classic order-processed both verified.
P2-3/8 footer: IP snapshot verified backup, preflight before writes, transactional IP create/publish rollback, strict Polylang language (empty fails), full menu item metadata snapshot/restore incl parent remap.
P2-4 snippet #9: backup on code OR active change, full record lyf_snippet9_backup_full_20270102 verified.
P2-5 PayPal capture: KRW + PPCP/PayPal method + expected PayPal order id binding, per-capture ledger _lyf_paypal_captures accumulating partial captures, structured capture/order/method meta.
P2-6 deploy: rollback_and_clear unconditionally re-establishes .maintenance first; generated rollback.sh too.
P2-7 empty country fail-closed: classic process, create_order, Store API, pccc-confirm standalone.
P2-9 Function: package-lock.json shipped, npm ci sync in CI template; real shopify app build verified locally 2027-01-02 (function.wasm 2890 bytes), deploy/enable still production acceptance (Basic custom app limit).
P2-10 migration tests: backup-before-write order assertions, shipping write-order, strict-lang/snippet/purge/country markers, read-back corruption injection. Still not a WP DB integration test.
Production acceptance still open: Function deploy/enable/bypass, PayPal capture/refund real, dual-session last-item concurrency, VM deploy of this commit + visitor check.

## 2027-01-02 15:23销账
- 🟢 WP eb6abc4 已部署 VM 四脚本 exit0 清缓存访客复核（触感通用三卡/页脚8项/商店14款）
- 🟢 Shopify 发货政策 5~12→5~10 手改访客复核
- 🟢 Shopify 空PCCC拦截：BoomGate免费版1规则 KR+原生栏空拦截访客实测；自有Function Basic不能启用
- 🟢 Shopify 营销预选美国→韩国（市场只有韩国激活）
- ✅ Shopify 首页触感旧款名+购物车错字英文已于 2027-01-02 15:19-15:23 改完访客复核（触感三卡实际商品整卡链接、购物车标题/推荐区韩化；主题编辑器改动未同步回仓）
- ⏳ 并发真机、PayPal capture退款

## GPT 362709e review remediation (2027-01-02)
- ✅ 362709e 已部署首尔 VM（deploy.sh DEPLOY OK、清缓存、访客首页/商店/购物车 200），GPT 报告“尚需部署”是仓库记录未跟上，已更正。
- ✅ P2-1 fix-content 回滚补全：_weight 行/缺失、分类定义、删新增分类、重建误删分类（term_id 变化重映射关系+Polylang 并报 NOT VERIFIED）、DB 回读逐项验证。
- ✅ P2-2 footer+fix-content 全部直查 DB 走 last_error helper，查询失败不等于无记录；回滚写结果全查。
- ⏳ 本轮整改提交待父代理部署 VM+访客复核；生产验收未闭环：Function 启用、并发真机、PayPal capture/退款、token 日志脱敏实查、护照句线上正文。

## Brand footer wrong-page fix (2027-01-02, after e6fbada)
- ✅ e6fbada 两 P2 整改 CI run 53273529962 success。
- ✅ 页脚品牌指错旧页已修（源头）：footer 脚本 + lyf-fix 运行时页脚不再硬编码 111/112/113，改 KO slug about-us 等 + Polylang 翻译组解析 JA/EN，解析不到 fail-closed，绝不回退 brand-story；terms/business 双轨不动、校验 slug。
- ✅ 品牌句改 성인용 실리콘 말랑이 브랜드（cleaned 两份同步逐字节一致）；触感 슬로우 리턴 不动。
- ✅ 新增 wp-brand-story-redirect.php：内容同步（非重定向，自包含可 DB 回读验证）把 about-us 三语内容同步进 brand-story 三语旧 slug，旧款文案清除。
- ⏳ 本轮提交尚未部署：待父代理部署 VM（mu-plugin+footer+brand-story+韩文页同步）访客复核；Shopify about-us 线上品牌句待同步更新。

## Brand translation repair (2027-01-02, after f3107cb)
- ⚠️ f3107cb 已部署 VM（deploy.sh DEPLOY OK、韩文页同步 exit0），但 wp-brand-story-redirect.php 预检 fail-closed 零写入：韩文 about-us id=173 无 JA/EN Polylang 翻译关联；运行时页脚日英品牌项暂时省略。
- ✅ 源头已修：brand 脚本补建 about-us-ja（ブランドストーリー/大人向けシリコンもちもち玩具ブランド）/about-us-en（Brand Story/adult silicone squishy toy brand），或关联已有未关联 slug 页，不重复建、不抢别组页、不覆盖内容正确的页；pll 关联 ko/ja/en，备份先行、回滚删新建/恢复页面与翻译组、DB 回读验证。之后 brand-story 三语旧页内容同步照旧。
- ✅ footer 脚本 about-us 解析失败提示先跑 brand 脚本再清缓存；VM 顺序：韩文页同步→brand 脚本→footer 脚本→清缓存访客复核三语页脚 8 项。
- ⏳ 本轮提交尚未部署，待父代理部署 VM+三语访客复核。

## Footer translation link repair (2027-01-02, after 5334176)
- ⚠️ 5334176 已部署 VM（deploy OK 备份 backups-deploy-20270102-090235、韩文 8 页同步 8/8、brand 脚本 exit0 建 about-us-ja id=377/en id=378 关联 ko id=173），但 footer 脚本预检 fail-closed 菜单未动：shipping-return、safety-notice 日英翻译未关联（旧 id 日配送50/安全115、英配送51/安全116 大概率存在未关联；faq/privacy 翻译组通）。
- ✅ 源头已修：新增 wp-link-footer-translations.php，footer 前跑，覆盖页脚 6 个 slug 页（about/shipping/safety/faq/privacy/IP）；候选顺序 已关联→slug页→旧id→新建忠实翻译（shipping/safety/IP 有 canonical，about 归 brand 脚本、faq/privacy 无 canonical 时 fail-closed 不编半截翻译）；关联前校验 publish/语言（空可设、冲突拒绝不改标）/不抢别组/非旧 brand-story slug/内容 sanity（配送接受韩元 5,000/49,900 或日 990/6,000 或英 6.99/$50 数字对，不覆盖日英本地运费；安全 14+硅胶词）；新建配送/安全页带韩国口径（₩5,000、满₩49,900免邮、出库1–2+运输5–10工作日、150美元、PCCC）；备份先写回读、失败回滚删新建/恢复页面与原翻译组、DB 回读验证、查询失败≠不存在；已关联正确 keep 不动。
- ✅ footer 脚本 unresolved 提示改指 link 脚本（about 先 brand 再 link）；运行时 mu 解析不变。VM 顺序：韩文同步→brand→link-translations→footer→清缓存→三语访客复核。
- ⏳ 本轮提交尚未部署，待父代理部署 VM+三语访客复核。

## Footer link preflight repair (2027-01-02, after a10f2af)
- ⚠️ a10f2af 已部署 VM（deploy OK 备份 backups-deploy-20270102-091135），link 脚本预检退出1零写入：about ko173/ja377/en378 keep；shipping ko176、ja50/en51 可 link；safety ko175、ja115/en116 在旧组 ko114 被拒抢页计划 create；faq ko19 组 ja117/en118 已关联但内容过期缺 PCCC/14 且无 FAQ canonical 停摆；privacy ko3/ja55/en53 keep；IP 源 ko290 组 ja291/en292 过期，韩文同步写 id=376，同 slug 重复 KO 页。
- ✅ 源头已修：FAQ 日英 canonical 全文（忠实 cleaned 韩文：150美元、PCCC+护照格式句、出库1–2/运输5–10、韩国运费₩5,000/满₩49,900、禁水洗、7天质量退款免退回+开箱视频、变心未拆封、KC未认证明示、无香、support@ 09:00-18:00 KST），已关联过期 faq/IP 原地 update 不建重复页；safety 日英从校验过的旧 ko114 组迁移、旧页内容同步新版、过期 update canonical，不建 safety-notice-ja/en；同 slug 重复 KO 页全列（id/status/语言/哈希）、publish+canonical 内容优先选源、重复页改名 <slug>-dup-<id>+内容同步、IP 选中 KO 同步 canonical、无 publish KO fail-closed 列清不猜；完整性标记（faq PCCC/150/5,000/49,900/support@/09:00、IP support@、safety 硅胶/14/40°C/禁水洗/干布）防身份 sanity 放行过期页；shipping link 50/51 不变；备份先写回读、回滚删新建/恢复槽位+extra+KO 页与原翻译组（extra 组最后恢复）、DB 回读、查询失败≠不存在、报警 exit1。
- ⏳ 本轮提交尚未部署，待父代理 VM 重跑 link→footer→清缓存→三语访客复核。

## Footer link IP-verify repair (2027-01-02, after c0ab9c6)
- ⚠️ c0ab9c6 已部署 VM（deploy OK 备份 backups-deploy-20270102-092255），link 脚本已写入 shipping link 50/51、新建 safety-notice-ja382/en383（旧115/116 因旧 ko114 未通过校验被拒）、update faq117/118 与 IP291/292、IP 组 290/291/292，但末尾 verify IP 日英 sanity 失败退出1；footer/清缓存/访客复核未跑。
- ✅ 根因：IP canonical 日英 marker 只在标题（知的財産権について/Intellectual Property），sanity/完整性读 post_content 正文只有権利/the rights。canonical 正文已补知的財産権/intellectual property rights；其余 canonical（shipping 数字对/safety/faq/about 品牌句/privacy）逐 marker 复核一致。
- ✅ 旧安全页 ko114/ja115/en116 原地内容同步对应语言 canonical（韩 cleaned safety-notice、日英 canonical 安全译文），保留 slug/status/语言/原组不删页，日志 OLD-SAFETY SYNCED；不存在/身份或语言不符日志 OLD-SAFETY SKIP 不 fail 全脚本（查询失败仍 fail-closed）；已 canonical 日志 KEEP。备份/回滚/回读覆盖。
- ✅ 已改名重复页（<slug>-dup-<id>，如 IP ko376）日志 DUPLICATE-ALREADY-RENAMED 明示 id/slug/status/语言，过期只同步内容不重复改名，canonical 不重写；无论 c0ab9c6 那轮回滚与否重跑幂等。
- ⏳ 本轮提交尚未部署，待父代理 VM 重跑 link→footer→清缓存→三语访客复核。

## GPT 85ade70 深挖审查整改 (2027-01-02)
- ✅ 85ade70 已部署首尔 VM + 访客复核三语页脚各 8 项 (P1-8 仓库记录已更正, 见 README 生产状态节)。本轮整改提交未部署, 待父代理部署+访客复核。
- ✅ P1-1 PCCC 残留扫描三态 clean/residual/unknown, unknown 不 done; LYF_ALLOW_SAVE_PCCC_TO_USERMETA=true 强制含 usermeta 扫描永不误报 clean。故障注入测试 +76 (pccc-otp 117 PASS)。
- ✅ P1-2 库存订单三态 open/closed/unknown, unknown 保留预占+重试。P1-3 清理逐条续租+快照哈希合并+DB CAS+回读验证。stock-sync 164 PASS。
- ✅ P1-4 价格唯一来源: 默认表换现行 14x3 (韩31900/33900x2/34900x4/36900x4/39900x3, 日3480-4180, 美21.99-26.99), 旧15 ID (旧5款x三语含礼盒) 全排除, ID15 是配送页非商品; lyf_fixed_price_ids 完整性校验, 无效 fail-closed 挡价挡购, 完整 option 单独使用不合并默认。price-fix3 禁用桩。frontend-guards 117 PASS。部署后须 VM 核 option 现值+访客三语价格序。
- ✅ P1-5/6+P2-8 Function run.js 缺失 deliveryGroups/未知国家 fail-closed (30/30 PASS); README/DEPLOY 明示未启用 (Basic 限制)、BoomGate 只拦空值、原生明文字段无保留/删除机制、Express 未全覆盖, 不假装解决。
- ✅ P1-7+P2-13 wp-shipping-5-10 白名单收窄 (page/product 正文+配送文案 meta_key), 禁订单/用户/电话 meta, last_error 全查, 备份过期说明, 新增 --check-backup 只读核查 (只报计数+meta_key) 与 --purge-backup。VM 待跑 --check-backup。
- ✅ P2-1 经典结账 purge 三态检查+标记/告警/重试。P2-2 国家 ISO/WC 列表校验未知 fail-closed。P2-3 保留期只清终止/完成, 查询失败告警。P2-4 OTP 清理查询失败告警+确认后回读。P2-5 token 代码侧 no-referrer/no-store/表单无 token URL/replaceState; Nginx 脱敏样例 deploy-20270101/nginx-pccc-log-redaction.md, 生产未验收。
- ✅ P2-6 PayPal PCCC session 绑 attempt+收件摘要+cart 指纹, 地址变更失效。P2-7 capture 应付比较/partial/over/expected_unknown、GET_LOCK+CAS 并发、reconcile 游标分页、退款账本闭环。
- ✅ P2-9 主题旧购物车 PCCC 清理阻断+告警+验证清除 (新 snippet lyf-legacy-pccc-cleanup, 须同步线上主题)。P2-10 fast-checkout v8 售罄随变体更新/超时/cart.js 核对防重复。P2-11 首页批量加购基线核对只补差额。
- ✅ P2-12 DDP/PCCC 去重稳定标记+平衡扫描 (lyf-fix 与 wp-ddp-pccc)。P2-14 历史脚本备份先行+回读+回滚补齐 (series-nav/ip-dup/material/fix-na-cm/ddp-pccc/shopify-pages-source 超时+全局回滚)。migration 新增第13节约127断言。
- ⚠️ P2-14 legacy 文件 wp/notice-pccc-fix.sh、wp/wp-sync.php、wp/pccc-guide.html 只在仓库 legacy 层, 本地 src 无副本, 本轮未改: 标注为历史遗留勿运行; pccc-guide 统一来源 = cleaned.json FAQ + wp-link-footer-translations FAQ canonical (含护照句三语), legacy guide 作废勿再同步。
- ✅ P2-15 price-fix3/topbar-49900/visual-audit 禁用桩 exit1; deploy.sh 回滚建维护文件失败明确 STOP 不半回滚。
- ✅ P3: 14/15 ID 对齐 (见 P1-4)、Snippet 启用数文档更正 (#8 inert inactive)、fast-checkout v8 文档、SHA256SUMS 覆盖说明 (18 legacy 不在清单)、PCCC/护照三语 (韩 cleaned 여권句、日 FAQ パスポート、英 passport)、README 生产状态唯一节。ci.yml.example 已含 npm ci --dry-run, 实际 workflow 缺该步 (token 无 workflow scope, 待 tan 网页同步)。分支保护待 tan 网页开。
- ⏳ 生产验收未闭环: 本轮部署+访客复核、VM 核 lyf_fixed_price_ids 与 --check-backup、Function 启用、原生 PCCC 保留/删除、PayPal capture/退款真机、并发抢最后一件、token 日志脱敏实查、主题 snippet 同步线上、Snippet #9 后台同步。
