<?php
// 材料只留硅胶: 全站页面/商品替换 (content + excerpt, ko/ja/en).
// GPT P2-14: plan first; backup option (merged, first-seen wins;
// legacy per-post _lyf_material_backup_20270102 meta imported as the
// original when present, never overwritten) persisted + read-back
// verified BEFORE any write; every write content+excerpt read-back
// verified; remaining old material strings or any failure rolls back
// all posts changed this run, verifies rollback, exits non-zero.
// Backup expiry: delete lyf_material_backup_20270102 (and legacy
// _lyf_material_backup_20270102 postmeta) within 30 days / after
// visitor verify.
// Run: wp --path=/var/www/wp-test eval-file wp-material-silicone.php
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }
global $wpdb;
function lyf_material_transform($c) {
    $c = str_replace(
        array('재질 — 실리콘 소재 · 표면 코팅 · 착색제',
              '재질 - 실리콘 소재 · 표면 코팅 · 착색제',
              'Materials: silicone material, surface coating and colorants.',
              '素材：シリコン素材・表面コーティング・着色剤'),
        array('재질 — 실리콘', '재질 - 실리콘',
              'Materials: silicone.', '素材：シリコン'), $c);
    $c = preg_replace('/<li>[^<]*(착색제|colorant|着色剤)[^<]*<\/li>\s*/iu', '', $c);
    return $c;
}
function lyf_material_backup_verified($name, $value) {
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
$backup = get_option('lyf_material_backup_20270102', array());
if (!is_array($backup)) $backup = array();
$plan = array(); $scanned = 0;
$posts = get_posts(array('post_type' => array('page', 'product'),
    'post_status' => 'any', 'posts_per_page' => -1));
foreach ($posts as $p) {
    $scanned++;
    $new_c = lyf_material_transform($p->post_content);
    $new_e = lyf_material_transform($p->post_excerpt);
    if ($new_c === $p->post_content && $new_e === $p->post_excerpt) continue;
    $plan[$p->ID] = array('slug' => $p->post_name, 'type' => $p->post_type,
        'orig_content' => $p->post_content, 'orig_excerpt' => $p->post_excerpt,
        'new_content' => $new_c, 'new_excerpt' => $new_e);
    if (!isset($backup[$p->ID])) {
        $legacy = get_post_meta($p->ID, '_lyf_material_backup_20270102', true);
        $backup[$p->ID] = array('slug' => $p->post_name, 'type' => $p->post_type,
            'content' => ($legacy !== '' && $legacy !== null) ? $legacy : $p->post_content,
            'excerpt' => $p->post_excerpt);
    }
    echo "PLAN {$p->ID} {$p->post_type} {$p->post_name}\n";
}
// ---- backup first, read-back verified ----
if (!lyf_material_backup_verified('lyf_material_backup_20270102', $backup)) {
    fwrite(STDERR, "BACKUP FAIL lyf_material_backup_20270102 not persisted/read-back; aborting, no writes made\n");
    exit(1);
}
echo "BACKUP saved+verified lyf_material_backup_20270102 entries=" . count($backup) . "\n";
// ---- apply with content+excerpt read-back ----
$changed = 0; $fail = 0; $done = array();
foreach ($plan as $id => $d) {
    $r = wp_update_post(array('ID' => $id, 'post_content' => $d['new_content'],
        'post_excerpt' => $d['new_excerpt']), true);
    if (is_wp_error($r)) { echo "FAIL $id {$d['slug']} " . $r->get_error_message() . "\n"; $fail++; continue; }
    clean_post_cache($id);
    $back = get_post($id);
    if (!$back || $back->post_content !== $d['new_content']
        || $back->post_excerpt !== $d['new_excerpt']) {
        echo "FAIL $id {$d['slug']} content/excerpt readback mismatch\n"; $fail++; continue;
    }
    $done[$id] = $d; $changed++;
    echo "UPDATED $id {$d['slug']}\n";
}
// ---- verify: transform no-op everywhere in scope ----
$remain = 0;
foreach (get_posts(array('post_type' => array('page', 'product'),
    'post_status' => 'any', 'posts_per_page' => -1)) as $p) {
    if (lyf_material_transform($p->post_content) !== $p->post_content
        || lyf_material_transform($p->post_excerpt) !== $p->post_excerpt) $remain++;
}
echo "SCANNED=$scanned CHANGED=$changed REMAIN=$remain FAIL=$fail\n";
if ($fail > 0 || $remain > 0) {
    $rb_errors = array();
    foreach ($done as $id => $d) {
        $r = wp_update_post(array('ID' => $id, 'post_content' => $d['orig_content'],
            'post_excerpt' => $d['orig_excerpt']), true);
        clean_post_cache($id);
        $back = get_post($id);
        if (is_wp_error($r) || !$back || $back->post_content !== $d['orig_content']
            || $back->post_excerpt !== $d['orig_excerpt']) {
            $rb_errors[] = "post $id rollback content/excerpt mismatch";
        }
    }
    if ($rb_errors) {
        foreach ($rb_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
        fwrite(STDERR, "MATERIAL FAIL fail=$fail remain=$remain ROLLBACK NOT VERIFIED errors="
            . count($rb_errors) . " manual restore required from lyf_material_backup_20270102\n");
        exit(1);
    }
    echo "ROLLBACK VERIFIED " . count($done) . " posts restored (content+excerpt)\n";
    echo "MATERIAL FAIL fail=$fail remain=$remain rolled back and verified\n";
    exit(1);
}
echo "MATERIAL OK updated=$changed\n";
exit(0);
