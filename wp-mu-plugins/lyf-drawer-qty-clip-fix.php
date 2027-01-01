<?php
/* Plugin Name: LYF Drawer Quantity Span Fix 20261231
   Drawer quantity digits clipped at top in native number input.
   Fix: display quantity in a span (flex-centered, line-height normal),
   keep the original input hidden so existing +/- JS keeps working. */
if (!defined('ABSPATH')) exit;

add_action('wp_footer', function () {
    if (is_admin()) return;
    ?>
<style id="lyf-drawer-qty-span-fix">
.lyf-cd .lyf-cd-qty{
  display:inline-flex!important;align-items:center!important;
  height:auto!important;min-height:36px!important;line-height:normal!important;
  overflow:visible!important;box-sizing:border-box!important;
}
.lyf-cd .lyf-cd-qty button{
  flex:0 0 34px!important;width:34px!important;height:36px!important;min-height:36px!important;
  margin:0!important;padding:0!important;line-height:1!important;
  display:flex!important;align-items:center!important;justify-content:center!important;
  box-sizing:border-box!important;
}
.lyf-cd .lyf-cd-qty input[type="number"]{
  display:none!important;
}
.lyf-cd .lyf-cd-qty .lyf-cd-qty-value{
  flex:0 0 40px!important;width:40px!important;height:36px!important;
  display:flex!important;align-items:center!important;justify-content:center!important;
  font-size:16px!important;line-height:1!important;color:#222!important;
  background:#fff!important;box-sizing:border-box!important;
}
</style>
<script id="lyf-drawer-qty-span-fix-js">
(function(){
  function convert(scope){
    (scope||document).querySelectorAll('.lyf-cd .lyf-cd-qty').forEach(function(wrap){
      var input=wrap.querySelector('input[type="number"]');
      if(!input) return;
      var spans=wrap.querySelectorAll('.lyf-cd-qty-value');
      for(var i=1;i<spans.length;i++) spans[i].remove();
      var span=spans[0]||null;
      if(!span){
        span=document.createElement('span');
        span.className='lyf-cd-qty-value';
        span.setAttribute('aria-live','polite');
        input.parentNode.insertBefore(span,input);
      }
      if(span.textContent!==input.value) span.textContent=input.value;
    });
  }
  function sync(){ convert(document); }
  document.addEventListener('DOMContentLoaded',sync);
  document.addEventListener('click',function(e){
    if(e.target.closest && e.target.closest('.lyf-cd-qty button')) setTimeout(sync,0);
  },true);
  document.addEventListener('change',function(e){
    if(e.target.matches && e.target.matches('.lyf-cd-qty input')) sync();
  },true);
  if(window.MutationObserver){
    new MutationObserver(function(){ sync(); }).observe(document.documentElement,{childList:true,subtree:true});
  }
  sync();
})();
</script>
    <?php
}, 10000);
