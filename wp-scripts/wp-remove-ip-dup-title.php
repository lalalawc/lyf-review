<?php
// WP知识产权页删重复标题：正文首个与页标题相同的 h1/h2 删除，幂等，备份旧文
// GPT P2-14: plan first, backup (merged, first-seen wins) persisted +
// read-back verified BEFORE any write; every write content read-back
// verified; remaining duplicates (transform would still change an IP
// page) or any failure rolls back all pages changed this run,
// verifies rollback, exits non-zero. No IP page found = FAIL exit 1
// (fail-closed, not a silent warn).
// Backup expiry: delete lyf_ip_dup_title_backup_20270102 within 30
// days / after visitor verify (wp option delete ...).
// 运行：wp --path=/var/www/wp-test eval-file wp-remove-ip-dup-title.php
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }
global $wpdb;
function lyf_ip_is_ip_page($p) {
    return (strpos($p->post_name, 'intellectual-property') !== false)
        || (strpos($p->post_content, '지식재산권 안내') !== false)
        || (stripos($p->post_title, 'intellectual property') !== false)
        || (strpos($p->post_title, '지식재산권') !== false)
        || (strpos($p->post_title, '知的財産') !== false);
}
function lyf_ip_transform($p, $content) {
    $new = preg_replace_callback('/^\s*<h[12][^>]*>(.*?)<\/h[12]>\s*/is', function ($m) use ($p) {
        $text = trim(wp_strip_all_tags($m[1]));
        $titles = array(trim($p->post_title), '지식재산권 안내', 'Intellectual Property Rights', '知的財産権について', '知的財産権');
        return in_array($text, $titles, true) ? '' : $m[0];
    }, $content, 1);
    $new = preg_replace('/<h2[^>]*>\s*지식재산권 안내\s*<\/h2>\s*/u', '', $new);
    return $new;
}
function lyf_ip_backup_verified($name, $value) {
    global $wpdb;
    update_option($name, $value, false);
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    $wpdb->last_error = '';
    $raw = $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name));
    if ($wpdb->last_error !== '' || $raw === null) return false;
    return hash_equals(hash('sha256', serialize(maybe_unserialize($raw))),
                       hash('sha256', serialize($value)));
}

// ---- plan (no writes yet) ----
$backup = get_option('lyf_ip_dup_title_backup_20270102', array());
if (!is_array($backup)) $backup = array();
$plan = array(); $scanned = 0;
foreach (get_posts(array('post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1)) as $p) {
    if (!lyf_ip_is_ip_page($p)) continue;
    $scanned++;
    $new = lyf_ip_transform($p, $p->post_content);
    if ($new !== $p->post_content) {
        $plan[$p->ID] = array('slug' => $p->post_name, 'title' => $p->post_title,
            'status' => $p->post_status, 'orig' => $p->post_content, 'new' => $new);
        if (!isset($backup[$p->ID])) {
            $backup[$p->ID] = array('slug' => $p->post_name, 'title' => $p->post_title,
                'status' => $p->post_status, 'content' => $p->post_content);
        }
        echo "PLAN {$p->ID} {$p->post_name} {$p->post_title}\n";
    } else {
        echo "SKIP(no dup) {$p->ID} {$p->post_name} {$p->post_title}\n";
    }
}
if ($scanned === 0) {
    fwrite(STDERR, "FAIL no IP page found - check slug, may need Korean sync first; no writes made\n");
    exit(1);
}
// ---- backup first, read-back verified ----
if (!lyf_ip_backup_verified('lyf_ip_dup_title_backup_20270102', $backup)) {
    fwrite(STDERR, "BACKUP FAIL lyf_ip_dup_title_backup_20270102 not persisted/read-back; aborting, no writes made\n");
    exit(1);
}
echo "BACKUP saved+verified lyf_ip_dup_title_backup_20270102 entries=" . count($backup) . "\n";
// ---- apply with content read-back ----
$changed = 0; $fail = 0; $done = array();
foreach ($plan as $id => $d) {
    $r = wp_update_post(array('ID' => $id, 'post_content' => $d['new']), true);
    if (is_wp_error($r)) { echo "FAIL $id {$d['slug']} " . $r->get_error_message() . "\n"; $fail++; continue; }
    clean_post_cache($id);
    $back = get_post($id);
    if (!$back || $back->post_content !== $d['new']) {
        echo "FAIL $id {$d['slug']} content readback mismatch\n"; $fail++; continue;
    }
    $done[$id] = $d; $changed++;
    echo "OK $id {$d['slug']} {$d['title']}\n";
}
// ---- verify: transform must be a no-op on every IP page now ----
$remain = 0;
foreach (get_posts(array('post_type' => 'page', 'post_status' => 'any', 'numberposts' => -1)) as $p) {
    if (!lyf_ip_is_ip_page($p)) continue;
    if (lyf_ip_transform($p, $p->post_content) !== $p->post_content) $remain++;
}
echo "SCANNED_IP=$scanned CHANGED=$changed REMAIN=$remain FAIL=$fail\n";
if ($fail > 0 || $remain > 0) {
    $rb_errors = array();
    foreach ($done as $id => $d) {
        $r = wp_update_post(array('ID' => $id, 'post_content' => $d['orig']), true);
        clean_post_cache($id);
        $back = get_post($id);
        if (is_wp_error($r) || !$back || $back->post_content !== $d['orig']) {
            $rb_errors[] = "page $id rollback content mismatch";
        }
    }
    if ($rb_errors) {
        foreach ($rb_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
        fwrite(STDERR, "WP IP DUP TITLE FAIL fail=$fail remain=$remain ROLLBACK NOT VERIFIED errors="
            . count($rb_errors) . " manual restore required from lyf_ip_dup_title_backup_20270102\n");
        exit(1);
    }
    echo "ROLLBACK VERIFIED " . count($done) . " pages restored to original content\n";
    echo "WP IP DUP TITLE FAIL fail=$fail remain=$remain rolled back and verified\n";
    exit(1);
}
echo "WP IP DUP TITLE OK\n";
exit(0);
