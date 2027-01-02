<?php
// WP shipping transit 5-12 -> 5-10 business days (dispatch 1-2 unchanged).
// Run: wp --path=/var/www/wp-test eval-file wp-shipping-5-10.php
// Idempotent. Backs up changed post IDs/titles to option lyf_shipping_510_backup_20270102.
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }
global $wpdb;
$patterns = array('5–12','5-12','5~12','5〜12');
$replace  = array('5–10','5-10','5~10','5〜10');
$backup = get_option('lyf_shipping_510_backup_20270102', array());
$changed = 0;
// posts: pages/products/etc, any status except trash/auto-draft/revision
$rows = $wpdb->get_results("SELECT ID, post_title, post_type, post_status, post_content, post_excerpt FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') AND (post_content LIKE '%5%12%' OR post_excerpt LIKE '%5%12%')");
foreach ($rows as $r) {
    $c = str_replace($patterns, $replace, $r->post_content);
    $e = str_replace($patterns, $replace, $r->post_excerpt);
    if ($c !== $r->post_content || $e !== $r->post_excerpt) {
        if (!isset($backup[$r->ID])) $backup[$r->ID] = array('title'=>$r->post_title,'type'=>$r->post_type,'status'=>$r->post_status,'content'=>$r->post_content,'excerpt'=>$r->post_excerpt);
        $wpdb->update($wpdb->posts, array('post_content'=>$c,'post_excerpt'=>$e), array('ID'=>$r->ID));
        clean_post_cache($r->ID);
        $changed++; echo "POST {$r->ID} {$r->post_type}/{$r->post_status} {$r->post_title}\n";
    }
}
// postmeta (shipping lines in short descriptions etc.) - skip serialized-looking values
$meta = $wpdb->get_results("SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_value LIKE '%5%12%'");
foreach ($meta as $m) {
    if (is_serialized($m->meta_value)) continue;
    $v = str_replace($patterns, $replace, $m->meta_value);
    if ($v !== $m->meta_value) { update_post_meta($m->post_id, $m->meta_key, $v); $changed++; echo "META {$m->post_id} {$m->meta_key}\n"; }
}
// options: Woo shipping method titles/settings (non-serialized only; serialized handled by unserialize walk)
function lyf_510_walk($v, $patterns, $replace, &$hit) {
    if (is_string($v)) { $n = str_replace($patterns, $replace, $v); if ($n !== $v) $hit = true; return $n; }
    if (is_array($v)) { foreach ($v as $k=>$x) $v[$k] = lyf_510_walk($x, $patterns, $replace, $hit); }
    return $v;
}
$opts = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'woocommerce\\_%' AND option_value LIKE '%5%12%'");
foreach ($opts as $o) {
    $val = maybe_unserialize($o->option_value); $hit = false;
    $new = lyf_510_walk($val, $patterns, $replace, $hit);
    if ($hit) { update_option($o->option_name, $new); $changed++; echo "OPTION {$o->option_name}\n"; }
}
update_option('lyf_shipping_510_backup_20270102', $backup, false);
// verify remain
$remain = 0;
foreach ($patterns as $p) {
    $remain += (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') AND (post_content LIKE %s OR post_excerpt LIKE %s)", '%'.$wpdb->esc_like($p).'%', '%'.$wpdb->esc_like($p).'%'));
}
echo "CHANGED=$changed REMAIN_POSTS=$remain\n";
echo ($remain === 0 ? "WP SHIPPING 5-10 OK\n" : "WP SHIPPING 5-10 REMAIN\n");
