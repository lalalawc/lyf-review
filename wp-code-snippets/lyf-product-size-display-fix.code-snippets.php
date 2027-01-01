<?php

/**
 * LYF product size display fix
 */
add_action('template_redirect', function () {
if (!function_exists('is_product') || !is_product()) return;
$sku = (string) get_post_meta(get_the_ID(), '_sku', true);
$base = preg_replace('/-(KO|JA|EN)$/', '', $sku);
$lang = function_exists('pll_current_language') ? pll_current_language() : 'ko';
$sizes = array(
'LYF-001' => array('ko' => '크기: 지름 9cm × 높이 5.5cm', 'ja' => 'サイズ: 直径9cm × 高さ5.5cm', 'en' => 'Size: 9 cm diameter × 5.5 cm high'),
'LYF-002' => array('ko' => '크기: 지름 10cm × 높이 4cm', 'ja' => 'サイズ: 直径10cm × 高さ4cm', 'en' => 'Size: 10 cm diameter × 4 cm high'),
'LYF-003' => array('ko' => '크기: 지름 8.5cm × 높이 6cm', 'ja' => 'サイズ: 直径8.5cm × 高さ6cm', 'en' => 'Size: 8.5 cm diameter × 6 cm high'),
'LYF-004' => array('ko' => '크기: 개당 지름 6cm × 높이 3.5cm (2개입)', 'ja' => 'サイズ: 1個あたり直径6cm × 高さ3.5cm（2個入り）', 'en' => 'Size: 6 cm diameter × 3.5 cm high each (set of 2)'),
'LYF-005' => array('ko' => '크기: 박스 22 × 16 × 8cm', 'ja' => 'サイズ: ボックス 22 × 16 × 8cm', 'en' => 'Size: Box 22 × 16 × 8 cm'),
);
if (!isset($sizes[$base])) return;
$label = isset($sizes[$base][$lang]) ? $sizes[$base][$lang] : $sizes[$base]['ko'];
ob_start(function ($html) use ($label) {
$html = str_replace(array('크기: — (상품 설명 표 참조)', 'サイズ: — (商品説明を参照)', 'Size: — (see product description)'), $label, $html);
return str_replace(' cm cm', ' cm', $html);
});
});
