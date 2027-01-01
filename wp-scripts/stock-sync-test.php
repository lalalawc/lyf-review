<?php
// Standalone: php wp-scripts/stock-sync-test.php
define('ABSPATH', '/tmp/');
$GLOBALS['lyf_hooks'] = array(); $GLOBALS['lyf_opts'] = array();
$GLOBALS['lyf_order_status'] = 'pending'; $GLOBALS['lyf_scheduled'] = array();
function add_action($hook, $cb = null) { if ($cb) $GLOBALS['lyf_hooks'][$hook] = $cb; }
function add_filter() {}
function get_option($k, $d = false) { return array_key_exists($k, $GLOBALS['lyf_opts']) ? $GLOBALS['lyf_opts'][$k] : $d; }
function update_option($k, $v, $a = null) {
    if ($k === 'lyf_stock_bind_pending' && !empty($GLOBALS['lyf_fail_registry_write'])) return false;
    $GLOBALS['lyf_opts'][$k] = $v; return true;
}
function add_option($k, $v, $d = '', $a = null) {
    if (array_key_exists($k, $GLOBALS['lyf_opts'])) return false;
    $GLOBALS['lyf_opts'][$k] = $v; return true;
}
function wp_cache_delete($k, $g = '') { return true; }
function wp_next_scheduled($h, $args = array()) { return false; }
function wp_schedule_single_event($t, $h, $args = array()) { $GLOBALS['lyf_scheduled'][] = $h; return true; }
function wp_schedule_event($t, $r, $h) { return true; }
class LyfTestOrder {
    public function get_status() { return $GLOBALS['lyf_order_status']; }
    public function get_meta($k) { return ''; }
    public function update_meta_data($k, $v) {}
    public function delete_meta_data($k) {}
    public function save() {}
}
function wc_get_order($id) { return new LyfTestOrder(); }
class LyfTestWpdb {
    public $options = 'wp_options'; public $postmeta = 'wp_postmeta';
    public function delete($table, $where) {
        $k = $where['option_name'];
        if (isset($GLOBALS['lyf_opts'][$k]) && $GLOBALS['lyf_opts'][$k] === $where['option_value']) {
            unset($GLOBALS['lyf_opts'][$k]); return 1;
        }
        return 0;
    }
}
$GLOBALS['wpdb'] = new LyfTestWpdb();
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
// --- Bind-retry compensation tests (GPT 261f06e P1) ---
$retry = $GLOBALS['lyf_hooks']['lyf_stock_bind_retry'];
function lyf_check($name, $cond) {
    global $fail; if (!$cond) $fail++;
    echo ($cond ? 'PASS' : 'FAIL') . " $name\n";
}
// 1) Success: reservation bound+verified, pending cleared.
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_res_10' => array('tok1' => array('qty' => 1, 'expires' => time() + 60, 'order_id' => 0)),
    'lyf_stock_bind_pending' => array('tok1' => array('order_id' => 501, 'until' => time() + 3600)),
);
$GLOBALS['lyf_order_status'] = 'pending';
call_user_func($retry, 501, 'tok1');
lyf_check('bind retry success binds order', (int)$GLOBALS['lyf_opts']['lyf_stock_res_10']['tok1']['order_id'] === 501);
lyf_check('bind retry success clears pending', !isset($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['tok1']));
// 2) Cancelled order: reservation released, pending cleared, not extended.
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_res_10' => array('tok2' => array('qty' => 1, 'expires' => time() + 3600, 'order_id' => 502)),
    'lyf_stock_bind_pending' => array('tok2' => array('order_id' => 502, 'until' => time() + 3600)),
);
$GLOBALS['lyf_order_status'] = 'cancelled';
call_user_func($retry, 502, 'tok2');
lyf_check('bind retry cancelled releases reservation', !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tok2']));
lyf_check('bind retry cancelled clears pending', !isset($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['tok2']));
// 3) Lock failure: pending RETAINED (never cleared early) + rescheduled.
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_lock_10' => 'otherowner|' . time(),
    'lyf_stock_res_10' => array('tok3' => array('qty' => 1, 'expires' => time() + 60, 'order_id' => 0)),
    'lyf_stock_bind_pending' => array('tok3' => array('order_id' => 503, 'until' => time() + 3600)),
);
$GLOBALS['lyf_order_status'] = 'pending'; $GLOBALS['lyf_scheduled'] = array();
call_user_func($retry, 503, 'tok3');
lyf_check('bind retry lock-fail retains pending', isset($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['tok3']));
lyf_check('bind retry lock-fail reschedules', in_array('lyf_stock_bind_retry', $GLOBALS['lyf_scheduled'], true));
lyf_check('bind retry lock-fail does not bind', (int)$GLOBALS['lyf_opts']['lyf_stock_res_10']['tok3']['order_id'] === 0);
// 4) Registry write failure after successful bind must NOT be logged/treated
// as cleared; the pending record remains and a retry is scheduled.
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_bind_pending' => array('tok4' => array('order_id' => 504, 'until' => time() + 3600)),
);
$GLOBALS['lyf_order_status'] = 'pending';
$GLOBALS['lyf_fail_registry_write'] = true;
$GLOBALS['lyf_scheduled'] = array();
call_user_func($retry, 504, 'tok4');
lyf_check('bind retry registry-write failure retains pending', isset($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['tok4']));
lyf_check('bind retry registry-write failure reschedules', in_array('lyf_stock_bind_retry', $GLOBALS['lyf_scheduled'], true));
$GLOBALS['lyf_fail_registry_write'] = false;
// 5) Token rotation (GPT 21ece76 P1): same session, two pending orders
// must hold SEPARATE reservations; binding order 1 rotates the token so
// checkout 2 cannot overwrite order 1's reservation.
$_COOKIE['lyf_res_tok'] = str_repeat('a', 32);
$GLOBALS['lyf_res_token_cached'] = null;
$tok_a = lyf_stock_res_token();
$GLOBALS['lyf_opts'] = array('lyf_stock_res_10' => array(
    $tok_a => array('qty' => 1, 'expires' => time() + 900, 'order_id' => 0)));
lyf_stock_res_bind_order(601);
$tok_b = lyf_stock_res_token();
lyf_check('bind rotates token', $tok_b !== $tok_a);
lyf_check('order1 reservation stays bound', (int)$GLOBALS['lyf_opts']['lyf_stock_res_10'][$tok_a]['order_id'] === 601);
// Second checkout reserves under the new token; order 1 entry untouched.
$res = $GLOBALS['lyf_opts']['lyf_stock_res_10'];
$res[$tok_b] = array('qty' => 1, 'expires' => time() + 900, 'order_id' => 0);
$GLOBALS['lyf_opts']['lyf_stock_res_10'] = $res;
lyf_stock_res_bind_order(602);
$res = $GLOBALS['lyf_opts']['lyf_stock_res_10'];
lyf_check('two pending orders separate reservations',
    (int)$res[$tok_a]['order_id'] === 601 && (int)$res[$tok_b]['order_id'] === 602);
exit($fail ? 1 : 0);
