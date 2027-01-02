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
function sanitize_text_field($v) { return is_scalar($v) ? trim((string)$v) : ''; }
function wp_unslash($v) { return $v; }
class LyfTestCart { public $items = array();
    public function get_cart() { return $this->items; } }
class LyfTestItem { public $pid; public $vid; public $qty;
    public function __construct($pid,$vid,$qty){$this->pid=$pid;$this->vid=$vid;$this->qty=$qty;}
    public function get_product_id(){return $this->pid;}
    public function get_variation_id(){return $this->vid;}
    public function get_quantity(){return $this->qty;} }
class LyfTestWC { public $session; public $customer = null; public $cart = null;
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
// Session PCCC lifecycle (GPT 21ece76 P1 + P2-6 binding): fresh bound
// entry usable for its recipient, cleared after order, expired/legacy
// unbound entry never reused for next recipient.
$recip_a = lyf_pp_recipient_summary('KR', array('name'=>'Hong Gil-dong',
    'address1'=>'Teheran-ro 123','postal'=>'06123'));
$recip_b = lyf_pp_recipient_summary('KR', array('name'=>'Kim Cheol-su',
    'address1'=>'Busan-ro 9','postal'=>'48058'));
$attempt = lyf_pp_bind_session_pccc('P123456789012', $recip_a);
check('bind returns attempt id', $attempt !== '', true);
check('fresh bound session pccc usable', lyf_pp_session_pccc($recip_a), 'P123456789012');
check('recipient mismatch invalidates', lyf_pp_session_pccc($recip_b), '');
check('mismatch cleared session', WC()->session->get('lyf_pccc_enc', null), null);
lyf_pp_bind_session_pccc('P123456789012', $recip_a);
lyf_pp_clear_session_pccc();
check('cleared session pccc gone', lyf_pp_session_pccc(), '');
lyf_pp_bind_session_pccc('P123456789012', $recip_a);
WC()->session->set('lyf_pccc_enc_at', time() - 1801);
check('expired session pccc rejected', lyf_pp_session_pccc(), '');
WC()->session->set('lyf_pccc_enc', lyf_pccc_encrypt('P123456789012'));
WC()->session->set('lyf_pccc_enc_at', time());
check('legacy unbound pccc rejected', lyf_pp_session_pccc(), '');
WC()->session->set('lyf_pccc_enc', lyf_pccc_encrypt('P123456789012'));
WC()->session->set('lyf_pccc_enc_at', null);
check('legacy no-timestamp pccc rejected', lyf_pp_session_pccc(), '');
lyf_pp_clear_session_pccc();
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
    public $total = 0; public $notes = array(); public $save_callback = null;
    public $status = 'processing'; public $amount_krw = 0; public $items = array();
    public $ship = array('first_name'=>'Gil-dong','last_name'=>'Hong','country'=>'KR',
        'address_1'=>'Teheran-ro 123','address_2'=>'','postcode'=>'06123');
    public function __construct($id) { $this->id = $id; }
    public function get_id() { return $this->id; }
    public function get_meta($k) { return isset($this->meta[$k]) ? $this->meta[$k] : ''; }
    public function update_meta_data($k, $v) { $this->meta[$k] = $v; }
    public function add_order_note($n) { $this->notes[] = $n; }
    public function save() { if ($this->save_callback) { $cb=$this->save_callback; $cb($this); } }
    public function get_transaction_id() { return $this->txn; }
    public $method = 'ppcp-gateway';
    public function get_currency() { return 'KRW'; }
    public function get_payment_method() { return $this->method; }
    public function get_total() { return $this->total; }
    public function get_amount() { return $this->amount_krw; }
    public function get_items() { return $this->items; }
    public function get_shipping_first_name(){return $this->ship['first_name'];}
    public function get_shipping_last_name(){return $this->ship['last_name'];}
    public function get_shipping_country(){return $this->ship['country'];}
    public function get_shipping_address_1(){return $this->ship['address_1'];}
    public function get_shipping_address_2(){return $this->ship['address_2'];}
    public function get_shipping_postcode(){return $this->ship['postcode'];}
    public function get_billing_country(){return $this->ship['country'];}
}
$GLOBALS['lyf_orders'] = array();
function wc_get_order($id) {
    return isset($GLOBALS['lyf_orders'][$id]) ? $GLOBALS['lyf_orders'][$id] : null;
}
function wc_get_orders($args = array()) {
    $out = array();
    foreach ($GLOBALS['lyf_orders'] as $o) {
        if (!empty($args['status']) && !in_array($o->status, (array)$args['status'], true)) continue;
        if (!empty($args['meta_key'])) {
            $v = $o->get_meta($args['meta_key']);
            if (($args['meta_compare'] ?? '=') === 'LIKE') {
                if (!is_string($v) || strpos($v, (string)$args['meta_value']) === false) continue;
            } elseif ($v !== $args['meta_value']) continue;
        }
        $out[] = $o;
    }
    usort($out, function($a,$b){ return $a->id <=> $b->id; });
    $offset = (int)($args['offset'] ?? 0);
    $limit = (int)($args['limit'] ?? -1);
    return $limit >= 0 ? array_slice($out, $offset, $limit) : array_slice($out, $offset);
}
function lyf_store_pccc_encrypted($order, $pccc) {
    $order->update_meta_data('_billing_pccc_enc', 'enc:' . $pccc);
    return true;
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
$o->meta['_lyf_paypal_estimated_amount_usd'] = '51.30';
check('record capture ok', lyf_pp_record_capture($o, array(
    'amount' => '41.30', 'currency' => 'USD', 'capture_id' => 'CAP1')), true);
check('recorded charged USD', $o->get_meta('_lyf_paypal_charged_amount_usd'), '41.30');
check('under-total capture is partial not verified',
    $o->get_meta('_lyf_paypal_charged_status'), 'partial_capture');
check('partial remaining recorded', $o->get_meta('_lyf_paypal_capture_remaining_usd'), '10.00');
check('record same capture idempotent', lyf_pp_record_capture($o, array(
    'amount' => '41.30', 'currency' => 'USD', 'capture_id' => 'CAP1')), true);
// GPT 65c2e91 P2-5: partial captures accumulate by capture id;
// same id with different amount conflicts; structured meta stored.
check('partial capture accumulates', lyf_pp_record_capture($o, array(
    'amount' => '10.00', 'currency' => 'USD', 'capture_id' => 'CAP2',
    'paypal_order_id' => 'PPORDER1')), true);
check('accumulated charged USD', $o->get_meta('_lyf_paypal_charged_amount_usd'), '51.30');
check('full accumulated capture verified',
    $o->get_meta('_lyf_paypal_charged_status'), 'verified_capture');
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


// ============================================================
// P2-6: PCCC session binding (attempt + recipient + cart)
// ============================================================
function lyf_kr_body($name,$addr,$postal){
    return array('purchase_units'=>array(array('shipping'=>array(
        'name'=>array('full_name'=>$name),
        'address'=>array('country_code'=>'KR','address_line_1'=>$addr,
            'postal_code'=>$postal)))));
}
$GLOBALS['lyf_reserve_ok'] = true;
lyf_pp_clear_session_pccc(); WC()->cart = null; $_POST = array();
// Country-only cart save binds on first use to the wallet recipient,
// then a different recipient on patch is invalidated.
lyf_pp_bind_session_pccc('P123456789012', lyf_pp_recipient_summary('KR', array()));
try { lyf_pp_express_guard(lyf_kr_body('Hong Gil-dong','Teheran-ro 123','06123'));
    check('country-only binding first use passes','pass','pass'); }
catch (Exception $e) { check('country-only binding first use passes','throw','pass'); }
check('binding upgraded to full recipient',
    WC()->session->get('lyf_pccc_recipient')['full'], true);
try { lyf_pp_express_guard_patch(lyf_kr_body('Kim Cheol-su','Busan-ro 9','48058'));
    check('patch recipient change blocked','no-throw','throw'); }
catch (Exception $e) { check('patch recipient change blocked','throw','throw'); }
check('recipient change cleared session', WC()->session->get('lyf_pccc_enc', null), null);
// Multi-tab: tab B save overwrites tab A; tab A create for its old
// recipient must not use B's PCCC (fail closed, session cleared).
$attempt_a = lyf_pp_bind_session_pccc('P111111111111', $recip_a);
$attempt_b = lyf_pp_bind_session_pccc('P222222222222', $recip_b);
check('each save is a new attempt', $attempt_a !== $attempt_b, true);
try { lyf_pp_express_guard(lyf_kr_body('Hong Gil-dong','Teheran-ro 123','06123'));
    check('old tab recipient cannot use new tab PCCC','no-throw','throw'); }
catch (Exception $e) { check('old tab recipient cannot use new tab PCCC','throw','throw'); }
check('multi-tab mismatch cleared session', WC()->session->get('lyf_pccc_enc', null), null);
// Address-change hook invalidation.
lyf_pp_bind_session_pccc('P123456789012', $recip_a);
check('same address does not invalidate', lyf_pp_pccc_address_changed($recip_a), false);
check('changed address invalidates', lyf_pp_pccc_address_changed($recip_b), true);
check('address change cleared session', WC()->session->get('lyf_pccc_enc', null), null);
// Cart change invalidates: bound for qty 1, cart now qty 2.
WC()->cart = new LyfTestCart();
WC()->cart->items = array(array('product_id'=>11,'variation_id'=>0,'quantity'=>1));
lyf_pp_bind_session_pccc('P123456789012', $recip_a);
WC()->cart->items = array(array('product_id'=>11,'variation_id'=>0,'quantity'=>2));
try { lyf_pp_express_guard(lyf_kr_body('Hong Gil-dong','Teheran-ro 123','06123'));
    check('cart change blocked','no-throw','throw'); }
catch (Exception $e) { check('cart change blocked','throw','throw'); }
WC()->cart = null; lyf_pp_clear_session_pccc();
// Expiry cleanup without a read.
lyf_pp_bind_session_pccc('P123456789012', $recip_a);
WC()->session->set('lyf_pccc_enc_at', time() - 1801);
lyf_pp_pccc_session_cleanup();
check('expiry cleanup clears session', WC()->session->get('lyf_pccc_enc', null), null);
// Fresh posted PCCC rebinds even when session belongs to someone else.
lyf_pp_bind_session_pccc('P222222222222', $recip_b);
$_POST = array('lyf_pccc'=>'P123456789012');
try { lyf_pp_express_guard(lyf_kr_body('Hong Gil-dong','Teheran-ro 123','06123'));
    check('fresh posted PCCC rebinds','pass','pass'); }
catch (Exception $e) { check('fresh posted PCCC rebinds','throw','pass'); }
check('rebound session holds posted PCCC', lyf_pp_session_pccc($recip_a), 'P123456789012');
$_POST = array(); lyf_pp_clear_session_pccc();
// AJAX core: recipient fields from the form are bound at save time.
$_POST = array('lyf_pccc'=>'P123456789012','shipping_first_name'=>'Gil-dong',
    'shipping_last_name'=>'Hong','shipping_country'=>'KR',
    'shipping_address_1'=>'Teheran-ro 123','shipping_postcode'=>'06123');
check('ajax save binds attempt', lyf_pp_save_session_pccc_from_post() !== '', true);
check('ajax bound recipient matches', lyf_pp_session_pccc($recip_a), 'P123456789012');
check('ajax bound recipient mismatch rejected', lyf_pp_session_pccc($recip_b), '');
$_POST = array();
// Order-creation backstop: session must match order recipient+items;
// posted PCCC for this order wins over a stale session.
$bo = new LyfTestOrder(9101); $GLOBALS['lyf_orders'][9101] = $bo;
$bo->items = array(new LyfTestItem(11,0,1));
WC()->cart = new LyfTestCart();
WC()->cart->items = array(array('product_id'=>11,'variation_id'=>0,'quantity'=>1));
lyf_pp_bind_session_pccc('P123456789012', $recip_a);
WC()->cart = null;
try { lyf_pp_checkout_create_order_guard($bo, array('payment_method'=>'ppcp-gateway'));
    check('backstop matching session stored','pass','pass'); }
catch (Exception $e) { check('backstop matching session stored','throw','pass'); }
check('backstop stored encrypted PCCC', $bo->get_meta('_billing_pccc_enc'), 'enc:P123456789012');
$bo2 = new LyfTestOrder(9102); $GLOBALS['lyf_orders'][9102] = $bo2;
$bo2->items = array(new LyfTestItem(11,0,1));
lyf_pp_bind_session_pccc('P222222222222', $recip_b);
try { lyf_pp_checkout_create_order_guard($bo2, array('payment_method'=>'ppcp-gateway'));
    check('backstop stale session blocked','no-throw','throw'); }
catch (Exception $e) { check('backstop stale session blocked','throw','throw'); }
check('backstop stale session stored nothing', $bo2->get_meta('_billing_pccc_enc'), '');
$_POST = array('billing_pccc'=>'P123456789012');
lyf_pp_bind_session_pccc('P222222222222', $recip_b);
try { lyf_pp_checkout_create_order_guard($bo2, array('payment_method'=>'ppcp-gateway'));
    check('backstop posted wins over stale session','pass','pass'); }
catch (Exception $e) { check('backstop posted wins over stale session','throw','pass'); }
check('backstop stored posted PCCC', $bo2->get_meta('_billing_pccc_enc'), 'enc:P123456789012');
$_POST = array(); lyf_pp_clear_session_pccc();

// ============================================================
// P2-7: capture vs expected total, concurrency, refunds, reconcile
// ============================================================
function lyf_new_order($id,$estimate=null){
    $o=new LyfTestOrder($id); $GLOBALS['lyf_orders'][$id]=$o;
    if($estimate!==null) $o->meta['_lyf_paypal_estimated_amount_usd']=$estimate;
    return $o;
}
// Partial accumulates, duplicate callback idempotent, then verified.
$op=lyf_new_order(9201,'41.30');
lyf_pp_record_capture($op,array('amount'=>'10.00','currency'=>'USD','capture_id'=>'CAP-P1'));
check('partial status', $op->get_meta('_lyf_paypal_charged_status'),'partial_capture');
check('partial remaining', $op->get_meta('_lyf_paypal_capture_remaining_usd'),'31.30');
$notes=count($op->notes);
lyf_pp_record_capture($op,array('amount'=>'10.00','currency'=>'USD','capture_id'=>'CAP-P1'));
check('duplicate capture no double count', $op->get_meta('_lyf_paypal_charged_amount_usd'),'10.00');
check('duplicate capture no duplicate note', count($op->notes),$notes);
lyf_pp_record_capture($op,array('amount'=>'31.30','currency'=>'USD','capture_id'=>'CAP-P2'));
check('partial completed verified', $op->get_meta('_lyf_paypal_charged_status'),'verified_capture');
check('verified remaining zero', $op->get_meta('_lyf_paypal_capture_remaining_usd'),'0.00');
// Over-capture is explicit, never plain verified.
$oo=lyf_new_order(9202,'10.00');
lyf_pp_record_capture($oo,array('amount'=>'12.00','currency'=>'USD','capture_id'=>'CAP-O1'));
check('over capture status', $oo->get_meta('_lyf_paypal_charged_status'),'over_capture');
check('over capture amount', $oo->get_meta('_lyf_paypal_capture_over_usd'),'2.00');
// Unknown expected total: any positive amount stays unverified.
$ou=lyf_new_order(9203);
lyf_pp_record_capture($ou,array('amount'=>'999.00','currency'=>'USD','capture_id'=>'CAP-U1'));
check('unknown expected not verified', $ou->get_meta('_lyf_paypal_charged_status'),'capture_expected_unknown');
$ou->meta['_lyf_paypal_estimated_amount_usd']='999.00';
lyf_pp_record_capture($ou,array('amount'=>'999.00','currency'=>'USD','capture_id'=>'CAP-U1'));
check('expected learned later verifies', $ou->get_meta('_lyf_paypal_charged_status'),'verified_capture');
// 1-cent FX rounding tolerance; 2 cents under is partial.
$ot=lyf_new_order(9204,'10.00');
lyf_pp_record_capture($ot,array('amount'=>'9.99','currency'=>'USD','capture_id'=>'CAP-T1'));
check('one cent under verified', $ot->get_meta('_lyf_paypal_charged_status'),'verified_capture');
$ot2=lyf_new_order(9205,'10.00');
lyf_pp_record_capture($ot2,array('amount'=>'9.98','currency'=>'USD','capture_id'=>'CAP-T2'));
check('two cents under partial', $ot2->get_meta('_lyf_paypal_charged_status'),'partial_capture');
// Currency / amount format chain.
check('EUR capture refused', lyf_pp_record_capture($ot2,array(
    'amount'=>'0.02','currency'=>'EUR','capture_id'=>'CAP-E1')), false);
check('three-decimal capture rejected', lyf_pp_parse_capture_response(lyf_cap_body(array(array(
    'id'=>'CAPX','status'=>'COMPLETED',
    'amount'=>array('currency_code'=>'USD','value'=>'1.234'))))), null);
$cap=lyf_pp_parse_capture_response(lyf_cap_body(array(array(
    'id'=>'CAP-PR','status'=>'PARTIALLY_REFUNDED',
    'amount'=>array('currency_code'=>'USD','value'=>'41.30')))));
check('partially-refunded capture counts gross', $cap['amount'],'41.30');
// Fee-gross placeholder and real captures never double-count.
$of=lyf_new_order(9206,'41.30'); $of->txn='CAP-FEE';
$of->meta['_ppcp_paypal_fees']=array('value'=>'1.30','currency_code'=>'USD');
$of->meta['_ppcp_paypal_payout']=array('value'=>'40.00','currency_code'=>'USD');
lyf_pp_record_capture($of, lyf_pp_capture_from_fee_meta($of));
check('fee gross verified', $of->get_meta('_lyf_paypal_charged_status'),'verified_capture');
lyf_pp_record_capture($of,array('amount'=>'41.30','currency'=>'USD','capture_id'=>'CAP-REAL'));
check('real capture after fee gross no double count',
    $of->get_meta('_lyf_paypal_charged_amount_usd'),'41.30');
$of2=lyf_new_order(9207,'41.30'); $of2->txn='CAP-FEE2';
lyf_pp_record_capture($of2,array('amount'=>'10.00','currency'=>'USD','capture_id'=>'CAP-REAL2'));
$of2->meta['_ppcp_paypal_fees']=array('value'=>'1.30','currency_code'=>'USD');
$of2->meta['_ppcp_paypal_payout']=array('value'=>'40.00','currency_code'=>'USD');
lyf_pp_record_capture($of2, lyf_pp_capture_from_fee_meta($of2));
check('fee gross after partial capture tops up not adds',
    $of2->get_meta('_lyf_paypal_charged_amount_usd'),'41.30');
// Legacy charged total without ledger is preserved as placeholder.
$ol=lyf_new_order(9208,'20.00');
$ol->meta['_lyf_paypal_charged_amount_usd']='20.00';
lyf_pp_record_capture($ol,array('amount'=>'5.00','currency'=>'USD','capture_id'=>'CAP-L1'));
check('legacy total not shrunk by partial', $ol->get_meta('_lyf_paypal_charged_amount_usd'),'20.00');
lyf_pp_record_capture($ol,array('amount'=>'16.00','currency'=>'USD','capture_id'=>'CAP-L2'));
check('api captures beyond legacy win', $ol->get_meta('_lyf_paypal_charged_amount_usd'),'21.00');
check('beyond legacy is over capture', $ol->get_meta('_lyf_paypal_charged_status'),'over_capture');
// payment_complete routes through comparison (partial, then verified).
$opc=lyf_new_order(9209,'41.30'); $opc->txn='CAP-PC';
$opc->meta['_lyf_paypal_capture_amount_usd']='10.00';
lyf_pp_payment_complete(9209);
check('payment_complete partial not verified',
    $opc->get_meta('_lyf_paypal_charged_status'),'partial_capture');
$opc->meta['_lyf_paypal_capture_amount_usd']='41.30';
lyf_pp_payment_complete(9209);
check('payment_complete full verified',
    $opc->get_meta('_lyf_paypal_charged_status'),'verified_capture');
lyf_pp_payment_complete(9209);
check('payment_complete duplicate no double count',
    $opc->get_meta('_lyf_paypal_charged_amount_usd'),'41.30');
// Concurrency lock: nested write for same order deferred, retry works.
$ock=lyf_new_order(9210,'20.00');
$nested_result=null; $nested_done=false;
$ock->save_callback=function($ord) use (&$nested_result,&$nested_done){
    if($nested_done) return; $nested_done=true;
    $nested_result=lyf_pp_record_capture($ord,array(
        'amount'=>'10.00','currency'=>'USD','capture_id'=>'CAP-NESTED'));
};
lyf_pp_record_capture($ock,array('amount'=>'10.00','currency'=>'USD','capture_id'=>'CAP-OUTER'));
check('nested same-order write deferred by lock', $nested_result, false);
check('outer capture recorded', $ock->get_meta('_lyf_paypal_charged_amount_usd'),'10.00');
$ock->save_callback=null;
lyf_pp_record_capture($ock,array('amount'=>'10.00','currency'=>'USD','capture_id'=>'CAP-NESTED'));
check('deferred capture accumulates on retry',
    $ock->get_meta('_lyf_paypal_charged_amount_usd'),'20.00');
check('lock retry verified', $ock->get_meta('_lyf_paypal_charged_status'),'verified_capture');
// CAS: concurrent writer overwrites ledger during save; re-merge keeps both.
$ocas=lyf_new_order(9211,'20.00');
$cas_done=false;
$ocas->save_callback=function($ord) use (&$cas_done){
    if($cas_done) return; $cas_done=true;
    $ord->meta['_lyf_paypal_captures']=array('CAP-OTHER'=>array('amount'=>'10.00','source'=>'api'));
    $ord->meta['_lyf_paypal_charged_amount_usd']='10.00';
};
check('CAS record succeeds after overwrite', lyf_pp_record_capture($ocas,array(
    'amount'=>'10.00','currency'=>'USD','capture_id'=>'CAP-MINE')), true);
check('CAS kept both captures', $ocas->get_meta('_lyf_paypal_charged_amount_usd'),'20.00');
check('CAS verified', $ocas->get_meta('_lyf_paypal_charged_status'),'verified_capture');
$ocas->save_callback=null;
// Refunds: pending -> completed counts once; duplicates idempotent.
$orf=lyf_new_order(9220,'41.30');
lyf_pp_record_capture($orf,array('amount'=>'41.30','currency'=>'USD','capture_id'=>'CAP-R1'));
lyf_pp_record_refund($orf,array('id'=>'REF1','status'=>'PENDING','amount'=>'10.00',
    'currency'=>'USD','capture_id'=>'CAP-R1'));
check('pending refund not counted', $orf->get_meta('_lyf_paypal_refunded_amount_usd'),'0.00');
check('pending refund status', $orf->get_meta('_lyf_paypal_refund_status'),'pending_refund');
check('pending refund net unchanged', $orf->get_meta('_lyf_paypal_net_charged_amount_usd'),'41.30');
$notes=count($orf->notes);
lyf_pp_record_refund($orf,array('id'=>'REF1','status'=>'PENDING','amount'=>'10.00','currency'=>'USD'));
check('duplicate pending refund no note', count($orf->notes),$notes);
lyf_pp_record_refund($orf,array('id'=>'REF1','status'=>'COMPLETED','amount'=>'10.00','currency'=>'USD'));
check('completed refund counted', $orf->get_meta('_lyf_paypal_refunded_amount_usd'),'10.00');
check('partial refund status', $orf->get_meta('_lyf_paypal_refund_status'),'partial_refund');
check('net after partial refund', $orf->get_meta('_lyf_paypal_net_charged_amount_usd'),'31.30');
lyf_pp_record_refund($orf,array('id'=>'REF1','status'=>'COMPLETED','amount'=>'10.00','currency'=>'USD'));
check('duplicate completed refund no double count',
    $orf->get_meta('_lyf_paypal_refunded_amount_usd'),'10.00');
lyf_pp_record_refund($orf,array('id'=>'REF1','status'=>'PENDING','amount'=>'10.00','currency'=>'USD'));
check('refund status never regresses', $orf->get_meta('_lyf_paypal_refunded_amount_usd'),'10.00');
check('refund amount conflict refused', lyf_pp_record_refund($orf,array(
    'id'=>'REF1','status'=>'COMPLETED','amount'=>'99.00','currency'=>'USD')), false);
check('KRW refund refused', lyf_pp_record_refund($orf,array(
    'id'=>'REF-KRW','status'=>'COMPLETED','amount'=>'14500','currency'=>'KRW')), false);
lyf_pp_record_refund($orf,array('id'=>'REF2','status'=>'COMPLETED','amount'=>'31.30','currency'=>'USD'));
check('full refund status', $orf->get_meta('_lyf_paypal_refund_status'),'full_refund');
check('full refund net zero', $orf->get_meta('_lyf_paypal_net_charged_amount_usd'),'0.00');
// Refund before capture self-corrects when capture lands.
$orb=lyf_new_order(9221,'41.30');
lyf_pp_record_refund($orb,array('id'=>'REF-EARLY','status'=>'COMPLETED','amount'=>'5.00','currency'=>'USD'));
check('refund before capture over_refund', $orb->get_meta('_lyf_paypal_refund_status'),'over_refund');
check('refund before capture net negative', $orb->get_meta('_lyf_paypal_net_charged_amount_usd'),'-5.00');
lyf_pp_record_capture($orb,array('amount'=>'41.30','currency'=>'USD','capture_id'=>'CAP-EARLY'));
check('capture after refund net corrected', $orb->get_meta('_lyf_paypal_net_charged_amount_usd'),'36.30');
check('capture after refund partial_refund', $orb->get_meta('_lyf_paypal_refund_status'),'partial_refund');
// WC refund expectation closed only by USD gateway evidence.
$owe=lyf_new_order(9222,'41.30');
$owe->meta['_lyf_paypal_krw_usd_rate']=1450.0;
lyf_pp_record_capture($owe,array('amount'=>'41.30','currency'=>'USD','capture_id'=>'CAP-W1'));
$wc_refund=lyf_new_order(9777); $wc_refund->amount_krw=14500;
lyf_pp_order_refunded(9222,9777);
check('wc refund awaiting evidence', $owe->get_meta('_lyf_paypal_refund_status'),'awaiting_gateway_refund');
check('wc refund not recorded as USD', $owe->get_meta('_lyf_paypal_refunded_amount_usd'),'0.00');
lyf_pp_order_refunded(9222,9777);
check('wc refund expectation idempotent',
    count($owe->get_meta('_lyf_paypal_refund_expectations')),1);
lyf_pp_record_refund($owe,array('id'=>'REF-W1','status'=>'COMPLETED','amount'=>'10.00','currency'=>'USD'));
check('usd evidence closes expectation',
    $owe->get_meta('_lyf_paypal_refund_expectations')[9777]['status'],'closed');
check('closed expectation partial_refund', $owe->get_meta('_lyf_paypal_refund_status'),'partial_refund');
// Handler: orders body capture+refund together, duplicate callback once.
$oh=lyf_new_order(9223,'41.30');
$handler_body=json_encode(array('id'=>'PPORDER-H','purchase_units'=>array(array(
    'custom_id'=>'9223','payments'=>array(
        'captures'=>array(array('id'=>'CAP-H1','status'=>'PARTIALLY_REFUNDED',
            'amount'=>array('currency_code'=>'USD','value'=>'41.30'))),
        'refunds'=>array(array('id'=>'REF-H1','status'=>'COMPLETED',
            'amount'=>array('currency_code'=>'USD','value'=>'10.00'))))))));
lyf_pp_handle_paypal_api_response(
    'https://api-m.paypal.com/v2/checkout/orders/PPORDER-H/capture',$handler_body);
lyf_pp_handle_paypal_api_response(
    'https://api-m.paypal.com/v2/checkout/orders/PPORDER-H/capture',$handler_body);
check('handler capture recorded once', $oh->get_meta('_lyf_paypal_charged_amount_usd'),'41.30');
check('handler refund recorded once', $oh->get_meta('_lyf_paypal_refunded_amount_usd'),'10.00');
check('handler net', $oh->get_meta('_lyf_paypal_net_charged_amount_usd'),'31.30');
// Handler: refund endpoint, order found by capture id in URL.
$refund_body=json_encode(array('id'=>'REF-H2','status'=>'COMPLETED',
    'amount'=>array('currency_code'=>'USD','value'=>'5.00'),
    'seller_payable_breakdown'=>array(
        'gross_amount'=>array('currency_code'=>'USD','value'=>'5.00'))));
lyf_pp_handle_paypal_api_response(
    'https://api-m.paypal.com/v2/payments/captures/CAP-H1/refund',$refund_body);
lyf_pp_handle_paypal_api_response(
    'https://api-m.paypal.com/v2/payments/captures/CAP-H1/refund',$refund_body);
check('refund endpoint recorded once by capture lookup',
    $oh->get_meta('_lyf_paypal_refunded_amount_usd'),'15.00');
check('refund endpoint capture link stored',
    $oh->get_meta('_lyf_paypal_refunds')['REF-H2']['capture_id'],'CAP-H1');
// Reconcile pagination: 55 unverified, beyond the old 20 limit.
$GLOBALS['lyf_pp_opts']['lyf_pp_reconcile_cursor']=array();
for($i=1;$i<=55;$i++){
    $ro=lyf_new_order(20000+$i,'41.30');
    $ro->meta['_lyf_paypal_charged_status']='unverified_no_capture_amount';
    if($i<=30){
        $ro->txn='CAP-REC-'.$i;
        $ro->meta['_ppcp_paypal_fees']=array('value'=>'1.30','currency_code'=>'USD');
        $ro->meta['_ppcp_paypal_payout']=array('value'=>'40.00','currency_code'=>'USD');
    }
}
$rec=lyf_pp_reconcile_captures();
check('reconcile processed beyond 20', $rec['processed']>=55, true);
check('reconcile examined all 55 unique',
    count(array_unique(array_filter($rec['examined_ids'],
        function($id){return $id>20000 && $id<=20055;}))),55);
check('reconcile fixed fee-meta orders', $rec['reconciled']>=30, true);
check('reconcile cursor wraps after short page',
    $rec['cursor']['unverified_no_capture_amount'],0);
$ot2->meta['_lyf_paypal_charged_status']='verified_capture'; // isolate cursor counts
// Cursor persistence across runs when page cap hits.
for($i=1;$i<=25;$i++){
    $po=lyf_new_order(21000+$i,'41.30');
    $po->meta['_lyf_paypal_charged_status']='partial_capture';
}
$rec1=lyf_pp_reconcile_captures(20,1);
check('cursor advances after capped page', $rec1['cursor']['partial_capture'],20);
check('capped page examined first 20 partial',
    in_array(21020,$rec1['examined_ids'],true) && !in_array(21021,$rec1['examined_ids'],true), true);
$rec2=lyf_pp_reconcile_captures(20,1);
check('next run resumes at cursor',
    in_array(21021,$rec2['examined_ids'],true) && in_array(21025,$rec2['examined_ids'],true), true);
check('cursor wraps after final short page', $rec2['cursor']['partial_capture'],0);

exit($fail ? 1 : 0);
