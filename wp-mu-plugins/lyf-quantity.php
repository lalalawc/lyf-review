<?php
/* Plugin Name: LYF Quantity Selectors */
if (!defined('ABSPATH')) exit;

// Drawer quantity update endpoint
add_action('wp_ajax_lyf_cart_qty', 'lyf_cart_qty');
add_action('wp_ajax_nopriv_lyf_cart_qty', 'lyf_cart_qty');
function lyf_cart_qty(){
    if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'])), 'lyf_cart_qty')) wp_send_json_error(array('msg'=>'nonce'), 403);
    if (!function_exists('WC') || !WC()->cart) wp_send_json_error(array('msg'=>'no cart'), 400);
    $key = isset($_POST['key']) ? sanitize_text_field(wp_unslash($_POST['key'])) : '';
    $qty = isset($_POST['qty']) ? max(0, min(99, intval($_POST['qty']))) : 1;
    if ($key === '' || !isset(WC()->cart->get_cart()[$key])) wp_send_json_error(array('msg'=>'bad key'), 400);
    $ok = WC()->cart->set_quantity($key, $qty, true);
    $fragments = apply_filters('woocommerce_add_to_cart_fragments', array());
    if ($ok === false) wp_send_json_error(array('msg'=>'set_quantity failed','fragments'=>$fragments), 409);
    wp_send_json_success(array('fragments' => $fragments, 'count' => WC()->cart->get_cart_contents_count()));
}

add_action('wp_footer', function(){
    if (is_admin()) return;
    $nonce = wp_create_nonce('lyf_cart_qty');
    ?>
<style>
.lyf-qty{display:inline-flex!important;align-items:center;gap:0;border:1px solid #bbb;border-radius:999px;overflow:hidden;background:#fff!important;color:#222!important;vertical-align:middle;opacity:1!important;visibility:visible!important}
.lyf-qty button{width:38px;height:40px;border:0;background:#f3f3f3!important;color:#222!important;font-size:20px;font-weight:700;cursor:pointer;line-height:1;opacity:1!important;pointer-events:auto!important;position:relative;z-index:2;padding:0!important;text-shadow:none!important}
.lyf-qty input{width:46px;height:40px;border:0;text-align:center;font-size:16px;color:#222!important;background:#fff!important;opacity:1!important;-moz-appearance:textfield;appearance:textfield;padding:0!important}
.lyf-qty input::-webkit-outer-spin-button,.lyf-qty input::-webkit-inner-spin-button{-webkit-appearance:none}
.lyf-loop-qty{margin:8px 0}
form.cart .quantity{display:none}
.lyf-cd-qty{display:inline-flex;align-items:center;border:1px solid #ddd;border-radius:999px;overflow:hidden}
.lyf-cd-qty button{width:32px;height:32px;border:0;background:#f3f3f3!important;color:#222!important;font-size:18px;font-weight:700;cursor:pointer;opacity:1!important;pointer-events:auto!important;padding:0!important}
.lyf-cd-qty input{width:36px;height:30px;border:0;text-align:center;color:#222!important;background:#fff}
</style>
<script>
jQuery(function($){
  var nonce = <?php echo wp_json_encode($nonce); ?>; var ajaxurl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
  function qtyHtml(cls, val){ return '<span class="lyf-qty '+cls+'"><button type="button" class="lyf-qty-minus" aria-label="-">−</button><input type="number" min="1" max="99" value="'+(val||1)+'"><button type="button" class="lyf-qty-plus" aria-label="+">+</button></span>'; }
  // Loop cards: insert selector before each ajax add-to-cart button (skip on-card overlay duplicate)
  $('.woocommerce ul.products li.product, .wc-block-grid__product').each(function(){
    var card=$(this), btn=card.find('a.add_to_cart_button.ajax_add_to_cart').not('.ast-on-card-button').first();
    if(!btn.length || card.find('.lyf-loop-qty').length) return;
    btn.before('<div class="lyf-loop-qty">'+qtyHtml('',1)+'</div>');
  });
  // Single product: mirror native quantity input
  $('form.cart').each(function(){
    var f=$(this), native=f.find('input[name=quantity]').first();
    if(!native.length || f.find('.lyf-single-qty').length) return;
    native.closest('.quantity').before(qtyHtml('lyf-single-qty', parseInt(native.val())||1));
  });
  $(document).on('click','.lyf-qty-plus,.lyf-qty-minus',function(){
    var wrap=$(this).closest('.lyf-qty'), input=wrap.find('input'), v=parseInt(input.val())||1;
    v += $(this).hasClass('lyf-qty-plus') ? 1 : -1;
    v = Math.max(1, Math.min(99, v));
    input.val(v).trigger('change');
  });
  $(document).on('change','.lyf-qty input',function(){
    var wrap=$(this).closest('.lyf-qty'), v=Math.max(1,Math.min(99,parseInt($(this).val())||1));
    $(this).val(v);
    if(wrap.hasClass('lyf-single-qty')){ wrap.closest('form.cart').find('input[name=quantity]').val(v); }
    else { var card=wrap.closest('li.product,.wc-block-grid__product'); card.find('a.add_to_cart_button').attr('data-quantity', v); }
  });
  // Drawer quantity/trash: SINGLE handler, keyed by data-key only
  // (2027-01-01 dedupe: the old Code Snippet #8 Store-API handler matched
  // rows by product-name heuristics and raced this ajax handler; it is
  // now inert. Per-key busy flag drops double clicks / double binding.)
  if (!window.__lyfCdQtyBound) {
    window.__lyfCdQtyBound = 1;
    var cdBusy = {}, cdQueued = {};
    function cdApplyFragments(fragments, key) {
      if (!fragments) return;
      $.each(fragments, function(k, val){ $(k).replaceWith(val); });
      // Preserve the shopper's latest desired qty while a queued
      // request is still in flight (fragment carries the older qty).
      if (key && cdQueued[key] !== undefined) {
        $('.lyf-cd-qty[data-key="' + key + '"] input').val(cdQueued[key]);
      }
      // Fragments already carry drawer + header mini-cart; do NOT fire
      // wc_fragment_refresh (that was a second full fragments request,
      // ~1.4s, on every +/- click). Notify listeners locally instead.
      $(document.body).trigger('lyf_cd_updated');
    }
    function cdSetQty(key, v) {
      if (!key) return;
      if (cdBusy[key]) { cdQueued[key] = v; return; } // rapid clicks queue latest, not dropped
      cdBusy[key] = 1;
      $('.lyf-cd-items li[data-key="' + key + '"]').attr('data-lyf-busy', '1');
      var ok = false;
      $.post(ajaxurl, {action: 'lyf_cart_qty', key: key, qty: v, nonce: nonce}, function(r){
        if (r && r.success) { ok = true; cdApplyFragments(r.data.fragments, key); }
      }).fail(function(xhr){
        var r = xhr && xhr.responseJSON;
        if (r && r.data && r.data.fragments) cdApplyFragments(r.data.fragments, key);
        else $(document.body).trigger('wc_fragment_refresh'); // only on hard failure
      }).always(function(){
        delete cdBusy[key];
        $('.lyf-cd-items li[data-key="' + key + '"]').removeAttr('data-lyf-busy');
        if (cdQueued[key] !== undefined) {
          var next = cdQueued[key]; delete cdQueued[key];
          if (next !== v) { cdSetQty(key, next); return; }
        }
        // Drawer edited while on cart/checkout page: that page's table
        // and totals are server/block rendered and would stay stale
        // (old qty at checkout). Reload once the queue drains.
        if (ok && ($('body').hasClass('woocommerce-cart') || $('body').hasClass('woocommerce-checkout'))) {
          window.location.reload();
        }
      });
    }
    $(document).on('click', '.lyf-cd .lyf-cd-qty button', function(){
      var wrap = $(this).closest('.lyf-cd-qty'), input = wrap.find('input');
      var v = parseInt(input.val(), 10) || 0;
      v += $(this).hasClass('lyf-cd-plus') ? 1 : -1;
      v = Math.max(0, Math.min(99, v));
      input.val(v);
      cdSetQty(wrap.attr('data-key'), v);
    });
    $(document).on('click', '.lyf-cd .lyf-cd-trash', function(){
      cdSetQty($(this).attr('data-key'), 0);
    });
    $(document).on('change', '.lyf-cd .lyf-cd-qty input', function(){
      var wrap = $(this).closest('.lyf-cd-qty');
      var v = Math.max(0, Math.min(99, parseInt($(this).val(), 10) || 0));
      $(this).val(v);
      cdSetQty(wrap.attr('data-key'), v);
    });
  }
});
</script>
    <?php
});
