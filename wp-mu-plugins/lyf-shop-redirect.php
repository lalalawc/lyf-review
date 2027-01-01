<?php
// Canonical shop redirect (single file; run.sh removes dated duplicate).
add_action('template_redirect', function () {
    if (is_admin()) return;
    $path = isset($_SERVER['REQUEST_URI']) ? parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) : '';
    $map = array('/en/shop'=>'/en/shop-en/','/en/shop/'=>'/en/shop-en/','/ja/shop'=>'/ja/shop-ja/','/ja/shop/'=>'/ja/shop-ja/');
    if (isset($map[$path])) { wp_safe_redirect(site_url($map[$path]).(isset($_SERVER['QUERY_STRING'])&&$_SERVER['QUERY_STRING']!==''?'?'.$_SERVER['QUERY_STRING']:''),301); exit; }
}, 0);
