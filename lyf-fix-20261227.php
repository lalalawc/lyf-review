<?php
/**
 * Plugin Name: LYF Fix (language bar + announcement + hero + brand styling)
 * Description: KR/JP/EN language switcher, announcement bar (synced with lyf_free_shipping_thresholds), front-page hero, and accessible brand CSS.
 * Version: 0.2.0-20261227
 * Author: Zhengzhou Mianyu Trading Co., Ltd.
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Text Domain: lyf-fix
 *
 * Installation: deploy as mu-plugin at wp-content/mu-plugins/lyf-fix.php (loaded automatically; no activation needed).
 * Optional overrides in wp-config.php or theme functions.php:
 * - define('LYF_HERO_ATTACHMENT_ID', 123);
 * - add_filter('lyf_fix_hero_hook', fn() => 'your_theme_after_header_hook');
 * - add_filter('lyf_fix_hero_heading_tag', fn() => 'h2');
 * - add_filter('lyf_fix_topbar_text', fn($text, $lang, $thresholds) => $text, 10, 3);
 * - add_filter('lyf_fix_hero_image_url', fn($url, $lang) => $url, 10, 2);
 */
if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('lyf_fix_current_lang')) {
    /**
     * Resolve current language slug strictly to ko|ja|en (guards against false from Polylang).
     */
    function lyf_fix_current_lang() {
        $lang = function_exists('pll_current_language') ? pll_current_language('slug') : '';
        if (!is_string($lang) || !in_array($lang, array('ko', 'ja', 'en'), true)) {
            return 'ko';
        }
        return $lang;
    }
}

if (!function_exists('lyf_fix_get_thresholds')) {
    /**
     * Reuse single source of truth from lyf-store-custom when available.
     */
    function lyf_fix_get_thresholds() {
        $defaults = array(
            'KRW' => 30000,
            'JPY' => 6000,
            'USD' => 50,
        );
        if (function_exists('lyf_free_shipping_thresholds')) {
            $custom = lyf_free_shipping_thresholds();
            if (is_array($custom)) {
                return array_merge($defaults, $custom);
            }
        }
        return $defaults;
    }
}

if (!function_exists('lyf_fix_format_amount')) {
    function lyf_fix_format_amount($amount) {
        $num = (float) $amount;
        $decimals = (floor($num) == $num) ? 0 : 2;
        return function_exists('number_format_i18n')
            ? number_format_i18n($num, $decimals)
            : number_format($num, $decimals);
    }
}

if (!function_exists('lyf_fix_shop_url')) {
    /**
     * Resolve localized WooCommerce shop URL without hardcoding /ja/shop/ or /en/shop/.
     */
    function lyf_fix_shop_url($lang) {
        if (function_exists('wc_get_page_id')) {
            $shop_id = (int) wc_get_page_id('shop');
            if ($shop_id > 0) {
                if (function_exists('pll_get_post')) {
                    $translated_id = (int) pll_get_post($shop_id, $lang);
                    if ($translated_id > 0) {
                        $url = get_permalink($translated_id);
                        if ($url) {
                            return $url;
                        }
                    }
                }
                if ($lang === lyf_fix_current_lang() && function_exists('wc_get_page_permalink')) {
                    $url = wc_get_page_permalink('shop');
                    if ($url) {
                        return $url;
                    }
                }
            }
        }
        $fallback_paths = array(
            'ko' => '/shop/',
            'ja' => '/ja/shop/',
            'en' => '/en/shop/',
        );
        return home_url($fallback_paths[$lang] ?? '/shop/');
    }
}

if (!function_exists('lyf_fix_hero_image_url')) {
    /**
     * Fetch cached hero attachment URL; supports LYF_HERO_ATTACHMENT_ID and transient caching.
     */
    function lyf_fix_hero_image_url($lang) {
        $url = '';
        if (defined('LYF_HERO_ATTACHMENT_ID') && (int) LYF_HERO_ATTACHMENT_ID > 0) {
            $resolved = wp_get_attachment_image_url((int) LYF_HERO_ATTACHMENT_ID, 'large');
            $url = $resolved ? $resolved : '';
        } else {
            $cache_key = 'lyf_fix_hero_img_id';
            $att_id = get_transient($cache_key);
            if ($att_id === false) {
                $att_id = 0;
                $wp_version = isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '0';
                $args = array(
                    'post_type'      => 'attachment',
                    'post_status'    => 'inherit',
                    'posts_per_page' => 1,
                    'fields'         => 'ids',
                    'no_found_rows'  => true,
                );
                if (version_compare($wp_version, '6.2', '>=')) {
                    $args['title'] = 'LYF-005-1';
                } else {
                    $args['name'] = 'lyf-005-1';
                }
                $found = get_posts($args);
                if (!empty($found)) {
                    $att_id = (int) $found[0];
                }
                // Cache 0 as sentinel to prevent repeated unindexed DB queries when missing.
                set_transient($cache_key, $att_id, 12 * HOUR_IN_SECONDS);
            }
            if ((int) $att_id > 0) {
                $resolved = wp_get_attachment_image_url((int) $att_id, 'large');
                $url = $resolved ? $resolved : '';
            }
        }
        return (string) apply_filters('lyf_fix_hero_image_url', $url, $lang);
    }
}

add_action('add_attachment', function () {
    delete_transient('lyf_fix_hero_img_id');
});
add_action('edit_attachment', function () {
    delete_transient('lyf_fix_hero_img_id');
});
add_action('delete_attachment', function () {
    delete_transient('lyf_fix_hero_img_id');
});

if (!function_exists('lyf_fix_get_lang_links')) {
    function lyf_fix_get_lang_links() {
        $links = array(
            'ko' => array('url' => home_url('/'),    'label' => '한국어', 'hreflang' => 'ko'),
            'ja' => array('url' => home_url('/ja/'), 'label' => '日本語', 'hreflang' => 'ja'),
            'en' => array('url' => home_url('/en/'), 'label' => 'English', 'hreflang' => 'en'),
        );
        if (function_exists('pll_the_languages')) {
            $raw = pll_the_languages(array('raw' => 1, 'hide_if_no_translation' => 0));
            if (is_array($raw)) {
                foreach ($raw as $code => $item) {
                    if (isset($links[$code]) && is_array($item) && !empty($item['url'])) {
                        $links[$code]['url'] = $item['url'];
                    }
                }
            }
        }
        return $links;
    }
}

if (!function_exists('lyf_fix_render_topbar')) {
    function lyf_fix_render_topbar() {
        static $rendered = false;
        if ($rendered) {
            return;
        }
        $rendered = true;

        $lang = lyf_fix_current_lang();
        $links = lyf_fix_get_lang_links();
        $thresholds = lyf_fix_get_thresholds();

        $bar = array(
            'ko' => sprintf('%s원 이상 무료배송 · 만 14세 이상 성인용', lyf_fix_format_amount($thresholds['KRW'])),
            'ja' => sprintf('%s円以上で送料無料 · 14歳以上対象', lyf_fix_format_amount($thresholds['JPY'])),
            'en' => sprintf('Free shipping over $%s · Ages 14+', lyf_fix_format_amount($thresholds['USD'])),
        );
        $nav_labels = array(
            'ko' => '언어 선택',
            'ja' => '言語を選択',
            'en' => 'Language',
        );

        $announcement = (string) apply_filters(
            'lyf_fix_topbar_text',
            $bar[$lang] ?? $bar['ko'],
            $lang,
            $thresholds
        );

        echo '<div class="lyf-topbar">';
        echo '<span class="lyf-topbar-msg">' . esc_html($announcement) . '</span>';
        echo '<nav class="lyf-langbar" aria-label="' . esc_attr($nav_labels[$lang] ?? 'Language') . '">';
        foreach ($links as $code => $item) {
            $is_active = ($code === $lang);
            $cls = $is_active ? ' class="lyf-lang-active"' : '';
            $aria = $is_active ? ' aria-current="page"' : '';
            echo '<a' . $cls . $aria
                . ' href="' . esc_url($item['url']) . '"'
                . ' hreflang="' . esc_attr($item['hreflang']) . '">'
                . esc_html($item['label'])
                . '</a>';
        }
        echo '</nav></div>';
    }
}

add_action('wp_body_open', 'lyf_fix_render_topbar', 5);

if (!function_exists('lyf_fix_get_hero_html')) {
    function lyf_fix_get_hero_html($force = false) {
        static $rendered = false;
        if (!$force && $rendered) {
            return '';
        }
        $rendered = true;

        $lang = lyf_fix_current_lang();
        $hero = array(
            'ko' => array(
                'title' => '이야기 속 작은 노란꽃',
                'desc'  => '실리콘 스퀴시 · 무향 · 만 14세 이상',
                'cta'   => '제품 보기',
                'alt'   => '이야기 속 작은 노란꽃 대표 스퀴시 제품',
            ),
            'ja' => array(
                'title' => '物語の中の小さな黄色い花',
                'desc'  => 'シリコンスクイーズ · 無香料 · 14歳以上対象',
                'cta'   => '商品を見る',
                'alt'   => '物語の中の小さな黄色い花 代表スクイーズ商品',
            ),
            'en' => array(
                'title' => 'Little Yellow Flower',
                'desc'  => 'Silicone squishies · Unscented · Ages 14+',
                'cta'   => 'Shop now',
                'alt'   => 'Little Yellow Flower featured silicone squishy',
            ),
        );
        $h = $hero[$lang] ?? $hero['ko'];
        $shop_url = lyf_fix_shop_url($lang);
        $img_url = lyf_fix_hero_image_url($lang);

        $tag = (string) apply_filters('lyf_fix_hero_heading_tag', 'h1', $lang);
        if (!in_array($tag, array('h1', 'h2'), true)) {
            $tag = 'h1';
        }

        $html = '<section class="lyf-hero">';
        $html .= '<div class="lyf-hero-text">';
        $html .= '<' . $tag . '>' . esc_html($h['title']) . '</' . $tag . '>';
        $html .= '<p>' . esc_html($h['desc']) . '</p>';
        $html .= '<a class="lyf-cta" href="' . esc_url($shop_url) . '">' . esc_html($h['cta']) . '</a>';
        $html .= '</div>';
        if ($img_url !== '') {
            $html .= '<img class="lyf-hero-img" src="' . esc_url($img_url) . '" alt="' . esc_attr($h['alt']) . '" loading="eager" decoding="async">';
        }
        $html .= '</section>';
        return $html;
    }
}

if (!function_exists('lyf_fix_render_front_hero')) {
    function lyf_fix_render_front_hero() {
        if (!is_front_page()) {
            return;
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside lyf_fix_get_hero_html().
        echo lyf_fix_get_hero_html(false);
    }
}

add_action('init', function () {
    // Render hero AFTER the header (Astra default: astra_content_before).
    // Override via add_filter('lyf_fix_hero_hook', ...) for other themes, or use [lyf_hero] shortcode.
    $hero_hook = (string) apply_filters('lyf_fix_hero_hook', 'astra_content_before');
    if ($hero_hook !== '') {
        add_action($hero_hook, 'lyf_fix_render_front_hero', 5);
    }
});

add_shortcode('lyf_hero', function () {
    return lyf_fix_get_hero_html(false);
});

add_action('wp_enqueue_scripts', function () {
    $css = <<<'CSS'
:root {
  --lyf-bg: #FFF8EC;
  --lyf-text: #2B2118;
  --lyf-muted: #5C5147;
  --lyf-accent: #F6C453;
  --lyf-accent-hover: #E8A020;
  --lyf-surface: #FFFFFF;
}
body {
  background: var(--lyf-bg);
  color: var(--lyf-text);
}
.lyf-topbar {
  box-sizing: border-box;
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16px;
  background: var(--lyf-text);
  color: var(--lyf-bg);
  padding: 8px 20px;
  font-size: 13px;
  flex-wrap: wrap;
}
.lyf-langbar {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
}
.lyf-langbar a {
  color: var(--lyf-bg);
  text-decoration: none;
  padding: 4px 12px;
  border: 1px solid rgba(255, 248, 236, 0.45);
  border-radius: 999px;
  transition: background-color 0.15s ease, color 0.15s ease, border-color 0.15s ease;
}
.lyf-langbar a:hover,
.lyf-langbar a.lyf-lang-active {
  background: var(--lyf-accent);
  color: var(--lyf-text);
  border-color: var(--lyf-accent);
}
.lyf-langbar a.lyf-lang-active {
  font-weight: 700;
}
.lyf-langbar a:focus-visible,
.lyf-cta:focus-visible {
  outline: 2px solid var(--lyf-accent);
  outline-offset: 2px;
}
.lyf-hero {
  box-sizing: border-box;
  display: flex;
  align-items: center;
  gap: 32px;
  max-width: 1140px;
  margin: 28px auto;
  padding: 36px;
  background: var(--lyf-surface);
  border-radius: 22px;
  box-shadow: 0 10px 34px rgba(43, 33, 24, 0.10);
  flex-wrap: wrap;
}
.lyf-hero-text {
  flex: 1 1 320px;
}
.lyf-hero h1,
.lyf-hero h2 {
  font-size: 38px;
  line-height: 1.25;
  margin: 0 0 12px;
  color: var(--lyf-text);
}
.lyf-hero p {
  font-size: 16px;
  color: var(--lyf-muted);
  margin: 0 0 22px;
}
.lyf-cta {
  display: inline-block;
  background: var(--lyf-accent);
  color: var(--lyf-text);
  font-weight: 700;
  padding: 13px 30px;
  border-radius: 999px;
  text-decoration: none;
  transition: background-color 0.15s ease, color 0.15s ease, box-shadow 0.15s ease;
}
.lyf-cta:hover {
  background: var(--lyf-accent-hover);
  color: var(--lyf-text);
  box-shadow: 0 4px 12px rgba(43, 33, 24, 0.18);
}
.site-header,
.ast-primary-header-bar {
  background: var(--lyf-surface);
  box-shadow: 0 2px 14px rgba(43, 33, 24, 0.07);
}
.lyf-hero-img {
  flex: 1 1 300px;
  max-width: 460px;
  width: 100%;
  height: auto;
  border-radius: 22px;
  object-fit: cover;
}
.woocommerce ul.products li.product {
  box-sizing: border-box;
  background: var(--lyf-surface);
  border-radius: 22px;
  padding: 16px;
  box-shadow: 0 6px 22px rgba(43, 33, 24, 0.08);
}
.woocommerce ul.products li.product img {
  border-radius: 16px;
}
.woocommerce ul.products li.product .price {
  color: #9A6000;
  font-weight: 800;
  font-size: 17px;
}
.woocommerce a.button:not(.disabled):not([aria-disabled="true"]),
.woocommerce button.button:not(:disabled):not([aria-disabled="true"]),
.woocommerce #respond input#submit:not(:disabled):not([aria-disabled="true"]) {
  background: var(--lyf-accent);
  color: var(--lyf-text);
  border-radius: 999px;
  font-weight: 700;
}
.woocommerce a.button:not(.disabled):not([aria-disabled="true"]):hover,
.woocommerce button.button:not(:disabled):not([aria-disabled="true"]):hover,
.woocommerce #respond input#submit:not(:disabled):not([aria-disabled="true"]):hover {
  background: var(--lyf-accent-hover);
  color: var(--lyf-text);
}
.woocommerce div.product .woocommerce-product-gallery img {
  border-radius: 22px;
}
@media (max-width: 640px) {
  .lyf-hero {
    padding: 24px;
    margin: 16px;
  }
  .lyf-hero h1,
  .lyf-hero h2 {
    font-size: 28px;
  }
  .lyf-topbar {
    justify-content: center;
    text-align: center;
  }
}
CSS;

    wp_register_style('lyf-fix-style', false, array(), '0.2.0-20261227');
    wp_enqueue_style('lyf-fix-style');
    wp_add_inline_style('lyf-fix-style', $css);
}, 20);

add_action('woocommerce_single_product_summary', function () {
    $lang = function_exists('pll_current_language') ? pll_current_language('slug') : '';
    if (!$lang) {
        $locale = get_locale();
        $lang = strpos($locale, 'ja') === 0 ? 'ja' : (strpos($locale, 'en') === 0 ? 'en' : 'ko');
    }
    $warnings = array(
        'ko' => '안전 주의: 만 14세 이상 성인용 스트레스 해소 용품입니다. 식품이 아니므로 입에 넣지 마세요. 전자레인지나 온열 기구로 가열하지 말고, 난방 기구 가까이에 두지 마세요. 영유아의 손이 닿지 않는 곳에 보관하세요. 파손되거나 내용물이 새면 사용을 중단하세요.',
        'ja' => '安全上の注意：14歳以上を対象としたストレス解消用品です。食品ではありませんので、口に入れないでください。電子レンジや加熱器具で温めず、暖房器具の近くに置かないでください。乳幼児の手の届かない場所に保管してください。破損したり内容物が漏れたりした場合は使用を中止してください。',
        'en' => 'Safety: For ages 14 and up. This is a stress-relief item, not food. Do not put it in your mouth. Do not microwave or heat it, and keep it away from heaters. Keep out of reach of infants and young children. Stop using it if it is damaged or leaking.',
    );
    $text = isset($warnings[$lang]) ? $warnings[$lang] : $warnings['ko'];
    echo '<p class="lyf-safety-warning">' . esc_html($text) . '</p>';
}, 35);
