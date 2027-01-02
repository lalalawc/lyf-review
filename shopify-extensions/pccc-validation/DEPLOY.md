# PCCC Function 部署包说明（2027-01-02 核查）

## 结论先行：未部署、未启用、不能称已服务端强制

本目录只有 Function 扩展源码，没有 app 根目录（无 `shopify.app.toml` /
client_id）、没有 `extensions/` 布局、没有 `dist/function.wasm`
（wasm 构建产物**未入仓**，仓库里只有源码与依赖清单）。
`package-lock.json` **已存在并入仓**（与 `package.json` 同目录，
`npm ci` 可按锁文件装依赖），旧说法「没有 lockfile」已作废。
本地构建**已成功过**：2027-01-01 scratch app 用 @shopify/cli 5.2.10
`shopify app function build` 成功生成 `dist/function.wasm`，
2027-01-02 再次本地构建验证（function.wasm 2890 bytes）；
但**本地构建成功 ≠ 线上部署、更 ≠ 店铺已启用**——构建产物没入仓、
没 `shopify app deploy`、没在后台 Checkout Rules 启用。
且当前店铺是 **Basic 套餐，custom app 的 Function 校验不能启用**
（该能力为 Plus 限定），所以下面 A/B 部署步骤在 Basic 下走不通，
不是「还没执行」而是套餐挡住；升 Plus 或改走公开 app 前不要重试启用。
**线上现状（2027-01-02 访客实测）**：空 PCCC 拦截靠第三方
**BoomGate Checkout Validation 免费版**（1 条规则、无付费计划）——
收货国=KR 且原生栏 `SHIPPING_CREDENTIAL_KR` 为空时拦截结账、
栏下显示韩文错误，访客实测空值被拦 / 填 P+12 位放行 / 再清空再拦，
未付款未下单；Tonggwan 保留为下单后挂单校验。BoomGate 只拦
**空值**，不验 P+12/护照格式，本 Function 的格式校验仍未上线。
2027-01-02 本机复核：逻辑测试 30/30 PASS（见下），但本机
`shopify` 是 Muse 连接器 CLI（admin/graphql/themes 等命令），**不是**
Shopify 官方 app CLI，没有 `app deploy` 能力；本次没有、也不能凭它部署。
在完成下面 CLI 部署 + 后台启用 + 绕过实测之前，对外口径只能是：
BoomGate 免费版空值拦截 + 主题层引导 + Shopify 原生 PCCC 栏必填
（平台行为），Express/直达结账的**格式**校验**没有**被本 Function
服务端强制。

## 包内清单（已核）

| 文件 | 作用 | 状态 |
|---|---|---|
| `src/run.js` | 唯一逻辑实现：仅 `CHECKOUT_COMPLETION`；收货国未知（deliveryGroups 缺失/为空、组无 deliveryAddress/countryCode、countryCode 格式非法）**fail-closed 阻断**（target `$.cart`，有合法 PCCC 也拦）；全部组明确非 KR 才无 PCCC 放行；任一 KR 时原生栏 `SHIPPING_CREDENTIAL_KR` 须为 P+12 位或护照号（6–20 位字母数字且含数字），否则报错；不读 cart attributes（防伪造） | 已读 |
| `src/index.js` | CLI 入口，转出 `run` 与 `cartValidationsGenerateRun` 两个名字 | 已读 |
| `src/cart_validations_generate_run.js` | 官方模板文件名的别名，转出同一实现 | 已读 |
| `src/run.graphql` / `src/cart_validations_generate_run.graphql` | 输入查询，两份逐字相同（diff 无差异） | 已核 |
| `shopify.extension.toml` | api_version 2026-01，target `cart.validations.generate.run`，input_query=`src/run.graphql`，export=`run`，handle=`lyf-pccc-validation` | 已读 |
| `package.json` | `@shopify/shopify_function ~2.0.0` + graphql-codegen 配置；无 scripts | 已读 |
| `package-lock.json` | 锁文件已入仓，`npm ci` 按此装依赖（CI 模板已同步 `npm ci`） | 已核存在 |
| `dist/function.wasm` | 本地构建产物（2027-01-02 验证 2890 bytes），**未入仓**，仓内无 `dist/` | 已核缺失 |
| `schema.graphql` | 本地 typegen 用的子集 schema（CountryCode 只列 KR/US/JP/CN，升 api_version 时须从脚手架刷新，不能当全量 schema） | 已读 |
| `test/run.test.mjs` | 30 项断言 | 2027-01-02 实跑 30/30 PASS，exit 0 |

测试覆盖（30 项）：伪造 attributes 被拦、KR 无/错/空 PCCC 被拦、合法
与小写 PCCC 通过、明确非 KR（单组/多组）通过、cart/checkout 中间步
不拦、护照号与纯数字护照通过、短垃圾/纯字母被拦、错误 target 为单数
`$.cart.localizedField.SHIPPING_CREDENTIAL_KR`；fail-closed 组
（GPT P2-8/P1-5）：deliveryGroups 缺失/为空/null、组为 null/无地址、
countryCode 为空/三字母/非字符串、未知国+合法 PCCC、KR+未知、US+未知、
KR+US 无 PCCC、小写 ` kr ` 仍按 KR 全部被拦，未知国错误 target 为
`$.cart`，中间步未知国不拦。

旧手测记录更正：此前「无 deliveryGroups→放行（fail-open）」已作废，
现为阻断（见上）。仍成立的弱点：`ABC123` 这类 6 位字母数字会被当
护照号放行（统一护照规则的固有弱校验，只验格式不验真伪，海关身份
匹配本就不在本 Function 范围）；带连字符护照号→拦（买家须去掉连字符
输入，客服口径要一致）；21 位→拦。

## 未解决清单（不许假装已解决）

- **Function 未启用**：Basic 套餐不能启用 custom app Function（Plus
  限定），格式校验与未知国 fail-closed 都只是代码+本地测试，线上
  没有生效。
- **BoomGate 免费版只拦空值**：1 条规则，KR 且原生栏为空才拦；
  非空错格式（如 `123`）今天能过。BoomGate 对收货国缺失/未知的
  行为未实测，不许假设它和 run.js 一样 fail-closed。
- **原生 PCCC 明文字段保留/删除机制待办**：原生栏值明文落在 Shopify
  订单里（平台存储，非我方加密）。目前**没有**已实现的保留期限、
  定时删除/脱敏流程，也没在真实订单上验证过 Shopify 隐私工具
  （客户数据删除/订单 redact）能否清掉该字段、谁负责、何时清。
  该流程建好并实测前，不许宣称「交付后已删除」。
- **Express 路径未全覆盖**：PayPal Express / Shop Pay / Apple Pay /
  Google Pay / 直达 `/checkout` 今天没有服务端格式强制；B4 绕过
  实测要等 Function 真启用后才能跑，主题 JS 也拦不住 express
  iframe。

## 哪步要 CLI、哪步要浏览器（谁做）

> 前置条件：以下 A/B 步骤以店铺能启用 custom app Function 为前提。
> 当前 Basic 套餐不能启用（Plus 限定），线上空值拦截由 BoomGate
> 免费版承担（见上）。升 Plus/换公开 app 前，A/B 只作预案，不要
> 反复尝试部署启用，也不要把 BoomGate 的空值拦截说成本 Function
> 已上线。

### A. 终端 / Shopify 官方 CLI（Muse 可在云端或 tan 电脑执行，前提是装了官方 CLI 且已登录）

1. 装官方 CLI 并确认版本（注意别和连接器 `shopify` 混淆，先
   `which shopify` + `shopify app --help` 验证有 app 子命令）：
   `npm install -g @shopify/cli@latest`（或项目内 `npx @shopify/cli`）。
2. 建 app 脚手架（会跳浏览器登录，见 B1）：
   `shopify app init`（选与店铺同组织/Partner 组织，记下生成的
   `shopify.app.toml` 与 client_id；**client secret 不进仓库、不进聊天**）。
3. 在 app 根目录生成扩展并对版：
   `shopify app generate extension --template cart_checkout_validation --name pccc-validation`，选 JavaScript。
   然后把本目录 `src/`、`package.json`、`schema.graphql` 拷进生成的
   `extensions/pccc-validation/`。
   **对版警告**：当前官方模板的入口文件是
   `src/cart_validations_generate_run.js`、导出名
   `cartValidationsGenerateRun`、输入文件
   `src/cart_validations_generate_run.graphql`；本包 toml 写的是
   input_query=`src/run.graphql`、export=`run`。两者本包都备了别名，
   但拷入后必须以生成脚手架的 toml 为准二选一统一（要么改 toml 指
   run/run.graphql，要么改指模板名），不许两套 targeting 并存；
   改完跑构建验证，不要凭记忆断言哪套能过。
4. 扩展目录内 `npm install`，app 根目录依次：
   `shopify app function typegen --path extensions/pccc-validation`
   `shopify app function build --path extensions/pccc-validation`
   期望输出构建成功且生成 `dist/function.wasm`；把 CLI 版本、命令、
   输出、wasm 大小记录回本文件，失败就停在这里报卡点，不跳步。
5. 先在 dev store 预览：`shopify app dev`（浏览器选 dev store，
   见 B2），在 dev store 结账走一遍 KR 无 PCCC/合法 PCCC/非 KR。
6. 正式部署：app 根目录 `shopify app deploy`（发布新版本；这一步
   只是把扩展版本推到 Shopify，**不等于**店铺里已启用校验）。

### B. 浏览器（必须 tan 本人登录/批准，Muse 不能代填凭据）

1. CLI 登录授权：`shopify app init`/`app dev`/`app deploy` 首次会开
   浏览器让 tan 登录 Shopify/Partner 账号并授权组织——tan 在自己
   电脑浏览器完成，Muse 只看结果页。
2. Dev Dashboard 建/确认 app：若 app 建在与店铺不同的 Partner 组织，
   走 Custom distribution：Dev Dashboard → app → Distribution →
   选 Custom distribution → 填店铺 myshopify 域名
   （`w1st18-ds.myshopify.com`）→ Generate link → tan 以店主身份
   打开链接点 Install。若 app 与店铺同组织，则在 Installs 卡直接
   Install。注意官方现行规则：组织外安装的 custom app 须配 IP
   allowlist（2027-01-01 起全面要求），安装被拦先查这一项，
   不要反复重试安装。
3. 店铺后台启用校验（部署后才有）：Shopify 后台 Settings >
   Checkout > Checkout Rules > Add rule > 选本 Function
   （`LYF PCCC validation`）> Activate > Save；点进该规则，
   **取消勾选**「Allow all customers to submit checkout」
   （等价 `blockOnFailure=true`：Function 运行时异常也拦结账；
   勾选则是异常放行）。截图存档启用状态与该勾选项。
   备选：用 Admin API `validationCreate(enable:true,
   blockOnFailure:true)` 启用，需 app 有 `write_validations`
   scope——改 scope 要重新 deploy + 重新安装批准，仍需 tan 浏览器
   批准，所以默认走后台 UI，不为省一步多开 scope。
4. 绕过实测（访客视角，桌面+移动各一遍，逐项记录结果/截图）：
   - KR 地址 + 原生 PCCC 栏空/错格式 → 完成结账被拦，错误显示在
     PCCC 栏下方（若不显示、只拦不显字，target 改 `$.cart` 后
     重新走 A4–A6 + B3）；
   - KR + 合法格式 PCCC → 可进支付（只到支付页，不真付款；
     不编造真实 PCCC 做真单）；
   - KR + 护照号格式 → 可进支付；
   - 非 KR → 无 PCCC 可进支付；
   - 伪造 cart attributes（ship_country/PCCC_provided）+ KR +
     空原生栏 → 仍被拦；
   - 直达 `/checkout`、结账页顶部 PayPal Express → KR 无 PCCC
     被拦（这正是本 Function 要补的洞，没测过不许宣称已补）；
   - Dev Dashboard → app → Logs 筛 Type=Function，能看到上述
     运行记录（输入/输出可见范围取决于 app scope，看不到就记录
     看不到，不编造）。
5. 回滚（出问题先做这个，不用等改代码）：后台 Checkout Rules 里
   停用/删除该规则即恢复部署前状态；代码修复后重新走 A4–A6，
   再 B3 启用、B4 复测。

## 完成判定（全部满足才许说「已部署并强制」）

- [ ] 官方 CLI 构建成功（版本/输出/wasm 已记录）
- [ ] `shopify app deploy` 成功（版本号/时间已记录）
- [ ] app 已安装到正式店（安装方式、IP allowlist 状态已记录）
- [ ] Checkout Rules 规则已 Activate 且未勾选
      「Allow all customers to submit checkout」（截图）
- [ ] B4 全部绕过实测通过（桌面+移动，逐项结果）
- [ ] 结果回写本文件与验收清单
      （`src/wp-scripts/ACCEPTANCE-CHECKLIST.md` 的 Shopify PCCC 节）

在此之前，任何报告里本项状态写「代码、锁文件与本地构建就绪
（wasm 未入仓），Basic 不能启用 custom Function，未部署；
线上空值拦截为 BoomGate 免费版 1 规则」。

## 附：WP PCCC 邮件 token 日志脱敏验收清单（GPT c8fda98 P2）

背景：WP 侧 PCCC 确认邮件链接把一次性 token 放在 URL 查询串里
（`?lyf_pccc_confirm=1&order_id=…&token=…`，见
`wp-mu-plugins/lyf-pccc-confirm.php`）。代码侧已有：DB 只存
SHA-256 哈希、token 单次使用、GET 不消费（POST 交换后跳无 token
地址）、响应带 `Referrer-Policy: no-referrer` +
`Cache-Control: no-store, private`。残余风险是**链路日志把完整
URL（含 token）记下来**——token 在有效期内被日志读者拿到即可冒用。
以下逐项验收，全部打勾才许说「token 日志已脱敏」；任一项没查，
状态写「未验收」，不许默认安全。

### Nginx（WP 源站）
- [ ] 确认 WP 站点实际走的 access log 格式（`log_format` /
      `access_log` 指令位置、文件路径），不是只看默认配置。
- [ ] 日志格式不记录完整查询串：用 `$uri` 代替 `$request_uri`，
      或对 `token=` 参数值做掩码（如 `token=***`）；确认
      `$args`/`$query_string` 未被单独记入。
- [ ] error log 同样检查：PHP/Nginx 错误日志里不出现带 token 的
      完整 URL（`error_log` 代码侧只记订单号，须实测确认）。
- [ ] 改完 `nginx -t` + reload 后，用测试订单真点一次确认链接，
      再 grep 当天 access/error log：`token=` 后不得出现真实
      token 值（只许掩码或无查询串），把 grep 命令与结果存档。

### CDN / Cloudflare（WP 站在橙云后）
- [ ] 确认 Cloudflare 侧日志（HTTP 请求日志/Logpush/Analytics
      明细）是否记录完整 URL 查询串；能关的关、能掩码的掩码，
      关不掉的记录其保存期与可见账号范围。
- [ ] 确认确认链接不被 CDN 缓存（响应已带 no-store，须实测
      `cf-cache-status` 为 DYNAMIC/BYPASS，不是 HIT）。
- [ ] Page Rules/Cache Rules/Transform Rules 里没有把查询串
      转发或记录到第三方（日志推送、Webhook）的规则。

### 代理 / 其他链路
- [ ] 源站前如还有反向代理、WAF、负载均衡，逐个确认其 access
      log 同样不记 `token=` 真值（方法同 Nginx 实测 grep）。
- [ ] 邮件服务商/发信日志：确认邮件正文（含链接）不被长期留存
      在可被多人查看的后台；留存的记录保存期与权限。
- [ ] 分析/统计脚本：确认页 URL 不进 GA 等第三方统计
      （no-referrer 已设，仍须实测页面无第三方请求带 token）。

### 权限与保存期
- [ ] 日志文件权限最小化：源站 access/error log 仅运维账号可读
      （如 640/600 + 属主明确），不进公开目录、不进仓库、
      不随备份包外发；备份里的日志同样按此权限存放。
- [ ] 明确保存期并写入运维记录：日志轮转天数（如 logrotate
      rotate N）+ CDN/代理侧保存期，过期自动删除有实测或
      配置证据；保存期应短于或与 token 有效期风险相称，
      长保存期须有理由记录。
- [ ] 谁能看日志有名单（账号级），离职/换人回收；日志查看
      本身如有审计记录，确认开启。
- [ ] 验收记录回写：每项的检查人、日期、证据（配置片段/grep
      结果截图，**证据里不得含真实 token**）；未过的项列卡点
      与下一步，不许只写「已脱敏」。

## 参考（2027-01-02 查官方文档）

- Create checkout validation（脚手架、typegen、dev 预览、后台
  Checkout Rules 启用、异常放行勾选项）：
  https://shopify.dev/docs/apps/build/checkout/cart-checkout-validation/create-checkout-validation
- Select a distribution method（Custom distribution、安装链接、
  IP allowlist 要求）：
  https://shopify.dev/docs/apps/launch/distribution/select-distribution-method
