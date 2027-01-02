<?php
// WP content fix 2026-12-31. Run ON VM: wp eval-file fix-content.php --path=/var/www/wp-test
// Idempotent: every step checks current state first, prints SKIP/CHANGE. No CJ/Jeju/gift-wrap/price changes.
// GPT 629e78f #20: mandatory backup before any write (backup failure =
// abort, nothing changed), every content/meta write readback-verified,
// first write failure stops with exit 1. Missing targets are counted
// and also make the final exit code 1 (no silent partial success).
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }
$log = function ($m) { echo $m . "\n"; };
$changed = 0;
$warn = 0;

/* ---- DB helpers: query failure is never "no rows" (GPT 362709e P2-1) ---- */
function lyf_fc_db_get_var($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $v = $wpdb->get_var($sql);
    $err = $wpdb->last_error;
    return $v;
}
function lyf_fc_db_get_row($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $v = $wpdb->get_row($sql);
    $err = $wpdb->last_error;
    return $v;
}
function lyf_fc_db_get_col($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $v = $wpdb->get_col($sql);
    $err = $wpdb->last_error;
    return $v;
}

/* ---- mandatory backup: all pages/products + product_cat terms ---- */
$lyf_backup_dir = getenv('LYF_BACKUP_DIR') ?: dirname(ABSPATH) . '/lyf-backups';
if (!is_dir($lyf_backup_dir) && !mkdir($lyf_backup_dir, 0700, true)) {
    fwrite(STDERR, "FAIL cannot create backup dir $lyf_backup_dir, aborting before any write\n");
    exit(1);
}
$lyf_snapshot = array('posts' => array(), 'terms' => array());
global $wpdb;
$wpdb->last_error = '';
$lyf_backup_posts = get_posts(array('post_type' => array('page', 'product'), 'posts_per_page' => -1,
        'post_status' => array('publish', 'draft', 'private', 'pending')));
if ($wpdb->last_error !== '') {
    fwrite(STDERR, "FAIL backup get_posts DB error: {$wpdb->last_error}, aborting before any write\n");
    exit(1);
}
foreach ($lyf_backup_posts as $bp) {
    $weight_rows = array_map('strval', (array) get_post_meta($bp->ID, '_weight', false));
    $cats = wp_get_object_terms($bp->ID, 'product_cat', array('fields' => 'ids'));
    if (is_wp_error($cats)) {
        fwrite(STDERR, "FAIL backup product_cat post {$bp->ID}: " . $cats->get_error_message() . ", aborting before any write\n");
        exit(1);
    }
    $lyf_snapshot['posts'][] = array('id' => (int) $bp->ID, 'type' => $bp->post_type,
        'slug' => $bp->post_name, 'status' => $bp->post_status,
        'post_content' => $bp->post_content,
        '_weight' => isset($weight_rows[0]) ? $weight_rows[0] : '',
        '_weight_rows' => $weight_rows,
        '_weight_exists' => metadata_exists('post', $bp->ID, '_weight'),
        'product_cat' => array_map('intval', $cats));
}
$wpdb->last_error = '';
$lyf_terms = get_terms(array('taxonomy' => 'product_cat', 'hide_empty' => false));
if (is_wp_error($lyf_terms) || $wpdb->last_error !== '') {
    fwrite(STDERR, "FAIL backup get_terms: " . (is_wp_error($lyf_terms) ? $lyf_terms->get_error_message() : $wpdb->last_error) . ", aborting before any write\n");
    exit(1);
}
foreach ($lyf_terms as $bt) {
    $lyf_snapshot['terms'][] = array('term_id' => (int) $bt->term_id,
        'term_taxonomy_id' => (int) $bt->term_taxonomy_id,
        'name' => $bt->name, 'slug' => $bt->slug,
        'description' => isset($bt->description) ? $bt->description : '',
        'parent' => isset($bt->parent) ? (int) $bt->parent : 0,
        'count' => (int) $bt->count,
        'pll_lang' => function_exists('pll_get_term_language')
            ? (pll_get_term_language($bt->term_id) ?: null) : null,
        'pll_translations' => function_exists('pll_get_term_translations')
            ? pll_get_term_translations($bt->term_id) : null);
}
$lyf_backup_file = $lyf_backup_dir . '/fix-content-' . date('Ymd-His') . '.json';
$lyf_backup_json = json_encode($lyf_snapshot, JSON_UNESCAPED_UNICODE);
if ($lyf_backup_json === false
    || file_put_contents($lyf_backup_file, $lyf_backup_json) === false
    || !is_file($lyf_backup_file) || filesize($lyf_backup_file) === 0
    || file_get_contents($lyf_backup_file) !== $lyf_backup_json) {
    fwrite(STDERR, "FAIL backup write/readback failed ($lyf_backup_file), aborting before any write\n");
    exit(1);
}
@chmod($lyf_backup_file, 0600);
echo "backup $lyf_backup_file\n";
// GPT 362709e P2-1: rollback restores EVERYTHING the backup captured
// and this script can change: post_content, _weight meta rows
// (including originally-absent), product_cat definitions
// (name/slug/description/parent/count), deletes terms created this
// run, recreates terms deleted this run (term_id may change: product
// relations + Polylang language/translations are remapped, and the
// id change itself is reported as NOT VERIFIED, never ROLLBACK OK),
// and restores product_cat relations. Afterwards caches are cleared
// and every item is re-read directly from DB and compared against
// the snapshot; any mismatch or DB query failure alarms on STDERR.
function lyf_fail_stop($msg) {
    global $lyf_backup_file, $lyf_snapshot, $wpdb;
    echo "FAIL $msg, rolling back from snapshot (backup: $lyf_backup_file)\n";
    $errors = array();
    $orig_terms = array();
    foreach ((array)($lyf_snapshot['terms'] ?? array()) as $st) {
        $orig_terms[(int) $st['term_id']] = $st;
    }
    // Current term set; a query failure means we cannot know what to
    // delete/recreate, so it is an error, never an empty set.
    $wpdb->last_error = '';
    $current = get_terms(array('taxonomy' => 'product_cat', 'hide_empty' => false));
    if (is_wp_error($current) || $wpdb->last_error !== '') {
        $errors[] = "rollback get_terms query failed: "
            . (is_wp_error($current) ? $current->get_error_message() : $wpdb->last_error);
        $current = array();
    }
    $current_ids = array();
    foreach ((array) $current as $ct) $current_ids[(int) $ct->term_id] = $ct;
    // 1) Delete terms created this run (not in the snapshot).
    foreach ($current_ids as $tid => $ct) {
        if (isset($orig_terms[$tid])) continue;
        $del = wp_delete_term($tid, 'product_cat');
        if ($del !== true) {
            $errors[] = "rollback delete created term $tid ({$ct->slug}) failed";
            continue;
        }
        $err = '';
        $left = lyf_fc_db_get_var($wpdb->prepare(
            "SELECT tt.term_id FROM {$wpdb->term_taxonomy} tt WHERE tt.term_id=%d AND tt.taxonomy='product_cat'",
            $tid), $err);
        if ($err !== '') $errors[] = "rollback verify deleted term $tid query failed: $err";
        elseif ($left !== null) $errors[] = "rollback created term $tid still in DB after delete";
        else unset($current_ids[$tid]);
    }
    // 2) Free original slugs still held by renamed surviving terms,
    // so recreating a deleted term cannot get a uniquified slug.
    foreach ($orig_terms as $tid => $st) {
        if (!isset($current_ids[$tid])) continue;
        if ($current_ids[$tid]->slug !== $st['slug']) {
            $tmp = 'lyf-rb-' . $tid . '-' . substr(md5($st['slug']), 0, 8);
            $r = wp_update_term($tid, 'product_cat', array('slug' => $tmp));
            if (is_wp_error($r)) $errors[] = "rollback free slug term $tid: " . $r->get_error_message();
        }
    }
    // 3) Recreate terms deleted this run; map original -> current id.
    $id_map = array();
    foreach ($orig_terms as $tid => $st) {
        if (isset($current_ids[$tid])) { $id_map[$tid] = $tid; continue; }
        $r = wp_insert_term($st['name'], 'product_cat', array(
            'slug' => $st['slug'], 'description' => $st['description'], 'parent' => 0));
        if (is_wp_error($r) || empty($r['term_id'])) {
            $errors[] = "rollback recreate deleted term $tid ({$st['slug']}) failed: "
                . (is_wp_error($r) ? $r->get_error_message() : 'no term_id returned');
            $id_map[$tid] = 0;
            continue;
        }
        $id_map[$tid] = (int) $r['term_id'];
        if ($id_map[$tid] !== $tid) {
            $errors[] = "rollback term_id changed for {$st['slug']}: original $tid recreated as "
                . "{$id_map[$tid]}; relations/Polylang remapped but exact restore impossible";
        }
    }
    // 4) Restore every original term definition (parent remapped).
    foreach ($orig_terms as $tid => $st) {
        $mid = isset($id_map[$tid]) ? (int) $id_map[$tid] : 0;
        if (!$mid) continue;
        $parent_orig = isset($st['parent']) ? (int) $st['parent'] : 0;
        $parent_mapped = 0;
        if ($parent_orig !== 0) {
            $parent_mapped = isset($id_map[$parent_orig]) ? (int) $id_map[$parent_orig] : 0;
            if (!$parent_mapped) $errors[] = "rollback term $tid parent $parent_orig could not be restored";
        }
        $r = wp_update_term($mid, 'product_cat', array(
            'name' => $st['name'], 'slug' => $st['slug'],
            'description' => $st['description'], 'parent' => $parent_mapped));
        if (is_wp_error($r)) $errors[] = "rollback restore term definition $tid: " . $r->get_error_message();
    }
    // 5) Polylang language + translation groups, remapped.
    foreach ($orig_terms as $tid => $st) {
        $mid = isset($id_map[$tid]) ? (int) $id_map[$tid] : 0;
        if (!$mid) continue;
        if (!empty($st['pll_lang'])) {
            if (!function_exists('pll_set_term_language') || !function_exists('pll_get_term_language')) {
                $errors[] = "rollback term $tid Polylang language {$st['pll_lang']} cannot restore (Polylang absent)";
            } else {
                pll_set_term_language($mid, $st['pll_lang']);
                if (pll_get_term_language($mid) !== $st['pll_lang']) {
                    $errors[] = "rollback term $tid Polylang language not persisted";
                }
            }
        }
        if (is_array($st['pll_translations']) && $st['pll_translations']) {
            if (!function_exists('pll_save_term_translations')) {
                $errors[] = "rollback term $tid Polylang translations cannot restore (Polylang absent)";
            } else {
                $remapped = array();
                foreach ($st['pll_translations'] as $lang => $ttid) {
                    $ttid = (int) $ttid;
                    if (isset($id_map[$ttid]) && $id_map[$ttid]) $remapped[$lang] = (int) $id_map[$ttid];
                    else $errors[] = "rollback term $tid Polylang translation $lang->$ttid cannot remap";
                }
                if (count($remapped) === count($st['pll_translations'])) {
                    pll_save_term_translations($remapped);
                }
            }
        }
    }
    // 6) Posts: content, _weight rows (absent stays absent), relations.
    foreach ((array)($lyf_snapshot['posts'] ?? array()) as $sp) {
        $pid = (int) $sp['id'];
        $cur = get_post($pid);
        if (!$cur) { $errors[] = "rollback post $pid missing, cannot restore"; continue; }
        if ($cur->post_content !== $sp['post_content']) {
            $r = wp_update_post(array('ID' => $pid, 'post_content' => $sp['post_content']), true);
            if (is_wp_error($r)) $errors[] = "rollback post $pid content: " . $r->get_error_message();
        }
        delete_post_meta($pid, '_weight');
        if (metadata_exists('post', $pid, '_weight')) {
            $errors[] = "rollback post $pid _weight still present after delete";
        }
        foreach ((array)($sp['_weight_rows'] ?? array()) as $wrow) {
            if (!add_post_meta($pid, '_weight', $wrow, false)) {
                $errors[] = "rollback post $pid _weight row restore failed";
            }
        }
        $want_cats = array();
        foreach ((array)($sp['product_cat'] ?? array()) as $tid) {
            $tid = (int) $tid;
            if (isset($id_map[$tid]) && $id_map[$tid]) $want_cats[] = (int) $id_map[$tid];
            else $errors[] = "rollback post $pid product_cat $tid cannot remap";
        }
        $r = wp_set_object_terms($pid, $want_cats, 'product_cat', false);
        if (is_wp_error($r)) $errors[] = "rollback post $pid product_cat: " . $r->get_error_message();
        clean_post_cache($pid);
    }
    $mapped_ids = array_values(array_filter(array_map('intval', $id_map)));
    if ($mapped_ids && function_exists('wp_update_term_count_now')) {
        wp_update_term_count_now($mapped_ids, 'product_cat');
    }
    foreach ($mapped_ids as $mid) {
        if (function_exists('clean_term_cache')) clean_term_cache($mid, 'product_cat');
    }
    if (function_exists('wp_cache_flush')) wp_cache_flush();
    // 7) DB readback verification, item by item vs snapshot.
    $err = '';
    $db_term_ids = lyf_fc_db_get_col(
        "SELECT tt.term_id FROM {$wpdb->term_taxonomy} tt WHERE tt.taxonomy='product_cat'", $err);
    if ($err !== '') {
        $errors[] = "rollback verify product_cat term list query failed: $err";
    } else {
        $db_set = array_map('intval', (array) $db_term_ids); sort($db_set);
        $want_set = $mapped_ids; sort($want_set);
        if ($db_set !== $want_set) {
            $errors[] = "extra product_cat terms after rollback or missing terms: DB=["
                . implode(',', $db_set) . "] snapshot-mapped=[" . implode(',', $want_set) . "]";
        }
    }
    foreach ($orig_terms as $tid => $st) {
        $mid = isset($id_map[$tid]) ? (int) $id_map[$tid] : 0;
        if (!$mid) { $errors[] = "rollback verify term $tid ({$st['slug']}) not recreated"; continue; }
        $err = '';
        $row = lyf_fc_db_get_row($wpdb->prepare(
            "SELECT t.name,t.slug,tt.description,tt.parent,tt.count FROM {$wpdb->terms} t"
            . " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id=t.term_id"
            . " WHERE t.term_id=%d AND tt.taxonomy='product_cat'", $mid), $err);
        if ($err !== '') { $errors[] = "rollback verify term $tid query failed: $err"; continue; }
        if (!$row) { $errors[] = "rollback verify term $tid missing in DB"; continue; }
        if ($row->name !== $st['name']) $errors[] = "rollback verify term $tid name mismatch";
        if ($row->slug !== $st['slug']) $errors[] = "rollback verify term $tid slug mismatch";
        if ($row->description !== $st['description']) $errors[] = "rollback verify term $tid description mismatch";
        $parent_orig = isset($st['parent']) ? (int) $st['parent'] : 0;
        $parent_want = $parent_orig ? (isset($id_map[$parent_orig]) ? (int) $id_map[$parent_orig] : -1) : 0;
        if ((int) $row->parent !== $parent_want) $errors[] = "rollback verify term $tid parent mismatch";
        if ((int) $row->count !== (int) $st['count']) $errors[] = "rollback verify term $tid count mismatch";
        if (!empty($st['pll_lang']) && function_exists('pll_get_term_language')) {
            if (pll_get_term_language($mid) !== $st['pll_lang']) {
                $errors[] = "rollback verify term $tid Polylang language mismatch";
            }
        }
        if (is_array($st['pll_translations']) && $st['pll_translations']
            && function_exists('pll_get_term_translations')) {
            $want_tr = array();
            foreach ($st['pll_translations'] as $lang => $ttid) {
                $ttid = (int) $ttid;
                $want_tr[$lang] = isset($id_map[$ttid]) ? (int) $id_map[$ttid] : 0;
            }
            $now_tr = array_map('intval', (array) pll_get_term_translations($mid));
            ksort($want_tr); ksort($now_tr);
            if ($now_tr !== $want_tr) $errors[] = "rollback verify term $tid Polylang translations mismatch";
        }
    }
    foreach ((array)($lyf_snapshot['posts'] ?? array()) as $sp) {
        $pid = (int) $sp['id'];
        $err = '';
        $content = lyf_fc_db_get_var($wpdb->prepare(
            "SELECT post_content FROM {$wpdb->posts} WHERE ID=%d", $pid), $err);
        if ($err !== '') $errors[] = "rollback verify post $pid content query failed: $err";
        elseif ($content === null) $errors[] = "rollback verify post $pid missing in DB";
        elseif ($content !== $sp['post_content']) $errors[] = "rollback verify post $pid content mismatch";
        $err = '';
        $wrows = lyf_fc_db_get_col($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key='_weight' ORDER BY meta_id ASC",
            $pid), $err);
        if ($err !== '') {
            $errors[] = "rollback verify post $pid _weight query failed: $err";
        } elseif (array_map('strval', (array) $wrows) !== array_map('strval', (array)($sp['_weight_rows'] ?? array()))) {
            $errors[] = "_weight rows mismatch after rollback post $pid";
        }
        $err = '';
        $rel = lyf_fc_db_get_col($wpdb->prepare(
            "SELECT tt.term_id FROM {$wpdb->term_relationships} tr"
            . " INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=tr.term_taxonomy_id"
            . " WHERE tr.object_id=%d AND tt.taxonomy='product_cat'", $pid), $err);
        if ($err !== '') {
            $errors[] = "rollback verify post $pid product_cat query failed: $err";
        } else {
            $rel_set = array_map('intval', (array) $rel); sort($rel_set);
            $want_set = array();
            foreach ((array)($sp['product_cat'] ?? array()) as $tid) {
                $tid = (int) $tid;
                $want_set[] = isset($id_map[$tid]) ? (int) $id_map[$tid] : 0;
            }
            sort($want_set);
            if ($rel_set !== $want_set) $errors[] = "product_cat relations mismatch after rollback post $pid";
        }
    }
    if ($errors) {
        foreach ($errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
        fwrite(STDERR, "ROLLBACK NOT VERIFIED errors=" . count($errors)
            . " restore manually from $lyf_backup_file\n");
        exit(1);
    }
    echo "ROLLBACK OK VERIFIED posts=" . count((array)($lyf_snapshot['posts'] ?? array()))
        . " terms=" . count($orig_terms)
        . " match original snapshot (content/_weight/category definitions/relations, cache cleared, DB re-read)\n";
    exit(1);
}
function lyf_set_terms_verified($pid, $term_ids, $label) {
    $r = wp_set_object_terms($pid, array_map('intval', (array)$term_ids), 'product_cat', true);
    if (is_wp_error($r)) lyf_fail_stop("$label wp_set_object_terms: " . $r->get_error_message());
    $cur = wp_get_object_terms($pid, 'product_cat', array('fields' => 'ids'));
    if (is_wp_error($cur)) lyf_fail_stop("$label wp_get_object_terms: " . $cur->get_error_message());
    $cur = array_map('intval', (array)$cur);
    foreach ((array)$term_ids as $tid) if (!in_array((int)$tid, $cur, true)) lyf_fail_stop("$label term $tid not present after set (post $pid)");
}

function lyf_page($slug) {
    global $warn;
    $p = get_page_by_path($slug, OBJECT, 'page');
    if (!$p) { echo "WARN page not found: $slug\n"; $warn++; }
    return $p;
}
function lyf_update($post, $new, $label) {
    global $changed;
    if ($new === $post->post_content) { echo "SKIP $label (already)\n"; return; }
    $r = wp_update_post(array('ID' => $post->ID, 'post_content' => $new), true);
    if (is_wp_error($r)) lyf_fail_stop("$label: " . $r->get_error_message());
    clean_post_cache($post->ID);
    $back = get_post($post->ID);
    if (!$back || $back->post_content !== $new) lyf_fail_stop("$label readback mismatch (post {$post->ID})");
    $changed++; echo "CHANGE $label (post {$post->ID})\n";
    $post->post_content = $new;
}
function lyf_rep($post, $pairs, $label) { // pairs: [old,new][]
    $c = $post->post_content;
    foreach ($pairs as $pr) { $c = str_replace($pr[0], $pr[1], $c); }
    lyf_update($post, $c, $label);
}

/* ---------- 1+2. Categories: KO merge double-slug, EN/JA create+assign ---------- */
$lines = array( // key => [ko name, en name, ja name, en slug, ja slug, product base slugs]
    'cream' => array('크림 라인', 'Cream Line', 'クリームライン', 'cream-line-en', 'cream-line-ja', array('cream-cloud', 'mist-blue')),
    'sound' => array('사운드 라인', 'Sound Line', 'サウンドライン', 'sound-line-en', 'sound-line-ja', array('honey-bubble')),
    'mini'  => array('미니 라인', 'Mini Line', 'ミニライン', 'mini-line-en', 'mini-line-ja', array('soft-touch-mini')),
    'gift'  => array('기프트 세트', 'Gift Set', 'ギフトセット', 'gift-set-en', 'gift-set-ja', array('yellow-flower-set')),
);
$term_ids = array(); // key => [ko=>id,en=>id,ja=>id]
foreach ($lines as $key => $L) {
    // KO term: prefer non -ko slug term with that name
    // Reset per line: a stale $dup from a previous line must never be
    // merged/deleted again under this line's $ko.
    $ko = null; $dup = null;
    $candidates = get_terms(array('taxonomy' => 'product_cat', 'hide_empty' => false, 'name' => $L[0]));
    if (is_wp_error($candidates)) lyf_fail_stop("get_terms $key: " . $candidates->get_error_message());
    foreach ($candidates as $t) {
        $slug = urldecode($t->slug);
        echo "TERM ko-candidate $key id={$t->term_id} slug=$slug count={$t->count} lang=" . (function_exists('pll_get_term_language') ? (pll_get_term_language($t->term_id) ?: '(none)') : 'no-polylang') . "\n";
        if (substr($slug, -3) !== '-ko') { $ko = $t; }
        else { $dup = $t; }
    }
    if (!$ko) {
        $r = wp_insert_term($L[0], 'product_cat');
        if (is_wp_error($r) || empty($r['term_id'])) lyf_fail_stop("create KO term $key: " . (is_wp_error($r) ? $r->get_error_message() : 'no term_id returned'));
        $ko = get_term($r['term_id'], 'product_cat');
        if (!$ko || is_wp_error($ko)) lyf_fail_stop("created KO term $key not readable");
        echo "CHANGE created KO term $key\n"; $changed++;
    }
    // merge duplicate -ko into main
    if (!empty($dup) && $ko && $dup->term_id !== $ko->term_id) {
        $dup_objects = get_objects_in_term($dup->term_id, 'product_cat');
        if (is_wp_error($dup_objects)) lyf_fail_stop("get_objects_in_term dup $key: " . $dup_objects->get_error_message());
        foreach ($dup_objects as $pid) {
            lyf_set_terms_verified($pid, array((int) $ko->term_id), "merge dup $key");
            echo "CHANGE product $pid moved dup-term {$dup->term_id} -> {$ko->term_id}\n"; $changed++;
        }
        $del = wp_delete_term($dup->term_id, 'product_cat');
        if ($del !== true) lyf_fail_stop("delete dup term {$dup->term_id}");
        $dup_err = '';
        $dup_left = lyf_fc_db_get_var($wpdb->prepare(
            "SELECT tt.term_id FROM {$wpdb->term_taxonomy} tt WHERE tt.term_id=%d AND tt.taxonomy='product_cat'",
            $dup->term_id), $dup_err);
        if ($dup_err !== '') lyf_fail_stop("verify dup term {$dup->term_id} delete query failed: $dup_err");
        if ($dup_left !== null) lyf_fail_stop("dup term {$dup->term_id} still exists after delete");
        echo "CHANGE deleted duplicate term {$dup->term_id} ({$dup->slug})\n"; $changed++;
    }
    $ids = array('ko' => $ko ? (int) $ko->term_id : 0);
    foreach (array('en' => array($L[1], $L[3]), 'ja' => array($L[2], $L[4])) as $lang => $ns) {
        $t = get_term_by('slug', $ns[1], 'product_cat');
        if (!$t) {
            $r = wp_insert_term($ns[0], 'product_cat', array('slug' => $ns[1]));
            if (is_wp_error($r)) lyf_fail_stop("create $lang term {$ns[1]}: " . $r->get_error_message());
            else { $t = get_term($r['term_id'], 'product_cat'); if (!$t || is_wp_error($t)) lyf_fail_stop("created $lang term {$ns[1]} not readable"); echo "CHANGE created $lang term {$ns[0]} ({$ns[1]}) id={$t->term_id}\n"; $changed++; }
        } else { echo "SKIP $lang term {$ns[1]} exists id={$t->term_id}\n"; }
        $ids[$lang] = $t ? (int) $t->term_id : 0;
    }
    // language assignment (likely root cause of KO archive 404: terms 16-19 without ko language)
    if (function_exists('pll_set_term_language')) {
        foreach ($ids as $lang => $tid) {
            if ($tid && pll_get_term_language($tid) !== $lang) {
                pll_set_term_language($tid, $lang);
                if (pll_get_term_language($tid) !== $lang) lyf_fail_stop("pll_set_term_language term $tid -> $lang not persisted");
                echo "CHANGE term $tid language -> $lang\n"; $changed++;
            } else { echo "SKIP term $tid language already $lang\n"; }
        }
        if (function_exists('pll_save_term_translations') && $ids['ko'] && $ids['en'] && $ids['ja']) {
            pll_save_term_translations($ids);
            if (function_exists('pll_get_term_translations')) {
                $back = pll_get_term_translations($ids['ko']);
                foreach ($ids as $l2 => $t2) if ((int)($back[$l2] ?? 0) !== (int)$t2) lyf_fail_stop("pll_save_term_translations $key $l2 mismatch");
            }
            echo "CHANGE term translations linked $key " . json_encode($ids) . "\n";
        }
    } else { echo "WARN Polylang functions absent; language not set for $key\n"; }
    $term_ids[$key] = $ids;
    // assign EN/JA products (KO products already assigned; cream/mist handled by merge)
    foreach (array('en', 'ja') as $lang) {
        foreach ($L[5] as $base) {
            $slug = $base . '-' . $lang;
            $prod = get_page_by_path($slug, OBJECT, 'product');
            if (!$prod) { echo "WARN product not found $slug\n"; $warn++; continue; }
            $cur = wp_get_object_terms($prod->ID, 'product_cat', array('fields' => 'ids'));
            if (is_wp_error($cur)) lyf_fail_stop("assign $slug cats read: " . $cur->get_error_message());
            if (in_array($ids[$lang], array_map('intval', $cur), true)) { echo "SKIP $slug already in cat {$ids[$lang]}\n"; }
            else { lyf_set_terms_verified($prod->ID, array($ids[$lang]), "assign $slug"); echo "CHANGE $slug -> cat {$ids[$lang]}\n"; $changed++; }
        }
    }
}
// KO products sanity: each in its line term
$ko_map = array('cream' => null, 'sound' => null, 'mini' => null, 'gift' => null);
foreach (get_posts(array('post_type' => 'product', 'posts_per_page' => -1, 'post_status' => 'publish')) as $prod) {
    $cats = wp_get_object_terms($prod->ID, 'product_cat', array('fields' => 'ids'));
    if (is_wp_error($cats)) lyf_fail_stop("product cats read {$prod->ID}: " . $cats->get_error_message());
    echo "PRODUCT {$prod->ID} " . urldecode($prod->post_name) . " cats=" . implode(',', $cats) . "\n";
}
if (function_exists('wp_update_term_count_now')) {
    $all = array(); foreach ($term_ids as $ids) { $all = array_merge($all, array_values($ids)); }
    wp_update_term_count_now(array_filter($all), 'product_cat');
}

/* ---------- 3. JA tokushoho timing + ¥990 (shipping page + terms) ---------- */
if ($p = lyf_page('tokushoho')) {
    lyf_rep($p, array(
        array('引渡時期: 決済確認後、通常5–10営業日以内の発送を予定します。',
              '引渡時期: 決済確認後1〜2営業日以内に発送し、発送後5〜10営業日でお届け予定です。'),
        array('引渡時期: 決済確認後、通常5-10営業日以内の発送を予定します。',
              '引渡時期: 決済確認後1〜2営業日以内に発送し、発送後5〜10営業日でお届け予定です。'),
        // GPT c8fda98 P2: pages already converted by an earlier run carry
        // the old 5〜12 target; match that source too so re-runs converge.
        array('引渡時期: 決済確認後1〜2営業日以内に発送し、発送後5〜12営業日でお届け予定です。',
              '引渡時期: 決済確認後1〜2営業日以内に発送し、発送後5〜10営業日でお届け予定です。'),
    ), 'ja tokushoho timing');
    if (strpos($p->post_content, '990円') === false) echo "WARN tokushoho still lacks 990\n"; else echo "OK tokushoho has 990\n";
}
if ($p = lyf_page('shipping-returns-ja')) {
    lyf_rep($p, array(
        array('<p>送料はチェックアウト時に表示されます。追跡番号は発送後にメールでお知らせします。</p>',
              '<p>日本国内の送料は990円（税込）です。税込6,000円以上のご注文で送料無料です。追跡番号は発送後にメールでお知らせします。</p>'),
    ), 'ja shipping 990');
}
if ($p = lyf_page('terms-ja')) {
    $c = $p->post_content;
    if (strpos($c, '990円') === false) {
        // GPT c8fda98 P2: target transit is 5〜10; match both the old
        // 5〜12 source and an already-5〜10 source (wp-shipping-5-10 may
        // have run first), otherwise the ¥990 sentence never lands.
        $c = str_replace('お届けは発送後5〜12営業日が目安です。</p>',
            'お届けは発送後5〜10営業日が目安です。日本国内の送料は990円（税込）、税込6,000円以上のご注文で送料無料です。</p>', $c);
        $c = str_replace('お届けは発送後5〜10営業日が目安です。</p>',
            'お届けは発送後5〜10営業日が目安です。日本国内の送料は990円（税込）、税込6,000円以上のご注文で送料無料です。</p>', $c);
        lyf_update($p, $c, 'ja terms 990');
    } elseif (strpos($c, 'お届けは発送後5〜12営業日が目安です。') !== false) {
        // Earlier run already added ¥990 with the old 5〜12 target.
        lyf_update($p, str_replace('お届けは発送後5〜12営業日が目安です。',
            'お届けは発送後5〜10営業日が目安です。', $c), 'ja terms transit 5-10');
    } else echo "SKIP ja terms 990 already\n";
}

/* ---------- 4+5. EN shipping returns section + EN terms order ---------- */
if ($p = lyf_page('shipping-returns-en')) {
    if (strpos($p->post_content, 'Returns and refunds') === false) {
        $add = "\n<h2>Returns and refunds</h2>\n"
            . "<p>For quality issues, wrong items or damage, contact us within 7 days of delivery with your order number and photos or video. After confirmation you do not need to return the item; we will reship or refund within 3 business days to the original payment method.</p>\n"
            . "<p>Change-of-mind returns are accepted only for unopened, unused items within 7 days of delivery, and round-trip return shipping is paid by the buyer. Please contact us before sending anything back.</p>\n";
        // insert before Tracking section if present, else append
        $c = $p->post_content;
        $c = (strpos($c, '<h2>Tracking') !== false) ? str_replace('<h2>Tracking', $add . '<h2>Tracking', $c) : $c . $add;
        lyf_update($p, $c, 'en shipping returns section');
    } else echo "SKIP en shipping returns section exists\n";
}
if ($p = lyf_page('terms-en')) {
    $c = $p->post_content;
    $i6 = strpos($c, '<h2>6. Liability'); $i5 = strpos($c, '<h2>5. Returns');
    if ($i6 !== false && $i5 !== false && $i6 < $i5) {
        $block6 = substr($c, $i6, $i5 - $i6);
        $rest = substr($c, $i5);
        // 5-block runs to next h2 or end
        $next = strpos($rest, '<h2>', 5);
        $block5 = ($next === false) ? $rest : substr($rest, 0, $next);
        $tail = ($next === false) ? '' : substr($rest, $next);
        $c = substr($c, 0, $i6) . $block5 . $block6 . $tail;
        lyf_update($p, $c, 'en terms section order 5 before 6');
    } else echo "SKIP en terms order already 5 before 6 (or headings not found)\n";
}

/* ---------- 6. Change-of-mind round-trip shipping = buyer, all languages ---------- */
if ($p = lyf_page('refund_returns')) {
    lyf_rep($p, array(
        array('국제 반품 배송비는 고객 부담일 수 있습니다.', '왕복 배송비는 구매자가 부담합니다.'),
    ), 'ko refund_returns round-trip buyer');
}
// returns-refunds / shipping-return already state 왕복 배송비는 구매자가 부담합니다 (verified) - assert only
foreach (array('returns-refunds', 'shipping-return') as $slug) {
    if ($p = lyf_page($slug)) echo (strpos($p->post_content, '왕복 배송비는 구매자가 부담합니다') !== false ? "OK $slug round-trip buyer already\n" : "WARN $slug round-trip sentence missing\n");
}
if ($p = lyf_page('terms-en')) {
    if (strpos($p->post_content, 'round-trip') === false) {
        $c = str_replace('We will reship or refund within 3 business days to the original payment method.</p>',
            'We will reship or refund within 3 business days to the original payment method.</p>' . "\n"
            . '<p>Change-of-mind returns are accepted only for unopened, unused items within 7 days of delivery, and round-trip return shipping is paid by the buyer.</p>', $p->post_content);
        lyf_update($p, $c, 'en terms round-trip buyer');
    } else echo "SKIP en terms round-trip already\n";
}
foreach (array('shipping-returns-ja', 'terms-ja') as $slug) {
    if ($p = lyf_page($slug)) {
        if (strpos($p->post_content, '往復送料') === false) {
            $add = '<p>お客様都合による返品は未開封・未使用品に限り、到着後7日以内にご連絡ください。往復送料はお客様のご負担となります。</p>' . "\n";
            $c = $p->post_content;
            // shipping page: before contact line; terms: append at end of returns section (end of content)
            if ($slug === 'shipping-returns-ja' && strpos($c, '<p>お問い合わせ') !== false) {
                $c = str_replace('<p>お問い合わせ', $add . '<p>お問い合わせ', $c);
            } else { $c = rtrim($c) . "\n" . $add; }
            lyf_update($p, $c, "$slug round-trip buyer");
        } else echo "SKIP $slug round-trip already\n";
    }
}

/* ---------- 7. PCCC weak wording -> required + privacy pages ---------- */
if ($p = lyf_page('faq')) {
    lyf_rep($p, array(
        array('해외 발송 상품의 통관을 위해 필요할 수 있으니 주문 시 입력해 주세요.',
              '한국 주소로 주문하실 때는 개인통관고유부호(PCCC) 입력이 필수입니다. 결제 시 반드시 입력해 주세요.'),
    ), 'ko faq PCCC required');
}
if ($p = lyf_page('shipping-policy')) {
    lyf_rep($p, array(
        array('해외에서 발송되는 상품의 경우 통관을 위해 개인통관고유부호가 필요할 수 있습니다. 주문 시 정확히 입력해 주세요.',
              '한국 주소로 주문하실 때는 통관을 위해 개인통관고유부호(PCCC) 입력이 필수입니다. 주문 시 정확히 입력해 주세요.'),
    ), 'ko shipping-policy PCCC required');
}
$privacy_add = array(
    'privacy-policy' => array('이름, 주소, 전화번호, 이메일과 주문 내역을 수집합니다.',
        '이름, 주소, 전화번호, 이메일과 주문 내역을 수집합니다. 한국 주소로 주문하시는 경우 통관을 위해 개인통관고유부호(PCCC)도 수집하며, PCCC는 통관 목적으로만 이용하고 마케팅에는 이용하지 않습니다.'),
    'privacy-en' => array('Name, address, phone, email and order details for fulfilment.',
        'Name, address, phone, email and order details for fulfilment. For orders shipped to a Korean address we also collect your Personal Customs Clearance Code (PCCC), used only for customs clearance and never for marketing.'),
    'privacy-ja' => array('氏名、住所、電話番号、メールアドレスと注文内容を取得します。',
        '氏名、住所、電話番号、メールアドレスと注文内容を取得します。韓国住所への配送の場合は通関のため個人通関固有符号（PCCC）も取得し、PCCCは通関目的のみに利用し、マーケティングには利用しません。'),
);
foreach ($privacy_add as $slug => $pr) {
    if ($p = lyf_page($slug)) {
        if (strpos($p->post_content, 'PCCC') !== false) echo "SKIP $slug PCCC already in body\n";
        else lyf_rep($p, array($pr), "$slug privacy PCCC");
    }
}

/* ---------- 8. Brand page: remove animal/fruit shapes line (3 languages) ---------- */
$brand = array(
    'brand-story' => array('<li>책상 위에 두고 가볍게 만지고 싶다면 작은 동물·과일 모양</li>', ''),
    'brand-story-en' => array('<li>For a desk companion: small animal and fruit shapes</li>', ''),
    'brand-story-ja' => array('<li>デスクで気軽に触りたいなら小さな動物・フルーツ型</li>', ''),
);
foreach ($brand as $slug => $pr) {
    if ($p = lyf_page($slug)) {
        // tolerate li with attributes / different inner spacing: regex fallback
        $c = str_replace($pr[0], '', $p->post_content);
        if ($c === $p->post_content) {
            $kw = ($slug === 'brand-story') ? '작은 동물' : (($slug === 'brand-story-en') ? 'small animal' : '小さな動物');
            $c = preg_replace('/<li[^>]*>[^<]*' . preg_quote($kw, '/') . '[^<]*<\/li>\s*/u', '', $c);
        }
        lyf_update($p, $c, "$slug remove animal/fruit line");
    }
}

/* ---------- 9. KO terms: 스퀴시 장난감 -> 실리콘 말랑이 ---------- */
if ($p = lyf_page('terms')) {
    lyf_rep($p, array(
        array('실리콘으로 만든 스퀴시 장난감이며', '실리콘으로 만든 말랑이(성인용 스트레스 해소 용품)이며'),
        array('스퀴시 장난감', '실리콘 말랑이'),
    ), 'ko terms 말랑이');
}

/* ---------- 12. FAQ size contradiction: real size/weight lines EN/JA + Woo weight all 15 ---------- */
$specs = array( // base => [en line, ja line, weight kg]
    'cream-cloud' => array('Size: 9cm diameter × 5.5cm high (±0.5cm) · Weight: approx. 180g',
                           'サイズ: 直径9cm × 高さ5.5cm（±0.5cm）・ 重さ: 約180g', '0.18'),
    'mist-blue' => array('Size: 10cm diameter × 4cm high (±0.5cm) · Weight: approx. 220g',
                         'サイズ: 直径10cm × 高さ4cm（±0.5cm）・ 重さ: 約220g', '0.22'),
    'honey-bubble' => array('Size: 8.5cm diameter × 6cm high (±0.5cm) · Weight: approx. 200g',
                            'サイズ: 直径8.5cm × 高さ6cm（±0.5cm）・ 重さ: 約200g', '0.20'),
    'soft-touch-mini' => array('Size: 6cm diameter × 3.5cm high each (±0.5cm), set of 2 · Weight: approx. 150g total',
                               'サイズ: 1個あたり直径6cm × 高さ3.5cm（±0.5cm）、2個入り・ 重さ: 合計約150g', '0.15'),
    'yellow-flower-set' => array('Box size: 22 × 16 × 8cm (Cream, Mist and Honey, 1 each) · Weight: approx. 600g',
                                 'ボックスサイズ: 22 × 16 × 8cm（クリーム・ミスト・ハニー各1個）・ 重さ: 約600g', '0.60'),
);
foreach ($specs as $base => $sp) {
    foreach (array('en' => $sp[0], 'ja' => $sp[1]) as $lang => $line) {
        $prod = get_page_by_path($base . '-' . $lang, OBJECT, 'product');
        if (!$prod) { echo "WARN product $base-$lang not found\n"; $warn++; continue; }
        if (strpos($prod->post_content, 'lyf-size-weight') === false) {
            lyf_update($prod, rtrim($prod->post_content) . "\n<p class=\"lyf-size-weight\">" . $line . "</p>\n", "$base-$lang size/weight line");
        } else echo "SKIP $base-$lang size/weight line exists\n";
    }
}
// weight meta for all 15 (KO specs are source of truth)
$ko_slugs = array('cream-cloud' => '크림-클라우드-스퀴시', 'mist-blue' => '미스트-블루-라운드-스퀴시',
    'honey-bubble' => '허니-버블-사운드-스퀴시', 'soft-touch-mini' => '소프트-터치-미니-세트-2개입',
    'yellow-flower-set' => '노란꽃-리추얼-세트-3종');
foreach ($specs as $base => $sp) {
    foreach (array($ko_slugs[$base], $base . '-en', $base . '-ja') as $slug) {
        $prod = get_page_by_path($slug, OBJECT, 'product');
        if (!$prod) { echo "WARN weight product $slug not found\n"; $warn++; continue; }
        $cur = get_post_meta($prod->ID, '_weight', true);
        if ((string) $cur === $sp[2]) { echo "SKIP weight $slug already {$sp[2]}\n"; continue; }
        update_post_meta($prod->ID, '_weight', $sp[2]);
        if ((string) get_post_meta($prod->ID, '_weight', true) !== $sp[2]) lyf_fail_stop("weight readback $slug");
        echo "CHANGE weight $slug $cur -> {$sp[2]}kg\n"; $changed++;
    }
}

/* ---------- 13. DDP wording -> neutral USD 150 sentence (KO content; EN/JA Korea note) ---------- */
$ddp_pairs = array(
    array('✓ DDP 배송 — 관세·부가세 포함', '한국 배송 관세 안내'),
    array('DDP 배송 — 관세·부가세 포함', '한국 배송 관세 안내'),
    array('중국–한국 전용 배송(DDP, 관세·부가세 포함)', '중국–한국 전용 배송'),
    array('미화 $150 이하 주문은 별도 관세 없이 받으실 수 있습니다. $150를 초과하면 전체 금액(CIF 기준)에 관세·부가세가 부과될 수 있습니다.',
          '미화 $150 이하 주문은 목록통관 시 별도 관세 없이 받으실 수 있습니다(품목별 상이). $150를 초과하면 전체 금액(CIF 기준)에 관세·부가세가 부과될 수 있으며 수령인 부담이 될 수 있으니, 결제 전 주문 금액을 확인해 주세요.'),
    array('표시 가격 기준으로 배송되며, 미화 150달러 이하 주문은 별도 관세 없이 받으실 수 있습니다. 150달러를 초과하는 주문은 전체 금액(CIF 기준)에 관세·부가세가 부과될 수 있으니 결제 전 주문 금액을 확인해 주세요.',
          '미화 150달러 이하 주문은 목록통관 시 별도 관세 없이 받으실 수 있습니다(품목별 상이). 150달러를 초과하는 주문은 전체 금액(CIF 기준)에 관세·부가세가 부과될 수 있으며 수령인 부담이 될 수 있으니, 결제 전 주문 금액을 확인해 주세요.'),
    array('미화 150달러 이하 주문은 별도의 관세가 부과되지 않습니다.',
          '미화 150달러 이하 주문은 목록통관 시 별도 관세가 부과되지 않습니다(품목별 상이).'),
    array('1회 주문 금액이 미화 150달러를 초과하면 관세 및 부가세가 발생할 수 있습니다. 이때 세금은 초과분이 아니라 주문 전체 금액(CIF 기준)으로 부과될 수 있으니, 결제 전에 주문 금액을 확인해 주세요.',
          '1회 주문 금액이 미화 150달러를 초과하면 관세 및 부가세가 발생할 수 있으며 수령인 부담이 될 수 있습니다. 이때 세금은 초과분이 아니라 주문 전체 금액(CIF 기준)으로 부과될 수 있으니, 결제 전에 주문 금액을 확인해 주세요.'),
);
$all = get_posts(array('post_type' => array('page', 'product'), 'posts_per_page' => -1, 'post_status' => 'publish'));
foreach ($all as $post) {
    if (strpos($post->post_content, 'DDP') === false && strpos($post->post_content, '150달러') === false && strpos($post->post_content, '$150') === false) continue;
    $c = $post->post_content;
    foreach ($ddp_pairs as $pr) $c = str_replace($pr[0], $pr[1], $c);
    if (strpos($c, 'DDP') !== false) echo "WARN DDP remains in {$post->post_type} " . urldecode($post->post_name) . " (manual check)\n";
    lyf_update($post, $c, 'DDP neutral ' . urldecode($post->post_name));
}
// EN/JA: no DDP claim existed; add neutral Korea-customs note to shipping pages (idempotent marker)
$en_note = '<p class="lyf-korea-customs">Orders shipped to Korea: orders of USD 150 or less generally clear customs without separate duty (varies by item). Orders over USD 150 may be charged customs duty and VAT on the full amount (CIF basis), which may be payable by the recipient. Please check your order total before payment.</p>';
$ja_note = '<p class="lyf-korea-customs">韓国への配送について：米ドル150ドル以下のご注文は、通常、別途関税なしで通関できます（品目により異なります）。150ドルを超えるご注文は、全体金額（CIF基準）に関税・付加価値税が課される場合があり、受取人のご負担となる場合があります。決済前に注文金額をご確認ください。</p>';
if ($p = lyf_page('shipping-returns-en')) {
    if (strpos($p->post_content, 'lyf-korea-customs') === false) lyf_update($p, rtrim($p->post_content) . "\n" . $en_note . "\n", 'en shipping USD150 neutral note');
    else echo "SKIP en USD150 note exists\n";
}
if ($p = lyf_page('shipping-returns-ja')) {
    if (strpos($p->post_content, 'lyf-korea-customs') === false) lyf_update($p, rtrim($p->post_content) . "\n" . $ja_note . "\n", 'ja shipping USD150 neutral note');
    else echo "SKIP ja USD150 note exists\n";
}

/* ---------- 14. PCCC renewal wording unified (#23, neutral) ---------- */
// Canonical (same sentence in wp/wp-ddp-pccc.php guide and Shopify
// shopify-pages-source.py pccc-guide): birthday +/-30 days renewal,
// may be cancelled after the window. Normalize older variants in place.
$lyf_renew_canonical = 'PCCC는 매년 본인 생일 전후 30일 이내에 갱신해 주세요. 갱신 기간이 지나면 PCCC가 해지될 수 있으니, 주문 전에 유효한지 확인해 주세요.';
$lyf_renew_variants = array(
    '2027년부터 PCCC는 매년 생일 전후 30일 이내에 갱신이 필요합니다. 기간 내 갱신하지 않으면 만료 후 자동 해지될 수 있으니, 주문 전에 유효한지 확인해 주세요.',
    'PCCC 유효기간은 발급 시점에 따라 다릅니다. 2026년 이후 신규 발급분은 발급일로부터 1년, 2026년 이전 발급분은 2027년 본인 생일이 최초 만료일입니다. 정보 변경·재발급 시에는 그 시점부터 유효기간이 다시 계산됩니다. 만료일 전후 갱신 기간 내에 갱신하지 않으면 자동 해지될 수 있으니, 주문 전에 본인 PCCC의 만료일을 확인해 주세요.',
);
foreach (get_posts(array('post_type' => array('page', 'product'), 'posts_per_page' => -1,
        'post_status' => array('publish', 'draft', 'private', 'pending'))) as $rp) {
    $c = $rp->post_content;
    foreach ($lyf_renew_variants as $variant) $c = str_replace($variant, $lyf_renew_canonical, $c);
    if ($c !== $rp->post_content) lyf_update($rp, $c, 'PCCC renewal wording ' . urldecode($rp->post_name));
}

flush_rewrite_rules(false);
if (function_exists('wp_cache_flush')) wp_cache_flush();
echo "DONE changed=$changed warn=$warn backup=$lyf_backup_file\n";
if ($warn) { echo "DONE WITH $warn WARNINGS (missing targets above)\n"; exit(1); }
