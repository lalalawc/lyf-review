<?php
// WP韩文页同步：与Shopify清洗版一致，运行前备份DB
$data=json_decode(file_get_contents(__DIR__.'/cleaned.json'),true);
$map=['about-us'=>'about-us','customer-service'=>'customer-service','shipping-return'=>'shipping-return','safety-notice'=>'safety-notice','privacy-policy'=>'privacy-policy','faq'=>'faq','tactile-guide'=>'tactile-guide','intellectual-property-rights'=>'intellectual-property-rights'];
foreach($map as $slug=>$key){$p=get_page_by_path($slug);if(!$p){echo "MISSING $slug\n";continue;}wp_update_post(['ID'=>$p->ID,'post_title'=>$data[$key]['title'],'post_content'=>$data[$key]['body']]);echo "OK $slug\n";}
