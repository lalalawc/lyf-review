# 全仓自查报告 2026-12-31（更新至基准 2bfd2b36 + 本轮整改）

查了全部 18 个文件（6 PHP 根目录、2 Shopify py、6 wp、3 README、.gitattributes）。
旧结论已同步：lyf-pccc-confirm.php / lyf-notice.php 源码已入审查包；
加密已集成经典结账与 Store API，加密失败拒绝 KR 下单，无 mask-only 兜底；
staging 测试站已备份删除，不再有 staging 同步问题。

## 代码项已闭环（源码层）
- PCCC AES-256-GCM 加密存储、后台/邮件掩码、非 KR 不存敏感字段。
- Store API 单一入口；经典与 Store API 均检查加密返回值，失败拦截。
- OTP 加密、15 分钟过期、确认成功即时清除、分页清理+独立续跑 hook。
- 历史明文迁移：有界升序批次、失败停推进不越游标、done 须无失败
  +残留扫描通过、migrated/otp_purged 为累计统计、失败重试不误清除。
- 确认 token：POST 确认、GET 只显表单、hash 存储、过期 fail-closed、
  owner fencing 锁、no-referrer+禁缓存。URL token 暴露与锁/保存非原子
  为已知加固项（见下）。
- 旧版 lyf-pccc-confirm-20261227.php 已加 DEPRECATED 守卫 return，禁止部署。
- DDP 文案三处改中性口径（含 $150 适用条件），不再宣称税费全包。
- 网关白名单含真实 PayPal ID ppcp-gateway / ppcp-card-button-gateway。
- PCCC 续期文案按到期日区分新旧号，含变更/重发重算。
- 订单清理覆盖 processing/on-hold/pending 等状态。
- WP 商品描述链接为 WP 路径；wp-sync/wp-ddp 失败非零退出码。
- Shopify 脚本：分页、备份写入后重读验证、mutation 返回 body 与
  目标正文比对、已有页面默认跳过、覆盖须双参数确认、失败退出码 1。
- 全仓 grep：新版无明文 update_meta_data 写入、无 $wpdb/eval/硬编码
  密钥、输入 sanitize+unslash、重复函数仅旧版守卫文件。

## 剩余仅代码外阻断（不能靠改仓库证明）
1. 三语库存共享：中央库存方案+并发下单测试，开卖前做。
2. UseePay/KOMOJU 真实网关 ID：通道开通、插件启用后核对+支付测试。
3. DDP 真实履约：等货代书面确认+清关税费责任验证。
4. 系统 Cron：VM crontab 定时触发+告警+执行日志，部署时配置验证。
5. 韩文分类 404：正式站查 term/slug/Polylang/rewrite。
6. Shopify 线上页面/商品韩文逐项核对；HPOS 与传统存储清理实测。
7. Token URL 暴露与锁原子性：后续加固（短期兑换/DB 原子消费）。

未部署正式站。部署前 VM php -l + 真实测试订单验数据库无明文。

## 2026-12-31 第13轮
- Token 短期兑换：邮件 token GET 兑换 15 分钟 HttpOnly 会话 cookie 后重定向去 token，POST 只认会话。
- 确认锁原子消费：add_option 抢锁，过期接管与释放均 $wpdb 条件删除匹配 owner 值，防误删新锁。
- shopify-apply 备份逐条 ID/handle/正文校验；迁移统计分 PCCC迁移/OTP清理/恢复数。
- 剩余仅代码外：库存、网关ID、DDP履约、系统Cron、分类404、线上核对、HPOS实测。

## 2026-12-31 第17轮收尾（基准 919091f1）
- 重复 meta 清理：每次 $wpdb->delete() 查返回值，失败/0 行即 error_log 记录并 500 停止，不创建 session。
- $wpdb->get_results() 失败（false 或 last_error）同样记录并停止，不误判为正常兑换。
- 锁竞态边界（明确记录，不虚报原子）：确认锁为应用层租约锁（add_option 抢锁+owner 条件删除+fencing 复核），
  最后一次 owner 检查与 $order->save() 之间仍有时间窗口，锁过期被接管的极端交错不能靠源码证明绝不发生；
  这不是数据库事务级严格原子消费。实际风险受 300 秒租约与单买家确认场景限制，正式站并发实测属代码外验收。
- 未验证项如实标记：本机无 php，php -l 待 VM；HPOS 开/关、并发 POST、GET 预取均未实测，无 CI 记录。

## 2026-12-31 第18轮最后整改（基准 4d994525）
- 说明：上文早期段落（如剩余阻断第7项 Token URL 暴露待加固）为历史状态，已被第13–18轮短期兑换改造取代，以本节为准。
- Token 轮换后失败恢复：轮换成功后任一步失败（重复 meta 查询/删除、无保留行、订单重读 false、修复保存失败、重读 hash 不一致、session 创建失败）统一走补偿恢复——条件更新把新 hash 恢复为旧 hash（仅匹配新 hash 的行），原邮件链接可重试；补偿也失败则删 token hash 与 sent-at 标记、重新生成 token 并重发确认邮件，提示用最新链接；重发未成功（如邮箱/PCCC 不可用）如实提示联系店铺，不虚报已发送。不再留下旧 token 失效、session 不存在、无法重试的状态。
- 订单重读验证：wc_get_order() false 立即停止不建 session；hash 不一致时修复保存查返回值，保存后清缓存再重读验证，一致才继续。
- Session 创建：add_option() 查返回值，失败不设 cookie、不跳转，走补偿恢复。
- 保留：GET 只展示、POST 条件兑换、HPOS/传统分支、重复 meta 清理、缓存失效；未改 AES/OTP/迁移/Shopify/网关。
- 未验证如实标记：本机无 php，php -l 待 VM；HPOS 开/关、重复 meta、DB 失败恢复、并发 POST、GET 预取、session 创建失败均未实测，无 CI 记录，属正式站验收。

## 2026-12-31 第19轮两个 P1（基准 d73a6b5）
- 补偿重发可靠保存：lyf_pccc_send_confirm 改为先保存 token hash+过期并清缓存回读验证一致、再 wp_mail；hash 保存失败或回读不一致不发邮件。邮件发出后保存 sent-at 查返回值，失败在新鲜订单对象上重试一次，再清缓存回读验证 sent-at 与 hash 均落库才返回 true。补偿闭包中恢复订单 save() 失败立即停止重发（不再继续发邮件）；重发成功与否以 send_confirm 返回值加数据库回读状态判定，不看内存对象 meta。买家不会再收到数据库没存 hash 的链接，也不会被虚报新邮件已发送。
- 最终确认保存验证：最终 POST 查 $order->save() 返回值，保存后清缓存回读验证 pccc_confirmed 与 _pccc_confirmed 均为 yes 且 token hash 已清除，全部通过才删 session、清 cookie、返回成功。保存或回读验证失败保留 session 与 cookie（只释放自己的锁）返回 500 可重试，不再出现买家看到 Confirmed 而数据库没记录。持有效 session 重试已确认订单返回 Already confirmed（幂等，需 session 记录匹配订单，单凭订单号不泄露状态）。
- 锁边界不变：仍为应用层租约锁，非数据库事务级严格原子，如实记录不虚报。
- 未改 AES/OTP 清理逻辑/迁移统计/Shopify/网关；未部署正式站。
- 未验证如实标记：本机无 php，php -l 待 VM；HPOS 开/关、DB 失败恢复、补偿重发、最终确认保存失败、并发 POST、GET 预取均未实测，无 CI 记录，属正式站验收。

## 2026-12-31 第20轮 sent-at 持久化边界（基准 8d7270a）
- 问题：邮件已发送但 sent-at 保存及重试均失败时，函数返回 false 且数据库无发送标记；后续重复 Hook（checkout/Store API/thankyou）只看 sent-at 守卫，会重新生成 token 覆盖 hash，使买家已收到的链接失效。
- 修复：lyf_pccc_send_confirm 在 sent-at 守卫后增加存活 hash 守卫——`_pccc_confirm_token_hash` 存在且 `_pccc_confirm_expires` 未过期时直接 return false，不重新生成、不覆盖。hash 在 wp_mail 前已落库，无 sent-at 的存活 hash 视为可能已发送，宁可不重发也不杀已发链接。
- 不受影响路径：hash 不存在或已过期（过期含 expires 缺失，与确认流程 !$exp 判过期口径一致）仍可生成新 token；补偿恢复重发先 delete hash+sent-at 并保存成功才调用 send_confirm，守卫不阻断显式重发。全仓 token 生成点仅 send_confirm 一处。
- 锁边界不变：应用层租约锁，非数据库事务级严格原子，如实记录不虚报。
- 未改 AES/OTP 清理逻辑/迁移统计/Shopify/网关；未部署正式站。
- 未验证如实标记：本机无 php，php -l 待 VM；sent-at 持久化失败注入、重复 Hook、HPOS 开/关、并发 POST、GET 预取均未实测，无 CI 记录，属正式站验收。

## 2026-12-31 第21轮邮件发送状态管理（基准 dbe8af42）
- 问题：第20轮存活 hash 守卫解决了已发链接被覆盖，但 wp_mail 返回 false 或发前回读失败时，数据库仍留存活 hash，后续 Hook 被守卫拦截、永不自动重发。
- 修复：新增发送状态 meta `_pccc_confirm_email_state` 四态区分——pending（hash 已保存、发送结果未知：wp_mail 中途崩溃或已发但 sent-at/state 持久化失败，禁止重新生成，保护可能已发链接）；failed（wp_mail 返回 false 或发前回读失败，链接可证未送达，持久化标记后后续 Hook 可安全重新生成 token 并重发）；sent（wp_mail 成功且 state+sent-at 一同保存、清缓存回读验证通过）；无 state 的存量存活 hash 按 pending/未知处理，保留第20轮守卫。
- 细节：生成 token 时 state=pending 与 hash 同次保存；wp_mail 失败或发前回读不一致时标记 failed（失败对象重试一次），标记也无法持久化时状态停留 pending、守卫继续保护不杀链接（保守）；补偿重发清 hash+sent-at 时一并清 state，显式重发不受阻断。
- 锁边界不变：应用层租约锁，非数据库事务级严格原子，如实记录不虚报。
- 未改 AES/OTP 清理逻辑/迁移统计/Shopify/网关；未部署正式站。
- 未验证如实标记：本机无 php，php -l 待 VM；wp_mail 失败注入、状态标记持久化失败、重复 Hook、HPOS 开/关、并发 POST、GET 预取均未实测，无 CI 记录，属正式站验收。

## 2026-12-31 第22轮发送并发与不确定性（基准 3799e3d）
- 推送前整条发送+确认链失败分支全过（tan 2026-12-31 定：每次整改全过一遍，相邻问题一次修完）。
- 订单级发送原子 claim：lyf_pccc_send_confirm 改为 claim 包装层——add_option 原子抢锁（lyf_pccc_send_claim_<order_id>，owner 随机值+时间戳），过期（>300s）接管与释放均用 $wpdb 条件删除精确匹配 owner 值，旧发送者删不掉新 owner 的 claim；claim 覆盖读状态→生成→落库→wp_mail→落状态全链，finally 所有出口释放，异常 catch 后记日志返回 false 不 fatal 结账。抢不到 claim 的 Hook 立即返回 false，不再出现两个 Hook 同读 failed、各生成 token、各发一封、只剩一个 hash 有效。claim 内清缓存重读订单，守卫按数据库状态判断，不用调用方可能过期的订单对象。wp_mail 前 fencing 复核 claim 归属，丢失则不发信。
- wp_mail 返回 false 按结果未知处理：新增 unknown 状态——邮件服务器可能已接收、只是发送端没拿到确认，false 不能证明未送达。unknown 与 pending 同等保护存活 hash，禁止重新生成覆盖可能已送达的链接；恢复路径为 hash 过期或显式补偿重发（先清 hash+state+sent-at）。
- failed 收窄为确定未送达：仅发信前失败（hash 保存失败、发前回读不一致、claim 在 wp_mail 前丢失）才标 failed 允许后续 Hook 重新生成；且状态标记统一走 hash 守卫的 lyf_mark_state（存的 hash 必须是本次尝试自己的才标，保存查返回值、清缓存回读验证 state+hash），不再往别的尝试的 token 上盖 failed 授权覆盖其链接。标记落不了库时状态停留 pending，守卫继续保护。
- 全链相邻修复：已确认订单不再发确认邮件（pccc_confirmed=yes 守卫）；发前回读同时验证 state=pending；sent 重试只在新鲜对象 hash 与本次一致时才盖 sent；补偿重发成功判定改看数据库状态（sent-at 已被清过，落库的 sent-at+state=sent+hash 即证明清后发送成功，不论 claim 赢家是本调用还是并发 Hook），不再误报联系店铺。
- 确认链复核无新改动：GET 不消费、POST 条件兑换、重复 meta 清理查返回值、补偿恢复、session 创建检查、最终确认保存+回读验证、确认锁 owner 条件删除均保留；确认锁与发送 claim 均为应用层租约锁，非数据库事务级严格原子，如实记录不虚报。claim 租约 300s 内正常发送远用不完，极端超时接管后旧发送者 wp_mail 前 fencing 拦截、释放条件删除不误删。
- 未改 AES/OTP/迁移/Shopify/网关；未部署正式站。
- 未验证如实标记：本机无 php，php -l 待 VM；并发 Hook claim、wp_mail false 结果未知、状态标记持久化失败、claim 过期接管、HPOS 开/关、并发 POST、GET 预取均未实测，无 CI 记录，属正式站验收。剩余仍是代码外阻断（库存、网关 ID、DDP 履约、系统 Cron、分类 404、HPOS 实测等）。

## 2026-12-31 第23轮发信后 claim fencing（基准 8a20cd37）
- 推送前整条发送+确认链失败分支全过（tan 定：每次全部过一遍，相邻分支一次修完）。
- 问题：发送 claim 只有 wp_mail 前 fencing；wp_mail 超过 300s 租约被接管后，旧发送者仍用发信前 $order 对象写 sent/sent-at，可能覆盖新 owner 的 token hash/state；重试保存未查返回值。
- 修复：wp_mail 返回后立即查 claim owner，丢失则不写任何状态（不标 failed，邮件可能已送达，pending+存活 hash 守卫继续保护链接，恢复靠新 owner/补偿/过期）；sent 写入改走清缓存新鲜对象，写前双查 claim 归属+存储 hash 与本次一致，保存查返回值，重试同查同验；wp_mail false 路径同样受保护（mark_state 无 claim 不写，停留 pending）。
- 全链相邻修复：mark_state 统一加 claim fencing（无 claim 不写任何状态，含发信前 claim 丢失不再盖 failed）；token 落库前加 claim 复核，丢失则什么都不写；failed 语义收窄为持 claim 时的发信前确定未送达。
- 确认链复核无新改动：GET 不消费、POST 条件兑换、补偿恢复、session 检查、最终确认保存+回读验证、确认锁均保留。残余边界如实记录：claim 检查与 save 非同一 DB 事务，接管恰落在最终检查与 save 之间源码层不能完全排除，回读验证判定落库状态；发送 claim 与确认锁均为应用层租约锁，非事务级严格原子，不虚报。
- 未改 AES/OTP/迁移/Shopify/网关；未部署正式站。
- 未验证如实标记：本机无 php，php -l 待 VM；claim 过期接管、wp_mail 超时、并发 Hook、HPOS 开/关、并发 POST、GET 预取均未实测，无 CI 记录，属正式站验收。剩余仍是代码外阻断（库存、网关 ID、DDP 履约、系统 Cron、分类 404、HPOS 实测等）。
