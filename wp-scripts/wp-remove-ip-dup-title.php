<?php
// WP知识产权页删重复标题：正文首个与页标题相同的 h1/h2 删除，幂等，备份旧文
// 运行：wp --path=/var/www/wp-test eval-file wp-remove-ip-dup-title.php
$backup = get_option('lyf_ip_dup_title_backup_20270102', []);
$changed = 0; $scanned = 0;
$pages = get_posts(['post_type'=>'page','post_status'=>'any','numberposts'=>-1]);
foreach ($pages as $p) {
    $is_ip = (strpos($p->post_name, 'intellectual-property') !== false)
        || (strpos($p->post_content, '지식재산권 안내') !== false)
        || (stripos($p->post_title, 'intellectual property') !== false)
        || (strpos($p->post_title, '지식재산권') !== false)
        || (strpos($p->post_title, '知的財産') !== false);
    if (!$is_ip) continue;
    $scanned++;
    $content = $p->post_content;
    $new = preg_replace_callback('/^\s*<h[12][^>]*>(.*?)<\/h[12]>\s*/is', function($m) use ($p) {
        $text = trim(wp_strip_all_tags($m[1]));
        $titles = [trim($p->post_title), '지식재산권 안내', 'Intellectual Property Rights', '知的財産権について', '知的財産権'];
        return in_array($text, $titles, true) ? '' : $m[0];
    }, $content, 1);
    // 正文任意位置的同名 h2（韩化同步版在开头，兜底全删同名标题行）
    $new = preg_replace('/<h2[^>]*>\s*지식재산권 안내\s*<\/h2>\s*/u', '', $new);
    if ($new !== $content) {
        if (!isset($backup[$p->ID])) $backup[$p->ID] = ['slug'=>$p->post_name,'title'=>$p->post_title,'content'=>$content];
        $r = wp_update_post(['ID'=>$p->ID,'post_content'=>$new], true);
        if (is_wp_error($r)) { echo "FAIL {$p->ID} {$p->post_name} ".$r->get_error_message()."\n"; continue; }
        $changed++;
        echo "OK {$p->ID} {$p->post_name} {$p->post_title}\n";
    } else {
        echo "SKIP(no dup) {$p->ID} {$p->post_name} {$p->post_title}\n";
    }
}
update_option('lyf_ip_dup_title_backup_20270102', $backup, false);
// 复核：仍含同名 h2 的 IP 页数
$remain = 0;
foreach (get_posts(['post_type'=>'page','post_status'=>'any','numberposts'=>-1]) as $p) {
    if (preg_match('/<h[12][^>]*>\s*지식재산권 안내\s*<\/h[12]>/u', $p->post_content)) $remain++;
}
echo "SCANNED_IP=$scanned CHANGED=$changed REMAIN=$remain\n";
if ($scanned === 0) echo "WARN no IP page found - check slug, may need Korean sync first (cleaned.json already fixed)\n";
