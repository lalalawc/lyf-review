<?php
// Standalone: php wp-scripts/paypal-usd-test.php
define('ABSPATH', '/tmp/');
define('HOUR_IN_SECONDS', 3600);
$GLOBALS['__filters'] = array();
function add_action() {}
function add_filter($tag, $fn = null, $prio = 10, $args = 1) { $GLOBALS['__filters'][$tag][] = array($fn, $prio); }
function apply_filters($tag, $val) { return $val; }
function get_transient($k) { return false; }
$GLOBALS['lyf_pp_opts'] = array('lyf_pp_rate_meta' => array(
    'rate' => 1450.0, 'source' => 'test', 'updated' => time()));
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['lyf_pp_opts']) ? $GLOBALS['lyf_pp_opts'][$k] : $d; }
function update_option($k, $v, $a = null) { $GLOBALS['lyf_pp_opts'][$k] = $v; return true; }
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
$GLOBALS['lyf_reserve_calls'] = 0; $GLOBALS['lyf_reserve_ok'] = true;
function lyf_stock_reserve_cart($mode = 'new') { $GLOBALS['lyf_reserve_calls']++; $GLOBALS['lyf_reserve_mode'] = $mode; return $GLOBALS['lyf_reserve_ok']; }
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

// --- Capture ingestion (GPT 3dbd1f7 P1-3/P2-3): currency must be
// explicit USD everywhere; unknown currency stays unverified. ---
class LyfTestOrder {
    public $meta = array(); public $id; public $txn = '';
    public function __construct($id) { $this->id = $id; }
    public function get_id() { return $this->id; }
    public function get_meta($k) { return isset($this->meta[$k]) ? $this->meta[$k] : ''; }
    public function update_meta_data($k, $v) { $this->meta[$k] = $v; }
    public function add_order_note($n) {}
    public function save() {}
    public function get_transaction_id() { return $this->txn; }
    public $method = 'ppcp-gateway';
    public function get_currency() { return 'KRW'; }
    public function get_payment_method() { return $this->method; }
}
$GLOBALS['lyf_orders'] = array();
function wc_get_order($id) {
    return isset($GLOBALS['lyf_orders'][$id]) ? $GLOBALS['lyf_orders'][$id] : null;
}
function lyf_cap_body($caps, $custom = '9001') {
    return json_encode(array('id' => 'PPORDER1', 'purchase_units' => array(array(
        'custom_id' => $custom,
        'payments' => array('captures' => $caps)))));
}
$cap = lyf_pp_parse_capture_response(lyf_cap_body(array(array(
    'id' => 'CAP1', 'status' => 'COMPLETED',
    'amount' => array('currency_code' => 'USD', 'value' => '41.30')))));
check('capture USD parsed', $cap['amount'], '41.30');
check('capture id parsed', $cap['capture_id'], 'CAP1');
check('capture custom_id parsed', $cap['custom_id'], '9001');
// Multiple completed captures sum; pending/voided never count.
$cap = lyf_pp_parse_capture_response(lyf_cap_body(array(
    array('id' => 'CAP1', 'status' => 'COMPLETED',
          'amount' => array('currency_code' => 'USD', 'value' => '10.00')),
    array('id' => 'CAP2', 'status' => 'COMPLETED',
          'amount' => array('currency_code' => 'USD', 'value' => '5.25')),
    array('id' => 'CAP3', 'status' => 'PENDING',
          'amount' => array('currency_code' => 'USD', 'value' => '99.00')))));
check('captures summed, pending ignored', $cap['amount'], '15.25');
check('capture KRW rejected', lyf_pp_parse_capture_response(lyf_cap_body(array(array(
    'id' => 'CAP1', 'status' => 'COMPLETED',
    'amount' => array('currency_code' => 'KRW', 'value' => '59900'))))), null);
check('capture no currency rejected', lyf_pp_parse_capture_response(lyf_cap_body(array(array(
    'id' => 'CAP1', 'status' => 'COMPLETED',
    'amount' => array('value' => '41.30'))))), null);
check('capture no id rejected', lyf_pp_parse_capture_response(lyf_cap_body(array(array(
    'status' => 'COMPLETED',
    'amount' => array('currency_code' => 'USD', 'value' => '41.30'))))), null);
check('capture garbage body rejected', lyf_pp_parse_capture_response('not json'), null);
// Record: verified only with USD + txn; idempotent same, conflict kept.
$o = new LyfTestOrder(9001); $GLOBALS['lyf_orders'][9001] = $o;
check('record capture ok', lyf_pp_record_capture($o, array(
    'amount' => '41.30', 'currency' => 'USD', 'capture_id' => 'CAP1')), true);
check('recorded charged USD', $o->get_meta('_lyf_paypal_charged_amount_usd'), '41.30');
check('record same capture idempotent', lyf_pp_record_capture($o, array(
    'amount' => '41.30', 'currency' => 'USD', 'capture_id' => 'CAP1')), true);
// GPT 65c2e91 P2-5: partial captures accumulate by capture id;
// same id with different amount conflicts; structured meta stored.
check('partial capture accumulates', lyf_pp_record_capture($o, array(
    'amount' => '10.00', 'currency' => 'USD', 'capture_id' => 'CAP2',
    'paypal_order_id' => 'PPORDER1')), true);
check('accumulated charged USD', $o->get_meta('_lyf_paypal_charged_amount_usd'), '51.30');
check('capture ids structured', $o->get_meta('_lyf_paypal_capture_ids'), array('CAP1','CAP2'));
check('paypal order id structured', $o->get_meta('_lyf_paypal_order_id'), 'PPORDER1');
check('same capture id diff amount refused', lyf_pp_record_capture($o, array(
    'amount' => '99.99', 'currency' => 'USD', 'capture_id' => 'CAP1')), false);
check('conflict keeps recorded amount', $o->get_meta('_lyf_paypal_charged_amount_usd'), '51.30');
check('paypal order id mismatch refused', lyf_pp_record_capture($o, array(
    'amount' => '1.00', 'currency' => 'USD', 'capture_id' => 'CAP3',
    'paypal_order_id' => 'OTHERORDER')), false);
$o_bad = new LyfTestOrder(9004); $o_bad->method = 'cod';
$GLOBALS['lyf_orders'][9004] = $o_bad;
check('non-paypal method refused', lyf_pp_record_capture($o_bad, array(
    'amount' => '41.30', 'currency' => 'USD', 'capture_id' => 'CAP1')), false);
$o2 = new LyfTestOrder(9002); $GLOBALS['lyf_orders'][9002] = $o2;
check('record KRW refused', lyf_pp_record_capture($o2, array(
    'amount' => '59900', 'currency' => 'KRW', 'capture_id' => 'CAP1')), false);
check('record no currency refused', lyf_pp_record_capture($o2, array(
    'amount' => '41.30', 'capture_id' => 'CAP1')), false);
check('record no txn refused', lyf_pp_record_capture($o2, array(
    'amount' => '41.30', 'currency' => 'USD', 'capture_id' => '')), false);
check('refused records leave charged empty', $o2->get_meta('_lyf_paypal_charged_amount_usd'), '');
// Fee/payout meta: explicit USD on BOTH sides or nothing (P1-3).
$o3 = new LyfTestOrder(9003); $o3->txn = 'TXN3';
$o3->meta['_ppcp_paypal_fees'] = array('value' => '1.30', 'currency_code' => 'USD');
$o3->meta['_ppcp_paypal_payout'] = array('value' => '40.00', 'currency_code' => 'USD');
$fee = lyf_pp_capture_from_fee_meta($o3);
check('fee+payout USD gross', $fee['amount'], '41.30');
$o3->meta['_ppcp_paypal_fees'] = '1.30'; // scalar: no currency proof
check('scalar fee rejected', lyf_pp_capture_from_fee_meta($o3), null);
$o3->meta['_ppcp_paypal_fees'] = array('value' => '1.30'); // no currency field
check('fee without currency rejected', lyf_pp_capture_from_fee_meta($o3), null);
$o3->meta['_ppcp_paypal_fees'] = array('value' => '1.30', 'currency_code' => 'USD');
$o3->meta['_ppcp_paypal_payout'] = '40.00'; // scalar payout
check('scalar payout rejected', lyf_pp_capture_from_fee_meta($o3), null);
$o3->meta['_ppcp_paypal_payout'] = array('value' => '58000', 'currency_code' => 'KRW');
check('KRW payout rejected', lyf_pp_capture_from_fee_meta($o3), null);
unset($o3->meta['_ppcp_paypal_payout']);
check('missing payout rejected', lyf_pp_capture_from_fee_meta($o3), null);
// Passport credential (P1-2) in WP express guard validator.
check('passport accepted', lyf_pp_valid_pccc('m12345678'), 'M12345678');
check('short junk rejected', lyf_pp_valid_pccc('ABC12'), '');
check('letters-only rejected', lyf_pp_valid_pccc('ABCDEFGH'), '');

// Express stock reservation (GPT b5634805 P1-1): guard must reserve
// before PayPal order creation; insufficient stock throws; a PCCC
// rejection must NOT reserve (no 15-min block left behind).
$us = array('purchase_units' => array(array('shipping' => array('address' => array('country_code' => 'US')))));
$GLOBALS['lyf_reserve_calls'] = 0; $GLOBALS['lyf_reserve_ok'] = true;
try { lyf_pp_express_guard($us); check('express reserve called', $GLOBALS['lyf_reserve_calls'], 1); }
catch (Exception $e) { check('express reserve called', 'throw', 1); }
$GLOBALS['lyf_reserve_ok'] = false;
try { lyf_pp_express_guard($us); check('express insufficient stock blocked', 'no-throw', 'throw'); }
catch (Exception $e) { check('express insufficient stock blocked', 'throw', 'throw'); }
$GLOBALS['lyf_reserve_ok'] = true; $GLOBALS['lyf_reserve_calls'] = 0;
$kr = array('purchase_units' => array(array('shipping' => array('address' => array('country_code' => 'KR')))));
try { lyf_pp_express_guard($kr); check('KR no PCCC blocked before reserve', 'no-throw', 'throw'); }
catch (Exception $e) { check('KR no PCCC blocked before reserve', 'throw', 'throw'); }
check('PCCC rejection left no reservation', $GLOBALS['lyf_reserve_calls'], 0);

// PATCH country parsing (GPT aa86352 P1-1): scalar country_code value,
// array value, unknown/missing country must never fall back to the WC
// customer country and skip the PCCC check.
class LyfTestCustomer {
    public $ship = ''; public $bill = '';
    public function get_shipping_country() { return $this->ship; }
    public function get_billing_country() { return $this->bill; }
}
WC()->customer = new LyfTestCustomer();
WC()->customer->ship = 'US'; WC()->customer->bill = 'US';
lyf_pp_clear_session_pccc();
$patch_kr = array(array('op' => 'replace',
    'path' => '/purchase_units/@reference_id==default/shipping/address/country_code',
    'value' => 'KR'));
check('patch scalar KR parsed', lyf_pp_body_country($patch_kr), 'KR');
try { lyf_pp_express_guard_patch($patch_kr); check('patch scalar KR blocked (US customer)', 'no-throw', 'throw'); }
catch (Exception $e) { check('patch scalar KR blocked (US customer)', 'throw', 'throw'); }
$patch_us = $patch_kr; $patch_us[0]['value'] = 'US';
check('patch scalar US parsed', lyf_pp_body_country($patch_us), 'US');
$GLOBALS['lyf_reserve_calls'] = 0;
try { lyf_pp_express_guard_patch($patch_us); check('patch scalar US passes', 'pass', 'pass'); }
catch (Exception $e) { check('patch scalar US passes', 'throw', 'pass'); }
check('patch guard reserves in reuse mode', $GLOBALS['lyf_reserve_mode'], 'reuse');
$patch_arr = array(array('op' => 'replace',
    'path' => '/purchase_units/@reference_id==default/shipping',
    'value' => array('address' => array('country_code' => 'KR'))));
check('patch array KR parsed', lyf_pp_body_country($patch_arr), 'KR');
try { lyf_pp_express_guard_patch($patch_arr); check('patch array KR blocked', 'no-throw', 'throw'); }
catch (Exception $e) { check('patch array KR blocked', 'throw', 'throw'); }
$patch_unknown = $patch_kr; $patch_unknown[0]['value'] = 'Korea';
check('patch invalid country UNKNOWN', lyf_pp_body_country($patch_unknown), 'UNKNOWN');
try { lyf_pp_express_guard_patch($patch_unknown); check('patch unknown country fail-safe blocked', 'no-throw', 'throw'); }
catch (Exception $e) { check('patch unknown country fail-safe blocked', 'throw', 'throw'); }
$patch_missing = array(array('op' => 'replace',
    'path' => '/purchase_units/@reference_id==default/shipping',
    'value' => array('address' => array('postal_code' => '06123'))));
check('patch missing country UNKNOWN', lyf_pp_body_country($patch_missing), 'UNKNOWN');
try { lyf_pp_express_guard_patch($patch_missing); check('patch missing country fail-safe blocked', 'no-throw', 'throw'); }
catch (Exception $e) { check('patch missing country fail-safe blocked', 'throw', 'throw'); }
$patch_scalar_addr = array(array('op' => 'replace',
    'path' => '/purchase_units/@reference_id==default/shipping/address/address_line_1',
    'value' => 'Teheran-ro 123'));
check('patch scalar address UNKNOWN', lyf_pp_body_country($patch_scalar_addr), 'UNKNOWN');
// Create body with shipping stated but no country: UNKNOWN, not fallback.
check('create shipping no country UNKNOWN', lyf_pp_body_country(array(
    'purchase_units' => array(array('shipping' => array('address' => array()))))), 'UNKNOWN');
// No shipping stated at all: '' -> customer/currency fallback preserved.
check('create no shipping empty', lyf_pp_body_country(array(
    'purchase_units' => array(array('amount' => array())))), '');
$GLOBALS['lyf_reserve_calls'] = 0;
try { lyf_pp_express_guard($us); check('create guard reserves in new mode', $GLOBALS['lyf_reserve_mode'], 'new'); }
catch (Exception $e) { check('create guard reserves in new mode', 'throw', 'new'); }
// Multi-op PATCH (GPT bd41a5b P2-1): address op first must not mask
// a later explicit country_code; last explicit country wins.
$multi_us = array(
    array('op' => 'replace', 'path' => '/purchase_units/@reference_id==default/shipping/address/address_line_1', 'value' => 'Main St 1'),
    array('op' => 'replace', 'path' => '/purchase_units/@reference_id==default/shipping/address/country_code', 'value' => 'US'));
check('multi-op patch US not masked', lyf_pp_body_country($multi_us), 'US');
try { lyf_pp_express_guard_patch($multi_us); check('multi-op patch US passes', 'pass', 'pass'); }
catch (Exception $e) { check('multi-op patch US passes', 'throw', 'pass'); }
$multi_kr = $multi_us; $multi_kr[1]['value'] = 'KR';
check('multi-op patch KR parsed', lyf_pp_body_country($multi_kr), 'KR');
$multi_last = array($multi_us[1],
    array('op' => 'replace', 'path' => '/purchase_units/@reference_id==default/shipping/address/country_code', 'value' => 'KR'));
check('multi-op patch last country wins', lyf_pp_body_country($multi_last), 'KR');
$multi_none = array($multi_us[0],
    array('op' => 'replace', 'path' => '/purchase_units/@reference_id==default/shipping/address/postal_code', 'value' => '06123'));
check('multi-op patch no country UNKNOWN', lyf_pp_body_country($multi_none), 'UNKNOWN');
// Passport unified rule (GPT 6791bc P2-1): shipping country is not
// issuing country; pure-numeric passports pass on the REAL call chain
// (no country argument, as session/posted PCCC invoke it).
check('passport letter+digit ok', lyf_pp_valid_pccc('M12345678'), 'M12345678');
check('pure-numeric passport ok no-country', lyf_pp_valid_pccc('123456789'), '123456789');
check('pure-numeric passport ok shipping KR', lyf_pp_valid_pccc('123456789', 'KR'), '123456789');
check('JP-style passport ok', lyf_pp_valid_pccc('AB1234567'), 'AB1234567');
check('letters-only rejected', lyf_pp_valid_pccc('ABCDEFGH'), '');
check('short junk rejected', lyf_pp_valid_pccc('ABC12'), '');
// FX stale pause (P2-5): meta older than 24h -> charging throws,
// display rate still returns last good.
$GLOBALS['lyf_pp_opts']['lyf_pp_rate_meta']['updated'] = time() - 90000;
try { lyf_pp_convert_amount(59900); check('stale FX pauses charging', 'no-throw', 'throw'); }
catch (Exception $e) { check('stale FX pauses charging', 'throw', 'throw'); }
check('stale FX display rate last good', lyf_pp_rate(), 1450.0);
$GLOBALS['lyf_pp_opts']['lyf_pp_rate_meta']['updated'] = time();

// Hook names (2027-01-02 CURRENCY_NOT_SUPPORTED): PPCP fires
// ppcp_* filters; woocommerce_paypal_payments_* spellings never fire.
foreach (array('ppcp_create_order_request_body_data', 'ppcp_patch_order_request_body_data') as $tag) {
    $fns = array_map(function ($e) { return $e[0]; }, $GLOBALS['__filters'][$tag] ?? array());
    check("$tag guard registered", in_array($tag === 'ppcp_create_order_request_body_data'
        ? 'lyf_pp_express_guard' : 'lyf_pp_express_guard_patch', $fns, true), true);
    check("$tag convert registered", in_array('lyf_pp_convert_body', $fns, true), true);
}
check('dead wrong-prefix create filter absent',
    isset($GLOBALS['__filters']['woocommerce_paypal_payments_create_order_request_body_data']), false);
check('dead wrong-prefix patch filter absent',
    isset($GLOBALS['__filters']['woocommerce_paypal_payments_patch_order_request_body_data']), false);
// Patch-shape body (ops list, value = purchase unit) converts too.
$patch = array(array('op' => 'replace',
    'path' => '/purchase_units/@reference_id==default',
    'value' => array(
        'amount' => array('currency_code' => 'KRW', 'value' => '1600',
            'breakdown' => array(
                'item_total' => array('currency_code' => 'KRW', 'value' => '1600'),
                'shipping' => array('currency_code' => 'KRW', 'value' => '0'))),
        'items' => array(array('name' => 'Cheese', 'quantity' => '1',
            'unit_amount' => array('currency_code' => 'KRW', 'value' => '1600'))))));
$out = lyf_pp_convert_body($patch);
check('patch amount USD', $out[0]['value']['amount']['currency_code'], 'USD');
check('patch amount value', $out[0]['value']['amount']['value'],
    number_format(round(1600 / 1450, 2), 2, '.', ''));
check('patch item USD', $out[0]['value']['items'][0]['unit_amount']['currency_code'], 'USD');
check('patch items sum == item_total',
    lyf_pp_items_sum_cents($out[0]['value']['items']),
    (int)round((float)$out[0]['value']['amount']['breakdown']['item_total']['value'] * 100));
// No KRW currency_code survives anywhere in create or patch output.
check('no KRW left in patch', strpos(json_encode($out), 'KRW'), false);
// Phone stripping (2027-01-02): KR shipping + foreign phone broke
// PayPal guest checkout validation; phone must not reach PayPal.
foreach (array('ppcp_create_order_request_body_data', 'ppcp_patch_order_request_body_data') as $tag) {
    $fns = array_map(function ($e) { return $e[0]; }, $GLOBALS['__filters'][$tag] ?? array());
    check("$tag strip-phone registered", in_array('lyf_pp_strip_phone', $fns, true), true);
}
$with_phone = array(
    'payer' => array('name' => array('given_name' => 'HONGJUN'),
        'phone' => array('phone_type' => 'MOBILE',
            'phone_number' => array('national_number' => '01012345678'))),
    'purchase_units' => array(array(
        'shipping' => array('phone_number' => '01012345678',
            'address' => array('country_code' => 'KR')))));
$stripped = lyf_pp_strip_phone($with_phone);
check('payer phone stripped', isset($stripped['payer']['phone']), false);
check('shipping phone stripped', isset($stripped['purchase_units'][0]['shipping']['phone_number']), false);
check('phone digits nowhere', strpos(json_encode($stripped), '01012345678'), false);
check('non-phone kept', $stripped['purchase_units'][0]['shipping']['address']['country_code'], 'KR');
$patch_phone = array(
    array('op' => 'replace', 'path' => '/payer/phone/phone_number/national_number', 'value' => '01012345678'),
    array('op' => 'replace', 'path' => '/purchase_units/@reference_id==default/shipping/address/country_code', 'value' => 'KR'));
$stripped_patch = lyf_pp_strip_phone($patch_phone);
check('patch phone op dropped', count($stripped_patch), 1);
check('patch ops reindexed', isset($stripped_patch[0]['path'])
    && strpos($stripped_patch[0]['path'], 'country_code') !== false, true);

exit($fail ? 1 : 0);
