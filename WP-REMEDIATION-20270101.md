# WP 整改报告 2027-01-01（本地源，未部署）

范围：`src/wp-mu-plugins/` + `src/wp-code-snippets/`。未改主体、价格、支付网关映射、任何密钥（价格表/主体/密钥 diff 为空，已核）。
本地无 PHP 运行时，未能 `php -l` / 真机 WP 实测；已做静态平衡检查、关键断言、库存增量与 PayPal 换算逻辑模拟。部署前须在 VM 上 `php -l` 全部改动文件并实测结账链路。

## 1. 混币购物车禁止 — lyf-fix-20261227.php
原缺口：未知产品（不在固定价表）被忽略，可与已知币种混车；variation_id 不参与判断；购物车页无提示。
改：有效 ID（variation 优先）+ 未知产品独立桶 `__unknown__`；加购校验（4 参数）、`woocommerce_check_cart_items`、经典结账、Store API、建单五处一致拦截；提示去重（wc_has_notice）。未知产品单独成车仍放行（走店铺基础币种），与任何固定价产品混车即拦。

## 2. 库存并发 — lyf-stock-sync.php（重写同步核心）
原缺口：`set` 绝对值传播，并发订单互相覆盖、已售库存复活；负库存被 clamp 到 0 抹掉欠账；结账只逐行查库存，同线 KO+JA 合计可超卖。
改：每组 DB 锁（add_option claim + 30 秒 stale 条件删除接管）串行传播；锁内清缓存重读三语库存，按相对上次同步基线的增量求和（并发卖两件扣两次、恢复加回一次、手动补货按增量传播）；全员同向越过基线时保守按 min 重定基线；基线在写完兄弟后才更新（崩溃只少卖不多卖，小时 force-min 对账自愈）；锁超时走原子 LEAST 只降不升 + 排对账，绝不无锁绝对 set；负库存保留；加购/购物车检查/Store API 结账按同线合计拦截。库存锁 stale 由对账 cron 扫除。

## 3. PCCC 迁移密文落库验证 — lyf-pccc-crypto.php
原缺口：内存 encrypt→decrypt 验证后同一次 save 里删明文，save 结果不查、不重读；密文 insert 失败也计 migrated，retry 只查明文没了就 recovered，存在丢唯一副本风险。
改：抽 `lyf_migrate_one_order()` 两阶段——先写 enc+mask、save、清缓存 fresh 重读验证每行密文可解密且 mask 一致（重复 meta 行全查），通过后才删明文 PCCC/OTP、save、重读验证明文行全 gone 且密文仍在；已有密文解密值与明文冲突、多份明文冲突均失败不覆盖；失败不计数、不推进 cursor，phase-2 失败留密文+明文供 retry 安全收尾。正常迁移与 retry 共用同一函数。

## 4. 免邮只 free_shipping — lyf-free-shipping-auto.php + lyf-store-custom-20261227.php
原缺口：任何 0 元费率（local_pickup、被清零的 flat_rate）都被当免邮自动选；达门槛时 flat_rate 被清零改名，与真 free_shipping 双份 0 元并存。
改：自动排序/选只认 `method_id === 'free_shipping'`；达门槛保留 free_shipping 并删除 flat_rate 重复项，未达门槛删 free_shipping、flat 正常计价；区域只有 flat_rate 无 free_shipping 方法时合成 `free_shipping:lyf` 费率兑现门槛承诺（仍只以 free_shipping 出现）。部署后须实测韩/日/美三区费率列表各只有一份免邮。

## 5. PayPal 零金额 — lyf-paypal-usd.php
原缺口：`max(0.01, …)` 把 0 元运费/折扣/商品/全额抵扣订单全变成 $0.01；breakdown 对齐同样造 0.01；汇率 filter 返回 0 会除零；死函数 lyf_pp_convert。
改：0 保持 `0.00`，正的小额保留 0.01 下限，负数保号；breakdown 零总额保持零 item_total；汇率 ≤0 回退 1450（未改现行汇率值）；删死函数。

## 6. 抽屉去重 data-key — lyf-cart-drawer.php / lyf-quantity.php / lyf-drawer-qty-clip-fix.php / Snippet #8
原缺口：mu ajax 处理器与 Snippet #8 Store-API 处理器双跑，后者按商品名启发式匹配行（重名删错行）；无防双击。
改：抽屉行与垃圾桶按钮服务端渲染带 `data-key`；quantity.php 单一委托处理器只按 data-key 操作、per-key busy 去重、失败用 fragments 回滚 UI、qty 上限 99、set_quantity 失败返回 409；clip-fix 去重数量 span；Snippet #8（.php 与 .json）改为 inert 说明。**部署必须同步禁用/替换线上 Snippet #8**，否则旧 snippet 仍会 capture 拦截 +/- 按名匹配。

## 7. 重复结账错误 — lyf-pccc-confirm.php / lyf-store-custom-20261227.php / lyf-fix / lyf-stock-sync
原缺口：经典结账 PCCC 校验两处各报一条（格式/密钥缺失双份）；后台订单页 PCCC mask/OTP 两处重复渲染。
改：store-custom 为经典结账 PCCC 唯一校验入口，confirm 仅在 store-custom 缺席时兜底；store-custom 后台展示在 crypto 插件存在时让位；混币与库存提示均 wc_has_notice 去重。

## 8. Session 清理 — lyf-pccc-confirm.php / lyf-free-shipping-auto.php / lyf-stock-sync.php
原缺口：PCCC session 清理每小时无序 LIMIT 500，过期行可被 500 条活 session 永久挡住；send-claim/confirm-lock 崩溃残留无人扫；失效 session 不清 cookie；购物车清空后 chosen_shipping_methods 残留带入下一车（跨区/跨币种）；chosen 方法不在当前费率里时悬空。
改：5 分钟 sweep（自动替换旧 hourly 事件）、三前缀（sess/send_claim/confirm_lock）keyset 分页、条件删除防误删接管者、claim/lock 仅 >1 小时扫；失效/过期/已确认路径清 cookie；购物车清空清 chosen_shipping_methods；chosen 不在费率中回退首个费率；库存锁 stale 扫除（见 2）。

## 改动文件（12）
mu-plugins：lyf-fix-20261227、lyf-stock-sync、lyf-pccc-crypto、lyf-free-shipping-auto、lyf-store-custom-20261227、lyf-paypal-usd、lyf-cart-drawer、lyf-quantity、lyf-drawer-qty-clip-fix、lyf-pccc-confirm。
code-snippets：lyf-cart-drawer-trash-zero-sync（.php + .json，inert）。

## 部署注意 / 未验证
- 未部署、未推 GitHub、未动线上；Snippet #8 须与 mu 同批禁用/替换。
- VM 上先 `php -l`，再实测：混币加购/结账、并发下单扣库存、PCCC 迁移 cron 日志与 progress、韩日美免邮费率、PayPal 零运费建单金额、抽屉 +/-/垃圾桶/归零、KR 结账只一条 PCCC 错误、session 清理 cron 已切 5 分钟。
- 库存基线 option `lyf_stock_last_<组首ID>` 首次同步自动建立；若线上三语库存当前不一致，首次同步按 min 定基线（保守少卖），部署后看一眼三语库存是否齐平。
