<?php
// WP 동기화: PCCC 안내 + 촉감 비교 페이지 생성, 한국어 상품 설명을 Shopify와 통일, FAQ/배송 페이지에 링크 추가
// 실행: cd /var/www/wp-test && wp eval-file wp-sync.php  (wp-ko-descriptions.json 같은 폴더)
// 먼저 백업: wp db export ~/wp-backups/grok-fix/db.sql
$desc = json_decode(file_get_contents(__DIR__.'/wp-ko-descriptions.json'), true);
foreach ($desc as $id => $html) {
  $r = wp_update_post(['ID'=>(int)$id, 'post_content'=>$html], true);
  echo "product $id: ".(is_wp_error($r)?$r->get_error_message():'ok')."\n";
}
$pages = [
 ['개인통관고유부호(PCCC) 안내','pccc-guide', file_get_contents(__DIR__.'/pccc-guide.html')],
 ['촉감 비교 가이드','tactile-guide', file_get_contents(__DIR__.'/tactile-guide.html')],
];
foreach ($pages as [$title,$slug,$body]) {
  $exist = get_page_by_path($slug);
  if ($exist) { wp_update_post(['ID'=>$exist->ID,'post_content'=>$body,'post_status'=>'publish']); echo "page $slug updated {$exist->ID}\n"; }
  else { $id = wp_insert_post(['post_type'=>'page','post_title'=>$title,'post_name'=>$slug,'post_content'=>$body,'post_status'=>'publish']); echo "page $slug created $id\n"; }
}
foreach ([19=>'<p>자세한 안내는 <a href="/pccc-guide/">개인통관고유부호(PCCC) 안내</a>와 <a href="/tactile-guide/">촉감 비교 가이드</a>를 참고해 주세요.</p>',
          15=>'<p>PCCC 발급·갱신 방법은 <a href="/pccc-guide/">개인통관고유부호(PCCC) 안내</a>를 참고해 주세요.</p>'] as $id=>$add) {
  $p = get_post($id);
  if ($p && strpos($p->post_content,'pccc-guide')===false) {
    wp_update_post(['ID'=>$id,'post_content'=>$p->post_content.$add]); echo "link added to $id\n";
  } else echo "link skip $id\n";
}
echo "done\n";
