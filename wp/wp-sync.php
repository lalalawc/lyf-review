<?php
// WP 동기화: PCCC 안내 + 촉감 비교 페이지 생성, 한국어 상품 설명을 Shopify와 통일, FAQ/배송 페이지에 링크 추가
// 실행: cd /var/www/wp-test && wp eval-file wp-sync.php  (wp-ko-descriptions.json 같은 폴더)
// 먼저 백업: wp db export ~/wp-backups/grok-fix/db.sql
// GPT审查修复(2026-12-30): 默认不覆盖人工编辑。冲突时跳过并报告; 确认覆盖须 LYF_FORCE=1。
// 覆盖前旧内容存 postmeta _lyf_backup_<ts>, 同步后存内容哈希 _lyf_sync_hash 供下次比对。
$force = getenv('LYF_FORCE') === '1';
$fail = 0; $skip = 0; $done = 0;
function lyf_guarded_update($id, $new, $label, $force, &$fail, &$skip, &$done) {
  $old = get_post($id);
  if (!$old) { echo "$label $id NOT FOUND\n"; $fail++; return; }
  if ($old->post_content === $new) { echo "$label $id skip (unchanged)\n"; $skip++; return; }
  $last = get_post_meta($id, '_lyf_sync_hash', true);
  if (!$force && $last && md5($old->post_content) !== $last) {
    echo "$label $id CONFLICT: 内容在上次同步后被人工改过, 已跳过 (确认覆盖: LYF_FORCE=1)\n"; $skip++; return;
  }
  if (!$force && !$last && trim($old->post_content) !== '') {
    echo "$label $id CONFLICT: 无同步记录且已有内容, 已跳过 (确认覆盖: LYF_FORCE=1)\n"; $skip++; return;
  }
  update_post_meta($id, '_lyf_backup_'.time(), $old->post_content);
  $r = wp_update_post(['ID'=>$id, 'post_content'=>$new], true);
  if (is_wp_error($r)) { echo "$label $id FAIL ".$r->get_error_message()."\n"; $fail++; return; }
  update_post_meta($id, '_lyf_sync_hash', md5($new));
  echo "$label $id ok (旧内容已备份 postmeta)\n"; $done++;
}
// GPT二审修复: 执行前检查全部依赖文件, 缺任一/为空/JSON无效立即中止, 不做任何更新
$deps = ['wp-ko-descriptions.json', 'pccc-guide.html', 'tactile-guide.html'];
foreach ($deps as $dep) {
  $f = __DIR__.'/'.$dep;
  if (!is_readable($f) || filesize($f) === 0) { echo "FAIL 依赖文件缺失或为空: $dep, 已中止未更新\n"; return; }
}
$desc = json_decode(file_get_contents(__DIR__.'/wp-ko-descriptions.json'), true);
if (!is_array($desc) || !$desc) { echo "FAIL wp-ko-descriptions.json 不是有效 JSON, 已中止未更新\n"; return; }
foreach (array_keys($desc) as $id) {
  if (!in_array((int)$id, [10,11,12,13,14], true)) { echo "FAIL 描述含白名单外产品 ID $id, 已中止未更新\n"; return; }
}
foreach ($desc as $id => $html) lyf_guarded_update((int)$id, $html, 'product', $force, $fail, $skip, $done);
$pages = [
 ['개인통관고유부호(PCCC) 안내','pccc-guide', file_get_contents(__DIR__.'/pccc-guide.html')],
 ['촉감 비교 가이드','tactile-guide', file_get_contents(__DIR__.'/tactile-guide.html')],
];
foreach ($pages as [$title,$slug,$body]) {
  if ($body === false) { echo "page $slug FAIL 缺源文件\n"; $fail++; continue; }
  $exist = get_page_by_path($slug);
  if ($exist) { lyf_guarded_update($exist->ID, $body, "page $slug", $force, $fail, $skip, $done);
    if (get_post_status($exist->ID) !== 'publish') wp_update_post(['ID'=>$exist->ID,'post_status'=>'publish']); }
  else { $id = wp_insert_post(['post_type'=>'page','post_title'=>$title,'post_name'=>$slug,'post_content'=>$body,'post_status'=>'publish'], true);
    if (is_wp_error($id)) { echo "page $slug FAIL ".$id->get_error_message()."\n"; $fail++; }
    else { update_post_meta($id,'_lyf_sync_hash',md5($body)); echo "page $slug created $id\n"; $done++; } }
}
foreach ([19=>'<p>자세한 안내는 <a href="/pccc-guide/">개인통관고유부호(PCCC) 안내</a>와 <a href="/tactile-guide/">촉감 비교 가이드</a>를 참고해 주세요.</p>',
          15=>'<p>PCCC 발급·갱신 방법은 <a href="/pccc-guide/">개인통관고유부호(PCCC) 안내</a>를 참고해 주세요.</p>'] as $id=>$add) {
  $p = get_post($id);
  if ($p && strpos($p->post_content,'pccc-guide')===false) {
    wp_update_post(['ID'=>$id,'post_content'=>$p->post_content.$add]); echo "link added to $id\n";
  } else echo "link skip $id\n";
}
echo "done ok=$done skip=$skip fail=$fail".($fail?"  <-- 有失败,勿当成功":"")."\n";
