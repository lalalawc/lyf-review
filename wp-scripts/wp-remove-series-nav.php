<?php
// Remove cream/sound/mini/gift series nav items from ALL WP menus (ko/ja/en, primary+footer).
// tan 2027-01-02: no series now, only homepage products. Idempotent.
// GPT P2-14: plan first; FULL attribute backup (menu id/slug, parent,
// position, title, url, type, object, object_id, target, attr_title,
// description, classes, xfn, status, ALL postmeta) merged into the
// backup option (first-seen wins, earlier runs never overwritten)
// and read-back verified BEFORE any delete. Any delete/verify
// failure rolls back every item deleted this run (recreated with
// full attributes + meta, parent ids remapped) and exits non-zero.
// Backup expiry: delete lyf_series_nav_backup_20270102 within 30
// days / after visitor verify (wp option delete ...).
// Run on VM after DB backup:
//   sudo -u www-data wp --path=/var/www/wp-test eval-file wp-remove-series-nav.php
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }
global $wpdb;
$patterns = [
    '크림 컬렉션','크림 라인','사운드 컬렉션','사운드 라인','미니 컬렉션','미니 라인','선물 세트','기프트 세트',
    'クリームライン','サウンドライン','ミニライン','ギフトセット',
    'Cream Line','Sound Line','Mini Line','Gift Set','Cream Collection','Sound Collection','Mini Collection','Gift Sets',
    '奶油系列','声音收藏','迷你系列','礼盒套装',
];
$slug_parts = ['cream-line','sound-line','mini-line','gift-set','cream-collection','sound-collection','mini-collection','gift-sets'];
function lyf_series_hit($it, $patterns, $slug_parts) {
    if (in_array(trim((string) $it->title), $patterns, true)) return true;
    foreach ($slug_parts as $s) if (strpos((string) $it->url, $s) !== false) return true;
    return false;
}
function lyf_series_backup_verified($name, $value) {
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
// Recreate deleted items with full attributes; returns error list.
function lyf_series_rollback($deleted) {
    $errors = array(); $id_map = array();
    // Parents first: sort by original menu position.
    usort($deleted, function ($a, $b) { return $a['position'] - $b['position']; });
    foreach ($deleted as $d) {
        $parent = (int) $d['parent'];
        if ($parent && isset($id_map[$parent])) $parent = $id_map[$parent];
        elseif ($parent && !get_post($parent)) { $errors[] = "item {$d['id']} parent $parent gone, recreated at top level"; $parent = 0; }
        $new_id = wp_update_nav_menu_item((int) $d['menu_id'], 0, array(
            'menu-item-title' => $d['title'],
            'menu-item-url' => $d['url'],
            'menu-item-object-id' => (int) $d['object_id'],
            'menu-item-object' => $d['object'],
            'menu-item-type' => $d['type'],
            'menu-item-parent-id' => $parent,
            'menu-item-position' => (int) $d['position'],
            'menu-item-target' => $d['target'],
            'menu-item-attr-title' => $d['attr_title'],
            'menu-item-description' => $d['description'],
            'menu-item-classes' => implode(' ', (array) $d['classes']),
            'menu-item-xfn' => $d['xfn'],
            'menu-item-status' => $d['status'],
        ));
        if (is_wp_error($new_id) || !$new_id) {
            $errors[] = "rollback recreate item {$d['id']} ({$d['title']}) failed";
            continue;
        }
        $id_map[(int) $d['id']] = (int) $new_id;
        // Restore ALL original postmeta exactly.
        foreach ((array) $d['postmeta'] as $k => $values) {
            delete_post_meta($new_id, $k);
            foreach ((array) $values as $v) add_post_meta($new_id, $k, $v, false);
        }
        // Parent meta must point at the remapped parent, not the old id.
        if (isset($d['postmeta']['_menu_item_menu_item_parent'])) {
            update_post_meta($new_id, '_menu_item_menu_item_parent', (string) $parent);
        }
        clean_post_cache($new_id);
        // Read-back verify recreated item + meta.
        $back = null;
        foreach ((wp_get_nav_menu_items((int) $d['menu_id']) ?: array()) as $it) {
            if ((int) $it->ID === (int) $new_id) { $back = $it; break; }
        }
        if (!$back) { $errors[] = "rollback item {$d['id']} recreated as $new_id but not in menu readback"; continue; }
        if (trim((string) $back->title) !== $d['title']
            || (string) $back->url !== $d['url']
            || (int) $back->object_id !== (int) $d['object_id']
            || (string) $back->object !== $d['object']
            || (string) $back->type !== $d['type']
            || (int) $back->menu_item_parent !== $parent) {
            $errors[] = "rollback item {$d['id']} attribute mismatch after recreate";
        }
        foreach ((array) $d['postmeta'] as $k => $values) {
            if ($k === '_menu_item_menu_item_parent') continue;
            $now = get_post_meta($new_id, $k, false);
            if (serialize($now) !== serialize(array_values((array) $values))) {
                $errors[] = "rollback item {$d['id']} meta $k mismatch after recreate";
            }
        }
    }
    return $errors;
}

// ---- plan (no writes yet) ----
$plan = array(); $kept = 0;
foreach (wp_get_nav_menus() as $menu) {
    $items = wp_get_nav_menu_items($menu->term_id) ?: array();
    echo "MENU {$menu->name} ({$menu->slug}) items=" . count($items) . "\n";
    foreach ($items as $it) {
        if (lyf_series_hit($it, $patterns, $slug_parts)) {
            $post = get_post($it->ID);
            $plan[] = array(
                'menu_id' => (int) $menu->term_id, 'menu' => $menu->slug,
                'id' => (int) $it->ID, 'title' => trim((string) $it->title),
                'url' => (string) $it->url, 'type' => (string) $it->type,
                'object' => (string) $it->object, 'object_id' => (int) $it->object_id,
                'parent' => (int) $it->menu_item_parent,
                'position' => (int) $it->menu_order,
                'target' => (string) $it->target,
                'attr_title' => (string) $it->attr_title,
                'description' => (string) $it->description,
                'classes' => array_values((array) $it->classes),
                'xfn' => (string) $it->xfn,
                'status' => $post ? $post->post_status : 'publish',
                'postmeta' => get_post_meta($it->ID),
            );
            echo "PLAN REMOVE [{$menu->slug}] {$it->title} {$it->url}\n";
        } else {
            echo "KEPT [{$menu->slug}] {$it->title} {$it->url}\n";
            $kept++;
        }
    }
}
// ---- backup first, read-back verified, before any delete ----
$backup = get_option('lyf_series_nav_backup_20270102', array());
if (!is_array($backup)) $backup = array();
$known = array();
foreach ($backup as $b) if (isset($b['id'], $b['menu'])) $known[$b['menu'] . ':' . $b['id']] = true;
foreach ($plan as $d) {
    if (!isset($known[$d['menu'] . ':' . $d['id']])) $backup[] = $d;
}
if (!lyf_series_backup_verified('lyf_series_nav_backup_20270102', $backup)) {
    fwrite(STDERR, "BACKUP FAIL lyf_series_nav_backup_20270102 not persisted/read-back; aborting, no writes made\n");
    exit(1);
}
echo "BACKUP saved+verified lyf_series_nav_backup_20270102 entries=" . count($backup) . "\n";
// ---- apply ----
$removed = 0; $fail = 0; $deleted = array();
foreach ($plan as $d) {
    $r = wp_delete_post($d['id'], true);
    clean_post_cache($d['id']);
    if (!$r || get_post($d['id'])) {
        echo "FAIL delete [{$d['menu']}] {$d['title']} id={$d['id']}\n";
        $fail++;
        continue;
    }
    $deleted[] = $d; $removed++;
    echo "REMOVED [{$d['menu']}] {$d['title']} {$d['url']}\n";
}
// ---- verify: no series item remains (count each item once) ----
$remain = 0;
foreach (wp_get_nav_menus() as $menu) {
    foreach ((wp_get_nav_menu_items($menu->term_id) ?: array()) as $it) {
        if (lyf_series_hit($it, $patterns, $slug_parts)) $remain++;
    }
}
echo "REMOVED=$removed KEPT=$kept REMAIN=$remain FAIL=$fail\n";
if ($fail > 0 || $remain > 0) {
    $rb_errors = lyf_series_rollback($deleted);
    if ($rb_errors) {
        foreach ($rb_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
        fwrite(STDERR, "WP SERIES NAV FAIL fail=$fail remain=$remain ROLLBACK NOT VERIFIED errors="
            . count($rb_errors) . " manual restore required from lyf_series_nav_backup_20270102\n");
        exit(1);
    }
    echo "ROLLBACK VERIFIED " . count($deleted) . " deleted items recreated with full attributes+meta\n";
    echo "WP SERIES NAV FAIL fail=$fail remain=$remain rolled back and verified\n";
    exit(1);
}
echo "WP SERIES NAV OK\n";
exit(0);
