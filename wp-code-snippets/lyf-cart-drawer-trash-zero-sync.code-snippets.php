<?php

/**
 * LYF 购物车抽屉删除与数量归零同步修复
 */
add_action('wp_footer', function () {
if (is_admin()) return;
$lyf_nonce = wp_create_nonce('wc_store_api');
?>
<style>.lyf-trash-btn{display:inline-flex!important;align-items:center;justify-content:center;width:32px;height:32px;margin-left:4px;padding:0!important;border:0!important;border-radius:50%;background:transparent!important;color:#b3261e!important;cursor:pointer;vertical-align:middle;flex:none}.lyf-trash-btn:hover{background:#fdecea!important}.lyf-trash-btn svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}.lyf-cart-empty{display:block;width:100%;padding:24px 0;text-align:center;color:#666}</style>
<script>
(function(){
'use strict';
var API='/wp-json/wc/store/v1/cart',NONCE='<?php echo esc_js($lyf_nonce); ?>',busy=false;
function norm(s){return (s||'').replace(/<[^>]*>/g,'').replace(/\s+/g,'').toLowerCase();}
function money(v,t){var m=(t&&t.currency_minor_unit)||0;var n=Number(v||0)/Math.pow(10,m);return ((t&&t.currency_prefix)||'₩')+' '+n.toLocaleString('ko-KR',{minimumFractionDigits:m,maximumFractionDigits:m});}
function isMinus(b){var t=b.textContent.trim();return t.length===1&&'-−–'.indexOf(t)>-1;}
function isPlus(b){return b.textContent.trim()==='+';}
function rowOf(btn){var el=btn;for(var j=0;j<10&&el;j++){el=el.parentElement;if(!el||el===document.body)break;if(el.textContent.indexOf('합계')>-1)break;var hasPlus=false,bs=el.querySelectorAll('button');for(var k=0;k<bs.length;k++)if(isPlus(bs[k]))hasPlus=true;if(hasPlus&&el.querySelector('img')&&el.textContent.indexOf('장바구니 담기')<0&&el.textContent.indexOf('₩')>-1)return el;}return null;}
function rows(){var out=[],btns=document.querySelectorAll('button');for(var i=0;i<btns.length;i++){if(!isMinus(btns[i]))continue;var r=rowOf(btns[i]);if(r&&out.indexOf(r)<0)out.push(r);}return out;}
function qtyEl(row){var els=row.querySelectorAll('*');for(var i=0;i<els.length;i++)if(/^\d+$/.test(els[i].textContent.trim())&&els[i].children.length===0)return els[i];return null;}
function priceEl(scope){var els=scope.querySelectorAll('*'),best=null;for(var i=0;i<els.length;i++){var t=els[i].textContent.trim();if(/₩\s*[\d,]+$/.test(t)&&(!best||t.length<best.textContent.trim().length))best=els[i];}return best;}
function totalEl(){var rs=rows(),els=document.querySelectorAll('*'),best=null;for(var i=0;i<els.length;i++){var t=els[i].textContent.trim();if(!/^₩\s*[\d,]+$/.test(t))continue;if(rs.some(function(r){return r.contains(els[i]);}))continue;var el=els[i],near=false;for(var j=0;j<4&&el;j++){el=el.parentElement;if(el&&el.textContent.indexOf('합계')>-1&&el.textContent.length<120){near=true;break;}}if(near)best=els[i];}return best;}
function matchItem(row,cart){var rt=norm(row.textContent),items=(cart&&cart.items)||[];for(var i=0;i<items.length;i++)if(rt.indexOf(norm(items[i].name))>-1)return items[i];return null;}
function getCart(){return fetch(API,{credentials:'same-origin',headers:{'Accept':'application/json'}}).then(function(r){var nonce=r.headers.get('Nonce')||NONCE;var token=r.headers.get('Cart-Token')||'';return r.json().then(function(cart){return{cart:cart,nonce:nonce,token:token};});});}
function mutate(method,path,body,g){var h={'Accept':'application/json','Nonce':g.nonce};if(body)h['Content-Type']='application/json';if(g.token)h['Cart-Token']=g.token;return fetch(API+path,{method:method,credentials:'same-origin',headers:h,body:body?JSON.stringify(body):undefined}).then(function(r){return r.text().then(function(txt){var cart=null;try{cart=txt?JSON.parse(txt):null;}catch(e){}if(!r.ok)throw new Error(r.status+' '+((cart&&cart.message)||'cart error'));if(cart&&cart.items)return cart;return getCart().then(function(fresh){return fresh.cart;});});});}
function syncUI(cart,row,removed){if(row&&removed)row.remove();var total=totalEl();if(total&&cart.totals)total.textContent=money(cart.totals.total_items!=null?cart.totals.total_items:cart.totals.total_price,cart.totals);if(!cart.items||cart.items.length===0){var links=document.querySelectorAll('a[href*="/checkout"]');links.forEach(function(co){if(norm(co.textContent).indexOf('결제하기')>-1){var el=co;for(var j=0;j<8&&el;j++){el=el.parentElement;if(el&&el.textContent.indexOf('합계')>-1&&el.textContent.length<400){co.style.opacity='.45';co.style.pointerEvents='none';co.setAttribute('aria-disabled','true');if(total&&!el.querySelector('.lyf-cart-empty')){var p=document.createElement('p');p.className='lyf-cart-empty';p.textContent='장바구니가 비어 있습니다.';total.parentElement.parentElement.insertBefore(p,total.parentElement);}break;}}}});}
if(window.jQuery)window.jQuery(document.body).trigger('wc_fragment_refresh');document.dispatchEvent(new CustomEvent('lyf-cart-updated',{detail:cart}));}
function doChange(row,newQty){if(busy||!row)return;busy=true;row.style.opacity='.55';getCart().then(function(g){var item=matchItem(row,g.cart);if(!item)throw new Error('item not found');if(newQty<=0)return mutate('DELETE','/items/'+encodeURIComponent(item.key),null,g).then(function(cart){syncUI(cart,row,true);});return mutate('POST','/update-item',{key:item.key,quantity:newQty},g).then(function(cart){var u=null;cart.items.forEach(function(it){if(it.key===item.key)u=it;});var q=qtyEl(row);if(q&&u)q.textContent=u.quantity;var p=priceEl(row);if(p&&u)p.textContent=money(u.totals.line_total,u.totals);syncUI(cart,null,false);});}).catch(function(err){alert('장바구니 업데이트에 실패했습니다. 새로고침 후 다시 시도해 주세요.');}).finally(function(){busy=false;if(row)row.style.opacity='';enhance();});}
function enhance(){rows().forEach(function(row){if(row.querySelector('.lyf-trash-btn'))return;var btn=document.createElement('button');btn.type='button';btn.className='lyf-trash-btn';btn.title='삭제';btn.setAttribute('aria-label','삭제');btn.innerHTML='<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M8 6V4h8v2M6 6l1 15h10l1-15M10 11v6M14 11v6"/></svg>';var q=qtyEl(row),host=q?q.parentElement:row;if(host&&host!==row)host.appendChild(btn);else row.appendChild(btn);});}
document.addEventListener('click',function(e){var trash=e.target.closest?e.target.closest('.lyf-trash-btn'):null;if(trash){var rs=rows();for(var i=0;i<rs.length;i++)if(rs[i].contains(trash)){e.preventDefault();e.stopPropagation();e.stopImmediatePropagation();doChange(rs[i],0);return;}}
var btn=e.target.closest?e.target.closest('button'):null;if(!btn||(!isMinus(btn)&&!isPlus(btn)))return;var row=rowOf(btn);if(!row)return;e.preventDefault();e.stopPropagation();e.stopImmediatePropagation();var q=qtyEl(row),cur=q?parseInt(q.textContent,10):1;doChange(row,isMinus(btn)?cur-1:cur+1);},true);
var timer=null;new MutationObserver(function(){clearTimeout(timer);timer=setTimeout(enhance,200);}).observe(document.documentElement,{childList:true,subtree:true});
setInterval(enhance,1000);
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',enhance);else enhance();
})();
</script>
<?php
}, 99);
