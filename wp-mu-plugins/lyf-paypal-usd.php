<?php
/* PayPal does not support KRW: convert PPCP order to USD at fixed rate. Frontend stays KRW. */
if (!defined('ABSPATH')) exit;
function lyf_pp_rate(){
    $rate = (float) apply_filters('lyf_paypal_krw_usd_rate', 1450.0);
    // A misconfigured filter must never divide by zero / invert amounts.
    return $rate > 0 ? $rate : 1450.0;
} // KRW per 1 USD, update as needed
function lyf_pp_convert_amount($krw){
    $krw = (float) $krw;
    if ($krw == 0.0) return '0.00'; // zero stays zero: free shipping,
    // zero discount, zero-price items and fully-discounted orders must
    // not become USD 0.01 charges (2027-01-01).
    $usd = $krw / lyf_pp_rate();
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
        $data['currency_code']='USD';
    }
    // Align breakdown to converted total (rounding):
    // item_total = total - shipping - tax + discount.
    // A zero total keeps a zero item_total; never invent 0.01 here.
    if (isset($data['breakdown']['item_total']['value'],$data['value']) && ($data['currency_code']??'')==='USD'){
        $b=$data['breakdown'];
        $ship=(float)($b['shipping']['value']??0); $tax=(float)($b['tax_total']['value']??0); $disc=(float)($b['discount']['value']??0);
        $item = round((float)$data['value']-$ship-$tax+$disc, 2);
        if ($item == 0.0 && (float)$data['value'] > 0 && (float)$b['item_total']['value'] > 0) {
            $item = 0.01;
        }
        if ($item < 0) $item = 0.0;
        $data['breakdown']['item_total']['value']=number_format($item,2,'.','');
        $data['breakdown']['item_total']['currency_code']='USD';
    }
    return $data;
}
// SDK must load USD to match create-order currency
add_filter('woocommerce_paypal_payments_sdk_script_args', function($args){
    if (isset($args['currency']) && $args['currency']==='KRW') $args['currency']='USD';
    return $args;
}, 99);
add_filter('woocommerce_paypal_payments_create_order_request_body_data', 'lyf_pp_convert_body', 99);
add_filter('woocommerce_paypal_payments_patch_order_request_body_data', 'lyf_pp_convert_body', 99);
// Some versions use these names
add_filter('woocommerce_paypal_payments_create_order_request_data', 'lyf_pp_convert_body', 99);
// Order note/meta
add_action('woocommerce_checkout_order_processed', function($order_id){
    $order=wc_get_order($order_id); if(!$order) return;
    if ($order->get_currency()==='KRW' && strpos((string)$order->get_payment_method(),'ppcp')===0){
        $usd=number_format($order->get_total()/lyf_pp_rate(),2,'.','');
        $order->update_meta_data('_lyf_paypal_charged_currency','USD');
        $order->update_meta_data('_lyf_paypal_charged_amount_usd',$usd);
        $order->update_meta_data('_lyf_paypal_krw_usd_rate',lyf_pp_rate());
        $order->add_order_note(sprintf('PayPal KRW not supported: charged USD %s (KRW %s / %s).',$usd,$order->get_total(),lyf_pp_rate()));
        $order->save();
    }
}, 99);
// Checkout notice for Korean shoppers
add_action('woocommerce_review_order_before_payment', function(){
    if (function_exists('get_woocommerce_currency') && get_woocommerce_currency()==='KRW'){
        echo '<p class="lyf-paypal-usd-note">PayPal 결제 시 원화 금액이 고정 환율(1 USD = '.esc_html(number_format(lyf_pp_rate())).' KRW)로 USD로 환산되어 청구됩니다.</p>';
    }
});
