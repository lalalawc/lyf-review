<?php
// Remove cream/sound/mini/gift series nav items from ALL WP menus (ko/ja/en, primary+footer).
// tan 2027-01-02: no series now, only homepage products. Idempotent.
// Run on VM after DB backup:
//   sudo -u www-data wp --path=/var/www/wp-test eval-file wp-remove-series-nav.php
$patterns = [
    // titles ko/ja/en + chinese (browser-translated screenshot)
    '크림 컬렉션','크림 라인','사운드 컬렉션','사운드 라인','미니 컬렉션','미니 라인','선물 세트','기프트 세트',
    'クリームライン','サウンドライン','ミニライン','ギフトセット',
    'Cream Line','Sound Line','Mini Line','Gift Set','Cream Collection','Sound Collection','Mini Collection','Gift Sets',
    '奶油系列','声音收藏','迷你系列','礼盒套装',
];
$slug_parts = ['cream-line','sound-line','mini-line','gift-set','cream-collection','sound-collection','mini-collection','gift-sets'];
$removed = 0; $kept = 0; $backup = [];
foreach (wp_get_nav_menus() as $menu) {
    $items = wp_get_nav_menu_items($menu->term_id) ?: [];
    echo "MENU {$menu->name} ({$menu->slug}) items=" . count($items) . "\n";
    foreach ($items as $it) {
        $title = trim($it->title);
        $url = (string)$it->url;
        $hit = in_array($title, $patterns, true);
        if (!$hit) foreach ($slug_parts as $s) { if (strpos($url, $s) !== false) { $hit = true; break; } }
        if ($hit) {
            $backup[] = ['menu'=>$menu->slug,'id'=>$it->ID,'title'=>$title,'url'=>$url,'type'=>$it->type,'object'=>$it->object,'object_id'=>$it->object_id];
            wp_delete_post($it->ID, true);
            echo "REMOVED [{$menu->slug}] $title $url\n";
            $removed++;
        } else {
            echo "KEPT [{$menu->slug}] $title $url\n";
            $kept++;
        }
    }
}
if ($backup) update_option('lyf_series_nav_backup_20270102', $backup, false);
// verify: no series item remains in any menu
$remain = 0;
foreach (wp_get_nav_menus() as $menu) {
    foreach ((wp_get_nav_menu_items($menu->term_id) ?: []) as $it) {
        if (in_array(trim($it->title), $patterns, true)) $remain++;
        foreach ($slug_parts as $s) if (strpos((string)$it->url, $s) !== false) $remain++;
    }
}
echo "REMOVED=$removed KEPT=$kept REMAIN=$remain\n";
echo $remain === 0 ? "WP SERIES NAV OK\n" : "WP SERIES NAV FAIL remain=$remain\n";
exit($remain === 0 ? 0 : 1);
