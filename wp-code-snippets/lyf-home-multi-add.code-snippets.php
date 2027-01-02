<?php

/**
 * LYF 首页多商品一起加购 (Code Snippets #9, active=true, modified 2027-01-01 06:55:30)
 * Synced from lyf-home-multi-add.code-snippets.json export; edit the snippet in WP admin and re-export,
 * do not edit this .php copy independently.
 */

add_action('wp_footer', function () {
    if (is_admin() || !is_front_page()) return;
    $lyf_nonce = wp_create_nonce('wc_store_api');
    ?>
<style>
.lyf-multi-busy{opacity:.55!important;pointer-events:none!important}
</style>
<script>
(function(){
'use strict';
var API='/wp-json/wc/store/v1/cart',NONCE='<?php echo esc_js($lyf_nonce); ?>',busy=false,interacted=false;
var LANG=(document.documentElement.lang||'ko').slice(0,2);var STR={ko:{sel:function(n){return '선택한 '+n+'개 상품 장바구니 담기';},sel1:'선택한 상품 장바구니 담기',busy:'장바구니 담기 중…',fail:function(n){return '일부 상품을 장바구니에 담지 못했습니다 ('+n+'건). 수량을 확인한 뒤 다시 시도해 주세요.';}},ja:{sel:function(n){return '選択した'+n+'点をカートに入れる';},sel1:'選択した商品をカートに入れる',busy:'カートに追加中…',fail:function(n){return '一部の商品をカートに入れられませんでした（'+n+'件）。数量を確認して再度お試しください。';}},en:{sel:function(n){return 'Add '+n+' selected items to cart';},sel1:'Add selected item to cart',busy:'Adding to cart…',fail:function(n){return 'Some items could not be added ('+n+'). Check quantities and try again.';}}};var S=STR[LANG]||STR.ko;
function cards(){return Array.prototype.slice.call(document.querySelectorAll('li.product')).filter(function(c){return btnOf(c)&&qtyOf(c);});}
function btnOf(c){return c.querySelector('a.add_to_cart_button,button.add_to_cart_button');}
function btnsOf(c){return Array.prototype.slice.call(c.querySelectorAll('a.add_to_cart_button,button.add_to_cart_button'));}
function qtyOf(c){return c.querySelector('input.qty,input[type="number"]');}
function idOf(b){if(b.dataset&&b.dataset.product_id)return parseInt(b.dataset.product_id,10);var m=(b.getAttribute('href')||'').match(/[?&]add-to-cart=(\d+)/);return m?parseInt(m[1],10):0;}
function qtyVal(c){var q=qtyOf(c),v=q?parseInt(q.value,10):0;if(isNaN(v)||v<0)v=0;var max=q?parseInt(q.max,10):0;if(max>0&&v>max)v=max;return v;}
function selected(){return cards().filter(function(c){return qtyVal(c)>0;});}
function updateButtons(){var n=selected().length;cards().forEach(function(c){c.querySelectorAll('.lyf-trash-btn').forEach(function(t){t.remove();});btnsOf(c).forEach(function(b){if(!b.dataset.lyfOrig)b.dataset.lyfOrig=b.textContent.trim();if(busy)return;b.textContent=n>=2?S.sel(n):(n===1?S.sel1:b.dataset.lyfOrig);});});}
var updPending=false;function scheduleUpdate(){if(updPending)return;updPending=true;var run=function(){updPending=false;updateButtons();};if(window.requestAnimationFrame)requestAnimationFrame(run);else setTimeout(run,16);}
function syncCard(c){if(!c)return;var on=qtyVal(c)>0;c.dataset.lyfSelected=on?'1':'0';c.classList.toggle('lyf-multi-selected',on);updateButtons();}
function resetCard(c){var q=qtyOf(c);if(q){q.min='0';q.value='0';}syncCard(c);}
function init(){cards().forEach(function(c){var q=qtyOf(c);if(q){q.min='0';if(!interacted)q.value='0';}syncCard(c);});updateButtons();}
function cardOf(el){return el&&el.closest?el.closest('li.product'):null;}
document.addEventListener('input',function(e){var c=cardOf(e.target);if(c&&e.target===qtyOf(c)){interacted=true;syncCard(c);scheduleUpdate();}},true);
document.addEventListener('change',function(e){var c=cardOf(e.target);if(c&&e.target===qtyOf(c)){interacted=true;var q=qtyOf(c);q.value=String(qtyVal(c));syncCard(c);scheduleUpdate();}},true);
document.addEventListener('click',function(e){
  var t=e.target.closest?e.target.closest('button'):null;
  if(!t)return;
  var txt=t.textContent.trim();
  if(txt!=='+'&&txt!=='-'&&txt!=='−')return;
  var c=cardOf(t);if(!c)return;
  e.preventDefault();e.stopPropagation();e.stopImmediatePropagation();
  interacted=true;
  var q=qtyOf(c),v=qtyVal(c)+(txt==='+'?1:-1);
  var max=q?parseInt(q.max,10):0;
  if(v<0)v=0;if(max>0&&v>max)v=max;
  q.min='0';q.value=String(v);
  q.dispatchEvent(new Event('input',{bubbles:true}));
  q.dispatchEvent(new Event('change',{bubbles:true}));
  q.value=String(v);syncCard(c);scheduleUpdate();
},true);
/* Perf 2027-01-01: one batch request for all selected items instead of
   GET cart + N sequential add-item calls (measured warm: ~6.4s -> batch
   2.25s + fragments; each Store API RTT here is ~1.5s). Cookie session
   only -- no Cart-Token (that split visitor cart from drawer, 15:38 fix).
   Batch verified live: 3 items, 207, all 201, items land in cookie cart. */
var nonce=NONCE;
function batchAdd(items){
  var reqs=items.map(function(it){return{method:'POST',path:'/wc/store/v1/cart/add-item',headers:{'Nonce':nonce},body:{id:it.id,quantity:it.qty}};});
  return fetch('/wp-json/wc/store/v1/batch',{method:'POST',credentials:'same-origin',headers:{'Accept':'application/json','Content-Type':'application/json','Nonce':nonce},body:JSON.stringify({requests:reqs})})
  .then(function(r){return r.text().then(function(txt){
    var data=null;try{data=txt?JSON.parse(txt):null;}catch(e){}
    if(r.status===401){var err=new Error('nonce');err.lyfNonce=true;throw err;}
    if(!data||!data.responses)throw new Error('HTTP '+r.status);
    return data.responses;
  });});
}
function refreshNonce(){
  return fetch(API,{credentials:'same-origin',headers:{'Accept':'application/json'}})
  .then(function(r){
    var n=r.headers.get('Nonce');
    if(!r.ok||!n)throw new Error('nonce refresh failed (HTTP '+r.status+')');
    nonce=n;return r.text();
  });
}
/* Batch with per-item validation (GPT 9d1e734 P1): response count must
   match submitted count; sub-responses with 401 (stale nonce) are
   retried once after a verified nonce refresh, only those items --
   already-succeeded items are never resubmitted. Partial success is
   reported item by item by the caller. */
function batchAddChecked(items){
  return batchAdd(items).catch(function(err){
    if(err&&err.lyfNonce)return refreshNonce().then(function(){return batchAdd(items);});
    throw err;
  }).then(function(responses){
    if(!Array.isArray(responses))throw new Error('batch: bad response');
    var retryIdx=[];
    responses.forEach(function(resp,i){if(resp&&resp.status===401)retryIdx.push(i);});
    if(!retryIdx.length)return responses;
    return refreshNonce().then(function(){
      return batchAdd(retryIdx.map(function(i){return items[i];}));
    }).then(function(retryRes){
      retryIdx.forEach(function(origIdx,k){
        if(retryRes&&retryRes[k])responses[origIdx]=retryRes[k];
      });
      return responses;
    });
  });
}
function openCartDrawer(btn){
  return fetch('/?wc-ajax=get_refreshed_fragments',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'time='+Date.now()})
  .then(function(r){return r.json();})
  .then(function(data){if(window.jQuery&&data&&data.fragments){window.jQuery(document.body).trigger('added_to_cart',[data.fragments,data.cart_hash,window.jQuery(btn)]);}else if(window.jQuery){window.jQuery(document.body).trigger('wc_fragment_refresh');}scheduleUpdate();})
  .catch(function(){if(window.jQuery)window.jQuery(document.body).trigger('wc_fragment_refresh');scheduleUpdate();});
}
document.addEventListener('click',function(e){
  var btn=e.target.closest?e.target.closest('a.add_to_cart_button,button.add_to_cart_button'):null;
  if(!btn)return;
  var card=cardOf(btn);
  if(!card||!qtyOf(card))return;
  if(btn.classList.contains('product_type_variable')||btn.classList.contains('product_type_grouped'))return;
  e.preventDefault();e.stopPropagation();e.stopImmediatePropagation();
  if(busy)return;
  interacted=true;
  var list=selected(),fallback=!list.length;
  if(fallback)list=[card];
  var items=list.map(function(c){return{card:c,id:idOf(btnOf(c)),qty:qtyVal(c)||(fallback?1:0)};}).filter(function(it){return it.id>0&&it.qty>0;});
  if(!items.length)return;
  busy=true;
  var allBtns=[];cards().forEach(function(c){btnsOf(c).forEach(function(b){allBtns.push(b);});});
  allBtns.forEach(function(b){b.classList.add('lyf-multi-busy');});
  btn.textContent=S.busy;
  var added=0,failed=[],t0=(window.performance&&performance.now)?performance.now():0;
  batchAddChecked(items).then(function(responses){
    items.forEach(function(it,i){
      var resp=responses[i];
      if(resp&&resp.status>=200&&resp.status<300){added++;resetCard(it.card);}
      else failed.push(resp?((resp.body&&resp.body.message)||('HTTP '+resp.status)):'no response for item '+(i+1));
    });
    if(responses.length!==items.length)failed.push('batch count mismatch: '+responses.length+'/'+items.length);
  }).catch(function(err){failed.push(err.message);}).then(function(){
    try{sessionStorage.setItem('lyf-add-ms',String(Math.round(((window.performance&&performance.now)?performance.now():0)-t0)));}catch(e){}
    busy=false;
    allBtns.forEach(function(b){b.classList.remove('lyf-multi-busy');});
    updateButtons();scheduleUpdate();
    if(added>0){
      document.dispatchEvent(new CustomEvent('lyf-cart-updated'));
      openCartDrawer(btn);
    }
    if(failed.length)alert(S.fail(failed.length));
  });
},true);
init();
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);
setTimeout(init,300);setTimeout(init,900);
})();
</script>
    <?php
}, 100);
