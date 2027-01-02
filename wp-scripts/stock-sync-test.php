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
    if (strpos($k, 'lyf_stock_res_') === 0 && !empty($GLOBALS['lyf_fail_res_write'])) return false;
    $GLOBALS['lyf_opts'][$k] = $v; return true;
}
function add_option($k, $v, $d = '', $a = null) {
    if (array_key_exists($k, $GLOBALS['lyf_opts'])) return false;
    $GLOBALS['lyf_opts'][$k] = $v; return true;
}
function wp_cache_delete($k, $g = '') { return true; }
function wp_next_scheduled($h, $args = array()) { return false; }
function wp_schedule_single_event($t, $h, $args = array()) {
    $GLOBALS['lyf_scheduled'][] = $h;
    $GLOBALS['lyf_scheduled_at'][] = array($h, $t, $args);
    return true;
}
function wp_schedule_event($t, $r, $h) { return true; }
class LyfTestOrder {
    public $id;
    public function __construct($id = 0) { $this->id = (int)$id; }
    public function get_status() { return $GLOBALS['lyf_order_status']; }
    public function get_meta($k) {
        return isset($GLOBALS['lyf_order_meta'][$this->id][$k])
            ? $GLOBALS['lyf_order_meta'][$this->id][$k] : '';
    }
    public function update_meta_data($k, $v) {
        if (!empty($GLOBALS['lyf_fail_order_meta'])) return;
        $GLOBALS['lyf_order_meta'][$this->id][$k] = $v;
    }
    public function delete_meta_data($k) { unset($GLOBALS['lyf_order_meta'][$this->id][$k]); }
    public function get_items() {
        return isset($GLOBALS['lyf_order_items'][$this->id])
            ? $GLOBALS['lyf_order_items'][$this->id] : array();
    }
    public function save() {}
}
function wc_get_order($id) {
    // Failure injection (GPT P1-2/P1-3): one-shot hook simulates a
    // concurrent writer / lock takeover landing mid-cleanup;
    // lyf_order_missing = credibly absent; + lyf_order_db_fail =
    // false WITH $wpdb->last_error evidence (DB failure).
    if (!empty($GLOBALS['lyf_wc_get_order_hook'])) {
        $hook = $GLOBALS['lyf_wc_get_order_hook'];
        $GLOBALS['lyf_wc_get_order_hook'] = null;
        call_user_func($hook, (int)$id);
    }
    if (!empty($GLOBALS['lyf_order_missing'][(int)$id])) {
        if (!empty($GLOBALS['lyf_order_db_fail'][(int)$id])) {
            $GLOBALS['wpdb']->last_error = 'simulated DB failure';
        }
        return false;
    }
    return new LyfTestOrder($id);
}
function wp_unschedule_event($t, $h, $args = array()) { return true; }
class LyfTestWpdb {
    public $options = 'wp_options'; public $postmeta = 'wp_postmeta';
    public $last_args = array(); public $last_error = '';
    public function get_var($sql) {
        if (!empty($GLOBALS['lyf_db_down'])) {
            $this->last_error = 'simulated DB down'; return null;
        }
        $this->last_error = ''; return '1';
    }
    public function delete($table, $where) {
        $k = $where['option_name'];
        if (isset($GLOBALS['lyf_opts'][$k]) && $GLOBALS['lyf_opts'][$k] === $where['option_value']) {
            unset($GLOBALS['lyf_opts'][$k]); return 1;
        }
        return 0;
    }
    public function prepare($sql) {
        $this->last_args = array_slice(func_get_args(), 1);
        return $sql;
    }
    public function update($table, $data, $where) {
        $k = $where['option_name'];
        // Reservation CAS (GPT P1-3): stored value is an array here,
        // a serialized string in wp_options; compare/write in the
        // serialized domain so conflict semantics match production.
        if (strpos($k, 'lyf_stock_res_') === 0) {
            if (!empty($GLOBALS['lyf_fail_res_cas'])) {
                if (is_int($GLOBALS['lyf_fail_res_cas'])) $GLOBALS['lyf_fail_res_cas']--;
                $this->last_error = 'simulated CAS write failure'; return false;
            }
            if (!empty($GLOBALS['lyf_cas_hook'])) {
                $hook = $GLOBALS['lyf_cas_hook'];
                $GLOBALS['lyf_cas_hook'] = null;
                call_user_func($hook, $k); // writer lands before our UPDATE
            }
            $stored = isset($GLOBALS['lyf_opts'][$k]) ? $GLOBALS['lyf_opts'][$k] : null;
            if (is_array($stored) && serialize($stored) === $where['option_value']) {
                $GLOBALS['lyf_opts'][$k] = unserialize($data['option_value']);
                $GLOBALS['lyf_res_cas_writes'] =
                    (isset($GLOBALS['lyf_res_cas_writes']) ? $GLOBALS['lyf_res_cas_writes'] : 0) + 1;
                $this->last_error = ''; return 1;
            }
            $this->last_error = ''; return 0; // CAS conflict
        }
        if (isset($GLOBALS['lyf_opts'][$k]) && $GLOBALS['lyf_opts'][$k] === $where['option_value']) {
            $GLOBALS['lyf_opts'][$k] = $data['option_value'];
            $this->last_error = ''; return 1;
        }
        return 0;
    }
    public function query($sql) {
        // Emulate atomic LEAST on _stock: args are (qty, post_id).
        if (!empty($GLOBALS['lyf_fail_least'])) return false;
        list($qty, $id) = $this->last_args;
        if (isset($GLOBALS['lyf_postmeta'][$id]['_stock'])) {
            $GLOBALS['lyf_postmeta'][$id]['_stock'] =
                min((int)$GLOBALS['lyf_postmeta'][$id]['_stock'], (int)$qty);
        }
        return 1;
    }
}
// Postmeta store + stock write stubs with failure injection (GPT #7/#8).
$GLOBALS['lyf_postmeta'] = array();
function get_post_meta($id, $k, $single = false) {
    return isset($GLOBALS['lyf_postmeta'][$id][$k]) ? $GLOBALS['lyf_postmeta'][$id][$k] : '';
}
function update_post_meta($id, $k, $v) {
    if (!empty($GLOBALS['lyf_fail_meta'][$id][$k])) return false;
    $GLOBALS['lyf_postmeta'][$id][$k] = $v; return true;
}
function wc_update_product_stock($id, $qty, $op = 'set') {
    if (!empty($GLOBALS['lyf_fail_stock_write'][$id])) return false;
    $GLOBALS['lyf_postmeta'][$id]['_stock'] = (int)$qty;
    return (int)$qty;
}
function get_post_status($id) {
    return !empty($GLOBALS['lyf_missing_posts'][$id]) ? false : 'publish';
}
function delete_option($k) { unset($GLOBALS['lyf_opts'][$k]); return true; }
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
// 6) Write verification (GPT 629e78f #7): a sibling write that fails
// AND cannot be compensated by LEAST must not advance baseline/map.
$GLOBALS['lyf_postmeta'] = array(
    10 => array('_stock' => 9), 31 => array('_stock' => 10), 32 => array('_stock' => 10));
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_last_10' => 10,
    'lyf_stock_last_10_map' => array(10 => 10, 31 => 10, 32 => 10));
$GLOBALS['lyf_fail_stock_write'] = array(31 => true);
$GLOBALS['lyf_fail_least'] = true;
lyf_stock_sync_to(10, 9);
lyf_check('failed write does not advance baseline',
    (int)$GLOBALS['lyf_opts']['lyf_stock_last_10'] === 10);
lyf_check('failed write does not advance map',
    $GLOBALS['lyf_opts']['lyf_stock_last_10_map'] === array(10 => 10, 31 => 10, 32 => 10));
// 7) Same failure but LEAST compensation lands: all siblings verified
// at the new level, baseline advances. (Reset first: with the baseline
// unadvanced, re-syncing the mutated state would undersell to 8 until
// the hourly force-min reconcile re-baselines -- by design.)
$GLOBALS['lyf_postmeta'] = array(
    10 => array('_stock' => 9), 31 => array('_stock' => 10), 32 => array('_stock' => 10));
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_last_10' => 10,
    'lyf_stock_last_10_map' => array(10 => 10, 31 => 10, 32 => 10));
$GLOBALS['lyf_fail_least'] = false;
lyf_stock_sync_to(10, 9);
lyf_check('LEAST compensation verifies all siblings at 9',
    (int)$GLOBALS['lyf_postmeta'][31]['_stock'] === 9
    && (int)$GLOBALS['lyf_postmeta'][32]['_stock'] === 9);
lyf_check('compensated sync advances baseline',
    (int)$GLOBALS['lyf_opts']['lyf_stock_last_10'] === 9);
$GLOBALS['lyf_fail_stock_write'] = array();
// 8) Manage-stock init (GPT 629e78f #8): missing manage_stock enabled,
// missing sibling stock adopts group min, idempotent second run.
$GLOBALS['lyf_postmeta'] = array();
foreach (lyf_stock_groups() as $g) {
    foreach ($g as $id) $GLOBALS['lyf_postmeta'][$id] = array(
        '_stock' => 5, '_manage_stock' => 'yes',
        '_backorders' => 'no', '_stock_status' => 'instock');
}
$GLOBALS['lyf_postmeta'][10] = array('_stock' => 7); // manage_stock missing
unset($GLOBALS['lyf_postmeta'][31]['_stock']);       // stock missing, group min 5
$GLOBALS['lyf_opts'] = array();
$r = lyf_stock_ensure_managed();
lyf_check('ensure enables manage_stock', $GLOBALS['lyf_postmeta'][10]['_manage_stock'] === 'yes');
lyf_check('ensure fills missing stock from group min',
    (int)$GLOBALS['lyf_postmeta'][31]['_stock'] === 5);
lyf_check('ensure ok when all present', $r['ok'] === true);
$r2 = lyf_stock_ensure_managed();
lyf_check('ensure idempotent', $r2['fixed'] === array() && $r2['ok'] === true);
// Whole group without valid stock: fail-closed 0 + problem + alert.
foreach (array(10, 31, 32) as $id) unset($GLOBALS['lyf_postmeta'][$id]['_stock']);
$r3 = lyf_stock_ensure_managed();
lyf_check('ensure fail-closed zero stock',
    (int)$GLOBALS['lyf_postmeta'][10]['_stock'] === 0 && $r3['ok'] === false);
lyf_check('ensure sets alert option', isset($GLOBALS['lyf_opts']['lyf_stock_manage_alert']));
// 9) Release unbound reservation via registry token (GPT 629e78f #11):
// entry has order_id=0, only the compensation registry links it.
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_res_10' => array('tokX' => array('qty' => 1, 'expires' => time() + 3600, 'order_id' => 0)),
    'lyf_stock_bind_pending' => array('tokX' => array('order_id' => 701, 'until' => time() + 3600)),
);
lyf_check('release by registry token succeeds', lyf_stock_res_release_order(701) === true);
lyf_check('unbound reservation released', !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokX']));
lyf_check('registry cleared after release', !isset($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['tokX']));

// 10) Bind-compensate failure injection (GPT 3dbd1f7 P2-4):
// protected only when a mechanism is read-back verified.
function lyf_comp_setup($oid, $tok) {
    $GLOBALS['lyf_opts'] = array(
        'lyf_stock_res_10' => array($tok => array(
            'qty' => 1, 'expires' => time() + 60, 'order_id' => 0)));
    $GLOBALS['lyf_order_meta'] = array();
    $GLOBALS['lyf_scheduled'] = array(); $GLOBALS['lyf_scheduled_at'] = array();
    $GLOBALS['lyf_fail_registry_write'] = false;
    $GLOBALS['lyf_fail_order_meta'] = false;
    $GLOBALS['lyf_fail_res_write'] = false;
    $GLOBALS['lyf_order_status'] = 'pending';
}
function lyf_retry_delay($oid, $tok) {
    foreach ($GLOBALS['lyf_scheduled_at'] as $s) {
        if ($s[0] === 'lyf_stock_bind_retry' && $s[2] === array($oid, $tok)) {
            return $s[1] - time();
        }
    }
    return null;
}
// a) All mechanisms work: protected, reservation bound+extended, 300s retry.
lyf_comp_setup(801, 'tokC1');
lyf_check('compensate all-ok protected', lyf_stock_bind_compensate(801, 'tokC1') === true);
lyf_check('compensate binds reservation order',
    (int)$GLOBALS['lyf_opts']['lyf_stock_res_10']['tokC1']['order_id'] === 801);
lyf_check('compensate extends reservation',
    $GLOBALS['lyf_opts']['lyf_stock_res_10']['tokC1']['expires'] > time() + 3600);
$d = lyf_retry_delay(801, 'tokC1');
lyf_check('compensate protected retry ~300s', $d !== null && $d > 240 && $d <= 300);
// b) Registry write fails, meta+extension verified: still protected.
lyf_comp_setup(802, 'tokC2');
$GLOBALS['lyf_fail_registry_write'] = true;
lyf_check('compensate registry-fail meta+ext protected',
    lyf_stock_bind_compensate(802, 'tokC2') === true);
lyf_check('compensate registry-fail meta recorded',
    $GLOBALS['lyf_order_meta'][802]['_lyf_res_bind_pending'] === 'tokC2');
// c) Registry + order meta both fail: NOT protected, 60s retry.
lyf_comp_setup(803, 'tokC3');
$GLOBALS['lyf_fail_registry_write'] = true;
$GLOBALS['lyf_fail_order_meta'] = true;
lyf_check('compensate registry+meta fail unprotected',
    lyf_stock_bind_compensate(803, 'tokC3') === false);
$d = lyf_retry_delay(803, 'tokC3');
lyf_check('compensate unprotected retry ~60s', $d !== null && $d > 0 && $d <= 60);
// d) Reservation extension write fails + registry fails: meta alone
// does not protect (groups unverified) -> unprotected, 60s retry.
lyf_comp_setup(804, 'tokC4');
$GLOBALS['lyf_fail_registry_write'] = true;
$GLOBALS['lyf_fail_res_write'] = true;
lyf_check('compensate extension-fail unprotected',
    lyf_stock_bind_compensate(804, 'tokC4') === false);
lyf_check('compensate extension-fail keeps old expiry',
    $GLOBALS['lyf_opts']['lyf_stock_res_10']['tokC4']['expires'] <= time() + 120);
// e) Group lock held by another owner + registry fails: unprotected.
lyf_comp_setup(805, 'tokC5');
$GLOBALS['lyf_opts']['lyf_stock_lock_10'] = 'otherowner|' . time();
$GLOBALS['lyf_fail_registry_write'] = true;
lyf_check('compensate lock-fail unprotected',
    lyf_stock_bind_compensate(805, 'tokC5') === false);
// f) Everything fails at once: unprotected, retry still scheduled.
lyf_comp_setup(806, 'tokC6');
$GLOBALS['lyf_fail_registry_write'] = true;
$GLOBALS['lyf_fail_order_meta'] = true;
$GLOBALS['lyf_fail_res_write'] = true;
lyf_check('compensate all-fail unprotected',
    lyf_stock_bind_compensate(806, 'tokC6') === false);
lyf_check('compensate all-fail retry scheduled',
    lyf_retry_delay(806, 'tokC6') !== null);
$GLOBALS['lyf_fail_registry_write'] = false;
$GLOBALS['lyf_fail_order_meta'] = false;
$GLOBALS['lyf_fail_res_write'] = false;

// 11) Per-attempt reservations (GPT aa86352 P1-2): same session, two
// tabs racing for the last unit must NOT share one reservation slot.
class LyfTestResSession { public $d = array();
    public function get($k, $def = null) { return array_key_exists($k, $this->d) ? $this->d[$k] : $def; }
    public function set($k, $v) { $this->d[$k] = $v; } }
class LyfTestResCart { public $items = array();
    public function get_cart() { return $this->items; } }
class LyfTestResWC { public $session; public $cart;
    public function __construct() { $this->session = new LyfTestResSession(); $this->cart = new LyfTestResCart(); } }
$GLOBALS['lyf_wc_obj'] = new LyfTestResWC();
function WC() { return isset($GLOBALS['lyf_wc_obj']) ? $GLOBALS['lyf_wc_obj'] : null; }
function is_ssl() { return true; }
$GLOBALS['lyf_wc_obj']->session->set('lyf_res_token', 'sess-shared');
$GLOBALS['lyf_res_token_cached'] = null;
$GLOBALS['lyf_wc_obj']->cart->items = array(array('product_id' => 10, 'variation_id' => 0, 'quantity' => 1));
$GLOBALS['lyf_postmeta'] = array(
    10 => array('_stock' => 1), 31 => array('_stock' => 1), 32 => array('_stock' => 1));
$GLOBALS['lyf_opts'] = array(); $GLOBALS['lyf_order_meta'] = array();
lyf_stock_res_reset_request_state();
// Tab A Express create: new attempt wins the last unit.
lyf_check('tab A create reserves last unit', lyf_stock_reserve_cart('new') === true);
$key_a = $GLOBALS['lyf_res_attempt_key'];
lyf_check('attempt key is per-attempt', strpos($key_a, 'sess-shared#') === 0);
lyf_check('one reservation entry', count($GLOBALS['lyf_opts']['lyf_stock_res_10']) === 1);
// Tab B (same session token, fresh request) Express create: counts
// tab A's attempt as taken and is refused -- the old shared-token
// code overwrote tab A's entry and let both through.
lyf_stock_res_reset_request_state();
lyf_check('tab B create refused last unit', lyf_stock_reserve_cart('new') === false);
lyf_check('tab A entry not overwritten',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10'][$key_a])
    && count($GLOBALS['lyf_opts']['lyf_stock_res_10']) === 1);
// Express patch reuses tab A's attempt instead of double-reserving.
lyf_stock_res_reset_request_state();
lyf_check('patch reuses attempt', lyf_stock_reserve_cart('reuse') === true);
lyf_check('patch same attempt key', $GLOBALS['lyf_res_attempt_key'] === $key_a);
lyf_check('patch still one entry', count($GLOBALS['lyf_opts']['lyf_stock_res_10']) === 1);
// Classic checkout tab 1 claims the attempt; tab 2 cannot reuse a
// freshly claimed attempt and its new attempt is refused.
lyf_stock_res_reset_request_state();
lyf_check('classic tab1 claims attempt', lyf_stock_reserve_cart('claim') === true);
lyf_stock_res_reset_request_state();
lyf_check('classic tab2 refused claimed last unit', lyf_stock_reserve_cart('claim') === false);
// Order creation in a later request binds the oldest unbound attempt.
lyf_stock_res_reset_request_state();
lyf_stock_res_bind_order(901);
lyf_check('bind claims attempt for order',
    (int)$GLOBALS['lyf_opts']['lyf_stock_res_10'][$key_a]['order_id'] === 901);
// Cart object missing: fail closed, never silent success (P2-3).
$GLOBALS['lyf_wc_obj']->cart = null;
lyf_stock_res_reset_request_state();
lyf_check('missing cart fails closed', lyf_stock_reserve_cart('new') === false);
$GLOBALS['lyf_wc_obj']->cart = new LyfTestResCart();
$GLOBALS['lyf_wc_obj']->cart->items = array(array('product_id' => 10, 'variation_id' => 0, 'quantity' => 1));
// Rollback version CAS: a newer request's entry is never overwritten.
$GLOBALS['lyf_opts'] = array('lyf_stock_res_10' => array(
    'keyX' => array('qty' => 1, 'expires' => time() + 900, 'order_id' => 0, 'version' => 5)));
lyf_check('rollback stale version refused',
    lyf_stock_res_rollback_entry(array(10, 31, 32), 'keyX', null, 3) === false);
lyf_check('rollback stale version entry intact',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['keyX']));
lyf_check('rollback matching version removes',
    lyf_stock_res_rollback_entry(array(10, 31, 32), 'keyX', null, 5) === true);
lyf_check('rollback matching version entry gone',
    !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['keyX']));
// Bind never steals an attempt bound to a different order.
$GLOBALS['lyf_opts'] = array('lyf_stock_res_10' => array(
    'keyY' => array('qty' => 1, 'expires' => time() + 900, 'order_id' => 902, 'version' => 2)));
$GLOBALS['lyf_order_meta'] = array(); $GLOBALS['lyf_scheduled'] = array();
lyf_stock_res_reset_request_state();
$GLOBALS['lyf_res_attempt_key'] = 'keyY';
lyf_stock_res_bind_order(903);
lyf_check('bind does not steal other order reservation',
    (int)$GLOBALS['lyf_opts']['lyf_stock_res_10']['keyY']['order_id'] === 902);
// Reverse authorisation (GPT bd41a5b P1-1): tab A reserves qty1,
// tab B reserves qty2, B finishes FIRST. B's order must bind the
// qty2 attempt (fingerprint), not the oldest (qty1).
$GLOBALS['lyf_opts'] = array(); $GLOBALS['lyf_order_meta'] = array();
$GLOBALS['lyf_order_items'] = array();
$GLOBALS['lyf_postmeta'] = array(
    10 => array('_stock' => 10), 31 => array('_stock' => 10), 32 => array('_stock' => 10));
$GLOBALS['lyf_wc_obj']->session->set('lyf_res_token', 'sess-rev');
$GLOBALS['lyf_res_token_cached'] = null;
$GLOBALS['lyf_wc_obj']->cart->items = array(array('product_id' => 10, 'variation_id' => 0, 'quantity' => 1));
lyf_stock_res_reset_request_state();
lyf_check('rev tab A reserves qty1', lyf_stock_reserve_cart('new') === true);
$rev_a = $GLOBALS['lyf_res_attempt_key'];
$GLOBALS['lyf_wc_obj']->cart->items = array(array('product_id' => 10, 'variation_id' => 0, 'quantity' => 2));
lyf_stock_res_reset_request_state();
lyf_check('rev tab B reserves qty2', lyf_stock_reserve_cart('new') === true);
$rev_b = $GLOBALS['lyf_res_attempt_key'];
lyf_check('rev attempts distinct', $rev_a !== $rev_b);
// Exact PayPal-order association recorded at create time.
lyf_check('note paypal order attempt', lyf_stock_res_note_paypal_order('PPORDER-B') === true);
lyf_check('attempt for paypal order exact', lyf_stock_res_attempt_for_paypal('PPORDER-B') === $rev_b);
$GLOBALS['lyf_order_items'][1001] = array(array('product_id' => 10, 'variation_id' => 0, 'quantity' => 2));
lyf_stock_res_reset_request_state();
lyf_stock_res_bind_order(1001, 'PPORDER-B');
lyf_check('rev B order binds qty2 attempt',
    (int)$GLOBALS['lyf_opts']['lyf_stock_res_10'][$rev_b]['order_id'] === 1001);
lyf_check('rev A attempt still unbound',
    empty($GLOBALS['lyf_opts']['lyf_stock_res_10'][$rev_a]['order_id']));
lyf_check('pp mapping forgotten after bind', lyf_stock_res_attempt_for_paypal('PPORDER-B') === null);
// A finishes second, fingerprint-only path (no PayPal id known).
$GLOBALS['lyf_wc_obj']->session->set('lyf_res_token', 'sess-rev');
$GLOBALS['lyf_res_token_cached'] = null;
$GLOBALS['lyf_order_items'][1002] = array(array('product_id' => 10, 'variation_id' => 0, 'quantity' => 1));
lyf_stock_res_reset_request_state();
lyf_stock_res_bind_order(1002);
lyf_check('rev A order binds qty1 attempt',
    (int)$GLOBALS['lyf_opts']['lyf_stock_res_10'][$rev_a]['order_id'] === 1002);
// No fingerprint match: bind nothing, protect candidates.
$GLOBALS['lyf_opts'] = array(); $GLOBALS['lyf_order_meta'] = array();
$GLOBALS['lyf_wc_obj']->session->set('lyf_res_token', 'sess-nomatch');
$GLOBALS['lyf_res_token_cached'] = null;
$GLOBALS['lyf_wc_obj']->cart->items = array(array('product_id' => 10, 'variation_id' => 0, 'quantity' => 1));
lyf_stock_res_reset_request_state();
lyf_stock_reserve_cart('new'); $nm_a = $GLOBALS['lyf_res_attempt_key'];
$GLOBALS['lyf_wc_obj']->cart->items = array(array('product_id' => 10, 'variation_id' => 0, 'quantity' => 3));
lyf_stock_res_reset_request_state();
lyf_stock_reserve_cart('new'); $nm_b = $GLOBALS['lyf_res_attempt_key'];
$GLOBALS['lyf_order_items'][1003] = array(array('product_id' => 10, 'variation_id' => 0, 'quantity' => 2));
lyf_stock_res_reset_request_state();
lyf_stock_res_bind_order(1003);
lyf_check('no-match compensation associates all candidates',
    (int)$GLOBALS['lyf_opts']['lyf_stock_res_10'][$nm_a]['order_id'] === 1003
    && (int)$GLOBALS['lyf_opts']['lyf_stock_res_10'][$nm_b]['order_id'] === 1003);
lyf_check('no-match extends protection',
    $GLOBALS['lyf_opts']['lyf_stock_res_10'][$nm_a]['expires'] > time() + 3600
    && $GLOBALS['lyf_opts']['lyf_stock_res_10'][$nm_b]['expires'] > time() + 3600);
lyf_check('no-match registry mismatch records',
    !empty($GLOBALS['lyf_opts']['lyf_stock_bind_pending'][$nm_a]['mismatch'])
    && !empty($GLOBALS['lyf_opts']['lyf_stock_bind_pending'][$nm_b]['mismatch']));
// Current-group rollback (P2-2): write verify failure leaves no entry.
$GLOBALS['lyf_opts'] = array();
$GLOBALS['lyf_wc_obj']->session->set('lyf_res_token', 'sess-rb');
$GLOBALS['lyf_res_token_cached'] = null;
$GLOBALS['lyf_wc_obj']->cart->items = array(array('product_id' => 10, 'variation_id' => 0, 'quantity' => 1));
$GLOBALS['lyf_fail_res_write'] = true;
lyf_stock_res_reset_request_state();
lyf_check('verify-fail reserve refused', lyf_stock_reserve_cart('new') === false);
$GLOBALS['lyf_fail_res_write'] = false;
lyf_check('verify-fail leaves no reservation',
    empty($GLOBALS['lyf_opts']['lyf_stock_res_10']));
// Lock renew (P2-3): owner renews, stranger cannot.
$GLOBALS['lyf_opts'] = array('lyf_stock_lock_10' => 'ownerX|' . (time() - 20));
$renewed = lyf_stock_lock_renew(array(10, 31, 32), 'ownerX|' . (time() - 20));
lyf_check('lock renew owner ok', is_string($renewed) && strpos($renewed, 'ownerX|') === 0);
lyf_check('lock renew stranger refused',
    lyf_stock_lock_renew(array(10, 31, 32), 'stranger|' . time()) === false);

// --- GPT 6791bc P1-1/P2-2 regressions ---
// Multi-group fingerprint mismatch: EVERY group extended+compensated,
// not just the first (old code returned after group 1).
$fp_multi = lyf_stock_res_fingerprint(array(10 => 1, 11 => 1));
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_res_10' => array('keyM' => array('qty' => 1, 'expires' => time() + 60,
        'order_id' => 0, 'owner' => 'sess-m', 'fingerprint' => $fp_multi, 'version' => 1)),
    'lyf_stock_res_11' => array('keyM' => array('qty' => 1, 'expires' => time() + 60,
        'order_id' => 0, 'owner' => 'sess-m', 'fingerprint' => $fp_multi, 'version' => 1)),
);
$GLOBALS['lyf_order_meta'] = array(); $GLOBALS['lyf_scheduled'] = array();
$GLOBALS['lyf_order_status'] = 'pending';
$GLOBALS['lyf_order_items'][2001] = array(
    array('product_id' => 10, 'variation_id' => 0, 'quantity' => 2),
    array('product_id' => 11, 'variation_id' => 0, 'quantity' => 1));
lyf_stock_res_reset_request_state();
$GLOBALS['lyf_res_attempt_key'] = 'keyM';
lyf_stock_res_bind_order(2001);
lyf_check('multi-group mismatch group10 compensated',
    (int)$GLOBALS['lyf_opts']['lyf_stock_res_10']['keyM']['order_id'] === 2001
    && $GLOBALS['lyf_opts']['lyf_stock_res_10']['keyM']['expires'] > time() + 3600);
lyf_check('multi-group mismatch group11 compensated',
    (int)$GLOBALS['lyf_opts']['lyf_stock_res_11']['keyM']['order_id'] === 2001
    && $GLOBALS['lyf_opts']['lyf_stock_res_11']['keyM']['expires'] > time() + 3600);
lyf_check('multi-group mismatch registry record',
    !empty($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['keyM']['mismatch']));
// Mismatch retry while still mismatched: renews, never clears.
$GLOBALS['lyf_opts']['lyf_stock_res_10']['keyM']['expires'] = time() + 60;
$GLOBALS['lyf_opts']['lyf_stock_res_11']['keyM']['expires'] = time() + 60;
call_user_func($retry, 2001, 'keyM');
lyf_check('mismatch retry renews all groups',
    $GLOBALS['lyf_opts']['lyf_stock_res_10']['keyM']['expires'] > time() + 3600
    && $GLOBALS['lyf_opts']['lyf_stock_res_11']['keyM']['expires'] > time() + 3600);
lyf_check('mismatch retry retains pending',
    isset($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['keyM']));
// Write failure during compensation: registry record + fast retry,
// entry expiry NOT falsely extended.
lyf_comp_setup(2002, 'tokW');
$GLOBALS['lyf_fail_res_write'] = true;
lyf_stock_bind_compensate(2002, 'tokW', true);
$GLOBALS['lyf_fail_res_write'] = false;
lyf_check('compensate write-fail registry recorded',
    !empty($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['tokW']['mismatch']));
lyf_check('compensate write-fail expiry unchanged',
    $GLOBALS['lyf_opts']['lyf_stock_res_10']['tokW']['expires'] <= time() + 120);
$d = lyf_retry_delay(2002, 'tokW');
lyf_check('compensate write-fail fast retry', $d !== null && $d > 0 && $d <= 60);
// Long-pending order: expired stamp does not drop protection.
$GLOBALS['lyf_opts'] = array('lyf_stock_res_10' => array(
    'keyL' => array('qty' => 1, 'expires' => time() - 10000, 'order_id' => 2003)));
$GLOBALS['lyf_order_status'] = 'pending';
lyf_check('open order reservation protected past expiry',
    lyf_stock_res_protected('keyL', $GLOBALS['lyf_opts']['lyf_stock_res_10']['keyL']) === true);
$sweep = $GLOBALS['lyf_hooks']['lyf_stock_reconcile'];
call_user_func($sweep);
lyf_check('sweep keeps open-order reservation',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['keyL']));
$GLOBALS['lyf_order_status'] = 'cancelled';
lyf_check('cancelled order reservation unprotected',
    lyf_stock_res_protected('keyL', $GLOBALS['lyf_opts']['lyf_stock_res_10']['keyL']) === false);
call_user_func($sweep);
lyf_check('sweep drops cancelled-order reservation',
    !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['keyL']));
$GLOBALS['lyf_order_status'] = 'pending';
// Lock lost during write_all: stops before any sibling write.
$GLOBALS['lyf_postmeta'] = array(
    10 => array('_stock' => 5), 31 => array('_stock' => 5), 32 => array('_stock' => 5));
$GLOBALS['lyf_opts'] = array('lyf_stock_lock_10' => 'realowner|' . time());
$lost_owner = 'stranger|' . time();
lyf_check('write_all lock-lost refused',
    lyf_stock_write_all(array(10, 31, 32), 3, $lost_owner) === false);
lyf_check('write_all lock-lost owner flagged', $lost_owner === false);
lyf_check('write_all lock-lost no sibling writes',
    (int)$GLOBALS['lyf_postmeta'][10]['_stock'] === 5
    && (int)$GLOBALS['lyf_postmeta'][31]['_stock'] === 5);
// GPT 8a659d P2-1: registry lock renew + fencing before write.
$GLOBALS['lyf_opts'] = array();
$reg_owner = lyf_stock_registry_lock_acquire(1);
lyf_check('registry lock acquire', is_string($reg_owner));
lyf_check('registry lock renew own', lyf_stock_registry_lock_renew($reg_owner) !== false);
$GLOBALS['lyf_opts']['lyf_stock_bind_pending_lock'] = 'thief|' . time();
lyf_check('registry lock renew stolen refused',
    lyf_stock_registry_lock_renew($reg_owner) === false);
$GLOBALS['lyf_opts'] = array('lyf_stock_bind_pending' => array('keep' => array('order_id' => 1, 'until' => time() + 60)));
$reg_write = lyf_stock_registry_update(function($v) {
    // Simulate stale takeover during read+$fn (slow DB > 30s).
    $GLOBALS['lyf_opts']['lyf_stock_bind_pending_lock'] = 'thief|' . time();
    $v['new'] = array('order_id' => 2, 'until' => time() + 60);
    return $v;
});
lyf_check('registry update lock-lost refused', $reg_write === false);
lyf_check('registry update lock-lost no overwrite',
    !isset($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['new'])
    && isset($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['keep']));
// GPT 8a659d P2-2: completed + stock reduced releases residual.
$retry = $GLOBALS['lyf_hooks']['lyf_stock_bind_retry'];
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_res_10' => array('tokC' => array('qty' => 1, 'expires' => time() + 3600, 'order_id' => 2004)),
    'lyf_stock_bind_pending' => array('tokC' => array('order_id' => 2004, 'until' => time() + 3600, 'mismatch' => 0)));
$GLOBALS['lyf_order_meta'][2004]['_order_stock_reduced'] = 'yes';
$GLOBALS['lyf_order_status'] = 'completed';
call_user_func($retry, 2004, 'tokC');
lyf_check('completed reduced residual released',
    !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokC']));
lyf_check('completed reduced pending cleared',
    !isset($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['tokC']));
// Completed but reduction unconfirmed: never blind-release.
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_res_10' => array('tokD' => array('qty' => 1, 'expires' => time() + 3600, 'order_id' => 2005)),
    'lyf_stock_bind_pending' => array('tokD' => array('order_id' => 2005, 'until' => time() + 3600, 'mismatch' => 0)));
$GLOBALS['lyf_order_meta'][2005]['_order_stock_reduced'] = '';
call_user_func($retry, 2005, 'tokD');
lyf_check('completed unreduced reservation retained',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokD']));
lyf_check('completed unreduced pending retained',
    isset($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['tokD']));
$GLOBALS['lyf_order_status'] = 'pending';

// --- GPT P1-2/P1-3: tri-state order lookup + sweep fencing/CAS ---
function lyf_sweep_reset() {
    $GLOBALS['lyf_opts'] = array();
    $GLOBALS['lyf_scheduled'] = array(); $GLOBALS['lyf_scheduled_at'] = array();
    $GLOBALS['lyf_order_missing'] = array(); $GLOBALS['lyf_order_db_fail'] = array();
    $GLOBALS['lyf_db_down'] = false;
    $GLOBALS['lyf_wc_get_order_hook'] = null; $GLOBALS['lyf_cas_hook'] = null;
    $GLOBALS['lyf_fail_res_cas'] = false; $GLOBALS['lyf_res_cas_writes'] = 0;
    $GLOBALS['lyf_order_status'] = 'pending'; $GLOBALS['lyf_order_meta'] = array();
    $GLOBALS['wpdb']->last_error = '';
}
$g10 = array(10, 31, 32);
// 12) Tri-state: open / closed / absent / unknown (DB error, DB down).
lyf_sweep_reset();
lyf_check('order state pending open', lyf_stock_order_state(3001) === 'open');
$GLOBALS['lyf_order_status'] = 'cancelled';
lyf_check('order state cancelled closed', lyf_stock_order_state(3001) === 'closed');
$GLOBALS['lyf_order_missing'][3002] = true;
lyf_check('order state absent closed', lyf_stock_order_state(3002) === 'closed');
lyf_check('order is_open absent false', lyf_stock_order_is_open(3002) === false);
$GLOBALS['lyf_order_db_fail'][3002] = true;
lyf_check('order state db-fail unknown', lyf_stock_order_state(3002) === 'unknown');
lyf_check('order is_open unknown fail-closed', lyf_stock_order_is_open(3002) === true);
$GLOBALS['lyf_order_db_fail'] = array(); $GLOBALS['lyf_db_down'] = true;
lyf_check('order state db-down probe unknown', lyf_stock_order_state(3002) === 'unknown');
$GLOBALS['lyf_db_down'] = false;
// 13) Unknown order: sweep + registry retain reservation, retry queued;
// once credibly absent, both release.
lyf_sweep_reset();
$GLOBALS['lyf_order_missing'][3010] = true; $GLOBALS['lyf_order_db_fail'][3010] = true;
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_res_10' => array('tokU' => array('qty' => 1, 'expires' => time() - 60, 'order_id' => 3010)),
    'lyf_stock_bind_pending' => array('tokU' => array('order_id' => 3010, 'until' => time() - 60)));
lyf_stock_res_sweep_group($g10);
lyf_check('sweep unknown order retains reservation',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokU']));
lyf_check('sweep unknown order schedules retry',
    in_array('lyf_stock_sweep_retry', $GLOBALS['lyf_scheduled'], true));
lyf_check('registry unknown order retained', lyf_stock_bind_pending('tokU') === true);
$GLOBALS['lyf_order_db_fail'] = array(); // now credibly absent
lyf_check('registry absent order expires', lyf_stock_bind_pending('tokU') === false);
lyf_stock_res_sweep_group($g10);
lyf_check('sweep absent order removes reservation',
    !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokU']));
// Bind retry under unknown: retain + reschedule, never bind/clear;
// absent afterwards: release + clear.
lyf_sweep_reset();
$GLOBALS['lyf_order_missing'][3011] = true; $GLOBALS['lyf_order_db_fail'][3011] = true;
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_res_10' => array('tokV' => array('qty' => 1, 'expires' => time() + 3600, 'order_id' => 3011)),
    'lyf_stock_bind_pending' => array('tokV' => array('order_id' => 3011, 'until' => time() + 3600)));
call_user_func($retry, 3011, 'tokV');
lyf_check('bind retry unknown retains reservation',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokV']));
lyf_check('bind retry unknown retains pending',
    isset($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['tokV']));
lyf_check('bind retry unknown reschedules',
    in_array('lyf_stock_bind_retry', $GLOBALS['lyf_scheduled'], true));
$GLOBALS['lyf_order_db_fail'] = array();
call_user_func($retry, 3011, 'tokV');
lyf_check('bind retry absent releases reservation',
    !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokV']));
lyf_check('bind retry absent clears pending',
    !isset($GLOBALS['lyf_opts']['lyf_stock_bind_pending']['tokV']));
// 14) Concurrent new write during cleanup (>30s sweep): merged, the
// new reservation is NOT overwritten by the stale snapshot.
lyf_sweep_reset();
$GLOBALS['lyf_order_status'] = 'cancelled';
$GLOBALS['lyf_opts'] = array('lyf_stock_res_10' => array(
    'tokOld1' => array('qty' => 1, 'expires' => time() - 60, 'order_id' => 3020),
    'tokOld2' => array('qty' => 1, 'expires' => time() - 60, 'order_id' => 0)));
$GLOBALS['lyf_wc_get_order_hook'] = function($id) {
    $GLOBALS['lyf_opts']['lyf_stock_res_10']['tokNew'] =
        array('qty' => 1, 'expires' => time() + 900, 'order_id' => 0);
};
lyf_check('sweep merge returns ok', lyf_stock_res_sweep_group($g10) === true);
lyf_check('sweep merge removes expired',
    !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokOld1'])
    && !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokOld2']));
lyf_check('sweep merge preserves concurrent new reservation',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokNew'])
    && (int)$GLOBALS['lyf_opts']['lyf_stock_res_10']['tokNew']['qty'] === 1);
lyf_check('sweep merge one CAS write', $GLOBALS['lyf_res_cas_writes'] === 1);
// Duplicate execution: idempotent, no further write.
lyf_check('sweep duplicate run ok', lyf_stock_res_sweep_group($g10) === true);
lyf_check('sweep duplicate run no write', $GLOBALS['lyf_res_cas_writes'] === 1);
lyf_check('sweep duplicate keeps new reservation',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokNew']));
// 15) Lock stale-taken-over mid-cleanup (sweep ran past 30s): renew
// failure stops immediately, NO snapshot write, new owner's entry
// and lock untouched; retry after takeover ends completes cleanup.
lyf_sweep_reset();
$GLOBALS['lyf_order_status'] = 'cancelled';
$GLOBALS['lyf_opts'] = array('lyf_stock_res_10' => array(
    'tokOld1' => array('qty' => 1, 'expires' => time() - 60, 'order_id' => 3021),
    'tokOld2' => array('qty' => 1, 'expires' => time() - 60, 'order_id' => 0)));
$GLOBALS['lyf_wc_get_order_hook'] = function($id) {
    $GLOBALS['lyf_opts']['lyf_stock_lock_10'] = 'thief|' . time();
    $GLOBALS['lyf_opts']['lyf_stock_res_10']['tokNew'] =
        array('qty' => 1, 'expires' => time() + 900, 'order_id' => 0);
};
lyf_check('sweep takeover renew-fail returns deferred',
    lyf_stock_res_sweep_group($g10) === false);
lyf_check('sweep takeover stops writing (expired retained)',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokOld1'])
    && isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokOld2']));
lyf_check('sweep takeover preserves new reservation',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokNew']));
lyf_check('sweep takeover does not release thief lock',
    strpos((string)$GLOBALS['lyf_opts']['lyf_stock_lock_10'], 'thief|') === 0);
lyf_check('sweep takeover schedules retry',
    in_array('lyf_stock_sweep_retry', $GLOBALS['lyf_scheduled'], true));
lyf_check('sweep takeover zero CAS writes', $GLOBALS['lyf_res_cas_writes'] === 0);
unset($GLOBALS['lyf_opts']['lyf_stock_lock_10']); // thief finished
lyf_check('sweep retry after takeover ok', lyf_stock_res_sweep_group($g10) === true);
lyf_check('sweep retry removes expired keeps new',
    !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokOld1'])
    && isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokNew']));
// 16) CAS conflict at write moment: writer lands between re-read and
// UPDATE; bounded re-merge preserves it and still removes expired.
lyf_sweep_reset();
$GLOBALS['lyf_opts'] = array('lyf_stock_res_10' => array(
    'tokOld' => array('qty' => 1, 'expires' => time() - 60, 'order_id' => 0)));
$GLOBALS['lyf_cas_hook'] = function($k) {
    $GLOBALS['lyf_opts'][$k]['tokNew2'] =
        array('qty' => 2, 'expires' => time() + 900, 'order_id' => 0);
};
lyf_check('sweep CAS conflict re-merge ok', lyf_stock_res_sweep_group($g10) === true);
lyf_check('sweep CAS conflict expired removed',
    !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokOld']));
lyf_check('sweep CAS conflict new reservation preserved',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokNew2'])
    && (int)$GLOBALS['lyf_opts']['lyf_stock_res_10']['tokNew2']['qty'] === 2);
// 17) CAS write error: retained + retry; next run completes. Entry
// changed (bound/extended) mid-cleanup: kept, re-evaluated next round.
lyf_sweep_reset();
$GLOBALS['lyf_opts'] = array('lyf_stock_res_10' => array(
    'tokOld' => array('qty' => 1, 'expires' => time() - 60, 'order_id' => 0)));
$GLOBALS['lyf_fail_res_cas'] = true;
lyf_check('sweep CAS error deferred', lyf_stock_res_sweep_group($g10) === false);
lyf_check('sweep CAS error retains entry',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokOld']));
lyf_check('sweep CAS error schedules retry',
    in_array('lyf_stock_sweep_retry', $GLOBALS['lyf_scheduled'], true));
$GLOBALS['lyf_fail_res_cas'] = false;
lyf_check('sweep CAS error retry ok', lyf_stock_res_sweep_group($g10) === true);
lyf_check('sweep CAS error retry removes',
    !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokOld']));
lyf_sweep_reset();
$GLOBALS['lyf_order_status'] = 'cancelled';
$GLOBALS['lyf_opts'] = array('lyf_stock_res_10' => array(
    'tokCh' => array('qty' => 1, 'expires' => time() - 60, 'order_id' => 3022, 'version' => 1)));
$GLOBALS['lyf_wc_get_order_hook'] = function($id) {
    // Bound + extended by a concurrent request mid-cleanup.
    $GLOBALS['lyf_opts']['lyf_stock_res_10']['tokCh']['expires'] = time() + 7200;
    $GLOBALS['lyf_opts']['lyf_stock_res_10']['tokCh']['version'] = 2;
};
lyf_check('sweep changed entry deferred', lyf_stock_res_sweep_group($g10) === false);
lyf_check('sweep changed entry kept extended',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokCh'])
    && $GLOBALS['lyf_opts']['lyf_stock_res_10']['tokCh']['expires'] > time() + 3600);
lyf_check('sweep changed entry next round ok', lyf_stock_res_sweep_group($g10) === true);
// Partial failure across groups: group 10 CAS error does not stop 11.
lyf_sweep_reset();
$GLOBALS['lyf_opts'] = array(
    'lyf_stock_res_10' => array('tokA' => array('qty' => 1, 'expires' => time() - 60, 'order_id' => 0)),
    'lyf_stock_res_11' => array('tokB' => array('qty' => 1, 'expires' => time() - 60, 'order_id' => 0)));
$GLOBALS['lyf_fail_res_cas'] = 1; // first CAS (group 10) only
lyf_check('sweep partial failure overall deferred', lyf_stock_res_sweep() === false);
lyf_check('sweep partial failure group10 retained',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokA']));
lyf_check('sweep partial failure group11 swept',
    !isset($GLOBALS['lyf_opts']['lyf_stock_res_11']['tokB']));
lyf_check('sweep partial failure retry completes', lyf_stock_res_sweep() === true);
lyf_check('sweep partial failure group10 swept on retry',
    !isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokA']));
// 18) Reserve path: unknown-order reservation still counts as taken;
// lock stolen during inline cleanup fails closed without overwriting.
lyf_sweep_reset();
$GLOBALS['lyf_order_missing'][3030] = true; $GLOBALS['lyf_order_db_fail'][3030] = true;
$GLOBALS['lyf_wc_obj']->session->set('lyf_res_token', 'sess-unk');
$GLOBALS['lyf_res_token_cached'] = null;
$GLOBALS['lyf_wc_obj']->cart->items = array(array('product_id' => 10, 'variation_id' => 0, 'quantity' => 1));
$GLOBALS['lyf_postmeta'] = array(
    10 => array('_stock' => 1), 31 => array('_stock' => 1), 32 => array('_stock' => 1));
$GLOBALS['lyf_opts'] = array('lyf_stock_res_10' => array(
    'tokU' => array('qty' => 1, 'expires' => time() - 60, 'order_id' => 3030)));
lyf_stock_res_reset_request_state();
lyf_check('reserve unknown-order reservation counts as taken',
    lyf_stock_reserve_cart('new') === false);
lyf_check('reserve unknown-order reservation retained',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokU']));
lyf_sweep_reset();
$GLOBALS['lyf_order_status'] = 'cancelled';
$GLOBALS['lyf_wc_obj']->session->set('lyf_res_token', 'sess-steal');
$GLOBALS['lyf_res_token_cached'] = null;
$GLOBALS['lyf_postmeta'] = array(
    10 => array('_stock' => 10), 31 => array('_stock' => 10), 32 => array('_stock' => 10));
$GLOBALS['lyf_opts'] = array('lyf_stock_res_10' => array(
    'tokOld' => array('qty' => 1, 'expires' => time() - 60, 'order_id' => 3031)));
$GLOBALS['lyf_wc_get_order_hook'] = function($id) {
    $GLOBALS['lyf_opts']['lyf_stock_lock_10'] = 'thief|' . time();
    $GLOBALS['lyf_opts']['lyf_stock_res_10']['tokNew'] =
        array('qty' => 1, 'expires' => time() + 900, 'order_id' => 0);
};
lyf_stock_res_reset_request_state();
lyf_check('reserve lock stolen fails closed', lyf_stock_reserve_cart('new') === false);
lyf_check('reserve lock stolen preserves new reservation',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokNew']));
lyf_check('reserve lock stolen writes no snapshot',
    isset($GLOBALS['lyf_opts']['lyf_stock_res_10']['tokOld'])
    && count($GLOBALS['lyf_opts']['lyf_stock_res_10']) === 2);
lyf_sweep_reset();
lyf_stock_res_reset_request_state();

exit($fail ? 1 : 0);
