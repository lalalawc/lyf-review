<?php
/* Run via: wp eval-file fix-na-cm.php
   All published products (ko/en/ja). Idempotent.
   - Clears _length/_width/_height meta that is non-numeric or <= 0
     (e.g. literal "N/A"), which makes WooCommerce format dimensions
     as "N/A cm" / "該当なし cm" in the size/weight guide line.
   - Strips the same bogus segment from post_content/post_excerpt. */
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }

$ids = get_posts(array(
    'post_type'      => 'product',
    'post_status'    => 'publish',
    'posts_per_page' => -1,
    'fields'         => 'ids',
));
echo 'products=' . count($ids) . "\n";

$pattern = '/(크기|Size|サイズ)\s*:\s*(?:N\/A|該当なし|해당\s*없음|없음)\s*cm\s*\/\s*/u';

foreach ($ids as $id) {
    $changed = array();
    foreach (array('_length', '_width', '_height') as $key) {
        $v = get_post_meta($id, $key, true);
        if ($v !== '' && $v !== null && (!is_numeric($v) || (float) $v <= 0)) {
            delete_post_meta($id, $key);
            $changed[] = "$key='" . $v . "' cleared";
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
        $changed[] = is_wp_error($r)
            ? 'content FAIL ' . $r->get_error_message()
            : 'content cleaned';
    }
    if (function_exists('wc_delete_product_transients')) {
        wc_delete_product_transients($id);
    }
    echo "id=$id " . ($changed ? implode('; ', $changed) : 'already clean') . "\n";
}
echo "done\n";
