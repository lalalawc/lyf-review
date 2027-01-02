<?php
// 材料只留硅胶: 全站页面/商品替换
global $wpdb; $n=0;
$posts=get_posts(['post_type'=>['page','product'],'post_status'=>'any','posts_per_page'=>-1]);
foreach($posts as $p){$c=$p->post_content;$o=$c;
$c=str_replace(['재질 — 실리콘 소재 · 표면 코팅 · 착색제','재질 - 실리콘 소재 · 표면 코팅 · 착색제','Materials: silicone material, surface coating and colorants.','素材：シリコン素材・表面コーティング・着色剤'],['재질 — 실리콘','재질 - 실리콘','Materials: silicone.','素材：シリコン'],$c);
$c=preg_replace('/<li>[^<]*(착색제|colorant|着色剤)[^<]*<\/li>\s*/iu','',$c);
if($c!==$o){update_post_meta($p->ID,'_lyf_material_backup_20270102',$o);wp_update_post(['ID'=>$p->ID,'post_content'=>$c]);$n++;echo "UPDATED {$p->ID} {$p->post_name}\n";}}
echo "MATERIAL OK updated=$n\n";
