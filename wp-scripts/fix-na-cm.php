<?php
/* Run via: wp eval-file fix-na-cm.php
   All published products (ko/en/ja). Idempotent.
   - Clears _length/_width/_height meta that is non-numeric or <= 0
     (e.g. literal "N/A"), which makes WooCommerce format dimensions
     as "N/A cm" / "該当なし cm" in the size/weight guide line.
   - Strips the same bogus segment from post_content/post_excerpt.
   GPT 629e78f #20: mandatory backup before any write (backup failure =
   abort, nothing changed), every write readback-verified, first
   failure stops the run with exit 1 (no silent partial success). */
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
    $snapshot[] = array(
        'id' => (int) $id,
        'slug' => $post ? $post->post_name : null,
        '_length' => get_post_meta($id, '_length', true),
        '_width' => get_post_meta($id, '_width', true),
        '_height' => get_post_meta($id, '_height', true),
        'post_content' => $post ? $post->post_content : null,
        'post_excerpt' => $post ? $post->post_excerpt : null,
    );
}
$backup_file = $backup_dir . '/fix-na-cm-' . date('Ymd-His') . '.json';
if (file_put_contents($backup_file, json_encode($snapshot, JSON_UNESCAPED_UNICODE)) === false
    || !is_file($backup_file) || filesize($backup_file) === 0) {
    fwrite(STDERR, "FAIL backup write failed ($backup_file), aborting before any write\n");
    exit(1);
}
@chmod($backup_file, 0600);
echo "backup $backup_file\n";
function lyf_na_rollback($snapshot, $backup_file) {
    $fail = 0;
    foreach ($snapshot as $sp) {
        foreach (array('_length','_width','_height') as $k) {
            if ($sp[$k] === '' || $sp[$k] === null) delete_post_meta($sp['id'], $k);
            else update_post_meta($sp['id'], $k, $sp[$k]);
            if ((string)get_post_meta($sp['id'], $k, true) !== (string)($sp[$k] ?? '')) $fail++;
        }
        $cur = get_post($sp['id']);
        if ($cur && ($cur->post_content !== $sp['post_content'] || $cur->post_excerpt !== $sp['post_excerpt'])) {
            $r = wp_update_post(array('ID'=>$sp['id'],'post_content'=>$sp['post_content'],'post_excerpt'=>$sp['post_excerpt']), true);
            clean_post_cache($sp['id']);
            if (is_wp_error($r) || get_post($sp['id'])->post_content !== $sp['post_content']) $fail++;
        }
    }
    echo $fail ? "ROLLBACK INCOMPLETE ($fail), restore from $backup_file\n" : "ROLLBACK OK\n";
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
echo "done\n";
