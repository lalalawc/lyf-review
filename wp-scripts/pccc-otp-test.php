<?php
// Standalone: php wp-scripts/pccc-otp-test.php
// Covers GPT 629e78f #12: OTP purge counts only when save_meta_data()
// succeeds AND a fresh reread verifies the rows are gone.
// Also covers GPT c8fda98 P1 fault injection (section 7 below):
// lyf_pccc_plaintext_remaining() DB failures (postmeta / HPOS table
// existence / HPOS / usermeta) must return the null error state --
// never zero-remaining -- and the Store API finally block must block
// checkout completion when plaintext cleanup is not verified.
define('ABSPATH', '/tmp/');
define('LYF_PCCC_KEY', base64_encode(str_repeat('k', 32)));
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
function delete_metadata($type, $id, $key, $value = '', $delete_all = false) { return true; }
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
    public $last_error = '';
    private $last_args = array();
    public function esc_like($s) { return addcslashes($s, '_%\\'); }
    public function prepare($sql, $args = null) {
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
    public function get_var($sql) { // SHOW TABLES LIKE %s (HPOS existence)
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
function wc_get_orders($args) {
    $out = array();
    $mq = isset($args['meta_query']) ? $args['meta_query'] : array();
    $confirmed_query = isset($mq['relation']);
    foreach ($GLOBALS['lyf_order_db'] as $id => $meta) {
        if ($confirmed_query) {
            if (($meta['pccc_confirmed'] ?? '') === 'yes'
                && array_key_exists('_billing_customs_auth_enc', $meta)) {
                $out[] = new WC_Order($id);
            }
        } elseif (isset($meta['_billing_customs_auth_expires'])
            && (int)$meta['_billing_customs_auth_expires'] <= time()) {
            $out[] = new WC_Order($id);
        }
    }
    return $out;
}
require dirname(__DIR__) . '/wp-mu-plugins/lyf-pccc-crypto.php';
require dirname(__DIR__) . '/wp-mu-plugins/lyf-store-custom-20261227.php';
$fail = 0;
function check($name, $got, $want) { global $fail; $ok = ($got === $want); if (!$ok) $fail++;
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
exit($fail ? 1 : 0);
