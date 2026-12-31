> 状态更新 2026-12-31：本文为第五轮历史记录，已被后续整改取代。加密已集成两条结账路径、失败拦截下单，confirm/notice 源码已入包，最新状态见 README-full-audit-20261231.md。勿按本文集成点/剩余风险操作。

# P0 修复说明（GPT 第五轮，2026-12-31）

## 状态
- 未部署正式站，未推 GitHub，未动 Shopify。等 tan 确认。
- 克隆内容触发执行风险检查，未直接编辑克隆仓库代码；修复以独立文件
  `lyf-pccc-crypto.php` 交付，部署时作为 mu-plugin 或并入
  lyf-store-custom，并按下面集成点改旧文件两处明文写入。
- 本机无 php，`php -l` 未能执行（括号配平检查通过）；部署前须在
  首尔 VM 上 `php -l` 通过再启用。

## 改了什么
新文件 lyf-pccc-crypto.php（228 行）：
1. AES-256-GCM 加密：密钥 wp-config 常量 LYF_PCCC_KEY（base64 的
   32 字节），存 `_billing_pccc_enc`（v1:iv|tag|cipher），掩码存
   `_billing_pccc_mask`。密钥缺失/无效时不存明文，只存掩码+
   `_lyf_pccc_key_missing` 标记并加订单备注。
2. 后台订单页只显示掩码（P1*********34 形式），OTP 只显示
   “已加密存储+过期时间”，不显示明文。
3. OTP 加密存 `_billing_customs_auth_enc` + 过期时间戳，15 分钟
   过期；5 分钟 cron 扫过期即删；pccc_confirmed=yes 时即时清除
   OTP 全部 meta。`lyf_purge_customs_auth()` 供确认流程直接调用。
4. 历史迁移 `lyf_migrate_plaintext_customs_meta($limit)`：加密后
   解密回验一致才删明文，失败保留原明文并计数；历史 OTP 直接
   清除不迁移；无密钥拒绝迁移。

## 集成点（部署时改旧文件，备份后）
- lyf-store-custom 经典结账存单处：`update_meta_data('_billing_pccc', $pccc)`
  改 `lyf_store_pccc_encrypted($order, $pccc)`；
  `_billing_customs_auth` 同理改 `lyf_store_customs_auth_encrypted()`。
- Store API 存单处同样替换两处。
- 旧后台明文显示段删除（新文件已提供掩码显示，优先级 20）。
- 旧 30/180 天清理保留作兜底，但 OTP 保留期改 15 分钟口径以新
  cron 为准；PCCC 加密后 180 天清理对象改 `_billing_pccc_enc`。
- wp-config.php 加 LYF_PCCC_KEY，密钥单独保管，丢失则加密 PCCC
  不可恢复（掩码仍在）。

## 验收测试步骤（测试订单，勿用真实 PCCC 刷单）
1. VM `php -l lyf-pccc-crypto.php` 无语法错误。
2. 不设 LYF_PCCC_KEY 下 KR 测试单：数据库无 `_billing_pccc`
   明文，只有掩码和 key_missing 标记，订单备注有提示。
3. 设密钥后下单：只有 `_billing_pccc_enc`（v1: 开头），后台
   显示掩码，邮件掩码，导出无明文。
4. OTP：下单后 15 分钟内 meta 存在（加密），过期 cron 后消失；
   模拟 pccc_confirmed=yes 后 OTP 立即消失。
5. 迁移：造一单旧明文 meta，跑迁移函数，验 migrated=1、明文
   删除、解密值与原值一致；改错密钥跑迁移应 failed 且明文保留。
6. 回归：非 KR 订单不存任何 PCCC/OTP meta；经典结账 PCCC
   必填与格式校验不变。

## 剩余风险
- 正式站 lyf-pccc-confirm.php / lyf-notice.php 源码仍未入审查包
  （P1-01/02 BLOCKED），须导出后 GPT 复审。
- 密钥管理：轮换未实现，轮换需双密钥过渡；密钥进备份即失效。
- 三语库存、网关 ID、DDP 口径、分类 404、划线价、韩文一致性
  未在本轮处理，按互审顺序后续闭环。
- 新文件未在 WP 环境实测，钩子名与 HPOS 兼容性待 VM 验证。
