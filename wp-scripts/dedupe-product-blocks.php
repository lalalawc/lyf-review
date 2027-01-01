<?php
/* Run via: wp eval-file dedupe-product-blocks.php [--dry-run]
   KO products 10-14 only. Idempotent.
   Fixes found 2026-12-31 audit:
   - '한국 배송 관세 안내' block duplicated x2 in every KO product description
   - PCCC notice blocks x3 (short link + detailed + bottom box); keep the longest (detailed)
   - '크기: N/A cm / 무게:' guide line (real size is in the spec table above it)
   - Short-desc shipping line '주문 후 영업일 기준 5–12일 이내 도착 예정입니다'
     contradicts dispatch 1-2 + transit 5-12 stated everywhere else. */
if (!defined('ABSPATH')) { fwrite(STDERR, "run via wp eval-file\n"); exit(1); }
$dry = in_array('--dry-run', $GLOBALS['argv'] ?? array(), true) || getenv('LYF_DRY_RUN') === '1';
$ids = array(10, 11, 12, 13, 14);
$fail=0;
if(!class_exists('DOMDocument')){fwrite(STDERR,"FAIL DOMDocument missing, abort\n");exit(1);}

function lyf_leaf_blocks(DOMDocument $doc) {
    $out = array();
    foreach (array('p', 'div', 'li') as $tag) {
        foreach ($doc->getElementsByTagName($tag) as $el) {
            $has_block_child = false;
            foreach ($el->childNodes as $c) {
                if ($c->nodeType === XML_ELEMENT_NODE
                    && in_array(strtolower($c->nodeName), array('p','div','table','ul','ol','section'), true)) {
                    $has_block_child = true; break;
                }
            }
            if ($has_block_child) continue;
            $text = trim(preg_replace('/\s+/u', ' ', $el->textContent));
            if ($text !== '' && mb_strlen($text) <= 700) $out[] = array($el, $text);
        }
    }
    return $out;
}

foreach ($ids as $id) {
    $post = get_post($id);
    if (!$post) { echo "SKIP id=$id not found\n"; continue; }
    $content = $post->post_content;
    $excerpt = $post->post_excerpt;
    $orig_c = $content; $orig_e = $excerpt;

    // Text-level fixes (content + excerpt)
    $pairs = array(
        '크기: N/A cm / 무게:' => '무게:',
        '크기: N/A cm/무게:'   => '무게:',
        '주문 후 영업일 기준 5–12일 이내 도착 예정입니다' => '주문 후 1–2영업일 이내 출고 · 배송 5–12영업일',
        '주문 후 영업일 기준 5-12일 이내 도착 예정입니다' => '주문 후 1–2영업일 이내 출고 · 배송 5-12영업일',
    );
    foreach ($pairs as $from => $to) {
        $content = str_replace($from, $to, $content);
        $excerpt = str_replace($from, $to, $excerpt);
    }

    // Block-level dedupe (content only)
    $removed = 0;
    if (class_exists('DOMDocument')) {
        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?><div id="lyf-root">' . $content . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        $blocks = lyf_leaf_blocks($doc);

        $customs = array(); $pccc = array();
        foreach ($blocks as $b) {
            if (mb_strpos($b[1], '한국 배송 관세 안내') !== false) $customs[] = $b;
            elseif (mb_strpos($b[1], 'PCCC') !== false
                && (mb_strpos($b[1], '입력 필수') !== false || mb_strpos($b[1], '필수:') !== false)) $pccc[] = $b;
        }
        // Customs: keep first, remove rest
        for ($i = 1; $i < count($customs); $i++) {
            if ($customs[$i][0]->parentNode) { $customs[$i][0]->parentNode->removeChild($customs[$i][0]); $removed++; }
        }
        // PCCC: keep longest (detailed), remove rest
        if (count($pccc) > 1) {
            $keep = 0; $best = -1;
            foreach ($pccc as $i => $b) { $l = mb_strlen($b[1]); if ($l > $best) { $best = $l; $keep = $i; } }
            foreach ($pccc as $i => $b) {
                if ($i === $keep) continue;
                if ($b[0]->parentNode) { $b[0]->parentNode->removeChild($b[0]); $removed++; }
            }
        }
        if ($removed > 0) {
            $root = $doc->getElementsByTagName('div')->item(0); // #lyf-root wrapper
            $html = '';
            foreach ($root->childNodes as $c) $html .= $doc->saveHTML($c);
            $content = $html;
        }
        echo "id=$id customs=" . count($customs) . " pccc=" . count($pccc) . " removed=$removed\n";
    } else {
        echo "FAIL DOMDocument missing id=$id\n"; $fail++; continue;
    }

    if ($content === $orig_c && $excerpt === $orig_e) { echo "id=$id no change (already clean)\n"; continue; }
    if ($dry) { echo "id=$id DRY-RUN would update\n"; continue; }
    $r = wp_update_post(array('ID' => $id, 'post_content' => $content, 'post_excerpt' => $excerpt), true);
    if(is_wp_error($r)){echo "FAIL id=$id ".$r->get_error_message()."\n";$fail++;continue;} echo "UPDATED id=$id\n"; $rb=get_post($id); if(!$rb||$rb->post_content!==$content||$rb->post_excerpt!==$excerpt){echo "FAIL readback id=$id\n";$fail++;continue;}
    if (function_exists('wc_delete_product_transients')) wc_delete_product_transients($id);
}
echo ($dry?"DRY-RUN done":"done")." fail=$fail\n"; if($fail) exit(1);
