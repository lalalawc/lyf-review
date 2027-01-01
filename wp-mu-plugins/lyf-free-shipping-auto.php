<?php
/**
 * Plugin Name: LYF Free Shipping Auto-Select
 * Description: When a free_shipping rate is available (e.g. cart >= KRW
 *              49,900), put it first and auto-select it instead of the
 *              paid flat rate. ONLY the free_shipping method counts as
 *              free shipping for auto-selection: a zero-cost
 *              flat_rate/local_pickup/other rate is never auto-selected
 *              as "free shipping" -- but it is also never REMOVED
 *              (GPT 629e78f #13): local pickup and other genuinely free
 *              options stay available next to free shipping, only paid
 *              rates are dropped so buyers cannot mis-select one.
 */
if (!defined('ABSPATH')) { exit; }

function lyf_rate_method_id($rate, $rate_id = '') {
    $method_id = '';
    if (is_object($rate) && method_exists($rate, 'get_method_id')) {
        $method_id = (string) $rate->get_method_id();
    }
    if ($method_id === '' && is_string($rate_id) && $rate_id !== '') {
        $parts = explode(':', $rate_id, 2);
        $method_id = $parts[0];
    }
    return $method_id;
}
function lyf_rate_is_free_shipping($rate, $rate_id = '') {
    return lyf_rate_method_id($rate, $rate_id) === 'free_shipping';
}
/** Total the buyer would pay for this rate (cost + shipping taxes),
 *  or null when the rate object does not expose a cost. */
function lyf_rate_total_cost($rate) {
    $cost = null;
    if (is_object($rate) && method_exists($rate, 'get_cost')) {
        $cost = $rate->get_cost();
    } elseif (is_object($rate) && isset($rate->cost)) {
        $cost = $rate->cost;
    }
    if ($cost === null || !is_numeric($cost)) return null;
    $total = (float) $cost;
    $taxes = null;
    if (is_object($rate) && method_exists($rate, 'get_taxes')) {
        $taxes = $rate->get_taxes();
    } elseif (is_object($rate) && isset($rate->taxes)) {
        $taxes = $rate->taxes;
    }
    if (is_array($taxes)) {
        foreach ($taxes as $t) if (is_numeric($t)) $total += (float) $t;
    }
    return $total;
}
/** Keepable next to free shipping: free_shipping itself, local_pickup,
 *  and any other zero-cost rate. Unknown cost is kept (never drop a
 *  rate we cannot prove is paid). */
function lyf_rate_keep_with_free_shipping($rate, $rate_id = '') {
    if (lyf_rate_is_free_shipping($rate, $rate_id)) return true;
    if (lyf_rate_method_id($rate, $rate_id) === 'local_pickup') return true;
    $total = lyf_rate_total_cost($rate);
    return $total === null || $total <= 0;
}

// 1) Sort free_shipping rates first so the default (first rate) is free
//    shipping. When free shipping is reached, drop ONLY paid rates;
//    local_pickup and other free rates keep their relative order after it.
add_filter('woocommerce_package_rates', function ($rates, $package) {
    if (!is_array($rates) || count($rates) < 2) { return $rates; }
    $free = array(); $keep = array(); $has_free_shipping = false;
    foreach ($rates as $id => $rate) {
        if (lyf_rate_is_free_shipping($rate, $id)) {
            $free[$id] = $rate; $has_free_shipping = true;
        } elseif (lyf_rate_keep_with_free_shipping($rate, $id)) {
            $keep[$id] = $rate;
        }
        // Paid rates are dropped only when free shipping exists.
    }
    if (!$has_free_shipping) return $rates;
    return $free + $keep;
}, 100, 2);

// 2) Force chosen method to the free_shipping rate when present and the
//    current choice is a paid/stale rate, overriding e.g. a flat rate
//    picked before reaching the threshold. A deliberate free choice
//    (local_pickup or another zero-cost rate) is respected, never
//    overridden to free_shipping. If the session choice no longer
//    exists in this package, fall back to the first available rate.
add_filter('woocommerce_shipping_chosen_method', function ($chosen, $rates) {
    if (!is_array($rates) || !$rates) { return $chosen; }
    $free_id = null;
    foreach ($rates as $id => $rate) {
        if (lyf_rate_is_free_shipping($rate, $id)) { $free_id = $id; break; }
    }
    if ($free_id !== null) {
        if (isset($rates[$chosen])
            && lyf_rate_keep_with_free_shipping($rates[$chosen], $chosen)) {
            return $chosen;
        }
        return $free_id;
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
