<?php
/**
 * Plugin Name: LYF Free Shipping Auto-Select
 * Description: When a free shipping rate is available (e.g. cart >= KRW 49,900),
 *              put it first and auto-select it instead of the paid flat rate.
 */
if (!defined('ABSPATH')) { exit; }

// 1) Sort zero-cost rates first so the default (first rate) is free shipping.
add_filter('woocommerce_package_rates', function ($rates, $package) {
    if (!is_array($rates) || count($rates) < 2) { return $rates; }
    $free = array(); $paid = array();
    foreach ($rates as $id => $rate) {
        if ((float) $rate->get_cost() <= 0) { $free[$id] = $rate; } else { $paid[$id] = $rate; }
    }
    return $free ? array_merge($free, $paid) : $rates;
}, 100, 2);

// 2) Force chosen method to the free rate when present, overriding any
//    stale session choice (e.g. flat rate picked before reaching threshold).
add_filter('woocommerce_shipping_chosen_method', function ($chosen, $rates) {
    if (is_array($rates)) {
        foreach ($rates as $id => $rate) {
            if ((float) $rate->get_cost() <= 0) { return $id; }
        }
    }
    return $chosen;
}, 100, 2);
