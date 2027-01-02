<?php
/* PayPal does not support KRW: convert PPCP order to USD at fixed rate. Frontend stays KRW. */
if (!defined('ABSPATH')) exit;
function lyf_pp_rate(){
    static $memo=null; if($memo!==null) return $memo;
    // Manual override wins (filter returning != 1450). Otherwise auto-fetch
    // USD/KRW (frankfurter.app, no key) cached 12h in a transient, sanity
    // bounds 900-2200. Merchant FX buffer: charge USD = KRW / (rate*0.98),
    // i.e. ~2.04% MORE USD than spot, protecting the merchant if KRW
    // weakens between create/capture. (rate*1.02 would charge LESS USD
    // and protect the buyer instead -- GPT 22c0f21 P2, direction fixed.)
    // Any failure falls back to last cached value, then 1450. Never 0.
    $override = (float) apply_filters('lyf_paypal_krw_usd_rate', 1450.0);
    if ($override >= 900 && $override <= 2200 && $override !== 1450.0) return $memo=$override;
    static $v1_deleted=false; if(!$v1_deleted && function_exists('delete_transient')){delete_transient('lyf_pp_rate_krw');$v1_deleted=true;}
    if (function_exists('get_transient')) {
        $cached = (float) get_transient('lyf_pp_rate_krw_v2');
        if ($cached >= 900 && $cached <= 2200) return $memo=$cached;
        if (function_exists('wp_remote_get')) {
            $res = wp_remote_get('https://api.frankfurter.app/latest?from=USD&to=KRW', array('timeout' => 5));
            if (!is_wp_error($res)) {
                $body = json_decode(wp_remote_retrieve_body($res), true);
                $krw = isset($body['rates']['KRW']) ? (float) $body['rates']['KRW'] : 0.0;
                if ($krw >= 900 && $krw <= 2200) {
                    $rate = round($krw * 0.98, 2);
                    // Deviation guard (GPT bd41a5b P2-5): a >10% jump vs
                    // last good rate is treated as bad data, not charged.
                    $meta = function_exists('get_option') ? get_option('lyf_pp_rate_meta', null) : null;
                    if (is_array($meta) && isset($meta['rate']) && (float)$meta['rate'] > 0
                        && abs($rate - (float)$meta['rate']) / (float)$meta['rate'] > 0.10) {
                        error_log(sprintf('[lyf-pp] FX deviation rejected fetched=%s last=%s', $rate, $meta['rate']));
                    } else {
                        set_transient('lyf_pp_rate_krw_v2', $rate, 12 * HOUR_IN_SECONDS);
                        if (function_exists('update_option')) update_option('lyf_pp_rate_meta', array(
                            'rate' => $rate, 'source' => 'frankfurter',
                            'updated' => time()), false);
                        return $memo=$rate;
                    }
                }
            }
        }
    }
    // Fetch failed: last GOOD rate (with source/time meta) beats a
    // blind 1450. 1450 remains display-only fallback; charging paths
    // use lyf_pp_rate_or_fail() which pauses when no fresh good rate.
    $meta = function_exists('get_option') ? get_option('lyf_pp_rate_meta', null) : null;
    if (is_array($meta) && isset($meta['rate'])
        && (float)$meta['rate'] >= 900 && (float)$meta['rate'] <= 2200) {
        return $memo=(float)$meta['rate'];
    }
    return $memo=1450.0;
} // KRW per 1 USD, auto-updated (GPT full-repo P2)
function lyf_pp_rate_or_fail(){
    // Charging path (GPT bd41a5b P2-5): never charge on a blind 1450
    // or a stale rate. Manual override or a frankfurter rate updated
    // within 24h only; otherwise throw so PPCP create/patch pauses
    // instead of silently mis-charging. Display paths keep lyf_pp_rate().
    $override = (float) apply_filters('lyf_paypal_krw_usd_rate', 1450.0);
    if ($override >= 900 && $override <= 2200 && $override !== 1450.0) return $override;
    $rate = lyf_pp_rate(); // triggers fetch/cache when possible
    $meta = function_exists('get_option') ? get_option('lyf_pp_rate_meta', null) : null;
    if (is_array($meta) && isset($meta['rate'], $meta['updated'])
        && (float)$meta['rate'] === (float)$rate
        && time() - (int)$meta['updated'] <= 86400) return $rate;
    // Fresh transient without meta (pre-meta deploy): accept once and
    // stamp meta so the 24h clock starts now, not never.
    if (function_exists('get_transient')) {
        $cached = (float) get_transient('lyf_pp_rate_krw_v2');
        if ($cached >= 900 && $cached <= 2200 && $cached === (float)$rate && $cached !== 1450.0) {
            if (function_exists('update_option')) update_option('lyf_pp_rate_meta', array('rate' => $cached,
                'source' => 'cache-adopted', 'updated' => time()), false);
            return $rate;
        }
    }
    error_log('[lyf-pp] FX rate stale/unavailable; pausing PayPal KRW->USD checkout');
    throw new Exception('PayPal checkout is temporarily unavailable. Please try again later.');
}
function lyf_pp_convert_amount($krw){
    $krw = (float) $krw;
    if ($krw == 0.0) return '0.00'; // zero stays zero: free shipping,
    // zero discount, zero-price items and fully-discounted orders must
    // not become USD 0.01 charges (2027-01-01).
    $usd = $krw / lyf_pp_rate_or_fail();
    $rounded = round($usd, 2);
    if ($rounded == 0.0) {
        // Positive-but-tiny amounts keep PayPal's 0.01 minimum; negative
        // amounts keep their sign instead of flipping to +0.01.
        $rounded = $krw > 0 ? 0.01 : -0.01;
    }
    return number_format($rounded, 2, '.', '');
}
function lyf_pp_convert_body($data){
    if (!is_array($data)) return $data;
    // Recurse FIRST into every child (incl. amount.breakdown.item_total/shipping/tax_total),
    // then convert this node itself if it is a KRW amount. Previous version converted
    // amount and skipped its nested breakdown, leaving item_total in KRW.
    foreach ($data as $k=>$v){
        if (is_array($v)) $data[$k]=lyf_pp_convert_body($v);
    }
    if (isset($data['currency_code'],$data['value']) && $data['currency_code']==='KRW' && is_numeric($data['value'])){
        $data['currency_code']='USD';
        $data['value']=lyf_pp_convert_amount($data['value']);
    } elseif (isset($data['currency_code']) && $data['currency_code']==='KRW'){
        throw new Exception('PayPal amount missing/invalid; refusing currency relabel.');
    }
    // Align breakdown to converted total (rounding):
    // item_total = total - shipping - tax + discount.
    // A zero total keeps a zero item_total; never invent 0.01 here.
    if (isset($data['breakdown']['item_total']['value'],$data['value']) && ($data['currency_code']??'')==='USD'){
        $b=$data['breakdown'];
        $ship=(float)($b['shipping']['value']??0); $tax=(float)($b['tax_total']['value']??0); $disc=(float)($b['discount']['value']??0); $ship+=(float)($b['handling']['value']??0)+(float)($b['insurance']['value']??0);
        $item = round((float)$data['value']-$ship-$tax+$disc, 2);
        if ($item == 0.0 && (float)$data['value'] > 0 && (float)$b['item_total']['value'] > 0) {
            $item = 0.01;
        }
        if ($item < 0) throw new Exception('PayPal breakdown does not reconcile.');
        $data['breakdown']['item_total']['value']=number_format($item,2,'.','');
        $data['breakdown']['item_total']['currency_code']='USD';
    }
    // Item lines (GPT 629e78f #5): PayPal requires
    // sum(unit_amount * quantity) == breakdown.item_total exactly.
    // Converting each unit price independently breaks that for qty > 1
    // (KRW 12,900 x2 at 1450: unit 8.90 x2 = 17.80, item_total 17.79).
    // Distribute the rounding residual (a few cents at most) onto the
    // product lines without moving the order total: qty-1 lines absorb
    // one cent each round-robin; any remainder splits one multi-qty
    // line into (qty-1) at the converted unit + 1 at unit+residual.
    if (isset($data['items'],$data['amount']['breakdown']['item_total']['value'])
        && is_array($data['items']) && $data['items']
        && ($data['amount']['currency_code']??'')==='USD') {
        $target=(int)round((float)$data['amount']['breakdown']['item_total']['value']*100);
        $lines=array(); $sum=0; $total_qty=0;
        foreach ($data['items'] as $i=>$it) {
            if (!is_array($it) || !isset($it['unit_amount']['value'],$it['quantity'])
                || !is_numeric($it['unit_amount']['value']) || !is_numeric($it['quantity'])) {
                throw new Exception('PayPal item line missing unit_amount/quantity; refusing conversion.');
            }
            $qty=(int)$it['quantity'];
            $unit=(int)round((float)$it['unit_amount']['value']*100);
            if ($qty<1) throw new Exception('PayPal item quantity invalid; refusing conversion.');
            $lines[$i]=array('qty'=>$qty,'unit'=>$unit);
            $sum+=$unit*$qty; $total_qty+=$qty;
        }
        $residual=$target-$sum;
        if ($residual!==0) {
            // Rounding residual is bounded by ~0.5 cent per unit plus the
            // item_total rounding. Anything larger means the KRW lines
            // never reconciled with item_total; fail closed instead of
            // mangling unit prices or silently changing the charge.
            if (abs($residual)>$total_qty+1) {
                throw new Exception('PayPal item lines do not reconcile with item_total.');
            }
            $step=$residual>0?1:-1;
            // Pass 1: qty-1 lines, one cent each, round-robin.
            $guard=0;
            while ($residual!==0 && $guard++<1000) {
                $progress=false;
                foreach ($lines as $i=>$l) {
                    if ($residual===0) break;
                    if ($l['qty']===1 && $l['unit']>0 && $l['unit']+$step>0) {
                        $lines[$i]['unit']+=$step; $residual-=$step; $progress=true;
                    }
                }
                if (!$progress) break;
            }
            // Pass 2: split a multi-qty line for the remainder.
            $split=null;
            if ($residual!==0) {
                foreach ($lines as $i=>$l) {
                    if ($l['qty']>1 && $l['unit']>0 && $l['unit']+$residual>0) {
                        $split=array('index'=>$i,'unit'=>$l['unit']+$residual);
                        $lines[$i]['qty']-=1;
                        $residual=0;
                        break;
                    }
                }
            }
            if ($residual!==0) {
                throw new Exception('PayPal item rounding residual cannot be allocated.');
            }
            foreach ($lines as $i=>$l) {
                $data['items'][$i]['unit_amount']['value']=number_format($l['unit']/100,2,'.','');
                $data['items'][$i]['unit_amount']['currency_code']='USD';
                $data['items'][$i]['quantity']=is_string($data['items'][$i]['quantity'])
                    ? (string)$l['qty'] : $l['qty'];
            }
            if ($split!==null) {
                $extra=$data['items'][$split['index']];
                $extra['unit_amount']['value']=number_format($split['unit']/100,2,'.','');
                $extra['unit_amount']['currency_code']='USD';
                $extra['quantity']=is_string($extra['quantity']) ? '1' : 1;
                $data['items'][]=$extra;
            }
            // Verify before sending: lines must now sum to item_total.
            $check=0;
            foreach ($data['items'] as $it) {
                $check+=(int)round((float)$it['unit_amount']['value']*100)*(int)$it['quantity'];
            }
            if ($check!==$target) throw new Exception('PayPal item_total verification failed.');
        }
    }
    return $data;
}
// SDK must load USD to match create-order currency
add_filter('woocommerce_paypal_payments_sdk_script_args', function($args){
    if (isset($args['currency']) && $args['currency']==='KRW') $args['currency']='USD';
    return $args;
}, 99);
// PPCP's real filter names are ppcp_* (wiki Actions-and-Filters).
// The woocommerce_paypal_payments_* spellings used before never fire,
// so KRW reached PayPal unconverted -> CURRENCY_NOT_SUPPORTED on the
// first real checkout (2027-01-02, tan's ₩1,600 test).
add_filter('ppcp_create_order_request_body_data', 'lyf_pp_convert_body', 99);
add_filter('ppcp_patch_order_request_body_data', 'lyf_pp_convert_body', 99);
// Do NOT pass the checkout phone to PayPal (2027-01-02, tan test):
// KR shipping + foreign (+86) billing phone made PayPal guest card
// checkout validate the number as Korean and reject the last digit.
// Phone stays on the WC order for customs/delivery; PayPal does not
// need it to take payment. Strip every phone field from create and
// patch bodies (payer.phone, shipping phone, patch ops touching
// phone paths). Revert = remove these two add_filter lines.
function lyf_pp_strip_phone($data){
    if (!is_array($data)) return $data;
    $drop = array('phone'=>true,'phone_number'=>true,'national_number'=>true,
        'phone_type'=>true,'mobile_number'=>true,'telephone'=>true);
    $out = array();
    $was_list = true; $i = 0;
    foreach (array_keys($data) as $k) { if ($k !== $i++) { $was_list = false; break; } }
    foreach ($data as $k=>$v){
        if (is_string($k) && isset($drop[strtolower($k)])) continue;
        // Patch op whose path targets a phone field: drop whole op.
        if (is_array($v) && isset($v['op'],$v['path']) && is_string($v['path'])
            && preg_match('#(^|/)(phone|phone_number|national_number|mobile_number|telephone)(/|$)#', $v['path'])) {
            continue;
        }
        $out[$k] = is_array($v) ? lyf_pp_strip_phone($v) : $v;
    }
    // Reindex sequential lists (patch ops) after drops.
    return $was_list ? array_values($out) : $out;
}
add_filter('ppcp_create_order_request_body_data', 'lyf_pp_strip_phone', 98);
add_filter('ppcp_patch_order_request_body_data', 'lyf_pp_strip_phone', 98);
// Order note/meta (GPT 629e78f #6): at checkout_processed nothing has
// been captured yet, so this is an ESTIMATE only -- never label it
// "charged". The charged meta/note is written exclusively from
// woocommerce_payment_complete (fires after successful payment/capture).
add_action('woocommerce_checkout_order_processed', function($order_id){
    $order=wc_get_order($order_id); if(!$order) return;
    if ($order->get_currency()==='KRW' && strpos((string)$order->get_payment_method(),'ppcp')===0){
        $usd=number_format($order->get_total()/lyf_pp_rate(),2,'.','');
        $order->update_meta_data('_lyf_paypal_estimated_currency','USD');
        $order->update_meta_data('_lyf_paypal_estimated_amount_usd',$usd);
        $order->update_meta_data('_lyf_paypal_krw_usd_rate',lyf_pp_rate());
        $order->add_order_note(sprintf('PayPal KRW not supported: estimated USD %s (KRW %s / %s); not yet captured.',$usd,$order->get_total(),lyf_pp_rate()));
        $order->save();
    }
}, 99);
function lyf_pp_payment_complete($order_id){
    $order=wc_get_order($order_id); if(!$order) return;
    if ($order->get_currency()!=='KRW' || strpos((string)$order->get_payment_method(),'ppcp')!==0) return;
    if ((string)$order->get_meta('_lyf_paypal_charged_status')==='verified_capture') return;
    // GPT 8e483a2 #5 / P2-7: payment_complete alone proves neither the
    // amount nor that it covers the order total. Route every piece of
    // capture evidence through lyf_pp_record_capture(), which compares
    // the cumulative captured total with the expected payable total and
    // marks partial/over captures explicitly instead of verified.
    $capture = apply_filters('lyf_paypal_capture_amount_usd', null, $order);
    $source = 'cumulative_meta';
    if (is_array($capture) && isset($capture['amount'])) {
        $source = (string)($capture['source'] ?? 'api');
        $capture = $capture['amount'];
    }
    // Only meta whose name proves USD is trusted (P1-3), and only when
    // it says MORE than the ledger already knows -- otherwise it is our
    // own cumulative total being fed back as a new capture. A larger
    // cumulative snapshot is exactly how a partial capture completes.
    $known_cents = lyf_pp_capture_ledger_total_cents(lyf_pp_capture_ledger($order));
    if ($capture === null) {
        $v = lyf_pp_money_cents($order->get_meta('_lyf_paypal_capture_amount_usd'));
        if ($v !== null && $v > $known_cents) $capture = lyf_pp_cents_money($v);
    }
    if($capture===null && function_exists('lyf_pp_capture_from_fee_meta')){
        $fee_cap=lyf_pp_capture_from_fee_meta($order);
        if($fee_cap && lyf_pp_money_cents($fee_cap['amount']) > $known_cents){
            $capture=$fee_cap['amount']; $source='fee_meta';
        }
    }
    $txn=method_exists($order,'get_transaction_id') ? (string)$order->get_transaction_id() : '';
    if ($capture !== null && is_numeric($capture) && (float)$capture > 0 && $txn !== '') {
        lyf_pp_record_capture($order, array('amount'=>number_format((float)$capture,2,'.',''),
            'currency'=>'USD','capture_id'=>$txn,'source'=>$source));
        return;
    }
    if ((string)$order->get_meta('_lyf_paypal_charged_status')==='') {
        $order->update_meta_data('_lyf_paypal_charged_status','unverified_no_capture_amount');
        $order->add_order_note('PayPal payment completed but capture amount not available from gateway; USD estimate kept separate, charged amount NOT recorded. Reconcile in PayPal'.($txn!==''?' (txn '.$txn.')':'').'.');
        $order->save();
    }
}
add_action('woocommerce_payment_complete', 'lyf_pp_payment_complete', 99);

/* GPT 44c7219 #5: ingest REAL PPCP capture evidence instead of relying
 * on a filter nobody supplies. Two sources, both gateway-written:
 * 1) PayPal Orders API capture/GET responses seen by WP HTTP layer
 *    (purchase_units[].payments.captures[] COMPLETED amount+id).
 * 2) PPCP fee/payout order meta (_ppcp_paypal_fees + payout) written
 *    by the gateway webhook; gross = fee + payout when both USD.
 * Estimate is never relabelled; unverified stays unverified. */
function lyf_pp_money_cents($v){
    // Strict money: numeric with at most 2 decimals. Anything else is
    // not verified evidence (no silent rounding of gateway amounts).
    if (!is_numeric($v)) return null;
    $str = trim((string)$v);
    if (preg_match('/^-?[0-9]+(\.[0-9]{1,2})?$/', $str) !== 1) return null;
    return (int) round(((float)$str) * 100);
}
function lyf_pp_cents_money($c){ return number_format(((int)$c) / 100, 2, '.', ''); }
function lyf_pp_order_lock_acquire($order_id){
    // P2-7 concurrency: per-order named lock so two callbacks carrying
    // DIFFERENT capture/refund ids cannot read-modify-write the ledger
    // over each other. MySQL GET_LOCK in production; in-process registry
    // when there is no $wpdb (tests/CLI). Re-entrant acquire for the
    // same order fails closed -- the inner callback must retry later
    // (webhook/reconcile) instead of interleaving writes.
    $order_id = (int)$order_id;
    if (!isset($GLOBALS['lyf_pp_held_locks']) || !is_array($GLOBALS['lyf_pp_held_locks']))
        $GLOBALS['lyf_pp_held_locks'] = array();
    if (isset($GLOBALS['lyf_pp_held_locks'][$order_id])) return false;
    $wpdb = isset($GLOBALS['wpdb']) ? $GLOBALS['wpdb'] : null;
    if (is_object($wpdb) && method_exists($wpdb,'get_var') && method_exists($wpdb,'prepare')) {
        $name = 'lyf_pp_ord_' . $order_id;
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, 5));
        if ((string)$got !== '1') {
            error_log(sprintf('[lyf-pp] order lock unavailable order=%d; deferring ledger write', $order_id));
            return false;
        }
        $GLOBALS['lyf_pp_held_locks'][$order_id] = $name;
        return true;
    }
    $GLOBALS['lyf_pp_held_locks'][$order_id] = 'local';
    return true;
}
function lyf_pp_order_lock_release($order_id){
    $order_id = (int)$order_id;
    if (!isset($GLOBALS['lyf_pp_held_locks'][$order_id])) return;
    $name = $GLOBALS['lyf_pp_held_locks'][$order_id];
    unset($GLOBALS['lyf_pp_held_locks'][$order_id]);
    $wpdb = isset($GLOBALS['wpdb']) ? $GLOBALS['wpdb'] : null;
    if ($name !== 'local' && is_object($wpdb) && method_exists($wpdb,'get_var') && method_exists($wpdb,'prepare'))
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
}
function lyf_pp_capture_ledger($order){
    // Normalized ledger: capture_id => {amount, source}. Legacy entries
    // were plain amount strings (source api). Sources: api = a real
    // per-capture record; fee_meta/cumulative_meta/legacy = a cumulative
    // gross snapshot (placeholder) that real captures supersede.
    $raw = $order->get_meta('_lyf_paypal_captures');
    $out = array();
    if (!is_array($raw)) return $out;
    foreach ($raw as $id => $entry) {
        $amount = is_array($entry) ? ($entry['amount'] ?? null) : $entry;
        $cents = lyf_pp_money_cents($amount);
        if ((string)$id === '' || $cents === null || $cents <= 0) continue;
        $out[(string)$id] = array('amount' => lyf_pp_cents_money($cents),
            'source' => is_array($entry) && !empty($entry['source'])
                ? (string)$entry['source'] : 'api');
    }
    return $out;
}
function lyf_pp_capture_ledger_total_cents($ledger){
    // Real captures sum. A cumulative placeholder (fee gross / meta
    // snapshot / legacy total) is the gross those captures belong to,
    // so the total is max(api sum, placeholder) -- never their sum,
    // which would double-count the same money.
    $api = 0; $placeholder = 0;
    foreach ($ledger as $entry) {
        $cents = lyf_pp_money_cents($entry['amount']);
        if (($entry['source'] ?? 'api') === 'api') $api += $cents;
        elseif ($cents > $placeholder) $placeholder = $cents;
    }
    return max($api, $placeholder);
}
function lyf_pp_expected_capture($order){
    // Expected payable total in USD cents (P2-7), or null when it cannot
    // be established -- then no capture, however large, is "verified".
    // Priority: explicit expected meta; current KRW total at the rate
    // recorded for this order; the checkout estimate meta.
    $v = $order->get_meta('_lyf_paypal_expected_amount_usd');
    $cents = lyf_pp_money_cents($v);
    if ($cents !== null && $cents > 0) return array($cents, 'explicit');
    $rate = (float) $order->get_meta('_lyf_paypal_krw_usd_rate');
    $total = method_exists($order,'get_total') ? (float)$order->get_total() : 0.0;
    if ($total > 0 && $rate >= 900 && $rate <= 2200)
        return array((int) round($total / $rate * 100), 'order_total_at_recorded_rate');
    $v = $order->get_meta('_lyf_paypal_estimated_amount_usd');
    $cents = lyf_pp_money_cents($v);
    if ($cents !== null && $cents > 0) return array($cents, 'estimate');
    return array(null, '');
}
function lyf_pp_capture_status($total_cents, $expected_cents){
    if ($expected_cents === null) return 'capture_expected_unknown';
    $diff = $total_cents - $expected_cents;
    if (abs($diff) <= 1) return 'verified_capture'; // 1-cent FX rounding
    return $diff < 0 ? 'partial_capture' : 'over_capture';
}
function lyf_pp_parse_capture_response($body){
    $d=is_string($body)?json_decode($body,true):$body;
    if(!is_array($d) || empty($d['purchase_units']) || !is_array($d['purchase_units'])) return null;
    $total_cents=0; $ids=array(); $custom=''; $invoice=''; $captures=array();
    foreach($d['purchase_units'] as $pu){
        if(!is_array($pu)) continue;
        $caps=isset($pu['payments']['captures'])&&is_array($pu['payments']['captures'])
            ?$pu['payments']['captures']:array();
        foreach($caps as $cap){
            if(!is_array($cap)) continue;
            // PARTIALLY_REFUNDED/REFUNDED captures were still captured
            // gross; the refund ledger nets them. PENDING/DECLINED/
            // FAILED never count.
            if(!in_array(($cap['status']??''),array('COMPLETED','PARTIALLY_REFUNDED','REFUNDED'),true)) continue;
            $amt=$cap['amount']??null;
            // Currency must be explicit USD and capture id present;
            // anything else is not verified USD evidence (P1-3).
            if(!is_array($amt) || ($amt['currency_code']??'')!=='USD' || empty($cap['id'])) continue;
            $cents=lyf_pp_money_cents($amt['value']??null);
            if($cents===null || $cents<=0) continue;
            $total_cents+=$cents; $ids[]=(string)$cap['id'];
            $captures[]=array('id'=>(string)$cap['id'],
                'amount'=>lyf_pp_cents_money($cents));
            if($custom==='') $custom=(string)($pu['custom_id']??($cap['custom_id']??''));
            if($invoice==='') $invoice=(string)($pu['invoice_id']??'');
        }
    }
    $refunds = function_exists('lyf_pp_extract_refunds') ? lyf_pp_extract_refunds($d) : array();
    if($total_cents<=0 || !$ids){
        if (!$refunds) return null;
        // Refund-only order body: still surface it for the refund ledger.
        foreach($d['purchase_units'] as $pu){
            if(!is_array($pu)) continue;
            if($custom==='') $custom=(string)($pu['custom_id']??'');
            if($invoice==='') $invoice=(string)($pu['invoice_id']??'');
        }
        return array('amount'=>'0.00','currency'=>'USD','capture_id'=>'',
            'custom_id'=>$custom,'invoice_id'=>$invoice,'captures'=>array(),
            'refunds'=>$refunds,'paypal_order_id'=>(string)($d['id']??''));
    }
    return array('amount'=>lyf_pp_cents_money($total_cents),
        'currency'=>'USD','capture_id'=>implode(',',$ids),
        'custom_id'=>$custom,'invoice_id'=>$invoice,'captures'=>$captures,
        'refunds'=>$refunds,
        'paypal_order_id'=>(string)($d['id']??''));
}
function lyf_pp_ledger_contains($order, $incoming){
    $ledger = lyf_pp_capture_ledger($order);
    foreach ($incoming as $cid => $entry) {
        if (!isset($ledger[$cid])) return false;
        $have = lyf_pp_money_cents($ledger[$cid]['amount']);
        $want = lyf_pp_money_cents($entry['amount']);
        if (($entry['source'] ?? 'api') === 'api') {
            if (($ledger[$cid]['source'] ?? 'api') !== 'api' || $have !== $want) return false;
        } elseif (($ledger[$cid]['source'] ?? 'api') !== 'api' && $have < $want) {
            return false; // stale placeholder snapshot overwrote ours
        }
    }
    return true;
}
function lyf_pp_fresh_order($order_id){
    // CAS verification must see the DB, not the object cache: force a
    // meta re-read so a concurrent overwrite is actually detected.
    if (!function_exists('wc_get_order')) return null;
    $order = wc_get_order($order_id);
    if ($order && method_exists($order,'read_meta_data')) $order->read_meta_data(true);
    return $order;
}
function lyf_pp_record_capture($order,$cap){
    if(!$order || !is_array($cap) || empty($cap['amount'])) return false;
    // Never record unverified currency/amount as USD charged (P1-3).
    if(($cap['currency']??'')!=='USD') return false;
    $cap_cents = lyf_pp_money_cents($cap['amount']);
    if($cap_cents===null || $cap_cents<=0) return false;
    // GPT 65c2e91 P2-5: bind capture evidence to THIS order: KRW
    // order, PPCP/PayPal payment method, and (when either side
    // knows it) the expected PayPal order id must match.
    if(method_exists($order,'get_currency') && $order->get_currency()!=='KRW') return false;
    $method=method_exists($order,'get_payment_method')
        ? (string)$order->get_payment_method() : '';
    if($method!=='' && strpos($method,'ppcp')!==0 && strpos($method,'paypal')!==0){
        error_log(sprintf('[lyf-pp] capture refused order=%d payment_method=%s not PPCP/PayPal',
            (int)$order->get_id(),$method));
        return false;
    }
    $cap_pp=(string)($cap['paypal_order_id']??'');
    $source=(string)($cap['source']??'api');
    // Per-capture ledger: partial captures accumulate by capture id;
    // same id with a different amount is a conflict, never merged.
    $incoming=array();
    if(!empty($cap['captures']) && is_array($cap['captures'])){
        foreach($cap['captures'] as $c){
            $cents = is_array($c) ? lyf_pp_money_cents($c['amount']??null) : null;
            if(!empty($c['id']) && $cents!==null && $cents>0){
                $cid=(string)$c['id'];
                if (isset($incoming[$cid])
                    && lyf_pp_money_cents($incoming[$cid]['amount']) !== $cents) {
                    error_log(sprintf('[lyf-pp] capture %s conflicting amounts in one callback order=%d',
                        $cid,(int)$order->get_id()));
                    return false;
                }
                $incoming[$cid]=array('amount'=>lyf_pp_cents_money($cents),'source'=>'api');
            }
        }
    }
    if(!$incoming){
        $txn=(string)($cap['capture_id']??'');
        if($txn==='' && method_exists($order,'get_transaction_id')) $txn=(string)$order->get_transaction_id();
        if($txn==='') return false;
        $incoming[$txn]=array('amount'=>lyf_pp_cents_money($cap_cents),'source'=>$source);
    }
    $order_id=(int)$order->get_id();
    if (!lyf_pp_order_lock_acquire($order_id)) return false;
    try {
        // CAS loop (P2-7): merge -> save -> re-read and verify our
        // captures survived. A concurrent writer that overwrote the
        // ledger (different capture id) is detected and re-merged
        // from the fresh copy instead of silently losing either side.
        for ($attempt=0; $attempt<3; $attempt++) {
            $work = $order;
            if ($attempt > 0) {
                $work = lyf_pp_fresh_order($order_id);
                if (!$work) break;
            }
            $expected_pp='';
            foreach(array('_ppcp_paypal_order_id','_paypal_order_id','_lyf_paypal_order_id') as $k){
                $v=(string)$work->get_meta($k); if($v!==''){ $expected_pp=$v; break; }
            }
            if($expected_pp!=='' && $cap_pp!=='' && !hash_equals($expected_pp,$cap_pp)){
                error_log(sprintf('[lyf-pp] capture refused order=%d paypal_order_id mismatch', $order_id));
                return false;
            }
            $ledger=lyf_pp_capture_ledger($work);
            if (!$ledger) {
                // Legacy charged total without a ledger: preserve it as a
                // cumulative placeholder so a later partial capture can
                // never shrink the recorded total.
                $legacy=lyf_pp_money_cents($work->get_meta('_lyf_paypal_charged_amount_usd'));
                if ($legacy!==null && $legacy>0)
                    $ledger['legacy']=array('amount'=>lyf_pp_cents_money($legacy),'source'=>'legacy');
            }
            $merged=$ledger; $changed=false; $conflict=null;
            foreach($incoming as $cid=>$entry){
                $want=lyf_pp_money_cents($entry['amount']);
                if (!isset($merged[$cid])) { $merged[$cid]=$entry; $changed=true; continue; }
                $have=lyf_pp_money_cents($merged[$cid]['amount']);
                $have_source=$merged[$cid]['source']??'api';
                if (($entry['source']??'api')==='api') {
                    if ($have_source==='api') {
                        if ($have!==$want) { $conflict=$cid; break; }
                    } else { $merged[$cid]=$entry; $changed=true; } // api supersedes placeholder
                } elseif ($want>$have) {
                    // Cumulative snapshot grew beyond the recorded entry
                    // for this txn (partial api capture, older snapshot):
                    // the snapshot is the gross, replace -- total uses
                    // max(api sum, placeholder), never their sum.
                    $merged[$cid]=$entry; $changed=true;
                }
                // Stale (smaller/equal) cumulative snapshot: ignored.
            }
            if ($conflict!==null) {
                error_log(sprintf('[lyf-pp] capture %s amount conflict order=%d recorded=%s new=%s',
                    $conflict,$order_id,$merged[$conflict]['amount'],$incoming[$conflict]['amount']));
                return false;
            }
            $total_cents=lyf_pp_capture_ledger_total_cents($merged);
            list($expected_cents,$expected_source)=lyf_pp_expected_capture($work);
            $status=lyf_pp_capture_status($total_cents,$expected_cents);
            $total=lyf_pp_cents_money($total_cents);
            $ids=array_keys($merged);
            $old_status=(string)$work->get_meta('_lyf_paypal_charged_status');
            $old_total=(string)$work->get_meta('_lyf_paypal_charged_amount_usd');
            $work->update_meta_data('_lyf_paypal_captures',$merged);
            $work->update_meta_data('_lyf_paypal_capture_ids',$ids);
            $work->update_meta_data('_lyf_paypal_capture_id',implode(',',$ids));
            if($cap_pp!=='') $work->update_meta_data('_lyf_paypal_order_id',$cap_pp);
            if($method!=='') $work->update_meta_data('_lyf_paypal_payment_method',$method);
            $work->update_meta_data('_lyf_paypal_capture_amount_usd',$total);
            $work->update_meta_data('_lyf_paypal_charged_currency','USD');
            $work->update_meta_data('_lyf_paypal_charged_amount_usd',$total);
            $work->update_meta_data('_lyf_paypal_charged_status',$status);
            if ($expected_cents!==null) {
                // Derived expected goes to its own meta: writing it to
                // the explicit-input meta would freeze it forever.
                $work->update_meta_data('_lyf_paypal_expected_derived_usd',lyf_pp_cents_money($expected_cents));
                $work->update_meta_data('_lyf_paypal_expected_source',$expected_source);
                $work->update_meta_data('_lyf_paypal_capture_remaining_usd',
                    lyf_pp_cents_money(max(0,$expected_cents-$total_cents)));
                $work->update_meta_data('_lyf_paypal_capture_over_usd',
                    lyf_pp_cents_money(max(0,$total_cents-$expected_cents)));
            } else {
                $work->update_meta_data('_lyf_paypal_capture_remaining_usd','');
                $work->update_meta_data('_lyf_paypal_capture_over_usd','');
            }
            if (function_exists('lyf_pp_refresh_refund_totals'))
                lyf_pp_refresh_refund_totals($work,$total_cents);
            if ($changed || $old_status!==$status || $old_total!==$total) {
                $note=sprintf('PayPal capture recorded: %s, captured USD %s, capture %s.',
                    $status,$total,implode(',',$ids));
                if ($expected_cents!==null)
                    $note.=sprintf(' Expected USD %s (%s), remaining USD %s.',
                        lyf_pp_cents_money($expected_cents),$expected_source,
                        lyf_pp_cents_money(max(0,$expected_cents-$total_cents)));
                else
                    $note.=' Expected payable total unknown; NOT verified.';
                $work->add_order_note($note);
            }
            $work->save();
            $fresh=lyf_pp_fresh_order($order_id); if(!$fresh) $fresh=$work;
            if ($fresh && lyf_pp_ledger_contains($fresh,$incoming)) {
                if ($fresh!==$order) {
                    // Sync the caller's copy with the winning state.
                    foreach(array('_lyf_paypal_captures','_lyf_paypal_capture_ids',
                        '_lyf_paypal_capture_id','_lyf_paypal_capture_amount_usd',
                        '_lyf_paypal_charged_currency','_lyf_paypal_charged_amount_usd',
                        '_lyf_paypal_charged_status','_lyf_paypal_expected_derived_usd',
                        '_lyf_paypal_capture_remaining_usd','_lyf_paypal_capture_over_usd',
                        '_lyf_paypal_refunded_amount_usd','_lyf_paypal_net_charged_amount_usd',
                        '_lyf_paypal_refund_status') as $k)
                        $order->update_meta_data($k,$fresh->get_meta($k));
                }
                return true;
            }
            error_log(sprintf('[lyf-pp] capture CAS retry order=%d attempt=%d (concurrent ledger write)',
                $order_id,$attempt+1));
        }
        error_log(sprintf('[lyf-pp] capture CAS exhausted order=%d; reconcile will retry', $order_id));
        return false;
    } finally {
        lyf_pp_order_lock_release($order_id);
    }
}
function lyf_pp_capture_from_fee_meta($order){
    // PPCP webhook writes _ppcp_paypal_fees + payout meta; gross =
    // fee + payout ONLY when BOTH carry explicit USD currency.
    // GPT 3dbd1f7 P1-3: a bare number proves no currency -- scalar
    // fee/payout and arrays without currency_code/currency are
    // rejected and the order stays unverified.
    $fee=$order->get_meta('_ppcp_paypal_fees');
    if(!is_array($fee) || !isset($fee['value']) || !is_numeric($fee['value'])) return null;
    $fee_cur=$fee['currency_code']??($fee['currency']??null);
    if($fee_cur!=='USD') return null;
    $payout=null;
    foreach(array('_ppcp_paypal_payout','_ppcp_paypal_net','_paypal_payout') as $k){
        $v=$order->get_meta($k);
        if(is_array($v) && isset($v['value']) && is_numeric($v['value'])
           && (($v['currency_code']??($v['currency']??null))==='USD')){ $payout=$v['value']; break; }
    }
    if($payout===null) return null;
    $gross=round((float)$fee['value']+(float)$payout,2);
    if($gross<=0) return null;
    return array('amount'=>number_format($gross,2,'.',''),'currency'=>'USD','source'=>'fee_meta',
        'capture_id'=>method_exists($order,'get_transaction_id')?(string)$order->get_transaction_id():'');
}
/* Refund ledger (P2-7 closure): every PayPal refund is recorded by
 * refund id with amount/status; duplicate callbacks are idempotent,
 * PENDING -> COMPLETED transitions count once, and the net charged
 * amount is always captured - refunded. WC-side refunds (KRW) open an
 * expectation that only explicit USD gateway evidence can close --
 * a converted estimate is never recorded as a USD refund. */
function lyf_pp_extract_refunds($d){
    $out=array();
    if(!is_array($d) || empty($d['purchase_units']) || !is_array($d['purchase_units'])) return $out;
    foreach($d['purchase_units'] as $pu){
        if(!is_array($pu)) continue;
        $refs=isset($pu['payments']['refunds'])&&is_array($pu['payments']['refunds'])
            ?$pu['payments']['refunds']:array();
        foreach($refs as $ref){
            $r=lyf_pp_normalize_refund($ref);
            if($r) $out[]=$r;
        }
    }
    return $out;
}
function lyf_pp_normalize_refund($ref){
    if(!is_array($ref) || empty($ref['id'])) return null;
    $status=strtoupper((string)($ref['status']??''));
    if(!in_array($status,array('COMPLETED','PENDING','CANCELLED','FAILED'),true)) return null;
    $amt=$ref['amount']??null;
    if(!is_array($amt) || ($amt['currency_code']??'')!=='USD') return null;
    $cents=lyf_pp_money_cents($amt['value']??null);
    if($cents===null || $cents<=0) return null;
    $capture_id='';
    if(!empty($ref['links']) && is_array($ref['links'])){
        foreach($ref['links'] as $link){
            $href=is_array($link)?(string)($link['href']??''):'';
            if(preg_match('#/captures/([^/]+)#',$href,$m)){ $capture_id=$m[1]; break; }
        }
    }
    return array('id'=>(string)$ref['id'],'status'=>$status,
        'amount'=>lyf_pp_cents_money($cents),'currency'=>'USD',
        'capture_id'=>$capture_id);
}
function lyf_pp_parse_refund_response($body,$is_refund_endpoint=false){
    $d=is_string($body)?json_decode($body,true):$body;
    if(!is_array($d)) return null;
    $custom=''; $invoice=''; $pp_order='';
    $refunds=lyf_pp_extract_refunds($d);
    if($refunds){
        $pp_order=(string)($d['id']??'');
        foreach((array)($d['purchase_units']??array()) as $pu){
            if(!is_array($pu)) continue;
            if($custom==='') $custom=(string)($pu['custom_id']??'');
            if($invoice==='') $invoice=(string)($pu['invoice_id']??'');
        }
    } elseif($is_refund_endpoint || isset($d['seller_payable_breakdown'])){
        // Single refund object from POST /v2/payments/captures/{id}/refund.
        // A bare capture object (seller_RECEIVABLE_breakdown) never
        // reaches here without the endpoint hint.
        $r=lyf_pp_normalize_refund($d);
        if($r) $refunds=array($r);
        $custom=(string)($d['custom_id']??'');
        $invoice=(string)($d['invoice_id']??'');
    }
    if(!$refunds) return null;
    return array('refunds'=>$refunds,'custom_id'=>$custom,'invoice_id'=>$invoice,
        'paypal_order_id'=>$pp_order);
}
function lyf_pp_refund_ledger($order){
    $raw=$order->get_meta('_lyf_paypal_refunds');
    $out=array();
    if(!is_array($raw)) return $out;
    foreach($raw as $id=>$entry){
        if(!is_array($entry)) continue;
        $cents=lyf_pp_money_cents($entry['amount']??null);
        $status=strtoupper((string)($entry['status']??''));
        if((string)$id==='' || $cents===null || $cents<=0
           || !in_array($status,array('COMPLETED','PENDING','CANCELLED','FAILED'),true)) continue;
        $out[(string)$id]=array('amount'=>lyf_pp_cents_money($cents),'status'=>$status,
            'capture_id'=>(string)($entry['capture_id']??''));
    }
    return $out;
}
function lyf_pp_refresh_refund_totals($order,$capture_total_cents=null){
    // Recompute refunded/net/status from the ledger. Called after every
    // capture AND refund write, so a refund that landed before its
    // capture (net temporarily negative, over_refund) self-corrects
    // when the capture is recorded. Caller saves.
    $ledger=lyf_pp_refund_ledger($order);
    $refunded=0; $pending=0;
    foreach($ledger as $entry){
        $cents=lyf_pp_money_cents($entry['amount']);
        if($entry['status']==='COMPLETED') $refunded+=$cents;
        elseif($entry['status']==='PENDING') $pending+=$cents;
    }
    if($capture_total_cents===null){
        $capture_total_cents=lyf_pp_money_cents($order->get_meta('_lyf_paypal_charged_amount_usd'));
        if($capture_total_cents===null) $capture_total_cents=0;
    }
    // Close WC refund expectations only when recorded USD refunds cover
    // the expected USD value (KRW expectation at the order's rate).
    $expectations=$order->get_meta('_lyf_paypal_refund_expectations');
    $open_expectation=false;
    if(is_array($expectations) && $expectations){
        $rate=(float)$order->get_meta('_lyf_paypal_krw_usd_rate');
        $unallocated=$refunded; // FIFO: one refund closes one expectation
        foreach($expectations as $rid=>$exp){
            if(!is_array($exp) || ($exp['status']??'')!=='awaiting') continue;
            $krw=(float)($exp['amount_krw']??0);
            $expected_cents=($rate>=900 && $rate<=2200 && $krw>0)
                ? (int)round($krw/$rate*100) : 0;
            if($expected_cents>0 && $unallocated >= $expected_cents-1){
                $expectations[$rid]['status']='closed';
                $unallocated=max(0,$unallocated-$expected_cents);
            } else $open_expectation=true;
        }
        $order->update_meta_data('_lyf_paypal_refund_expectations',$expectations);
    }
    if($refunded>0 && $refunded>$capture_total_cents) $status='over_refund';
    elseif($refunded>0 && $capture_total_cents>0 && $refunded>=$capture_total_cents-1) $status='full_refund';
    elseif($refunded>0) $status='partial_refund';
    elseif($pending>0) $status='pending_refund';
    elseif($open_expectation) $status='awaiting_gateway_refund';
    else $status='';
    $order->update_meta_data('_lyf_paypal_refunded_amount_usd',lyf_pp_cents_money($refunded));
    $order->update_meta_data('_lyf_paypal_refund_pending_usd',lyf_pp_cents_money($pending));
    $order->update_meta_data('_lyf_paypal_net_charged_amount_usd',
        lyf_pp_cents_money($capture_total_cents-$refunded));
    $order->update_meta_data('_lyf_paypal_refund_status',$status);
    return $status;
}
function lyf_pp_record_refund($order,$refund){
    if(!$order || !is_array($refund) || empty($refund['id'])) return false;
    if(($refund['currency']??'')!=='USD') return false;
    $cents=lyf_pp_money_cents($refund['amount']??null);
    $status=strtoupper((string)($refund['status']??''));
    if($cents===null || $cents<=0
       || !in_array($status,array('COMPLETED','PENDING','CANCELLED','FAILED'),true)) return false;
    if(method_exists($order,'get_currency') && $order->get_currency()!=='KRW') return false;
    $method=method_exists($order,'get_payment_method')?(string)$order->get_payment_method():'';
    if($method!=='' && strpos($method,'ppcp')!==0 && strpos($method,'paypal')!==0) return false;
    $rid=(string)$refund['id'];
    $rank=array('PENDING'=>1,'FAILED'=>2,'CANCELLED'=>2,'COMPLETED'=>3);
    $order_id=(int)$order->get_id();
    if(!lyf_pp_order_lock_acquire($order_id)) return false;
    try{
        for($attempt=0;$attempt<3;$attempt++){
            $work=$order;
            if($attempt>0){
                $work=lyf_pp_fresh_order($order_id);
                if(!$work) break;
            }
            $ledger=lyf_pp_refund_ledger($work);
            $changed=false;
            if(isset($ledger[$rid])){
                $have=lyf_pp_money_cents($ledger[$rid]['amount']);
                if($have!==$cents){
                    error_log(sprintf('[lyf-pp] refund %s amount conflict order=%d recorded=%s new=%s',
                        $rid,$order_id,$ledger[$rid]['amount'],$refund['amount']));
                    return false;
                }
                if($rank[$status]>$rank[$ledger[$rid]['status']]){
                    $ledger[$rid]['status']=$status; $changed=true;
                }
                if(!empty($refund['capture_id']) && empty($ledger[$rid]['capture_id'])){
                    $ledger[$rid]['capture_id']=(string)$refund['capture_id']; $changed=true;
                }
                // Duplicate / status-regressing callback: idempotent no-op.
            } else {
                $ledger[$rid]=array('amount'=>lyf_pp_cents_money($cents),'status'=>$status,
                    'capture_id'=>(string)($refund['capture_id']??''));
                $changed=true;
            }
            $work->update_meta_data('_lyf_paypal_refunds',$ledger);
            $work->update_meta_data('_lyf_paypal_refund_ids',array_keys($ledger));
            $refund_status=lyf_pp_refresh_refund_totals($work);
            if($changed){
                $work->add_order_note(sprintf(
                    'PayPal refund recorded: %s USD %s (%s); refunded total USD %s, net charged USD %s, refund status %s.',
                    $rid,lyf_pp_cents_money($cents),$status,
                    (string)$work->get_meta('_lyf_paypal_refunded_amount_usd'),
                    (string)$work->get_meta('_lyf_paypal_net_charged_amount_usd'),
                    $refund_status!==''?$refund_status:'none'));
            }
            $work->save();
            $fresh=lyf_pp_fresh_order($order_id); if(!$fresh) $fresh=$work;
            $fresh_ledger=$fresh?lyf_pp_refund_ledger($fresh):array();
            if($fresh && isset($fresh_ledger[$rid])
               && lyf_pp_money_cents($fresh_ledger[$rid]['amount'])===$cents
               && $rank[$fresh_ledger[$rid]['status']]>=$rank[$status]){
                if($fresh!==$order){
                    foreach(array('_lyf_paypal_refunds','_lyf_paypal_refund_ids',
                        '_lyf_paypal_refund_expectations','_lyf_paypal_refunded_amount_usd',
                        '_lyf_paypal_refund_pending_usd','_lyf_paypal_net_charged_amount_usd',
                        '_lyf_paypal_refund_status') as $k)
                        $order->update_meta_data($k,$fresh->get_meta($k));
                }
                return true;
            }
            error_log(sprintf('[lyf-pp] refund CAS retry order=%d attempt=%d',$order_id,$attempt+1));
        }
        error_log(sprintf('[lyf-pp] refund CAS exhausted order=%d; reconcile will retry',$order_id));
        return false;
    } finally {
        lyf_pp_order_lock_release($order_id);
    }
}
function lyf_pp_order_refunded($order_id,$refund_id){
    // WC refund created (admin/gateway): amount is store KRW, so open an
    // expectation keyed by the WC refund id. Only explicit USD gateway
    // evidence (lyf_pp_record_refund) closes it; duplicate hook fires
    // for the same refund id are idempotent.
    if(!function_exists('wc_get_order')) return;
    $order=wc_get_order($order_id); if(!$order) return;
    if($order->get_currency()!=='KRW'
       || strpos((string)$order->get_payment_method(),'ppcp')!==0) return;
    $refund=wc_get_order($refund_id);
    $amount_krw=0.0;
    if($refund){
        if(method_exists($refund,'get_amount')) $amount_krw=abs((float)$refund->get_amount());
        elseif(method_exists($refund,'get_total')) $amount_krw=abs((float)$refund->get_total());
    }
    if($amount_krw<=0) return;
    $oid=(int)$order->get_id();
    if(!lyf_pp_order_lock_acquire($oid)) return;
    try{
        for($attempt=0;$attempt<3;$attempt++){
            $work=$order;
            if($attempt>0){
                $work=lyf_pp_fresh_order($oid);
                if(!$work) break;
            }
            $expectations=$work->get_meta('_lyf_paypal_refund_expectations');
            $expectations=is_array($expectations)?$expectations:array();
            $key=(string)$refund_id;
            if(!isset($expectations[$key])){
                $expectations[$key]=array('amount_krw'=>number_format($amount_krw,2,'.',''),
                    'status'=>'awaiting');
                $work->update_meta_data('_lyf_paypal_refund_expectations',$expectations);
                lyf_pp_refresh_refund_totals($work);
                $work->add_order_note(sprintf(
                    'WC refund #%s of KRW %s awaiting PayPal USD refund evidence; not recorded as USD refund yet.',
                    $key,number_format($amount_krw,0,'.','')));
            }
            $work->save();
            $fresh=lyf_pp_fresh_order($oid);
            $fresh_exp=$fresh?$fresh->get_meta('_lyf_paypal_refund_expectations'):null;
            if(is_array($fresh_exp) && isset($fresh_exp[$key])) return;
        }
    } finally {
        lyf_pp_order_lock_release($oid);
    }
}
add_action('woocommerce_order_refunded','lyf_pp_order_refunded',10,2);
function lyf_pp_find_order_by_capture_id($capture_id){
    if($capture_id==='' || !function_exists('wc_get_orders')) return null;
    $orders=wc_get_orders(array('limit'=>20,'meta_key'=>'_lyf_paypal_capture_id',
        'meta_value'=>$capture_id,'meta_compare'=>'LIKE'));
    foreach((array)$orders as $order){
        $ledger=lyf_pp_capture_ledger($order);
        if(isset($ledger[$capture_id])) return $order; // exact id, not substring
    }
    return null;
}
function lyf_pp_find_order_for_paypal_evidence($custom_id,$invoice_id){
    if(!function_exists('wc_get_order')) return null;
    if($custom_id!=='' && is_numeric($custom_id)){
        $order=wc_get_order((int)$custom_id);
        if($order) return $order;
    }
    if($invoice_id!=='' && preg_match('/(\d+)$/',$invoice_id,$m))
        return wc_get_order((int)$m[1]);
    return null;
}
function lyf_pp_handle_paypal_api_response($url,$raw_body){
    if(!is_string($url)) return;
    $is_orders=strpos($url,'api-m.paypal.com/v2/checkout/orders')!==false
        || strpos($url,'api-m.sandbox.paypal.com/v2/checkout/orders')!==false;
    $url_capture_id='';
    $is_refund_endpoint=(strpos($url,'api-m.paypal.com/v2/payments/captures/')!==false
        || strpos($url,'api-m.sandbox.paypal.com/v2/payments/captures/')!==false)
        && preg_match('#/captures/([^/]+)/refund#',$url,$m);
    if($is_refund_endpoint) $url_capture_id=$m[1];
    if(!$is_orders && !$is_refund_endpoint) return;
    if($is_orders){
        // P1 (GPT bd41a5b): PayPal create-order response carries the
        // PayPal order id in THIS request, where the guard just reserved
        // a per-attempt reservation. Record id -> attempt exactly, so
        // later WC order creation binds that attempt, never "oldest".
        $decoded=is_string($raw_body)?json_decode($raw_body,true):null;
        if(is_array($decoded) && !empty($decoded['id'])
           && in_array(($decoded['status']??''),array('CREATED','APPROVED','PAYER_ACTION_REQUIRED'),true)
           && function_exists('lyf_stock_res_note_paypal_order')){
            lyf_stock_res_note_paypal_order((string)$decoded['id']);
        }
        $cap=lyf_pp_parse_capture_response($raw_body);
        if(!$cap) return;
        $order=lyf_pp_find_order_for_paypal_evidence($cap['custom_id'],$cap['invoice_id']);
        if(!$order || $order->get_currency()!=='KRW') return;
        // Capture first, then refunds, each independently idempotent:
        // a partial failure leaves the other side recorded and the
        // failed side retryable by duplicate callback / reconcile.
        if(!empty($cap['captures'])) lyf_pp_record_capture($order,$cap);
        foreach((array)($cap['refunds']??array()) as $refund)
            lyf_pp_record_refund($order,$refund);
        return;
    }
    $parsed=lyf_pp_parse_refund_response($raw_body,true);
    if(!$parsed) return;
    $order=lyf_pp_find_order_for_paypal_evidence($parsed['custom_id'],$parsed['invoice_id']);
    if(!$order) $order=lyf_pp_find_order_by_capture_id($url_capture_id);
    if(!$order || $order->get_currency()!=='KRW') return;
    foreach($parsed['refunds'] as $refund){
        if(empty($refund['capture_id'])) $refund['capture_id']=$url_capture_id;
        lyf_pp_record_refund($order,$refund);
    }
}
// Observe PPCP's own PayPal API responses (no extra API calls, no keys).
add_action('http_api_debug',function($response,$context,$class,$args,$url){
    if($context!=='response' || !function_exists('wp_remote_retrieve_body')) return;
    lyf_pp_handle_paypal_api_response($url,wp_remote_retrieve_body($response));
},10,5);
// Reconcile unverified/partial orders from gateway fee/payout meta
// (webhook may land after payment_complete). P2-7 pagination: page
// size 50 with a persisted per-status cursor, up to 10 pages per run,
// so orders beyond the first page are never starved by ones that
// cannot reconcile yet; the cursor wraps after a short page.
function lyf_pp_reconcile_captures($page_size=50,$max_pages=10){
    $result=array('processed'=>0,'reconciled'=>0,'examined_ids'=>array(),'cursor'=>array());
    if(!function_exists('wc_get_orders')) return $result;
    $page_size=max(1,(int)$page_size); $max_pages=max(1,(int)$max_pages);
    $cursor=function_exists('get_option')?get_option('lyf_pp_reconcile_cursor',array()):array();
    $cursor=is_array($cursor)?$cursor:array();
    foreach(array('unverified_no_capture_amount','partial_capture','capture_expected_unknown') as $status){
        $offset=isset($cursor[$status])?max(0,(int)$cursor[$status]):0;
        for($page=0;$page<$max_pages;$page++){
            $orders=wc_get_orders(array('limit'=>$page_size,'offset'=>$offset,
                'status'=>array('processing','completed','on-hold'),
                'meta_key'=>'_lyf_paypal_charged_status','meta_value'=>$status,
                'orderby'=>'id','order'=>'ASC'));
            $orders=is_array($orders)?array_values($orders):array();
            if(!$orders){ $offset=0; break; }
            $removed=0;
            foreach($orders as $order){
                $result['processed']++;
                $result['examined_ids'][]=(int)$order->get_id();
                $cap=lyf_pp_capture_from_fee_meta($order);
                if($cap && lyf_pp_record_capture($order,$cap)){
                    $fresh=lyf_pp_fresh_order($order->get_id()); if(!$fresh) $fresh=$order;
                    if($fresh && (string)$fresh->get_meta('_lyf_paypal_charged_status')!==$status){
                        $removed++; $result['reconciled']++;
                    }
                }
            }
            // Reconciled orders leave the result set and unseen orders
            // shift left by that many; advance past only the examined
            // orders that remain, so nothing unseen is skipped.
            $offset+=max(0,count($orders)-$removed);
            if(count($orders)<$page_size){ $offset=0; break; }
        }
        $cursor[$status]=$offset;
    }
    $result['cursor']=$cursor;
    if(function_exists('update_option')) update_option('lyf_pp_reconcile_cursor',$cursor,false);
    return $result;
}
add_action('lyf_pp_capture_reconcile',function(){ lyf_pp_reconcile_captures(); });
if(function_exists('wp_next_scheduled') && function_exists('wp_schedule_event')
   && !wp_next_scheduled('lyf_pp_capture_reconcile'))
    wp_schedule_event(time()+3600,'hourly','lyf_pp_capture_reconcile');

// Checkout notice for Korean shoppers
add_action('woocommerce_review_order_before_payment', function(){
    if (function_exists('get_woocommerce_currency') && get_woocommerce_currency()==='KRW'){
        echo '<p class="lyf-paypal-usd-note">PayPal 결제 시 원화 금액이 환율(1 USD ≈ '.esc_html(number_format(lyf_pp_rate())).' KRW)로 USD로 환산되어 청구됩니다.</p>';
    }
});

/* ============================================================
 * PayPal Express PCCC guard (GPT full-repo P1, 2027-01-01).
 * Express create-order bypassed classic checkout validation and
 * the USD conversion (CURRENCY_NOT_SUPPORTED). Layers:
 * 1) Cart/checkout PCCC field + JS gate on express buttons.
 * 2) AJAX save of PCCC into WC session, AES-encrypted only.
 * 3) Server guard on PPCP create/patch order body: KR shipping
 *    (or KRW cart) without a valid PCCC throws before PayPal
 *    order creation; conversion filter (99) then USD-converts.
 * 4) Order-creation backstop: PPCP KR order without encrypted
 *    PCCC meta takes it from session or is rejected.
 * ============================================================ */
function lyf_pp_passport_patterns(){
    // DEPRECATED (GPT 6791bc P2-1): kept for reference only, NOT used
    // for validation. Checkout knows the SHIPPING country, not the
    // passport ISSUING country, and the real call chain
    // (session/posted PCCC) has no country at all -- applying these
    // patterns rejected legal pure-numeric passports (US/GB/RU).
    return array();
}
function lyf_pp_valid_pccc($v, $country = ''){
    // PCCC (P+12 digits) or passport number for foreign recipients
    // without a PCCC. Unified rule, identical both stores + Function
    // (GPT 6791bc P2-1): passport = 6-20 alphanumerics with at least
    // one digit (pure-numeric legal). $country is accepted for
    // signature compatibility and deliberately IGNORED: shipping
    // country != issuing country. Format only, never identity.
    $v = strtoupper(trim((string)$v));
    if (preg_match('/^P[0-9]{12}$/', $v) === 1) return $v;
    if (preg_match('/^[A-Z0-9]{6,20}$/', $v) === 1
        && preg_match('/[0-9]/', $v)) return $v;
    return '';
}
/* P2-6: a session PCCC is bound to ONE checkout attempt and ONE
 * recipient. Binding = attempt id (fresh per save) + recipient summary
 * (country + per-field address hashes) + cart fingerprint. Any later
 * create/patch/order whose recipient or cart differs invalidates the
 * session entry instead of reusing it -- so a second tab that changed
 * the recipient (or an abandoned attempt) can never lend its PCCC to
 * a new order for someone else. Entries without binding metadata
 * (pre-fix) are treated as expired. */
function lyf_pp_clean_text($v){
    if (!is_scalar($v)) return '';
    if (function_exists('wp_unslash')) $v = wp_unslash($v);
    if (function_exists('sanitize_text_field')) return sanitize_text_field($v);
    return trim((string)$v);
}
function lyf_pp_recipient_norm($v){
    $v = function_exists('mb_strtoupper') ? mb_strtoupper(trim((string)$v)) : strtoupper(trim((string)$v));
    // Punctuation/spacing differences between the checkout form, the
    // PayPal wallet address and the WC order must not false-mismatch.
    $v = preg_replace('/[^\p{L}\p{N}]+/u', '', $v);
    return $v === null ? '' : $v;
}
function lyf_pp_recipient_summary($country, $fields){
    // Strong recipient fields only: name, address lines, postcode.
    // City/state are excluded -- the same city arrives as Seoul /
    // 서울특별시 / KR-11 depending on the source and would false-block.
    $country = lyf_pp_norm_country(is_string($country) ? $country : '');
    $parts = array();
    foreach (array('name','address1','address2','postal') as $k) {
        $raw = isset($fields[$k]) && is_scalar($fields[$k]) ? (string)$fields[$k] : '';
        if ($k === 'name') {
            // Name token order differs (family-first vs given-first).
            $tokens = preg_split('/\s+/u', trim($raw));
            $tokens = array_filter(array_map('lyf_pp_recipient_norm', (array)$tokens));
            sort($tokens);
            $norm = implode('', $tokens);
        } else {
            $norm = lyf_pp_recipient_norm($raw);
        }
        if ($norm !== '') $parts[$k] = hash('sha256', $norm);
    }
    $hash_parts = $parts; ksort($hash_parts);
    return array('country' => $country, 'parts' => $parts,
        'hash' => hash('sha256', $country . '|' . json_encode($hash_parts)),
        'full' => isset($parts['postal'], $parts['address1']));
}
function lyf_pp_body_recipient($data){
    // Recipient stated by a PPCP create body or PATCH ops, or null when
    // the body states no shipping at all. Last explicit value wins
    // (PATCH sequential semantics), mirroring lyf_pp_body_country().
    if (!is_array($data)) return null;
    $fields = array(); $country = null; $saw_shipping = false;
    $take = function($addr, $name) use (&$fields, &$country) {
        if (is_array($addr)) {
            if (isset($addr['country_code'])) $country = $addr['country_code'];
            if (isset($addr['address_line_1'])) $fields['address1'] = $addr['address_line_1'];
            if (isset($addr['address_line_2'])) $fields['address2'] = $addr['address_line_2'];
            if (isset($addr['postal_code'])) $fields['postal'] = $addr['postal_code'];
        }
        if (is_string($name) && $name !== '') $fields['name'] = $name;
    };
    foreach ($data as $op) {
        if (!is_array($op) || !isset($op['path']) || !is_string($op['path'])
            || strpos($op['path'], 'shipping') === false) continue;
        $saw_shipping = true;
        $v = isset($op['value']) ? $op['value'] : null;
        if (is_array($v)) {
            $take($v['address'] ?? $v, $v['name']['full_name'] ?? null);
        } elseif (is_string($v)) {
            if (preg_match('#/country_code$#', $op['path'])) $country = $v;
            elseif (preg_match('#/postal_code$#', $op['path'])) $fields['postal'] = $v;
            elseif (preg_match('#/address_line_1$#', $op['path'])) $fields['address1'] = $v;
            elseif (preg_match('#/address_line_2$#', $op['path'])) $fields['address2'] = $v;
            elseif (preg_match('#/full_name$#', $op['path'])) $fields['name'] = $v;
        }
    }
    if ($saw_shipping)
        return lyf_pp_recipient_summary($country === null ? 'UNKNOWN' : $country, $fields);
    $units = isset($data['purchase_units']) && is_array($data['purchase_units'])
        ? $data['purchase_units'] : array($data);
    foreach ($units as $u) {
        if (!is_array($u) || !isset($u['shipping'])) continue;
        $saw_shipping = true;
        if (!is_array($u['shipping'])) continue;
        $take($u['shipping']['address'] ?? null, $u['shipping']['name']['full_name'] ?? null);
    }
    if (!$saw_shipping) return null;
    return lyf_pp_recipient_summary($country === null ? 'UNKNOWN' : $country, $fields);
}
function lyf_pp_person_recipient($obj, $prefix){
    // $obj is WC_Customer or WC_Order; both expose get_{prefix}_*.
    $get = function($field) use ($obj, $prefix) {
        $m = 'get_' . $prefix . '_' . $field;
        return method_exists($obj, $m) ? (string)$obj->$m() : '';
    };
    return lyf_pp_recipient_summary($get('country'), array(
        'name' => trim($get('first_name') . ' ' . $get('last_name')),
        'address1' => $get('address_1'), 'address2' => $get('address_2'),
        'postal' => $get('postcode')));
}
function lyf_pp_customer_recipient(){
    if (!function_exists('WC') || !WC() || !WC()->customer) return null;
    $r = lyf_pp_person_recipient(WC()->customer, 'shipping');
    if ($r['country'] === '' && !$r['parts'])
        $r = lyf_pp_person_recipient(WC()->customer, 'billing');
    return $r;
}
function lyf_pp_order_recipient($order){
    if (!is_object($order)) return null;
    $r = lyf_pp_person_recipient($order, 'shipping');
    if ($r['country'] === '' && !$r['parts'])
        $r = lyf_pp_person_recipient($order, 'billing');
    return $r;
}
function lyf_pp_posted_recipient(){
    // Shipping fields count only when actually filled; an unchecked
    // ship-to-different box leaves a default shipping_country behind
    // while billing is the real recipient.
    $shipping_filled = (isset($_POST['shipping_address_1'])
            && lyf_pp_clean_text($_POST['shipping_address_1']) !== '')
        || (isset($_POST['shipping_first_name'])
            && lyf_pp_clean_text($_POST['shipping_first_name']) !== '');
    $prefix = $shipping_filled ? 'shipping' : 'billing';
    $get = function($field) use ($prefix) {
        $k = $prefix . '_' . $field;
        return isset($_POST[$k]) ? lyf_pp_clean_text($_POST[$k]) : '';
    };
    return lyf_pp_recipient_summary($get('country'), array(
        'name' => trim($get('first_name') . ' ' . $get('last_name')),
        'address1' => $get('address_1'), 'address2' => $get('address_2'),
        'postal' => $get('postcode')));
}
function lyf_pp_cart_fingerprint(){
    if (!function_exists('WC') || !WC() || !isset(WC()->cart) || !WC()->cart
        || !method_exists(WC()->cart, 'get_cart')) return '';
    $lines = array();
    foreach ((array)WC()->cart->get_cart() as $item) {
        if (!is_array($item)) continue;
        $lines[] = (int)($item['product_id'] ?? 0) . ':'
            . (int)($item['variation_id'] ?? 0) . ':' . (int)($item['quantity'] ?? 0);
    }
    if (!$lines) return '';
    sort($lines);
    return hash('sha256', implode('|', $lines));
}
function lyf_pp_order_items_fingerprint($order){
    if (!is_object($order) || !method_exists($order, 'get_items')) return '';
    $lines = array();
    foreach ((array)$order->get_items() as $item) {
        if (!is_object($item)) continue;
        $lines[] = (method_exists($item,'get_product_id') ? (int)$item->get_product_id() : 0) . ':'
            . (method_exists($item,'get_variation_id') ? (int)$item->get_variation_id() : 0) . ':'
            . (method_exists($item,'get_quantity') ? (int)$item->get_quantity() : 0);
    }
    if (!$lines) return '';
    sort($lines);
    return hash('sha256', implode('|', $lines));
}
function lyf_pp_clear_session_pccc(){
    if (!function_exists('WC') || !WC() || !WC()->session) return;
    foreach (array('lyf_pccc_enc','lyf_pccc_enc_at','lyf_pccc_attempt',
                   'lyf_pccc_recipient','lyf_pccc_cart') as $k)
        WC()->session->set($k, null);
}
function lyf_pp_pccc_session_cleanup(){
    // Expiry cleanup on every WC init, not only when the PCCC is read:
    // an expired or unbound (pre-fix) entry must not linger in the
    // session for a later recipient on the same browser.
    if (!function_exists('WC') || !WC() || !WC()->session) return;
    if (defined('COOKIEHASH')) {
        // Never start a WC session just to clean it: no session cookie
        // means no bound PCCC can exist for this visitor.
        $has_cookie = false;
        foreach (array_keys((array)($_COOKIE ?? array())) as $k) {
            if (strpos((string)$k, 'wp_woocommerce_session_') === 0) { $has_cookie = true; break; }
        }
        if (!$has_cookie) return;
    }
    $enc = (string) WC()->session->get('lyf_pccc_enc', '');
    if ($enc === '') return;
    $saved_at = (int) WC()->session->get('lyf_pccc_enc_at', 0);
    $attempt = (string) WC()->session->get('lyf_pccc_attempt', '');
    $recipient = WC()->session->get('lyf_pccc_recipient', null);
    if ($saved_at <= 0 || time() - $saved_at > 1800 || $attempt === ''
        || !is_array($recipient)) lyf_pp_clear_session_pccc();
}
add_action('woocommerce_init', 'lyf_pp_pccc_session_cleanup', 30);
function lyf_pp_bind_session_pccc($pccc, $recipient = null){
    // Start a NEW attempt: fresh attempt id, recipient summary and cart
    // fingerprint replace whatever a previous tab/attempt saved.
    $pccc = lyf_pp_valid_pccc($pccc);
    if ($pccc === '' || !function_exists('lyf_pccc_encrypt')
        || !function_exists('WC') || !WC()->session) return '';
    $enc = lyf_pccc_encrypt($pccc);
    if (!$enc) return '';
    if (!is_array($recipient)) $recipient = lyf_pp_customer_recipient();
    if (!is_array($recipient))
        $recipient = lyf_pp_recipient_summary(
            function_exists('get_woocommerce_currency') && get_woocommerce_currency() === 'KRW'
                ? 'KR' : '', array());
    if (($recipient['country'] ?? '') === '')
        $recipient['country'] = 'KR'; // PCCC only exists for KR delivery
    try { $attempt = bin2hex(random_bytes(16)); }
    catch (Exception $e) { $attempt = hash('sha256', uniqid('', true) . $enc); }
    WC()->session->set('lyf_pccc_enc', $enc);
    WC()->session->set('lyf_pccc_enc_at', time());
    WC()->session->set('lyf_pccc_attempt', $attempt);
    WC()->session->set('lyf_pccc_recipient', $recipient);
    WC()->session->set('lyf_pccc_cart', lyf_pp_cart_fingerprint());
    return $attempt;
}
function lyf_pp_recipient_mismatch($bound, $expected){
    // True when both sides state a country / strong field and they
    // differ. Partial-vs-full is not a mismatch: the binding upgrades
    // to the fuller summary on first use (cart save knows no address;
    // the PayPal patch states it).
    if (!is_array($bound) || !is_array($expected)) return false;
    $bc = (string)($bound['country'] ?? ''); $ec = (string)($expected['country'] ?? '');
    if ($bc !== '' && $bc !== 'UNKNOWN' && $ec !== '' && $ec !== 'UNKNOWN' && $bc !== $ec)
        return true;
    foreach ((array)($expected['parts'] ?? array()) as $k => $hash) {
        if (isset($bound['parts'][$k]) && !hash_equals((string)$bound['parts'][$k], (string)$hash))
            return true;
    }
    return false;
}
function lyf_pp_session_pccc($expected_recipient = null, $expected_cart = null){
    if (!function_exists('WC') || !WC() || !WC()->session) return '';
    $enc = (string) WC()->session->get('lyf_pccc_enc', '');
    if ($enc === '' || !function_exists('lyf_pccc_decrypt')) return '';
    // TTL (GPT 21ece76 P1) + binding (P2-6): expired, timestamp-less or
    // unbound entries are cleared, never reused for a later checkout.
    $saved_at = (int) WC()->session->get('lyf_pccc_enc_at', 0);
    $attempt = (string) WC()->session->get('lyf_pccc_attempt', '');
    $bound = WC()->session->get('lyf_pccc_recipient', null);
    if ($saved_at <= 0 || time() - $saved_at > 1800 || $attempt === ''
        || !is_array($bound)) { lyf_pp_clear_session_pccc(); return ''; }
    if (is_array($expected_recipient)
        && lyf_pp_recipient_mismatch($bound, $expected_recipient)) {
        // Address/recipient changed since the PCCC was entered (or a
        // second tab saved for someone else): invalidate, do not reuse.
        lyf_pp_clear_session_pccc();
        return '';
    }
    $bound_cart = (string) WC()->session->get('lyf_pccc_cart', '');
    if (is_string($expected_cart) && $expected_cart !== ''
        && $bound_cart !== '' && !hash_equals($bound_cart, $expected_cart)) {
        lyf_pp_clear_session_pccc();
        return '';
    }
    $pccc = lyf_pp_valid_pccc(lyf_pccc_decrypt($enc));
    if ($pccc === '') { lyf_pp_clear_session_pccc(); return ''; }
    // Bind-on-first-use upgrade: fill in recipient fields / cart the
    // save-time context did not know yet, keeping the same attempt and
    // the original expiry clock. Later changes then mismatch above.
    $dirty = false;
    if (is_array($expected_recipient)) {
        $ec = (string)($expected_recipient['country'] ?? '');
        if ((($bound['country'] ?? '') === '' || ($bound['country'] ?? '') === 'UNKNOWN')
            && $ec !== '' && $ec !== 'UNKNOWN') { $bound['country'] = $ec; $dirty = true; }
        foreach ((array)($expected_recipient['parts'] ?? array()) as $k => $hash) {
            if (!isset($bound['parts'][$k])) { $bound['parts'][$k] = $hash; $dirty = true; }
        }
        if ($dirty) {
            $hash_parts = $bound['parts']; ksort($hash_parts);
            $bound['hash'] = hash('sha256', $bound['country'] . '|' . json_encode($hash_parts));
            $bound['full'] = isset($bound['parts']['postal'], $bound['parts']['address1']);
            WC()->session->set('lyf_pccc_recipient', $bound);
        }
    }
    if (is_string($expected_cart) && $expected_cart !== '' && $bound_cart === '')
        WC()->session->set('lyf_pccc_cart', $expected_cart);
    return $pccc;
}
function lyf_pp_pccc_address_changed($recipient){
    // Address-change invalidation: checkout order-review / saved-address
    // updates that state a different recipient clear the binding at
    // once, before any PayPal create can reuse it.
    if (!function_exists('WC') || !WC() || !WC()->session) return false;
    $bound = WC()->session->get('lyf_pccc_recipient', null);
    if (!is_array($bound) || !is_array($recipient)) return false;
    if (!lyf_pp_recipient_mismatch($bound, $recipient)) return false;
    lyf_pp_clear_session_pccc();
    return true;
}
add_action('woocommerce_checkout_update_order_review', function($post_data){
    $fields = array();
    if (is_string($post_data)) parse_str($post_data, $fields);
    elseif (is_array($post_data)) $fields = $post_data;
    if (!$fields) return;
    $prefix = (!empty($fields['shipping_address_1']) || !empty($fields['shipping_first_name']))
        ? 'shipping' : 'billing';
    $get = function($f) use ($fields, $prefix) {
        $k = $prefix . '_' . $f;
        return isset($fields[$k]) ? lyf_pp_clean_text($fields[$k]) : '';
    };
    lyf_pp_pccc_address_changed(lyf_pp_recipient_summary($get('country'), array(
        'name' => trim($get('first_name') . ' ' . $get('last_name')),
        'address1' => $get('address_1'), 'address2' => $get('address_2'),
        'postal' => $get('postcode'))));
}, 30);
add_action('woocommerce_customer_save_address', function(){
    $recipient = lyf_pp_customer_recipient();
    if ($recipient) lyf_pp_pccc_address_changed($recipient);
}, 30);
// Clear once the order exists (PCCC is then encrypted on the order meta);
// a failed/rejected checkout keeps the session value for retry. Also
// clear when the cart is emptied so a new recipient starts clean.
add_action('woocommerce_checkout_order_created', 'lyf_pp_clear_session_pccc', 30);
add_action('woocommerce_store_api_checkout_order_processed', 'lyf_pp_clear_session_pccc', 30);
add_action('woocommerce_cart_emptied', 'lyf_pp_clear_session_pccc', 30);
function lyf_pp_posted_pccc(){
    foreach (array('billing_pccc','lyf_pccc','pccc') as $k) {
        if (isset($_POST[$k])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- PPCP request, validated by format only
            $v = lyf_pp_valid_pccc(lyf_pp_clean_text($_POST[$k]));
            if ($v !== '') return $v;
        }
    }
    return '';
}
function lyf_pp_norm_country($c){
    // '' = no country stated; 'UNKNOWN' = stated but not a 2-letter code.
    if (!is_string($c)) return 'UNKNOWN';
    $c = strtoupper(trim($c));
    if ($c === '') return '';
    return preg_match('/^[A-Z]{2}$/', $c) === 1 ? $c : 'UNKNOWN';
}
function lyf_pp_body_country($data){
    // Shipping country ONLY: purchase_units[].shipping.address.country_code.
    // Never the payer/billing country_code -- a US payer shipping to KR
    // must still hit the PCCC guard (GPT 22c0f21 P1).
    // Returns a 2-letter code, '' when the body states no shipping
    // country at all, or 'UNKNOWN' when shipping is stated but no
    // explicit country can be parsed anywhere in the body.
    // Multi-op PATCH (GPT bd41a5b P2-1): scan ALL ops; an explicit
    // country_code anywhere wins (last one, PATCH sequential
    // semantics) over earlier address_line/postal ops. Only when no
    // op carries an explicit country does stated-shipping degrade
    // to UNKNOWN -- never silently non-KR (GPT aa86352 P1-1).
    if (!is_array($data)) return '';
    $saw_shipping = false; $explicit = null;
    foreach ($data as $op) {
        if (!is_array($op) || !isset($op['path']) || !is_string($op['path'])
            || strpos($op['path'], 'shipping') === false) continue;
        $saw_shipping = true;
        $v = isset($op['value']) ? $op['value'] : null;
        if (is_string($v) && preg_match('#/country_code$#', $op['path']) === 1) {
            $explicit = lyf_pp_norm_country($v);
        } elseif (is_array($v)) {
            $c = $v['address']['country_code'] ?? ($v['country_code'] ?? null);
            if ($c !== null) $explicit = lyf_pp_norm_country($c);
        }
    }
    if ($explicit !== null) return $explicit;
    if ($saw_shipping) return 'UNKNOWN';
    $units = isset($data['purchase_units']) && is_array($data['purchase_units'])
        ? $data['purchase_units'] : array($data);
    foreach ($units as $u) {
        if (!is_array($u) || !isset($u['shipping'])) continue;
        $saw_shipping = true;
        if (!is_array($u['shipping'])) continue;
        $c = $u['shipping']['address']['country_code']
            ?? ($u['shipping']['country_code'] ?? null);
        if ($c !== null) $explicit = lyf_pp_norm_country($c);
    }
    if ($explicit !== null) return $explicit;
    return $saw_shipping ? 'UNKNOWN' : '';
}
function lyf_pp_is_kr_context($data = null){
    $c = lyf_pp_body_country($data);
    // Fail safe (GPT aa86352 P1-1): a stated-but-unparseable shipping
    // country is treated as KR context, so the guard demands a PCCC
    // instead of silently assuming non-KR. A body with NO shipping
    // country at all (create before address capture) still falls back
    // to the WC customer / store currency below.
    if ($c === 'UNKNOWN') return true;
    if ($c !== '') return $c === 'KR';
    if (function_exists('WC') && WC() && WC()->customer) {
        $c = strtoupper((string) WC()->customer->get_shipping_country());
        if ($c === '') $c = strtoupper((string) WC()->customer->get_billing_country());
        if ($c !== '') return $c === 'KR';
    }
    return function_exists('get_woocommerce_currency') && get_woocommerce_currency() === 'KRW';
}
function lyf_pp_express_guard($data, $mode = 'create'){
    // PCCC first: a rejected guard must not leave a 15-min reservation
    // blocking other buyers. Then atomic stock reservation BEFORE the
    // PayPal order exists (GPT b5634805 P1-1): Express create/patch
    // previously bypassed lyf_stock_reserve_cart(), so two Express
    // buyers could both take the last unit. Fail closed if the stock
    // plugin is not loaded -- silently skipping reopens the race.
    // Per-attempt reservations (GPT aa86352 P1-2): 'create' starts a
    // NEW attempt (a second tab's create counts the first tab's
    // reservation as taken), 'patch' reuses the unbound attempt the
    // create made. Same-request re-entry (both create filters) reuses
    // the attempt already made in this request.
    if (lyf_pp_is_kr_context($data)) {
        // P2-6: the session PCCC must belong to THIS attempt's recipient
        // and cart. A mismatch clears it; a PCCC posted with this very
        // request is fresh entry for this attempt and rebinds.
        $recipient = lyf_pp_body_recipient($data);
        if ($recipient === null) {
            // Body states no shipping yet (create before wallet address):
            // compare country only. Comparing against a stale WC
            // customer address would false-block; the patch/order
            // recipient is compared in full before any order exists.
            $recipient = lyf_pp_recipient_summary('KR', array());
        }
        if (lyf_pp_session_pccc($recipient, lyf_pp_cart_fingerprint()) === '') {
            $posted = lyf_pp_posted_pccc();
            if ($posted === '' || lyf_pp_bind_session_pccc($posted, $recipient) === '') {
                throw new Exception('개인통관고유부호(PCCC)를 먼저 입력해 주세요. P로 시작하는 13자리 부호가 필요합니다.');
            }
        }
    }
    if (!function_exists('lyf_stock_reserve_cart')) {
        throw new Exception('Sorry, checkout is temporarily unavailable. Please try again.');
    }
    if (!lyf_stock_reserve_cart($mode === 'patch' ? 'reuse' : 'new')) {
        throw new Exception('Sorry, there is not enough stock available.');
    }
    return $data;
}
function lyf_pp_express_guard_patch($data){ return lyf_pp_express_guard($data, 'patch'); }
// Same ppcp_* names as conversion above; guard at priority 1 runs
// before conversion at 99. Wrong-prefix names never fired, so the
// PCCC/stock guard was also dead code until 2027-01-02.
add_filter('ppcp_create_order_request_body_data', 'lyf_pp_express_guard', 1);
add_filter('ppcp_patch_order_request_body_data', 'lyf_pp_express_guard_patch', 1);
// Backstop at WC order creation (express + classic PPCP).
function lyf_pp_checkout_create_order_guard($order, $data){
    if (!is_object($order) || !method_exists($order,'get_shipping_country')) return;
    $method = (string) (($data['payment_method'] ?? null) ?: $order->get_payment_method());
    if (strpos($method, 'ppcp') !== 0) return;
    $country = strtoupper((string) $order->get_shipping_country());
    if ($country === '') $country = strtoupper((string) $order->get_billing_country());
    if ($country !== 'KR') return;
    if ($order->get_meta('_billing_pccc_enc')) return; // classic path stored it
    // P2-6: a PCCC posted with THIS order is fresh entry for this
    // recipient and wins; otherwise the session entry must match this
    // order's recipient summary and items -- a previous tab/attempt's
    // PCCC for a different recipient or cart is invalidated, not used.
    $pccc = lyf_pp_posted_pccc();
    if ($pccc === '') {
        $pccc = lyf_pp_session_pccc(lyf_pp_order_recipient($order),
            lyf_pp_order_items_fingerprint($order));
    }
    $stored = $pccc !== '' && function_exists('lyf_store_pccc_encrypted')
        && lyf_store_pccc_encrypted($order, $pccc) === true;
    if (!$stored) {
        throw new Exception('개인통관고유부호(PCCC)를 먼저 입력해 주세요.');
    }
}
add_action('woocommerce_checkout_create_order', 'lyf_pp_checkout_create_order_guard', 5, 2);
// AJAX: save PCCC (encrypted) to session before express click.
add_action('wp_ajax_lyf_save_pccc', 'lyf_pp_ajax_save_pccc');
add_action('wp_ajax_nopriv_lyf_save_pccc', 'lyf_pp_ajax_save_pccc');
function lyf_pp_save_session_pccc_from_post(){
    // Bind to the recipient stated on the form right now (falling back
    // to the WC customer); a later address change invalidates it.
    $recipient = lyf_pp_posted_recipient();
    if (($recipient['country'] ?? '') === '' && empty($recipient['parts'])) {
        // Cart-page save knows no recipient yet: country-only binding,
        // upgraded on first use. A stale customer address must not be
        // bound as if the buyer had stated it for this attempt.
        $recipient = lyf_pp_recipient_summary('KR', array());
    }
    return lyf_pp_bind_session_pccc(lyf_pp_posted_pccc(), $recipient);
}
function lyf_pp_ajax_save_pccc(){
    check_ajax_referer('lyf_save_pccc');
    if (lyf_pp_posted_pccc() === '') {
        wp_send_json_error(array('message' => 'PCCC 형식을 확인해 주세요.'), 422);
    }
    if (lyf_pp_save_session_pccc_from_post() === '') {
        wp_send_json_error(array('message' => 'PCCC secure storage unavailable.'), 500);
    }
    wp_send_json_success();
}
// Cart PCCC field + express-button gate (cart & checkout, KRW only).
add_action('wp_footer', function(){
    if (!function_exists('is_cart') || !(is_cart() || is_checkout())) return;
    if (!function_exists('get_woocommerce_currency') || get_woocommerce_currency() !== 'KRW') return;
    $nonce = wp_create_nonce('lyf_save_pccc');
    $ajax = admin_url('admin-ajax.php');
    ?>
    <script>
    jQuery(function($){
      var saved=false, saving=false;
      function pcccVal(){
        var v=$('#billing_pccc').val()||$('#lyf_cart_pccc').val()||'';
        return v.toString().trim().toUpperCase();
      }
      function valid(v){ return /^P[0-9]{12}$/.test(v) || (/^[A-Z0-9]{6,20}$/.test(v) && /[0-9]/.test(v)); }
      if ($('#lyf_cart_pccc').length===0 && $('#billing_pccc').length===0) {
        $('.ppc-button-wrapper, #ppc-button-ppcp-gateway, .wc-block-components-express-payment')
          .first().before('<p class="lyf-cart-pccc"><label>개인통관고유부호 (PCCC) / 여권번호 *<br>'+
            '<input type="text" id="lyf_cart_pccc" maxlength="20" placeholder="P123456789012" '+
            'style="width:100%;padding:10px"></label></p>');
      }
      $(document).on('input', '#billing_pccc, #lyf_cart_pccc', function(){ saved=false; });
      // Address/cart change invalidates the saved binding server-side;
      // force a re-save with the new recipient on the next click.
      $(document).on('input change',
        '#shipping_first_name,#shipping_last_name,#shipping_country,#shipping_address_1,'+
        '#shipping_address_2,#shipping_postcode,#billing_first_name,#billing_last_name,'+
        '#billing_country,#billing_address_1,#billing_address_2,#billing_postcode,'+
        'input.qty', function(){ saved=false; });
      $(document.body).on('updated_checkout updated_cart_totals', function(){ saved=false; });
      function recipientFields(){
        var p=($('#shipping_address_1').val()||$('#shipping_first_name').val())?'shipping':'billing', f={};
        ['first_name','last_name','country','address_1','address_2','postcode'].forEach(function(k){
          f[p+'_'+k]=$('#'+p+'_'+k).val()||'';
        });
        return f;
      }
      // Capture-phase gate: express buttons must not fire without PCCC.
      document.addEventListener('click', function(e){
        var t=e.target.closest('.ppc-button-wrapper, #ppc-button-ppcp-gateway, [id^="ppc-button"], .paypal-buttons');
        if(!t || saved) return;
        var v=pcccVal();
        if(!valid(v)){
          e.preventDefault(); e.stopPropagation();
          alert('개인통관고유부호(PCCC, P+숫자 12자리) 또는 여권번호를 먼저 입력해 주세요.');
          ($('#billing_pccc').length?$('#billing_pccc'):$('#lyf_cart_pccc')).focus();
          return;
        }
        if(saving){ e.preventDefault(); e.stopPropagation(); return; }
        e.preventDefault(); e.stopPropagation(); saving=true;
        $.post(<?php echo wp_json_encode($ajax); ?>,
          $.extend({action:'lyf_save_pccc', _ajax_nonce:<?php echo wp_json_encode($nonce); ?>, lyf_pccc:v},
            recipientFields()))
         .done(function(){ saved=true; saving=false; t.click(); })
         .fail(function(){ saving=false; alert('PCCC 저장에 실패했습니다. 다시 시도해 주세요.'); });
      }, true);
    });
    </script>
    <?php
});

add_action('woocommerce_store_api_checkout_update_order_from_request', function($order,$request){
    if(!($order instanceof WC_Order)) return;
    if(strtoupper((string)$order->get_shipping_country())!=='KR') return;
    if($order->get_meta('_billing_pccc_enc')) return;
    // P2-6: session PCCC must match this order's recipient/items.
    if(lyf_pp_session_pccc(lyf_pp_order_recipient($order),
        lyf_pp_order_items_fingerprint($order))!=='') return;
    if(lyf_pp_posted_pccc()!=='') return;
    throw new Exception('개인통관고유부호(PCCC)를 먼저 입력해 주세요.');
},5,2);
