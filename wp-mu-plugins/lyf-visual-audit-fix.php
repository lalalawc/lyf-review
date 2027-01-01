<?php
/* Plugin Name: LYF Visual Audit Fix 20261231
   - Mobile touch targets for quantity +/- (44px), topbar wrapping
   - Drawer: sticky checkout button, hide checkout when cart empty,
     PayPal KRW->USD note under checkout (same rate filter as lyf-paypal-usd)
   Does NOT touch payment gateways / UseePay. */
if (!defined('ABSPATH')) exit;

add_action('wp_footer', function () {
    if (is_admin()) return;
    // Use the exact runtime rate used by PayPal conversion, including its
    // cached market rate and merchant buffer. The filter fallback is only
    // for installations where the conversion plugin is not loaded.
    $rate = function_exists('lyf_pp_rate')
        ? (float) lyf_pp_rate()
        : (float) apply_filters('lyf_paypal_krw_usd_rate', 1450.0);
    $is_krw = function_exists('get_woocommerce_currency') && get_woocommerce_currency() === 'KRW';
    ?>
<style>
.lyf-qty button{width:44px!important;height:44px!important;min-width:44px}
.lyf-qty input{width:48px!important;height:44px!important}
.lyf-cd-qty button{width:40px!important;height:40px!important;min-width:40px}
.lyf-cd-qty input{width:40px!important;height:40px!important}
.lyf-cd-panel{display:flex;flex-direction:column}
.lyf-cd-inner{display:flex;flex-direction:column;flex:1}
.lyf-cd-checkout{position:sticky!important;bottom:0;margin-top:auto;box-shadow:0 -6px 18px rgba(0,0,0,.12)}
.lyf-pp-usd-note{font-size:12px;color:#5c5147;text-align:center;margin:8px 0 0;line-height:1.5}
@media (max-width:640px){
  .lyf-topbar{font-size:12px!important;padding:8px 12px!important;line-height:1.55;justify-content:center;text-align:center}
  .lyf-topbar-msg{flex:1 1 100%}
  .lyf-langbar{justify-content:center}
  .lyf-cd-panel{width:100vw!important;max-width:100vw}
}
</style>
<script>
jQuery(function($){
  var ppNote = <?php echo $is_krw ? wp_json_encode('PayPal 결제 시 원화 금액이 환율(1 USD ≈ ' . number_format($rate) . ' KRW)로 USD로 환산되어 청구됩니다.') : 'null'; ?>;
  function tidyDrawer(){
    var inner = $('#lyf-cd .lyf-cd-inner');
    if(!inner.length) return;
    var hasItems = inner.find('.lyf-cd-items li').length > 0;
    inner.find('.lyf-cd-checkout').toggle(hasItems);
    if(ppNote && hasItems && !inner.find('.lyf-pp-usd-note').length){
      inner.find('.lyf-cd-checkout').after('<p class="lyf-pp-usd-note"></p>');
      inner.find('.lyf-pp-usd-note').text(ppNote);
    }
  }
  $(document.body).on('added_to_cart wc_fragments_refreshed lyf_cd_updated', function(){ setTimeout(tidyDrawer, 50); });
  tidyDrawer();
});
</script>
    <?php
}, 99);

// Same PayPal KRW->USD note on the cart page (checkout already has it via lyf-paypal-usd)
add_action('woocommerce_cart_totals_before_order_total', function () {
    if (function_exists('get_woocommerce_currency') && get_woocommerce_currency() === 'KRW') {
        $rate = (float) apply_filters('lyf_paypal_krw_usd_rate', 1450.0);
        echo '<tr><td colspan="2"><p class="lyf-pp-usd-note">PayPal 결제 시 원화 금액이 고정 환율(1 USD = '
            . esc_html(number_format($rate)) . ' KRW)로 USD로 환산되어 청구됩니다.</p></td></tr>';
    }
});
