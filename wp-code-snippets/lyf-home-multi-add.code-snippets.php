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
/* Idempotency / timeout reconcile (GPT P2-11): Store API batch has no
   idempotency key, so a timed-out batch may have landed server-side.
   Never blindly resend the whole batch. Baseline cart quantities are
   read before adding; on timeout/network/5xx/count-mismatch the cart
   is re-read and compared per product -- landed items count as added,
   only the verified-missing remainder is retried (once). 401 (stale
   nonce) is definitively not processed, so only those items retry
   after a verified nonce refresh. If the cart cannot be read, items
   are "uncertain": no retry, drawer opens so the buyer sees truth. */
function fetchTimeout(url,opts,ms){
  if(!window.AbortController)return fetch(url,opts);
  var ctrl=new AbortController(),timer=setTimeout(function(){ctrl.abort();},ms);
  opts=opts||{};opts.signal=ctrl.signal;
  return fetch(url,opts).then(function(r){clearTimeout(timer);return r;},
    function(err){clearTimeout(timer);
      if(err&&err.name==='AbortError'){var e=new Error('timeout');e.lyfTimeout=true;throw e;}
      throw err;});
}
/* GET cart: refreshes nonce, returns {id:qty} map or null. */
function getCartQuantities(){
  return fetchTimeout(API,{credentials:'same-origin',headers:{'Accept':'application/json'}},15000)
  .then(function(r){
    var n=r.headers.get('Nonce');if(n)nonce=n;
    if(!r.ok)throw new Error('cart HTTP '+r.status);
    return r.json();
  }).then(function(cart){
    var map={};
    ((cart&&cart.items)||[]).forEach(function(it){
      map[it.id]=(map[it.id]||0)+(it.quantity||0);
    });
    return map;
  }).catch(function(){return null;});
}
function refreshNonce(){
  return getCartQuantities().then(function(map){
    if(map===null)throw new Error('nonce refresh failed');
    return map;
  });
}
function batchAdd(items){
  var reqs=items.map(function(it){return{method:'POST',path:'/wc/store/v1/cart/add-item',headers:{'Nonce':nonce},body:{id:it.id,quantity:it.qty}};});
  return fetchTimeout('/wp-json/wc/store/v1/batch',{method:'POST',credentials:'same-origin',headers:{'Accept':'application/json','Content-Type':'application/json','Nonce':nonce},body:JSON.stringify({requests:reqs})},20000)
  .then(function(r){return r.text().then(function(txt){
    var data=null;try{data=txt?JSON.parse(txt):null;}catch(e){}
    if(r.status===401){var err=new Error('nonce');err.lyfNonce=true;throw err;}
    if(!data||!data.responses){
      var e2=new Error('HTTP '+r.status);
      e2.lyfAmbiguous=!(r.status>=400&&r.status<500);
      throw e2;
    }
    return data.responses;
  });});
}
/* Returns per-item results [{ok,message,uncertain}] aligned to items.
   items must be merged by id (caller does) for quantity accounting. */
function batchAddChecked(items,baseline){
  var results=items.map(function(){return null;});
  var confirmed={};/* qty confirmed added beyond baseline, per id */
  function expectedQty(id){return ((baseline&&baseline[id])||0)+(confirmed[id]||0);}
  function markOk(i,qty){results[i]={ok:true};confirmed[items[i].id]=(confirmed[items[i].id]||0)+qty;}
  function markFail(i,msg,uncertain){results[i]={ok:false,message:msg,uncertain:!!uncertain};}
  function reconcile(idxs,flags,causeMsg){
    if(!baseline){
      idxs.forEach(function(i){markFail(i,causeMsg,true);});
      return Promise.resolve();
    }
    return getCartQuantities().then(function(now){
      if(!now){
        idxs.forEach(function(i){markFail(i,causeMsg,true);});
        return;
      }
      var missing=[];
      idxs.forEach(function(i){
        var delta=(now[items[i].id]||0)-expectedQty(items[i].id);
        if(delta>=items[i].qty){markOk(i,delta);}
        else{
          if(delta>0){confirmed[items[i].id]=(confirmed[items[i].id]||0)+delta;
            items[i].qty-=delta;items[i].lyfPartial=true;}
          missing.push(i);
        }
      });
      if(!missing.length)return;
      if(flags.reconcileRetried){
        missing.forEach(function(i){
          markFail(i,items[i].lyfPartial?'partial: remainder not added':causeMsg,false);
        });
        return;
      }
      /* Retry ONLY the verified-missing remainder, never the batch. */
      flags.reconcileRetried=true;
      return attempt(missing,flags);
    });
  }
  function attempt(idxs,flags){
    return batchAdd(idxs.map(function(i){return items[i];})).then(function(responses){
      if(!Array.isArray(responses)||responses.length!==idxs.length){
        return reconcile(idxs,flags,'batch count mismatch');
      }
      var authRetry=[],ambiguous=[],chain=Promise.resolve();
      responses.forEach(function(resp,k){
        var i=idxs[k];
        if(resp&&resp.status>=200&&resp.status<300)markOk(i,items[i].qty);
        else if(resp&&resp.status===401)authRetry.push(i);
        else if(!resp||resp.status>=500)ambiguous.push(i);
        else markFail(i,(resp.body&&resp.body.message)||('HTTP '+resp.status),false);
      });
      if(authRetry.length){
        chain=chain.then(function(){
          if(flags.authRetried){
            authRetry.forEach(function(i){markFail(i,'HTTP 401',false);});
            return;
          }
          flags.authRetried=true;
          return refreshNonce().then(function(){return attempt(authRetry,flags);},
            function(err){authRetry.forEach(function(i){markFail(i,err.message,false);});});
        });
      }
      if(ambiguous.length){
        chain=chain.then(function(){return reconcile(ambiguous,flags,'add result unknown');});
      }
      return chain;
    }).catch(function(err){
      if(err&&err.lyfNonce&&!flags.authRetried){
        flags.authRetried=true;
        return refreshNonce().then(function(){return attempt(idxs,flags);},
          function(e){idxs.forEach(function(i){markFail(i,e.message,false);});});
      }
      if(err&&(err.lyfTimeout||err.lyfAmbiguous||err instanceof TypeError)){
        return reconcile(idxs,flags,err.message);
      }
      idxs.forEach(function(i){markFail(i,err.message,false);});
    });
  }
  return attempt(items.map(function(_,i){return i;}),
    {authRetried:false,reconcileRetried:false}).then(function(){
      return results.map(function(r){return r||{ok:false,message:'no result',uncertain:true};});
    });
}
function openCartDrawer(btn){
  return fetchTimeout('/?wc-ajax=get_refreshed_fragments',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:'time='+Date.now()},15000)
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
  /* Merge by product id: quantity reconcile accounts per id. */
  var items=[],byId={};
  list.forEach(function(c){
    var id=idOf(btnOf(c)),qty=qtyVal(c)||(fallback?1:0);
    if(!(id>0&&qty>0))return;
    if(byId[id]){byId[id].qty+=qty;byId[id].cards.push(c);}
    else{var it={cards:[c],id:id,qty:qty};byId[id]=it;items.push(it);}
  });
  if(!items.length)return;
  busy=true;
  var allBtns=[];cards().forEach(function(c){btnsOf(c).forEach(function(b){allBtns.push(b);});});
  allBtns.forEach(function(b){b.classList.add('lyf-multi-busy');});
  btn.textContent=S.busy;
  var added=0,failed=[],uncertain=false,t0=(window.performance&&performance.now)?performance.now():0;
  /* Baseline first (also refreshes nonce): required to tell a landed
     timed-out add from a pre-existing cart quantity. Null baseline =>
     ambiguous results stay uncertain and are never retried. */
  getCartQuantities().then(function(baseline){
    return batchAddChecked(items,baseline);
  }).then(function(results){
    items.forEach(function(it,i){
      var r=results[i];
      if(r&&r.ok){added++;it.cards.forEach(resetCard);}
      else{failed.push((r&&r.message)||'no result');if(r&&r.uncertain)uncertain=true;}
    });
  }).catch(function(err){failed.push(err.message);uncertain=true;}).then(function(){
    try{sessionStorage.setItem('lyf-add-ms',String(Math.round(((window.performance&&performance.now)?performance.now():0)-t0)));}catch(e){}
    busy=false;
    allBtns.forEach(function(b){b.classList.remove('lyf-multi-busy');});
    updateButtons();scheduleUpdate();
    if(added>0||uncertain){
      /* Uncertain: open the drawer so the buyer sees the actual cart
         instead of blind-retrying and duplicating items. */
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
