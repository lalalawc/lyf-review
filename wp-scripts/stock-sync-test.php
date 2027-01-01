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
    // Baseline corruption / torn writes (GPT fad8a468 P1): never invent.
    array(array(10=>15,31=>15,32=>15), array(10=>9,31=>10,32=>10), null, 15, 'last lost, unequal map'),
    array(array(10=>15,31=>15,32=>15), array(10=>10,31=>10), 10, 15, 'partial map'),
    array(array(10=>9,31=>9,32=>10), $map10, null, 8, 'last lost, uniform map two sales'),
    array(array(10=>15,31=>15,32=>15), $map10, null, 15, 'last lost, uniform map bulk'),
    array(array(10=>9,31=>10,32=>10), array(10=>'x',31=>10,32=>10), 10, 9, 'non-numeric map entry'),
    array(array(10=>9,31=>9,32=>9), array(10=>9,31=>10,32=>10), 9, 9, 'torn write last new map old'),
    array(array(), $map10, 10, 0, 'empty vals'),
    // last vs complete uniform map disagreement (GPT b12837d P1).
    array(array(10=>14,31=>15,32=>15), $map10, 15, 14, 'last 15 map 10 torn write'),
    array(array(10=>14,31=>15,32=>15), array(10=>15,31=>15,32=>15), 10, 14, 'last 10 map 15 torn write'),
    array(array(10=>10,31=>10,32=>10), $map10, 10, 10, 'repeat sync idempotent'),
    array(array(10=>8,31=>8,32=>8), array(10=>8,31=>8,32=>8), 8, 8, 'repeat sync after sale'),
);
$fail = 0;
foreach ($cases as $c) {
    $got = lyf_stock_compute_new($c[0], $c[1], $c[2]);
    $ok = ($got === $c[3]);
    if (!$ok) $fail++;
    echo ($ok ? 'PASS' : 'FAIL') . " {$c[4]}: got $got want {$c[3]}\n";
}
exit($fail ? 1 : 0);
