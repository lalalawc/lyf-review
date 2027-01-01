<?php
/* Plugin Name: LYF Cart Drawer */
if (!defined('ABSPATH')) exit;
function lyf_cd_lang(){ return function_exists('pll_current_language') ? (pll_current_language('slug')?:'ko') : 'ko'; }
function lyf_cd_texts(){ $l=lyf_cd_lang(); $t=array(
 'ko'=>array('장바구니','합계','결제하기','계속 쇼핑하기','장바구니가 비어 있습니다','담겼습니다'),
 'ja'=>array('カート','合計','レジへ進む','買い物を続ける','カートは空です','追加しました'),
 'en'=>array('Cart','Total','Checkout','Continue shopping','Your cart is empty','Added to cart'));
 return $t[$l]??$t['ko']; }
function lyf_cd_inner(){
 $t=lyf_cd_texts(); $h='<div class="lyf-cd-inner"><div class="lyf-cd-head"><strong>'.esc_html($t[0]).'</strong><button type="button" class="lyf-cd-close" aria-label="Close">&times;</button></div>';
 if(!function_exists('WC')||!WC()->cart||WC()->cart->is_empty()){ $h.='<p>'.esc_html($t[4]).'</p>'; }
 else { $h.='<ul class="lyf-cd-items">';
  foreach(WC()->cart->get_cart() as $key=>$item){ $p=$item['data']; if(!$p) continue;
   $qty='<span class="lyf-cd-qty" data-key="'.esc_attr($key).'"><button type="button" class="lyf-cd-minus" aria-label="-">&minus;</button><input type="number" min="0" max="99" value="'.intval($item['quantity']).'"><button type="button" class="lyf-cd-plus" aria-label="+">+</button></span>';
   $trash='<button type="button" class="lyf-cd-trash" data-key="'.esc_attr($key).'" aria-label="Delete" title="Delete"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M6 6l1 15h10l1-15M10 11v6M14 11v6"/></svg></button>';
   $h.='<li data-key="'.esc_attr($key).'">'.wp_kses_post($p->get_image(array(56,56))).'<span>'.esc_html($p->get_name()).'<br>'.$qty.$trash.'</span><b>'.wp_kses_post(WC()->cart->get_product_subtotal($p,$item['quantity'])).'</b></li>'; }
  $h.='</ul><div class="lyf-cd-total"><span>'.esc_html($t[1]).'</span><b>'.wp_kses_post(WC()->cart->get_cart_total()).'</b></div>'; }
 if(function_exists('WC')&&WC()->cart&&!WC()->cart->is_empty()) $h.='<a class="lyf-cd-checkout" href="'.esc_url(function_exists('wc_get_checkout_url')?wc_get_checkout_url():home_url('/checkout/')).'">'.esc_html($t[2]).'</a>';
 $h.='<button type="button" class="lyf-cd-continue">'.esc_html($t[3]).'</button></div>';
 return $h; }
add_filter('woocommerce_add_to_cart_fragments',function($f){ $f['.lyf-cd-inner']=lyf_cd_inner(); return $f; });
add_action('wp_footer',function(){ if(is_admin())return; ?>
<style>.lyf-cd{position:fixed;inset:0;z-index:99999;display:none}.lyf-cd.open{display:block}.lyf-cd-bg{position:absolute;inset:0;background:rgba(0,0,0,.45)}.lyf-cd-panel{position:absolute;z-index:2;color:#222;right:0;top:0;height:100%;width:min(380px,92vw);background:#fff;padding:20px;overflow:auto;box-shadow:-8px 0 30px rgba(0,0,0,.2)}.lyf-cd-head{display:flex;justify-content:space-between;font-size:20px}.lyf-cd-close{border:0;background:none;font-size:28px;cursor:pointer}.lyf-cd-items{list-style:none;padding:0}.lyf-cd-items li{display:flex;gap:10px;align-items:center;padding:10px 0;border-bottom:1px solid #eee}.lyf-cd-items img{width:56px;height:56px;object-fit:cover;border-radius:8px}.lyf-cd-items span{flex:1}.lyf-cd-total{display:flex;justify-content:space-between;padding:14px 0;font-size:17px}.lyf-cd-checkout{position:relative;z-index:3;pointer-events:auto;display:block;text-align:center;background:#f6c453;color:#2b2118;font-weight:700;padding:14px;border-radius:999px;text-decoration:none}.lyf-cd-continue{color:#222!important;width:100%;margin-top:10px;padding:12px;border-radius:999px;border:1px solid #ccc;background:#fff;cursor:pointer}.lyf-cd,.lyf-cd *{color:#222}.lyf-cd-checkout{color:#2b2118!important}.lyf-cd-qty button{color:#222!important;background:#fff}.lyf-cd-qty input{color:#222!important;background:#fff;-moz-appearance:textfield}.lyf-cd-qty input::-webkit-outer-spin-button,.lyf-cd-qty input::-webkit-inner-spin-button{-webkit-appearance:none}.lyf-cd-trash{display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;margin-left:6px;padding:0;border:0;border-radius:50%;background:transparent;color:#b3261e;cursor:pointer;vertical-align:middle}.lyf-cd-trash:hover{background:#fdecea}.lyf-cd li[data-lyf-busy="1"]{opacity:.55}</style>
<div class="lyf-cd" id="lyf-cd" aria-hidden="true"><div class="lyf-cd-bg"></div><aside class="lyf-cd-panel"><?php echo lyf_cd_inner(); ?></aside></div>
<script>jQuery(function($){if(window.__lyfCdBound)return;window.__lyfCdBound=1;function open(){ $('#lyf-cd').addClass('open').attr('aria-hidden','false'); }function close(){ $('#lyf-cd').removeClass('open').attr('aria-hidden','true'); }
$(document.body).on('added_to_cart',open);
$(document).on('click','.lyf-cd-close,.lyf-cd-continue,.lyf-cd-bg',close);
$(document).on('click','.lyf-cd-checkout',function(e){var href=$(this).attr('href');if(href){e.preventDefault();window.location.href=href;}});
$(document).on('submit','form.cart',function(e){var f=$(this),btn=f.find('[name=add-to-cart]');if(!btn.length)return;e.preventDefault();var data=f.serializeArray();data.push({name:'product_id',value:btn.val()});$.post('/?wc-ajax=add_to_cart',data,function(r){if(r&&r.error){window.location.href=f.attr('action')||window.location.href;return;}if(r&&r.fragments){$.each(r.fragments,function(k,v){$(k).replaceWith(v);});}open();});});
});</script>
<?php });
