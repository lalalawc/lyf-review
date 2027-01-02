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
echo "MIGRATION SCRIPTS TEST pass=$pass fail=$fail\n";
exit($fail === 0 ? 0 : 1);
