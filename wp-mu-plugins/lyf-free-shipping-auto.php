<?php
/**
 * Plugin Name: LYF Free Shipping Auto-Select
 * Description: When a free_shipping rate is available (e.g. cart >= KRW
 *              49,900), put it first and auto-select it instead of the
 *              paid flat rate. ONLY the free_shipping method counts as
 *              free shipping: a zero-cost flat_rate/local_pickup/other
 *              rate is never auto-selected as "free shipping".
 */
if (!defined('ABSPATH')) { exit; }

function lyf_rate_is_free_shipping($rate, $rate_id = '') {
    $method_id = '';
    if (is_object($rate) && method_exists($rate, 'get_method_id')) {
        $method_id = (string) $rate->get_method_id();
    }
    if ($method_id === '' && is_string($rate_id) && $rate_id !== '') {
        $parts = explode(':', $rate_id, 2);
        $method_id = $parts[0];
    }
    return $method_id === 'free_shipping';
}

// 1) Sort free_shipping rates first so the default (first rate) is free
//    shipping. Other zero-cost rates keep their relative order after it.
add_filter('woocommerce_package_rates', function ($rates, $package) {
    if (!is_array($rates) || count($rates) < 2) { return $rates; }
    $free = array(); $rest = array();
    foreach ($rates as $id => $rate) {
        if (lyf_rate_is_free_shipping($rate, $id)) { $free[$id] = $rate; }
        else { $rest[$id] = $rate; }
    }
    // Free shipping reached: drop paid rates entirely so buyers cannot
    // mis-select a paid rate next to the free one (GPT full-repo P2).
    return $free ? $free : $rates;
}, 100, 2);

// 2) Force chosen method to the free_shipping rate when present,
//    overriding any stale session choice (e.g. flat rate picked before
//    reaching the threshold). If the session choice no longer exists in
//    this package (zone/currency changed, method removed), fall back to
//    the first available rate instead of leaving a dangling choice.
add_filter('woocommerce_shipping_chosen_method', function ($chosen, $rates) {
    if (!is_array($rates) || !$rates) { return $chosen; }
    foreach ($rates as $id => $rate) {
        if (lyf_rate_is_free_shipping($rate, $id)) { return $id; }
    }
    if (!isset($rates[$chosen])) {
        $ids = array_keys($rates);
        return $ids[0];
    }
    return $chosen;
}, 100, 2);

// 3) Session cleanup: an emptied cart must not carry its chosen shipping
//    method into the next cart (different language/currency/zone).
add_action('woocommerce_cart_emptied', function () {
    if (function_exists('WC') && WC() && WC()->session) {
        WC()->session->set('chosen_shipping_methods', null);
    }
});
