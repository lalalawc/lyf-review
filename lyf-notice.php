<?php
/* Plugin Name: LYF Notice (KO customs bar + social footer)
   Description: Korean-pages-only neutral customs notice (no DDP claim:
   US$150 list-clearance sentence + dispatch/transit) and social links.
   Version: 0.2.0-20261231-v2 */
if (!defined('ABSPATH')) exit;
add_action('wp_body_open',function(){
if(!function_exists('pll_current_language') || pll_current_language('slug')!=='ko')return;
echo '<div class="lyf-notice" style="background:#111;color:#fff;'
.'text-align:center;padding:9px 12px;font-size:14px">';
/* Neutral wording only (2026-12-31 v2): no unconditional DDP/tax-included
   claim; US$150 sentence + dispatch 1-2 / transit 5-12 business days. */
echo '주문 후 1–2영업일 이내 출고 · 배송 5–12영업일 · 미화 150달러 이하 목록통관 시 별도 관세 없음(품목별 상이) · 초과 시 관세·부가세 수령인 부담 가능 · ';
echo '<a href="/pccc-guide/" style="color:#ffd94d">PCCC 필수 안내</a></div>';});
add_action('wp_footer',function(){
echo '<div class="lyf-social" style="text-align:center;padding:14px">';
echo '<a href="https://www.instagram.com/littleyellowflowerh2c/">Instagram</a> · ';
echo '<a href="https://www.facebook.com/littleyellowflowerh2c">Facebook</a> · ';
echo '<a href="https://www.youtube.com/@littleyellowflower-h2c">YouTube</a></div>';});
