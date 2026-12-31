<?php
add_action('wp_body_open',function(){
if(!function_exists('pll_current_language') || pll_current_language('slug')!=='ko')return;
echo '<div class="lyf-notice" style="background:#111;color:#fff;'
.'text-align:center;padding:9px 12px;font-size:14px">';
echo '$150 이하 목록통관 시 별도 관세 없음(품목별 상이) · 초과 시 관세·부가세 수령인 부담 가능 · ';
echo '<a href="/pccc-guide/" style="color:#ffd94d">PCCC 필수 안내</a></div>';});
add_action('wp_footer',function(){
echo '<div class="lyf-social" style="text-align:center;padding:14px">';
echo '<a href="https://www.instagram.com/littleyellowflowerh2c/">Instagram</a> · ';
echo '<a href="https://www.facebook.com/littleyellowflowerh2c">Facebook</a> · ';
echo '<a href="https://www.youtube.com/@littleyellowflower-h2c">YouTube</a></div>';});
