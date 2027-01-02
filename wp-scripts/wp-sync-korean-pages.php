<?php
// WP Korean pages sync: identical to Shopify cleaned version.
// GPT f7532a3 P1-1 fix: preflight everything before any write
// (dependency file exists + valid JSON + all 8 keys with non-empty
// title/body + all 8 pages exist), back up originals, verify title
// AND body hash after write, roll back all pages on any failure.
// Dependency ships in this directory: wp-scripts/cleaned.json
// (byte-identical copy of shopify/cleaned-pages-20270102.json,
// enforced by wp-scripts/migration-scripts-test.php in CI).
// Run after DB backup: wp --path=/var/www/wp-test eval-file wp-sync-korean-pages.php
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }

// GPT 65c2e91 P1-1: a backup is only a backup once it is persisted
// AND read back byte-identical from the options table (update_option
// returning false also means "unchanged", so the return value alone
// proves nothing). Callers must abort BEFORE any data write when
// this returns false.
function lyf_sync_backup_verified($name, $value) {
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
function lyf_sync_backup_readable($name) {
    global $wpdb;
    $raw = $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name));
    if ($raw === null || $raw === '') return false;
    $back = maybe_unserialize($raw);
    return $back !== false && $back !== null && $back !== array() && $back !== '';
}

// GPT c8fda98 P2: rollback is only "restored" once caches are
// cleared, rows are re-read directly from DB, and every field
// matches the pre-run snapshot item by item.
function lyf_sync_rollback_verify($pages) {
    global $wpdb;
    $errors = array(); $checked = 0;
    foreach ($pages as $slug => $p) {
        clean_post_cache($p->ID);
        wp_cache_delete($p->ID, 'posts');
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT ID,post_title,post_content FROM {$wpdb->posts} WHERE ID=%d", $p->ID));
        if (!$row) { $errors[] = "$slug id={$p->ID} missing in DB after rollback"; continue; }
        if ($row->post_title !== $p->post_title) $errors[] = "$slug title mismatch after rollback";
        if (!hash_equals(hash('sha256', $row->post_content), hash('sha256', $p->post_content)))
            $errors[] = "$slug content hash mismatch after rollback";
        $checked++;
    }
    return array($checked, $errors);
}

$slugs = array('about-us','customer-service','shipping-return','safety-notice',
               'privacy-policy','faq','tactile-guide','intellectual-property-rights');
$candidates = array(__DIR__ . '/cleaned.json',
                    dirname(__DIR__) . '/shopify/cleaned-pages-20270102.json');
$file = null;
foreach ($candidates as $c) { if (is_readable($c)) { $file = $c; break; } }
if ($file === null) {
    fwrite(STDERR, "PREFLIGHT FAIL cleaned.json not found in: " . implode(', ', $candidates) . "\n");
    exit(1);
}
$raw = file_get_contents($file);
$data = json_decode($raw, true);
if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
    fwrite(STDERR, "PREFLIGHT FAIL $file invalid JSON: " . json_last_error_msg() . "\n");
    exit(1);
}
$pages = array(); $errors = array();
foreach ($slugs as $slug) {
    if (!isset($data[$slug]) || !is_array($data[$slug])
        || !isset($data[$slug]['title']) || !is_string($data[$slug]['title']) || trim($data[$slug]['title']) === ''
        || !isset($data[$slug]['body']) || !is_string($data[$slug]['body']) || trim($data[$slug]['body']) === '') {
        $errors[] = "cleaned.json missing/invalid title+body for $slug";
        continue;
    }
    $p = get_page_by_path($slug);
    if (!$p) { $errors[] = "page not found: $slug"; continue; }
    $pages[$slug] = $p;
}
if ($errors) {
    foreach ($errors as $e) fwrite(STDERR, "PREFLIGHT FAIL $e\n");
    fwrite(STDERR, "PREFLIGHT FAIL no writes made\n");
    exit(1);
}
echo "PREFLIGHT OK source=$file pages=8\n";

// Backup originals once (first run wins, so rollback target is
// pre-sync). P1-1: write must persist + read back verified, or an
// existing backup must be readable, BEFORE any page write.
if (!lyf_sync_backup_readable('lyf_korean_pages_backup_20270102')) {
    $backup = array();
    foreach ($pages as $slug => $p) {
        $backup[$slug] = array('ID' => (int) $p->ID, 'title' => $p->post_title, 'content' => $p->post_content);
    }
    if (!lyf_sync_backup_verified('lyf_korean_pages_backup_20270102', $backup)) {
        fwrite(STDERR, "BACKUP FAIL lyf_korean_pages_backup_20270102 not persisted/read-back; aborting, no writes made\n");
        exit(1);
    }
    echo "BACKUP saved+verified option lyf_korean_pages_backup_20270102\n";
} else {
    echo "BACKUP existing lyf_korean_pages_backup_20270102 readable\n";
}

$fail = 0;
foreach ($slugs as $slug) {
    $p = $pages[$slug];
    $res = wp_update_post(array('ID' => $p->ID,
        'post_title' => $data[$slug]['title'],
        'post_content' => $data[$slug]['body']), true);
    if (is_wp_error($res)) {
        echo "FAIL $slug update: " . $res->get_error_message() . "\n"; $fail++; continue;
    }
    $now = get_post($p->ID);
    $ok = $now && $now->post_title === $data[$slug]['title']
        && hash_equals(hash('sha256', $now->post_content), hash('sha256', $data[$slug]['body']));
    echo ($ok ? "OK " : "FAIL ") . "$slug id={$p->ID} title+body verified\n";
    if (!$ok) $fail++;
}
if ($fail > 0) {
    // Roll back every page to the pre-run snapshot taken above, then
    // verify: clear cache + DB re-read + item-by-item comparison.
    $rb_errors = array();
    foreach ($pages as $slug => $p) {
        $res = wp_update_post(array('ID' => $p->ID, 'post_title' => $p->post_title, 'post_content' => $p->post_content), true);
        if (is_wp_error($res) || !$res) $rb_errors[] = "$slug rollback write failed";
        echo "ROLLBACK $slug id={$p->ID}\n";
    }
    list($rb_checked, $rb_verify_errors) = lyf_sync_rollback_verify($pages);
    $rb_errors = array_merge($rb_errors, $rb_verify_errors);
    if ($rb_errors) {
        foreach ($rb_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
        fwrite(STDERR, "WP KOREAN PAGES SYNC FAIL=$fail ROLLBACK NOT VERIFIED checked=$rb_checked/" . count($pages) . " errors=" . count($rb_errors) . " manual restore required\n");
        exit(1);
    }
    echo "ROLLBACK VERIFIED $rb_checked/" . count($pages) . " pages match pre-run snapshot (cache cleared, DB re-read)\n";
    echo "WP KOREAN PAGES SYNC FAIL=$fail rolled back and verified\n";
    exit(1);
}
echo "WP KOREAN PAGES SYNC OK 8/8\n";
