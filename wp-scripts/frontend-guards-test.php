<?php
// Standalone: php wp-scripts/frontend-guards-test.php
// Covers GPT 629e78f #9 (fixed-price frontend-only), #13
// (free-shipping filter keeps local_pickup / other free rates),
// P1-4 (single price source: current 14x3 defaults, option
// completeness, fail-closed on incomplete config, old line excluded),
// P2-12 (DDP/PCCC dedup with nested divs / comment markers), and
// P2-15 (retired migration scripts disabled, deploy rollback
// maintenance hard-stop markers).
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
$GLOBALS['lyf_test_option'] = null; // lyf_fixed_price_ids; null = missing
function get_option($name, $default = false) {
    if ($name === 'lyf_fixed_price_ids') return $GLOBALS['lyf_test_option'];
    return $default;
}
function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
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
$ja = new LyfTestProduct(253); // JA current fixed price 3480
$price_cb = $GLOBALS['lyf_filters']['woocommerce_product_get_price'];
$sale_cb = $GLOBALS['lyf_filters']['woocommerce_product_get_sale_price'];
$html_cb = $GLOBALS['lyf_filters']['woocommerce_get_price_html'];
$GLOBALS['lyf_is_admin'] = false;
check('frontend price fixed', call_user_func($price_cb, '31900', $ja), '3480');
check('frontend sale cleared', call_user_func($sale_cb, '1000', $ja), '');
check('frontend html fixed', call_user_func($html_cb, 'ORIG', $ja), 'PRICE:3480');
$GLOBALS['lyf_is_admin'] = true; $GLOBALS['lyf_ajax'] = false;
check('admin price stored', call_user_func($price_cb, '31900', $ja), '31900');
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
// --- P1-4 single price source (option missing -> current defaults) ---
$GLOBALS['lyf_test_option'] = null;
check('missing option not broken', lyf_fixed_price_config_is_broken(), false);
check('missing option warns', count(lyf_fixed_price_config_problems()) > 0, true);
$cfg = lyf_fixed_price_config();
foreach (array('ko', 'ja', 'en') as $lang) {
    check("default $lang count 14", count($cfg[$lang]['prices']), 14);
}
$seq = function ($lang) use ($cfg) {
    $v = array_values($cfg[$lang]['prices']);
    sort($v, SORT_NUMERIC);
    return array_map('strval', $v);
};
check('ko price sequence', $seq('ko'), array('31900','33900','33900','34900',
    '34900','34900','34900','36900','36900','36900','36900','39900','39900','39900'));
check('ja price sequence', $seq('ja'), array('3480','3580','3580','3780',
    '3780','3780','3780','3880','3880','3880','3880','4180','4180','4180'));
check('en price sequence', $seq('en'), array('21.99','22.99','22.99','23.99',
    '23.99','23.99','23.99','24.99','24.99','24.99','24.99','26.99','26.99','26.99'));
check('ko first id price', lyf_fixed_price_for_product(224)[2], '31900');
check('ko golden-cream id 248 price', lyf_fixed_price_for_product(248)[2], '36900');
check('ko last id price', lyf_fixed_price_for_product(250)[2], '39900');
check('ja last id price', lyf_fixed_price_for_product(279)[2], '4180');
check('en first id price', lyf_fixed_price_for_product(254)[2], '21.99');
check('en last id price', lyf_fixed_price_for_product(280)[2], '26.99');
// Old 5-product line (15 stock-group IDs incl. gift set) excluded;
// post 15 is the shipping page, never a priced product.
foreach (array_merge(lyf_fixed_price_old_line_ids(), array(15)) as $old_id) {
    check("old/page id $old_id has no fixed price",
        lyf_fixed_price_for_product($old_id), null);
}

// --- P1-4 complete option is authoritative, defaults not merged ---
$complete = array();
foreach ($cfg as $lang => $c) $complete[$lang] = $c['prices'];
$complete['ko'][224] = '31000';            // repriced via option
unset($complete['ko'][250]);               // SKU replaced...
$complete['ko'][999] = '39900';            // ...by a rebuilt ID
$GLOBALS['lyf_test_option'] = $complete;
check('complete option not broken', lyf_fixed_price_config_is_broken(), false);
check('complete option no problems', lyf_fixed_price_config_problems(), array());
check('option price wins', lyf_fixed_price_for_product(224)[2], '31000');
check('removed sku not resurrected', lyf_fixed_price_for_product(250), null);
check('rebuilt id priced', lyf_fixed_price_for_product(999)[2], '39900');

// --- P1-4 incomplete/invalid option fails closed ---
$add_cb = $GLOBALS['lyf_filters']['woocommerce_add_to_cart_validation'];
$broken_cases = array();
$incomplete = $complete; unset($incomplete['ko'][999]); // ko back to 13
$broken_cases['incomplete lang'] = $incomplete;
$no_lang = $complete; unset($no_lang['ja']);
$broken_cases['missing lang'] = $no_lang;
$with_old = $complete; unset($with_old['ko'][999]); $with_old['ko'][14] = '59900';
$broken_cases['old gift-set id'] = $with_old;
$dup = $complete; $dup['ja'][224] = '3480'; unset($dup['ja'][253]);
$broken_cases['id in two langs'] = $dup;
$bad_price = $complete; $bad_price['en'][254] = '0';
$broken_cases['zero price'] = $bad_price;
$broken_cases['not an array'] = 'garbage';
$broken_cases['empty array'] = array();
foreach ($broken_cases as $label => $opt) {
    $GLOBALS['lyf_test_option'] = $opt;
    check("broken[$label] flagged", lyf_fixed_price_config_is_broken(), true);
    check("broken[$label] problems listed",
        count(lyf_fixed_price_config_problems()) > 0, true);
    check("broken[$label] frontend price blanked",
        call_user_func($price_cb, '31900', new LyfTestProduct(224)), '');
    check("broken[$label] frontend html blanked",
        call_user_func($html_cb, 'ORIG', new LyfTestProduct(224)), '');
    check("broken[$label] add-to-cart blocked",
        call_user_func($add_cb, true, 224, 1, 0), false);
    $GLOBALS['lyf_is_admin'] = true; $GLOBALS['lyf_ajax'] = false;
    check("broken[$label] admin still sees stored",
        call_user_func($price_cb, '31900', new LyfTestProduct(224)), '31900');
    $GLOBALS['lyf_is_admin'] = false;
}
$GLOBALS['lyf_test_option'] = null;
check('recovered after option removed', lyf_fixed_price_config_is_broken(), false);

// --- P2-12 DDP/PCCC dedup: nested divs, markers, unbalanced ---
$block = '<div id="ddp-pccc-highlight"><div class="inner"><p>안내</p>'
    . '<div>중첩</div></div><p>끝</p></div>';
$deduped = lyf_fix_dedup_ddp_pccc_block('A' . $block . 'B' . $block . 'C');
check('nested-div dedup keeps one whole block', $deduped, 'A' . $block . 'BC');
$marked = '<!-- lyf:ddp-pccc:start --><div><div>x</div></div><!-- lyf:ddp-pccc:end -->';
check('comment-marker dedup', lyf_fix_dedup_ddp_pccc_block($marked . '|' . $marked),
    $marked . '|');
$unbalanced = '<div id="ddp-pccc-highlight"><div>열린 채 끝';
check('unbalanced block left untouched',
    lyf_fix_dedup_ddp_pccc_block($unbalanced), $unbalanced);
check('single block kept', lyf_fix_dedup_ddp_pccc_block('x' . $block . 'y'),
    'x' . $block . 'y');
check('no block unchanged', lyf_fix_dedup_ddp_pccc_block('<div>일반</div>'),
    '<div>일반</div>');
$spans = lyf_fix_ddp_pccc_block_spans($block . $block);
check('span count', count($spans), 2);
check('span covers nested divs', $spans[0][1], strlen($block));

// --- P2-15 retired scripts disabled + deploy rollback hard-stop ---
$root = dirname(__DIR__);
foreach (array('price-fix3-run.sh', 'topbar-49900-run.sh',
               'visual-audit-run.sh') as $script) {
    $src = file_get_contents($root . '/wp-scripts/' . $script);
    check("$script disabled marker", strpos($src, 'DISABLED') !== false, true);
    check("$script exits 1", strpos($src, 'exit 1') !== false, true);
    check("$script has no wp writes",
        preg_match('/\bwp\s+(--path|search-replace|db\s+import)|update_post_meta/', $src), 0);
}
$price_fix3 = file_get_contents($root . '/wp-scripts/price-fix3-run.sh');
check('price-fix3 old price map gone', strpos($price_fix3, '29900'), false);
$deploy = file_get_contents($root . '/deploy-20270101/deploy.sh');
check('deploy rollback hard-stop present',
    substr_count($deploy, 'ROLLBACK STOPPED') >= 2, true);
check('deploy maintenance never || true',
    preg_match('/\.maintenance" \|\| true/', $deploy), 0);

exit($fail ? 1 : 0);
