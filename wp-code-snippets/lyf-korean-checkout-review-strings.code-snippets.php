<?php

/**
 * LYF — Korean checkout & review strings (privacy, CusRev, review form)
 */
// Translate remaining English strings on Korean (and Japanese) storefront pages.
function lyf_lang() {
    if (function_exists('pll_current_language')) {
        $l = pll_current_language('slug');
        if ($l) return $l;
    }
    return 'ko';
}
function lyf_strings($lang) {
    $ko = array(
        'Your email address will not be published.' => '이메일 주소는 공개되지 않습니다.',
        'Required fields are marked %s' => '필수 입력 항목은 %s로 표시됩니다.',
        'Save my name, email, and website in this browser for the next time I comment.' => '다음에 댓글을 남길 때 사용할 수 있도록 이 브라우저에 이름, 이메일, 웹사이트를 저장합니다.',
        'Pay via PayPal.' => 'PayPal로 결제합니다.',
        'Would you like to be invited to review your order? Check here to receive a message from CusRev (an independent reviews service) with a form for collecting your review.' => '주문하신 상품에 대한 리뷰를 남겨 주시겠어요? 체크하시면 독립 리뷰 서비스 CusRev에서 리뷰 작성 양식이 포함된 메시지를 보내드립니다.',
    );
    $ja = array(
        'Your email address will not be published.' => 'メールアドレスは公開されません。',
        'Required fields are marked %s' => '必須項目には %s が表示されます。',
        'Save my name, email, and website in this browser for the next time I comment.' => '次回コメントする際に使用できるよう、このブラウザに名前、メールアドレス、ウェブサイトを保存します。',
        'Pay via PayPal.' => 'PayPalで支払います。',
        'Would you like to be invited to review your order? Check here to receive a message from CusRev (an independent reviews service) with a form for collecting your review.' => 'ご注文のレビューをお願いできますか？チェックすると、独立レビューサービス CusRev からレビュー投稿フォーム付きのメッセージが届きます。',
    );
    if ($lang === 'ko') return $ko;
    if ($lang === 'ja') return $ja;
    return array();
}
add_filter('gettext', function ($translated, $text, $domain) {
    if (is_admin()) return $translated;
    $map = lyf_strings(lyf_lang());
    return isset($map[$text]) ? $map[$text] : $translated;
}, 20, 3);
add_filter('gettext_with_context', function ($translated, $text, $context, $domain) {
    if (is_admin()) return $translated;
    $map = lyf_strings(lyf_lang());
    return isset($map[$text]) ? $map[$text] : $translated;
}, 20, 4);
add_filter('woocommerce_get_privacy_policy_text', function ($text, $type = 'checkout') {
    if (is_admin()) return $text;
    $lang = lyf_lang();
    if ($lang !== 'ko' && $lang !== 'ja') return $text;
    $href = home_url('/privacy-policy/');
    if (preg_match('/href=["\']([^"\']+)["\']/', $text, $m)) $href = $m[1];
    if ($lang === 'ko') {
        return '개인정보는 주문 처리, 웹사이트 이용 지원 및 <a href="' . esc_url($href) . '" class="woocommerce-privacy-policy-link" target="_blank">개인정보처리방침</a>에 설명된 기타 목적으로 사용됩니다.';
    }
    return '個人情報は、注文処理、ウェブサイトの利用サポート、および<a href="' . esc_url($href) . '" class="woocommerce-privacy-policy-link" target="_blank">プライバシーポリシー</a>に記載されたその他の目的に使用されます。';
}, 20, 2);
$lyf_cusrev = function ($value) {
    if (is_admin() || !is_string($value)) return $value;
    $map = lyf_strings(lyf_lang());
    foreach ($map as $en => $tr) {
        if (strpos($value, 'CusRev') !== false && strpos($en, 'CusRev') !== false) return $tr;
    }
    return $value;
};
foreach (array('ivole_customer_consent_text', 'ivole_opt_in_checkbox_text', 'cr_customer_consent_text', 'ivole_customer_consent_checkbox_text') as $opt) {
    add_filter('option_' . $opt, $lyf_cusrev, 20);
}
add_filter('woocommerce_gateway_description', function ($desc, $id = '') {
    if (is_admin()) return $desc;
    $map = lyf_strings(lyf_lang());
    return isset($map[trim($desc)]) ? $map[trim($desc)] : $desc;
}, 20, 2);
add_action('template_redirect', function () {
    if (is_admin() || wp_doing_ajax()) return;
    $map = lyf_strings(lyf_lang());
    if (!$map) return;
    if (!function_exists('is_checkout') || (!is_checkout() && !is_product() && !is_cart())) return;
    ob_start(function ($html) use ($map) {
        return str_replace(array_keys($map), array_values($map), $html);
    });
}, 1);
add_action('template_redirect', function () {
    if (is_admin() || wp_doing_ajax()) return;
    $lang = lyf_lang();
    if ($lang !== 'ko' && $lang !== 'ja') return;
    $en = 'Would you like to be invited to review your order? Check here to receive a message from CusRev (an independent reviews service) with a review form.';
    $tr = ($lang === 'ko')
        ? '주문하신 상품에 대한 리뷰를 남겨 주시겠어요? 체크하시면 독립 리뷰 서비스 CusRev에서 리뷰 작성 양식이 포함된 메시지를 보내드립니다.'
        : 'ご注文のレビューをお願いできますか？チェックすると、独立レビューサービス CusRev からレビュー投稿フォーム付きのメッセージが届きます。';
    $pay = ($lang === 'ko') ? 'PayPal로 결제합니다.' : 'PayPalで支払います。';
    ob_start(function ($html) use ($en, $tr, $pay) {
        $html = str_replace($en, $tr, $html);
        $html = str_replace('Pay via PayPal.', $pay, $html);
        return $html;
    });
}, 2);
add_filter('woocommerce_gateway_description', function ($desc, $id = '') {
    if (is_admin() && !wp_doing_ajax()) return $desc;
    $map = lyf_strings(lyf_lang());
    return isset($map[trim($desc)]) ? $map[trim($desc)] : $desc;
}, 30, 2);
add_filter('woocommerce_get_privacy_policy_text', function ($text, $type = 'checkout') {
    if (is_admin() && !wp_doing_ajax()) return $text;
    $lang = lyf_lang();
    if ($lang !== 'ko' && $lang !== 'ja') return $text;
    $href = home_url('/privacy-policy/');
    if (preg_match('/href=["\']([^"\']+)["\']/', $text, $m)) $href = $m[1];
    if ($lang === 'ko') return '개인정보는 주문 처리, 웹사이트 이용 지원 및 <a href="' . esc_url($href) . '" class="woocommerce-privacy-policy-link" target="_blank">개인정보처리방침</a>에 설명된 기타 목적으로 사용됩니다.';
    return '個人情報は、注文処理、ウェブサイトの利用サポート、および<a href="' . esc_url($href) . '" class="woocommerce-privacy-policy-link" target="_blank">プライバシーポリシー</a>に記載されたその他の目的に使用されます。';
}, 30, 2);
foreach (array('ivole_customer_consent_text', 'ivole_opt_in_checkbox_text', 'cr_customer_consent_text', 'ivole_customer_consent_checkbox_text') as $opt) {
    add_filter('option_' . $opt, function ($value) {
        if ((is_admin() && !wp_doing_ajax()) || !is_string($value)) return $value;
        if (strpos($value, 'CusRev') === false) return $value;
        $lang = lyf_lang();
        if ($lang === 'ko') return '주문하신 상품에 대한 리뷰를 남겨 주시겠어요? 체크하시면 독립 리뷰 서비스 CusRev에서 리뷰 작성 양식이 포함된 메시지를 보내드립니다.';
        if ($lang === 'ja') return 'ご注文のレビューをお願いできますか？チェックすると、独立レビューサービス CusRev からレビュー投稿フォーム付きのメッセージが届きます。';
        return $value;
    }, 30);
}
