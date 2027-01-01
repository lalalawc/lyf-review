<?php
// Standalone: php wp-scripts/pccc-otp-test.php
// Covers GPT 629e78f #12: OTP purge counts only when save_meta_data()
// succeeds AND a fresh reread verifies the rows are gone.
define('ABSPATH', '/tmp/');
$GLOBALS['lyf_opts'] = array();
$GLOBALS['lyf_scheduled'] = array();
$GLOBALS['lyf_order_db'] = array(); // id => meta array (the "database")
$GLOBALS['lyf_save_mode'] = 'ok';   // ok | return_false | silent_noop
function add_action($hook, $cb = null) {}
function add_filter($tag, $fn = null, $prio = 10, $args = 1) {}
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
    public function save_meta_data() {
        if ($GLOBALS['lyf_save_mode'] === 'return_false') return false;
        if ($GLOBALS['lyf_save_mode'] === 'silent_noop') return true; // lies
        foreach (array_keys($this->pending_delete) as $k) {
            unset($GLOBALS['lyf_order_db'][$this->id][$k]);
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
exit($fail ? 1 : 0);
