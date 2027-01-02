# Shopify 整改报告 2027-01-01（本地源，未部署线上）

范围：`shopify-theme/` 本地源。未改主体（Terms/政策页）、未改价格、未改支付设置、未碰任何密钥。
线上部署与实测须浏览器/连接器完成，清单见文末。**主题改动须同批发布**（见「部署顺序」）。

## 1. collection.json —— 已重导出, 不再损坏 (GPT 629e78f #27 与现状统一)

- 文件：`shopify-theme/templates/collection.json`，7215 字节，sha256
  `71da4d5314aedf449b6789b8bf29865e1e5054e0c470a4c3cf1191c10a5e9c8b`。
- 现状（2027-01-01 晚复核）：UTF-8 可解码，剥 Shopify `/* */` 头后 JSON
  可正常解析；`order` 为 `["section", "main"]`；`main.blocks` 含
  `filters` 与 `product-card`，`product-card.blocks` 含 `card-gallery`、
  `product_title_4nY4eT`、`price_EzJzMm` 及对应 `block_order`。
- 历史：旧导出曾截断损坏（4350 字节后乱码），当时本地无法推定缺失内容、
  未编造修复；后已从线上 MAIN 主题重导出（见 README-20270101 16:12
  补推说明），本节旧「损坏未修」描述作废。README-full-audit 不在本仓
  `src/` 内，如仓外副本仍写 collection 损坏，以本节与文件实测为准。
- 其余 JSON 全部校验通过（剥注释头后解析）：index、product、cart、
  header-group、footer-group、settings_data、collection 均 OK。
  CI 模板 `ci/ci.yml.example` 含 JSON 解析 + Liquid 标签配平 +
  Theme Schema JSON 检查（模板未启用，token 无 workflow 权限）。

## 2. lyf-fast-checkout：pointerdown 误触 + 全局 busy 锁

文件：`shopify-theme/assets/lyf-fast-checkout.js`（v4 → v7 → v8（现行，文件头 v8），整体重写，视觉与数量框样式不变）。

旧问题：
- `pointerdown` 即加购：手指在按钮上起滑滚动/拖动就误触加购并跳购物车；
  键盘 Enter/空格只产生 click 不产生 pointerdown，且 click 被拦截吞掉，键盘根本加不了。
- busy 只禁用被点的那一个按钮：请求在途时点另一张卡会并行再发一次 `/cart/add.js`，
  两次收集的选中集重叠 → 重复加购。

新实现：
- 只用 `click`（capture 拦截主题 quick-add）；右键/中键不触发；键盘可用；触摸滑动不误触。
- 全局 busy 锁：一旦发起加购，页面上所有添加按钮、数量 +/- 与输入框全部禁用
  （`.lyf-busy` 样式由脚本注入，不再依赖首页内联 `<style>`），被点按钮显示「추가 중…」
  并带 `aria-busy`；锁内一切点击直接忽略。失败解锁并恢复标签、弹韩文错误提示
  （含服务端 description 的解析逻辑取自原内联版）；成功保持锁定跳 `/cart`，
  跳转前数量清零，bfcache 返回（pageshow persisted）时解锁防重复加。
- `window.__lyfFastCheckoutV6` 防重复加载时双绑监听；MutationObserver 改 rAF 去抖，
  请求在途新渲染的卡片直接加入锁定状态。
- 变体 id 改为点击时重读表单隐藏域（变体切换后不再用 init 时的旧 id）；
  同变体多卡合并、单变体上限 99；无选中时点哪张加哪张 1 件（与旧行为一致）；
  已有购物车商品保留（`/cart/add.js` 是追加，不替换购物车）。
- 本地桩 DOM 实测通过：多选收集合并（111×(2+1)+222×3）、在途全禁用、
  第二次点击不重复发请求、成功清零并跳 `/cart`、失败解锁且数量保留；
  注册的监听只有 click/submit/pageshow，无 pointerdown。`node --check` 通过。

## 3. 与 index 内联脚本统一

旧状态：首页 `templates/index.json` 的 `custom_liquid_PzLX9W` 内联了一整套第二实现
（启发式找卡、自己的 busy、标签「선택한 n개 모두 추가」、开购物车抽屉），
与全局 asset 同时拦截 +/- 与添加：pointerdown 先加购跳转、click 又被内联版处理，
两把 busy 锁互不知情，行为随页面不同（首页开抽屉、其他页跳 /cart）。

统一结果：
- 内联脚本与内联样式已从 index.json 删除，该 section 只留一行 HTML 注释说明去向；
  section 与 `order` 结构不变，其余 section 逐字节未动，JSON 解析通过，全文件无 `<script>`。
- 内联版的好行为并入 asset 并推广到所有模板（首页/collection/产品推荐/购物车推荐）：
  选中计数标签（1 件「선택한 상품 추가」、≥2 件「선택한 n개 모두 추가」，n 为选中卡片数，
  与内联版口径一致）、busy 锁、失败提示、成功清零。
- 成功去向统一为 `/cart`，不再开抽屉：抽屉内容是页面加载时渲染的，
  裸 `/cart/add.js` 后打开会看到旧购物车；/cart 是服务端新渲染，
  商品、免邮进度、PCCC 提示都准确。**这是行为变化，部署后须目视确认 tan 接受。**

### 部署顺序（防双绑）
三文件同批发布最佳。若必须分步：先发 index.json（删内联，旧 asset 仍可工作），
再发 asset，最后 snippet。**切勿先发新 asset 后发 index**——新旧两套 click 监听
会同时处理同一次点击、重复加购。

## 4. PCCC 校验说明（与现状统一，GPT 629e78f #1/#2/#3/#4）

文件：`shopify-theme/snippets/lyf-cart-notices.liquid`（购物车页与抽屉共用，
免邮门槛 4990000 未动）+ `layout/theme.liquid` 空车清除。

- 购物车须先声明收货国家；KR 时 PCCC 必填（P+数字 12 位），结账/动态按钮
  点击与结账表单提交（仅 submitter 为结账按钮时，数量更新/删除不拦）先
  保存 cart attribute 并回读核对才放行；保存请求带快照+序号，旧请求返回
  不覆盖新输入的 saved 状态。非 KR 不拦截且保存 PCCC=''。
- 已存 PCCC 永不回填 HTML/input，只显示掩码提示，KR 每次重新输入。
  购物车清空/结账后（空车）主题自动清除 PCCC + ship_country attribute。
- 残余风险（主题层解决不了，未假装解决）：cart attribute 是 Shopify
  明文机制且会成为订单 attribute，完整号码必须保留否则订单无法履约
  通关，故未做掩码-only 存储；主题 JS 可被绕过（直达 /checkout、
  结账页顶部 Express）。服务器端强制 + 加密存储须装 Checkout
  Validation/结账扩展，或在后台关 accelerated checkout，二选一待 tan 定。
- 结账原生 PCCC 栏（韩国地址空填被拦，2027-01-01 测试单已验）与下单后
  Tonggwan 校验挂单仍在；错格式结账是否拦截、Tonggwan 修复链接流程
  仍须访客实测，无真实 PCCC 不编假码。

## 需要浏览器/连接器完成的部分（父代理清单）

1. 核对本次待部署文件与线上访客版差异（collection.json 已重导出可解析，见 §1，不再需要重导出）。
2. 同批部署：`assets/lyf-fast-checkout.js`、`templates/index.json`、
   `snippets/lyf-cart-notices.liquid`、`layout/theme.liquid`（空车清除 PCCC，
   或按 §3 顺序），发布后清缓存确认访客版生效。
3. 桌面+移动截图目视：首页/collection/产品页推荐/购物车推荐的数量框与添加按钮
   无遮挡裁切；PCCC 四条提示在购物车页与抽屉都完整显示。
4. 实点流程：①手指在添加按钮上起滑滚动不加购；②单卡点添加（数量 0）加 1 件；
   ③两卡各选数量后标签变「선택한 2개 모두 추가」，购物车数量正确且原有商品保留；
   ④慢网下连点/点第二张卡只加一次；⑤键盘 Tab+Enter 可加购；
   ⑥加购后返回上一页数量为 0、不重复加；⑦超库存数量的错误提示可读。
5. 结账 PCCC：韩国地址空填被拦、错格式是否被拦、PayPal Express 是否绕过
   （只看不付款）；Tonggwan 挂单/修复链接实测。无真实 PCCC 不编假码下单。
6. 确认成功跳 /cart（而非开抽屉）tan 接受；不接受则需另做抽屉 Section Rendering
   刷新后再开，不能直接恢复旧内联版开抽屉逻辑。
