<?php
// Standalone: php wp-scripts/pccc-otp-test.php
// Covers GPT 629e78f #12: OTP purge counts only when save_meta_data()
// succeeds AND a fresh reread verifies the rows are gone.
// Also covers GPT c8fda98 P1 fault injection (section 7 below):
// lyf_pccc_plaintext_remaining() DB failures (postmeta / HPOS table
// existence / HPOS / usermeta) must return the null error state --
// never zero-remaining -- and the Store API finally block must block
// checkout completion when plaintext cleanup is not verified.
// Section 8: P1-1 residual tri-state (clean/residual/unknown,
// unknown never done, usermeta scan never excluded), P2-1 classic
// checkout purge return checked, P2-2 country validation, P2-3
// retention only terminal orders + query-failure alert, P2-4 OTP
// sweep query failure + post-confirm OTP purge DB verification,
// P2-5 token page headers/form (source assertions).
define('ABSPATH', '/tmp/');
define('LYF_PCCC_KEY', base64_encode(str_repeat('k', 32)));
define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
$GLOBALS['lyf_notices'] = array();
$GLOBALS['lyf_wc_orders_fail'] = null; // false|throw|last_error|residual_last_error|batch_last_error
$GLOBALS['lyf_check_count'] = 0;
$GLOBALS['lyf_opts'] = array();
$GLOBALS['lyf_scheduled'] = array();
$GLOBALS['lyf_hooks'] = array();
$GLOBALS['lyf_notes'] = array();
$GLOBALS['lyf_order_db'] = array(); // id => meta array (the "database")
$GLOBALS['lyf_save_mode'] = 'ok';   // ok | return_false | silent_noop
function add_action($hook, $cb = null, $prio = 10, $args = 1) {
    $GLOBALS['lyf_hooks'][$hook][] = $cb; }
function add_filter($tag, $fn = null, $prio = 10, $args = 1) {}
function add_shortcode($tag, $cb = null) {}
function register_activation_hook($file, $cb = null) {}
function register_deactivation_hook($file, $cb = null) {}
function apply_filters($tag, $value = null) { return $value; }
function sanitize_text_field($s) { return trim(strip_tags((string) $s)); }
function wp_unslash($v) { return $v; }
function delete_metadata($type, $id, $key, $value = '', $delete_all = false) {
    if ($type === 'user' && $delete_all) {
        $GLOBALS['lyf_db_rows']['usermeta'] = array_values(array_filter(
            $GLOBALS['lyf_db_rows']['usermeta'],
            function ($row) use ($key) { return $row[1] !== $key; }));
    }
    return true;
}
function wc_add_notice($msg, $type = 'success') {
    $GLOBALS['lyf_notices'][] = array($type, $msg); }
function delete_option($k) { unset($GLOBALS['lyf_opts'][$k]); return true; }
function add_option($k, $v, $dep = '', $autoload = 'yes') {
    if (array_key_exists($k, $GLOBALS['lyf_opts'])) return false;
    $GLOBALS['lyf_opts'][$k] = $v; return true;
}
function delete_user_meta($uid, $key) {
    $GLOBALS['lyf_db_rows']['usermeta'] = array_values(array_filter(
        $GLOBALS['lyf_db_rows']['usermeta'],
        function ($row) use ($uid, $key) { return !($row[0] === (int) $uid && $row[1] === $key); }));
    return true;
}
// Fake $wpdb with per-table fault injection. Rows: table => list of
// array(owner_id, meta_key). A failure mode is true (get_col/get_var
// return null AND set last_error) or 'null_no_error' (return null,
// last_error untouched) -- production must fail closed on either.
// The stub never clears last_error on success, so a passing run also
// proves production clears it before each query (no stale poisoning).
$GLOBALS['lyf_db_rows'] = array('postmeta' => array(), 'hpos' => array(), 'usermeta' => array());
$GLOBALS['lyf_db_fail'] = array(); // postmeta|hpos|hpos_exists|usermeta => true|'null_no_error'
$GLOBALS['lyf_hpos_exists'] = true;
class LyfFakeWpdb {
    public $prefix = 'wp_';
    public $postmeta = 'wp_postmeta';
    public $usermeta = 'wp_usermeta';
    public $options = 'wp_options';
    public $last_error = '';
    private $last_args = array();
    public function esc_like($s) { return addcslashes($s, '_%\\'); }
    public function prepare($sql, $args = null) {
        if (!empty($GLOBALS['lyf_db_fail']['prepare'])) return false;
        $this->last_args = is_array($args) ? array_values($args) : array($args);
        return $sql;
    }
    private function table_of($sql) {
        if (strpos($sql, 'wc_orders_meta') !== false) return 'hpos';
        if (strpos($sql, 'wp_usermeta') !== false) return 'usermeta';
        return 'postmeta';
    }
    public function get_col($sql) {
        $t = $this->table_of($sql);
        $fail = isset($GLOBALS['lyf_db_fail'][$t]) ? $GLOBALS['lyf_db_fail'][$t] : false;
        if ($fail) {
            if ($fail !== 'null_no_error') $this->last_error = "injected $t failure";
            return null;
        }
        $id = (int) $this->last_args[0];
        $keys = array_slice($this->last_args, 1);
        $out = array();
        foreach ($GLOBALS['lyf_db_rows'][$t] as $row) {
            if ($row[0] === $id && in_array($row[1], $keys, true)) $out[] = $row[1];
        }
        return $out;
    }
    public function get_var($sql) {
        if (strpos($sql, 'wp_usermeta') !== false) { // residual scan
            $fail = isset($GLOBALS['lyf_db_fail']['usermeta'])
                ? $GLOBALS['lyf_db_fail']['usermeta'] : false;
            if ($fail) {
                if ($fail !== 'null_no_error') $this->last_error = 'injected usermeta failure';
                return null;
            }
            foreach ($GLOBALS['lyf_db_rows']['usermeta'] as $row) {
                if (in_array($row[1], $this->last_args, true)) return '7';
            }
            return null;
        }
        // SHOW TABLES LIKE %s (HPOS existence)
        $fail = isset($GLOBALS['lyf_db_fail']['hpos_exists'])
            ? $GLOBALS['lyf_db_fail']['hpos_exists'] : false;
        if ($fail) {
            if ($fail !== 'null_no_error') $this->last_error = 'injected hpos_exists failure';
            return null;
        }
        return $GLOBALS['lyf_hpos_exists'] ? 'wp_wc_orders_meta' : null;
    }
    public function delete($table, $where) {
        $t = $table === 'wp_wc_orders_meta' ? 'hpos'
            : ($table === 'wp_usermeta' ? 'usermeta' : 'postmeta');
        $id = (int) (isset($where['post_id']) ? $where['post_id']
            : (isset($where['order_id']) ? $where['order_id'] : $where['user_id']));
        $key = $where['meta_key'];
        $before = count($GLOBALS['lyf_db_rows'][$t]);
        $GLOBALS['lyf_db_rows'][$t] = array_values(array_filter(
            $GLOBALS['lyf_db_rows'][$t],
            function ($row) use ($id, $key) { return !($row[0] === $id && $row[1] === $key); }));
        return $before - count($GLOBALS['lyf_db_rows'][$t]);
    }
}
$GLOBALS['wpdb'] = new LyfFakeWpdb();
function update_option($k, $v, $a = null) { $GLOBALS['lyf_opts'][$k] = $v; return true; }
function get_option($k, $d = false) {
    return array_key_exists($k, $GLOBALS['lyf_opts']) ? $GLOBALS['lyf_opts'][$k] : $d; }
function wp_cache_delete($k, $g = '') { return true; }
function wp_next_scheduled($h, $args = array()) { return false; }
function wp_schedule_single_event($t, $h, $args = array()) {
    $GLOBALS['lyf_scheduled'][] = $h; return true; }
class WC_Order {
    private $id; private $pending_delete = array();
    public function __construct($id) { $this->id = (int)$id; }
    public function get_id() { return $this->id; }
    public function get_meta($k, $single = true) {
        $db = isset($GLOBALS['lyf_order_db'][$this->id]) ? $GLOBALS['lyf_order_db'][$this->id] : array();
        if (!$single) return array_key_exists($k, $db) ? array($db[$k]) : array();
        return array_key_exists($k, $db) ? $db[$k] : '';
    }
    public function delete_meta_data($k) { $this->pending_delete[$k] = true; }
    public function update_meta_data($k, $v) { $GLOBALS['lyf_order_db'][$this->id][$k] = $v; }
    public function get_customer_id() { return (int) $this->get_meta('_customer_id'); }
    public function get_status() { return (string) $this->get_meta('_status'); }
    public function save() { return $this->save_meta_data() !== false ? $this->id : 0; }
    public function get_shipping_country() { return (string) $this->get_meta('_shipping_country'); }
    public function get_billing_country() { return (string) $this->get_meta('_billing_country'); }
    public function add_order_note($note) { $GLOBALS['lyf_notes'][] = $note; return 1; }
    public function save_meta_data() {
        if ($GLOBALS['lyf_save_mode'] === 'return_false') return false;
        if ($GLOBALS['lyf_save_mode'] === 'silent_noop') return true; // lies
        foreach (array_keys($this->pending_delete) as $k) {
            unset($GLOBALS['lyf_order_db'][$this->id][$k]);
            foreach (array('postmeta', 'hpos') as $t) {
                $id = $this->id;
                $GLOBALS['lyf_db_rows'][$t] = array_values(array_filter(
                    $GLOBALS['lyf_db_rows'][$t],
                    function ($row) use ($id, $k) { return !($row[0] === $id && $row[1] === $k); }));
            }
        }
        $this->pending_delete = array();
        return true;
    }
}
function wc_get_order($id) {
    return isset($GLOBALS['lyf_order_db'][(int)$id]) ? new WC_Order($id) : null; }
function lyf_mq_has_key($mq, $key) {
    if (!is_array($mq)) return false;
    if (isset($mq['key']) && $mq['key'] === $key) return true;
    foreach ($mq as $v) if (is_array($v) && lyf_mq_has_key($v, $key)) return true;
    return false;
}
function lyf_mq_exists_keys($mq) {
    $keys = array();
    if (!is_array($mq)) return $keys;
    if (isset($mq['key']) && ($mq['compare'] ?? '') === 'EXISTS') $keys[] = $mq['key'];
    foreach ($mq as $v) if (is_array($v)) $keys = array_merge($keys, lyf_mq_exists_keys($v));
    return $keys;
}
function wc_get_orders($args) {
    // Fault injection (section 8): a failed query must never look clean.
    $fail = $GLOBALS['lyf_wc_orders_fail'];
    if ($fail === 'false') return false;
    if ($fail === 'throw') throw new Exception('injected wc_get_orders failure');
    if ($fail === 'last_error'
        || ($fail === 'residual_last_error' && ($args['limit'] ?? 0) === 1
            && ($args['return'] ?? '') === 'ids')
        || ($fail === 'batch_last_error' && ($args['limit'] ?? 0) > 1
            && ($args['return'] ?? '') === 'ids')) {
        $GLOBALS['wpdb']->last_error = 'injected wc_get_orders DB error';
        return array();
    }
    $mq = isset($args['meta_query']) ? $args['meta_query'] : array();
    $out = array();
    foreach ($GLOBALS['lyf_order_db'] as $id => $meta) {
        if (!empty($args['exclude']) && in_array((int) $id, array_map('intval', (array) $args['exclude']), true)) {
            continue;
        }
        if (isset($args['status'])) {
            $want = array_map(function ($s) {
                return strpos($s, 'wc-') === 0 ? substr($s, 3) : $s;
            }, (array) $args['status']);
            if (!in_array((string) ($meta['_status'] ?? ''), $want, true)) continue;
        }
        foreach (array('date_completed' => '_date_completed',
                       'date_modified' => '_date_modified') as $arg => $field) {
            if (isset($args[$arg])) {
                $cutoff = (int) substr((string) $args[$arg], 2); // '<=ts'
                if (!isset($meta[$field]) || (int) $meta[$field] > $cutoff) continue 2;
            }
        }
        if (($args['return'] ?? '') === 'ids') {
            // Residual / migration scan: any EXISTS key present.
            $hit = false;
            foreach (lyf_mq_exists_keys($mq) as $k) {
                if (array_key_exists($k, $meta)) { $hit = true; break; }
            }
            if ($hit) $out[] = (int) $id;
            continue;
        }
        if (isset($args['status'])) {
            // Retention sweep: single EXISTS key.
            $keys = lyf_mq_exists_keys($mq);
            if ($keys && !array_key_exists($keys[0], $meta)) continue;
            $out[] = new WC_Order($id);
        } elseif (lyf_mq_has_key($mq, 'pccc_confirmed')) {
            if (($meta['pccc_confirmed'] ?? '') === 'yes'
                && (array_key_exists('_billing_customs_auth', $meta)
                    || array_key_exists('_billing_customs_auth_enc', $meta)
                    || array_key_exists('_billing_customs_auth_expires', $meta))) {
                $out[] = new WC_Order($id);
            }
        } elseif (isset($meta['_billing_customs_auth_expires'])
            && (int)$meta['_billing_customs_auth_expires'] <= time()) {
            $out[] = new WC_Order($id);
        }
    }
    if (isset($args['limit']) && (int) $args['limit'] > 0) {
        $out = array_slice($out, 0, (int) $args['limit']);
    }
    return $out;
}
require dirname(__DIR__) . '/wp-mu-plugins/lyf-pccc-crypto.php';
require dirname(__DIR__) . '/wp-mu-plugins/lyf-store-custom-20261227.php';
require dirname(__DIR__) . '/wp-mu-plugins/lyf-pccc-confirm.php';
$fail = 0;
function check($name, $got, $want) { global $fail; $GLOBALS['lyf_check_count']++;
    $ok = ($got === $want); if (!$ok) $fail++;
    echo ($ok ? 'PASS' : 'FAIL') . " $name: got " . var_export($got, true)
        . " want " . var_export($want, true) . "\n"; }
function seed_order($id, $extra = array()) {
    $GLOBALS['lyf_order_db'][$id] = array_merge(array(
        '_billing_customs_auth_enc' => 'enc',
        '_billing_customs_auth_expires' => time() - 60,
    ), $extra);
}
// 1) Verified purge returns true and rows are gone.
$GLOBALS['lyf_order_db'] = array(); seed_order(1);
$GLOBALS['lyf_save_mode'] = 'ok';
check('verified purge true', lyf_purge_customs_auth(new WC_Order(1)), true);
check('otp rows gone', isset($GLOBALS['lyf_order_db'][1]['_billing_customs_auth_enc']), false);
// 2) save_meta_data() === false: not purged.
seed_order(2); $GLOBALS['lyf_save_mode'] = 'return_false';
check('save false purge false', lyf_purge_customs_auth(new WC_Order(2)), false);
check('otp remains after save false',
    isset($GLOBALS['lyf_order_db'][2]['_billing_customs_auth_enc']), true);
// 3) save lies (returns true, deletes nothing): reread catches it.
seed_order(3); $GLOBALS['lyf_save_mode'] = 'silent_noop';
check('silent noop purge false', lyf_purge_customs_auth(new WC_Order(3)), false);
// 4) Deferred purge ($save=false) is unverified: null, rows untouched.
seed_order(4); $GLOBALS['lyf_save_mode'] = 'ok';
check('deferred purge null', lyf_purge_customs_auth(new WC_Order(4), false), null);
check('deferred rows untouched',
    isset($GLOBALS['lyf_order_db'][4]['_billing_customs_auth_enc']), true);
// 5) Sweep counts only verified purges; failures alert + retry, and a
// buyer-confirmed order holding an unexpired OTP is also swept.
$GLOBALS['lyf_order_db'] = array();
seed_order(5); // expired, will purge ok
seed_order(6, array('pccc_confirmed' => 'yes',
    '_billing_customs_auth_expires' => time() + 600)); // confirmed, unexpired
$GLOBALS['lyf_opts'] = array(); $GLOBALS['lyf_scheduled'] = array();
$GLOBALS['lyf_save_mode'] = 'ok';
lyf_purge_expired_customs_auth_run();
check('sweep purged both', $GLOBALS['lyf_opts']['lyf_otp_cleanup_last']['purged'], 2);
check('sweep failed none', $GLOBALS['lyf_opts']['lyf_otp_cleanup_last']['failed'], 0);
// 6) Sweep with failing saves: purged stays 0, failed counted, alert
// recorded, continuation retry scheduled, no infinite batch loop.
$GLOBALS['lyf_order_db'] = array(); seed_order(7); seed_order(8);
$GLOBALS['lyf_opts'] = array(); $GLOBALS['lyf_scheduled'] = array();
$GLOBALS['lyf_save_mode'] = 'silent_noop';
lyf_purge_expired_customs_auth_run();
check('sweep failing purged 0', $GLOBALS['lyf_opts']['lyf_otp_cleanup_last']['purged'], 0);
check('sweep failing failed 2', $GLOBALS['lyf_opts']['lyf_otp_cleanup_last']['failed'], 2);
check('sweep failing alert reason',
    $GLOBALS['lyf_opts']['lyf_otp_cleanup_alert']['reason'], 'purge_verify_failed');
check('sweep failing retry scheduled',
    in_array('lyf_purge_expired_customs_auth_continue', $GLOBALS['lyf_scheduled'], true), true);

// 7) GPT c8fda98 P1 fault injection: plaintext-remaining DB checks
// fail closed (null error state, never zero-remaining) and the Store
// API finally block blocks checkout when cleanup is not verified.
function reset_db($rows = array(), $fail_modes = array(), $hpos_exists = true) {
    $GLOBALS['lyf_db_rows'] = array_merge(
        array('postmeta' => array(), 'hpos' => array(), 'usermeta' => array()), $rows);
    $GLOBALS['lyf_db_fail'] = $fail_modes;
    $GLOBALS['lyf_hpos_exists'] = $hpos_exists;
    $GLOBALS['wpdb']->last_error = '';
    $GLOBALS['lyf_save_mode'] = 'ok';
    $GLOBALS['lyf_scheduled'] = array();
    $GLOBALS['lyf_notes'] = array();
    $GLOBALS['lyf_wc_orders_fail'] = null;
    $GLOBALS['lyf_notices'] = array();
}
function seed_checkout_order($id, $country, $customer_id = 0, $extra = array()) {
    $GLOBALS['lyf_order_db'][$id] = array_merge(array(
        '_shipping_country' => $country, '_billing_country' => $country,
        '_customer_id' => $customer_id), $extra);
}
function run_store_api($order) {
    $cbs = $GLOBALS['lyf_hooks']['woocommerce_store_api_checkout_update_order_from_request'];
    $handler = end($cbs);
    try { $handler($order, null); return null; }
    catch (Throwable $e) { return $e; }
}
$GLOBALS['lyf_order_db'] = array();
seed_checkout_order(101, 'KR', 55);
$probe = new WC_Order(101);
// 7a) All three checks confirmed successful + clean => array() exactly.
reset_db();
check('remaining clean is empty array', lyf_pccc_plaintext_remaining($probe), array());
// Stale last_error from an earlier query must not poison a clean scan.
$GLOBALS['wpdb']->last_error = 'stale error from earlier query';
check('remaining ignores stale last_error', lyf_pccc_plaintext_remaining($probe), array());
// Residual row is reported, not hidden.
reset_db(array('postmeta' => array(array(101, '_billing_pccc'))));
check('remaining reports residual row', lyf_pccc_plaintext_remaining($probe),
    array('order:_billing_pccc'));
// Each DB failure is the null error state, never zero-remaining.
reset_db(array(), array('postmeta' => true));
check('remaining postmeta failure null', lyf_pccc_plaintext_remaining($probe), null);
reset_db(array(), array('postmeta' => 'null_no_error'));
check('remaining postmeta null-result null', lyf_pccc_plaintext_remaining($probe), null);
reset_db(array(), array('hpos_exists' => true), true);
check('remaining hpos-exists failure null', lyf_pccc_plaintext_remaining($probe), null);
// A failed existence check is not "table absent", even if it is absent.
reset_db(array(), array('hpos_exists' => true), false);
check('remaining hpos-exists failure not absent', lyf_pccc_plaintext_remaining($probe), null);
reset_db(array(), array(), false);
check('remaining hpos confirmed absent clean', lyf_pccc_plaintext_remaining($probe), array());
reset_db(array(), array('hpos' => true), true);
check('remaining hpos query failure null', lyf_pccc_plaintext_remaining($probe), null);
reset_db(array(), array('usermeta' => true));
check('remaining usermeta failure null', lyf_pccc_plaintext_remaining($probe), null);
reset_db();
check('remaining non-order null', lyf_pccc_plaintext_remaining(null), null);
check('remaining unsaved order null', lyf_pccc_plaintext_remaining(new WC_Order(0)), null);
// 7b) Verified purge: DB failure => false + flag + scheduled retry.
reset_db(array(), array('postmeta' => true));
check('verified purge DB failure false', lyf_purge_plaintext_pccc_verified($probe), false);
check('verified purge DB failure flagged',
    $GLOBALS['lyf_order_db'][101]['_lyf_pccc_purge_failed'], 'yes');
check('verified purge DB failure retry scheduled',
    in_array('lyf_pccc_purge_retry', $GLOBALS['lyf_scheduled'], true), true);
reset_db();
check('verified purge clean true', lyf_purge_plaintext_pccc_verified($probe), true);
// 7c) Store API finally: verified cleanup lets checkout complete and
// the plaintext rows are really gone from all three tables.
$plain_rows = array(
    'postmeta' => array(array(102, '_wc_shipping/lyf/pccc')),
    'hpos' => array(array(102, '_wc_shipping/lyf/pccc')),
    'usermeta' => array(array(55, '_wc_shipping/lyf/pccc')));
seed_checkout_order(102, 'US', 55, array('_wc_shipping/lyf/pccc' => 'P123456789012'));
reset_db($plain_rows);
check('store api non-KR clean no throw', run_store_api(new WC_Order(102)), null);
check('store api non-KR rows purged', $GLOBALS['lyf_db_rows'],
    array('postmeta' => array(), 'hpos' => array(), 'usermeta' => array()));
// Unverified cleanup (any of the three checks failing) blocks the
// otherwise-successful non-KR checkout completion.
foreach (array('postmeta', 'hpos_exists', 'hpos', 'usermeta') as $fail_table) {
    seed_checkout_order(102, 'US', 55, array('_wc_shipping/lyf/pccc' => 'P123456789012'));
    reset_db($plain_rows, array($fail_table => true));
    $e = run_store_api(new WC_Order(102));
    check("store api cleanup $fail_table failure blocks checkout",
        $e !== null && strpos($e->getMessage(), 'PCCC secure storage unavailable') !== false,
        true);
}
// KR valid PCCC: encrypts, cleanup verified, completes; plaintext gone.
seed_checkout_order(103, 'KR', 55, array('_wc_shipping/lyf/pccc' => 'P123456789012'));
reset_db(array(
    'postmeta' => array(array(103, '_wc_shipping/lyf/pccc')),
    'hpos' => array(array(103, '_wc_shipping/lyf/pccc')),
    'usermeta' => array(array(55, '_wc_shipping/lyf/pccc'))));
check('store api KR valid clean no throw', run_store_api(new WC_Order(103)), null);
check('store api KR valid enc decrypts',
    lyf_get_pccc_decrypted(new WC_Order(103)), 'P123456789012');
check('store api KR valid rows purged', $GLOBALS['lyf_db_rows'],
    array('postmeta' => array(), 'hpos' => array(), 'usermeta' => array()));
// KR valid PCCC but cleanup unverifiable: body succeeded, finally
// must still block normal completion.
seed_checkout_order(103, 'KR', 55, array('_wc_shipping/lyf/pccc' => 'P123456789012'));
reset_db(array('postmeta' => array(array(103, '_wc_shipping/lyf/pccc'))),
    array('hpos' => true));
$e = run_store_api(new WC_Order(103));
check('store api KR valid cleanup failure blocks checkout',
    $e !== null && strpos($e->getMessage(), 'PCCC secure storage unavailable') !== false,
    true);
// Body already failed (invalid PCCC) + cleanup failure: checkout
// stays blocked and the original error is not masked by cleanup's.
seed_checkout_order(104, 'KR', 55, array('_wc_shipping/lyf/pccc' => 'BAD!'));
reset_db(array('postmeta' => array(array(104, '_wc_shipping/lyf/pccc'))),
    array('postmeta' => true));
$e = run_store_api(new WC_Order(104));
check('store api invalid PCCC error preserved over cleanup failure',
    $e !== null && strpos($e->getMessage(), 'PCCC secure storage unavailable') === false,
    true);
// Body failed (missing PCCC), cleanup verified: original error stands.
seed_checkout_order(105, 'KR', 55);
reset_db();
$e = run_store_api(new WC_Order(105));
check('store api missing PCCC still blocked',
    $e !== null && strpos($e->getMessage(), 'PCCC secure storage unavailable') === false,
    true);

// 8) P1-1/P2-1..P2-5 fault injection.
function run_hook($hook, $args = array()) {
    try {
        foreach ((array) ($GLOBALS['lyf_hooks'][$hook] ?? array()) as $cb) {
            call_user_func_array($cb, $args);
        }
        return null;
    } catch (Throwable $e) { return $e; }
}
// 8a) Residual tri-state: clean / residual / unknown.
$GLOBALS['lyf_order_db'] = array(); reset_db();
check('residual state clean', lyf_pccc_plaintext_remaining_state(), 'clean');
check('residual wrapper clean false', lyf_plaintext_residual_exists(), false);
$GLOBALS['lyf_order_db'][201] = array('_billing_pccc' => 'P123456789012');
check('residual state order residual', lyf_pccc_plaintext_remaining_state(), 'residual');
check('residual wrapper residual true', lyf_plaintext_residual_exists(), true);
$GLOBALS['lyf_order_db'] = array();
reset_db(array('usermeta' => array(array(9, '_billing_pccc'))));
check('residual state usermeta residual (never excluded)',
    lyf_pccc_plaintext_remaining_state(), 'residual');
check('residual usermeta keys include allowed-save keys',
    array(in_array('_billing_pccc', lyf_pccc_residual_usermeta_keys(), true),
          in_array('billing_pccc', lyf_pccc_residual_usermeta_keys(), true)),
    array(true, true));
reset_db(); $GLOBALS['lyf_wc_orders_fail'] = 'false';
check('residual wc_get_orders false unknown', lyf_pccc_plaintext_remaining_state(), 'unknown');
check('residual wrapper unknown null', lyf_plaintext_residual_exists(), null);
reset_db(); $GLOBALS['lyf_wc_orders_fail'] = 'throw';
check('residual wc_get_orders throw unknown', lyf_pccc_plaintext_remaining_state(), 'unknown');
reset_db(); $GLOBALS['lyf_wc_orders_fail'] = 'last_error';
check('residual wc_get_orders empty+last_error unknown',
    lyf_pccc_plaintext_remaining_state(), 'unknown');
reset_db(array(), array('usermeta' => true));
check('residual usermeta get_var failure unknown',
    lyf_pccc_plaintext_remaining_state(), 'unknown');
reset_db(array(), array('prepare' => true));
check('residual prepare failure unknown', lyf_pccc_plaintext_remaining_state(), 'unknown');
reset_db();
$saved_wpdb = $GLOBALS['wpdb']; $GLOBALS['wpdb'] = null;
check('residual wpdb missing unknown', lyf_pccc_plaintext_remaining_state(), 'unknown');
$GLOBALS['wpdb'] = $saved_wpdb;
$GLOBALS['lyf_order_db'][202] = array('_billing_customs_auth' => '123456');
reset_db(array(), array('usermeta' => true));
check('residual evidence wins over sibling failure',
    lyf_pccc_plaintext_remaining_state(), 'residual');
$GLOBALS['lyf_order_db'] = array();
reset_db(array('usermeta' => array(array(9, 'billing_pccc'))));
$GLOBALS['lyf_wc_orders_fail'] = 'false';
check('residual usermeta evidence wins over order query failure',
    lyf_pccc_plaintext_remaining_state(), 'residual');
// 8b) Migration: unknown / query failure never done; clean done.
$GLOBALS['lyf_order_db'] = array(); $GLOBALS['lyf_opts'] = array(); reset_db();
$GLOBALS['lyf_wc_orders_fail'] = 'residual_last_error';
$mig = lyf_migrate_plaintext_customs_meta(100);
check('migration residual unknown not done', $mig['done'], false);
check('migration residual state unknown', $mig['residual_state'], 'unknown');
check('migration residual plaintext null', $mig['residual_plaintext'], null);
$GLOBALS['lyf_opts'] = array(); reset_db();
$GLOBALS['lyf_wc_orders_fail'] = 'batch_last_error';
$mig = lyf_migrate_plaintext_customs_meta(100);
check('migration batch query failure not done', $mig['done'], false);
check('migration batch query_failed flag', $mig['query_failed'], true);
check('migration batch failure code -2', $mig['failed'], -2);
$GLOBALS['lyf_opts'] = array(); reset_db();
$mig = lyf_migrate_plaintext_customs_meta(100);
check('migration proven clean done', $mig['done'], true);
check('migration clean state', $mig['residual_state'], 'clean');
$GLOBALS['lyf_opts'] = array('lyf_pccc_migration_progress' => array(
    'failed_ids' => array(), 'done' => true, 'residual_plaintext' => false));
reset_db(); $GLOBALS['lyf_wc_orders_fail'] = 'residual_last_error';
$retry = lyf_migrate_retry_failed();
check('retry residual unknown not done', $retry['done'], false);
check('retry residual state unknown', $retry['residual_state'], 'unknown');
check('retry unknown clears stale done in progress',
    $GLOBALS['lyf_opts']['lyf_pccc_migration_progress']['done'], false);
// 8c) Country validation fail-closed.
check('country valid/invalid map',
    array_map('lyf_is_valid_country_code',
        array('KR', 'kr', 'JP', 'US', 'GB', '', 'XX', 'EU', 'UK', 'KOR', 'K1', 'ZZ')),
    array(true, true, true, true, true, false, false, false, false, false, false, false));
foreach (array(array('XX', '', 1), array('US', '', 0), array('', '', 1),
               array('KR', 'P123456789012', 0), array('KR', '', 1)) as $case) {
    $GLOBALS['lyf_notices'] = array();
    $_POST = array('billing_country' => $case[0], 'billing_pccc' => $case[1]);
    run_hook('woocommerce_checkout_process');
    check('classic checkout_process country ' . ($case[0] === '' ? '(empty)' : $case[0])
        . ' pccc=' . ($case[1] === '' ? 'no' : 'yes') . ' notices',
        count($GLOBALS['lyf_notices']), $case[2]);
}
$_POST = array();
seed_checkout_order(301, 'XX', 55, array('_wc_shipping/lyf/pccc' => 'P123456789012'));
reset_db(array('postmeta' => array(array(301, '_wc_shipping/lyf/pccc'))));
$e = run_store_api(new WC_Order(301));
check('store api XX country blocked',
    $e !== null && strpos($e->getMessage(), 'select your shipping country') !== false, true);
check('store api XX plaintext still purged', $GLOBALS['lyf_db_rows']['postmeta'], array());
seed_checkout_order(302, 'XX', 55);
reset_db();
$e = run_hook('woocommerce_checkout_create_order', array(new WC_Order(302), array()));
check('classic create_order XX blocked',
    $e !== null && strpos($e->getMessage(), 'select your shipping country') !== false, true);
// 8d) Classic purge return checked (P2-1).
$GLOBALS['lyf_order_db'][0] = array('_shipping_country' => 'US', '_billing_country' => 'US');
reset_db();
check('purge unsaved order deferred null', lyf_purge_store_api_pccc_meta(new WC_Order(0)), null);
check('classic create unsaved non-KR no throw',
    run_hook('woocommerce_checkout_create_order', array(new WC_Order(0), array())), null);
seed_checkout_order(303, 'US', 55, array('_wc_shipping/lyf/pccc' => 'P123456789012'));
reset_db(array('postmeta' => array(array(303, '_wc_shipping/lyf/pccc')),
               'usermeta' => array(array(55, '_wc_shipping/lyf/pccc'))));
check('classic create saved non-KR clean no throw',
    run_hook('woocommerce_checkout_create_order', array(new WC_Order(303), array())), null);
check('classic create saved non-KR rows purged', $GLOBALS['lyf_db_rows'],
    array('postmeta' => array(), 'hpos' => array(), 'usermeta' => array()));
seed_checkout_order(304, 'US', 55);
$GLOBALS['lyf_opts'] = array();
reset_db(array(), array('postmeta' => true));
$e = run_hook('woocommerce_checkout_create_order', array(new WC_Order(304), array()));
check('classic create purge failure blocks',
    $e !== null && strpos($e->getMessage(), 'PCCC secure storage unavailable') !== false, true);
check('classic create purge failure flagged',
    $GLOBALS['lyf_order_db'][304]['_lyf_pccc_purge_failed'], 'yes');
check('classic create purge failure alert context',
    $GLOBALS['lyf_opts']['lyf_pccc_purge_alert']['context'], 'create_order_non_kr');
check('classic create purge failure retry scheduled',
    in_array('lyf_pccc_purge_retry', $GLOBALS['lyf_scheduled'], true), true);
seed_checkout_order(305, 'US', 55); reset_db();
check('classic order_processed clean no throw',
    run_hook('woocommerce_checkout_order_processed', array(305)), null);
seed_checkout_order(306, 'US', 55); $GLOBALS['lyf_opts'] = array();
reset_db(array(), array('hpos' => true));
$e = run_hook('woocommerce_checkout_order_processed', array(306));
check('classic order_processed purge failure blocks',
    $e !== null && strpos($e->getMessage(), 'PCCC secure storage unavailable') !== false, true);
check('classic order_processed purge failure flagged',
    $GLOBALS['lyf_order_db'][306]['_lyf_pccc_purge_failed'], 'yes');
check('classic order_processed purge failure alert context',
    $GLOBALS['lyf_opts']['lyf_pccc_purge_alert']['context'], 'order_processed');
$GLOBALS['lyf_opts'] = array(); reset_db();
$e = run_hook('woocommerce_checkout_order_processed', array(9999));
check('classic order_processed missing order blocks', $e !== null, true);
check('classic order_processed missing alert context',
    $GLOBALS['lyf_opts']['lyf_pccc_purge_alert']['context'],
    'order_processed_missing_order');
// 8e) Retention: only terminal/completed, query failure alerts.
$GLOBALS['lyf_order_db'] = array();
$old = time() - 200 * DAY_IN_SECONDS;
foreach (array(401 => 'pending', 402 => 'processing', 403 => 'on-hold',
               404 => 'completed', 405 => 'cancelled', 406 => 'refunded',
               407 => 'failed', 408 => 'trash') as $oid => $status) {
    $GLOBALS['lyf_order_db'][$oid] = array('_status' => $status,
        '_billing_pccc_enc' => 'enc',
        '_date_completed' => $old, '_date_modified' => $old);
}
$GLOBALS['lyf_order_db'][409] = array('_status' => 'completed',
    '_billing_pccc_enc' => 'enc',
    '_date_completed' => time(), '_date_modified' => $old);
$GLOBALS['lyf_order_db'][410] = array('_status' => 'cancelled',
    '_billing_pccc_enc' => 'enc',
    '_date_completed' => $old, '_date_modified' => time());
$GLOBALS['lyf_opts'] = array(); reset_db();
$stats = lyf_cleanup_expired_customs_meta_run();
check('retention open orders keep PCCC',
    array(isset($GLOBALS['lyf_order_db'][401]['_billing_pccc_enc']),
          isset($GLOBALS['lyf_order_db'][402]['_billing_pccc_enc']),
          isset($GLOBALS['lyf_order_db'][403]['_billing_pccc_enc'])),
    array(true, true, true));
check('retention terminal orders cleaned',
    array(isset($GLOBALS['lyf_order_db'][404]['_billing_pccc_enc']),
          isset($GLOBALS['lyf_order_db'][405]['_billing_pccc_enc']),
          isset($GLOBALS['lyf_order_db'][406]['_billing_pccc_enc']),
          isset($GLOBALS['lyf_order_db'][407]['_billing_pccc_enc']),
          isset($GLOBALS['lyf_order_db'][408]['_billing_pccc_enc'])),
    array(false, false, false, false, false));
check('retention recent terminal orders keep PCCC',
    array(isset($GLOBALS['lyf_order_db'][409]['_billing_pccc_enc']),
          isset($GLOBALS['lyf_order_db'][410]['_billing_pccc_enc'])),
    array(true, true));
check('retention deleted count', $stats['deleted'], 5);
check('retention query_failed zero', $stats['query_failed'], 0);
check('retention modified statuses terminal only',
    lyf_customs_cleanup_modified_statuses(),
    array('wc-cancelled', 'wc-refunded', 'wc-failed', 'wc-trash'));
check('retention terminal list excludes open',
    array(in_array('wc-completed', lyf_customs_cleanup_terminal_statuses(), true),
          in_array('wc-pending', lyf_customs_cleanup_terminal_statuses(), true),
          in_array('wc-processing', lyf_customs_cleanup_terminal_statuses(), true),
          in_array('wc-on-hold', lyf_customs_cleanup_terminal_statuses(), true)),
    array(true, false, false, false));
$GLOBALS['lyf_order_db'][411] = array('_status' => 'completed',
    '_billing_pccc_enc' => 'enc',
    '_date_completed' => $old, '_date_modified' => $old);
$GLOBALS['lyf_opts'] = array(); reset_db();
$GLOBALS['lyf_wc_orders_fail'] = 'last_error';
$stats = lyf_cleanup_expired_customs_meta_run();
check('retention query failure counted', $stats['query_failed'] > 0, true);
check('retention query failure alert reason',
    $GLOBALS['lyf_opts']['lyf_customs_cleanup_alert']['reason'], 'query_failed');
check('retention query failure retry scheduled',
    in_array('lyf_cleanup_expired_customs_meta', $GLOBALS['lyf_scheduled'], true), true);
check('retention query failure deletes nothing',
    isset($GLOBALS['lyf_order_db'][411]['_billing_pccc_enc']), true);
// 8f) OTP sweep query failure + post-confirm purge verification.
$GLOBALS['lyf_order_db'] = array(); seed_order(501);
$GLOBALS['lyf_opts'] = array(); reset_db();
$GLOBALS['lyf_wc_orders_fail'] = 'last_error';
lyf_purge_expired_customs_auth_run();
check('otp sweep query failure counted',
    $GLOBALS['lyf_opts']['lyf_otp_cleanup_last']['query_failed'] > 0, true);
check('otp sweep query failure alert reason',
    $GLOBALS['lyf_opts']['lyf_otp_cleanup_alert']['reason'], 'query_failed');
check('otp sweep query failure retry scheduled',
    in_array('lyf_purge_expired_customs_auth_continue', $GLOBALS['lyf_scheduled'], true), true);
check('otp sweep query failure purged zero',
    $GLOBALS['lyf_opts']['lyf_otp_cleanup_last']['purged'], 0);
check('otp sweep query failure OTP remains',
    isset($GLOBALS['lyf_order_db'][501]['_billing_customs_auth_enc']), true);
$GLOBALS['lyf_order_db'][502] = array('pccc_confirmed' => 'yes'); reset_db();
check('confirm otp verify clean true',
    lyf_pccc_verify_otp_purged_after_confirm(502), true);
seed_order(503, array('pccc_confirmed' => 'yes',
    '_billing_customs_auth_expires' => time() + 600));
reset_db();
check('confirm otp residual purged verified true',
    lyf_pccc_verify_otp_purged_after_confirm(503), true);
check('confirm otp residual rows gone',
    isset($GLOBALS['lyf_order_db'][503]['_billing_customs_auth_enc']), false);
seed_order(504, array('pccc_confirmed' => 'yes',
    '_billing_customs_auth_expires' => time() + 600));
$GLOBALS['lyf_opts'] = array(); reset_db();
$GLOBALS['lyf_save_mode'] = 'silent_noop';
check('confirm otp unpurgeable false',
    lyf_pccc_verify_otp_purged_after_confirm(504), false);
check('confirm otp unpurgeable alert order',
    $GLOBALS['lyf_opts']['lyf_otp_confirm_purge_alert']['order_id'], 504);
check('confirm otp unpurgeable retry scheduled',
    in_array('lyf_purge_expired_customs_auth_continue', $GLOBALS['lyf_scheduled'], true), true);
$GLOBALS['lyf_save_mode'] = 'ok';
// 8g) Token page code-side protections (source assertions; Nginx
// log redaction is production-unverified by design, see comment).
$confirm_src = file_get_contents(dirname(__DIR__) . '/wp-mu-plugins/lyf-pccc-confirm.php');
check('token page no-referrer header',
    strpos($confirm_src, "header('Referrer-Policy: no-referrer')") !== false, true);
check('token page no-store header',
    strpos($confirm_src, "header('Cache-Control: no-store, private')") !== false, true);
check('token production log redaction marked unverified',
    strpos($confirm_src, 'PRODUCTION NOT VERIFIED') !== false, true);
check('token stripped from address bar',
    strpos($confirm_src, 'history.replaceState') !== false, true);
check('token forms post to token-free action',
    substr_count($confirm_src, "add_query_arg(['lyf_pccc_confirm' => '1', 'order_id' => \$id]") >= 2, true);

echo 'TOTAL assertions=' . $GLOBALS['lyf_check_count'] . ' failures=' . $fail . "\n";
exit($fail ? 1 : 0);
