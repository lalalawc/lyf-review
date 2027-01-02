<?php
// WP: 통관 안내 + PCCC 통관 안내突出 (idempotent)
// 실행: cd /var/www/wp-test && wp db export ~/wp-backups/ddp-pccc/db.sql && wp eval-file wp-ddp-pccc.php
// GPT 629e78f #17: 草稿不擅自 publish。pccc-guide 已存在为草稿时只更新正文、
//   保持原状态; 不存在时默认建草稿。显式确认发布: wp eval-file wp-ddp-pccc.php -- --publish-draft
//   其余产品/页面只改 post_content, 不动 post_status。
// GPT 629e78f #23: PCCC 续期文案统一中性口径(生日±30天续期、逾期可能注销),
//   与 shopify-pages-source.py / fix-content.php 归一化文案一致。
// 注意: 必须在 grok-fix 的 wp-sync.php 之后跑 (那个会覆盖产品描述/PCCC页), 本脚本幂等可重跑
$block = '<div id="ddp-pccc-highlight" style="background:#FFF7E8;border:1px solid #F0D9A8;border-radius:12px;padding:16px 18px;margin:0 0 20px;">'
 . '<p style="font-size:15px;line-height:1.7;color:#2e2a24;margin:0 0 8px;"><strong>배송·통관 안내</strong><br>표시 가격 기준으로 배송되며, 미화 150달러 이하 주문은 별도 관세 없이 받으실 수 있습니다. 150달러를 초과하는 주문은 전체 금액(CIF 기준)에 관세·부가세가 부과될 수 있으며, 이 초과분은 결제 가격에 포함되지 않아 수령인이 부담하실 수 있습니다. 결제 전 주문 금액을 확인해 주세요.</p>'
 . '<p style="font-size:14px;line-height:1.8;color:#5c5147;margin:0 0 8px;"><strong>개인통관고유부호(PCCC) 입력 필수</strong> — 한국 주소 주문은 결제 시 P로 시작하는 13자리 PCCC가 필요합니다. 없으시면 <a href="/pccc-guide/"><strong>무료 발급 안내(약 1분)</strong></a>를 먼저 확인해 주세요. 성명·전화번호·수령 우편번호가 PCCC 등록 정보와 일치해야 통관이 지연되지 않습니다.</p>'
 . '<p style="font-size:13.5px;line-height:1.7;color:#5c5147;margin:0;">출고 1–2영업일 + 배송 5–10영업일 · ₩49,900 이상 무료배송</p></div>';

$lyf_fail = 0;
function lyf_prepend($id, $block, $label) {
  global $lyf_fail;
  $p = get_post($id);
  if (!$p) { echo "$label $id NOT FOUND\n"; $lyf_fail++; return; }
  if (strpos($p->post_content, 'ddp-pccc-highlight') !== false) { echo "$label $id skip (already)\n"; return; }
  // GPT审查修复: 标记被删但正文还在时不重复插入, 报人工核对
  if (strpos($p->post_content, 'DDP 배송') !== false) { echo "$label $id WARN 疑似突出块残留(无标记), 跳过待人工核对\n"; $lyf_fail++; return; }
  $bk_key = '_lyf_backup_'.time();
  update_post_meta($id, $bk_key, $p->post_content);
  if (function_exists('wp_cache_delete')) wp_cache_delete($id, 'post_meta');
  if ((string)get_post_meta($id, $bk_key, true) !== $p->post_content) {
    echo "$label $id FAIL backup meta not persisted, aborting this item\n"; $lyf_fail++; return;
  }
  $expected = $block . $p->post_content;
  $r = wp_update_post(['ID' => $id, 'post_content' => $expected], true);
  if (is_wp_error($r)) { echo "$label $id FAIL " . $r->get_error_message() . "\n"; $lyf_fail++; return; }
  clean_post_cache($id);
  $back = get_post($id);
  if (!$back || $back->post_content !== $expected) {
    echo "$label $id FAIL readback mismatch, rolling back\n";
    wp_update_post(['ID' => $id, 'post_content' => $p->post_content], true);
    clean_post_cache($id);
    if (get_post($id)->post_content !== $p->post_content) echo "$label $id ROLLBACK FAILED, backup meta $bk_key\n";
    $lyf_fail++; return;
  }
  echo "$label $id ok (status kept: {$p->post_status})\n";
}

// Korean products 10-14, shipping page 15, FAQ page 19
foreach ([10,11,12,13,14] as $id) lyf_prepend($id, $block, 'product');
lyf_prepend(15, $block, 'shipping-page');
lyf_prepend(19, $block, 'faq-page');

// PCCC guide page: create if missing (parent wp-sync may not have run yet), else prepend
$guide = $block
 . '<h2>개인통관고유부호(PCCC) 안내</h2>'
 . '<p>한국 주소로 배송받는 주문은 결제 시 개인통관고유부호(PCCC) 입력이 필수입니다. P로 시작하는 13자리 번호이며, 입력하지 않으면 결제가 진행되지 않습니다. 주민등록번호 대신 통관에만 사용하는 번호입니다.</p>'
 . '<h3>발급 방법 (무료, 약 1분)</h3><ol>'
 . '<li>한국 관세청 UNI-PASS(<a href="https://unipass.customs.go.kr" target="_blank" rel="noopener">unipass.customs.go.kr</a>) 또는 모바일 관세청 앱에 접속합니다.</li>'
 . '<li>본인 인증(휴대폰·공동인증서 등) 후 개인통관고유부호 발급을 신청합니다.</li>'
 . '<li>발급된 P로 시작하는 13자리 번호를 주문 시 정확히 입력해 주세요.</li></ol>'
 . '<h3>꼭 확인해 주세요</h3><ul>'
 . '<li>주문자 성명·전화번호·수령 우편번호가 PCCC 등록 정보와 일치해야 통관이 원활합니다. 정보가 다르면 통관이 지연될 수 있습니다.</li>'
 . '<li>개인통관고유부호(PCCC)가 없는 외국인 수령인은 여권번호를 입력해 주세요. 결제 단계에서는 입력값의 형식만 확인하며, 실제 통관 시에는 세관이 본인 정보와 대조해 확인하므로 정보가 다르면 통관이 지연될 수 있습니다.</li>'
 . '<li>PCCC는 매년 본인 생일 전후 30일 이내에 갱신해 주세요. 갱신 기간이 지나면 PCCC가 해지될 수 있으니, 주문 전에 유효한지 확인해 주세요.</li>'
 . '<li>갱신·정보 변경 후에는 관세청이 이메일로 보내는 일회성 인증번호 입력이 필요할 수 있습니다.</li>'
 . '<li>PCCC는 통관 용도로만 사용되며, 마케팅에 사용하지 않습니다.</li></ul>'
 . '<p>문의: support@littleyellowflower.com (평일 10:00–18:00 KST, 영업일 이내 답변)</p>';
$publish_draft = isset($args) && is_array($args) && in_array('--publish-draft', $args, true);
$exist = get_page_by_path('pccc-guide', OBJECT, 'page');
// get_page_by_path only finds published by default in some configs; also
// look up drafts explicitly so a draft is never duplicated/published.
if (!$exist) {
  $found = get_posts(['post_type' => 'page', 'name' => 'pccc-guide',
    'post_status' => ['publish', 'draft', 'private', 'pending'], 'posts_per_page' => 1]);
  $exist = $found ? $found[0] : null;
}
if ($exist) {
  lyf_prepend($exist->ID, $block, 'pccc-guide');
  if ($exist->post_status !== 'publish') {
    if ($publish_draft) {
      $r = wp_update_post(['ID' => $exist->ID, 'post_status' => 'publish'], true);
      if (is_wp_error($r) || get_post_status($exist->ID) !== 'publish') {
        echo "pccc-guide FAIL publish-draft\n"; $lyf_fail++;
      } else echo "pccc-guide published (--publish-draft confirmed)\n";
    } else {
      echo "pccc-guide kept as {$exist->post_status} (not published; re-run with -- --publish-draft to publish)\n";
    }
  }
} else {
  $status = $publish_draft ? 'publish' : 'draft';
  $id = wp_insert_post(['post_type' => 'page', 'post_title' => '개인통관고유부호(PCCC) 안내',
    'post_name' => 'pccc-guide', 'post_content' => $guide, 'post_status' => $status], true);
  if (is_wp_error($id)) { echo 'pccc-guide FAIL create ' . $id->get_error_message() . "\n"; $lyf_fail++; }
  else echo "pccc-guide created $id as $status" . ($publish_draft ? ' (--publish-draft confirmed)' : ' (publish later or re-run with -- --publish-draft)') . "\n";
}

// GPT审查修复(2026-12-30): 不再设 WooCommerce demo store 全站条(会出现在日/英页)。
// 通知条由 mu-plugin lyf-notice.php 负责, 仅韩文页显示(2026-12-30 已上线验证)。
echo "store notice: skipped (lyf-notice.php ko-only)\n";
echo $lyf_fail ? "done WITH $lyf_fail FAILURES\n" : "done\n";
if ($lyf_fail) exit(1);
