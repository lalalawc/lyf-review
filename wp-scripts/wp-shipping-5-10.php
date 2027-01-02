<?php
// WP shipping transit 5-12 -> 5-10 business days (dispatch 1-2 unchanged).
// GPT f7532a3 P2-4: backup posts+postmeta+options, verify all scopes,
// failure rolls back all scopes from in-run snapshot, exit reflects result.
// GPT 65c2e91 P1-1: plan ALL changes first, persist + read-back verify
// the backup, only then write data.
// GPT P1-7 + P2-13: NO full postmeta scan. Whitelisted scope only:
//   posts    post_type IN ('page','product'), post_content/excerpt only
//   postmeta JOIN posts page/product AND meta_key IN explicit
//            delivery-copy whitelist below (order/user/phone/address/
//            billing/PCCC meta keys are not whitelisted, so never read,
//            backed up, or written)
//   options  explicit delivery-copy option-name whitelist only
//            (no woocommerce_% wildcard scan).
// Every $wpdb call goes through a helper clearing+checking
// $wpdb->last_error; query failure is never read as "no rows";
// verification failure exits non-zero after rollback.
// Run: wp --path=/var/www/wp-test eval-file wp-shipping-5-10.php
// Idempotent. Backup option: lyf_shipping_510_backup_20270102
// (first-seen original wins per key).
// Backup expiry/cleanup: delete once 5-10 copy is visitor-verified,
// in any case within 30 days of the creating run:
//   wp --path=/var/www/wp-test eval-file wp-shipping-5-10.php -- --purge-backup
// Read-only audit of an EXISTING backup (e.g. written by the old
// unscoped version): writes nothing, reports only counts + meta_key
// names, never prints any meta value / phone number:
//   sudo -u www-data wp --path=/var/www/wp-test eval-file \
//     wp-shipping-5-10.php -- --check-backup
//   exit 0 = clean/absent, 2 = phone-like/out-of-whitelist meta
//   present (purge it), 1 = query failure.
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }
global $wpdb;
$patterns = array('5–12','5-12','5~12','5〜12');
$replace  = array('5–10','5-10','5~10','5〜10');
$lyf_510_meta_whitelist = array(
    '_lyf_shipping_text', '_lyf_delivery_text',
    'lyf_shipping_text', 'lyf_delivery_text',
    '_elementor_data',
    '_yoast_wpseo_metadesc', 'rank_math_description',
);
$lyf_510_option_whitelist = array(
    'lyf_shipping_text', 'lyf_delivery_text',
    'woocommerce_shipping_text', 'woocommerce_delivery_text',
);
$lyf_510_backup_name = 'lyf_shipping_510_backup_20270102';

function lyf_510_walk($v, $patterns, $replace, &$hit) {
    if (is_string($v)) { $n = str_replace($patterns, $replace, $v); if ($n !== $v) $hit = true; return $n; }
    if (is_array($v)) { foreach ($v as $k => $x) $v[$k] = lyf_510_walk($x, $patterns, $replace, $hit); }
    return $v;
}
function lyf_510_db_get_results($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $rows = $wpdb->get_results($sql);
    $err = $wpdb->last_error;
    return $rows;
}
function lyf_510_db_get_row($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $row = $wpdb->get_row($sql);
    $err = $wpdb->last_error;
    return $row;
}
function lyf_510_db_get_var($sql, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $val = $wpdb->get_var($sql);
    $err = $wpdb->last_error;
    return $val;
}
function lyf_510_db_update($table, $data, $where, &$err) {
    global $wpdb;
    $wpdb->last_error = '';
    $upd = $wpdb->update($table, $data, $where);
    $err = $wpdb->last_error;
    if ($upd === false && $err === '') $err = 'update returned false';
    return $upd;
}
function lyf_510_backup_verified($name, $value) {
    global $wpdb;
    update_option($name, $value, false);
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    $raw = lyf_510_db_get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name), $err);
    if ($err !== '' || $raw === null) return false;
    $back = maybe_unserialize($raw);
    return hash_equals(hash('sha256', serialize($back)),
                       hash('sha256', serialize($value)));
}
// Phone-like classification for --check-backup: by meta_key name or
// phone-shaped value. Bool only; callers report counts + meta_key
// names only, never the value itself.
function lyf_510_phone_like($key, $raw_value) {
    if (preg_match('/(phone|tel|mobile|cellular|contact_number|전화|연락처)/i', (string) $key)) return true;
    $v = is_string($raw_value) ? $raw_value : serialize($raw_value);
    return (bool) preg_match('/(\+82[-\s]?1[016789]|01[016789][-\s]?\d{3,4}[-\s]?\d{4}|\+86[-\s]?1[3-9]\d{9})/', $v);
}

$lyf_510_args = (isset($args) && is_array($args)) ? $args : array();
if (in_array('--check-backup', $lyf_510_args, true)) {
    // READ-ONLY: no writes of any kind in this branch.
    $raw = lyf_510_db_get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",
        $lyf_510_backup_name), $err);
    if ($err !== '') {
        fwrite(STDERR, "CHECK-BACKUP FAIL query failed: $err\n");
        exit(1);
    }
    if ($raw === null) {
        echo "CHECK-BACKUP $lyf_510_backup_name absent meta_entries=0 phone_like=0 out_of_whitelist=0\n";
        echo "CHECK-BACKUP OK no backup to audit\n";
        exit(0);
    }
    $backup = maybe_unserialize($raw);
    $meta = (is_array($backup) && isset($backup['meta']) && is_array($backup['meta']))
        ? $backup['meta'] : array();
    $phone_by_key = array(); $oow_by_key = array();
    foreach ($meta as $entry) {
        $key = (is_array($entry) && isset($entry['key'])) ? (string) $entry['key'] : '(unknown-key)';
        $val = (is_array($entry) && isset($entry['raw'])) ? $entry['raw'] : '';
        if (lyf_510_phone_like($key, $val)) {
            $phone_by_key[$key] = isset($phone_by_key[$key]) ? $phone_by_key[$key] + 1 : 1;
        }
        if (!in_array($key, $lyf_510_meta_whitelist, true)) {
            $oow_by_key[$key] = isset($oow_by_key[$key]) ? $oow_by_key[$key] + 1 : 1;
        }
    }
    $phone_total = array_sum($phone_by_key);
    $oow_total = array_sum($oow_by_key);
    echo "CHECK-BACKUP $lyf_510_backup_name meta_entries=" . count($meta)
        . " phone_like=$phone_total out_of_whitelist=$oow_total\n";
    foreach ($phone_by_key as $key => $n) echo "CHECK-BACKUP phone-like meta_key=$key count=$n\n";
    foreach ($oow_by_key as $key => $n) echo "CHECK-BACKUP out-of-whitelist meta_key=$key count=$n\n";
    if ($phone_total > 0 || $oow_total > 0) {
        echo "CHECK-BACKUP FOUND purge the backup after confirming no restore is needed: "
            . "wp eval-file wp-shipping-5-10.php -- --purge-backup\n";
        exit(2);
    }
    echo "CHECK-BACKUP OK no phone-like or out-of-whitelist meta in backup\n";
    exit(0);
}
if (in_array('--purge-backup', $lyf_510_args, true)) {
    delete_option($lyf_510_backup_name);
    wp_cache_delete($lyf_510_backup_name, 'options');
    wp_cache_delete('alloptions', 'options');
    $raw = lyf_510_db_get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s",
        $lyf_510_backup_name), $err);
    if ($err !== '' || $raw !== null) {
        fwrite(STDERR, "PURGE-BACKUP FAIL $lyf_510_backup_name still present or query failed: $err\n");
        exit(1);
    }
    echo "PURGE-BACKUP OK $lyf_510_backup_name deleted and DB-verified absent\n";
    exit(0);
}

// GPT c8fda98 P2: rollback verified only after cache clear + direct
// DB re-read + item-by-item compare (posts content+excerpt, postmeta
// post_id+key+raw, options raw).
function lyf_510_rollback_verify($snap) {
    global $wpdb;
    $errors = array(); $checked = 0;
    foreach ($snap['posts'] as $id => $orig) {
        clean_post_cache($id);
        wp_cache_delete($id, 'posts');
        $row = lyf_510_db_get_row($wpdb->prepare(
            "SELECT ID,post_content,post_excerpt FROM {$wpdb->posts} WHERE ID=%d", $id), $err);
        if ($err !== '') { $errors[] = "post $id readback query failed after rollback: $err"; continue; }
        if (!$row) { $errors[] = "post $id missing in DB after rollback"; continue; }
        if ($row->post_content !== $orig['content']) $errors[] = "post $id content mismatch after rollback";
        if ($row->post_excerpt !== $orig['excerpt']) $errors[] = "post $id excerpt mismatch after rollback";
        $checked++;
    }
    foreach ($snap['meta'] as $meta_id => $orig) {
        clean_post_cache($orig['post_id']);
        $row = lyf_510_db_get_row($wpdb->prepare(
            "SELECT meta_id,post_id,meta_key,meta_value FROM {$wpdb->postmeta} WHERE meta_id=%d", $meta_id), $err);
        if ($err !== '') { $errors[] = "meta $meta_id readback query failed after rollback: $err"; continue; }
        if (!$row) { $errors[] = "meta $meta_id missing in DB after rollback"; continue; }
        if ((int) $row->post_id !== (int) $orig['post_id']) $errors[] = "meta $meta_id post_id mismatch after rollback";
        if ($row->meta_key !== $orig['key']) $errors[] = "meta $meta_id key mismatch after rollback";
        if ($row->meta_value !== $orig['raw']) $errors[] = "meta $meta_id raw value mismatch after rollback";
        $checked++;
    }
    foreach ($snap['options'] as $name => $raw) {
        wp_cache_delete($name, 'options');
        wp_cache_delete('alloptions', 'options');
        $back = lyf_510_db_get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name), $err);
        if ($err !== '') { $errors[] = "option $name readback query failed after rollback: $err"; continue; }
        if ($back === null) { $errors[] = "option $name missing in DB after rollback"; continue; }
        if ($back !== $raw) $errors[] = "option $name raw value mismatch after rollback";
        $checked++;
    }
    return array($checked, $errors);
}
$backup = get_option('lyf_shipping_510_backup_20270102', array());
if (!is_array($backup)) $backup = array();
foreach (array('posts','meta','options') as $k) if (!isset($backup[$k]) || !is_array($backup[$k])) $backup[$k] = array();
foreach ($backup as $k => $v) {
    if (is_numeric($k) && is_array($v) && isset($v['content']) && !isset($backup['posts'][$k])) $backup['posts'][$k] = $v;
}
if (!isset($backup['_meta']) || !is_array($backup['_meta'])) {
    $backup['_meta'] = array('created_at' => time(),
        'scope' => 'page/product content+excerpt, whitelisted delivery-copy meta/options only',
        'cleanup' => 'delete within 30 days / after visitor verify: --purge-backup');
}
$snap = array('posts' => array(), 'meta' => array(), 'options' => array());
$plan = array('posts' => array(), 'meta' => array(), 'options' => array());
$changed = 0; $fail = 0;

// posts plan: page/product whitelist, content+excerpt only.
$rows = lyf_510_db_get_results(
    "SELECT ID, post_title, post_type, post_status, post_content, post_excerpt FROM {$wpdb->posts} "
    . "WHERE post_type IN ('page','product') "
    . "AND post_status NOT IN ('trash','auto-draft','inherit') "
    . "AND (post_content LIKE '%5%12%' OR post_excerpt LIKE '%5%12%')", $err);
if ($err !== '') { fwrite(STDERR, "FAIL posts plan query: $err; no writes made\n"); exit(1); }
foreach ($rows as $r) {
    $c = str_replace($patterns, $replace, $r->post_content);
    $e = str_replace($patterns, $replace, $r->post_excerpt);
    if ($c === $r->post_content && $e === $r->post_excerpt) continue;
    $snap['posts'][$r->ID] = array('content' => $r->post_content, 'excerpt' => $r->post_excerpt);
    if (!isset($backup['posts'][$r->ID])) {
        $backup['posts'][$r->ID] = array('title' => $r->post_title, 'type' => $r->post_type,
            'status' => $r->post_status, 'content' => $r->post_content, 'excerpt' => $r->post_excerpt);
    }
    $plan['posts'][$r->ID] = array('content' => $c, 'excerpt' => $e,
        'label' => "{$r->post_type}/{$r->post_status} {$r->post_title}");
}
// postmeta plan: page/product JOIN + meta_key whitelist only.
$meta_keys_sql = "'" . implode("','", array_map('esc_sql', $lyf_510_meta_whitelist)) . "'";
$meta = lyf_510_db_get_results(
    "SELECT pm.meta_id, pm.post_id, pm.meta_key, pm.meta_value "
    . "FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id "
    . "WHERE p.post_type IN ('page','product') "
    . "AND pm.meta_key IN ($meta_keys_sql) "
    . "AND pm.meta_value LIKE '%5%12%'", $err);
if ($err !== '') { fwrite(STDERR, "FAIL meta plan query: $err; no writes made\n"); exit(1); }
foreach ($meta as $m) {
    if (!in_array($m->meta_key, $lyf_510_meta_whitelist, true)) continue;
    $val = maybe_unserialize($m->meta_value); $hit = false;
    $new = lyf_510_walk($val, $patterns, $replace, $hit);
    if (!$hit) continue;
    $snap['meta'][$m->meta_id] = array('post_id' => (int) $m->post_id, 'key' => $m->meta_key, 'raw' => $m->meta_value);
    if (!isset($backup['meta'][$m->meta_id])) $backup['meta'][$m->meta_id] = $snap['meta'][$m->meta_id];
    $plan['meta'][$m->meta_id] = array('post_id' => (int) $m->post_id,
        'key' => $m->meta_key, 'value' => maybe_serialize($new));
}
// options plan: explicit name whitelist only.
$opt_names_sql = "'" . implode("','", array_map('esc_sql', $lyf_510_option_whitelist)) . "'";
$opts = lyf_510_db_get_results(
    "SELECT option_name, option_value FROM {$wpdb->options} "
    . "WHERE option_name IN ($opt_names_sql) AND option_value LIKE '%5%12%'", $err);
if ($err !== '') { fwrite(STDERR, "FAIL options plan query: $err; no writes made\n"); exit(1); }
foreach ($opts as $o) {
    if (!in_array($o->option_name, $lyf_510_option_whitelist, true)) continue;
    $val = maybe_unserialize($o->option_value); $hit = false;
    $new = lyf_510_walk($val, $patterns, $replace, $hit);
    if (!$hit) continue;
    $snap['options'][$o->option_name] = $o->option_value;
    if (!isset($backup['options'][$o->option_name])) $backup['options'][$o->option_name] = $o->option_value;
    $plan['options'][$o->option_name] = $new;
}
if (!lyf_510_backup_verified('lyf_shipping_510_backup_20270102', $backup)) {
    fwrite(STDERR, "BACKUP FAIL lyf_shipping_510_backup_20270102 not persisted/read-back; aborting, no writes made\n");
    exit(1);
}
echo "BACKUP saved+verified lyf_shipping_510_backup_20270102\n";
// Apply the plan.
foreach ($plan['posts'] as $id => $new) {
    $upd = lyf_510_db_update($wpdb->posts,
        array('post_content' => $new['content'], 'post_excerpt' => $new['excerpt']),
        array('ID' => $id), $err);
    if ($upd === false || $upd === 0) { echo "FAIL POST $id: $err\n"; $fail++; continue; }
    clean_post_cache($id); $changed++; echo "POST $id {$new['label']}\n";
}
foreach ($plan['meta'] as $meta_id => $new) {
    $upd = lyf_510_db_update($wpdb->postmeta,
        array('meta_value' => $new['value']), array('meta_id' => $meta_id), $err);
    if ($upd === false || $upd === 0) { echo "FAIL META $meta_id: $err\n"; $fail++; continue; }
    clean_post_cache($new['post_id']); $changed++;
    echo "META {$new['post_id']} {$new['key']} meta_id=$meta_id\n";
}
foreach ($plan['options'] as $name => $new) {
    update_option($name, $new);
    wp_cache_delete($name, 'options');
    wp_cache_delete('alloptions', 'options');
    $back = lyf_510_db_get_var($wpdb->prepare(
        "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name), $err);
    if ($err !== '' || $back === null || $back !== maybe_serialize($new)) {
        echo "FAIL OPTION $name readback mismatch: $err\n"; $fail++; continue;
    }
    $changed++; echo "OPTION $name\n";
}

// Verify remain across the same whitelisted scopes only.
$remain = array('posts' => 0, 'meta' => 0, 'options' => 0);
foreach ($patterns as $p) {
    $like = '%' . $wpdb->esc_like($p) . '%';
    $n = lyf_510_db_get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('page','product') "
        . "AND post_status NOT IN ('trash','auto-draft','inherit') "
        . "AND (post_content LIKE %s OR post_excerpt LIKE %s)", $like, $like), $err);
    if ($err !== '') { echo "FAIL remain posts query: $err\n"; $fail++; } else $remain['posts'] += (int) $n;
    $n = lyf_510_db_get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id "
        . "WHERE p.post_type IN ('page','product') AND pm.meta_key IN ($meta_keys_sql) "
        . "AND pm.meta_value LIKE %s", $like), $err);
    if ($err !== '') { echo "FAIL remain meta query: $err\n"; $fail++; } else $remain['meta'] += (int) $n;
    $n = lyf_510_db_get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name IN ($opt_names_sql) "
        . "AND option_value LIKE %s", $like), $err);
    if ($err !== '') { echo "FAIL remain options query: $err\n"; $fail++; } else $remain['options'] += (int) $n;
}
$total_remain = $remain['posts'] + $remain['meta'] + $remain['options'];
echo "CHANGED=$changed REMAIN posts={$remain['posts']} meta={$remain['meta']} options={$remain['options']}\n";
if ($fail > 0 || $total_remain > 0) {
    $rb_errors = array();
    foreach ($snap['posts'] as $id => $orig) {
        $upd = lyf_510_db_update($wpdb->posts,
            array('post_content' => $orig['content'], 'post_excerpt' => $orig['excerpt']),
            array('ID' => $id), $err);
        if ($upd === false) $rb_errors[] = "post $id rollback write failed: $err";
        clean_post_cache($id);
    }
    foreach ($snap['meta'] as $meta_id => $orig) {
        $upd = lyf_510_db_update($wpdb->postmeta,
            array('meta_value' => $orig['raw']), array('meta_id' => $meta_id), $err);
        if ($upd === false) $rb_errors[] = "meta $meta_id rollback write failed: $err";
        clean_post_cache($orig['post_id']);
    }
    foreach ($snap['options'] as $name => $raw) {
        $upd = lyf_510_db_update($wpdb->options,
            array('option_value' => $raw), array('option_name' => $name), $err);
        if ($upd === false) $rb_errors[] = "option $name rollback write failed: $err";
        wp_cache_delete($name, 'options');
        wp_cache_delete('alloptions', 'options');
    }
    list($rb_checked, $rb_verify_errors) = lyf_510_rollback_verify($snap);
    $rb_errors = array_merge($rb_errors, $rb_verify_errors);
    $rb_total = count($snap['posts']) + count($snap['meta']) + count($snap['options']);
    if ($rb_errors) {
        foreach ($rb_errors as $e) fwrite(STDERR, "ROLLBACK FAIL ALARM $e\n");
        fwrite(STDERR, "WP SHIPPING 5-10 FAIL fail=$fail remain=$total_remain ROLLBACK NOT VERIFIED checked=$rb_checked/$rb_total errors=" . count($rb_errors) . " manual restore required\n");
        exit(1);
    }
    echo "ROLLBACK VERIFIED $rb_checked/$rb_total items (posts=" . count($snap['posts'])
        . " meta=" . count($snap['meta']) . " options=" . count($snap['options'])
        . ") match pre-run snapshot (cache cleared, DB re-read)\n";
    echo "WP SHIPPING 5-10 FAIL fail=$fail remain=$total_remain rolled back and verified\n";
    exit(1);
}
echo "WP SHIPPING 5-10 OK\n";
