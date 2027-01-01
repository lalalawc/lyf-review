# Shopify 整改报告 2027-01-01（本地源，未部署线上）

范围：`shopify-theme/` 本地源。未改主体（Terms/政策页）、未改价格、未改支付设置、未碰任何密钥。
线上部署与实测须浏览器/连接器完成，清单见文末。**三处改动须同批发布**（见「部署顺序」）。

## 1. collection.json 损坏 —— 本地无法重导出，未编造修复

- 文件：`shopify-theme/templates/collection.json`，7215 字节，JSON 可正常解析（2027-01-01 复核，旧截断记录作废）
  sha256 `4d4c8b3a7e94bf78a969128f54a20a31402b6e6e7cf79c1983c11ef93b34d2bf`（整改前原样保留，未动）。
- 损坏点：前 4350 字节是合法 UTF-8 JSON 前缀，截断在
  `sections.main.blocks["product-card"].blocks` 刚打开处；其后 18 字节为乱码
  （首个非法 UTF-8 字节在偏移 4350，`0xb6`）。
- 缺失内容无法从本地推定：product-card 的 blocks（图库/标题/价格等）、
  `main-collection` 的其余 settings（每页数量、列数等）、`block_order`、模板 `order`。
  其他模板（index/cart/product）的 product-card 结构只能作对照，不能冒充 collection 原文，
  故**没有**本地拼一份「能解析」的假文件——部署那种文件会静默丢卡片区块/改版式。
- 其余 JSON 全部校验通过（剥 Shopify `/* */` 头后解析）：index、product、cart、
  header-group、footer-group、settings_data 均 OK；只有 collection FAIL。

### 重导出要求（浏览器/连接器，父代理执行）
1. 从线上 MAIN 主题读 `templates/collection.json` 原文（主题代码编辑器或连接器 theme 读取），
   按原始字节保存覆盖本地文件，不要经聊天/剪贴板转码。
2. 验收：UTF-8 可解码；剥注释头后 JSON 可解析；`sections` 含 `section` 与 `main`；
   `main.blocks["product-card"].blocks` 非空（应含图库/标题/价格类区块）；
   `order` 存在且引用都存在。
3. 与本地损坏版前 4350 字节比对：前缀一致说明只是导出截断；前缀不一致说明线上已变更，
   以线上整份为准并在报告里记差异。
4. 顺带核对本次要部署的 3 个文件与线上访客版是否一致（README 记连接器曾读到待发布版），
   尤其 `assets/lyf-fast-checkout.js` 与 `templates/index.json`，避免覆盖线上更新的版本。

## 2. lyf-fast-checkout：pointerdown 误触 + 全局 busy 锁

文件：`shopify-theme/assets/lyf-fast-checkout.js`（v4 → v7（现行），整体重写，视觉与数量框样式不变）。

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

## 4. PCCC 校验说明

文件：`shopify-theme/snippets/lyf-cart-notices.liquid`（购物车页与抽屉共用，
免邮门槛 4990000 未动）。

- 提示从一行扩为四条：格式 P+数字 12 位共 13 位（带示例）、须收件人本人名义且
  与订单姓名/手机号/邮编一致、借用他人号会延误/退运、没号看 `/pages/pccc-guide`。
- 校验边界（写进 snippet 注释，防后人加假校验）：真正的 PCCC 输入框与校验在
  Shopify 结账（原生栏无星号但韩国地址空填会被拦，2027-01-01 测试单已验），
  下单后还有 Tonggwan 校验挂单；主题代码管不到结账页，购物车页加 JS 校验是假的，没加。
- 残余风险（主题层解决不了，须浏览器核实）：PayPal Express 可能绕过原生 PCCC 栏；
  错格式（如少一位、非 P 开头）结账是否拦截未验；Tonggwan 挂单后修复链接流程未实测。

## 需要浏览器/连接器完成的部分（父代理清单）

1. 重导出 `templates/collection.json` 并按 §1 验收；核对 3 个待部署文件与线上访客版差异。
2. 同批部署：`assets/lyf-fast-checkout.js`、`templates/index.json`、
   `snippets/lyf-cart-notices.liquid`（或按 §3 顺序），发布后清缓存确认访客版生效。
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
