<?php
/**
 * Plugin Name: LYF Trilingual Stock Sync
 * Description: Keeps KO/EN/JA versions of each product on one shared stock level to prevent overselling.
 */
if (!defined('ABSPATH')) exit;

function lyf_stock_groups() {
    // By product line: [KO, JA, EN]. KO is canonical for the initial sync.
    return array(
        array(10, 31, 32), // Cream Cloud
        array(11, 33, 34), // Mist Blue
        array(12, 35, 36), // Honey Bubble
        array(13, 37, 38), // Soft Touch Mini Set
        array(14, 39, 40), // Yellow Flower Ritual Set
    );
}
function lyf_stock_group_for($product_id) {
    foreach (lyf_stock_groups() as $g) if (in_array((int)$product_id, $g, true)) return $g;
    return null;
}
function lyf_stock_raw($product_id) {
    $v = get_post_meta((int)$product_id, '_stock', true);
    return ($v === '' || $v === null) ? null : (int)$v;
}
function lyf_stock_shared_qty($product_id) {
    $g = lyf_stock_group_for($product_id);
    if (!$g) return lyf_stock_raw($product_id);
    $vals = array();
    foreach ($g as $id) { $v = lyf_stock_raw($id); if ($v !== null) $vals[] = $v; }
    return $vals ? min($vals) : null;
}
function lyf_stock_sync_to($product_id, $qty) {
    static $syncing = false;
    if ($syncing) return;
    $g = lyf_stock_group_for($product_id);
    if (!$g || !function_exists('wc_update_product_stock')) return;
    $qty = max(0, (int)$qty);
    $syncing = true;
    foreach ($g as $id) {
        if (lyf_stock_raw($id) !== $qty) wc_update_product_stock($id, $qty, 'set');
        update_post_meta($id, '_manage_stock', 'yes');
        update_post_meta($id, '_backorders', 'no');
        update_post_meta($id, '_stock_status', $qty > 0 ? 'instock' : 'outofstock');
        if (function_exists('wc_delete_product_transients')) wc_delete_product_transients($id);
    }
    $syncing = false;
}
// Order reduction/restoration and manual edits all funnel through set_stock.
add_action('woocommerce_product_set_stock', function($product) {
    if (!$product || !method_exists($product, 'get_id')) return;
    $id = $product->get_id();
    if (!lyf_stock_group_for($id)) return;
    // Use raw meta (Woo has just written it), not the filtered quantity.
    $qty = lyf_stock_raw($id);
    if ($qty !== null) lyf_stock_sync_to($id, $qty);
}, 20);
// Display/checks use the shared (minimum) level, so a desync can never oversell.
add_filter('woocommerce_product_get_stock_quantity', function($qty, $product) {
    if (!$product || !method_exists($product, 'get_id')) return $qty;
    $shared = lyf_stock_shared_qty($product->get_id());
    return $shared === null ? $qty : $shared;
}, 20, 2);
add_filter('woocommerce_product_is_in_stock', function($in_stock, $product) {
    if (!$product || !method_exists($product, 'get_id')) return $in_stock;
    $shared = lyf_stock_shared_qty($product->get_id());
    return $shared === null ? $in_stock : ($shared > 0);
}, 20, 2);
// Add-to-cart guard counting what is already in the cart for the same line.
add_filter('woocommerce_add_to_cart_validation', function($passed, $product_id, $quantity) {
    $g = lyf_stock_group_for($product_id);
    if (!$g) return $passed;
    $shared = lyf_stock_shared_qty($product_id);
    if ($shared === null) return $passed;
    $in_cart = 0;
    if (function_exists('WC') && WC() && WC()->cart) {
        foreach (WC()->cart->get_cart() as $item) {
            if (in_array((int)$item['product_id'], $g, true)) $in_cart += (int)$item['quantity'];
        }
    }
    if ($in_cart + (int)$quantity > $shared) {
        if (function_exists('wc_add_notice')) wc_add_notice(__('Sorry, there is not enough stock available.', 'woocommerce'), 'error');
        return false;
    }
    return $passed;
}, 20, 3);
// Hourly reconciliation to the minimum level (self-healing if anything desyncs).
add_action('lyf_stock_reconcile', function() {
    foreach (lyf_stock_groups() as $g) {
        $qty = lyf_stock_shared_qty($g[0]);
        if ($qty !== null) lyf_stock_sync_to($g[0], $qty);
    }
});
add_action('init', function() {
    if (!wp_next_scheduled('lyf_stock_reconcile')) wp_schedule_event(time() + 3600, 'hourly', 'lyf_stock_reconcile');
});
