# PCCC Function 部署包说明（2027-01-02 核查）

## 结论先行：未部署、未启用、不能称已服务端强制

本目录只有 Function 扩展源码，没有 app 根目录（无 `shopify.app.toml` /
client_id）、没有 `extensions/` 布局、没有 `dist/function.wasm`、没有
lockfile。2027-01-02 本机复核：逻辑测试 14/14 PASS（见下），但本机
`shopify` 是 Muse 连接器 CLI（admin/graphql/themes 等命令），**不是**
Shopify 官方 app CLI，没有 `app deploy` 能力；本次没有、也不能凭它部署。
README 里「2027-01-01 scratch app 构建成功」是历史记录，本次未复现构建。
在完成下面 CLI 部署 + 后台启用 + 绕过实测之前，对外口径只能是：
主题层引导 + Shopify 原生 PCCC 栏必填（平台行为），Express/直达结账
**没有**被本 Function 服务端强制。

## 包内清单（已核）

| 文件 | 作用 | 状态 |
|---|---|---|
| `src/run.js` | 唯一逻辑实现：仅 `CHECKOUT_COMPLETION`、任一 deliveryGroup 收货国=KR 时，原生栏 `SHIPPING_CREDENTIAL_KR` 须为 P+12 位或护照号（6–20 位字母数字且含数字），否则报错；不读 cart attributes（防伪造） | 已读 |
| `src/index.js` | CLI 入口，转出 `run` 与 `cartValidationsGenerateRun` 两个名字 | 已读 |
| `src/cart_validations_generate_run.js` | 官方模板文件名的别名，转出同一实现 | 已读 |
| `src/run.graphql` / `src/cart_validations_generate_run.graphql` | 输入查询，两份逐字相同（diff 无差异） | 已核 |
| `shopify.extension.toml` | api_version 2026-01，target `cart.validations.generate.run`，input_query=`src/run.graphql`，export=`run`，handle=`lyf-pccc-validation` | 已读 |
| `package.json` | `@shopify/shopify_function ~2.0.0` + graphql-codegen 配置；无 scripts、无 lockfile | 已读 |
| `schema.graphql` | 本地 typegen 用的子集 schema（CountryCode 只列 KR/US/JP/CN，升 api_version 时须从脚手架刷新，不能当全量 schema） | 已读 |
| `test/run.test.mjs` | 14 项断言 | 2027-01-02 实跑 14/14 PASS，exit 0 |

测试覆盖：伪造 attributes 被拦、KR 无/错/空 PCCC 被拦、合法与小写
PCCC 通过、非 KR 通过、cart/checkout 中间步不拦、护照号与纯数字护照
通过、短垃圾/纯字母被拦、错误 target 为单数
`$.cart.localizedField.SHIPPING_CREDENTIAL_KR`。

本次额外手测（未入仓，仅记录）：null 输入→放行；无 deliveryGroups→
放行（收货国未知时 fail-open，靠原生栏必填兜底）；KR+US 多组无
PCCC→拦；`ABC123` 这类 6 位字母数字会被当护照号放行（统一护照规则
的固有弱校验，只验格式不验真伪，海关身份匹配本就不在本 Function
范围）；带连字符护照号→拦（买家须去掉连字符输入，客服口径要一致）；
21 位→拦。

## 哪步要 CLI、哪步要浏览器（谁做）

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

在此之前，任何报告里本项状态写「代码与本地测试就绪，未部署」。

## 参考（2027-01-02 查官方文档）

- Create checkout validation（脚手架、typegen、dev 预览、后台
  Checkout Rules 启用、异常放行勾选项）：
  https://shopify.dev/docs/apps/build/checkout/cart-checkout-validation/create-checkout-validation
- Select a distribution method（Custom distribution、安装链接、
  IP allowlist 要求）：
  https://shopify.dev/docs/apps/launch/distribution/select-distribution-method
