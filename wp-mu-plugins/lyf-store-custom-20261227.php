<?php
/**
 * Plugin Name: LYF Store Custom (PCCC + gateway by country + free-shipping bar)
 * Description: 이야기 속 작은 노란꽃 WP 자사몰 전용 커스텀 코드. PCCC 조건부 필수(클래식+Store API), usermeta 저장 차단, 국가별 결제수단 표시, 무료배송 진행바/배송비 일원화, 일본 특상법 안내.
 * Version: 0.3.0-20261231-v2 (P0-1 Store API plaintext purge, P1-5 fail-closed)
 * Author: Zhengzhou Mianyu Trading Co., Ltd.
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Text Domain: lyf
 *
 * 설치: wp-content/plugins/lyf-store-custom/lyf-store-custom.php 로 복사 후 활성화.
 * 전제: WooCommerce 클래식 결제(쇼트코드 [woocommerce_checkout]) 사용 권장. 블록 결제는 별도 Store API 필드 연동 필요.
 * 주의:
 *  - 실제 결제 게이트웨이 플러그인 설치 후 lyf_country_gateway_map 필터 또는 아래 매핑을 실제 ID로 교체할 것.
 *  - KRW 배송비는 추측값으로 덮어쓰지 않고 WooCommerce 배송 구역(49,900원 무료배송) 설정을 따름.
 *  - wp-config.php에서 재정의 가능한 상수:
 *      LYF_CUSTOMS_AUTH_RETENTION_DAYS (기본 30)
 *      LYF_PCCC_RETENTION_DAYS (기본 180)
 *      LYF_BLOCK_CHECKOUT_REQUIRE_PCCC_META (기본 true — Store API PCCC 누락 차단)
 *      LYF_FAIL_CLOSED_EMPTY_COUNTRY (기본 true — 배송국 미선택 시 결제수단 숨김)
 *      LYF_ALLOW_SAVE_PCCC_TO_USERMETA (기본 false — wp_usermeta 영구 저장 차단)
 *      LYF_JP_TOKUSHOHO_URL (선택 — 일본 특상법 안내 페이지 URL)
 */
if (!defined('ABSPATH')) {
    exit;
}

if (!defined('LYF_CUSTOMS_AUTH_RETENTION_DAYS')) {
    define('LYF_CUSTOMS_AUTH_RETENTION_DAYS', 30);
}
if (!defined('LYF_PCCC_RETENTION_DAYS')) {
    define('LYF_PCCC_RETENTION_DAYS', 180);
}
if (!defined('LYF_BLOCK_CHECKOUT_REQUIRE_PCCC_META')) {
    define('LYF_BLOCK_CHECKOUT_REQUIRE_PCCC_META', true);
}
if (!defined('LYF_FAIL_CLOSED_EMPTY_COUNTRY')) {
    define('LYF_FAIL_CLOSED_EMPTY_COUNTRY', true);
}
if (!defined('LYF_ALLOW_SAVE_PCCC_TO_USERMETA')) {
    define('LYF_ALLOW_SAVE_PCCC_TO_USERMETA', false);
}

/* ============================================================
 * 0) HPOS 호환 선언 및 텍스트 도메인 로드
 * ============================================================ */
add_action('before_woocommerce_init', function () {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
    }
});

add_action('init', function () {
    load_plugin_textdomain('lyf', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

/* ============================================================
 * 1) 공통 헬퍼: 국가 정규화, 배송 목적국, 다국어 문구, 무료배송 기준
 * ============================================================ */
if (!function_exists('lyf_normalize_country')) {
    function lyf_normalize_country($country) {
        return strtoupper(trim(sanitize_text_field((string) $country)));
    }
}

if (!function_exists('lyf_iso_country_codes')) {
    /** ISO 3166-1 alpha-2 codes (249). XX/EU/UK/XK are NOT in here. */
    function lyf_iso_country_codes() {
        static $codes = null;
        if ($codes === null) {
            $codes = array_fill_keys(explode(' ',
                'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW'),
                true);
        }
        return $codes;
    }
}

if (!function_exists('lyf_is_valid_country_code')) {
    /**
     * P2-2: a shipping country is valid only if it is a real
     * ISO 3166-1 alpha-2 code or a code WooCommerce itself lists
     * (WC()->countries->get_countries(), e.g. XK Kosovo). Empty,
     * 'XX', 'EU', 'UK', 3-letter, numeric and every other unknown
     * value is invalid and every checkout path fails closed on it
     * instead of treating it as "non-KR, no PCCC needed".
     * Pseudo-codes are denied even if a WC/filter list contains
     * them. A filterable WC list that throws / returns garbage
     * degrades to the embedded ISO list, never to "all valid".
     */
    function lyf_is_valid_country_code($country) {
        $c = lyf_normalize_country($country);
        if (!preg_match('/^[A-Z]{2}\z/', $c)) {
            return false;
        }
        if (in_array($c, array('XX', 'EU', 'UK', 'UN', 'ZZ', 'AA'), true)) {
            return false;
        }
        if (isset(lyf_iso_country_codes()[$c])) {
            return true;
        }
        try {
            if (function_exists('WC') && WC() && isset(WC()->countries)
                && is_object(WC()->countries)
                && method_exists(WC()->countries, 'get_countries')) {
                $wc_countries = WC()->countries->get_countries();
                if (is_array($wc_countries) && isset($wc_countries[$c])) {
                    return true;
                }
            }
        } catch (Throwable $e) {
            error_log('[lyf] WC country list lookup failed: ' . $e->getMessage());
        }
        return false;
    }
}

if (!function_exists('lyf_current_lang')) {
    function lyf_current_lang() {
        $lang = function_exists('pll_current_language') ? pll_current_language('slug') : '';
        if (!is_string($lang) || !in_array($lang, array('ko', 'ja', 'en'), true)) {
            return 'ko';
        }
        return $lang;
    }
}

if (!function_exists('lyf_t')) {
    /**
     * Lightweight ko/ja/en string helper so Polylang-switched views stay consistent.
     */
    function lyf_t($key) {
        $lang = lyf_current_lang();
        $dict = array(
            'pccc_label' => array(
                'ko' => '개인통관고유부호 (PCCC)',
                'ja' => '個人通関固有符号（PCCC）',
                'en' => 'Personal Customs Clearance Code (PCCC)',
            ),
            'pccc_desc' => array(
                'ko' => '해외직구 통관에 필요합니다. P로 시작하는 13자리, 수령인 본인 명의로 이름·휴대폰·우편번호와 일치해야 합니다. 이 화면은 형식만 확인하며 관세청 본인 일치 검증이 아닙니다.',
                'ja' => '韓国向け通関に必要です。Pで始まる13桁の符号をご入力ください。',
                'en' => 'Required for Korea customs. PCCC: 13 characters starting with P, in the recipient name matching phone/postcode. Foreign recipients without a PCCC: enter passport number. Format check only; not customs identity verification.',
            ),
            'auth_label' => array(
                'ko' => '관세청 일회성 인증번호 (해당 시)',
                'ja' => '関税庁ワンタイム認証番号（該当する場合）',
                'en' => 'Korea Customs One-Time Auth Code (if applicable)',
            ),
            'auth_desc' => array(
                'ko' => 'PCCC를 신규 발급·변경하신 분만 입력해 주세요. 기존 부호 사용자는 비워 두셔도 됩니다.',
                'ja' => 'PCCCを新規発行・変更された方のみご入力ください。通常は空欄のままで構いません。',
                'en' => 'Only required if you recently issued or changed your PCCC. Otherwise leave blank.',
            ),
            'pccc_required_err' => array(
                'ko' => '개인통관고유부호(PCCC)를 입력해 주세요.',
                'ja' => '個人通関固有符号（PCCC）をご入力ください。',
                'en' => 'Please enter your Personal Customs Clearance Code (PCCC).',
            ),
            'pccc_format_err' => array(
                'ko' => '개인통관고유부호(P+숫자 12자리) 또는 여권번호를 입력해 주세요.',
                'ja' => 'PCCC（P+数字12桁）またはパスポート番号をご入力ください。',
                'en' => 'Enter your PCCC (P followed by 12 digits) or your passport number.',
            ),
            'pccc_email_label' => array(
                'ko' => '개인통관고유부호',
                'ja' => '個人通関固有符号',
                'en' => 'PCCC',
            ),
            'auth_admin_label' => array(
                'ko' => '관세청 인증번호:',
                'ja' => '関税庁認証番号:',
                'en' => 'Customs Auth Code:',
            ),
            'required_title' => array(
                'ko' => '필수 입력',
                'ja' => '必須',
                'en' => 'required',
            ),
            'optional_text' => array(
                'ko' => '선택 사항',
                'ja' => '任意',
                'en' => 'optional',
            ),
            'free_bar_remain' => array(
                'ko' => '무료배송까지 %s 남았어요',
                'ja' => '送料無料まであと %s',
                'en' => 'Add %s more for free shipping',
            ),
            'free_bar_done' => array(
                'ko' => '무료배송 조건을 채웠어요',
                'ja' => '送料無料の対象です',
                'en' => 'You unlocked free shipping',
            ),
            'free_shipping_label' => array(
                'ko' => '무료배송',
                'ja' => '送料無料',
                'en' => 'Free shipping',
            ),
        );
        $entry = isset($dict[$key]) ? $dict[$key] : array();
        return isset($entry[$lang]) ? $entry[$lang] : (isset($entry['ko']) ? $entry['ko'] : $key);
    }
}

if (!function_exists('lyf_get_posted_shipping_country')) {
    function lyf_get_posted_shipping_country() {
        $ship_diff = !empty($_POST['ship_to_different_address']); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout core verifies nonce.
        if ($ship_diff && !empty($_POST['shipping_country'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            return lyf_normalize_country(wp_unslash($_POST['shipping_country'])); // phpcs:ignore WordPress.Security.NonceVerification.Missing
        }
        return isset($_POST['billing_country']) // phpcs:ignore WordPress.Security.NonceVerification.Missing
            ? lyf_normalize_country(wp_unslash($_POST['billing_country'])) // phpcs:ignore WordPress.Security.NonceVerification.Missing
            : '';
    }
}

if (!function_exists('lyf_get_shipping_country')) {
    function lyf_get_shipping_country() {
        if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay')) {
            $order_id = absint(get_query_var('order-pay'));
            $order = $order_id ? wc_get_order($order_id) : false;
            if ($order instanceof WC_Order) {
                $country = lyf_normalize_country($order->get_shipping_country());
                return $country !== '' ? $country : lyf_normalize_country($order->get_billing_country());
            }
        }
        if (!function_exists('WC') || !WC()->customer) {
            return '';
        }
        $country = lyf_normalize_country(WC()->customer->get_shipping_country());
        return $country !== '' ? $country : lyf_normalize_country(WC()->customer->get_billing_country());
    }
}

if (!function_exists('lyf_is_valid_pccc')) {
    function lyf_is_valid_pccc($value) {
        // PCCC (P+12 digits) or passport number for foreign recipients
        // without a PCCC (GPT 3dbd1f7 P1-2; Shopify native field accepts
        // passport, both stores must too). Format only either way.
        $v = strtoupper(trim((string) $value));
        if (preg_match('/^P\d{12}\z/', $v)) return true;
        // Unified passport rule (GPT 6791bc P2-1), identical in both
        // stores + PayPal guard + Function: 6-20 alphanumerics with at
        // least one digit. Pure-numeric passports (US/GB/RU style) are
        // legal and must pass; shipping country is NOT the issuing
        // country, so no per-country pattern is applied at checkout.
        // Format only, never customs identity verification.
        return (bool) (preg_match('/^[A-Z0-9]{6,20}\z/', $v) && preg_match('/[0-9]/', $v));
    }
}

if (!function_exists('lyf_sanitize_pccc')) {
    function lyf_sanitize_pccc($raw) {
        return strtoupper(trim(sanitize_text_field((string) $raw)));
    }
}

if (!function_exists('lyf_sanitize_customs_auth')) {
    function lyf_sanitize_customs_auth($raw) {
        $auth = trim(sanitize_text_field((string) $raw));
        if ($auth === '') {
            return '';
        }
        return function_exists('mb_substr') ? mb_substr($auth, 0, 32, 'UTF-8') : substr($auth, 0, 32);
    }
}

if (!function_exists('lyf_purge_store_api_pccc_meta')) {
    /**
     * P0-1: delete Store API plaintext PCCC meta (_wc_billing/lyf/pccc,
     * _wc_shipping/lyf/pccc, legacy _billing_pccc) from the order and
     * from the registered customer's meta. Uses the crypto plugin's
     * single key list when loaded; falls back to the same keys inline.
     * Returns true ONLY when a DB re-read proves no plaintext row
     * remains; false when the purge is failed/unverifiable on a
     * saved order; null when the order has no ID yet (classic
     * woocommerce_checkout_create_order runs before the first save,
     * so only in-memory deletion is possible and DB verification is
     * deferred to woocommerce_checkout_order_processed). Callers
     * must check the result (P2-1): null is "verify later", never
     * "verified", and false must flag/alert/retry, never pass
     * silently. Store API orders always have an ID, so null cannot
     * let a block checkout complete (its check is === true).
     */
    function lyf_purge_store_api_pccc_meta($order) {
        if (!($order instanceof WC_Order)) {
            return false;
        }
        if ((int) $order->get_id() <= 0) {
            if (function_exists('lyf_purge_plaintext_pccc_meta')) {
                lyf_purge_plaintext_pccc_meta($order);
            } else {
                foreach (array('_billing_pccc', '_wc_billing/lyf/pccc', '_wc_shipping/lyf/pccc') as $k) {
                    $order->delete_meta_data($k);
                }
                $customer_id = (int) $order->get_customer_id();
                if ($customer_id > 0) {
                    foreach (array('_billing_pccc', 'billing_pccc', '_wc_billing/lyf/pccc',
                                   '_wc_shipping/lyf/pccc', 'billing_lyf/pccc', 'shipping_lyf/pccc') as $k) {
                        delete_user_meta($customer_id, $k);
                    }
                }
            }
            return null; // deferred: DB verification after first save
        }
        // GPT 65c2e91 P1-2: verified purge (DB re-read) when crypto
        // plugin is loaded; boolean result, never assumed.
        if (function_exists('lyf_purge_plaintext_pccc_verified')) {
            return lyf_purge_plaintext_pccc_verified($order);
        }
        if (function_exists('lyf_purge_plaintext_pccc_meta')) {
            lyf_purge_plaintext_pccc_meta($order);
            $order->save_meta_data();
            // GPT c8fda98 P1: remaining() returns null (not array())
            // when a DB check fails, so this strict comparison is
            // fail-closed -- only a confirmed-clean scan is true.
            return function_exists('lyf_pccc_plaintext_remaining')
                ? lyf_pccc_plaintext_remaining($order) === array() : false;
        }
        foreach (array('_billing_pccc', '_wc_billing/lyf/pccc', '_wc_shipping/lyf/pccc') as $k) {
            $order->delete_meta_data($k);
        }
        $customer_id = (int) $order->get_customer_id();
        if ($customer_id > 0) {
            foreach (array('_billing_pccc', 'billing_pccc', '_wc_billing/lyf/pccc',
                           '_wc_shipping/lyf/pccc', 'billing_lyf/pccc', 'shipping_lyf/pccc') as $k) {
                delete_user_meta($customer_id, $k);
            }
        }
        $order->save_meta_data();
        return false; // no DB verifier available: never claim verified
    }
}

if (!function_exists('lyf_classic_pccc_purge_checked')) {
    /**
     * P2-1: classic-checkout purge with the return value CHECKED.
     * true = DB-verified clean; null = unsaved order, verification
     * deferred to order_processed (logged, not silent); false =
     * failed/unverifiable on a saved order -> flag the order, add a
     * note, write an alert option, error_log, and schedule the
     * crypto plugin's purge retry. Returns the purge result so the
     * caller can block checkout completion on false.
     */
    function lyf_classic_pccc_purge_checked($order, $context) {
        $result = null;
        try {
            $result = lyf_purge_store_api_pccc_meta($order);
        } catch (Throwable $e) {
            error_log(sprintf('[lyf] classic PCCC purge threw (%s) order=%d: %s',
                (string) $context,
                ($order instanceof WC_Order) ? (int) $order->get_id() : 0,
                $e->getMessage()));
            $result = false;
        }
        if ($result === true) {
            return true;
        }
        if ($result === null) {
            error_log(sprintf('[lyf] classic PCCC purge deferred to order_processed (%s): order not saved yet, DB verification pending.',
                (string) $context));
            return null;
        }
        $oid = ($order instanceof WC_Order) ? (int) $order->get_id() : 0;
        error_log(sprintf('[lyf] classic PCCC plaintext purge NOT verified (%s) order=%d; flagging + alert + retry.',
            (string) $context, $oid));
        if ($order instanceof WC_Order && $oid > 0) {
            // Verified purge already flags when crypto is loaded;
            // set it here too so the no-crypto fallback is not silent.
            $order->update_meta_data('_lyf_pccc_purge_failed', 'yes');
            $order->add_order_note('LYF: PCCC plaintext purge could not be verified at classic checkout; retry scheduled.');
            if ($order->save_meta_data() === false) {
                error_log(sprintf('[lyf] classic PCCC purge flag save failed order=%d', $oid));
            }
            if (function_exists('wp_schedule_single_event')
                && !wp_next_scheduled('lyf_pccc_purge_retry', array($oid))) {
                wp_schedule_single_event(time() + 300, 'lyf_pccc_purge_retry', array($oid));
            }
        }
        if (function_exists('update_option')) {
            update_option('lyf_pccc_purge_alert', array(
                'time' => time(), 'context' => (string) $context,
                'order_id' => $oid, 'reason' => 'classic_purge_unverified'), false);
        }
        return false;
    }
}

if (!function_exists('lyf_free_shipping_thresholds')) {
    /**
     * 무료배송 기준액 단일 출처 (lyf-fix.php 공고바·진행바·배송비 계산 공통).
     */
    function lyf_free_shipping_thresholds() {
        return (array) apply_filters('lyf_free_shipping_thresholds', array(
            'KRW' => 49900,
            'JPY' => 6000,
            'USD' => 50,
        ));
    }
}

if (!function_exists('lyf_free_shipping_flat_rates')) {
    /**
     * JPY/USD 기본 배송비 (KRW는 WooCommerce 배송 구역 설정을 사용).
     */
    function lyf_free_shipping_flat_rates() {
        return (array) apply_filters('lyf_free_shipping_flat_rates', array(
            'JPY' => 990,
            'USD' => 6.99,
        ));
    }
}

if (!function_exists('lyf_calc_qualifying_subtotal')) {
    /**
     * 무료배송 판정용 금액 단일 계산 (할인 적용 후 기준).
     * 진행바(cart)와 배송비(package)가 정확히 동일한 금액을 산출하도록 통일.
     */
    function lyf_calc_qualifying_subtotal($package = null) {
        $items = array();
        if (is_array($package) && isset($package['contents']) && is_array($package['contents'])) {
            $items = $package['contents'];
        } elseif (function_exists('WC') && WC()->cart) {
            $items = WC()->cart->get_cart();
        }

        $include_tax = (bool) apply_filters(
            'lyf_free_shipping_include_tax',
            function_exists('WC') && WC()->cart && WC()->cart->display_prices_including_tax()
        );

        $total = 0.0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            // line_total = 할인 적용 후 공급가액 (line_subtotal은 할인 전이므로 사용 금지)
            $line = isset($item['line_total']) ? (float) $item['line_total'] : 0.0;
            if ($include_tax && isset($item['line_tax'])) {
                $line += (float) $item['line_tax'];
            }
            $total += $line;
        }
        return max(0.0, round($total, wc_get_price_decimals()));
    }
}

/* ============================================================
 * 2) PCCC + 관세청 일회성 인증번호 (KR 배송지 전용)
 *    + wp_usermeta 영구 저장 차단
 * ============================================================ */
add_filter('woocommerce_checkout_fields', function ($fields) {
    $fields['billing']['billing_pccc'] = array(
        'type'              => 'text',
        'label'             => lyf_t('pccc_label'),
        'placeholder'       => 'P123456789012',
        'required'          => false, // 서버 검증에서 KR일 때만 강제
        'class'             => array('form-row-wide', 'lyf-kr-only'),
        'priority'          => 95,
        'maxlength'         => 20,
        'custom_attributes' => array(
            'autocapitalize' => 'characters',
            'spellcheck'     => 'false',
        ),
        'description'       => lyf_t('pccc_desc'),
    );
    $fields['billing']['billing_customs_auth'] = array(
        'type'              => 'text',
        'label'             => lyf_t('auth_label'),
        'required'          => false,
        'default'           => '',
        'class'             => array('form-row-wide', 'lyf-kr-only'),
        'priority'          => 96,
        'maxlength'         => 32,
        'custom_attributes' => array(
            'autocomplete' => 'off',
            'spellcheck'   => 'false',
        ),
        'description'       => lyf_t('auth_desc'),
    );
    return $fields;
});

// 일회성 인증번호(및 usermeta 비저장 시 PCCC)는 이전 값 자동 채움 방지
add_filter('woocommerce_checkout_get_value', function ($value, $input) {
    if ($input === 'billing_customs_auth') {
        return '';
    }
    if (!LYF_ALLOW_SAVE_PCCC_TO_USERMETA && $input === 'billing_pccc') {
        return '';
    }
    return $value;
}, 10, 2);

// 프론트: KR 배송지일 때만 표시 + 필수 마크/ARIA/disabled 동기화 (.optional 복원 포함)
add_action('wp_footer', function () {
    if (!function_exists('is_checkout') || !is_checkout()) {
        return;
    }
    $req_title = wp_json_encode(lyf_t('required_title'));
    $opt_text = wp_json_encode('(' . lyf_t('optional_text') . ')');
    ?>
    <script>
    jQuery(function($){
      var reqTitle = <?php echo $req_title; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-encoded string. ?>;
      var optText = <?php echo $opt_text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-encoded string. ?>;

      function normalizeCountry(val){
        return (val || '').toString().trim().toUpperCase();
      }

      function toggleKr(){
        var shipDiff = $('#ship-to-different-address-checkbox').is(':checked');
        var c = normalizeCountry(shipDiff ? $('#shipping_country').val() : $('#billing_country').val());
        var show = (c === 'KR');
        var $field = $('#billing_pccc_field');
        var $pccc = $('#billing_pccc');
        var $auth = $('#billing_customs_auth');

        $('.lyf-kr-only').toggle(show);
        $field.toggleClass('validate-required', show);
        $pccc.prop('disabled', !show).attr('aria-required', show ? 'true' : 'false');
        $auth.prop('disabled', !show);

        var $label = $field.find('label');
        $label.find('.required, .optional').remove();
        if (show) {
          var $abbr = $('<abbr>', { 'class': 'required', title: reqTitle, text: '*' });
          $label.append(' ').append($abbr);
        } else {
          var $opt = $('<span>', { 'class': 'optional', text: optText });
          $label.append(' ').append($opt);
        }
      }

      $(document.body).on('change', '#billing_country, #shipping_country, #ship-to-different-address-checkbox', toggleKr);
      $(document.body).on('updated_checkout', toggleKr);
      toggleKr();
    });
    </script>
    <?php
});

// 클래식 결제 서버 검증: KR 배송지면 PCCC 필수 + ^P\d{12}\z 형식
add_action('woocommerce_checkout_process', function () {
    // P2-2: empty AND invalid/unknown country (XX, EU, 3-letter,
    // not ISO/WC-listed) fail closed on every path; an unknown code
    // is never treated as "non-KR, no PCCC needed".
    $posted_country = lyf_get_posted_shipping_country();
    if (!lyf_is_valid_country_code($posted_country)) {
        wc_add_notice('Please select your shipping country. / 배송 국가를 선택해 주세요.', 'error');
        return;
    }
    if ($posted_country !== 'KR') {
        return;
    }
    $raw = isset($_POST['billing_pccc']) ? wp_unslash($_POST['billing_pccc']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
    $pccc = lyf_sanitize_pccc($raw);
    if ($pccc === '') {
        wc_add_notice(lyf_t('pccc_required_err'), 'error');
    } elseif (!lyf_is_valid_pccc($pccc)) {
        wc_add_notice(lyf_t('pccc_format_err'), 'error');
    } elseif (!function_exists('lyf_pccc_key') || lyf_pccc_key() === null) {
        // Encryption unavailable: block KR checkout instead of mask-only storage.
        wc_add_notice('PCCC secure storage unavailable. Please try again later.', 'error');
    }
});

// 주문 메타 저장: KR이고 유효한 값만 저장, 비 KR은 삭제
add_action('woocommerce_checkout_create_order', function ($order, $data) {
    if (!($order instanceof WC_Order)) {
        return;
    }
    $target_country = lyf_normalize_country($order->get_shipping_country());
    if ($target_country === '') {
        $target_country = lyf_normalize_country($order->get_billing_country());
    }
    if (!lyf_is_valid_country_code($target_country)) {
        // P2-1+P2-2: purge result checked (flag/alert/retry on
        // failure); checkout is blocked either way and the country
        // error is not masked by a purge failure.
        lyf_classic_pccc_purge_checked($order, 'create_order_invalid_country');
        throw new Exception('Please select your shipping country. / 배송 국가를 선택해 주세요.');
    }
    if ($target_country !== 'KR') {
        // P2-1: false (saved order, purge unverifiable) blocks order
        // creation; null (unsaved) defers DB verification to
        // order_processed, which blocks completion on failure.
        if (lyf_classic_pccc_purge_checked($order, 'create_order_non_kr') === false) {
            throw new Exception('PCCC secure storage unavailable. Please try again later.');
        }
        foreach(array('_billing_pccc','_billing_pccc_enc','_billing_pccc_mask','_billing_customs_auth','_billing_customs_auth_enc','_billing_customs_auth_expires') as $k) $order->delete_meta_data($k);
        return;
    }
    // Classic checkout never needs Store API plaintext keys; drop any
    // copy left by a block-checkout draft before storing encrypted.
    $order->delete_meta_data('_wc_billing/lyf/pccc');
    $order->delete_meta_data('_wc_shipping/lyf/pccc');

    $raw_pccc = isset($data['billing_pccc'])
        ? $data['billing_pccc']
        : (isset($_POST['billing_pccc']) ? wp_unslash($_POST['billing_pccc']) : ''); // phpcs:ignore WordPress.Security.NonceVerification.Missing
    $pccc = lyf_sanitize_pccc($raw_pccc);
    if ($pccc !== '' && lyf_is_valid_pccc($pccc)) {
        // Encryption failure must reject the KR order: no mask-only fallback.
        $stored = false;
        try {
            $stored = function_exists('lyf_store_pccc_encrypted')
                && lyf_store_pccc_encrypted($order, $pccc) === true;
        } catch (Throwable $e) {
            $stored = false;
        }
        if (!$stored) {
            $order->delete_meta_data('_billing_pccc');
            $order->delete_meta_data('_billing_pccc_enc');
            $order->delete_meta_data('_billing_pccc_mask');
            throw new Exception('PCCC secure storage unavailable. Please try again later.');
        }
    } else {
        // Express/session PCCC may already be encrypted on order; otherwise KR order must not be created.
        if (!$order->get_meta('_billing_pccc_enc')) throw new Exception('개인통관고유부호(PCCC)를 먼저 입력해 주세요.');
        $order->delete_meta_data('_billing_pccc');
    }

    $raw_auth = isset($data['billing_customs_auth'])
        ? $data['billing_customs_auth']
        : (isset($_POST['billing_customs_auth']) ? wp_unslash($_POST['billing_customs_auth']) : ''); // phpcs:ignore WordPress.Security.NonceVerification.Missing
    $auth = lyf_sanitize_customs_auth($raw_auth);
    if ($auth !== '') {
        $stored = false;
        try {
            $stored = function_exists('lyf_store_customs_auth_encrypted')
                && lyf_store_customs_auth_encrypted($order, $auth) === true;
        } catch (Throwable $e) {
            $stored = false;
        }
        if (!$stored) {
            $order->delete_meta_data('_billing_customs_auth');
            $order->delete_meta_data('_billing_customs_auth_enc');
            $order->delete_meta_data('_billing_customs_auth_expires');
            throw new Exception('Customs auth secure storage unavailable. Please try again later.');
        }
    } else {
        $order->delete_meta_data('_billing_customs_auth');
    }
}, 10, 2);

// GPT 65c2e91 P1-2 + P2-1: after the classic order is saved, prove
// from the database that no plaintext PCCC key persisted anywhere,
// and CHECK the result. Failure flags the order, writes an alert,
// schedules the purge retry (lyf_classic_pccc_purge_checked) and
// blocks checkout completion before payment -- exactly like the
// Store API finally block -- instead of silently proceeding with
// plaintext possibly still in the database. A missing order object
// is also a failure, never a pass.
add_action('woocommerce_checkout_order_processed', function ($order_id) {
    $order = null;
    try {
        $order = function_exists('wc_get_order') ? wc_get_order((int) $order_id) : null;
    } catch (Throwable $e) {
        error_log(sprintf('[lyf] classic order_processed reread threw order=%d: %s',
            (int) $order_id, $e->getMessage()));
        $order = null;
    }
    if (!($order instanceof WC_Order)) {
        error_log(sprintf('[lyf] classic order_processed: order %d not found; PCCC purge unverifiable, blocking checkout.',
            (int) $order_id));
        if (function_exists('update_option')) {
            update_option('lyf_pccc_purge_alert', array(
                'time' => time(), 'context' => 'order_processed_missing_order',
                'order_id' => (int) $order_id, 'reason' => 'classic_purge_unverified'), false);
        }
        if (function_exists('wp_schedule_single_event')
            && !wp_next_scheduled('lyf_pccc_purge_retry', array((int) $order_id))) {
            wp_schedule_single_event(time() + 300, 'lyf_pccc_purge_retry', array((int) $order_id));
        }
        throw new Exception('PCCC secure storage unavailable. Please try again later.');
    }
    if (lyf_classic_pccc_purge_checked($order, 'order_processed') !== true) {
        throw new Exception('PCCC secure storage unavailable. Please try again later.');
    }
}, 99, 1);

// wp_usermeta 영구 저장 방지 (P0: 일회성 인증번호는 항상 차단, PCCC는 상수로 제어)
add_action('woocommerce_checkout_update_customer', function ($customer) {
    if (!($customer instanceof WC_Customer)) {
        return;
    }
    $customer->delete_meta_data('billing_customs_auth');
    $customer->delete_meta_data('_billing_customs_auth');
    // Store API additional-field plaintext must never persist on customer.
    $customer->delete_meta_data('_wc_billing/lyf/pccc');
    $customer->delete_meta_data('_wc_shipping/lyf/pccc');
    $customer->delete_meta_data('billing_lyf/pccc');
    $customer->delete_meta_data('shipping_lyf/pccc');
    if (!LYF_ALLOW_SAVE_PCCC_TO_USERMETA) {
        $customer->delete_meta_data('billing_pccc');
        $customer->delete_meta_data('_billing_pccc');
    }
}, 99, 1);

add_action('woocommerce_checkout_update_user_meta', function ($customer_id) {
    $uid = absint($customer_id);
    if ($uid <= 0) {
        return;
    }
    delete_user_meta($uid, 'billing_customs_auth');
    delete_user_meta($uid, '_billing_customs_auth');
    delete_user_meta($uid, '_wc_billing/lyf/pccc');
    delete_user_meta($uid, '_wc_shipping/lyf/pccc');
    delete_user_meta($uid, 'billing_lyf/pccc');
    delete_user_meta($uid, 'shipping_lyf/pccc');
    if (!LYF_ALLOW_SAVE_PCCC_TO_USERMETA) {
        delete_user_meta($uid, 'billing_pccc');
        delete_user_meta($uid, '_billing_pccc');
    }
}, 99, 1);

// 관리자 주문 화면 표시 (manage_woocommerce 권한자만 열람 가능)
add_action('woocommerce_admin_order_data_after_billing_address', function ($order) {
    if (!($order instanceof WC_Order) || !current_user_can('manage_woocommerce')) {
        return;
    }
    // lyf-pccc-crypto already renders mask + OTP expiry; do not duplicate.
    if (function_exists('lyf_store_pccc_encrypted')) {
        return;
    }
    $mask = (string) $order->get_meta('_billing_pccc_mask');
    if ($mask === '' && (string) $order->get_meta('_billing_pccc_enc') !== '') {
        $mask = 'P************';
    }
    if ($mask !== '') {
        echo '<p><strong>PCCC:</strong> ' . esc_html($mask) . '</p>';
    }
    if ((string) $order->get_meta('_billing_customs_auth_enc') !== '') {
        $exp = (int) $order->get_meta('_billing_customs_auth_expires');
        echo '<p><strong>' . esc_html(lyf_t('auth_admin_label')) . '</strong> '
            . esc_html($exp ? gmdate('Y-m-d H:i:s', $exp) . ' UTC' : '') . '</p>';
    }
});

// 주문 확인 메일 PCCC 마스킹 표시 (관리자 메일에는 평문 미포함)
add_filter('woocommerce_email_order_meta_fields', function ($fields, $sent_to_admin, $order) {
    if ($sent_to_admin || !($order instanceof WC_Order)) {
        return $fields;
    }
    $target_country = lyf_normalize_country($order->get_shipping_country());
    if ($target_country === '') {
        $target_country = lyf_normalize_country($order->get_billing_country());
    }
    if ($target_country !== 'KR') {
        return $fields;
    }
    $mask = (string) $order->get_meta('_billing_pccc_mask');
    if ($mask !== '') {
        $fields['pccc'] = array(
            'label' => lyf_t('pccc_email_label'),
            'value' => $mask,
        );
    }
    return $fields;
}, 10, 3);

/* ============================================================
 * 3) 평문 통관 정보 자동 파기 (주문 메타 + 레거시 usermeta)
 *    - 일회성 인증번호 기본 30일, PCCC 기본 180일
 *    - P2-3: ONLY terminal/completed orders are cleaned
 *      (completed by date_completed; cancelled/refunded/failed/
 *      trash by date_modified). Open orders (pending / on-hold /
 *      processing / any custom open status) are NEVER cleaned,
 *      however old: their PCCC may still be needed for customs.
 *      The status filter is intersected with the terminal list so
 *      it cannot re-add an open status, and every order's live
 *      status is re-checked before deletion (race guard).
 *    - 배치 반복 + Unix 타임스탬프로 타임존 모호성 제거
 *    - Query/delete failures alert (option + error_log) and
 *      schedule a retry; an empty wc_get_orders() result with a
 *      DB error is a failure, never "nothing to clean".
 * ============================================================ */
if (!function_exists('lyf_customs_cleanup_terminal_statuses')) {
    function lyf_customs_cleanup_terminal_statuses() {
        return array('wc-completed', 'wc-cancelled', 'wc-refunded',
                     'wc-failed', 'wc-trash');
    }
}
if (!function_exists('lyf_customs_cleanup_modified_statuses')) {
    /** Terminal statuses cleaned by date_modified (completed uses
     *  date_completed instead). Filter result is intersected with
     *  the terminal list; an empty intersection falls back to the
     *  defaults + log so retention cannot be silently disabled. */
    function lyf_customs_cleanup_modified_statuses() {
        $defaults = array('wc-cancelled', 'wc-refunded', 'wc-failed', 'wc-trash');
        $filtered = (array) apply_filters('lyf_customs_cleanup_statuses', $defaults);
        $allowed = array_values(array_intersect(
            array_map('strval', $filtered), $defaults));
        if (!$allowed) {
            error_log('[lyf] customs cleanup status filter emptied the terminal list; using defaults.');
            return $defaults;
        }
        return $allowed;
    }
}
if (!function_exists('lyf_schedule_customs_cleanup')) {
    function lyf_schedule_customs_cleanup() {
        if (!wp_next_scheduled('lyf_cleanup_expired_customs_meta')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'lyf_cleanup_expired_customs_meta');
        }
    }
}

register_activation_hook(__FILE__, 'lyf_schedule_customs_cleanup');

add_action('init', function () {
    if (is_admin() || wp_doing_cron()) {
        lyf_schedule_customs_cleanup();
    }
});

register_deactivation_hook(__FILE__, function () {
    $timestamp = wp_next_scheduled('lyf_cleanup_expired_customs_meta');
    if ($timestamp) {
        wp_unschedule_event($timestamp, 'lyf_cleanup_expired_customs_meta');
    }
});

if (!function_exists('lyf_cleanup_expired_customs_meta_run')) {
    function lyf_cleanup_expired_customs_meta_run() {
        global $wpdb;
        $stats = array('deleted' => 0, 'query_failed' => 0,
                       'delete_failed' => 0, 'skipped_open' => 0, 'hit_cap' => 0);
        // 1) 레거시/잔류 usermeta 정리 (P0 방어선)
        $user_keys = array('billing_customs_auth', '_billing_customs_auth',
            '_wc_billing/lyf/pccc', '_wc_shipping/lyf/pccc',
            'billing_lyf/pccc', 'shipping_lyf/pccc');
        if (!LYF_ALLOW_SAVE_PCCC_TO_USERMETA) {
            $user_keys[] = 'billing_pccc';
            $user_keys[] = '_billing_pccc';
        }
        foreach ($user_keys as $u_key) {
            if (isset($wpdb) && is_object($wpdb)) $wpdb->last_error = '';
            delete_metadata('user', 0, $u_key, '', true);
            if (isset($wpdb) && is_object($wpdb) && (string) $wpdb->last_error !== '') {
                $stats['query_failed']++;
                error_log(sprintf('[lyf] customs cleanup usermeta delete failed key=%s: %s',
                    $u_key, (string) $wpdb->last_error));
            }
        }

        if (!function_exists('wc_get_orders')) {
            // P2-3: alert, never silent. Daily cron retries.
            error_log('[lyf] customs cleanup: wc_get_orders missing; retention sweep NOT run.');
            if (function_exists('update_option')) {
                update_option('lyf_customs_cleanup_alert', array(
                    'time' => time(), 'reason' => 'wc_get_orders_missing',
                    'stats' => $stats), false);
            }
            return $stats;
        }

        $rules = array(
            '_billing_customs_auth' => max(1, (int) LYF_CUSTOMS_AUTH_RETENTION_DAYS),
            '_billing_customs_auth_enc' => max(1, (int) LYF_CUSTOMS_AUTH_RETENTION_DAYS),
            '_billing_customs_auth_expires' => max(1, (int) LYF_CUSTOMS_AUTH_RETENTION_DAYS),
            '_billing_pccc'         => max(1, (int) LYF_PCCC_RETENTION_DAYS),
            '_wc_billing/lyf/pccc'  => max(1, (int) LYF_PCCC_RETENTION_DAYS),
            '_wc_shipping/lyf/pccc' => max(1, (int) LYF_PCCC_RETENTION_DAYS),
            '_billing_pccc_enc'     => max(1, (int) LYF_PCCC_RETENTION_DAYS),
            '_billing_pccc_mask'    => max(1, (int) LYF_PCCC_RETENTION_DAYS),
        );
        $terminal_bare = array('completed', 'cancelled', 'refunded', 'failed', 'trash');
        $batch_size = 50;
        $max_loops = 10; // per key/status-batch; cap alerts + retries

        foreach ($rules as $meta_key => $days) {
            $cutoff_ts = time() - ($days * DAY_IN_SECONDS);
            $date_batches = array(
                array(
                    'status'         => array('wc-completed'),
                    'date_completed' => '<=' . $cutoff_ts,
                ),
                array(
                    'status'        => lyf_customs_cleanup_modified_statuses(),
                    'date_modified' => '<=' . $cutoff_ts,
                ),
            );

            foreach ($date_batches as $date_filter) {
                $seen_ids = array();
                for ($i = 0; $i < $max_loops; $i++) {
                    if (isset($wpdb) && is_object($wpdb)) $wpdb->last_error = '';
                    $orders = null;
                    $query_error = '';
                    try {
                        $orders = wc_get_orders(array_merge(array(
                            'type'       => 'shop_order',
                            'limit'      => $batch_size,
                            'exclude'    => $seen_ids,
                            'meta_query' => array(
                                array(
                                    'key'     => $meta_key,
                                    'compare' => 'EXISTS',
                                ),
                            ),
                        ), $date_filter));
                    } catch (Throwable $e) {
                        $query_error = $e->getMessage();
                    }
                    if ($query_error === '' && isset($wpdb) && is_object($wpdb)
                        && (string) $wpdb->last_error !== '') {
                        $query_error = (string) $wpdb->last_error;
                    }
                    if ($query_error !== '' || !is_array($orders)) {
                        // P2-3: failed query != nothing to clean.
                        $stats['query_failed']++;
                        error_log(sprintf('[lyf] customs cleanup query FAILED key=%s status=%s: %s',
                            $meta_key, implode(',', (array) $date_filter['status']),
                            $query_error !== '' ? $query_error : 'non-array result'));
                        break;
                    }
                    if (empty($orders)) {
                        break;
                    }

                    foreach ($orders as $order) {
                        if (!($order instanceof WC_Order)) {
                            $stats['query_failed']++;
                            error_log(sprintf('[lyf] customs cleanup query returned non-order row key=%s', $meta_key));
                            continue;
                        }
                        $seen_ids[] = $order->get_id();
                        // Race guard: re-check live status; open
                        // orders are never cleaned (P2-3).
                        $status = method_exists($order, 'get_status')
                            ? (string) $order->get_status() : '';
                        if (strpos($status, 'wc-') === 0) $status = substr($status, 3);
                        if (!in_array($status, $terminal_bare, true)) {
                            $stats['skipped_open']++;
                            error_log(sprintf('[lyf] customs cleanup SKIPPED non-terminal order=%d status=%s key=%s',
                                $order->get_id(), $status !== '' ? $status : '(unknown)', $meta_key));
                            continue;
                        }
                        $order->delete_meta_data($meta_key);
                        $save_ok = $order->save_meta_data() !== false;
                        // Verify deletion persisted (cache-cleared
                        // reread, duplicate rows included); a
                        // failed save or missing reread is a
                        // failure, not an assumed deletion.
                        if (function_exists('wp_cache_delete')) {
                            wp_cache_delete($order->get_id(), 'post_meta');
                            wp_cache_delete($order->get_id(), 'orders');
                            wp_cache_delete($order->get_id(), 'order_meta');
                        }
                        $fresh = null;
                        try {
                            $fresh = function_exists('wc_get_order')
                                ? wc_get_order($order->get_id()) : null;
                        } catch (Throwable $e) {
                            $fresh = null;
                        }
                        $still_there = true;
                        if ($fresh instanceof WC_Order) {
                            $still_there = function_exists('lyf_order_meta_all_values')
                                ? (bool) lyf_order_meta_all_values($fresh, $meta_key)
                                : ((string) $fresh->get_meta($meta_key) !== '');
                        }
                        if (!$save_ok || $still_there) {
                            $stats['delete_failed']++;
                            error_log(sprintf('[lyf] customs cleanup delete NOT persisted order=%d key=%s save_ok=%s',
                                $order->get_id(), $meta_key, $save_ok ? 'yes' : 'no'));
                        } else {
                            $stats['deleted']++;
                        }
                    }

                    if (count($orders) < $batch_size) {
                        break;
                    }
                    if ($i === $max_loops - 1) {
                        $stats['hit_cap']++;
                    }
                }
            }
        }

        if (function_exists('update_option')) {
            update_option('lyf_customs_cleanup_last',
                array_merge(array('time' => time()), $stats), false);
        }
        if ($stats['query_failed'] > 0 || $stats['delete_failed'] > 0
            || $stats['hit_cap'] > 0) {
            error_log('[lyf] customs cleanup incomplete: ' . json_encode($stats)
                . '; alert recorded, retry scheduled.');
            if (function_exists('update_option')) {
                update_option('lyf_customs_cleanup_alert', array(
                    'time' => time(),
                    'reason' => $stats['query_failed'] > 0 ? 'query_failed'
                        : ($stats['delete_failed'] > 0 ? 'delete_failed' : 'hit_cap'),
                    'stats' => $stats), false);
            }
            if (function_exists('wp_schedule_single_event')) {
                wp_schedule_single_event(time() + HOUR_IN_SECONDS,
                    'lyf_cleanup_expired_customs_meta');
            }
        } elseif (function_exists('delete_option')) {
            delete_option('lyf_customs_cleanup_alert');
        }
        return $stats;
    }
}
add_action('lyf_cleanup_expired_customs_meta', 'lyf_cleanup_expired_customs_meta_run');

/* ============================================================
 * 4) 블록 결제 경고 및 Store API PCCC 강제 검증 (P0 우회 차단)
 * ============================================================ */
add_action('admin_notices', function () {
    if (!current_user_can('manage_woocommerce') || !function_exists('wc_get_page_id') || !function_exists('has_block')) {
        return;
    }
    $checkout_id = wc_get_page_id('checkout');
    if ($checkout_id > 0 && has_block('woocommerce/checkout', $checkout_id)) {
        echo '<div class="notice notice-error"><p><strong>LYF Store Custom:</strong> '
            . esc_html__('현재 결제 페이지에 WooCommerce 블록 결제(woocommerce/checkout)가 사용 중입니다. 클래식 결제 훅(PCCC 입력 UI, 일본 특상법 안내)은 블록 결제에서 실행되지 않으므로 [woocommerce_checkout] 쇼트코드 사용 또는 블록/Store API 연동 통일이 필요합니다.', 'lyf')
            . '</p></div>';
    }
});

add_action('woocommerce_store_api_checkout_update_order_from_request', function ($order, $request) {
    if (!($order instanceof WC_Order)) {
        return;
    }
    // P0-1: whatever happens below (success, non-KR, invalid/missing
    // PCCC, encryption failure), the plaintext additional-field meta
    // WooCommerce already wrote (_wc_billing/lyf/pccc,
    // _wc_shipping/lyf/pccc) is deleted from order + customer and the
    // deletion is persisted before any exception propagates.
    // GPT c8fda98 P1: the finally block CHECKS the cleanup result --
    // checkout may only complete normally when the DB proves no
    // plaintext remains. $lyf_pending_exception lets finally tell
    // "body already failed (checkout already blocked, do not mask
    // that error)" apart from "body succeeded / returned normally".
    $lyf_pending_exception = null;
    try {
    $target_country = lyf_normalize_country($order->get_shipping_country());
    if ($target_country === '') {
        $target_country = lyf_normalize_country($order->get_billing_country());
    }
    if (!lyf_is_valid_country_code($target_country)) {
        // P2-2: empty AND invalid/unknown country (XX etc.) fail
        // closed (finally still purges plaintext + verifies before
        // this propagates); never treated as non-KR.
        if (class_exists('\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException')) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                'lyf_invalid_country',
                'Please select your shipping country. / 배송 국가를 선택해 주세요.',
                400
            );
        }
        throw new Exception('Please select your shipping country.');
    }
    if ($target_country !== 'KR') {
        // GPT 8e483a2 #13: non-KR must clear ALL PCCC fields, incl.
        // encrypted+mask, so a reused draft cannot retain a prior KR PCCC.
        foreach (array('_billing_customs_auth','_billing_customs_auth_enc','_billing_customs_auth_expires','_billing_pccc','_billing_pccc_enc','_billing_pccc_mask') as $k) {
            $order->delete_meta_data($k);
        }
        return;
    }

    // Single Store API entry point: read raw additional-field values first
    // (confirm plugin no longer registers this hook), then validate+encrypt here.
    $raw_pccc = (string) $order->get_meta('_wc_shipping/lyf/pccc');
    if ($raw_pccc === '') {
        $raw_pccc = (string) $order->get_meta('_wc_billing/lyf/pccc');
    }
    if ($raw_pccc === '') {
        $raw_pccc = (string) $order->get_meta('_billing_pccc');
    }
    $raw_pccc = (string) apply_filters('lyf_store_api_pccc_value', $raw_pccc, $order, $request);
    $pccc = lyf_sanitize_pccc($raw_pccc);

    if ($pccc !== '') {
        if (!lyf_is_valid_pccc($pccc)) {
            if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                    'lyf_invalid_pccc',
                    lyf_t('pccc_format_err'),
                    400
                );
            }
            // P1-5 fail-closed: no RouteException class must not mean
            // an invalid PCCC silently creates the order.
            throw new Exception(lyf_t('pccc_format_err'));
        } elseif (!function_exists('lyf_pccc_key') || lyf_pccc_key() === null
            || !function_exists('lyf_store_pccc_encrypted')) {
            // Encryption unavailable: block KR checkout, never mask-only.
            if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                    'lyf_pccc_encryption_unavailable',
                    'PCCC secure storage unavailable. Please try again later.',
                    503
                );
            }
            throw new Exception('PCCC secure storage unavailable.');
        } else {
            $stored = false;
            try {
                $stored = lyf_store_pccc_encrypted($order, $pccc) === true;
            } catch (Throwable $e) {
                $stored = false;
            }
            if (!$stored) {
                $order->delete_meta_data('_billing_pccc');
                $order->delete_meta_data('_billing_pccc_enc');
                $order->delete_meta_data('_billing_pccc_mask');
                if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
                    throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                        'lyf_pccc_encryption_failed',
                        'PCCC secure storage unavailable. Please try again later.',
                        503
                    );
                }
                throw new Exception('PCCC secure storage unavailable.');
            }
        }
    } elseif (LYF_BLOCK_CHECKOUT_REQUIRE_PCCC_META) {
        if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                'lyf_missing_pccc',
                lyf_t('pccc_required_err'),
                400
            );
        }
        // P1-5 fail-closed, same as invalid-format path above.
        throw new Exception(lyf_t('pccc_required_err'));
    }

    $auth = lyf_sanitize_customs_auth($order->get_meta('_billing_customs_auth'));
    if ($auth !== '') {
        $stored = false;
        try {
            $stored = function_exists('lyf_store_customs_auth_encrypted')
                && lyf_store_customs_auth_encrypted($order, $auth) === true;
        } catch (Throwable $e) {
            $stored = false;
        }
        if (!$stored) {
            $order->delete_meta_data('_billing_customs_auth');
            $order->delete_meta_data('_billing_customs_auth_enc');
            $order->delete_meta_data('_billing_customs_auth_expires');
            if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                    'lyf_customs_auth_encryption_failed',
                    'Customs auth secure storage unavailable. Please try again later.',
                    503
                );
            }
            throw new Exception('Customs auth secure storage unavailable.');
        }
    } else {
        $order->delete_meta_data('_billing_customs_auth');
    }
    } catch (Throwable $lyf_body_exception) {
        $lyf_pending_exception = $lyf_body_exception;
        throw $lyf_body_exception;
    } finally {
        // P1-2: purge + DB-verify; failure is flagged/logged and a
        // retry is scheduled inside the verified purge.
        // GPT c8fda98 P1: never ignore that result. Only an explicit
        // true (postmeta/HPOS/usermeta all confirmed clean; a DB
        // verification error returns false, not zero-remaining) lets
        // checkout complete. Anything else -- false, an exception
        // from the cleanup itself, no verifier available -- blocks
        // normal completion with a 503. When the body already threw,
        // checkout is already blocked, so the original error is left
        // unmasked and the cleanup failure is only logged (the
        // verified purge has already flagged the order + scheduled
        // its retry).
        $lyf_cleanup_verified = false;
        try {
            $lyf_cleanup_verified = lyf_purge_store_api_pccc_meta($order) === true;
        } catch (Throwable $lyf_cleanup_exception) {
            error_log(sprintf('[lyf] Store API PCCC cleanup threw order=%d: %s',
                (int) $order->get_id(), $lyf_cleanup_exception->getMessage()));
            $lyf_cleanup_verified = false;
        }
        if (!$lyf_cleanup_verified) {
            error_log(sprintf('[lyf] Store API PCCC plaintext cleanup NOT verified order=%d; %s',
                (int) $order->get_id(),
                $lyf_pending_exception === null
                    ? 'blocking checkout completion (fail-closed)'
                    : 'checkout already blocked by: ' . $lyf_pending_exception->getMessage()));
            if ($lyf_pending_exception === null) {
                if (class_exists('\Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
                    throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                        'lyf_pccc_cleanup_unverified',
                        'PCCC secure storage unavailable. Please try again later.',
                        503
                    );
                }
                throw new Exception('PCCC secure storage unavailable. Please try again later.');
            }
        }
    }
}, 99, 2);

/* ============================================================
 * 5) 결제수단 국가별 표시 (빈 국가 fail-closed 지원 + 필터화)
 * ============================================================ */
add_filter('woocommerce_available_payment_gateways', function ($gateways) {
    if ((is_admin() && !wp_doing_ajax()) || !function_exists('WC') || !WC()->customer) {
        return $gateways;
    }
    $country = lyf_get_shipping_country();
    if ($country === '') {
        return LYF_FAIL_CLOSED_EMPTY_COUNTRY ? array() : $gateways;
    }
    if (!lyf_is_valid_country_code($country)) {
        // P2-2: invalid/unknown country (XX etc.) shows no gateway,
        // regardless of the empty-country constant.
        return array();
    }

    // 실제 게이트웨이 플러그인 설치 후 ID 확인·교체 (또는 lyf_country_gateway_map 필터로 주입)
    $allow = (array) apply_filters('lyf_country_gateway_map', array(
        'KR' => array('useepay', 'dukpay', 'paypal', 'ppcp-gateway', 'ppcp-card-button-gateway'),
        'JP' => array('komoju', 'paypal', 'ppcp-gateway', 'ppcp-card-button-gateway'),
        'US' => array('paypal', 'ppcp-gateway', 'ppcp-card-button-gateway', 'stripe'),
    ));
    if (!isset($allow[$country]) || !is_array($allow[$country])) {
        return array();
    }
    foreach ($gateways as $id => $gw) {
        if (!in_array($id, $allow[$country], true)) {
            unset($gateways[$id]);
        }
    }
    return $gateways;
});

/* ============================================================
 * 6) 무료배송 진행바 [lyf_free_shipping_bar]
 *    배송비 계산과 동일한 lyf_calc_qualifying_subtotal() 사용
 * ============================================================ */
add_shortcode('lyf_free_shipping_bar', function () {
    if (!function_exists('WC') || !WC()->cart) {
        return '';
    }
    $currency = get_woocommerce_currency();
    $thresholds = lyf_free_shipping_thresholds();
    if (!isset($thresholds[$currency])) {
        return '';
    }
    $threshold = (float) $thresholds[$currency];
    $subtotal = lyf_calc_qualifying_subtotal(null);
    $remain = max(0.0, $threshold - $subtotal);

    if ($remain <= 0.0 || $threshold <= 0.0) {
        $pct = 100;
        $msg = esc_html(lyf_t('free_bar_done'));
    } else {
        // 99.6%가 100%로 반올림되어 완료처럼 보이지 않도록 floor + max 99 적용
        $pct = min(99, max(0, (int) floor(($subtotal / $threshold) * 100)));
        $msg = sprintf(esc_html(lyf_t('free_bar_remain')), wp_kses_post(wc_price($remain)));
    }

    return '<div class="lyf-freebar" style="background:#fff;border:1px solid #f0e2c8;border-radius:16px;padding:14px 18px;font-size:14px;color:#2b2118">'
        . $msg
        . '<div role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . (int) $pct . '" style="height:9px;background:#f3e5c4;border-radius:99px;margin-top:8px;overflow:hidden">'
        . '<i style="display:block;height:100%;width:' . (int) $pct . '%;background:linear-gradient(90deg,#f6c453,#e8a020);border-radius:99px"></i>'
        . '</div></div>';
});

/* ============================================================
 * 7) 일본/미국 배송비 조정 (진행바와 동일 할인 후 금액 기준)
 *    - local_pickup 등 제외, flat_rate / free_shipping 만 안전하게 조정
 *    - 과세 배송비의 경우 세금 재계산 (무조건 set_taxes([]) 금지)
 * ============================================================ */
add_filter('woocommerce_package_rates', function ($rates, $package) {
    if (!is_array($rates) || empty($rates)) {
        return $rates;
    }
    $currency = get_woocommerce_currency();
    $thresholds = lyf_free_shipping_thresholds();
    $flat = lyf_free_shipping_flat_rates();
    if (!isset($thresholds[$currency]) || !isset($flat[$currency])) {
        return $rates;
    }

    $apply = (bool) apply_filters('lyf_apply_flat_shipping_override', true, $currency, $package);
    if (!$apply) {
        return $rates;
    }

    $subtotal = lyf_calc_qualifying_subtotal($package);
    $is_free = ($subtotal >= (float) $thresholds[$currency]);
    $target_cost = $is_free ? 0.0 : (float) $flat[$currency];

    $skip_methods = (array) apply_filters('lyf_shipping_skip_methods', array('local_pickup'));
    $override_methods = (array) apply_filters('lyf_shipping_override_methods', array('flat_rate', 'free_shipping'));

    // Free shipping is ONLY the free_shipping method (2027-01-01): never
    // zero-out a flat_rate and call it free. When the threshold is met:
    // keep/synthesise one free_shipping rate and drop flat_rate duplicates;
    // when it is not met: drop free_shipping and price flat_rate normally.
    $has_free_shipping = false;
    $has_flat_rate = false;
    foreach ($rates as $rate) {
        if (!($rate instanceof WC_Shipping_Rate)) continue;
        $mid = method_exists($rate, 'get_method_id') ? (string) $rate->get_method_id() : '';
        if ($mid === 'free_shipping') $has_free_shipping = true;
        if ($mid === 'flat_rate') $has_flat_rate = true;
    }
    if ($is_free && !$has_free_shipping && $has_flat_rate
        && class_exists('WC_Shipping_Rate')) {
        // Zone serves this destination (flat_rate exists) but has no
        // free_shipping method configured: synthesise the free rate so
        // the threshold promise still holds, as free_shipping only.
        $rates['free_shipping:lyf'] = new WC_Shipping_Rate(
            'free_shipping:lyf', lyf_t('free_shipping_label'), 0,
            array(), 'free_shipping');
        $has_free_shipping = true;
    }

    foreach ($rates as $key => $rate) {
        if (!($rate instanceof WC_Shipping_Rate)) {
            continue;
        }
        $method_id = method_exists($rate, 'get_method_id') ? (string) $rate->get_method_id() : '';
        if (in_array($method_id, $skip_methods, true) || !in_array($method_id, $override_methods, true)) {
            continue;
        }
        if (!$is_free && $method_id === 'free_shipping') {
            unset($rates[$key]);
            continue;
        }
        if ($is_free && $method_id === 'flat_rate' && $has_free_shipping) {
            // Duplicate paid-method-at-zero next to real free_shipping.
            unset($rates[$key]);
            continue;
        }

        $old_taxes = method_exists($rate, 'get_taxes') ? (array) $rate->get_taxes() : array();
        if (method_exists($rate, 'set_cost')) {
            $rate->set_cost($method_id === 'free_shipping' ? 0.0 : $target_cost);
        }

        if ($is_free) {
            if (method_exists($rate, 'set_taxes')) {
                $rate->set_taxes(array());
            }
            if ($method_id === 'free_shipping' && method_exists($rate, 'set_label')) {
                $rate->set_label(lyf_t('free_shipping_label'));
            }
        } elseif (!empty($old_taxes) && class_exists('WC_Tax') && wc_tax_enabled()) {
            $tax_rates = WC_Tax::get_shipping_tax_rates();
            $new_taxes = WC_Tax::calc_shipping_tax($target_cost, $tax_rates);
            if (method_exists($rate, 'set_taxes')) {
                $rate->set_taxes($new_taxes);
            }
        }
    }

    return $rates;
}, 20, 2);

/* ============================================================
 * 8) 일본 최종확인 화면 보강 메모 (特定商取引法)
 * ============================================================ */
if (!function_exists('lyf_get_jp_tokushoho_url')) {
    function lyf_get_jp_tokushoho_url() {
        if (defined('LYF_JP_TOKUSHOHO_URL') && LYF_JP_TOKUSHOHO_URL !== '') {
            return (string) LYF_JP_TOKUSHOHO_URL;
        }
        $candidates = array('tokushoho', 'specified-commercial-transactions-act');
        foreach ($candidates as $slug) {
            $page = get_page_by_path($slug);
            if ($page instanceof WP_Post) {
                $page_id = $page->ID;
                if (function_exists('pll_get_post')) {
                    $ja_id = (int) pll_get_post($page_id, 'ja');
                    if ($ja_id > 0) {
                        $page_id = $ja_id;
                    }
                }
                $url = get_permalink($page_id);
                if ($url) {
                    return (string) apply_filters('lyf_jp_tokushoho_url', $url);
                }
            }
        }
        return (string) apply_filters('lyf_jp_tokushoho_url', '');
    }
}

add_action('woocommerce_review_order_before_submit', function () {
    if (lyf_get_shipping_country() !== 'JP') {
        return;
    }
    $tokushoho_url = lyf_get_jp_tokushoho_url();
    $link_label = '特定商取引法に基づく表記';
    $link_html = $tokushoho_url !== ''
        ? '<a href="' . esc_url($tokushoho_url) . '" target="_blank" rel="noopener noreferrer" style="text-decoration:underline;color:#2b2118">' . esc_html($link_label) . '</a>'
        : '「' . esc_html($link_label) . '」';

    echo '<p class="lyf-jp-final" style="font-size:13px;line-height:1.6;color:#5c4c3a">'
        . esc_html('上記の数量・合計金額（税込）・送料をご確認ください。')
        . esc_html('返品条件：不良品は到着後7日以内のご連絡で返金または再送（返品不要）。')
        . esc_html('お客様都合の返品は未開封・未使用に限り7日以内、返送料はお客様負担です。')
        . esc_html('詳しくは')
        . $link_html // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
        . esc_html('をご確認ください。')
        . '</p>';
});
