<?php
/**
 * Plugin Name: LYF Fix (language bar + announcement + hero + brand styling)
 * Description: KR/JP/EN language switcher, announcement bar (synced with lyf_free_shipping_thresholds), front-page hero, and accessible brand CSS.
 * Version: 0.3.0-20261231-v2 (size Array, dry-cloth care, banner dispatch, DDP dedup/neutral)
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
            'KRW' => 49900,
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

        /* Banner must carry BOTH segments (2026-12-31 v2): dispatch
           1-2 business days + transit 5-10 business days, not transit only. */
        $bar = array(
            'ko' => sprintf('주문 후 1–2영업일 이내 출고 · 배송 5–10영업일 · %s원 이상 무료배송 · 만 14세 이상 성인용 · 150달러 이하 주문은 일반적으로 관부가세 면제 · PCCC 필수 안내', lyf_fix_format_amount($thresholds['KRW'])),
            'ja' => sprintf('ご注文後1–2営業日以内に発送 · 配送5–10営業日 · %s円以上で送料無料 · 14歳以上対象 · 150米ドル以下のご注文は通常、関税・付加価値税が免除されます', lyf_fix_format_amount($thresholds['JPY'])),
            'en' => sprintf('Ships in 1–2 business days · Delivery 5–10 business days · Free shipping on orders $%s+ · Ages 14+ · Orders up to US$150 are generally exempt from customs duty and VAT', lyf_fix_format_amount($thresholds['USD'])),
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
                'desc'  => '실리콘 말랑이 · 쫀득한 촉감 · 슬로우 리턴 · 무향 · 만 14세 이상',
                'cta'   => '제품 보기',
                'alt'   => '이야기 속 작은 노란꽃 대표 스퀴시 제품',
            ),
            'ja' => array(
                'title' => '物語の中の小さな黄色い花',
                'desc'  => 'シリコン もちもち · 無香料 · 14歳以上対象',
                'cta'   => '商品を見る',
                'alt'   => '物語の中の小さな黄色い花 代表スクイーズ商品',
            ),
            'en' => array(
                'title' => 'Little Yellow Flower',
                'desc'  => 'Silicone squishy · slow rebound · Unscented · Ages 14+',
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
    $html .= lyf_benchmark_hero_trust_html($lang);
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
.woocommerce ul.products { align-items: start; }
.woocommerce ul.products li.product { align-self: start; }
.woocommerce ul.products li.product img,
.woocommerce ul.products li.product a img {
  display: block;
  width: 100%;
  height: auto;
  aspect-ratio: 1 / 1;
  object-fit: cover;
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
/* lyf-visual-20261227 */
.lyf-hero{padding:clamp(72px,10vw,132px) 24px;border-radius:0 0 36px 36px;box-shadow:0 24px 60px rgba(91,62,0,.18)}
.lyf-hero::before{background:linear-gradient(100deg,rgba(255,244,196,.96) 0%,rgba(255,248,236,.88) 52%,rgba(255,214,64,.42) 100%)}
.lyf-hero__content{max-width:760px}
.lyf-hero__title{font-size:clamp(2.7rem,6.5vw,5rem);line-height:1.02;letter-spacing:-.045em;font-weight:900;text-shadow:0 2px 0 rgba(255,255,255,.65)}
.lyf-hero__desc{font-size:clamp(1.05rem,2vw,1.3rem);font-weight:700;color:#4a3a12}
.lyf-hero__cta{padding:16px 34px;font-size:1.08rem;box-shadow:0 14px 30px rgba(184,121,0,.35);transition:transform .2s ease,box-shadow .2s ease,background .2s ease}
.lyf-hero__cta:hover{transform:translateY(-3px);box-shadow:0 20px 38px rgba(184,121,0,.42)}
.lyf-hero__badges li{background:rgba(255,255,255,.92);border:1px solid rgba(184,121,0,.22);box-shadow:0 6px 18px rgba(91,62,0,.10);padding:9px 15px;font-weight:800}
.woocommerce ul.products li.product{background:#fff;border:1px solid rgba(91,62,0,.10);border-radius:22px;padding:14px 14px 18px;box-shadow:0 10px 28px rgba(91,62,0,.10);box-sizing:border-box;margin-bottom:30px;transition:transform .2s ease,box-shadow .2s ease}
.woocommerce ul.products li.product:hover{transform:translateY(-5px);box-shadow:0 20px 42px rgba(91,62,0,.17)}
.woocommerce ul.products li.product img{border-radius:16px;margin-bottom:14px}
.woocommerce ul.products li.product .woocommerce-loop-product__title{font-size:1.06rem;line-height:1.35;font-weight:850;padding:2px 2px 6px}
.woocommerce ul.products li.product .price{font-size:1.28rem;font-weight:900;color:#9a6200;padding:0 2px 10px}
.woocommerce ul.products li.product .price ins{text-decoration:none}
.woocommerce ul.products li.product .button{display:block;text-align:center;background:var(--lyf-accent);color:#2b2118;border-radius:999px;padding:13px 16px;font-weight:900;box-shadow:0 8px 20px rgba(184,121,0,.25);transition:transform .2s ease,background .2s ease}
.woocommerce ul.products li.product .button:hover{background:var(--lyf-accent-hover);transform:translateY(-2px)}
.lyf-trust{max-width:1200px;margin:34px auto 10px;padding:0 20px;box-sizing:border-box}
.lyf-trust__grid{display:grid;grid-template-columns:repeat(4,1fr);gap:14px;background:#fff;border:1px solid rgba(91,62,0,.12);border-radius:22px;padding:20px;box-shadow:0 12px 32px rgba(91,62,0,.10)}
.lyf-trust__item{text-align:center;font-weight:850;line-height:1.45;color:#4a3a12;padding:8px 6px}
.lyf-trust__item+.lyf-trust__item{border-left:1px solid rgba(91,62,0,.14)}
@media (max-width:768px){
.lyf-hero{padding:58px 20px 64px;border-radius:0 0 28px 28px}
.lyf-hero__title{font-size:2.45rem}
.lyf-hero__cta{display:block;text-align:center;max-width:340px}
.woocommerce ul.products li.product{padding:10px 10px 14px;border-radius:18px;margin-bottom:20px}
.woocommerce ul.products li.product .woocommerce-loop-product__title{font-size:.98rem}
.woocommerce ul.products li.product .price{font-size:1.12rem}
.woocommerce ul.products li.product .button{padding:11px 10px;font-size:.95rem}
.lyf-trust{padding:0 14px;margin-top:24px}
.lyf-trust__grid{grid-template-columns:repeat(2,1fr);padding:14px;gap:10px}
.lyf-trust__item+.lyf-trust__item{border-left:0}
.lyf-trust__item{background:#fff8ec;border-radius:14px;font-size:.92rem}
}
.lyf-policy-links{display:flex;flex-wrap:wrap;justify-content:center;gap:10px 26px;padding:16px 10px 4px;font-weight:750}
.lyf-policy-links a{color:#6b4e00;text-decoration:underline;text-underline-offset:3px}
.lyf-policy-links a:hover{color:#9a6200}
CSS;

    wp_register_style('lyf-fix-style', false, array(), '0.3.0-20261227-visual');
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

/* lyf-visual-20261227 footer trust */
if (!function_exists('lyf_fix_render_trust')) {
    function lyf_fix_render_trust() {
        static $done = false;
        if ($done || is_admin()) return;
        $done = true;
        $lang = function_exists('lyf_fix_current_lang') ? lyf_fix_current_lang() : 'ko';
        $items = array(
            'ko' => array('만 14세 이상', '식품이 아닙니다', '출고 1–2영업일 · 배송 5–10영업일', '₩49,900 이상 무료배송'),
            'ja' => array('14歳以上対象', '食品ではありません', '発送1–2営業日 · 配送5–10営業日', '¥6,000以上送料無料'),
            'en' => array('Ages 14+', 'Not food', 'Ships in 1–2 business days · Delivery 5–10 business days', 'Free shipping on orders $50+'),
        );
        $list = isset($items[$lang]) ? $items[$lang] : $items['ko'];
        echo '<section class="lyf-trust" aria-label="trust"><div class="lyf-trust__grid">';
        foreach ($list as $item) echo '<div class="lyf-trust__item">' . esc_html($item) . '</div>';
        echo '</div>';
        // 2027-01-02 tan: WP footer identical to Shopify footer menu
        // (titles/order/items). KO below is byte-for-byte the Shopify
        // footer menu; JA/EN mirror the same 8 items in translation.
        // Third element = slug fallback when no fixed page ID is known
        // (intellectual-property page is created by the sync script).
        // 2027-01-02: brand item must resolve slug about-us (+ Polylang
        // translations), never the old brand-story page ids 111/112/113
        // with discontinued-product copy. Unresolved = omit the link.
        $policies = array(
            'ko' => array('브랜드 소개','배송 · 교환 · 반품 안내','안전 및 관리 안내','자주 묻는 질문','이용약관','개인정보 처리방침','사업자 정보','지식재산권'),
            'ja' => array('ブランド紹介','配送・交換・返品のご案内','安全・管理のご案内','よくある質問','利用規約','プライバシーポリシー','特定商取引法に基づく表記','知的財産権'),
            'en' => array('About the Brand','Shipping, Exchanges & Returns','Safety & Care','FAQ','Terms','Privacy Policy','Business Information','Intellectual Property'),
        );
        $policy_ko_slugs = array('about-us','shipping-return','safety-notice','faq',null,'privacy-policy',null,null);
        $policy_fixed_ids = array(
            'ko' => array(4 => 17, 6 => 18),
            'ja' => array(4 => 54, 6 => 49),
            'en' => array(4 => 52, 6 => 119),
        );
        $policy_ip_slugs = array('ko' => 'intellectual-property-rights',
            'ja' => 'intellectual-property-rights-ja', 'en' => 'intellectual-property-rights-en');
        $old_brand_slugs = array('brand-story','brand-story-ja','brand-story-en');
        $titles = isset($policies[$lang]) ? $policies[$lang] : $policies['ko'];
        echo '<nav class="lyf-policy-links" aria-label="policies">';
        foreach ($titles as $idx => $title) {
            $pid = 0;
            if ($idx === 7) {
                $page = get_page_by_path($policy_ip_slugs[$lang]);
                if ($page) $pid = (int) $page->ID;
            } elseif ($policy_ko_slugs[$idx] !== null) {
                $ko_page = get_page_by_path($policy_ko_slugs[$idx]);
                if ($ko_page) {
                    if ($lang === 'ko') {
                        $pid = (int) $ko_page->ID;
                    } elseif (function_exists('pll_get_post_translations')) {
                        $tr = (array) pll_get_post_translations($ko_page->ID);
                        if (!empty($tr[$lang])) $pid = (int) $tr[$lang];
                    }
                }
            } else {
                $pid = (int) $policy_fixed_ids[$lang][$idx];
            }
            if (!$pid) continue; // fail-closed: omit, never old brand-story
            if (in_array(get_post_field('post_name', $pid), $old_brand_slugs, true)) continue;
            if ('publish' === get_post_status($pid)) echo '<a href="' . esc_url(get_permalink($pid)) . '">' . esc_html($title) . '</a>';
        }
        echo '</nav></section>';
    }
}
add_action('astra_footer_before', 'lyf_fix_render_trust', 5);
add_action('wp_footer', 'lyf_fix_render_trust', 5);

/* lyf-fixed-price: ONE price source of truth (GPT P1-4, 2027-01-02).
   Current catalog = 14 SKUs x ko/ja/en. Prices in menu_order:
   KRW 31900,33900x2,34900x4,36900x4,39900x3;
   JPY 3480,3580x2,3780x4,3880x4,4180x3;
   USD 21.99,22.99x2,23.99x4,24.99x4,26.99x3.
   IDs below are the live VM IDs verified 2027-01-01 (homepage explicit
   ID lists: ko 224,226,228,230,232,234,236,238,240,242,248,244,246,250
   in menu_order -- position 11 is 248, created after 244/246;
   ja 253..279 odd, en 254..280 even). If products are ever rebuilt the
   IDs change: the option below is then authoritative and this table
   must be re-verified on the VM before relying on it as fallback.
   EXCLUDED on purpose: the old 5-product line, stock groups
   (10,31,32)(11,33,34)(12,35,36)(13,37,38)(14,39,40) = 15 IDs incl.
   the discontinued gift set 14/39/40; all 15 are draft since
   2027-01-01 and must never get a fixed price again (their old table
   29900/31900/32900/34900/59900 etc. is gone, not merged back).
   (Post ID 15 is the shipping page, not a product.)
   Option 'lyf_fixed_price_ids' (written by the trilingual sync script,
   id=>price per lang) semantics, fail-closed:
   - present and complete (>=14 valid entries per lang, no old-line ID,
     no ID in two languages): used ALONE; defaults are not merged in,
     so a removed SKU cannot resurrect from the built-in table.
   - missing: built-in current table above is used (never old prices)
     and a warning is logged + shown in wp-admin.
   - present but incomplete/invalid: BROKEN. A warning is logged +
     shown in wp-admin and frontend prices are blanked (products
     unpurchasable, add-to-cart/checkout blocked) instead of silently
     selling at a partial/stale price. Fix the option to recover. */
if (!function_exists('lyf_fixed_price_old_line_ids')) {
    function lyf_fixed_price_old_line_ids() {
        return array(10, 11, 12, 13, 14, 31, 32, 33, 34, 35, 36, 37, 38, 39, 40);
    }
    function lyf_fixed_price_expected_per_lang() { return 14; }
    function lyf_fixed_price_defaults() {
        return array(
            'ko' => array('currency'=>'KRW','decimals'=>0,'symbol'=>'₩','prices'=>array(
                224=>'31900',226=>'33900',228=>'33900',230=>'34900',232=>'34900',
                234=>'34900',236=>'34900',238=>'36900',240=>'36900',242=>'36900',
                248=>'36900',244=>'39900',246=>'39900',250=>'39900')),
            'ja' => array('currency'=>'JPY','decimals'=>0,'symbol'=>'¥','prices'=>array(
                253=>'3480',255=>'3580',257=>'3580',259=>'3780',261=>'3780',
                263=>'3780',265=>'3780',267=>'3880',269=>'3880',271=>'3880',
                273=>'3880',275=>'4180',277=>'4180',279=>'4180')),
            'en' => array('currency'=>'USD','decimals'=>2,'symbol'=>'$','prices'=>array(
                254=>'21.99',256=>'22.99',258=>'22.99',260=>'23.99',262=>'23.99',
                264=>'23.99',266=>'23.99',268=>'24.99',270=>'24.99',272=>'24.99',
                274=>'24.99',276=>'26.99',278=>'26.99',280=>'26.99')),
        );
    }
    /* Pure validator for the option shape. Returns
       array('status'=>'missing|invalid|ok','problems'=>[...],
             'prices'=>array(lang=>array(id=>price))|null). */
    function lyf_fixed_price_validate_option($extra) {
        if ($extra === null || $extra === false) {
            return array('status' => 'missing',
                'problems' => array('lyf_fixed_price_ids option missing; using built-in current 14-SKU table'),
                'prices' => null);
        }
        $problems = array();
        if (!is_array($extra) || !$extra) {
            return array('status' => 'invalid',
                'problems' => array('lyf_fixed_price_ids option is not a non-empty array'),
                'prices' => null);
        }
        $old = array_flip(lyf_fixed_price_old_line_ids());
        $seen = array();
        $clean = array();
        foreach (array('ko', 'ja', 'en') as $lang) {
            if (!isset($extra[$lang]) || !is_array($extra[$lang])) {
                $problems[] = "lyf_fixed_price_ids missing language $lang";
                continue;
            }
            $clean[$lang] = array();
            foreach ($extra[$lang] as $id => $price) {
                $id = (int) $id;
                if ($id <= 0 || !is_numeric($price) || (float) $price <= 0) {
                    $problems[] = "lyf_fixed_price_ids $lang entry id=$id has invalid price";
                    continue;
                }
                if (isset($old[$id])) {
                    $problems[] = "lyf_fixed_price_ids $lang contains discontinued old-line id $id";
                    continue;
                }
                if (isset($seen[$id])) {
                    $problems[] = "lyf_fixed_price_ids id $id appears in both {$seen[$id]} and $lang";
                    continue;
                }
                $seen[$id] = $lang;
                $clean[$lang][$id] = (string) $price;
            }
            if (count($clean[$lang]) < lyf_fixed_price_expected_per_lang()) {
                $problems[] = "lyf_fixed_price_ids $lang has " . count($clean[$lang])
                    . ' valid entries, expected at least '
                    . lyf_fixed_price_expected_per_lang();
            }
        }
        foreach (array_keys($extra) as $lang) {
            if (!in_array($lang, array('ko', 'ja', 'en'), true)) {
                $problems[] = "lyf_fixed_price_ids has unknown language $lang";
            }
        }
        if ($problems) {
            return array('status' => 'invalid', 'problems' => $problems, 'prices' => null);
        }
        return array('status' => 'ok', 'problems' => array(), 'prices' => $clean);
    }
    function lyf_fixed_price_option_state() {
        $extra = function_exists('get_option') ? get_option('lyf_fixed_price_ids', null) : null;
        return lyf_fixed_price_validate_option($extra);
    }
    /* Problems worth warning about (missing or invalid); empty when ok.
       Logged once per distinct problem set per request. */
    function lyf_fixed_price_config_problems() {
        $state = lyf_fixed_price_option_state();
        if ($state['problems']) {
            static $logged = array();
            $key = md5(implode("\n", $state['problems']));
            if (!isset($logged[$key])) {
                $logged[$key] = true;
                error_log('[lyf-fixed-price] ' . implode('; ', $state['problems']));
            }
        }
        return $state['problems'];
    }
    /* True only when an option exists but is incomplete/invalid:
       the fail-closed state (missing option uses current defaults). */
    function lyf_fixed_price_config_is_broken() {
        return lyf_fixed_price_option_state()['status'] === 'invalid';
    }
    function lyf_fixed_price_config() {
        $cfg = lyf_fixed_price_defaults();
        $state = lyf_fixed_price_option_state();
        if ($state['status'] === 'ok') {
            foreach ($state['prices'] as $lang => $prices) {
                $cfg[$lang]['prices'] = $prices;
            }
        } else {
            // Missing: defaults stand. Invalid: defaults are kept only
            // for currency/lang resolution; price filters blank every
            // frontend price while broken (see below), so no stale or
            // partial price can actually be sold.
            lyf_fixed_price_config_problems();
        }
        $cfg = apply_filters('lyf_fixed_price_config', $cfg);
        // A filter must not resurrect the discontinued old line either.
        if (is_array($cfg)) {
            foreach (array('ko', 'ja', 'en') as $lang) {
                if (isset($cfg[$lang]['prices']) && is_array($cfg[$lang]['prices'])) {
                    foreach (lyf_fixed_price_old_line_ids() as $old_id) {
                        unset($cfg[$lang]['prices'][$old_id]);
                    }
                }
            }
        }
        return $cfg;
    }
    function lyf_fixed_price_for_product($product_id) {
        foreach (lyf_fixed_price_config() as $lang=>$cfg) {
            if (isset($cfg['prices'][(int)$product_id])) return array($lang,$cfg,$cfg['prices'][(int)$product_id]);
        }
        return null;
    }
    function lyf_fixed_price_current_lang() {
        if (did_action('wp_loaded') && function_exists('WC') && WC() && WC()->cart && !WC()->cart->is_empty()) {
            foreach (WC()->cart->get_cart() as $item) {
                $eff = !empty($item['variation_id']) ? $item['variation_id'] : $item['product_id'];
                $found = lyf_fixed_price_for_product($eff);
                if (!$found && $eff !== $item['product_id']) $found = lyf_fixed_price_for_product($item['product_id']);
                if ($found) return $found[0];
            }
        }
        if (function_exists('is_product') && is_product()) {
            $found = lyf_fixed_price_for_product(get_queried_object_id());
            if ($found) return $found[0];
        }
        return function_exists('lyf_fix_current_lang') ? lyf_fix_current_lang() : 'ko';
    }
    function lyf_fixed_price_current_config() {
        $all = lyf_fixed_price_config(); $lang = lyf_fixed_price_current_lang();
        return isset($all[$lang]) ? $all[$lang] : $all['ko'];
    }
}
add_action('admin_notices', function () {
    $problems = lyf_fixed_price_config_problems();
    if (!$problems || !function_exists('esc_html')) return;
    $broken = lyf_fixed_price_config_is_broken();
    echo '<div class="notice notice-' . ($broken ? 'error' : 'warning') . '"><p><strong>'
        . esc_html($broken
            ? 'LYF fixed-price config is incomplete/invalid: frontend prices are blocked (fail-closed) until lyf_fixed_price_ids is fixed.'
            : 'LYF fixed-price option missing: built-in current 14-SKU table in use; re-run the trilingual sync to write lyf_fixed_price_ids.')
        . '</strong><br>' . esc_html(implode('; ', $problems)) . '</p></div>';
});
/* lyf-p1-20261227 + GPT 629e78f #9: fixed-price overrides (currency,
   decimals, price/regular/sale/HTML) are frontend-only. Admin screens,
   CLI, cron and non-Store REST APIs (wc/v3, wp/v2, ...) must see the
   stored prices; the Store API is the frontend checkout/cart, so
   /wc/store/* MUST keep fixed prices or checkout totals would revert
   to stored (wrong-currency) amounts. $ctx overrides exist for tests. */
function lyf_fixed_price_is_frontend($ctx = null) {
    $get = function($key, $default) use ($ctx) {
        return (is_array($ctx) && array_key_exists($key, $ctx)) ? $ctx[$key] : $default;
    };
    if ($get('cron', function_exists('wp_doing_cron') && wp_doing_cron())) return false;
    if ($get('cli', defined('WP_CLI') && WP_CLI)) return false;
    // REST: only trust the route when WP is actually serving REST
    // (a stray ?rest_route= on a frontend page must not disable prices).
    $is_rest = $get('is_rest', defined('REST_REQUEST') && REST_REQUEST);
    if ($is_rest) {
        $route = $get('rest_route', null);
        if ($route === null) {
            $route = '';
            if (isset($GLOBALS['wp']->query_vars['rest_route'])) {
                $route = (string)$GLOBALS['wp']->query_vars['rest_route'];
            } elseif (!empty($_SERVER['REQUEST_URI'])) {
                $path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
                $pos = strpos($path, '/wp-json');
                if ($pos !== false) $route = substr($path, $pos + strlen('/wp-json'));
            }
            if ($route === '' && isset($_REQUEST['rest_route'])) {
                $route = sanitize_text_field(wp_unslash($_REQUEST['rest_route']));
            }
        }
        $route = '/' . trim((string)$route, '/');
        return $route === '/wc/store' || strpos($route, '/wc/store/') === 0;
    }
    if ($get('is_admin', function_exists('is_admin') && is_admin())) {
        if (!$get('ajax', function_exists('wp_doing_ajax') && wp_doing_ajax())) return false;
        $action = $get('action', isset($_REQUEST['action'])
            ? sanitize_text_field(wp_unslash($_REQUEST['action'])) : '');
        $referer = $get('referer', function_exists('wp_get_referer') ? (string)wp_get_referer() : '');
        // AJAX fired from a wp-admin screen is backend, whatever the
        // action name (e.g. woocommerce_add_order_item).
        if ($referer !== '' && strpos($referer, '/wp-admin/') !== false) return false;
        if ($referer !== '') {
            return (bool) preg_match('/^(woocommerce_|wc_|lyf_|ppc)/', $action);
        }
        // No referer: only known frontend AJAX actions keep fixed prices.
        return (bool) preg_match('/^(lyf_|ppc|woocommerce_add_to_cart$)/', $action);
    }
    return true;
}
add_filter('woocommerce_currency', function($currency){ if (!lyf_fixed_price_is_frontend()) return $currency; $cfg=lyf_fixed_price_current_config(); return $cfg['currency']; }, 99);
add_filter('woocommerce_currency_symbol', function($symbol,$currency){
    if (!lyf_fixed_price_is_frontend()) return $symbol;
    foreach (lyf_fixed_price_config() as $cfg) if ($cfg['currency']===$currency) return $cfg['symbol'];
    return $symbol;
}, 99, 2);
add_filter('option_woocommerce_price_num_decimals', function($value){ if (!lyf_fixed_price_is_frontend()) return $value; $cfg=lyf_fixed_price_current_config(); return $cfg['decimals']; }, 99);
add_filter('wc_get_price_decimals', function($value){ if (!lyf_fixed_price_is_frontend()) return $value; $cfg=lyf_fixed_price_current_config(); return $cfg['decimals']; }, 99);
foreach (array('woocommerce_product_get_price','woocommerce_product_get_regular_price','woocommerce_product_variation_get_price','woocommerce_product_variation_get_regular_price') as $hook) {
    add_filter($hook, function($price,$product){
        if (!lyf_fixed_price_is_frontend()) return $price;
        // Fail-closed (P1-4): incomplete/invalid lyf_fixed_price_ids
        // blanks every frontend price (unpurchasable) rather than
        // selling at a partial/stale table. Admin/CLI still see stored.
        if (lyf_fixed_price_config_is_broken()) return '';
        $found = lyf_fixed_price_for_product($product->get_id());
        return $found ? $found[2] : $price;
    }, 99, 2);
}
foreach (array('woocommerce_product_get_sale_price','woocommerce_product_variation_get_sale_price') as $hook) {
    add_filter($hook, function($price,$product){
        if (!lyf_fixed_price_is_frontend()) return $price;
        if (lyf_fixed_price_config_is_broken()) return '';
        return lyf_fixed_price_for_product($product->get_id()) ? '' : $price;
    }, 99, 2);
}
add_filter('woocommerce_get_price_html', function($html,$product){
    if (!lyf_fixed_price_is_frontend()) return $html;
    if (lyf_fixed_price_config_is_broken()) return '';
    $found = lyf_fixed_price_for_product($product->get_id());
    if (!$found) return $html;
    return wc_price($found[2], array('currency'=>$found[1]['currency'],'decimals'=>$found[1]['decimals']));
}, 99, 2);
/* Mixed-currency guard: effective ID (variation first), unknown products
   form their own bucket so known+unknown can never share a cart/order.
   Unknown alone is left to store-base-currency handling; adding it to a
   fixed-price cart (or vice versa) is blocked at add, cart-check,
   classic checkout, Store API checkout and order creation. */
function lyf_fixed_price_bucket_for_id($product_id) {
    $found = lyf_fixed_price_for_product($product_id);
    return $found ? $found[1]['currency'] : '__unknown__';
}
function lyf_fixed_price_effective_id($product_id, $variation_id = 0) {
    $variation_id = (int) $variation_id;
    if ($variation_id > 0 && lyf_fixed_price_for_product($variation_id)) return $variation_id;
    return (int) $product_id;
}
function lyf_fixed_price_broken_message() {
    $lang = function_exists('lyf_fix_current_lang') ? lyf_fix_current_lang() : 'ko';
    if ($lang === 'ja') return '価格設定を確認中のため、現在ご注文いただけません。しばらくしてからお試しください。';
    if ($lang === 'en') return 'Ordering is temporarily unavailable while prices are being verified. Please try again later.';
    return '가격 설정을 확인 중이라 현재 주문할 수 없습니다. 잠시 후 다시 시도해 주세요.';
}
function lyf_mixed_currency_message() {
    $lang = function_exists('lyf_fix_current_lang') ? lyf_fix_current_lang() : 'ko';
    if ($lang === 'ja') return '言語・通貨が混在したカートはご注文いただけません。カートを空にして、1つの言語・通貨の商品のみを追加してください。';
    if ($lang === 'en') return 'Mixed-currency carts cannot be checked out. Please clear your cart and add products in a single language/currency.';
    return '다른 언어/통화가 섞인 장바구니는 결제할 수 없습니다. 장바구니를 비우고 한 가지 언어/통화의 상품만 담아 주세요.';
}
function lyf_mixed_currency_notice_once() {
    $msg = lyf_mixed_currency_message();
    if (!function_exists('wc_has_notice') || !wc_has_notice($msg, 'error')) {
        wc_add_notice($msg, 'error');
    }
}
add_filter('woocommerce_add_to_cart_validation', function($passed,$product_id,$quantity,$variation_id = 0){
    if ($passed && lyf_fixed_price_config_is_broken()) {
        if (function_exists('wc_add_notice')
            && (!function_exists('wc_has_notice') || !wc_has_notice(lyf_fixed_price_broken_message(), 'error'))) {
            wc_add_notice(lyf_fixed_price_broken_message(), 'error');
        }
        return false;
    }
    if (!$passed || !function_exists('WC') || !WC()->cart) return $passed;
    $new_bucket = lyf_fixed_price_bucket_for_id(lyf_fixed_price_effective_id($product_id, $variation_id));
    foreach (WC()->cart->get_cart() as $item) {
        $old_bucket = lyf_fixed_price_bucket_for_id(
            lyf_fixed_price_effective_id($item['product_id'], isset($item['variation_id']) ? $item['variation_id'] : 0));
        if ($old_bucket !== $new_bucket) {
            $lang = function_exists('lyf_fix_current_lang') ? lyf_fix_current_lang() : 'ko';
            $msg = ($lang === 'ja'
                ? '別の言語・通貨の商品を追加する前に、現在のカートのご注文を完了するか、カートを空にしてください。'
                : ($lang === 'en'
                    ? 'Please complete or clear your current cart before adding products in another language/currency.'
                    : '다른 언어/통화의 상품을 담기 전에 현재 장바구니를 먼저 결제하거나 비워 주세요.'));
            if (!function_exists('wc_has_notice') || !wc_has_notice($msg, 'error')) wc_add_notice($msg, 'error');
            return false;
        }
    }
    return $passed;
}, 99, 4);
/* lyf-p1-20261227: block mixed-currency checkout (classic + Store API + order creation). */
function lyf_fixed_price_item_currencies($items, $is_order = false) {
    $currencies = array();
    foreach ((array) $items as $item) {
        if ($is_order) {
            $pid = lyf_fixed_price_effective_id($item->get_product_id(),
                method_exists($item, 'get_variation_id') ? $item->get_variation_id() : 0);
        } else {
            $pid = isset($item['product_id'])
                ? lyf_fixed_price_effective_id($item['product_id'], isset($item['variation_id']) ? $item['variation_id'] : 0)
                : 0;
        }
        if ($pid) $currencies[lyf_fixed_price_bucket_for_id($pid)] = true;
    }
    return array_keys($currencies);
}
function lyf_fixed_price_cart_is_mixed() {
    if (!function_exists('WC') || !WC() || !WC()->cart) return false;
    return count(lyf_fixed_price_item_currencies(WC()->cart->get_cart())) > 1;
}
add_action('woocommerce_check_cart_items', function(){
    if (lyf_fixed_price_cart_is_mixed()) lyf_mixed_currency_notice_once();
    if (lyf_fixed_price_config_is_broken() && function_exists('wc_add_notice')
        && (!function_exists('wc_has_notice') || !wc_has_notice(lyf_fixed_price_broken_message(), 'error'))) {
        wc_add_notice(lyf_fixed_price_broken_message(), 'error');
    }
}, 1);
add_action('woocommerce_checkout_process', function(){
    if (lyf_fixed_price_cart_is_mixed()) lyf_mixed_currency_notice_once();
    if (lyf_fixed_price_config_is_broken() && function_exists('wc_add_notice')
        && (!function_exists('wc_has_notice') || !wc_has_notice(lyf_fixed_price_broken_message(), 'error'))) {
        wc_add_notice(lyf_fixed_price_broken_message(), 'error');
    }
}, 1);
add_action('woocommerce_store_api_checkout_update_order_from_request', function($order, $request){
    if (lyf_fixed_price_config_is_broken()) {
        $msg = lyf_fixed_price_broken_message();
        if (class_exists('Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) throw new Automattic\WooCommerce\StoreApi\Exceptions\RouteException('lyf_fixed_price_config_broken', $msg, 400);
        throw new Exception($msg);
    }
    if (count(lyf_fixed_price_item_currencies($order->get_items(), true)) > 1 || lyf_fixed_price_cart_is_mixed()) {
        $msg = lyf_mixed_currency_message();
        if (class_exists('Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) throw new Automattic\WooCommerce\StoreApi\Exceptions\RouteException('lyf_mixed_currency_cart', $msg, 400);
        throw new Exception($msg);
    }
}, 1, 2);
add_action('woocommerce_checkout_create_order', function($order){
    if (lyf_fixed_price_config_is_broken()) throw new Exception('Fixed-price config incomplete; checkout blocked (fail-closed).');
    $buckets = lyf_fixed_price_item_currencies($order->get_items(), true);
    if (count($buckets) > 1) throw new Exception('Mixed-currency carts cannot be checked out.');
    foreach ($order->get_items() as $item) {
        $eff = lyf_fixed_price_effective_id($item->get_product_id(),
            method_exists($item, 'get_variation_id') ? $item->get_variation_id() : 0);
        $found = lyf_fixed_price_for_product($eff);
        if ($found) { $order->set_currency($found[1]['currency']); break; }
    }
}, 99);


/* lyf-guide-20261227 */
add_filter('wp_nav_menu_args', function($args){
    $lang=function_exists('lyf_fix_current_lang')?lyf_fix_current_lang():'ko';
    $loc=isset($args['theme_location'])?$args['theme_location']:'';
    if($lang==='ja' && $loc==='primary') $args['menu']='Primary JA';
    if($lang==='ja' && $loc==='footer_menu') $args['menu']='Footer JA';
    if($lang==='en' && $loc==='primary') $args['menu']='Primary EN';
    if($lang==='en' && $loc==='footer_menu') $args['menu']='Footer EN';
    return $args;
},99);
add_filter('gettext', function($translated,$text,$domain){
    if($domain!=='woocommerce') return $translated;
    $lang=function_exists('lyf_fix_current_lang')?lyf_fix_current_lang():'ko';
    $map=array(
      'ko'=>array('Add to cart'=>'장바구니 담기','Proceed to checkout'=>'결제하기','Place order'=>'주문하기','Cart'=>'장바구니','Checkout'=>'결제','Subtotal'=>'소계','Shipping'=>'배송비','Total'=>'합계','Free shipping'=>'무료배송','View cart'=>'장바구니 보기','Fixed rate'=>'배송비','Flat rate'=>'배송비'),
      'ja'=>array('Add to cart'=>'カートに入れる','Proceed to checkout'=>'購入手続きへ','Place order'=>'注文する','Cart'=>'カート','Checkout'=>'購入手続き','Subtotal'=>'小計','Shipping'=>'送料','Total'=>'合計','Free shipping'=>'送料無料','View cart'=>'カートを見る','Fixed rate'=>'送料','Flat rate'=>'送料'),
    );
    return isset($map[$lang][$text])?$map[$lang][$text]:$translated;
},99,3);

/* Benchmark landing (approved): hero trust bar, empty cart, product long-form.  */
if (!function_exists('lyf_benchmark_hero_trust_html')) {
function lyf_benchmark_hero_trust_html($lang) {
    $items = array(
        'ko' => array('실리콘 말랑이 · 쫀득한 촉감 · 슬로우 리턴 · 성인용 · 만 14세 이상', '주문 후 1–2 영업일 이내 출고 · 배송 5–10 영업일', '₩49,900 이상 무료배송'),
        'ja' => array('シリコン もちもち · 大人向け · 14歳以上', 'ご注文後1–2営業日以内に発送 · 配送5–10営業日', '¥6,000以上で送料無料'),
        'en' => array('Silicone squishy · slow rebound · for adults · Ages 14+', 'Ships in 1–2 business days · Delivery 5–10 business days', 'Free shipping on orders $50+'),
    );
    $list = $items[$lang] ?? $items['ko'];
    $html = '<ul class="lyf-hero-trust" aria-label="trust">';
    foreach ($list as $item) { $html .= '<li>' . esc_html($item) . '</li>'; }
    return $html . '</ul>';
}
}
if (!function_exists('lyf_benchmark_empty_cart_html')) {
function lyf_benchmark_empty_cart_html() {
    $lang = function_exists('lyf_fix_current_lang') ? lyf_fix_current_lang() : 'ko';
    $t = array(
        'ko' => array('아직 비어 있어요', '말랑한 휴식을 담아보세요', '쇼핑하러 가기', '작은 노란 꽃'),
        'ja' => array('まだ空っぽです', 'やわらかな休息を入れてみましょう', 'ショッピングへ', '小さな黄色い花'),
        'en' => array('Your cart is still empty', 'Add a little soft rest', 'Go shopping', 'Little yellow flower'),
    );
    $x = $t[$lang] ?? $t['ko'];
    $shop = function_exists('lyf_fix_shop_url') ? lyf_fix_shop_url($lang) : home_url('/shop/');
    $flower = '<svg class="lyf-empty-flower" viewBox="0 0 120 140" role="img" aria-label="' . esc_attr($x[3]) . '" xmlns="http://www.w3.org/2000/svg"><g fill="#ffd94d" stroke="#e0a800" stroke-width="2"><ellipse cx="60" cy="28" rx="15" ry="24"/><ellipse cx="60" cy="28" rx="15" ry="24" transform="rotate(60 60 52)"/><ellipse cx="60" cy="28" rx="15" ry="24" transform="rotate(120 60 52)"/><ellipse cx="60" cy="28" rx="15" ry="24" transform="rotate(180 60 52)"/><ellipse cx="60" cy="28" rx="15" ry="24" transform="rotate(240 60 52)"/><ellipse cx="60" cy="28" rx="15" ry="24" transform="rotate(300 60 52)"/></g><circle cx="60" cy="52" r="15" fill="#f5a623"/><path d="M60 67 C58 92 62 112 60 134" fill="none" stroke="#5da85f" stroke-width="5" stroke-linecap="round"/><path d="M60 104 C44 96 36 104 34 116 C48 118 58 114 60 104Z" fill="#7cc47f"/></svg>';
    return '<div class="lyf-empty-cart">' . $flower . '<p class="lyf-empty-cart-title">' . esc_html($x[0]) . '</p><p class="lyf-empty-cart-desc">' . esc_html($x[1]) . '</p><a class="lyf-empty-cart-btn" href="' . esc_url($shop) . '">' . esc_html($x[2]) . '</a></div>';
}
}
add_action('woocommerce_cart_is_empty', function () { echo lyf_benchmark_empty_cart_html(); });
add_filter('render_block', function ($content, $block) {
    if (!empty($block['blockName']) && $block['blockName'] === 'woocommerce/empty-cart-block' && function_exists('WC') && WC() && WC()->cart && WC()->cart->is_empty()) {
        return lyf_benchmark_empty_cart_html();
    }
    return $content;
}, 10, 2);
add_action('woocommerce_after_single_product_summary', function () {
    global $product;
    if (!$product) return;
    $lang = function_exists('lyf_fix_current_lang') ? lyf_fix_current_lang() : 'ko';
    $shop = function_exists('lyf_fix_shop_url') ? lyf_fix_shop_url($lang) : home_url('/shop/');
    /* get_dimensions(false) returns an ARRAY (length/width/height) in
       WooCommerce; passing it to esc_html() printed the literal word
       "Array". Format parts explicitly; empty parts are dropped and a
       fully-empty size falls back to the "to be updated" text below. */
    $dim = method_exists($product, 'get_dimensions') ? $product->get_dimensions(false) : '';
    $dim_parts = array();
    if (is_array($dim)) {
        foreach (array('length', 'width', 'height') as $dim_key) {
            if (isset($dim[$dim_key]) && is_numeric($dim[$dim_key])
                && !(is_numeric($dim[$dim_key]) && (float) $dim[$dim_key] == 0.0)) {
                $dim_parts[] = (string) $dim[$dim_key];
            }
        }
    } elseif (is_scalar($dim) && trim((string) $dim) !== '' && !preg_match('/^(N\/A|該当なし|해당 없음|없음)(\s*cm)?$/iu', trim((string) $dim))) {
        $dim_parts[] = (string) $dim;
    }
    $dim_unit = (string) get_option('woocommerce_dimension_unit', 'cm');
    $dim_display = $dim_parts ? implode(' × ', $dim_parts) . ($dim_unit !== '' ? ' ' . $dim_unit : '') : '';
    $weight = method_exists($product, 'get_weight') ? $product->get_weight() : '';
    $weight_unit = (string) get_option('woocommerce_weight_unit', 'kg');
    $weight_display = (is_scalar($weight) && (string) $weight !== ''
        && !(is_numeric($weight) && (float) $weight == 0.0))
        ? (string) $weight . ($weight_unit !== '' ? ' ' . $weight_unit : '') : '';
    $material = $product->get_meta('_lyf_material');
    $t = array(
      'ko' => array('말랑한 휴식을 위한 안내','손끝의 감촉','쫀득한 촉감의 실리콘 말랑이로, 천천히 눌렀다 놓으면 슬로우 리턴으로 부드럽게 되돌아오는 감촉을 일상 속 짧은 휴식 시간에 즐겨보세요. 강한 힘으로 비틀거나 뾰족한 물건으로 누르지 마세요.','소재 안내','실리콘 소재 · 무향입니다. 특정 효능을 약속하는 제품이 아니며, 성인용 스퀴시로 만 14세 이상을 대상으로 합니다.','크기 · 무게','크기: %s / 무게: %s','추후 업데이트 예정','관리 방법','사용 후에는 마른 부드러운 천으로 가볍게 닦아 주세요. 물에 담그거나 물로 세척하지 마세요. 직사광선과 고온을 피하고, 날카로운 물건과 분리해 보관하세요.','자주 묻는 질문','Q. 누가 사용할 수 있나요?','A. 성인용 스퀴시로 만 14세 이상을 대상으로 합니다.','Q. 배송은 얼마나 걸리나요?','A. 주문 후 1–2 영업일 이내 출고되며, 배송에는 5–10 영업일이 걸립니다. ₩49,900 이상 주문 시 무료배송입니다.','Q. 향이 있나요?','A. 무향 제품입니다.','Q. 크기와 무게는 어디서 확인하나요?','A. 실측 데이터가 준비되면 이 페이지에 업데이트합니다.','함께 담기 좋은 조합','하나씩 고르거나 세트로 담아 책상 위와 가방 속, 선물용으로 나누어 즐겨보세요.','다른 제품 보러 가기'),
      'ja' => array('やわらかな休息のためのご案内','手ざわり','シリコン もちもちで、ゆっくり押して離すとやわらかく戻る感触を日常の短い休息時間にお楽しみください。強くねじったり、尖ったもので押したりしないでください。','素材について','シリコーン素材 · 無香料です。特定の効果を約束するものではなく、大人向けスクイーズとして14歳以上を対象としています。','サイズ · 重さ','サイズ: %s / 重さ: %s','今後更新予定','お手入れ','使用後は乾いた柔らかい布で軽く拭いてください。水に浸けたり水で洗ったりしないでください。直射日光と高温を避け、鋭利なものと分けて保管してください。','よくある質問','Q. 対象年齢は？','A. 大人向けスクイーズで、14歳以上を対象としています。','Q. 配送にはどのくらいかかりますか？','A. ご注文後1–2営業日以内に発送し、配送には5–10営業日かかります。¥6,000以上のご注文で送料無料です。','Q. 香りはありますか？','A. 無香料です。','Q. サイズと重さはどこで確認できますか？','A. 実測データが用意でき次第、このページを更新します。','おすすめの組み合わせ','単品で選んだり、セットでデスクやバッグ、ギフト用に分けてお楽しみください。','他の商品を見る'),
      'en' => array('A guide to soft rest','How it feels','Press slowly and let go to enjoy the silicone squishy slow rebound feel during a short break in your day. Do not twist forcefully or press with sharp objects.','Materials','Silicone · Unscented. This product does not promise any specific effect and is a squishy for adults, for ages 14+.','Size · Weight','Size: %s / Weight: %s','To be updated','Care','After use, wipe gently with a dry soft cloth. Do not soak or wash with water. Keep away from direct sunlight, high heat and sharp objects.','FAQ','Q. Who is it for?','A. It is a squishy for adults, for ages 14+.','Q. How long does delivery take?','A. Orders ship in 1–2 business days and delivery takes 5–10 business days. Free shipping on orders $50+.','Q. Is it scented?','A. No, it is unscented.','Q. Where can I check the size and weight?','A. This page will be updated once measured data is available.','Pairs well with','Choose one, or pick a set to keep at your desk, in your bag, or as a gift.','Browse more products'),
    );
    $x = $t[$lang] ?? $t['ko'];
    if (!$material) $material = $x[4];
    $dim_text = $dim_display !== '' ? esc_html($dim_display) : '— (' . esc_html($x[7]) . ')';
    $weight_text = $weight_display !== '' ? esc_html($weight_display) : '— (' . esc_html($x[7]) . ')';
    echo '<section class="lyf-product-long"><h2>' . esc_html($x[0]) . '</h2>';
    echo '<h3>' . esc_html($x[1]) . '</h3><p>' . esc_html($x[2]) . '</p>';
    echo '<h3>' . esc_html($x[3]) . '</h3><p>' . esc_html($material) . '</p>';
    echo '<h3>' . esc_html($x[5]) . '</h3><p>' . sprintf(esc_html($x[6]), $dim_text, $weight_text) . '</p>';
    echo '<h3>' . esc_html($x[8]) . '</h3><p>' . esc_html($x[9]) . '</p>';
    echo '<h3>' . esc_html($x[10]) . '</h3>';
    for ($i = 11; $i <= 17; $i += 2) { echo '<details><summary>' . esc_html($x[$i]) . '</summary><p>' . esc_html($x[$i + 1]) . '</p></details>'; }
    echo '<h3>' . esc_html($x[19]) . '</h3><p>' . esc_html($x[20]) . '</p>';
    echo '<p><a class="lyf-empty-cart-btn" href="' . esc_url($shop) . '">' . esc_html($x[21]) . '</a></p></section>';
}, 16);

/* DDP/PCCC highlight dedup + neutral customs wording (2026-12-31 v2).
   The highlight block (id="ddp-pccc-highlight") was prepended into DB
   post_content by wp-ddp-pccc.php and ended up duplicated on product /
   shipping / FAQ / PCCC pages (and can render twice on a product page
   via short description + description). Render-layer backstop:
   - on singular product/page views keep the FIRST highlight block in
     the request and strip every later copy (same field or cross-field);
   - on archives only dedup within each content string, so each
     product keeps its own block;
   - replace unconditional DDP / tax-included claims with the neutral
     US$150 sentence in ko/ja/en (no DDP promise without forwarder
     written confirmation). DB content itself is untouched; permanent
     DB cleanup commands are in the deploy README. */
if (!function_exists('lyf_fix_neutral_customs_sentence')) {
    function lyf_fix_neutral_customs_sentence($lang) {
        $sentences = array(
            'ko' => '150달러 이하 주문은 일반적으로 관부가세 없이 받아보실 수 있어요. 개인 사용 목적으로 주문하신 경우, 과세가격이 미화 150달러 이하이면 일반적으로 관세와 부가세가 면제됩니다. 대부분의 2~4개 주문은 이 기준 안에 들어갑니다. 다만 최종 면세 여부는 한국 세관의 통관 기준과 적용 환율에 따라 달라질 수 있습니다. 미화 150달러를 초과하는 주문은 전체 과세가격을 기준으로 관세와 부가세(10%)가 부과될 수 있으며, 이 경우 발생하는 세금은 수령인께서 부담하셔야 합니다.',
            'ja' => '150米ドル以下のご注文は通常、関税・付加価値税なしでお受け取りいただけます。個人使用目的で、課税価格が150米ドル以下の場合、通常は関税と付加価値税が免除されます。最終的な免税可否は韓国税関の基準と適用為替レートにより異なる場合があります。150米ドルを超えるご注文は、課税価格全体を基準に関税と付加価値税（10%）が課される場合があり、その税金は受取人のご負担となります。',
            'en' => 'Orders up to US$150 can generally be received without customs duty or VAT. For personal use, when the taxable value is US$150 or less, customs duty and VAT are generally exempt. Final exemption depends on Korean customs criteria and the applicable exchange rate. Orders over US$150 may be charged customs duty and 10% VAT on the full taxable value, payable by the recipient.',
        );
        return isset($sentences[$lang]) ? $sentences[$lang] : $sentences['ko'];
    }
}
if (!function_exists('lyf_fix_ddp_pccc_block_spans')) {
    /* Locate every highlight block as [start, length] spans.
       GPT P2-12: the old regex stopped at the FIRST </div>, so a block
       containing nested <div>s was cut in half and its tail leaked
       into the page on dedup. This scanner instead:
       - prefers stable comment markers
         <!-- lyf:ddp-pccc:start --> ... <!-- lyf:ddp-pccc:end -->
         when present (future writers should emit these);
       - else finds the opening tag carrying id="ddp-pccc-highlight"
         (or class lyf-ddp-pccc-highlight / data-lyf-ddp-pccc="1")
         and walks div open/close tags counting depth, skipping HTML
         comments and quoted attribute values, until depth returns
         to 0 -- nested divs stay inside the span;
       - an unbalanced block (no matching close) yields NO span, so
         dedup leaves it untouched instead of eating the page tail. */
    function lyf_fix_ddp_pccc_block_spans($content) {
        $spans = array();
        if (!is_string($content) || $content === '') return $spans;
        // 1) Comment-marker spans.
        if (preg_match_all('/<!--\s*lyf:ddp-pccc:start\s*-->.*?<!--\s*lyf:ddp-pccc:end\s*-->/is',
                $content, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[0] as $hit) $spans[] = array($hit[1], strlen($hit[0]));
            return $spans;
        }
        // 2) Legacy id/class marker + balanced div scan.
        $open_re = '/<div\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/is';
        $offset = 0;
        $len = strlen($content);
        while ($offset < $len
            && preg_match($open_re, $content, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $tag = $m[0][0];
            $tag_pos = $m[0][1];
            $is_marker = (bool) preg_match(
                '/\bid\s*=\s*(["\'])ddp-pccc-highlight\1'
                . '|\bclass\s*=\s*(["\'])[^"\']*\blyf-ddp-pccc-highlight\b[^"\']*\2'
                . '|\bdata-lyf-ddp-pccc\s*=\s*(["\'])1\3/i', $tag);
            if (!$is_marker) {
                $offset = $tag_pos + strlen($tag);
                continue;
            }
            if (preg_match('/\/\s*>$/', $tag)) { // self-closing: whole block
                $spans[] = array($tag_pos, strlen($tag));
                $offset = $tag_pos + strlen($tag);
                continue;
            }
            $depth = 1;
            $scan = $tag_pos + strlen($tag);
            $end = null;
            while ($scan < $len && preg_match(
                    '/<!--.*?-->|<\/?div\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/is',
                    $content, $t, PREG_OFFSET_CAPTURE, $scan)) {
                $tok = $t[0][0];
                $tok_pos = $t[0][1];
                $scan = $tok_pos + strlen($tok);
                if (strpos($tok, '<!--') === 0) continue;
                if (preg_match('/^<\/div/i', $tok)) {
                    $depth--;
                    if ($depth === 0) { $end = $scan; break; }
                } elseif (!preg_match('/\/\s*>$/', $tok)) {
                    $depth++;
                }
            }
            if ($end === null) {
                // Unbalanced: fail safe, leave this block (and the
                // rest of the content) exactly as authored.
                break;
            }
            $spans[] = array($tag_pos, $end - $tag_pos);
            $offset = $end;
        }
        return $spans;
    }
}
if (!function_exists('lyf_fix_dedup_ddp_pccc_block')) {
    function lyf_fix_dedup_ddp_pccc_block($content) {
        if (!is_string($content) || $content === '') {
            return $content;
        }
        $lang = function_exists('lyf_fix_current_lang') ? lyf_fix_current_lang() : 'ko';
        $neutral = lyf_fix_neutral_customs_sentence($lang);
        $claims = array(
            // Korean unconditional claims
            'DDP 관세·부가세 포함' => $neutral,
            '관세·부가세 포함(DDP)' => $neutral,
            '관세·부가세 포함 (DDP)' => $neutral,
            '(DDP, 관세·부가세 포함)' => '(' . $neutral . ')',
            'DDP 배송' => '배송·통관 안내',
            // Japanese
            'DDP（関税・付加価値税込み）' => $neutral,
            '関税・付加価値税込み（DDP）' => $neutral,
            'DDP(関税・消費税込み)' => $neutral,
            // English
            'DDP (duties and taxes included)' => $neutral,
            'DDP - duties and taxes included' => $neutral,
            'duties and taxes included (DDP)' => $neutral,
            'Duties and taxes included' => $neutral,
        );
        $content = str_replace(array_keys($claims), array_values($claims), $content);
        if (strpos($content, 'ddp-pccc-highlight') === false
            && strpos($content, 'lyf:ddp-pccc:start') === false
            && strpos($content, 'data-lyf-ddp-pccc') === false) {
            return $content;
        }
        $spans = lyf_fix_ddp_pccc_block_spans($content);
        if (!$spans) return $content; // unbalanced: never mangle content
        static $rendered_on_singular = false;
        $singular = (function_exists('is_singular') && is_singular())
            || (function_exists('is_product') && is_product());
        $keep_first = !($singular && $rendered_on_singular);
        if ($singular && $keep_first) $rendered_on_singular = true;
        // Remove spans back-to-front so offsets stay valid; keep the
        // first block in this string unless a singular view already
        // rendered one in an earlier field of this request.
        for ($i = count($spans) - 1; $i >= 0; $i--) {
            if ($i === 0 && $keep_first) continue;
            $content = substr_replace($content, '', $spans[$i][0], $spans[$i][1]);
        }
        return $content;
    }
}
add_filter('the_content', 'lyf_fix_dedup_ddp_pccc_block', 20);
add_filter('woocommerce_short_description', 'lyf_fix_dedup_ddp_pccc_block', 20);

add_action('wp_head', function () {
    echo '<style>.lyf-hero-trust{display:flex;flex-wrap:wrap;gap:8px;list-style:none;margin:18px 0 0;padding:0}.lyf-hero-trust li{background:rgba(255,255,255,.82);border:1px solid #f2d06b;border-radius:999px;padding:7px 13px;font-size:14px;font-weight:600;color:#5b4a12}.lyf-empty-cart{text-align:center;padding:44px 20px}.lyf-empty-flower{width:110px;height:auto;margin:0 auto 14px;display:block}.lyf-empty-cart-title{font-size:26px;font-weight:700;margin:0 0 8px}.lyf-empty-cart-desc{margin:0 0 22px;color:#666}.lyf-empty-cart-btn{display:inline-block;background:#ffd94d;color:#4a3a00;font-weight:700;padding:12px 26px;border-radius:999px;text-decoration:none}.lyf-empty-cart-btn:hover{background:#ffcf2e;color:#4a3a00}.woocommerce-cart .cart-empty,.woocommerce-cart .return-to-shop{display:none}.lyf-product-long{max-width:820px;margin:44px auto;padding:0 20px;line-height:1.75}.lyf-product-long h3{margin-top:30px}.lyf-product-long details{border-bottom:1px solid #eee;padding:10px 0}.lyf-product-long summary{cursor:pointer;font-weight:600}</style>';
}, 30);

// Coupon error localization (GPT full-repo: English coupon notice on KR cart).
add_filter('woocommerce_coupon_error', function($err, $code, $coupon){
    $lang=function_exists('lyf_fix_current_lang')?lyf_fix_current_lang():'ko';
    if($lang==='ko') return '존재하지 않는 쿠폰입니다. 코드를 다시 확인해 주세요.';
    if($lang==='ja') return 'クーポンが存在しません。コードをご確認ください。';
    return $err;
},99,3);
add_filter('gettext', function($translated,$text,$domain){
    if($domain!=='woocommerce') return $translated;
    if(strpos($text,'does not exist')!==false && stripos($text,'coupon')!==false){
        $lang=function_exists('lyf_fix_current_lang')?lyf_fix_current_lang():'ko';
        if($lang==='ko') return '존재하지 않는 쿠폰입니다.';
        if($lang==='ja') return 'クーポンが存在しません。';
    }
    return $translated;
},100,3);
