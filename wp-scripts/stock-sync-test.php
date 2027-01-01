<?php
// Standalone: php wp-scripts/stock-sync-test.php
define('ABSPATH', '/tmp/');
function add_action() {}
function add_filter() {}
require dirname(__DIR__) . '/wp-mu-plugins/lyf-stock-sync.php';
$map10 = array(10=>10,31=>10,32=>10);
$cases = array(
    array(array(10=>9,31=>9,32=>10), $map10, 10, 8, 'two concurrent sales'),
    array(array(10=>15,31=>15,32=>15), $map10, 10, 15, 'common bulk restock'),
    array(array(10=>9,31=>10,32=>10), null, null, 9, 'first baseline no invent'),
    array(array(10=>9,31=>9,32=>9), $map10, 10, 7, 'three sales summed'),
    array(array(10=>11,31=>10,32=>10), $map10, 10, 11, 'single restock'),
);
$fail = 0;
foreach ($cases as $c) {
    $got = lyf_stock_compute_new($c[0], $c[1], $c[2]);
    $ok = ($got === $c[3]);
    if (!$ok) $fail++;
    echo ($ok ? 'PASS' : 'FAIL') . " {$c[4]}: got $got want {$c[3]}\n";
}
exit($fail ? 1 : 0);
