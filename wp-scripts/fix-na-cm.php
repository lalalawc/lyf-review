<?php
/* Run via: wp eval-file fix-na-cm.php
   All published products (ko/en/ja). Idempotent.
   - Clears _length/_width/_height meta that is non-numeric or <= 0
     (e.g. literal "N/A"), which makes WooCommerce format dimensions
     as "N/A cm" / "該当なし cm" in the size/weight guide line.
   - Strips the same bogus segment from post_content/post_excerpt.
   GPT 629e78f #20: mandatory backup before any write (backup failure =
   abort, nothing changed), every write readback-verified, first
   failure stops the run with exit 1 (no silent partial success).
   GPT P2-14: backup file read-back verified (decode + hash compare)
   before any write; a target post that does not exist is an explicit
   FAIL before backup/write (never a null dereference); rollback
   verification covers post_excerpt as well as content + meta; final
   remain scan (bogus meta / N/A cm segment) must be zero or the run
   rolls back and exits 1. Backup files: delete within 30 days /
   after visitor verify. */
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }

$ids = get_posts(array(
    'post_type'      => 'product',
    'post_status'    => 'publish',
    'posts_per_page' => -1,
    'fields'         => 'ids',
));
echo 'products=' . count($ids) . "\n";

/* ---- mandatory backup (meta + content/excerpt of every target) ---- */
$backup_dir = getenv('LYF_BACKUP_DIR') ?: dirname(ABSPATH) . '/lyf-backups';
if (!is_dir($backup_dir) && !mkdir($backup_dir, 0700, true)) {
    fwrite(STDERR, "FAIL cannot create backup dir $backup_dir, aborting before any write\n");
    exit(1);
}
$snapshot = array();
foreach ($ids as $id) {
    $post = get_post($id);
    if (!$post || $post->post_type !== 'product') {
        fwrite(STDERR, "FAIL product id=$id not found (missing or not a product), aborting before any write\n");
        exit(1);
    }
    $snapshot[] = array(
        'id' => (int) $id,
        'slug' => $post->post_name,
        '_length' => get_post_meta($id, '_length', true),
        '_width' => get_post_meta($id, '_width', true),
        '_height' => get_post_meta($id, '_height', true),
        'post_content' => $post->post_content,
        'post_excerpt' => $post->post_excerpt,
    );
}
$backup_file = $backup_dir . '/fix-na-cm-' . date('Ymd-His') . '.json';
$backup_json = json_encode($snapshot, JSON_UNESCAPED_UNICODE);
if ($backup_json === false
    || file_put_contents($backup_file, $backup_json) === false
    || !is_file($backup_file) || filesize($backup_file) === 0) {
    fwrite(STDERR, "FAIL backup write failed ($backup_file), aborting before any write\n");
    exit(1);
}
@chmod($backup_file, 0600);
// Backup read-back: re-read the file, decode, hash-compare against
// the in-memory snapshot. A backup that cannot be read back is no
// backup -- abort before any data write.
$backup_back = file_get_contents($backup_file);
$backup_decoded = ($backup_back === false) ? null : json_decode($backup_back, true);
if (!is_array($backup_decoded)
    || !hash_equals(hash('sha256', serialize($backup_decoded)),
                    hash('sha256', serialize($snapshot)))) {
    fwrite(STDERR, "FAIL backup readback mismatch ($backup_file), aborting before any write\n");
    exit(1);
}
echo "backup $backup_file (readback verified, " . count($snapshot) . " products)\n";
function lyf_na_rollback($snapshot, $backup_file) {
    $fail = 0;
    foreach ($snapshot as $sp) {
        foreach (array('_length','_width','_height') as $k) {
            if ($sp[$k] === '' || $sp[$k] === null) delete_post_meta($sp['id'], $k);
            else update_post_meta($sp['id'], $k, $sp[$k]);
            if ((string)get_post_meta($sp['id'], $k, true) !== (string)($sp[$k] ?? '')) $fail++;
        }
        $cur = get_post($sp['id']);
        if (!$cur) {
            echo "ROLLBACK FAIL product id={$sp['id']} not found during rollback\n";
            $fail++;
            continue;
        }
        if ($cur->post_content !== $sp['post_content'] || $cur->post_excerpt !== $sp['post_excerpt']) {
            $r = wp_update_post(array('ID'=>$sp['id'],'post_content'=>$sp['post_content'],'post_excerpt'=>$sp['post_excerpt']), true);
            clean_post_cache($sp['id']);
            $back = get_post($sp['id']);
            if (is_wp_error($r) || !$back
                || $back->post_content !== $sp['post_content']
                || $back->post_excerpt !== $sp['post_excerpt']) $fail++;
        }
    }
    if ($fail) {
        fwrite(STDERR, "ROLLBACK FAIL ALARM ROLLBACK NOT VERIFIED ($fail), manual restore required from $backup_file\n");
    } else {
        echo "ROLLBACK VERIFIED meta+content+excerpt match snapshot for " . count($snapshot) . " products\n";
    }
    return $fail;
}

$pattern = '/(크기|Size|サイズ)\s*:\s*(?:N\/A|該当なし|해당\s*없음|없음)\s*cm\s*\/\s*/u';
$fail = 0;

foreach ($ids as $id) {
    $changed = array();
    foreach (array('_length', '_width', '_height') as $key) {
        $v = get_post_meta($id, $key, true);
        if ($v !== '' && $v !== null && (!is_numeric($v) || (float) $v <= 0)) {
            delete_post_meta($id, $key);
            $back = get_post_meta($id, $key, true);
            if ($back !== '' && $back !== null) {
                echo "FAIL id=$id $key still '$back' after delete, rolling back\n"; lyf_na_rollback($snapshot, $backup_file); exit(1);
            }
            $changed[] = "$key='$v' cleared";
        }
    }
    $post = get_post($id);
    if (!$post || $post->post_type !== 'product') {
        echo "FAIL product id=$id not found mid-run, rolling back\n";
        lyf_na_rollback($snapshot, $backup_file); exit(1);
    }
    $content = preg_replace($pattern, '', $post->post_content);
    $excerpt = preg_replace($pattern, '', $post->post_excerpt);
    if ($content !== $post->post_content || $excerpt !== $post->post_excerpt) {
        $r = wp_update_post(array(
            'ID'           => $id,
            'post_content' => $content,
            'post_excerpt' => $excerpt,
        ), true);
        if (is_wp_error($r)) {
            echo "FAIL id=$id content " . $r->get_error_message() . ", rolling back\n"; lyf_na_rollback($snapshot, $backup_file); exit(1);
        }
        clean_post_cache($id);
        $back = get_post($id);
        if (!$back || $back->post_content !== $content || $back->post_excerpt !== $excerpt) {
            echo "FAIL id=$id readback mismatch, rolling back\n"; lyf_na_rollback($snapshot, $backup_file); exit(1);
        }
        $changed[] = 'content cleaned';
    }
    if (function_exists('wc_delete_product_transients')) {
        wc_delete_product_transients($id);
    }
    echo "id=$id " . ($changed ? implode('; ', $changed) : 'already clean') . "\n";
}
// Final remain scan: no bogus dimension meta, no N/A cm segment in
// content/excerpt of any target. Anything left = rollback + exit 1.
$remain = 0;
foreach ($ids as $id) {
    foreach (array('_length', '_width', '_height') as $key) {
        $v = get_post_meta($id, $key, true);
        if ($v !== '' && $v !== null && (!is_numeric($v) || (float) $v <= 0)) $remain++;
    }
    $post = get_post($id);
    if (!$post) { echo "FAIL product id=$id not found at final verify\n"; $remain++; continue; }
    if (preg_match($pattern, $post->post_content) || preg_match($pattern, $post->post_excerpt)) $remain++;
}
echo "REMAIN=$remain\n";
if ($remain > 0) {
    echo "FAIL remain=$remain after fix, rolling back\n";
    lyf_na_rollback($snapshot, $backup_file);
    exit(1);
}
echo "done OK\n";
exit(0);
