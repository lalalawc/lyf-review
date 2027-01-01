<?php
// Standalone: php wp-scripts/frontend-guards-test.php
// Covers GPT 629e78f #9 (fixed-price frontend-only) and #13
// (free-shipping filter keeps local_pickup / other free rates).
define('ABSPATH', '/tmp/');
$GLOBALS['lyf_filters'] = array();
$GLOBALS['lyf_is_admin'] = false;
$GLOBALS['lyf_ajax'] = false;
$GLOBALS['lyf_cron'] = false;
$GLOBALS['lyf_referer'] = '';
function add_action($hook, $cb = null) {}
function add_filter($tag, $fn = null, $prio = 10, $args = 1) { $GLOBALS['lyf_filters'][$tag] = $fn; }
function add_shortcode($tag, $fn = null) {}
function apply_filters($tag, $val) { return $val; }
function is_admin() { return $GLOBALS['lyf_is_admin']; }
function wp_doing_ajax() { return $GLOBALS['lyf_ajax']; }
function wp_doing_cron() { return $GLOBALS['lyf_cron']; }
function wp_get_referer() { return $GLOBALS['lyf_referer']; }
function sanitize_text_field($v) { return is_string($v) ? trim($v) : $v; }
function wp_unslash($v) { return $v; }
function wc_price($amount, $args = array()) { return 'PRICE:' . $amount; }
require dirname(__DIR__) . '/wp-mu-plugins/lyf-fix-20261227.php';
require dirname(__DIR__) . '/wp-mu-plugins/lyf-free-shipping-auto.php';
$fail = 0;
function check($name, $got, $want) { global $fail; $ok = ($got === $want); if (!$ok) $fail++;
    echo ($ok ? 'PASS' : 'FAIL') . " $name: got " . var_export($got, true)
        . " want " . var_export($want, true) . "\n"; }

// --- #9 context matrix ---
check('frontend page', lyf_fixed_price_is_frontend(array()), true);
check('admin screen', lyf_fixed_price_is_frontend(array('is_admin' => true, 'ajax' => false)), false);
check('cron', lyf_fixed_price_is_frontend(array('cron' => true)), false);
check('cli', lyf_fixed_price_is_frontend(array('cli' => true)), false);
check('store api checkout', lyf_fixed_price_is_frontend(
    array('is_rest' => true, 'rest_route' => '/wc/store/v1/checkout')), true);
check('store api cart', lyf_fixed_price_is_frontend(
    array('is_rest' => true, 'rest_route' => '/wc/store/v1/cart')), true);
check('wc v3 api', lyf_fixed_price_is_frontend(
    array('is_rest' => true, 'rest_route' => '/wc/v3/products')), false);
check('wp v2 api', lyf_fixed_price_is_frontend(
    array('is_rest' => true, 'rest_route' => '/wp/v2/posts')), false);
check('rest unknown route', lyf_fixed_price_is_frontend(
    array('is_rest' => true, 'rest_route' => '')), false);
check('admin ajax from wp-admin', lyf_fixed_price_is_frontend(array(
    'is_admin' => true, 'ajax' => true, 'action' => 'woocommerce_add_order_item',
    'referer' => 'https://example.com/wp-admin/post.php?post=1')), false);
check('frontend ajax lyf', lyf_fixed_price_is_frontend(array(
    'is_admin' => true, 'ajax' => true, 'action' => 'lyf_cart_qty',
    'referer' => 'https://example.com/cart/')), true);
check('frontend ajax no referer lyf', lyf_fixed_price_is_frontend(array(
    'is_admin' => true, 'ajax' => true, 'action' => 'lyf_save_pccc',
    'referer' => '')), true);
check('admin ajax no referer unknown', lyf_fixed_price_is_frontend(array(
    'is_admin' => true, 'ajax' => true, 'action' => 'woocommerce_add_order_item',
    'referer' => '')), false);

// --- #9 price filters follow the guard ---
class LyfTestProduct { private $id; public function __construct($id) { $this->id = $id; }
    public function get_id() { return $this->id; } }
$ja = new LyfTestProduct(31); // JA fixed price 1490
$price_cb = $GLOBALS['lyf_filters']['woocommerce_product_get_price'];
$sale_cb = $GLOBALS['lyf_filters']['woocommerce_product_get_sale_price'];
$html_cb = $GLOBALS['lyf_filters']['woocommerce_get_price_html'];
$GLOBALS['lyf_is_admin'] = false;
check('frontend price fixed', call_user_func($price_cb, '29900', $ja), '1490');
check('frontend sale cleared', call_user_func($sale_cb, '1000', $ja), '');
check('frontend html fixed', call_user_func($html_cb, 'ORIG', $ja), 'PRICE:1490');
$GLOBALS['lyf_is_admin'] = true; $GLOBALS['lyf_ajax'] = false;
check('admin price stored', call_user_func($price_cb, '29900', $ja), '29900');
check('admin sale stored', call_user_func($sale_cb, '1000', $ja), '1000');
check('admin html stored', call_user_func($html_cb, 'ORIG', $ja), 'ORIG');
$GLOBALS['lyf_is_admin'] = false;

// --- #13 free shipping keeps pickup / other free, drops paid ---
class LyfTestRate { private $m; private $c;
    public function __construct($m, $c) { $this->m = $m; $this->c = $c; }
    public function get_method_id() { return $this->m; }
    public function get_cost() { return $this->c; }
    public function get_taxes() { return array(); } }
$rates_cb = $GLOBALS['lyf_filters']['woocommerce_package_rates'];
$chosen_cb = $GLOBALS['lyf_filters']['woocommerce_shipping_chosen_method'];
$rates = array(
    'flat_rate:1' => new LyfTestRate('flat_rate', 5000),
    'free_shipping:2' => new LyfTestRate('free_shipping', 0),
    'local_pickup:3' => new LyfTestRate('local_pickup', 0),
    'flat_rate:4' => new LyfTestRate('flat_rate', 0),
);
$out = call_user_func($rates_cb, $rates, array());
check('paid dropped, free+pickup kept', array_keys($out),
    array('free_shipping:2', 'local_pickup:3', 'flat_rate:4'));
check('chosen pickup respected', call_user_func($chosen_cb, 'local_pickup:3', $out), 'local_pickup:3');
check('chosen paid forced to free', call_user_func($chosen_cb, 'flat_rate:1', $rates), 'free_shipping:2');
check('chosen stale forced to free', call_user_func($chosen_cb, 'gone:9', $out), 'free_shipping:2');
// No free_shipping: nothing dropped, pickup+paid both stay.
$rates2 = array(
    'flat_rate:1' => new LyfTestRate('flat_rate', 5000),
    'local_pickup:3' => new LyfTestRate('local_pickup', 0),
);
check('no free shipping keeps all', array_keys(call_user_func($rates_cb, $rates2, array())),
    array('flat_rate:1', 'local_pickup:3'));
check('no free shipping chosen kept', call_user_func($chosen_cb, 'flat_rate:1', $rates2), 'flat_rate:1');
exit($fail ? 1 : 0);
