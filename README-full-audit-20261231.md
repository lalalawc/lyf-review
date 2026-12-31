# 全仓自查报告 2026-12-31（基准 f7602348）

查了全部 18 个文件（6 PHP 根目录、2 Shopify py、6 wp、3 README、.gitattributes）。

## 发现并已改（4 项）
1. 旧版 lyf-pccc-confirm-20261227.php 含 GET 即确认+明文写入+与新版重复函数 lyf_pccc_send_confirm/lyf_pccc_status_text，同载致命错误。已加 DEPRECATED 守卫 return，禁止部署。
2. DDP 无条件宣称（notice/shopify-apply/wp-ddp 三处）与超150美元买家承担冲突。已改中性口径：150以下无额外关税、超过可能买家承担，不再宣称 DDP 税费全包。货代书面确认后可恢复。
3. 网关白名单缺真实 PayPal ID ppcp-gateway/ppcp-card-button-gateway，KR/JP/US 会把唯一可用网关过滤掉。已补入三区。
4. 全仓 grep 复核：新版无明文 update_meta_data 写入、无 $wpdb 直查、无硬编码密钥、$_GET/$_POST 均 sanitize+unslash、后台输出掩码。

## 查过无问题
加密 AES-256-GCM+返回值拦截、Store API 单入口、token 原子锁 owner fencing、OTP 分页补跑、价格三语固定价防混币种、sale_price 清空无划线价、HPOS 订单列双钩子、Polylang 严格语言判断。

## 剩余不能代码改（5 项）
1. 三语库存共享：架构问题，需中央库存方案+并发测试，开卖前做。
2. UseePay/KOMOJU 网关真实 ID：通道未开通，开通后核对替换占位 ID。
3. DDP 真实履约：等货代书面确认。
4. 韩文分类 404：需正式站现场查 term/slug/rewrite，仓库无路由代码。
5. 系统 Cron 准时清理：部署时 VM crontab 触发，仓库已分页补跑兜底。
Shopify 韩文一致性：核心文案已同源 DDP/PCCC 块，逐款 diff 待正式图定稿后做。

未部署正式站。部署前 VM php -l + 真实测试订单验数据库无明文。
