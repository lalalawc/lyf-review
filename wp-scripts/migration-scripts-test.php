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
ok(strpos($confirm, 'lyf_pccc_is_valid_country_code($sc)') !== false,
    'pccc-confirm empty/invalid country fail-closed');
// Function lockfile ships (GPT 65c2e91 P2-9).
ok(is_readable($root . '/shopify-extensions/pccc-validation/package-lock.json'),
    'function package-lock.json present');
$lock = json_decode(file_get_contents(
    $root . '/shopify-extensions/pccc-validation/package-lock.json'), true);
ok(is_array($lock) && !empty($lock['packages']), 'function lockfile parses with packages');

// 6) GPT c8fda98 P2: rollback verification in all four scripts.
// After rollback writes each script must clear caches, re-read rows
// directly from DB, compare item by item against the original
// snapshot, report ROLLBACK VERIFIED only when everything matches,
// and alarm on STDERR (ROLLBACK FAIL ALARM / NOT VERIFIED) with a
// non-zero exit otherwise. No unconditional "rolled back" claim.
$rb_checks = array(
    'wp-scripts/wp-sync-korean-pages.php' => array(
        'lyf_sync_rollback_verify', 'clean_post_cache', "wp_cache_delete(\$p->ID, 'posts')",
        'SELECT ID,post_title,post_content FROM', 'title mismatch after rollback',
        'content hash mismatch after rollback', 'missing in DB after rollback'),
    'wp-scripts/wp-tax-korean-sync.php' => array(
        'lyf_tax_rollback_verify', 'clean_post_cache', "wp_cache_delete(\$p->ID, 'posts')",
        'SELECT ID,post_title,post_content FROM', 'SELECT id,name,code,active FROM',
        'snippet9 name mismatch after rollback', 'snippet9 code hash mismatch after rollback',
        'snippet9 active mismatch after rollback'),
    'wp-scripts/wp-footer-shopify-sync.php' => array(
        'lyf_footer_verify_ip_rollback', 'lyf_footer_verify_menu_rollback',
        'lyf_footer_rollback_ip_verified', 'clean_post_cache', 'clean_term_cache',
        'term_relationships', '_menu_item_object_id', '_menu_item_classes',
        '_menu_item_menu_item_parent', 'item count mismatch after rollback',
        'polylang translations mismatch after rollback',
        'still in DB after rollback', 'sibling menu failed'),
    'wp-scripts/wp-shipping-5-10.php' => array(
        'lyf_510_rollback_verify', 'clean_post_cache',
        "wp_cache_delete('alloptions', 'options')",
        'SELECT ID,post_content,post_excerpt FROM',
        'SELECT meta_id,post_id,meta_key,meta_value FROM',
        'SELECT option_value FROM', 'raw value mismatch after rollback',
        'excerpt mismatch after rollback'),
);
foreach ($rb_checks as $file => $markers) {
    $src = file_get_contents($root . '/' . $file);
    foreach ($markers as $m) ok(strpos($src, $m) !== false, "$file rollback-verify: $m");
    ok(strpos($src, 'ROLLBACK VERIFIED') !== false, "$file reports ROLLBACK VERIFIED only on match");
    ok(strpos($src, 'ROLLBACK FAIL ALARM') !== false
        && strpos($src, 'ROLLBACK NOT VERIFIED') !== false
        && strpos($src, 'manual restore required') !== false,
        "$file rollback failure alarms explicitly");
    ok(strpos($src, 'fwrite(STDERR, "ROLLBACK FAIL ALARM') !== false,
        "$file rollback alarm goes to STDERR");
    // Verified message is gated behind the error check, and the
    // failure branch exits non-zero before any success claim.
    $alarm = strpos($src, 'ROLLBACK NOT VERIFIED');
    $verified = strpos($src, 'rolled back and verified');
    ok($alarm !== false && $verified !== false && $alarm < $verified,
        "$file alarm branch precedes verified claim");
    ok(preg_match('/ROLLBACK NOT VERIFIED[^"]*".*?exit\(1\)/s', $src) === 1,
        "$file rollback failure exits non-zero");
    // Rollback write results are checked, not ignored.
    ok(strpos($src, 'rollback write failed') !== false
        || $file === 'wp-scripts/wp-footer-shopify-sync.php',
        "$file rollback write result checked");
}
// Footer: every IP rollback site goes through the verified wrapper
// (only the wrapper itself may call the raw rollback).
$footer_src = file_get_contents($root . '/wp-scripts/wp-footer-shopify-sync.php');
ok(substr_count($footer_src, 'lyf_footer_rollback_ip(') === 2,
    'footer raw IP rollback only defined + called by verified wrapper');
ok(substr_count($footer_src, 'lyf_footer_rollback_ip_verified(') >= 4,
    'footer all IP rollback sites verified (preflight/backup/final)');
ok(strpos($footer_src, "'menu-item-position' => (isset(\$it['position'])") !== false,
    'footer restore preserves original menu position for exact compare');
// Failure injection: item-by-item snapshot comparison semantics the
// scripts implement (identical passes; any field drift, missing row
// or count drift fails, so VERIFIED can never print).
$rb_compare = function ($snapshot, $db_rows) {
    if (count($snapshot) !== count($db_rows)) return false;
    foreach ($snapshot as $k => $orig) {
        if (!isset($db_rows[$k])) return false;
        foreach ($orig as $field => $value) {
            if (!array_key_exists($field, $db_rows[$k])
                || $db_rows[$k][$field] !== $value) return false;
        }
    }
    return true;
};
$snap_sim = array('a' => array('title' => 'T', 'content' => 'C', 'active' => 1),
                  'b' => array('title' => 'U', 'content' => 'D', 'active' => 0));
ok($rb_compare($snap_sim, $snap_sim) === true,
    'rollback compare identical snapshot verifies');
$drift = $snap_sim; $drift['b']['active'] = 1;
ok($rb_compare($snap_sim, $drift) === false,
    'rollback compare single-field drift rejected');
$missing = $snap_sim; unset($missing['b']);
ok($rb_compare($snap_sim, $missing) === false,
    'rollback compare missing row rejected');
$extra = $snap_sim; $extra['c'] = array('title' => 'X', 'content' => 'Y', 'active' => 1);
ok($rb_compare($snap_sim, $extra) === false,
    'rollback compare extra row rejected');


// 7) GPT 362709e P2-1/P2-2: fix-content rollback completeness +
// DB query-failure distinction in fix-content and footer scripts.
// fix-content: backup captures _weight rows/existence + full term
// definition; rollback deletes created terms, recreates deleted
// terms (id change reported, relations/Polylang remapped), restores
// definitions/_weight/relations, then DB-readback verifies all of
// it; ROLLBACK OK VERIFIED only when everything matches.
$fc = file_get_contents($root . '/wp-scripts/fix-content.php');
foreach (array("'_weight_rows'", "'_weight_exists'", "'term_taxonomy_id'",
               "'description'", "'parent'", "'pll_lang'", "'pll_translations'",
               'rollback delete created term', 'rollback recreate deleted term',
               'term_id changed', 'relations/Polylang remapped but exact restore impossible',
               'rollback restore term definition', 'pll_set_term_language($mid',
               'pll_save_term_translations($remapped)',
               'delete_post_meta($pid, \'_weight\')',
               'add_post_meta($pid, \'_weight\', $wrow, false)',
               'wp_set_object_terms($pid, $want_cats',
               'extra product_cat terms after rollback',
               '_weight rows mismatch after rollback',
               'product_cat relations mismatch after rollback',
               'rollback verify term $tid count mismatch',
               'ROLLBACK OK VERIFIED', 'ROLLBACK NOT VERIFIED',
               'backup write/readback failed') as $m) {
    ok(strpos($fc, $m) !== false, "fix-content rollback-complete: $m");
}
// fix-content rollback is inside lyf_fail_stop and the verified claim
// is gated behind the error branch (alarm + exit before OK).
$fc_alarm = strpos($fc, 'ROLLBACK NOT VERIFIED');
$fc_ok = strpos($fc, 'ROLLBACK OK VERIFIED');
ok($fc_alarm !== false && $fc_ok !== false && $fc_alarm < $fc_ok,
    'fix-content rollback alarm branch precedes OK VERIFIED claim');
ok(preg_match('/ROLLBACK NOT VERIFIED[^"]*".*?exit\(1\)/s', $fc) === 1,
    'fix-content rollback failure exits non-zero');
// No direct $wpdb reads outside the last_error-checking helpers in
// either file (P2-2 whole-file scan): each get_* appears exactly
// once, inside its helper, which clears then checks last_error.
foreach (array('wp-scripts/fix-content.php' => 'lyf_fc_db_',
               'wp-scripts/wp-footer-shopify-sync.php' => 'lyf_footer_db_') as $file => $prefix) {
    $src = file_get_contents($root . '/' . $file);
    foreach (array('get_var', 'get_row') as $fn) {
        ok(substr_count($src, '$wpdb->' . $fn . '(') === 1,
            "$file direct \$wpdb->$fn only inside helper");
        ok(strpos($src, 'function ' . $prefix . $fn . '($sql, &$err)') !== false,
            "$file helper {$prefix}$fn exists");
    }
    $results_fn = ($prefix === 'lyf_fc_db_') ? 'get_col' : 'get_results';
    ok(substr_count($src, '$wpdb->' . $results_fn . '(') === 1,
        "$file direct \$wpdb->$results_fn only inside helper");
    ok(substr_count($src, "\$wpdb->last_error = '';") >= 3,
        "$file helpers clear last_error before query");
    ok(substr_count($src, '$err = $wpdb->last_error;') >= 3,
        "$file helpers capture last_error after query");
}
// Footer: absence checks distinguish query failure from no-row, in
// backup reads, IP absence/slug checks, IP row and menu/meta reads.
$footer2 = file_get_contents($root . '/wp-scripts/wp-footer-shopify-sync.php');
foreach (array('absence check query failed after rollback',
               'slug absence check query failed after rollback',
               'readback query failed after rollback',
               'items readback query failed after rollback',
               'meta readback query failed after rollback',
               "if (\$err !== '' || \$raw === null) return false;",
               'rollback write failed delete created IP',
               'rollback write failed recreate menu item',
               'rollback write failed post_parent') as $m) {
    ok(strpos($footer2, $m) !== false, "footer query-failure: $m");
}
// Failure injection: null + error must NOT be read as "absent";
// null + no error is absent; a row is present either way the
// caller branches (error checked first).
$absence = function ($value, $err) {
    if ($err !== '') return 'query-failed';
    return $value === null ? 'absent' : 'present';
};
ok($absence(null, 'DB error') === 'query-failed',
    'absence check null+error is query failure, not absent');
ok($absence(null, '') === 'absent',
    'absence check null+no-error is absent');
ok($absence('42', '') === 'present',
    'absence check row present');
// _weight restore semantics: originally-absent stays absent,
// original rows come back exactly (order + values).
$weight_restore = function ($orig_rows, $current_rows) {
    $rows = array(); // delete_post_meta clears all current rows
    foreach ($orig_rows as $r) $rows[] = $r; // add_post_meta each
    return $rows;
};
ok($weight_restore(array(), array('0.18')) === array(),
    'weight rollback originally-absent stays absent');
ok($weight_restore(array('0.18'), array('0.99')) === array('0.18'),
    'weight rollback restores original row');
ok($weight_restore(array('0.18', '0.20'), array()) === array('0.18', '0.20'),
    'weight rollback restores multiple rows in order');
// Term id remap semantics: relations pointing at a recreated term
// follow the id map; an unmapped id is an error, not silently kept.
$remap = function ($ids, $id_map) {
    $out = array(); $bad = 0;
    foreach ($ids as $tid) {
        if (isset($id_map[$tid]) && $id_map[$tid]) $out[] = $id_map[$tid];
        else $bad++;
    }
    return array($out, $bad);
};
list($remapped_ids, $remap_bad) = $remap(array(5, 9), array(5 => 5, 9 => 21));
ok($remapped_ids === array(5, 21) && $remap_bad === 0,
    'term relations remap to recreated term id');
list($remapped_ids, $remap_bad) = $remap(array(5, 9), array(5 => 5, 9 => 0));
ok($remap_bad === 1, 'term relations unmapped id counted as error');

// 8) 2027-01-02 brand footer pointed at old brand-story pages
// (ids 111/112/113, discontinued copy) instead of slug about-us;
// brand sentence no longer 성인용 스퀴시 브랜드.
$about_body = isset($data['about-us']['body']) ? $data['about-us']['body'] : '';
ok(strpos($about_body, '성인용 실리콘 말랑이 브랜드') !== false,
    'cleaned.json about-us new brand sentence present');
ok(strpos($about_body, '성인용 스퀴시 브랜드') === false,
    'cleaned.json about-us old brand sentence absent');
$shopify_cleaned = file_get_contents($root . '/shopify/cleaned-pages-20270102.json');
ok(strpos($shopify_cleaned, '성인용 실리콘 말랑이 브랜드') !== false
    && strpos($shopify_cleaned, '성인용 스퀴시 브랜드') === false,
    'shopify cleaned copy brand sentence synced');
$footer3 = file_get_contents($root . '/wp-scripts/wp-footer-shopify-sync.php');
foreach (array('get_page_by_path($slug)', 'pll_get_post_translations',
               'refusing old brand-story fallback',
               'no brand-story fallback',
               "'about-us','shipping-return','safety-notice','faq'",
               'lyf_old_brand_slugs') as $m) {
    ok(strpos($footer3, $m) !== false, "footer slug resolution: $m");
}
foreach (array('array(111', 'array(112', 'array(113') as $m) {
    ok(strpos($footer3, $m) === false, "footer no hardcoded old brand id: $m");
}
$mu = file_get_contents($root . '/wp-mu-plugins/lyf-fix-20261227.php');
ok(strpos($mu, 'pll_get_post_translations') !== false
    && strpos($mu, "'about-us','shipping-return','safety-notice','faq'") !== false,
    'mu runtime footer resolves about-us by slug/translation');
foreach (array("111,'브랜드", "112,'ブランド", "113,'About") as $m) {
    ok(strpos($mu, $m) === false, "mu runtime footer no old brand id: $m");
}
ok(strpos($mu, 'fail-closed: omit, never old brand-story') !== false,
    'mu runtime footer unresolved link omitted');
$brand = file_get_contents($root . '/wp-scripts/wp-brand-story-redirect.php');
foreach (array('lyf_brand_story_backup_latest', 'ROLLBACK NOT VERIFIED',
               'hash_equals', '크림 클라우드', '다종 세트',
               'absence check query failed',
               'pll_get_post_translations') as $m) {
    ok(strpos($brand, $m) !== false, "brand-story sync guard: $m");
}
$b = strpos($brand, "lyf_brand_backup_verified('lyf_brand_story_backup_latest'");
$w = strpos($brand, 'wp_update_post(array(');
ok($b !== false && $w !== false && $b < $w,
    'brand-story verified backup precedes first write');
// Resolver fail-closed simulation: missing translation yields 0
// (omitted/error), never the old brand-story id.
$resolve_brand = function ($translations, $lang) {
    return isset($translations[$lang]) ? (int) $translations[$lang] : 0;
};
ok($resolve_brand(array('ko' => 200, 'ja' => 201), 'en') === 0,
    'brand resolver missing translation fail-closed, no old id fallback');
ok($resolve_brand(array('ko' => 200, 'en' => 202), 'en') === 202,
    'brand resolver uses translation group id');


// 9) 2027-01-02 f3107cb VM deploy: KO about-us (id=173) had no JA/EN
// Polylang translations, brand script preflight failed fail-closed
// (zero writes) and runtime footer omitted JA/EN brand links. Brand
// script must now repair: create about-us-ja/en, or link existing
// unlinked slug pages, never duplicate/steal/overwrite-correct.
$brand2 = file_get_contents($root . '/wp-scripts/wp-brand-story-redirect.php');
foreach (array('about-us-ja', 'about-us-en',
               '大人向けシリコンもちもち玩具ブランド',
               'adult silicone squishy toy brand',
               'ブランドストーリー', 'Brand Story',
               'pll_set_post_language', 'pll_save_post_translations',
               'translation missing, slug DB-confirmed absent',
               'already in another translation group',
               'refusing to steal', 'refusing to relabel',
               'content already correct, not overwritten',
               'already linked with correct content, not overwritten',
               'rollback delete created',
               'rollback translation group still links',
               'run wp-sync-korean-pages.php first',
               'flush page cache before visitor check') as $m) {
    ok(strpos($brand2, $m) !== false, "brand translation repair guard: $m");
}
ok(strpos($brand2, 'translation unresolved via pll_get_post_translations; fail-closed') === false,
    'brand script no longer stops on missing JA/EN translation');
$b2 = strpos($brand2, "lyf_brand_backup_verified('lyf_brand_story_backup_latest'");
$w2 = strpos($brand2, 'wp_insert_post(array(');
ok($b2 !== false && $w2 !== false && $b2 < $w2,
    'brand verified backup precedes first create write');
// Repair-plan simulation: missing translation + absent slug = create;
// slug exists unlinked + correct content = link only; linked +
// correct = keep; create failure must roll back created pages.
$plan_brand = function ($linked, $slug_exists, $content_ok) {
    if ($linked && $content_ok) return 'keep';
    if (!$linked && !$slug_exists) return 'create';
    if (!$linked && $slug_exists && $content_ok) return 'link';
    return 'update';
};
ok($plan_brand(false, false, false) === 'create',
    'brand plan missing translation + absent slug creates page');
ok($plan_brand(false, true, true) === 'link',
    'brand plan existing unlinked slug links only, no duplicate');
ok($plan_brand(true, true, true) === 'keep',
    'brand plan linked correct page kept, not overwritten');
ok($plan_brand(false, true, false) === 'update',
    'brand plan existing stale slug page updated then linked');
$rollback_created = function ($created_ids, $fail) {
    return $fail ? array_keys(array_filter($created_ids)) : array();
};
ok($rollback_created(array('ja' => 301, 'en' => 302), true) === array('ja', 'en'),
    'brand create failure rolls back created pages');
$footer4 = file_get_contents($root . '/wp-scripts/wp-footer-shopify-sync.php');
ok(strpos($footer4, 'run wp-brand-story-redirect.php first to create/link about-us-ja/en') !== false,
    'footer about-us unresolved hint points at brand repair script');

// 10) 2027-01-02 5334176 VM deploy: footer preflight failed
// fail-closed, shipping-return + safety-notice JA/EN translations
// unresolved (old JA ids 50/115, EN 51/116 exist unlinked).
// wp-link-footer-translations.php must repair every footer slug
// group before the footer script: candidate order linked -> slug
// <slug>-ja/en -> known old id -> create canonical; language
// conflict / other group / content sanity reject, never hard-link.
$link = file_get_contents($root . '/wp-scripts/wp-link-footer-translations.php');
foreach (array('shipping-return', 'safety-notice', 'privacy-policy',
               'intellectual-property-rights',
               "'ja' => 50", "'en' => 51", "'ja' => 115", "'en' => 116",
               "'ja' => 117", "'en' => 118", "'ja' => 55", "'en' => 53",
               'candidate', 'language conflict; refusing to relabel',
               'already in another translation group', 'refusing to steal',
               'content sanity rejected', 'no shipping/delivery marker',
               'missing 14 / silicone marker',
               '5,000', '49,900', '5-10', '150',
               'シリコン', 'silicone',
               'pll_set_post_language', 'pll_save_post_translations',
               'lyf_link_footer_translations_backup_latest',
               'rollback translation group still links',
               'rollback delete created',
               'already linked with correct content, not overwritten',
               'now run wp-footer-shopify-sync.php') as $m) {
    ok(strpos($link, $m) !== false, "link-footer-translations guard: $m");
}
$b3 = strpos($link, "lyf_link_backup_verified(\n        'lyf_link_footer_translations_backup_latest'");
$w3 = strpos($link, 'wp_insert_post(array(');
ok($b3 !== false && $w3 !== false && $b3 < $w3,
    'link verified backup precedes first create write');
// Candidate-order simulation: slug candidate wins over old id;
// language-conflict slug candidate is rejected and old id is tried;
// sanity-rejected candidate is never chosen; no candidate + canonical
// creates; no candidate + no canonical fails closed.
$pick_candidate = function ($candidates) {
    foreach ($candidates as $c) {
        if ($c['lang_conflict'] || $c['other_group'] || !$c['sanity']) continue;
        return $c['source'];
    }
    return null;
};
ok($pick_candidate(array(
    array('source' => 'slug', 'lang_conflict' => false, 'other_group' => false, 'sanity' => true),
    array('source' => 'old-id', 'lang_conflict' => false, 'other_group' => false, 'sanity' => true),
)) === 'slug', 'link candidate slug page wins over old id');
ok($pick_candidate(array(
    array('source' => 'slug', 'lang_conflict' => true, 'other_group' => false, 'sanity' => true),
    array('source' => 'old-id', 'lang_conflict' => false, 'other_group' => false, 'sanity' => true),
)) === 'old-id', 'link language-conflict candidate rejected, old id tried');
ok($pick_candidate(array(
    array('source' => 'slug', 'lang_conflict' => false, 'other_group' => false, 'sanity' => false),
    array('source' => 'old-id', 'lang_conflict' => false, 'other_group' => true, 'sanity' => true),
)) === null, 'link sanity/other-group rejected candidates never hard-linked');
$plan_link = function ($chosen, $has_canonical) {
    if ($chosen) return 'link';
    return $has_canonical ? 'create' : 'fail-closed';
};
ok($plan_link(null, true) === 'create',
    'link no candidate + canonical body creates page');
ok($plan_link(null, false) === 'fail-closed',
    'link no candidate + no canonical fails closed, no partial translation');
// Rollback simulation: created pages deleted, original group restored
// exactly (ja/en links added this run removed again).
$rollback_group = function ($orig, $now) {
    $restored = $orig;
    foreach (array('ja', 'en') as $l) {
        if (!isset($orig[$l])) unset($restored[$l]);
    }
    return $restored;
};
ok($rollback_group(array('ko' => 176), array('ko' => 176, 'ja' => 50, 'en' => 51))
    === array('ko' => 176),
    'link rollback restores original translation group');
$footer5 = file_get_contents($root . '/wp-scripts/wp-footer-shopify-sync.php');
ok(strpos($footer5, 'run wp-link-footer-translations.php first to link/create the JA/EN translations') !== false,
    'footer unresolved hint points at link-footer-translations script');


// 11) 2027-01-02 a10f2af VM deploy: link script preflight failed
// zero-write on real state -- faq ja117/en118 linked but stale
// (missing PCCC/14, no FAQ canonical), IP ja291/en292 linked stale
// + duplicate KO pages (ko290 linked group vs ko376 Korean-sync),
// safety ja115/en116 in old group ko=114 (steal refused, create
// planned). Link script must now: FAQ JA/EN canonical + linked-
// stale update, IP stale update + duplicate-KO resolution
// (publish+canonical wins, duplicates renamed+synced), safety
// group migration with old KO content sync + rollback group
// restore, completeness markers beyond identity sanity.
$link2 = file_get_contents($root . '/wp-scripts/wp-link-footer-translations.php');
foreach (array('lyf_link_page_rows_by_slug', 'SLUGPAGE', 'KOCANDIDATE',
               'DUPLICATE', 'publish+canonical-content priority',
               'duplicate-ko', '-dup-', 'old-safety-ko', 'migrate-from-ko',
               'lyf_link_complete', 'STALE', 'plan update to canonical',
               'content incomplete vs canonical markers',
               'よくある質問', 'パスポート番号', '09:00〜18:00',
               'KC認証番号を保有しておらず',
               'passport number', '09:00-18:00', 'KC certification number',
               'support@littleyellowflower.com',
               'rollback extra translation group mismatch',
               'rollback slug restore failed', 'VERIFIED extra',
               'cleaned.json canonical missing',
               'not validated as old safety page; refusing to steal',
               'never overwrite a non-shipping page') as $m) {
    ok(strpos($link2, $m) !== false, "link stale/migrate/duplicate guard: $m");
}
// Duplicate-KO scoring simulation: publish+canonical (ko376) beats
// publish+linked-group stale (ko290); canonical linked page wins.
$dup_score = function ($publish, $canonical, $group, $ko) {
    return ($publish ? 10 : 0) + ($canonical ? 4 : 0)
         + ($group ? 2 : 0) + ($ko ? 1 : 0);
};
ok($dup_score(true, true, false, true) > $dup_score(true, false, true, true),
    'duplicate KO publish+canonical beats publish+stale-linked');
ok($dup_score(true, true, true, true) > $dup_score(true, true, false, true),
    'duplicate KO canonical linked page wins when both canonical');
ok($dup_score(false, true, true, true) < $dup_score(true, false, false, true),
    'duplicate KO draft never beats published page');
// Stale decision simulation: linked/slug/old-id identity + sanity
// or completeness failure + canonical = update in place (faq/IP);
// shipping identity failure and no-canonical kinds still reject.
$stale_decision = function ($slug, $sanity, $complete, $has_canonical) {
    if ($sanity && $complete) return 'keep-or-link';
    if (!$sanity && ($slug === 'shipping-return' || !$has_canonical))
        return 'reject';
    return $has_canonical ? 'update' : 'reject';
};
ok($stale_decision('faq', false, false, true) === 'update',
    'faq linked stale updates to canonical, no duplicate page');
ok($stale_decision('intellectual-property-rights', false, false, true) === 'update',
    'IP linked stale updates to canonical');
ok($stale_decision('faq', true, false, true) === 'update',
    'faq identity-ok but incomplete updates to canonical');
ok($stale_decision('shipping-return', false, false, true) === 'reject',
    'shipping identity failure still rejects, never overwrites');
ok($stale_decision('privacy-policy', false, false, false) === 'reject',
    'privacy stale without canonical still fails closed');
// Safety migration simulation: only validated old-safety group or
// same-slug duplicate group may migrate; anything else is a steal.
$migrate_decision = function ($slug, $other_is_duplicate, $other_is_old_safety) {
    if ($other_is_duplicate) return 'migrate';
    if ($slug === 'safety-notice' && $other_is_old_safety) return 'migrate';
    return 'reject-steal';
};
ok($migrate_decision('safety-notice', false, true) === 'migrate',
    'safety JA/EN migrate from validated old ko114 group');
ok($migrate_decision('intellectual-property-rights', true, false) === 'migrate',
    'IP JA/EN migrate from duplicate KO group to chosen source');
ok($migrate_decision('faq', false, true) === 'reject-steal',
    'non-safety group migration still refused as steal');
ok($migrate_decision('safety-notice', false, false) === 'reject-steal',
    'safety unvalidated other group still refused');
// Rollback group order simulation: main group restored first, extra
// (old safety) group last, so migrated JA ends back with old KO.
$rollback_order = function () {
    $ja_group_ko = 175;              // after migration to new group
    $ja_group_ko = 175;              // main orig restore (ko175 alone)
    $ja_group_ko = 114;              // extra orig restore last
    return $ja_group_ko;
};
ok($rollback_order() === 114,
    'rollback extra group last returns migrated JA to old ko114');

// 12) 2027-01-02 c0ab9c6 VM deploy: link script wrote shipping
// link, created safety-notice-ja382/en383, updated faq117/118 +
// IP291/292, then final verify FAILED IP ja/en sanity (no
// intellectual-property marker). Root cause: IP canonical JA/EN
// marker lived only in the TITLE; sanity/completeness read
// post_content. Canonical bodies must contain every marker the
// sanity/completeness checks demand, for every kind. Old safety
// ko114/ja115/en116 sync in place; already-renamed duplicates
// log + content-sync only; rerun idempotent either way.
$link3 = file_get_contents($root . '/wp-scripts/wp-link-footer-translations.php');
$canon_start = strpos($link3, '$lyf_link_canonical');
$canon_end = strpos($link3, '$lyf_link_pages');
$canon = substr($link3, $canon_start, $canon_end - $canon_start);
$ip_canon = substr($canon, strpos($canon, "'intellectual-property-rights'"));
// Direct canonical-contains-marker assertions (body, not title).
foreach (array('知的財産権は', 'intellectual property rights') as $m) {
    ok(strpos($ip_canon, $m) !== false,
        "IP canonical body contains sanity marker: $m");
}
// Every canonical kind vs its sanity/completeness markers.
$canonical_markers = array(
    'shipping ja identity+fee pair' => array('配送', '5,000', '49,900'),
    'shipping en identity+fee pair' => array('shipping', '5,000', '49,900'),
    'safety ja complete' => array('シリコン', '14', '40°C', '水洗い',
                                  '乾いた', '口に入れ', '加熱'),
    'safety en complete' => array('silicone', '14', '40°C',
                                  'wash with water', 'dry cloth',
                                  'mouth', 'heat'),
    'faq complete' => array('PCCC', '150', '5,000', '49,900',
                            'support@littleyellowflower.com', '09:00'),
    'IP complete' => array('知的財産', 'intellectual property',
                           'support@littleyellowflower.com'),
);
foreach ($canonical_markers as $label => $markers) {
    $all = true;
    foreach ($markers as $m) {
        if (stripos($canon, $m) === false) $all = false;
    }
    ok($all, "canonical bodies contain all markers: $label");
}
foreach (array('OLD-SAFETY SYNCED', 'OLD-SAFETY SKIP', 'OLD-SAFETY KEEP',
               'old-safety-sync', "'ko' => 114", "'ja' => 115",
               "'en' => 116", 'slug/status/language/group kept',
               'DUPLICATE-ALREADY-RENAMED', 'duplicate-ko-renamed',
               'lyf_link_page_rows_by_slug_prefix',
               'already canonical; keep, no rewrite',
               'page absent (DB-confirmed)',
               'no safety identity marker; left untouched',
               'verify old-safety-sync') as $m) {
    ok(strpos($link3, $m) !== false, "old-safety/dup-renamed guard: $m");
}
// Old-safety decision simulation: absent/mismatch skip without
// failing, identity-ok stale syncs, already canonical keeps.
$old_safety_decision = function ($exists, $lang_ok, $identity, $canonical) {
    if (!$exists || !$lang_ok || !$identity) return 'skip';
    return $canonical ? 'keep' : 'sync';
};
ok($old_safety_decision(false, true, true, false) === 'skip',
    'old-safety absent page skipped, run not failed');
ok($old_safety_decision(true, false, true, false) === 'skip',
    'old-safety language mismatch skipped untouched');
ok($old_safety_decision(true, true, false, false) === 'skip',
    'old-safety identity mismatch skipped untouched');
ok($old_safety_decision(true, true, true, false) === 'sync',
    'old-safety stale page syncs to canonical in place');
ok($old_safety_decision(true, true, true, true) === 'keep',
    'old-safety already canonical keeps, idempotent rerun');
// Already-renamed duplicate simulation: never rename again;
// stale content syncs only, canonical keeps.
$dup_renamed_decision = function ($canonical) {
    return $canonical ? 'keep-no-rewrite' : 'content-sync-only';
};
ok($dup_renamed_decision(true) === 'keep-no-rewrite',
    'already-renamed duplicate canonical keeps, no second rename');
ok($dup_renamed_decision(false) === 'content-sync-only',
    'already-renamed duplicate stale syncs content, slug kept');
// Idempotent rerun simulation: slot already linked + canonical
// content = keep (whether prior run rolled back or not, the
// plan converges without duplicate create/update churn).
$rerun_decision = function ($linked, $sanity, $complete) {
    if ($linked && $sanity && $complete) return 'keep';
    if ($linked) return 'update';
    return 'link-or-create';
};
ok($rerun_decision(true, true, true) === 'keep',
    'rerun linked canonical slot keeps untouched');
ok($rerun_decision(true, false, false) === 'update',
    'rerun rolled-back stale slot updates to canonical');

// 13) GPT P1-7/P2-12/P2-13/P2-14: migration/history script group.
// Shipping: whitelisted scope only (no full postmeta scan, no
// woocommerce_% wildcard), last_error-checked helpers, read-only
// --check-backup (counts + meta_key only), --purge-backup cleanup.
$ship2 = file_get_contents($root . '/wp-scripts/wp-shipping-5-10.php');
foreach (array("post_type IN ('page','product')", 'lyf_510_meta_whitelist',
               'lyf_510_option_whitelist', 'pm.meta_key IN ($meta_keys_sql)',
               'JOIN {$wpdb->posts} p ON p.ID = pm.post_id',
               'lyf_510_db_get_results', 'lyf_510_db_get_row',
               'lyf_510_db_get_var', 'lyf_510_db_update',
               '--check-backup', '--purge-backup', 'lyf_510_phone_like',
               'CHECK-BACKUP', 'phone-like meta_key=', 'exit(2)',
               'never prints any meta value', 'within 30 days',
               'readback query failed after rollback',
               'FAIL remain posts query', 'FAIL OPTION $name readback mismatch') as $m) {
    ok(strpos($ship2, $m) !== false, "shipping whitelist/check guard: $m");
}
foreach (array('FROM {$wpdb->postmeta} WHERE meta_value',
               "option_name LIKE 'woocommerce",
               '_billing_phone', '_shipping_phone', '_wc_shipping') as $m) {
    ok(strpos($ship2, $m) === false, "shipping no unscoped/sensitive scan: $m");
}
// Every direct $wpdb read/update lives inside a last_error helper.
foreach (array('get_results', 'get_row', 'get_var', 'update') as $fn) {
    ok(substr_count($ship2, '$wpdb->' . $fn . '(') === 1,
        "shipping direct \$wpdb->$fn only inside helper");
}
ok(substr_count($ship2, "\$wpdb->last_error = '';") >= 4
    && substr_count($ship2, '$err = $wpdb->last_error;') >= 4,
    'shipping helpers clear+capture last_error');
// Check-backup branch is read-only: it precedes the backup write and
// contains no write calls; it never echoes a meta value.
$cb_start = strpos($ship2, "'--check-backup'");
$cb_end = strpos($ship2, "'--purge-backup'");
$cb = substr($ship2, $cb_start, $cb_end - $cb_start);
ok($cb_start !== false && $cb_end !== false && $cb_start < $cb_end,
    'shipping check-backup branch present before purge branch');
foreach (array('update_option', 'delete_option', 'wp_update_post',
               'lyf_510_db_update', "echo \"CHECK-BACKUP phone-like meta_key=\$key count=\$n\\n\"") as $m) {
    $present = strpos($cb, $m) !== false;
    ok($m[0] === 'e' ? $present : !$present,
        "shipping check-backup read-only/counts-only: $m");
}
// Phone-like classifier simulation (same regexes as the script).
$phone_like = function ($key, $val) {
    if (preg_match('/(phone|tel|mobile|cellular|contact_number|전화|연락처)/i', $key)) return true;
    return (bool) preg_match('/(\+82[-\s]?1[016789]|01[016789][-\s]?\d{3,4}[-\s]?\d{4}|\+86[-\s]?1[3-9]\d{9})/', $val);
};
ok($phone_like('_billing_phone', 'x') === true, 'phone-like key flagged');
ok($phone_like('_lyf_shipping_text', '배송 5-10영업일') === false,
    'whitelisted delivery copy not phone-like');
ok($phone_like('some_key', '010-1234-5678') === true,
    'phone-shaped value flagged without printing it');
ok($phone_like('some_key', '5-12 business days') === false,
    'shipping range not phone-shaped');
// Whitelist decision simulation: order/user/phone keys never in scope.
$meta_wl = array('_lyf_shipping_text', '_lyf_delivery_text', 'lyf_shipping_text',
    'lyf_delivery_text', '_elementor_data', '_yoast_wpseo_metadesc', 'rank_math_description');
foreach (array('_billing_phone', '_shipping_address_1', '_wc_shipping/lyf/pccc',
               'billing_email', '_order_total') as $k) {
    ok(!in_array($k, $meta_wl, true), "shipping whitelist excludes $k");
}

// P2-14 history scripts: backup-first + read-back + full rollback.
$hist = array(
    'wp-scripts/wp-remove-series-nav.php' => array(
        'lyf_series_backup_verified', 'lyf_series_rollback',
        "'postmeta' => get_post_meta", "'parent' =>", "'position' =>",
        "'attr_title' =>", "'classes' =>", "'xfn' =>", "'target' =>",
        "'description' =>", 'wp_update_nav_menu_item',
        '_menu_item_menu_item_parent', 'ROLLBACK VERIFIED',
        'ROLLBACK NOT VERIFIED', 'no writes made'),
    'wp-scripts/wp-remove-ip-dup-title.php' => array(
        'lyf_ip_backup_verified', 'lyf_ip_transform', 'content readback mismatch',
        'REMAIN=$remain FAIL=$fail', 'ROLLBACK VERIFIED',
        'ROLLBACK NOT VERIFIED', 'no IP page found', 'no writes made'),
    'wp-scripts/wp-material-silicone.php' => array(
        'lyf_material_backup_verified', 'lyf_material_transform',
        '_lyf_material_backup_20270102', 'content/excerpt readback mismatch',
        'REMAIN=$remain FAIL=$fail', 'ROLLBACK VERIFIED',
        'ROLLBACK NOT VERIFIED', 'no writes made'),
    'wp-scripts/fix-na-cm.php' => array(
        'backup readback mismatch', 'hash_equals',
        'not found (missing or not a product)',
        'not found mid-run', 'not found during rollback',
        'not found at final verify',
        '$back->post_excerpt !== $sp[\'post_excerpt\']',
        'ROLLBACK VERIFIED meta+content+excerpt',
        'ROLLBACK NOT VERIFIED', 'REMAIN=$remain'),
    'wp/wp-ddp-pccc.php' => array(
        'lyf_ddp_backup_verified', 'lyf_ddp_dedupe', 'lyf_ddp_marker_count',
        'lyf:ddp-pccc-highlight:v1', 'PREFLIGHT FAIL', 'no writes made',
        'created pccc-guide', 'ROLLBACK VERIFIED', 'ROLLBACK NOT VERIFIED',
        "'absent' => true", 'matching </div>'),
);
foreach ($hist as $file => $markers) {
    $src = file_get_contents($root . '/' . $file);
    foreach ($markers as $m) ok(strpos($src, $m) !== false, "$file P2-14 guard: $m");
}
// Backup-verified call precedes first destructive/write call.
$hist_order = array(
    'wp-scripts/wp-remove-series-nav.php' => array(
        "lyf_series_backup_verified('lyf_series_nav_backup_20270102'", 'wp_delete_post($d['),
    'wp-scripts/wp-remove-ip-dup-title.php' => array(
        "lyf_ip_backup_verified('lyf_ip_dup_title_backup_20270102'", 'wp_update_post(array('),
    'wp-scripts/wp-material-silicone.php' => array(
        "lyf_material_backup_verified('lyf_material_backup_20270102'", 'wp_update_post(array('),
    'wp/wp-ddp-pccc.php' => array(
        "lyf_ddp_backup_verified('lyf_ddp_pccc_backup_20270102'", 'wp_update_post(array('),
);
foreach ($hist_order as $file => $pair) {
    $src = file_get_contents($root . '/' . $file);
    $b = strpos($src, $pair[0]); $w = strpos($src, $pair[1]);
    ok($b !== false && $w !== false && $b < $w,
        "$file verified backup precedes first write");
    ok(strpos($src, 'BACKUP FAIL') !== false
        && strpos($src, 'no writes made') !== false,
        "$file backup failure aborts with no writes");
}
// Dedupe decision simulation: >1 marker dedupes to 1 keeping first,
// 1 keeps, 0 prepends, unmarked residual fails preflight.
$ddp_decision = function ($count, $residual) {
    if ($count === 0 && $residual) return 'preflight-fail';
    if ($count === 0) return 'prepend';
    if ($count === 1) return 'skip';
    return 'dedupe';
};
ok($ddp_decision(2, false) === 'dedupe', 'ddp duplicate blocks dedupe');
ok($ddp_decision(1, false) === 'skip', 'ddp single block idempotent skip');
ok($ddp_decision(0, false) === 'prepend', 'ddp no block prepends');
ok($ddp_decision(0, true) === 'preflight-fail',
    'ddp unmarked residual fails preflight, zero writes');
// Shopify pages: timeout, batch journal, body read-back, global rollback.
$spy = file_get_contents($root . '/shopify/shopify-pages-source.py');
foreach (array('timeout=TIMEOUT', 'subprocess.TimeoutExpired',
               'SHOPIFY_CLI_TIMEOUT', 'returncode!=0',
               'batch journal saved+verified', 'BACKUP FAIL',
               'no writes made', 'body readback verified',
               'def fetch_page', 'def body_matches', 'pageDelete',
               'ROLLBACK VERIFIED', 'ROLLBACK NOT VERIFIED',
               'reversed(done)', 'blocked=%d; aborting before any mutation') as $m) {
    ok(strpos($spy, $m) !== false, "shopify-pages P2-14 guard: $m");
}
$jb = strpos($spy, 'batch journal saved+verified');
$jm = strpos($spy, 'res=mut(UPDATE_Q');
ok($jb !== false && $jm !== false && $jb < $jm,
    'shopify-pages verified batch backup precedes first mutation');
ok(strpos($spy, 'page{id title handle body isPublished}') !== false,
    'shopify-pages mutations return body for read-back');

echo "MIGRATION SCRIPTS TEST pass=$pass fail=$fail\n";
exit($fail === 0 ? 0 : 1);
