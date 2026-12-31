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
