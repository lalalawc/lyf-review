/*lyf-final-v4 permalink*/
(function(){
function init(){
document.querySelectorAll('quick-add-component form[action="/cart/add"]').forEach(function(f){
var card=f.closest('product-card');if(!card||card.dataset.lyfV4)return;
var qa=f.closest('quick-add-component');var btn=f.querySelector('button[name="add"]');var price=card.querySelector('product-price');var idInp=f.querySelector('input[name="id"]');var gal=card.querySelector('.card-gallery');
if(!qa||!btn||!price||!idInp||!gal)return;card.dataset.lyfV4='1';gal.style.position='relative';
var w=document.createElement('span');w.className='lyf-qty-v4';
w.style.cssText='display:inline-flex;width:104px;max-width:104px;height:36px;min-height:36px;max-height:36px;align-items:center;justify-content:space-between;border:0;border-radius:999px;background:#fff;position:absolute;right:8px;bottom:8px;z-index:6;box-shadow:none;box-sizing:border-box';
w.innerHTML='<button type="button" aria-label="minus" style="width:28px;height:34px;border:0;background:none;font-size:16px;cursor:pointer;color:#222;padding:0">-</button><input type="text" inputmode="numeric" pattern="[0-9]*" value="0" style="width:32px;height:34px;border:0;text-align:center;color:#222;background:transparent;appearance:textfield;padding:0;margin:0"><button type="button" aria-label="plus" style="width:28px;height:34px;border:0;background:none;font-size:16px;cursor:pointer;color:#222;padding:0">+</button>';
var inp=w.querySelector('input');function sync(v){inp.value=Math.max(0,Math.min(99,parseInt(v)||0));}
w.children[0].addEventListener('click',function(e){e.preventDefault();e.stopPropagation();sync((parseInt(inp.value)||0)-1);},true);
w.children[2].addEventListener('click',function(e){e.preventDefault();e.stopPropagation();sync((parseInt(inp.value)||0)+1);},true);
inp.addEventListener('change',function(){sync(inp.value);});
w.addEventListener('click',function(e){e.stopPropagation();});
gal.appendChild(w);qa.style.opacity='1';
var wrap=btn.closest('add-to-cart-component')||btn;
wrap.style.cssText='display:block;width:100%;margin-top:6px;position:relative;z-index:3';
btn.removeAttribute('form');btn.type='button';btn.classList.add('lyf-add-v4');btn.dataset.lyfId=idInp.value;btn._lyfInp=inp;
btn.style.cssText='width:100%!important;display:flex!important;align-items:center;justify-content:center;gap:6px;padding:10px 12px;border-radius:999px;cursor:pointer;position:relative!important;inset:auto!important;opacity:1!important;height:auto!important;pointer-events:auto!important;background:#222;color:#fff;border:0;font-size:15px';
price.parentNode.insertBefore(wrap,price.nextSibling);
});
}
function go(btn){
if(btn.disabled)return;btn.disabled=true;var label=btn.textContent;btn.textContent='장바구니에 담는 중...';
var items=[];var seen={};document.querySelectorAll('button.lyf-add-v4').forEach(function(b){var q=b._lyfInp?Math.max(0,Math.min(99,parseInt(b._lyfInp.value)||0)):0;if(q>0&&b.dataset.lyfId){if(seen[b.dataset.lyfId]){seen[b.dataset.lyfId].quantity+=q;}else{var it={id:Number(b.dataset.lyfId),quantity:q};seen[b.dataset.lyfId]=it;items.push(it);}}});if(!items.length){items=[{id:Number(btn.dataset.lyfId),quantity:1}];}
fetch('/cart/add.js',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json'},body:JSON.stringify({items:items})}).then(function(r){if(!r.ok)throw new Error('add failed');window.location.href='/cart';}).catch(function(){btn.disabled=false;btn.textContent=label;alert('장바구니에 담지 못했습니다. 다시 시도해 주세요.');});
}
document.addEventListener('pointerdown',function(e){
var btn=e.target.closest?e.target.closest('button.lyf-add-v4'):null;if(!btn)return;
e.preventDefault();e.stopPropagation();e.stopImmediatePropagation();go(btn);
},true);
document.addEventListener('click',function(e){
var btn=e.target.closest?e.target.closest('button.lyf-add-v4'):null;if(!btn)return;
e.preventDefault();e.stopPropagation();e.stopImmediatePropagation();
},true);
document.addEventListener('submit',function(e){if(e.target.closest&&e.target.closest('quick-add-component')){e.preventDefault();e.stopPropagation();}},true);
if(document.readyState!=='loading')init();else document.addEventListener('DOMContentLoaded',init);
new MutationObserver(init).observe(document.body,{childList:true,subtree:true});
})();
