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
add_action('woocommerce_payment_complete', function($order_id){
    $order=wc_get_order($order_id); if(!$order) return;
    if ($order->get_currency()!=='KRW' || strpos((string)$order->get_payment_method(),'ppcp')!==0) return;
    if ($order->get_meta('_lyf_paypal_charged_amount_usd')) return; // idempotent
    // GPT 8e483a2 #5: payment_complete alone does not prove the estimate
    // equals PayPal's captured amount. Only record "charged" from actual
    // capture evidence: a gateway/filter-supplied capture amount (+txn).
    // Without it, mark unverified and keep the estimate separate -- never
    // relabel an estimate as charged.
    $capture = apply_filters('lyf_paypal_capture_amount_usd', null, $order);
    if ($capture === null) {
        // GPT 3dbd1f7 P1-3: only meta whose name proves USD (written by
        // lyf_pp_record_capture from verified capture data) is trusted.
        // _ppcp_capture_amount/_paypal_capture_amount scalars carry no
        // currency proof and are NOT read.
        foreach (array('_lyf_paypal_capture_amount_usd') as $k) {
            $v = $order->get_meta($k);
            if ($v !== '' && is_numeric($v)) { $capture = $v; break; }
        }
    }
    if($capture===null && function_exists('lyf_pp_capture_from_fee_meta')){
        $fee_cap=lyf_pp_capture_from_fee_meta($order);
        if($fee_cap) $capture=$fee_cap['amount'];
    }
    $txn=method_exists($order,'get_transaction_id') ? (string)$order->get_transaction_id() : '';
    if ($capture !== null && is_numeric($capture) && (float)$capture > 0 && $txn !== '') {
        $usd=number_format((float)$capture,2,'.','');
        $order->update_meta_data('_lyf_paypal_charged_currency','USD');
        $order->update_meta_data('_lyf_paypal_charged_amount_usd',$usd);
        $order->update_meta_data('_lyf_paypal_charged_status','verified_capture');
        $order->add_order_note(sprintf('PayPal capture verified: charged USD %s, txn %s.',$usd,$txn));
    } else {
        $order->update_meta_data('_lyf_paypal_charged_status','unverified_no_capture_amount');
        $order->add_order_note('PayPal payment completed but capture amount not available from gateway; USD estimate kept separate, charged amount NOT recorded. Reconcile in PayPal'.($txn!==''?' (txn '.$txn.')':'').'.');
    }
    $order->save();
}, 99);

/* GPT 44c7219 #5: ingest REAL PPCP capture evidence instead of relying
 * on a filter nobody supplies. Two sources, both gateway-written:
 * 1) PayPal Orders API capture/GET responses seen by WP HTTP layer
 *    (purchase_units[].payments.captures[] COMPLETED amount+id).
 * 2) PPCP fee/payout order meta (_ppcp_paypal_fees + payout) written
 *    by the gateway webhook; gross = fee + payout when both USD.
 * Estimate is never relabelled; unverified stays unverified. */
function lyf_pp_parse_capture_response($body){
    $d=is_string($body)?json_decode($body,true):$body;
    if(!is_array($d) || empty($d['purchase_units']) || !is_array($d['purchase_units'])) return null;
    $total=0.0; $ids=array(); $custom=''; $invoice=''; $captures=array();
    foreach($d['purchase_units'] as $pu){
        if(!is_array($pu)) continue;
        $caps=isset($pu['payments']['captures'])&&is_array($pu['payments']['captures'])
            ?$pu['payments']['captures']:array();
        foreach($caps as $cap){
            if(!is_array($cap) || ($cap['status']??'')!=='COMPLETED') continue;
            $amt=$cap['amount']??null;
            // Currency must be explicit USD and capture id present;
            // anything else is not verified USD evidence (P1-3).
            if(!is_array($amt) || ($amt['currency_code']??'')!=='USD'
               || !isset($amt['value']) || !is_numeric($amt['value']) || (float)$amt['value']<=0
               || empty($cap['id'])) continue;
            $total+=(float)$amt['value']; $ids[]=(string)$cap['id'];
            $captures[]=array('id'=>(string)$cap['id'],
                'amount'=>number_format((float)$amt['value'],2,'.',''));
            if($custom==='') $custom=(string)($pu['custom_id']??($cap['custom_id']??''));
            if($invoice==='') $invoice=(string)($pu['invoice_id']??'');
        }
    }
    if($total<=0 || !$ids) return null;
    return array('amount'=>number_format($total,2,'.',''),
        'currency'=>'USD','capture_id'=>implode(',',$ids),
        'custom_id'=>$custom,'invoice_id'=>$invoice,'captures'=>$captures,
        'paypal_order_id'=>(string)($d['id']??''));
}
function lyf_pp_record_capture($order,$cap){
    if(!$order || !is_array($cap) || empty($cap['amount'])) return false;
    // Never record unverified currency/amount as USD charged (P1-3).
    if(($cap['currency']??'')!=='USD' || !is_numeric($cap['amount'])
       || (float)$cap['amount']<=0) return false;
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
    $expected_pp='';
    foreach(array('_ppcp_paypal_order_id','_paypal_order_id','_lyf_paypal_order_id') as $k){
        $v=(string)$order->get_meta($k); if($v!==''){ $expected_pp=$v; break; }
    }
    $cap_pp=(string)($cap['paypal_order_id']??'');
    if($expected_pp!=='' && $cap_pp!=='' && !hash_equals($expected_pp,$cap_pp)){
        error_log(sprintf('[lyf-pp] capture refused order=%d paypal_order_id mismatch', (int)$order->get_id()));
        return false;
    }
    // Per-capture ledger: partial captures accumulate by capture id;
    // same id with a different amount is a conflict, never merged.
    $incoming=array();
    if(!empty($cap['captures']) && is_array($cap['captures'])){
        foreach($cap['captures'] as $c){
            if(!empty($c['id']) && isset($c['amount']) && is_numeric($c['amount'])
               && (float)$c['amount']>0){
                $incoming[(string)$c['id']]=number_format((float)$c['amount'],2,'.','');
            }
        }
    }
    if(!$incoming){
        $txn=(string)($cap['capture_id']??'');
        if($txn==='' && method_exists($order,'get_transaction_id')) $txn=(string)$order->get_transaction_id();
        if($txn==='') return false;
        $incoming[$txn]=number_format((float)$cap['amount'],2,'.','');
    }
    $ledger=$order->get_meta('_lyf_paypal_captures');
    $ledger=is_array($ledger)?$ledger:array();
    $existing=(string)$order->get_meta('_lyf_paypal_charged_amount_usd');
    if($existing!=='' && !$ledger){
        // Legacy record without a ledger: only an identical total
        // is idempotent; anything else needs manual reconciliation.
        if($existing===number_format((float)$cap['amount'],2,'.','')) return true;
        error_log(sprintf('[lyf-pp] capture amount conflict order=%d recorded=%s new=%s; keeping recorded',
            (int)$order->get_id(),$existing,$cap['amount']));
        return false;
    }
    foreach($incoming as $cid=>$amt){
        if(isset($ledger[$cid]) && $ledger[$cid]!==$amt){
            error_log(sprintf('[lyf-pp] capture %s amount conflict order=%d recorded=%s new=%s',
                $cid,(int)$order->get_id(),$ledger[$cid],$amt));
            return false;
        }
        $ledger[$cid]=$amt;
    }
    $total=0.0; foreach($ledger as $amt) $total+=(float)$amt;
    $total=number_format($total,2,'.','');
    $ids=array_keys($ledger);
    $order->update_meta_data('_lyf_paypal_captures',$ledger);
    $order->update_meta_data('_lyf_paypal_capture_ids',$ids);
    $order->update_meta_data('_lyf_paypal_capture_id',implode(',',$ids));
    if($cap_pp!=='') $order->update_meta_data('_lyf_paypal_order_id',$cap_pp);
    if($method!=='') $order->update_meta_data('_lyf_paypal_payment_method',$method);
    $order->update_meta_data('_lyf_paypal_capture_amount_usd',$total);
    $order->update_meta_data('_lyf_paypal_charged_currency','USD');
    $order->update_meta_data('_lyf_paypal_charged_amount_usd',$total);
    $order->update_meta_data('_lyf_paypal_charged_status','verified_capture');
    $order->add_order_note(sprintf('PayPal capture verified from gateway data: charged USD %s, capture %s.',$total,implode(',',$ids)));
    $order->save();
    $fresh=function_exists('wc_get_order')?wc_get_order($order->get_id()):null;
    return $fresh && (string)$fresh->get_meta('_lyf_paypal_charged_amount_usd')===(string)$total;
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
    return array('amount'=>number_format($gross,2,'.',''),'currency'=>'USD',
        'capture_id'=>method_exists($order,'get_transaction_id')?(string)$order->get_transaction_id():'');
}
// Observe PPCP's own PayPal API responses (no extra API calls, no keys).
add_action('http_api_debug',function($response,$context,$class,$args,$url){
    if($context!=='response' || !is_string($url)) return;
    if(strpos($url,'api-m.paypal.com/v2/checkout/orders')===false
       && strpos($url,'api-m.sandbox.paypal.com/v2/checkout/orders')===false) return;
    if(!function_exists('wp_remote_retrieve_body')) return;
    $raw_body=wp_remote_retrieve_body($response);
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
    if(!$cap || !function_exists('wc_get_order')) return;
    $order=null;
    if($cap['custom_id']!=='' && is_numeric($cap['custom_id'])) $order=wc_get_order((int)$cap['custom_id']);
    if(!$order && $cap['invoice_id']!==''
       && preg_match('/(\d+)$/',$cap['invoice_id'],$m)) $order=wc_get_order((int)$m[1]);
    if($order && $order->get_currency()==='KRW') lyf_pp_record_capture($order,$cap);
},10,5);
// Reconcile unverified orders from gateway fee/payout meta (webhook may
// land after payment_complete): hourly, bounded, read-only otherwise.
add_action('lyf_pp_capture_reconcile',function(){
    if(!function_exists('wc_get_orders')) return;
    $orders=wc_get_orders(array('limit'=>20,'status'=>array('processing','completed','on-hold'),
        'meta_key'=>'_lyf_paypal_charged_status','meta_value'=>'unverified_no_capture_amount'));
    foreach((array)$orders as $order){
        $cap=lyf_pp_capture_from_fee_meta($order);
        if($cap) lyf_pp_record_capture($order,$cap);
    }
});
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
function lyf_pp_session_pccc(){
    if (!function_exists('WC') || !WC() || !WC()->session) return '';
    $enc = (string) WC()->session->get('lyf_pccc_enc', '');
    if ($enc === '' || !function_exists('lyf_pccc_decrypt')) return '';
    // TTL (GPT 21ece76 P1): a PCCC saved for one recipient must not be
    // silently reused by a later checkout in the same browser. Entries
    // without a timestamp (pre-fix) are treated as expired.
    $saved_at = (int) WC()->session->get('lyf_pccc_enc_at', 0);
    if ($saved_at <= 0 || time() - $saved_at > 1800) { lyf_pp_clear_session_pccc(); return ''; }
    return lyf_pp_valid_pccc(lyf_pccc_decrypt($enc));
}
function lyf_pp_clear_session_pccc(){
    if (!function_exists('WC') || !WC() || !WC()->session) return;
    WC()->session->set('lyf_pccc_enc', null);
    WC()->session->set('lyf_pccc_enc_at', null);
}
// Clear once the order exists (PCCC is then encrypted on the order meta);
// a failed/rejected checkout keeps the session value for retry. Also
// clear when the cart is emptied so a new recipient starts clean.
add_action('woocommerce_checkout_order_created', 'lyf_pp_clear_session_pccc', 30);
add_action('woocommerce_store_api_checkout_order_processed', 'lyf_pp_clear_session_pccc', 30);
add_action('woocommerce_cart_emptied', 'lyf_pp_clear_session_pccc', 30);
function lyf_pp_posted_pccc(){
    foreach (array('billing_pccc','lyf_pccc','pccc') as $k) {
        if (isset($_POST[$k])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- PPCP request, validated by format only
            $v = lyf_pp_valid_pccc(sanitize_text_field(wp_unslash($_POST[$k])));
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
    if (lyf_pp_is_kr_context($data)
        && lyf_pp_session_pccc() === '' && lyf_pp_posted_pccc() === '') {
        throw new Exception('개인통관고유부호(PCCC)를 먼저 입력해 주세요. P로 시작하는 13자리 부호가 필요합니다.');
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
add_action('woocommerce_checkout_create_order', function($order, $data){
    if (!($order instanceof WC_Order)) return;
    $method = (string) ($data['payment_method'] ?? $order->get_payment_method());
    if (strpos($method, 'ppcp') !== 0) return;
    $country = strtoupper((string) $order->get_shipping_country());
    if ($country === '') $country = strtoupper((string) $order->get_billing_country());
    if ($country !== 'KR') return;
    if ($order->get_meta('_billing_pccc_enc')) return; // classic path stored it
    $pccc = lyf_pp_session_pccc();
    if ($pccc === '') $pccc = lyf_pp_posted_pccc();
    $stored = $pccc !== '' && function_exists('lyf_store_pccc_encrypted')
        && lyf_store_pccc_encrypted($order, $pccc) === true;
    if (!$stored) {
        throw new Exception('개인통관고유부호(PCCC)를 먼저 입력해 주세요.');
    }
}, 5, 2);
// AJAX: save PCCC (encrypted) to session before express click.
add_action('wp_ajax_lyf_save_pccc', 'lyf_pp_ajax_save_pccc');
add_action('wp_ajax_nopriv_lyf_save_pccc', 'lyf_pp_ajax_save_pccc');
function lyf_pp_ajax_save_pccc(){
    check_ajax_referer('lyf_save_pccc');
    $pccc = lyf_pp_posted_pccc();
    if ($pccc === '' || !function_exists('lyf_pccc_encrypt') || !function_exists('WC') || !WC()->session) {
        wp_send_json_error(array('message' => 'PCCC 형식을 확인해 주세요.'), 422);
    }
    $enc = lyf_pccc_encrypt($pccc);
    if (!$enc) wp_send_json_error(array('message' => 'PCCC secure storage unavailable.'), 500);
    WC()->session->set('lyf_pccc_enc', $enc);
    WC()->session->set('lyf_pccc_enc_at', time());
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
          {action:'lyf_save_pccc', _ajax_nonce:<?php echo wp_json_encode($nonce); ?>, lyf_pccc:v})
         .done(function(){ saved=true; saving=false; t.click(); })
         .fail(function(){ saving=false; alert('PCCC 저장에 실패했습니다. 다시 시도해 주세요.'); });
      }, true);
    });
    </script>
    <?php
});

add_action('woocommerce_store_api_checkout_update_order_from_request', function($order,$request){ if($order instanceof WC_Order && strtoupper((string)$order->get_shipping_country())==='KR' && !$order->get_meta('_billing_pccc_enc') && lyf_pp_session_pccc()==='' && lyf_pp_posted_pccc()==='') throw new Exception('개인통관고유부호(PCCC)를 먼저 입력해 주세요.'); },5,2);
