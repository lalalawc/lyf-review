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

// Backup originals once (first run wins, so rollback target is pre-sync).
if (!get_option('lyf_korean_pages_backup_20270102')) {
    $backup = array();
    foreach ($pages as $slug => $p) {
        $backup[$slug] = array('ID' => (int) $p->ID, 'title' => $p->post_title, 'content' => $p->post_content);
    }
    update_option('lyf_korean_pages_backup_20270102', $backup, false);
    echo "BACKUP saved option lyf_korean_pages_backup_20270102\n";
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
    // Roll back every page to the pre-run snapshot taken above.
    foreach ($pages as $slug => $p) {
        wp_update_post(array('ID' => $p->ID, 'post_title' => $p->post_title, 'post_content' => $p->post_content));
        echo "ROLLBACK $slug id={$p->ID}\n";
    }
    echo "WP KOREAN PAGES SYNC FAIL=$fail rolled back\n";
    exit(1);
}
echo "WP KOREAN PAGES SYNC OK 8/8\n";
