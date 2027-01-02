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

// GPT 65c2e91 P1-1: a backup is only a backup once it is persisted
// AND read back byte-identical from the options table (update_option
// returning false also means "unchanged", so the return value alone
// proves nothing). Callers must abort BEFORE any data write when
// this returns false.
function lyf_tax_backup_verified($name, $value) {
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
function lyf_tax_backup_readable($name) {
    global $wpdb;
    $raw = $wpdb->get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name));
    if ($raw === null || $raw === '') return false;
    $back = maybe_unserialize($raw);
    return $back !== false && $back !== null && $back !== array() && $back !== '';
}

// GPT c8fda98 P2: rollback is only "restored" once caches are
// cleared, rows are re-read directly from DB, and pages (title+
// content) AND snippet (name+code+active) match the pre-run
// snapshot item by item.
function lyf_tax_rollback_verify($pages, $table, $orig_row) {
    global $wpdb;
    $errors = array(); $checked = 0;
    foreach ($pages as $slug => $p) {
        clean_post_cache($p->ID);
        wp_cache_delete($p->ID, 'posts');
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT ID,post_title,post_content FROM {$wpdb->posts} WHERE ID=%d", $p->ID));
        if (!$row) { $errors[] = "page $slug id={$p->ID} missing in DB after rollback"; continue; }
        if ($row->post_title !== $p->post_title) $errors[] = "page $slug title mismatch after rollback";
        if (!hash_equals(hash('sha256', $row->post_content), hash('sha256', $p->post_content)))
            $errors[] = "page $slug content hash mismatch after rollback";
        $checked++;
    }
    $srow = $wpdb->get_row($wpdb->prepare(
        "SELECT id,name,code,active FROM $table WHERE id=%d", 9));
    if (!$srow) {
        $errors[] = 'snippet9 missing in DB after rollback';
    } else {
        if ($srow->name !== $orig_row->name) $errors[] = 'snippet9 name mismatch after rollback';
        if (!hash_equals(hash('sha256', $srow->code), hash('sha256', $orig_row->code)))
            $errors[] = 'snippet9 code hash mismatch after rollback';
        if ((int) $srow->active !== (int) $orig_row->active)
            $errors[] = 'snippet9 active mismatch after rollback';
        $checked++;
    }
    return array($checked, $errors);
}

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

// Backups before writes (first-run page backup wins). P1-1: every
// backup write must persist + read back verified, else abort with
// no writes. P2-4 (65c2e91): snippet backup triggers when code OR
// active needs changing, and stores the FULL original record.
if (!lyf_tax_backup_readable('lyf_korean_pages_backup_20270102')) {
    $backup = array();
    foreach ($pages as $slug => $p) {
        $backup[$slug] = array('ID' => (int) $p->ID, 'title' => $p->post_title, 'content' => $p->post_content);
    }
    if (!lyf_tax_backup_verified('lyf_korean_pages_backup_20270102', $backup)) {
        fwrite(STDERR, "BACKUP FAIL lyf_korean_pages_backup_20270102; aborting, no writes made\n");
        exit(1);
    }
    echo "BACKUP saved+verified option lyf_korean_pages_backup_20270102\n";
}
$snippet_needs_change = !hash_equals(hash('sha256', $row->code), hash('sha256', $code))
    || (int) $row->active !== 1;
if ($snippet_needs_change) {
    $snippet_backup = array('id' => (int) $row->id, 'name' => $row->name,
        'code' => $row->code, 'active' => (int) $row->active);
    if (!lyf_tax_backup_verified('lyf_snippet9_backup_full_20270102', $snippet_backup)
        || !lyf_tax_backup_verified('lyf_snippet9_backup_20270102', $row->code)) {
        fwrite(STDERR, "BACKUP FAIL lyf_snippet9_backup_full_20270102; aborting, no writes made\n");
        exit(1);
    }
    echo "BACKUP saved+verified lyf_snippet9_backup_full_20270102 (code+active)\n";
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
    $rb_errors = array();
    foreach ($pages as $slug => $p) {
        $res = wp_update_post(array('ID' => $p->ID, 'post_title' => $p->post_title, 'post_content' => $p->post_content), true);
        if (is_wp_error($res) || !$res) $rb_errors[] = "page $slug rollback write failed";
        echo "ROLLBACK page $slug\n";
    }
    $upd = $wpdb->update($table, array('code' => $row->code, 'active' => (int) $row->active), array('id' => 9));
    if ($upd === false) $rb_errors[] = "snippet9 rollback write failed: {$wpdb->last_error}";
    echo "ROLLBACK snippet9\n";
    list($rb_checked, $rb_verify_errors) = lyf_tax_rollback_verify($pages, $table, $row);
    $rb_errors = array_merge($rb_errors, $rb_verify_errors);
    $rb_total = count($pages) + 1;
    if ($rb_errors) {
        foreach ($rb_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
        fwrite(STDERR, "WP TAX-KOREAN-SNIPPET9 FAIL=$fail ROLLBACK NOT VERIFIED checked=$rb_checked/$rb_total errors=" . count($rb_errors) . " manual restore required\n");
        exit(1);
    }
    echo "ROLLBACK VERIFIED $rb_checked/$rb_total items (8 pages + snippet9) match pre-run snapshot (cache cleared, DB re-read)\n";
    echo "WP TAX-KOREAN-SNIPPET9 FAIL=$fail rolled back and verified\n";
    exit(1);
}
echo "WP TAX-KOREAN-SNIPPET9 OK\n";
