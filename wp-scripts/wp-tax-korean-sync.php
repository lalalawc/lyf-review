<?php
// WP sync 2027-01-02: Korean pages (8) + Snippet #9 import/verify.
// Run on VM after DB backup, same dir as cleaned.json + snippet json:
//   sudo -u www-data wp --path=/var/www/wp-test eval-file wp-tax-korean-sync.php
// Tax copy itself ships in mu-plugin lyf-fix-20261227.php via deploy.sh;
// this script only syncs page content + snippet, with backups + asserts.
global $wpdb;
$fail = 0;

// --- 1. Korean pages from cleaned.json (Shopify cleaned version) ---
$data = json_decode(file_get_contents(__DIR__ . '/cleaned.json'), true);
if (!$data) { fwrite(STDERR, "cleaned.json unreadable\n"); exit(1); }
$slugs = ['about-us','customer-service','shipping-return','safety-notice',
          'privacy-policy','faq','tactile-guide','intellectual-property-rights'];
foreach ($slugs as $slug) {
    $p = get_page_by_path($slug);
    if (!$p) { echo "MISSING $slug\n"; $fail++; continue; }
    update_post_meta($p->ID, '_lyf_backup_20270102_title', $p->post_title);
    update_post_meta($p->ID, '_lyf_backup_20270102_content', $p->post_content);
    wp_update_post(['ID'=>$p->ID,'post_title'=>$data[$slug]['title'],'post_content'=>$data[$slug]['body']]);
    $now = get_post($p->ID);
    $ok = ($now->post_title === $data[$slug]['title']);
    echo ($ok ? "OK " : "FAIL ") . "$slug title={$now->post_title}\n";
    if (!$ok) $fail++;
}

// --- 2. Snippet #9: import repo code if DB differs, keep active, verify ---
$table = $wpdb->prefix . 'snippets';
$row = $wpdb->get_row($wpdb->prepare("SELECT id,name,code,active FROM $table WHERE id=%d", 9));
$repo = json_decode(file_get_contents(__DIR__ . '/lyf-home-multi-add.code-snippets.json'), true);
$code = $repo['snippets'][0]['code'] ?? '';
if (!$row) { echo "SNIPPET9 MISSING in DB\n"; $fail++; }
elseif (!$code) { echo "SNIPPET9 repo json unreadable\n"; $fail++; }
else {
    echo "SNIPPET9 DB sha256=" . hash('sha256',$row->code) . " active={$row->active}\n";
    echo "SNIPPET9 REPO sha256=" . hash('sha256',$code) . "\n";
    if (!hash_equals(hash('sha256',$row->code), hash('sha256',$code))) {
        update_option('lyf_snippet9_backup_20270102', $row->code, false);
        $wpdb->update($table, ['code'=>$code,'active'=>1], ['id'=>9]);
        echo "SNIPPET9 IMPORTED (old code backed up to option lyf_snippet9_backup_20270102)\n";
    } elseif ((int)$row->active !== 1) {
        $wpdb->update($table, ['active'=>1], ['id'=>9]);
        echo "SNIPPET9 REACTIVATED\n";
    }
    $row2 = $wpdb->get_row($wpdb->prepare("SELECT code,active FROM $table WHERE id=%d", 9));
    $match = hash_equals(hash('sha256',$row2->code), hash('sha256',$code)) && (int)$row2->active === 1;
    echo $match ? "SNIPPET9 MATCH active\n" : "SNIPPET9 STILL DIFF\n";
    if (!$match) $fail++;
}
echo $fail === 0 ? "WP TAX-KOREAN-SNIPPET9 OK\n" : "WP TAX-KOREAN-SNIPPET9 FAIL=$fail\n";
exit($fail === 0 ? 0 : 1);
