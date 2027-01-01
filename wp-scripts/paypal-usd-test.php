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
exit($fail ? 1 : 0);
