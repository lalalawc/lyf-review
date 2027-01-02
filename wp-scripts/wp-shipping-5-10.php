<?php
// WP shipping transit 5-12 -> 5-10 business days (dispatch 1-2 unchanged).
// GPT f7532a3 P2-4 fix: original values backed up for posts AND
// postmeta (incl. serialized, walked like options) AND Woo options
// (raw option_value); verification covers posts+meta+options, not
// just posts; any write/verify failure rolls back all three scopes
// from the in-run snapshot. Exit code reflects result.
// Run: wp --path=/var/www/wp-test eval-file wp-shipping-5-10.php
// Idempotent. Backup option: lyf_shipping_510_backup_20270102
// (posts/meta/options originals, first-seen value wins per key).
// GPT 65c2e91 P1-1: plan ALL changes first, persist + read-back
// verify the backup, and only then write data (previously backup
// was saved after the data writes).
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }
global $wpdb;
$patterns = array('5–12','5-12','5~12','5〜12');
$replace  = array('5–10','5-10','5~10','5〜10');
function lyf_510_walk($v, $patterns, $replace, &$hit) {
    if (is_string($v)) { $n = str_replace($patterns, $replace, $v); if ($n !== $v) $hit = true; return $n; }
    if (is_array($v)) { foreach ($v as $k => $x) $v[$k] = lyf_510_walk($x, $patterns, $replace, $hit); }
    return $v;
}

function lyf_510_backup_verified($name, $value) {
    global $wpdb;
    update_option($name, $value, false);
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    $raw = $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name));
    if ($raw === null) return false;
    $back = maybe_unserialize($raw);
    return hash_equals(hash('sha256', serialize($back)),
                       hash('sha256', serialize($value)));
}
$backup = get_option('lyf_shipping_510_backup_20270102', array());
if (!is_array($backup)) $backup = array();
foreach (array('posts','meta','options') as $k) if (!isset($backup[$k]) || !is_array($backup[$k])) $backup[$k] = array();
// Legacy shape (post-id => row) migration: keep old post backups.
foreach ($backup as $k => $v) {
    if (is_numeric($k) && is_array($v) && isset($v['content']) && !isset($backup['posts'][$k])) $backup['posts'][$k] = $v;
}
$snap = array('posts' => array(), 'meta' => array(), 'options' => array());
$plan = array('posts' => array(), 'meta' => array(), 'options' => array());
$changed = 0; $fail = 0;

// posts (plan only; writes happen after verified backup)
$rows = $wpdb->get_results("SELECT ID, post_title, post_type, post_status, post_content, post_excerpt FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') AND (post_content LIKE '%5%12%' OR post_excerpt LIKE '%5%12%')");
foreach ($rows as $r) {
    $c = str_replace($patterns, $replace, $r->post_content);
    $e = str_replace($patterns, $replace, $r->post_excerpt);
    if ($c === $r->post_content && $e === $r->post_excerpt) continue;
    $snap['posts'][$r->ID] = array('content' => $r->post_content, 'excerpt' => $r->post_excerpt);
    if (!isset($backup['posts'][$r->ID])) {
        $backup['posts'][$r->ID] = array('title' => $r->post_title, 'type' => $r->post_type,
            'status' => $r->post_status, 'content' => $r->post_content, 'excerpt' => $r->post_excerpt);
    }
    $plan['posts'][$r->ID] = array('content' => $c, 'excerpt' => $e,
        'label' => "{$r->post_type}/{$r->post_status} {$r->post_title}");
}
// postmeta incl. serialized values (walked, raw value backed up)
$meta = $wpdb->get_results("SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE meta_value LIKE '%5%12%'");
foreach ($meta as $m) {
    $val = maybe_unserialize($m->meta_value); $hit = false;
    $new = lyf_510_walk($val, $patterns, $replace, $hit);
    if (!$hit) continue;
    $snap['meta'][$m->meta_id] = array('post_id' => (int) $m->post_id, 'key' => $m->meta_key, 'raw' => $m->meta_value);
    if (!isset($backup['meta'][$m->meta_id])) $backup['meta'][$m->meta_id] = $snap['meta'][$m->meta_id];
    $plan['meta'][$m->meta_id] = array('post_id' => (int) $m->post_id,
        'key' => $m->meta_key, 'value' => maybe_serialize($new));
}
// Woo options (raw value backed up, serialized walked)
$opts = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'woocommerce\\_%' AND option_value LIKE '%5%12%'");
foreach ($opts as $o) {
    $val = maybe_unserialize($o->option_value); $hit = false;
    $new = lyf_510_walk($val, $patterns, $replace, $hit);
    if (!$hit) continue;
    $snap['options'][$o->option_name] = $o->option_value;
    if (!isset($backup['options'][$o->option_name])) $backup['options'][$o->option_name] = $o->option_value;
    $plan['options'][$o->option_name] = $new;
}
// P1-1: backup persisted + read-back verified BEFORE any data write.
if (!lyf_510_backup_verified('lyf_shipping_510_backup_20270102', $backup)) {
    fwrite(STDERR, "BACKUP FAIL lyf_shipping_510_backup_20270102 not persisted/read-back; aborting, no writes made\n");
    exit(1);
}
echo "BACKUP saved+verified lyf_shipping_510_backup_20270102\n";
// Apply the plan.
foreach ($plan['posts'] as $id => $new) {
    $upd = $wpdb->update($wpdb->posts, array('post_content' => $new['content'], 'post_excerpt' => $new['excerpt']), array('ID' => $id));
    if ($upd === false) { echo "FAIL POST $id: {$wpdb->last_error}\n"; $fail++; continue; }
    clean_post_cache($id); $changed++; echo "POST $id {$new['label']}\n";
}
foreach ($plan['meta'] as $meta_id => $new) {
    $upd = $wpdb->update($wpdb->postmeta, array('meta_value' => $new['value']), array('meta_id' => $meta_id));
    if ($upd === false) { echo "FAIL META $meta_id: {$wpdb->last_error}\n"; $fail++; continue; }
    clean_post_cache($new['post_id']); $changed++;
    echo "META {$new['post_id']} {$new['key']} meta_id=$meta_id\n";
}
foreach ($plan['options'] as $name => $new) {
    update_option($name, $new); $changed++; echo "OPTION $name\n";
}

// Verify remain across all three scopes.
$remain = array('posts' => 0, 'meta' => 0, 'options' => 0);
foreach ($patterns as $p) {
    $like = '%' . $wpdb->esc_like($p) . '%';
    $remain['posts'] += (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status NOT IN ('trash','auto-draft','inherit') AND (post_content LIKE %s OR post_excerpt LIKE %s)", $like, $like));
    $remain['meta'] += (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_value LIKE %s", $like));
    $remain['options'] += (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE 'woocommerce\\_%%' AND option_value LIKE %s", $like));
}
$total_remain = $remain['posts'] + $remain['meta'] + $remain['options'];
echo "CHANGED=$changed REMAIN posts={$remain['posts']} meta={$remain['meta']} options={$remain['options']}\n";
if ($fail > 0 || $total_remain > 0) {
    foreach ($snap['posts'] as $id => $orig) {
        $wpdb->update($wpdb->posts, array('post_content' => $orig['content'], 'post_excerpt' => $orig['excerpt']), array('ID' => $id));
        clean_post_cache($id);
    }
    foreach ($snap['meta'] as $meta_id => $orig) {
        $wpdb->update($wpdb->postmeta, array('meta_value' => $orig['raw']), array('meta_id' => $meta_id));
        clean_post_cache($orig['post_id']);
    }
    foreach ($snap['options'] as $name => $raw) {
        $wpdb->update($wpdb->options, array('option_value' => $raw), array('option_name' => $name));
        wp_cache_delete($name, 'options');
    }
    echo "WP SHIPPING 5-10 FAIL fail=$fail remain=$total_remain rolled back\n";
    exit(1);
}
echo "WP SHIPPING 5-10 OK\n";
