<?php
// 2027-01-02 tan caught: old brand-story pages still visitor-visible
// with discontinued-product copy (크림 클라우드 스퀴시 / 다종 세트),
// while the synced brand page is slug about-us (Shopify-identical).
// Choice: content-sync, not redirect. A redirect needs a persistent
// runtime hook; syncing title+content from the about-us translation
// group into the old slugs is self-contained in this script and fully
// verifiable by DB read-back hash. Old slugs keep working, old copy
// is gone. Footer links themselves are fixed separately
// (wp-footer-shopify-sync.php + lyf-fix runtime footer resolve
// about-us by slug/translation, never brand-story).
// Run as www-data: wp --path=/var/www/wp-test eval-file wp-brand-story-redirect.php
// Idempotent. Backup: option lyf_brand_story_backup_20270102 (first
// run) + lyf_brand_story_backup_latest (every run), persisted and
// read-back verified BEFORE any write; any failure rolls back to the
// snapshot and verifies, alarm + exit 1 on mismatch. Query failure
// is never read as "page absent" (last_error helpers).
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }

function lyf_brand_db_get_var($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $v = $wpdb->get_var($sql);
    $err = $wpdb->last_error;
    return $v;
}
function lyf_brand_db_get_row($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $v = $wpdb->get_row($sql);
    $err = $wpdb->last_error;
    return $v;
}
function lyf_brand_backup_verified($name, $value) {
    global $wpdb;
    update_option($name, $value, false);
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    $err = '';
    $raw = lyf_brand_db_get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name), $err);
    if ($err !== '' || $raw === null) return false;
    $back = maybe_unserialize($raw);
    return hash_equals(hash('sha256', serialize($back)),
                       hash('sha256', serialize($value)));
}
function lyf_brand_backup_readable($name) {
    global $wpdb;
    $err = '';
    $raw = lyf_brand_db_get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name), $err);
    if ($err !== '' || $raw === null || $raw === '') return false;
    $back = maybe_unserialize($raw);
    return $back !== false && $back !== null && $back !== array() && $back !== '';
}

// Resolve source (about-us translation group) and targets (old slugs)
// BEFORE any write. Missing source/translation = fail-closed.
$old_slugs = array('ko' => 'brand-story', 'ja' => 'brand-story-ja',
                   'en' => 'brand-story-en');
$old_markers = array('크림 클라우드', '다종 세트', 'Cream Cloud');
$errors = array();
$ko_source = get_page_by_path('about-us');
if (!$ko_source) {
    fwrite(STDERR, "PREFLIGHT FAIL about-us source page not found; no writes made\n");
    exit(1);
}
$translations = function_exists('pll_get_post_translations')
    ? (array) pll_get_post_translations($ko_source->ID) : array();
$sources = array(); $targets = array(); $snapshot = array();
foreach (array('ko', 'ja', 'en') as $lang) {
    $src_id = ($lang === 'ko') ? (int) $ko_source->ID
        : (isset($translations[$lang]) ? (int) $translations[$lang] : 0);
    if (!$src_id) {
        $errors[] = "$lang about-us translation unresolved via pll_get_post_translations; fail-closed";
        continue;
    }
    $src = get_post($src_id);
    if (!$src || $src->post_status !== 'publish') {
        $errors[] = "$lang about-us source id=$src_id not published";
        continue;
    }
    if (function_exists('pll_get_post_language')) {
        $pl = pll_get_post_language($src_id);
        if ($pl !== $lang)
            $errors[] = "$lang about-us source id=$src_id polylang=" . ($pl ?: 'none') . " mismatch";
    }
    foreach ($old_markers as $m) {
        if (strpos($src->post_content, $m) !== false)
            $errors[] = "$lang about-us source still contains discontinued copy marker: $m";
    }
    $sources[$lang] = $src;
    $old = get_page_by_path($old_slugs[$lang]);
    if (!$old) {
        // Absent is fine only when the DB confirms absence.
        global $wpdb;
        $err = '';
        $row = lyf_brand_db_get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_name=%s AND post_type='page'",
            $old_slugs[$lang]), $err);
        if ($err !== '') {
            $errors[] = "$lang {$old_slugs[$lang]} absence check query failed: $err";
        } elseif ($row !== null) {
            $errors[] = "$lang {$old_slugs[$lang]} exists id=$row but get_page_by_path missed it";
        } else {
            echo "ABSENT $lang {$old_slugs[$lang]} confirmed in DB, nothing to sync\n";
            $snapshot[$lang] = array('existed' => false, 'slug' => $old_slugs[$lang]);
        }
        continue;
    }
    $targets[$lang] = $old;
    $snapshot[$lang] = array('existed' => true, 'ID' => (int) $old->ID,
        'slug' => $old->post_name, 'title' => $old->post_title,
        'content' => $old->post_content, 'status' => $old->post_status);
    echo "TARGET $lang {$old_slugs[$lang]} id={$old->ID} source about-us id=$src_id slug={$src->post_name}\n";
}
if ($errors) {
    foreach ($errors as $e) fwrite(STDERR, "PREFLIGHT FAIL $e\n");
    fwrite(STDERR, "PREFLIGHT FAIL no writes made\n");
    exit(1);
}

// Verified backup before writes.
$backup_ok = true;
if (!lyf_brand_backup_readable('lyf_brand_story_backup_20270102')) {
    $backup_ok = lyf_brand_backup_verified('lyf_brand_story_backup_20270102', $snapshot);
    if ($backup_ok) echo "BACKUP saved+verified lyf_brand_story_backup_20270102\n";
}
if ($backup_ok) {
    $backup_ok = lyf_brand_backup_verified('lyf_brand_story_backup_latest', $snapshot);
    if ($backup_ok) echo "BACKUP saved+verified lyf_brand_story_backup_latest\n";
}
if (!$backup_ok) {
    fwrite(STDERR, "BACKUP FAIL brand-story snapshot; aborting, no writes made\n");
    exit(1);
}

function lyf_brand_rollback($snapshot) {
    $errors = array();
    foreach ($snapshot as $lang => $snap) {
        if (!$snap['existed']) continue;
        $res = wp_update_post(array('ID' => $snap['ID'],
            'post_title' => $snap['title'], 'post_content' => $snap['content'],
            'post_status' => $snap['status'], 'post_name' => $snap['slug']), true);
        if (is_wp_error($res) || !$res)
            $errors[] = "rollback write failed $lang {$snap['slug']} id={$snap['ID']}";
        clean_post_cache($snap['ID']);
    }
    // Verify rollback by DB read-back.
    global $wpdb;
    foreach ($snapshot as $lang => $snap) {
        if (!$snap['existed']) continue;
        $err = '';
        $row = lyf_brand_db_get_row($wpdb->prepare(
            "SELECT post_title, post_content, post_status, post_name FROM {$wpdb->posts} WHERE ID=%d",
            $snap['ID']), $err);
        if ($err !== '') { $errors[] = "rollback readback query failed $lang {$snap['slug']}: $err"; continue; }
        if (!$row) { $errors[] = "rollback readback missing $lang {$snap['slug']} id={$snap['ID']}"; continue; }
        if ($row->post_title !== $snap['title']
            || !hash_equals(hash('sha256', $row->post_content), hash('sha256', $snap['content']))
            || $row->post_status !== $snap['status']
            || $row->post_name !== $snap['slug'])
            $errors[] = "rollback readback mismatch $lang {$snap['slug']} id={$snap['ID']}";
    }
    return $errors;
}

// Apply: copy source title+content into old slugs (slug/status kept).
$fail = array();
foreach ($targets as $lang => $old) {
    $src = $sources[$lang];
    $res = wp_update_post(array('ID' => (int) $old->ID,
        'post_title' => $src->post_title,
        'post_content' => $src->post_content), true);
    if (is_wp_error($res) || !$res) {
        $fail[] = "write failed $lang {$old_slugs[$lang]} id={$old->ID}";
        continue;
    }
    clean_post_cache((int) $old->ID);
    echo "SYNCED $lang {$old_slugs[$lang]} id={$old->ID} <- about-us id={$src->ID}\n";
}
// Verify by DB read-back: title/content hash equals source, slug
// unchanged, discontinued markers gone.
if (!$fail) {
    global $wpdb;
    foreach ($targets as $lang => $old) {
        $src = $sources[$lang];
        $err = '';
        $row = lyf_brand_db_get_row($wpdb->prepare(
            "SELECT post_title, post_content, post_name FROM {$wpdb->posts} WHERE ID=%d",
            (int) $old->ID), $err);
        if ($err !== '') { $fail[] = "verify readback query failed $lang {$old_slugs[$lang]}: $err"; continue; }
        if (!$row) { $fail[] = "verify readback missing $lang {$old_slugs[$lang]} id={$old->ID}"; continue; }
        if ($row->post_title !== $src->post_title)
            $fail[] = "verify title mismatch $lang {$old_slugs[$lang]}";
        if (!hash_equals(hash('sha256', $row->post_content), hash('sha256', $src->post_content)))
            $fail[] = "verify content hash mismatch $lang {$old_slugs[$lang]}";
        if ($row->post_name !== $old_slugs[$lang])
            $fail[] = "verify slug changed $lang {$row->post_name} != {$old_slugs[$lang]}";
        foreach ($old_markers as $m) {
            if (strpos($row->post_content, $m) !== false)
                $fail[] = "verify discontinued marker still present $lang {$old_slugs[$lang]}: $m";
        }
    }
}
if ($fail) {
    foreach ($fail as $e) fwrite(STDERR, "FAIL $e\n");
    $rb_errors = lyf_brand_rollback($snapshot);
    if ($rb_errors) {
        foreach ($rb_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
        fwrite(STDERR, "ROLLBACK NOT VERIFIED brand-story pages, manual restore required\n");
    } else {
        fwrite(STDERR, "ROLLED BACK brand-story pages to snapshot, verified by DB read-back\n");
    }
    exit(1);
}
if (function_exists('wp_cache_flush')) wp_cache_flush();
echo "OK brand-story pages synced from about-us translation group, verified "
    . count($targets) . "/3 targets (absent slugs DB-confirmed)\n";
