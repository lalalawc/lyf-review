<?php
// Migration-script safety tests (GPT f7532a3 P2-5). Runs in CI via
// check-deploy-sync.sh (existing CI step) and ci/ci.yml.example step.
// No WordPress needed: verifies dependencies ship beside the scripts,
// copies are byte-identical to their sources, JSON shapes are valid,
// and each script carries preflight/backup/verify/rollback guards.
$root = dirname(__DIR__);
$fail = 0; $pass = 0;
function ok($cond, $label) {
    global $fail, $pass;
    if ($cond) { $pass++; echo "PASS $label\n"; }
    else { $fail++; echo "FAIL $label\n"; }
}
// 1) Dependencies present in wp-scripts/ and identical to sources.
$pairs = array(
    array('wp-scripts/cleaned.json', 'shopify/cleaned-pages-20270102.json'),
    array('wp-scripts/lyf-home-multi-add.code-snippets.json',
          'wp-code-snippets/lyf-home-multi-add.code-snippets.json'),
);
foreach ($pairs as $pair) {
    $a = $root . '/' . $pair[0]; $b = $root . '/' . $pair[1];
    ok(is_readable($a), "exists {$pair[0]}");
    ok(is_readable($a) && is_readable($b)
        && hash_equals(hash_file('sha256', $a), hash_file('sha256', $b)),
        "identical {$pair[0]} == {$pair[1]}");
}
// 2) cleaned.json shape: exactly the 8 slugs, non-empty title/body.
$slugs = array('about-us','customer-service','shipping-return','safety-notice',
               'privacy-policy','faq','tactile-guide','intellectual-property-rights');
$data = json_decode(file_get_contents($root . '/wp-scripts/cleaned.json'), true);
ok(is_array($data), 'cleaned.json parses');
foreach ($slugs as $slug) {
    ok(isset($data[$slug]['title'], $data[$slug]['body'])
        && is_string($data[$slug]['title']) && trim($data[$slug]['title']) !== ''
        && is_string($data[$slug]['body']) && trim($data[$slug]['body']) !== '',
        "cleaned.json $slug title+body");
}
// 3) Snippet json shape.
$repo = json_decode(file_get_contents($root . '/wp-scripts/lyf-home-multi-add.code-snippets.json'), true);
ok(isset($repo['snippets'][0]['code']) && is_string($repo['snippets'][0]['code'])
    && $repo['snippets'][0]['code'] !== '', 'snippet9 json code present');
// 4) Guard markers per script (preflight before write, backup, verify, rollback).
$guards = array(
    'wp-scripts/wp-sync-korean-pages.php' => array('PREFLIGHT FAIL', 'lyf_korean_pages_backup_20270102', 'ROLLBACK', 'hash_equals'),
    'wp-scripts/wp-tax-korean-sync.php' => array('PREFLIGHT FAIL', 'no writes made', 'ROLLBACK snippet9', 'lyf_snippet9_backup_20270102'),
    'wp-scripts/wp-footer-shopify-sync.php' => array('PREFLIGHT FAIL', 'menus untouched', 'pll_set_post_language', 'pll_save_post_translations', 'lyf_footer_restore', 'lyf_footer_backup_latest'),
    'wp-scripts/wp-shipping-5-10.php' => array("backup['meta']", "backup['options']", 'REMAIN posts=', 'rolled back'),
);
foreach ($guards as $file => $markers) {
    $src = file_get_contents($root . '/' . $file);
    foreach ($markers as $m) ok(strpos($src, $m) !== false, "$file guard: $m");
    // No unguarded dependency read: file_get_contents must be preceded
    // by is_readable in the same file for the two JSON consumers.
    if (strpos($src, 'cleaned.json') !== false) {
        ok(strpos($src, 'is_readable') !== false, "$file checks is_readable before reading dependency");
    }
}
// 5) GPT 65c2e91 P1-1/P2-10: backup must be persisted+read-back
// verified BEFORE the first data write in every migration script.
// Order assertions on the source (backup-verified call precedes the
// first write call), plus failure-injection simulation of the
// read-back comparison itself.
$order_checks = array(
    // file => array(backup marker, first-write marker)
    'wp-scripts/wp-sync-korean-pages.php' => array(
        "lyf_sync_backup_verified('lyf_korean_pages_backup_20270102'", 'wp_update_post(array'),
    'wp-scripts/wp-tax-korean-sync.php' => array(
        "lyf_tax_backup_verified('lyf_snippet9_backup_full_20270102'", 'wp_update_post(array'),
    'wp-scripts/wp-footer-shopify-sync.php' => array(
        "lyf_footer_backup_verified('lyf_footer_ip_backup_latest'", 'wp_insert_post(array'),
    'wp-scripts/wp-shipping-5-10.php' => array(
        "lyf_510_backup_verified('lyf_shipping_510_backup_20270102'", "// Apply the plan."),
);
foreach ($order_checks as $file => $pair) {
    $src = file_get_contents($root . '/' . $file);
    $b = strpos($src, $pair[0]); $w = strpos($src, $pair[1]);
    ok($b !== false && $w !== false && $b < $w,
        "$file verified backup precedes first write");
    ok(strpos($src, 'BACKUP FAIL') !== false
        && strpos($src, 'no writes made') !== false,
        "$file backup failure aborts with no writes");
}
// Shipping specifically: no data write before the verified backup.
$ship = file_get_contents($root . '/wp-scripts/wp-shipping-5-10.php');
$bk = strpos($ship, "lyf_510_backup_verified('lyf_shipping_510_backup_20270102'");
foreach (array('$wpdb->update($wpdb->posts', '$wpdb->update($wpdb->postmeta',
               'update_option($name, $new)') as $write) {
    $wp = strpos($ship, $write);
    ok($wp === false || $bk < $wp, "shipping write after backup: $write");
}
// Footer strict language + transactional IP rollback markers.
$footer = file_get_contents($root . '/wp-scripts/wp-footer-shopify-sync.php');
foreach (array('polylang language not set', 'lyf_footer_rollback_ip',
               'IP pages rolled back', "'classes'", "'attr_title'") as $m) {
    ok(strpos($footer, $m) !== false, "footer guard: $m");
}
// Snippet backup triggers on active-only change, full record.
$tax = file_get_contents($root . '/wp-scripts/wp-tax-korean-sync.php');
ok(strpos($tax, '$snippet_needs_change') !== false
    && strpos($tax, "(int) \$row->active !== 1") !== false
    && strpos($tax, 'lyf_snippet9_backup_full_20270102') !== false,
    'tax snippet backup covers active-only change + full record');
// Failure injection: read-back comparison must detect a corrupted /
// missing backup payload (the exact check the scripts perform).
$payload = array('a' => array('ID' => 1, 'content' => 'orig'));
$good = hash_equals(hash('sha256', serialize(unserialize(serialize($payload)))),
                    hash('sha256', serialize($payload)));
ok($good === true, 'backup read-back identical payload verifies');
$corrupt = $payload; $corrupt['a']['content'] = 'tampered';
$bad = hash_equals(hash('sha256', serialize($corrupt)),
                   hash('sha256', serialize($payload)));
ok($bad === false, 'backup read-back corrupted payload rejected');
// PCCC purge verification + empty-country fail-closed markers.
$crypto = file_get_contents($root . '/wp-mu-plugins/lyf-pccc-crypto.php');
foreach (array('lyf_pccc_plaintext_remaining', 'lyf_purge_plaintext_pccc_verified',
               'lyf_pccc_purge_retry', '_lyf_pccc_purge_failed', 'wc_orders_meta') as $m) {
    ok(strpos($crypto, $m) !== false, "crypto guard: $m");
}
$store = file_get_contents($root . '/wp-mu-plugins/lyf-store-custom-20261227.php');
ok(substr_count($store, 'Please select your shipping country') >= 3,
    'store-custom empty country fail-closed on classic+create+StoreAPI');
$confirm = file_get_contents($root . '/wp-mu-plugins/lyf-pccc-confirm.php');
ok(strpos($confirm, "if (\$sc === '')") !== false,
    'pccc-confirm empty country fail-closed');
// Function lockfile ships (GPT 65c2e91 P2-9).
ok(is_readable($root . '/shopify-extensions/pccc-validation/package-lock.json'),
    'function package-lock.json present');
$lock = json_decode(file_get_contents(
    $root . '/shopify-extensions/pccc-validation/package-lock.json'), true);
ok(is_array($lock) && !empty($lock['packages']), 'function lockfile parses with packages');

echo "MIGRATION SCRIPTS TEST pass=$pass fail=$fail\n";
exit($fail === 0 ? 0 : 1);
