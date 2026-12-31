# 正式站部署包 v2 2026-12-31（P0+P1 本地修复，未部署线上）

基线：`deploy-20261231/`（已于 2026-12-31 19:58 部署正式站，密钥已在 wp-config）。
本包只改本地代码，**未部署线上**；部署由父代理经浏览器终端在首尔 VM 执行。
本机无 php，`php -l` 未在本机跑（仅括号配平+grep+模拟 deploy 测试），
VM 上 deploy.sh 会对源文件、暂存文件、部署后文件各跑一遍 `php -l`。

## 文件清单 mu-plugins/（5 个，部署名映射）
- lyf-pccc-crypto.php → 同名（389→638 行）
- lyf-pccc-confirm.php → 同名（604→616 行）
- lyf-notice.php → 同名（12→19 行）
- lyf-fix-20261227.php → lyf-fix.php（751→851 行）
- lyf-store-custom-20261227.php → lyf-store-custom.php（914→974 行）
- deploy.sh（重写）、本 README、SHA256SUMS（deploy.sh 部署时自动校验）

## 本轮修复
### P0-1 Store API 明文 PCCC
- crypto 新增单一键表：订单 `_billing_pccc`/`_wc_billing/lyf/pccc`/`_wc_shipping/lyf/pccc`，
  customer 另加 `billing_pccc`/`billing_lyf/pccc`/`shipping_lyf/pccc`；
  `lyf_purge_plaintext_pccc_meta()` 删订单+customer，`lyf_store_pccc_encrypted()` 改走它。
- store-custom Store API 处理全程 try/finally：成功/非KR/格式错/缺失/加密失败
  都在 finally 删 `_wc_*` 明文（订单+customer）并 `save_meta_data()` 落盘后才抛错。
- 经典结账、checkout_update_customer、update_user_meta 同步删 `_wc_*` 键。
- 迁移/重试/残留扫描/每日清理规则全部加 `_wc_billing/lyf/pccc`、`_wc_shipping/lyf/pccc`
  （清理保留期同 `_billing_pccc` 180 天，迁移是即时路径）；残留扫描另查 usermeta；
  迁移遇多份不一致明文不猜不删、记 failed；customer 明文全量清（`LYF_ALLOW_SAVE_PCCC_TO_USERMETA`
  为 true 时只清 Store API 键、保留 legacy billing_pccc usermeta 且残留扫描同步豁免）。
### P0-2 历史迁移自动挂载
- init/admin_init 在进度未 done 时排一次性 cron `lyf_pccc_migration_cron`；
  runner 每批 100、 clean 批 5 分钟续跑、failed 先重试、失败/无密钥写
  `lyf_pccc_migration_alert` option + error_log + 后台红色告警（manage_woocommerce）
  并每小时重试，不再静默停摆。
- 每日 `lyf_pccc_residual_scan`：done 后再现明文自动重置 done、告警、重排迁移。
- WP-CLI：`wp lyf-pccc status|migrate` 手动核查。
### P0-3 deploy.sh
- 部署前备份 mu-plugins+wp-config 到 `~/backups-deploy-<ts>/`（web 根外）；
  旧 `lyf-*.php`（非保留 5 名）与全部 `*.bak*` **移出** mu-plugins 到备份
  `mu-plugins-removed/`（不删除）；新文件先暂存子目录 lint 再同目录 rename 安装。
- 生成 `$BK/rollback.sh`：先删新部署 5 文件、再恢复部署前 mu-plugins；
  wp-config 默认不恢复（防丢密钥孤儿加密 PCCC），需恢复手动用备份并确认无新密钥订单。
- curl 首页须 200、shop/pccc-guide/cart/checkout 须 2xx/3xx（带缓存绕过参数），
  任一失败退出非 0 并打印回滚命令；php -l 任一失败同样非 0（ERR trap 打印回滚）。
- 密钥：wp-config 已有 `LYF_PCCC_KEY` 定义则只校验 base64 32 字节、**不改动**；
  无密钥才生成，经环境变量传 python（不经命令行参数/ps），无 stop-editing 标记拒绝写入，
  备份文件 umask 077+600。另校验 siteurl（有 wp-cli 时）、SHA256SUMS。
### P1-5 / P1-6 / P2
- P1-5：Store API 格式无效、缺失 PCCC 在 RouteException 类不存在时改抛 Exception，
  fail-closed（与加密失败路径一致），不再静默建单。
- P1-6：confirm 结账校验改用 `lyf_get_posted_shipping_country()`（看
  `ship_to_different_address`），无该函数时内联同逻辑，国家判断与主插件一致。
- P2：confirm 后台 PCCC 状态三处输出加 `manage_woocommerce` 权限校验；
  notice 加 ABSPATH 守卫+插件头。
### 前台代码层
- 尺寸 Array：`get_dimensions(false)` 返回数组，旧代码 esc_html(数组) 打出字面 "Array"；
  改为 length/width/height 非空拼接 + 尺寸单位，全空回落「추후 업데이트 예정」；
  重量补重量单位。出处 lyf-fix 产品长文区（原 727-738 行）。
- 水洗矛盾统一干布：韩/日/英护理文案由「温水冲洗」改为干软布擦拭、勿浸泡勿水洗。
- 重复 DDP/PCCC 块去重：lyf-fix 新增 the_content/woocommerce_short_description 过滤器，
  singular 页请求内只留第一块 `id="ddp-pccc-highlight"`、后续（含短描述+长描述跨字段）删除，
  归档页只在单条内容内去重；DB 正文不动（永久清理见下方可选命令）。
- DDP 文案换中性 150 美元句（韩/日/英）：过滤器把无条件 DDP/含税宣称替换为
  「150 美元以下列表通关无单独关税（品目而异）· 超过关税/VAT 可能收件人承担」三语版；
  notice 韩文条同步中性句。无货代书面确认前不作 DDP 承诺。
- 横幅漏出库段补：lyf-fix 顶栏三语补「出库 1–2 工作日 · 配送 5–12 工作日」，
  页脚 trust 三语同步（hero trust 原已有出库段）。

## VM 执行命令清单（父代理/浏览器终端，逐条跑、看输出再继续）
```bash
# 0) 上传本包到 VM 后（路径按实际上传位置改），先核对清单与哈希
ls -la ~/deploy-20261231-v2 ~/deploy-20261231-v2/mu-plugins
cd ~/deploy-20261231-v2 && sha256sum -c SHA256SUMS
# 1) 部署前现状（旧 lyf 文件/.bak 清单，deploy.sh 会移出，先留证）
ls -la /var/www/wp-test/wp-content/mu-plugins/
grep -c "LYF_PCCC_KEY" /var/www/wp-test/wp-config.php   # 只看计数，不打印密钥值
# 2) 部署（备份→lint→密钥校验不动→移旧文件→安装→curl；失败非0并打印回滚）
bash ~/deploy-20261231-v2/deploy.sh ~/deploy-20261231-v2; echo "exit=$?"
# 3) 迁移/残留核查（自动 cron 已挂载；手动立即跑一轮并看结果）
cd /var/www/wp-test && wp lyf-pccc status
wp lyf-pccc migrate
wp lyf-pccc status    # 期望 residual_plaintext=no、progress done=true、alert 为空
# 4) 明文键残留直查（期望全部 0；表名按 HPOS/legacy 实际二选一核对）
wp db query "SELECT meta_key, COUNT(*) c FROM wp_wc_orders_meta WHERE meta_key IN ('_billing_pccc','_wc_billing/lyf/pccc','_wc_shipping/lyf/pccc','_billing_customs_auth') GROUP BY meta_key"
wp db query "SELECT meta_key, COUNT(*) c FROM wp_usermeta WHERE meta_key IN ('_billing_pccc','billing_pccc','_wc_billing/lyf/pccc','_wc_shipping/lyf/pccc','billing_lyf/pccc','shipping_lyf/pccc') GROUP BY meta_key"
# 5) 前台验证（韩文首页通知条一次且含出库段；产品页无 Array、无重复突出块；日/英页无韩文条）
curl -s https://store.littleyellowflower.com/ | grep -o "lyf-notice" | wc -l
curl -s https://store.littleyellowflower.com/ | grep -o "1–2영업일 이내 출고" | wc -l
# 产品页 URL 按实际 slug 替换：
curl -s <产品页URL> | grep -c "ddp-pccc-highlight"   # 期望 1
curl -s <产品页URL> | grep -o "크기: [^<]*" | head -1 # 期望尺寸数字或 — (추후 업데이트 예정)，不是 Array
# 6) 结账验证（真实 PCCC 才下测试单，无则停，不编假码）
#    经典+区块各一单后重跑第 4 步直查，确认 _wc_* 明文 0、后台只显掩码
```
回滚（任一步出问题）：`bash ~/backups-deploy-<ts>/rollback.sh`（ts 见 deploy 输出），
回滚后重跑第 5 步 curl 确认首页 200；wp-config 不自动恢复（见上）。

## 可选：DB 正文永久去重（渲染层已去重，此为根治，先备份再跑）
```bash
cd /var/www/wp-test && wp db export ~/wp-backups/pre-ddp-dedup-$(date +%Y%m%d-%H%M%S).sql
wp db query "SELECT ID, post_title, (LENGTH(post_content)-LENGTH(REPLACE(post_content,'ddp-pccc-highlight','')))/LENGTH('ddp-pccc-highlight') AS blocks FROM wp_posts WHERE post_content LIKE '%ddp-pccc-highlight%'"
# blocks>1 的帖子人工在后台删重复块，或写一次性 wp eval 脚本按 id 正则只留第一块后逐篇核对；勿盲跑全站替换。
```

## 未做/风险
- 未部署线上、未 SSH、未动 wp-config 密钥；线上旧 lyf 文件清单未实查（deploy 时移出并留备份）。
- 本机无 php：语法靠括号配平/grep/模拟测试，VM php -l 为准；模拟测试用 stub php/curl，
  不证明 WP 运行时行为（Store API 字段落 meta 时机、HPOS 表名须线上实测）。
- P0-5 三语库存不共享、P0-6 staging 旧逻辑、P1-1~P1-4/P1-7~P1-11 不在本轮范围，未改。
- DDP 中性句为文案口径，不等于货代已确认通关/税费承担；开卖前仍须货代书面确认。
