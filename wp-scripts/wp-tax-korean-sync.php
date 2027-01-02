<?php
// WP sync 2027-01-02: Korean pages (8) + Snippet #9 import/verify.
// GPT f7532a3 P1-3 fix: dependencies ship in this directory
// (wp-scripts/cleaned.json + wp-scripts/lyf-home-multi-add.code-snippets.json,
// byte-identical copies enforced by migration-scripts-test.php in CI);
// preflight ALL inputs (files, JSON shape, 8 pages, snippets table +
// row #9) before any write, so a missing dependency can no longer
// leave pages updated but snippet stale (or vice versa). Any failure
// after writes start rolls back pages AND snippet to the pre-run
// snapshot. Backups: option lyf_korean_pages_backup_20270102 (pages,
// first run wins) + lyf_snippet9_backup_20270102 (snippet code).
// Run on VM after DB backup:
//   sudo -u www-data wp --path=/var/www/wp-test eval-file wp-tax-korean-sync.php
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }
global $wpdb;

function lyf_tax_load_json($candidates, $label, &$errors) {
    foreach ($candidates as $c) {
        if (!is_readable($c)) continue;
        $data = json_decode(file_get_contents($c), true);
        if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
            $errors[] = "$label invalid JSON in $c: " . json_last_error_msg();
            return null;
        }
        echo "PREFLIGHT $label source=$c\n";
        return $data;
    }
    $errors[] = "$label not found in: " . implode(', ', $candidates);
    return null;
}

$slugs = array('about-us','customer-service','shipping-return','safety-notice',
               'privacy-policy','faq','tactile-guide','intellectual-property-rights');
$errors = array();
$data = lyf_tax_load_json(array(__DIR__ . '/cleaned.json',
    dirname(__DIR__) . '/shopify/cleaned-pages-20270102.json'), 'cleaned.json', $errors);
$repo = lyf_tax_load_json(array(__DIR__ . '/lyf-home-multi-add.code-snippets.json',
    dirname(__DIR__) . '/wp-code-snippets/lyf-home-multi-add.code-snippets.json'), 'snippet9.json', $errors);
$code = (is_array($repo) && isset($repo['snippets'][0]['code']) && is_string($repo['snippets'][0]['code']))
    ? $repo['snippets'][0]['code'] : '';
if ($code === '') $errors[] = 'snippet9.json missing snippets[0].code';

$pages = array();
if (is_array($data)) {
    foreach ($slugs as $slug) {
        if (!isset($data[$slug]['title']) || !is_string($data[$slug]['title']) || trim($data[$slug]['title']) === ''
            || !isset($data[$slug]['body']) || !is_string($data[$slug]['body']) || trim($data[$slug]['body']) === '') {
            $errors[] = "cleaned.json missing/invalid title+body for $slug";
            continue;
        }
        $p = get_page_by_path($slug);
        if (!$p) { $errors[] = "page not found: $slug"; continue; }
        $pages[$slug] = $p;
    }
}
$table = $wpdb->prefix . 'snippets';
$table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
$row = null;
if (!$table_exists) {
    $errors[] = "snippets table missing: $table";
} else {
    $row = $wpdb->get_row($wpdb->prepare("SELECT id,name,code,active FROM $table WHERE id=%d", 9));
    if (!$row) $errors[] = 'snippet #9 missing in DB';
}
if ($errors) {
    foreach ($errors as $e) fwrite(STDERR, "PREFLIGHT FAIL $e\n");
    fwrite(STDERR, "PREFLIGHT FAIL no writes made\n");
    exit(1);
}
echo "PREFLIGHT OK pages=8 snippet9 present\n";

// Backups before writes (first-run page backup wins).
if (!get_option('lyf_korean_pages_backup_20270102')) {
    $backup = array();
    foreach ($pages as $slug => $p) {
        $backup[$slug] = array('ID' => (int) $p->ID, 'title' => $p->post_title, 'content' => $p->post_content);
    }
    update_option('lyf_korean_pages_backup_20270102', $backup, false);
    echo "BACKUP saved option lyf_korean_pages_backup_20270102\n";
}
if (!hash_equals(hash('sha256', $row->code), hash('sha256', $code))) {
    update_option('lyf_snippet9_backup_20270102', $row->code, false);
    echo "BACKUP saved option lyf_snippet9_backup_20270102\n";
}

$fail = 0;
foreach ($slugs as $slug) {
    $p = $pages[$slug];
    $res = wp_update_post(array('ID' => $p->ID,
        'post_title' => $data[$slug]['title'],
        'post_content' => $data[$slug]['body']), true);
    if (is_wp_error($res)) { echo "FAIL $slug update: " . $res->get_error_message() . "\n"; $fail++; continue; }
    $now = get_post($p->ID);
    $ok = $now && $now->post_title === $data[$slug]['title']
        && hash_equals(hash('sha256', $now->post_content), hash('sha256', $data[$slug]['body']));
    echo ($ok ? "OK " : "FAIL ") . "$slug title+body verified\n";
    if (!$ok) $fail++;
}

echo "SNIPPET9 DB sha256=" . hash('sha256', $row->code) . " active={$row->active}\n";
echo "SNIPPET9 REPO sha256=" . hash('sha256', $code) . "\n";
if (!hash_equals(hash('sha256', $row->code), hash('sha256', $code)) || (int) $row->active !== 1) {
    $upd = $wpdb->update($table, array('code' => $code, 'active' => 1), array('id' => 9));
    if ($upd === false) { echo "FAIL snippet9 update: {$wpdb->last_error}\n"; $fail++; }
    else echo "SNIPPET9 IMPORTED+ACTIVE\n";
}
$row2 = $wpdb->get_row($wpdb->prepare("SELECT code,active FROM $table WHERE id=%d", 9));
$match = $row2 && hash_equals(hash('sha256', $row2->code), hash('sha256', $code)) && (int) $row2->active === 1;
echo $match ? "SNIPPET9 MATCH active\n" : "SNIPPET9 STILL DIFF\n";
if (!$match) $fail++;

if ($fail > 0) {
    foreach ($pages as $slug => $p) {
        wp_update_post(array('ID' => $p->ID, 'post_title' => $p->post_title, 'post_content' => $p->post_content));
        echo "ROLLBACK page $slug\n";
    }
    $wpdb->update($table, array('code' => $row->code, 'active' => (int) $row->active), array('id' => 9));
    echo "ROLLBACK snippet9\n";
    echo "WP TAX-KOREAN-SNIPPET9 FAIL=$fail rolled back\n";
    exit(1);
}
echo "WP TAX-KOREAN-SNIPPET9 OK\n";
