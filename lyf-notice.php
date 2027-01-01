<?php
/* Plugin Name: LYF Notice (social footer only; topbar merged in lyf-fix) */
if (!defined('ABSPATH')) exit;
add_action('wp_footer',function(){
echo '<div class="lyf-social" style="text-align:center;padding:14px">';
echo '<a href="https://www.instagram.com/littleyellowflowerh2c/">Instagram</a> · ';
echo '<a href="https://www.facebook.com/littleyellowflowerh2c">Facebook</a> · ';
echo '<a href="https://www.youtube.com/@littleyellowflower-h2c">YouTube</a></div>';});
