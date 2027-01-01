<?php
/**
 * Plugin Name: LYF N/A cm guide-line fix
 * Description: Removes the bogus "size: N/A cm /" segment from the
 *              size/weight guide line on single product pages (ko/en/ja).
 *              Root cause: products have no WooCommerce dimensions, so
 *              the formatted dimension string is WooCommerce's "N/A"
 *              (ja: 該当なし) plus the cm unit. Real size is already in
 *              the spec table in the description; weight stays.
 *              Backstop only - fix-na-cm.php also clears non-numeric
 *              dimension meta and DB content, run.sh patches lyf-fix.php.
 */
if (!defined('ABSPATH')) { exit; }

add_action('template_redirect', function () {
    if (is_admin() || !function_exists('is_product') || !is_product()) {
        return;
    }
    ob_start(function ($html) {
        if (!is_string($html) || $html === '') {
            return $html;
        }
        // "크기: N/A cm / 무게: 0.18 kg" -> "무게: 0.18 kg" (en/ja alike)
        $html = preg_replace(
            '/(크기|Size|サイズ)\s*:\s*(?:N\/A|該当なし|해당\s*없음|없음)\s*cm\s*\/\s*/u',
            '',
            $html
        );
        // Standalone leftovers without the trailing weight segment
        $html = preg_replace(
            '/(크기|Size|サイズ)\s*:\s*(?:N\/A|該当なし|해당\s*없음|없음)\s*cm(?=\s*<)/u',
            '$1: —',
            $html
        );
        return $html;
    });
}, 0);
