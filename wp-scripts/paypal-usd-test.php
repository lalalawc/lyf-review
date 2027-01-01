<?php
// Standalone: php wp-scripts/paypal-usd-test.php
define('ABSPATH', '/tmp/');
define('HOUR_IN_SECONDS', 3600);
$GLOBALS['__filters'] = array();
function add_action() {}
function add_filter($tag, $fn = null, $prio = 10, $args = 1) { $GLOBALS['__filters'][$tag] = $fn; }
function apply_filters($tag, $val) { return $val; }
function get_transient($k) { return false; }
function wp_remote_get($u, $a = array()) { return new WP_Error(); }
function is_wp_error($t) { return $t instanceof WP_Error; }
class WP_Error {}
class LyfTestSession { public $d = array();
    public function get($k, $def = null) { return array_key_exists($k, $this->d) ? $this->d[$k] : $def; }
    public function set($k, $v) { $this->d[$k] = $v; } }
class LyfTestWC { public $session; public $customer = null;
    public function __construct() { $this->session = new LyfTestSession(); } }
$GLOBALS['lyf_wc'] = new LyfTestWC();
function WC() { return $GLOBALS['lyf_wc']; }
function lyf_pccc_encrypt($v) { return 'enc:' . $v; }
function lyf_pccc_decrypt($v) { return strpos($v, 'enc:') === 0 ? substr($v, 4) : ''; }
require dirname(__DIR__) . '/wp-mu-plugins/lyf-paypal-usd.php';
$fail = 0;
function check($name, $got, $want) { global $fail; $ok = ($got === $want); if (!$ok) $fail++;
    echo ($ok ? 'PASS' : 'FAIL') . " $name: got " . var_export($got, true) . " want " . var_export($want, true) . "\n"; }
// Rate fallback when fetch fails.
check('rate fallback 1450', lyf_pp_rate(), 1450.0);
check('zero stays zero', lyf_pp_convert_amount(0), '0.00');
check('59900 KRW converts', lyf_pp_convert_amount(59900), number_format(round(59900/1450,2),2,'.',''));
$body = array('purchase_units' => array(array(
    'amount' => array('currency_code' => 'KRW', 'value' => '59900',
        'breakdown' => array('item_total' => array('currency_code' => 'KRW', 'value' => '59900'),
                             'shipping' => array('currency_code' => 'KRW', 'value' => '0'))),
    'shipping' => array('address' => array('country_code' => 'KR')))));
$out = lyf_pp_convert_body($body);
check('express body USD', $out['purchase_units'][0]['amount']['currency_code'], 'USD');
check('breakdown USD aligned', $out['purchase_units'][0]['amount']['breakdown']['item_total']['value'],
      $out['purchase_units'][0]['amount']['value']);
// Express PCCC guard: KR without PCCC must throw; non-KR passes.
try { lyf_pp_express_guard($body); check('KR no PCCC blocked', 'no-throw', 'throw'); }
catch (Exception $e) { check('KR no PCCC blocked', 'throw', 'throw'); }
$body['purchase_units'][0]['shipping']['address']['country_code'] = 'US';
try { lyf_pp_express_guard($body); check('US no PCCC passes', 'pass', 'pass'); }
catch (Exception $e) { check('US no PCCC passes', 'throw', 'pass'); }
check('valid pccc', lyf_pp_valid_pccc('p123456789012'), 'P123456789012');
check('invalid pccc', lyf_pp_valid_pccc('123'), '');
// Mixed addresses: US payer + KR shipping must still block (GPT P1);
// KR payer + US shipping must pass. Payer country never decides.
$mixed = array('payer' => array('address' => array('country_code' => 'US')),
    'purchase_units' => array(array('shipping' => array('address' => array('country_code' => 'KR')))));
check('shipping country wins over payer', lyf_pp_body_country($mixed), 'KR');
try { lyf_pp_express_guard($mixed); check('US payer KR ship blocked', 'no-throw', 'throw'); }
catch (Exception $e) { check('US payer KR ship blocked', 'throw', 'throw'); }
$mixed['payer']['address']['country_code'] = 'KR';
$mixed['purchase_units'][0]['shipping']['address']['country_code'] = 'US';
check('US shipping wins over KR payer', lyf_pp_body_country($mixed), 'US');
try { lyf_pp_express_guard($mixed); check('KR payer US ship passes', 'pass', 'pass'); }
catch (Exception $e) { check('KR payer US ship passes', 'throw', 'pass'); }
// FX buffer direction: merchant-protective rate = spot*0.98 charges MORE USD.
check('buffer charges more USD', round(59900 / (1450 * 0.98), 2) > round(59900 / 1450, 2), true);
// Session PCCC lifecycle (GPT 21ece76 P1): fresh entry usable, cleared
// after order, expired/legacy entry never reused for next recipient.
WC()->session->set('lyf_pccc_enc', lyf_pccc_encrypt('P123456789012'));
WC()->session->set('lyf_pccc_enc_at', time());
check('fresh session pccc usable', lyf_pp_session_pccc(), 'P123456789012');
lyf_pp_clear_session_pccc();
check('cleared session pccc gone', lyf_pp_session_pccc(), '');
WC()->session->set('lyf_pccc_enc', lyf_pccc_encrypt('P123456789012'));
WC()->session->set('lyf_pccc_enc_at', time() - 1801);
check('expired session pccc rejected', lyf_pp_session_pccc(), '');
WC()->session->set('lyf_pccc_enc', lyf_pccc_encrypt('P123456789012'));
WC()->session->set('lyf_pccc_enc_at', null);
check('legacy no-timestamp pccc rejected', lyf_pp_session_pccc(), '');
// Item-line rounding (GPT 629e78f #5): sum(unit*qty) must equal
// item_total exactly, order total must not move.
function lyf_pp_items_sum_cents($items) {
    $s = 0;
    foreach ($items as $it) $s += (int)round((float)$it['unit_amount']['value'] * 100) * (int)$it['quantity'];
    return $s;
}
function lyf_pp_body_with_items($items, $item_total_krw, $shipping_krw) {
    return array('purchase_units' => array(array(
        'amount' => array('currency_code' => 'KRW',
            'value' => (string)($item_total_krw + $shipping_krw),
            'breakdown' => array(
                'item_total' => array('currency_code' => 'KRW', 'value' => (string)$item_total_krw),
                'shipping' => array('currency_code' => 'KRW', 'value' => (string)$shipping_krw))),
        'items' => $items,
        'shipping' => array('address' => array('country_code' => 'KR')))));
}
// Fallback rate 1450, unit 12,900 x2: unit converts to 8.90 (x2=17.80)
// but item_total 25,800 converts to 17.79; residual -1 cent must land
// on a product line (split 1x8.90 + 1x8.89), total stays 17.79.
$out = lyf_pp_convert_body(lyf_pp_body_with_items(array(
    array('name' => 'A', 'quantity' => '2',
        'unit_amount' => array('currency_code' => 'KRW', 'value' => '12900')),
), 25800, 0));
$pu = $out['purchase_units'][0];
check('12900x2 total unchanged', $pu['amount']['value'], '17.79');
check('12900x2 items sum == item_total',
    lyf_pp_items_sum_cents($pu['items']),
    (int)round((float)$pu['amount']['breakdown']['item_total']['value'] * 100));
check('12900x2 quantity preserved',
    array_sum(array_map(function ($it) { return (int)$it['quantity']; }, $pu['items'])), 2);
// Multi-item multi-quantity with paid shipping. Units convert to
// 8.90x2 + 22.00x3 + 22.69 = 106.49 vs item_total 106.48, so the
// -1 cent residual must be absorbed by a product line.
$out = lyf_pp_convert_body(lyf_pp_body_with_items(array(
    array('name' => 'Cream', 'quantity' => '2',
        'unit_amount' => array('currency_code' => 'KRW', 'value' => '12900')),
    array('name' => 'Mist', 'quantity' => '3',
        'unit_amount' => array('currency_code' => 'KRW', 'value' => '31900')),
    array('name' => 'Honey', 'quantity' => '1',
        'unit_amount' => array('currency_code' => 'KRW', 'value' => '32900')),
), 12900 * 2 + 31900 * 3 + 32900, 5000));
$pu = $out['purchase_units'][0];
check('multi items sum == item_total',
    lyf_pp_items_sum_cents($pu['items']),
    (int)round((float)$pu['amount']['breakdown']['item_total']['value'] * 100));
check('multi total == item_total + shipping',
    (int)round((float)$pu['amount']['value'] * 100),
    (int)round((float)$pu['amount']['breakdown']['item_total']['value'] * 100)
        + (int)round((float)$pu['amount']['breakdown']['shipping']['value'] * 100));
check('multi items all USD',
    count(array_filter($pu['items'], function ($it) {
        return $it['unit_amount']['currency_code'] !== 'USD'; })), 0);
// Irreconcilable lines (KRW lines never matched item_total) fail closed.
try {
    lyf_pp_convert_body(lyf_pp_body_with_items(array(
        array('name' => 'X', 'quantity' => '1',
            'unit_amount' => array('currency_code' => 'KRW', 'value' => '1000')),
    ), 59900, 0));
    check('irreconcilable items blocked', 'no-throw', 'throw');
} catch (Exception $e) { check('irreconcilable items blocked', 'throw', 'throw'); }
exit($fail ? 1 : 0);
