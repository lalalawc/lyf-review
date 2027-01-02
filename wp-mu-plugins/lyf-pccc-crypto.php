<?php
/**
 * Plugin Name: LYF PCCC Crypto (P0 fix, GPT round 5)
 * Description: PCCC AES-256-GCM encrypted storage, masked admin display,
 *              customs OTP immediate purge + 15-minute expiry,
 *              plaintext migration with decrypt verification.
 * Version: 0.2.0-20261231-v2 (P0-1 Store API plaintext keys, P0-2 migration auto-mount)
 *
 * Deploy prerequisites (formal site, after tan approval + backup):
 *   define('LYF_PCCC_KEY', '<base64 of 32 random bytes>'); // wp-config.php only, never in Git/DB
 * If LYF_PCCC_KEY is missing/invalid, plaintext is NEVER stored:
 * only a mask + key-missing flag are kept and an order note is added.
 */
if (!defined('ABSPATH')) {
    exit;
}

if (!defined('LYF_CUSTOMS_AUTH_TTL_SECONDS')) {
    define('LYF_CUSTOMS_AUTH_TTL_SECONDS', 15 * 60);
}

/* ---------- crypto helpers ---------- */

function lyf_pccc_key() {
    if (!defined('LYF_PCCC_KEY') || !is_string(LYF_PCCC_KEY) || LYF_PCCC_KEY === '') {
        return null;
    }
    $raw = base64_decode(LYF_PCCC_KEY, true);
    if ($raw === false || strlen($raw) !== 32) {
        return null;
    }
    return $raw;
}

/** Returns 'v1:<base64 iv|tag|ciphertext>' or null when no valid key. */
function lyf_pccc_encrypt($plaintext) {
    $key = lyf_pccc_key();
    if ($key === null || !function_exists('openssl_encrypt')) {
        return null;
    }
    try { $iv = random_bytes(12); } catch (Throwable $e) { return null; }
    $tag = '';
    $cipher = openssl_encrypt((string) $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($cipher === false) {
        return null;
    }
    return 'v1:' . base64_encode($iv . $tag . $cipher);
}

function lyf_pccc_decrypt($stored) {
    $key = lyf_pccc_key();
    if ($key === null || !is_string($stored) || strpos($stored, 'v1:') !== 0) {
        return null;
    }
    $blob = base64_decode(substr($stored, 3), true);
    if ($blob === false || strlen($blob) < 29) {
        return null;
    }
    $iv = substr($blob, 0, 12);
    $tag = substr($blob, 12, 16);
    $cipher = substr($blob, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    return $plain === false ? null : $plain;
}

function lyf_pccc_mask($pccc) {
    $pccc = (string) $pccc;
    if (strlen($pccc) < 5) {
        return '*****';
    }
    return substr($pccc, 0, 2) . str_repeat('*', strlen($pccc) - 4) . substr($pccc, -2);
}

/* ---------- storage: never persist plaintext ---------- */

/**
 * P0-1 (2026-12-31 v2): WooCommerce additional checkout fields persist the
 * raw Store API value as PLAINTEXT order meta _wc_billing/lyf/pccc and
 * _wc_shipping/lyf/pccc (address fields may also land in customer meta).
 * Every plaintext PCCC key, on the order and on the customer, is listed
 * here once; migration, residual scan, cleanup and the Store API handler
 * all purge exactly these keys so encrypted storage is not bypassed.
 */
function lyf_pccc_plaintext_order_meta_keys() {
    return array('_billing_pccc', '_wc_billing/lyf/pccc', '_wc_shipping/lyf/pccc');
}
function lyf_pccc_plaintext_customer_meta_keys() {
    return array('_billing_pccc', 'billing_pccc',
                 '_wc_billing/lyf/pccc', '_wc_shipping/lyf/pccc',
                 'billing_lyf/pccc', 'shipping_lyf/pccc');
}
/** Delete plaintext PCCC from the order object (caller saves) and, when the
 *  order has a registered customer, from that customer's meta immediately. */
function lyf_purge_plaintext_pccc_meta($order) {
    if (!($order instanceof WC_Order)) {
        return;
    }
    foreach (lyf_pccc_plaintext_order_meta_keys() as $k) {
        $order->delete_meta_data($k);
    }
    $customer_id = (int) $order->get_customer_id();
    if ($customer_id > 0) {
        foreach (lyf_pccc_plaintext_customer_meta_keys() as $k) {
            delete_user_meta($customer_id, $k);
        }
    }
}

/**
 * GPT c8fda98 P1: HPOS table presence as a tri-state. Returns true
 * (table exists), false (confirmed absent), or null (the existence
 * check itself failed). get_var() returns null both for "no such
 * table" and for a failed query, so $wpdb->last_error -- cleared
 * before the query -- is what tells them apart; a failed check must
 * never be read as "no HPOS table, nothing to verify".
 */
function lyf_pccc_hpos_table_state() {
    global $wpdb;
    if (!isset($wpdb) || !is_object($wpdb)
        || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) {
        return null;
    }
    $hpos = $wpdb->prefix . 'wc_orders_meta';
    // esc_like: '_' in the table name is a LIKE wildcard otherwise.
    $like = method_exists($wpdb, 'esc_like') ? $wpdb->esc_like($hpos) : $hpos;
    $sql = $wpdb->prepare('SHOW TABLES LIKE %s', $like);
    if (!is_string($sql) || $sql === '') return null;
    $wpdb->last_error = '';
    $found = $wpdb->get_var($sql);
    if ((string) $wpdb->last_error !== '') return null;
    if (is_string($found) && $found !== '') return true;
    if ($found === null || $found === '') return false;
    return null;
}

/**
 * GPT 65c2e91 P1-2: deletion is not proof. Re-read the DATABASE
 * (postmeta + HPOS wc_orders_meta when present + usermeta, bypassing
 * object caches) and return every plaintext key still present.
 *
 * GPT c8fda98 P1 (fail-closed): returns null -- a distinct error
 * state, NOT an empty array -- whenever any of the three checks
 * (postmeta / HPOS / usermeta) cannot be confirmed successful:
 * prepare() failure, get_col() returning null/non-array, a non-empty
 * $wpdb->last_error after the query, a failed HPOS existence check,
 * a missing $wpdb, a non-order argument, or an order with no ID yet
 * (its rows cannot be DB-verified). An empty array therefore means
 * exactly one thing: every applicable check ran successfully and
 * found zero plaintext rows. Callers must treat null as "plaintext
 * may still exist", never as zero remaining.
 */
function lyf_pccc_plaintext_remaining($order) {
    global $wpdb;
    if (!($order instanceof WC_Order)) return null;
    if (!isset($wpdb) || !is_object($wpdb)
        || !method_exists($wpdb, 'get_col') || !method_exists($wpdb, 'prepare')) {
        return null;
    }
    $oid = (int) $order->get_id();
    if ($oid <= 0) return null;
    // One confirmed-successful get_col(), or null on any failure.
    $query_keys = function ($sql, $args) use ($wpdb) {
        $prepared = $wpdb->prepare($sql, $args);
        if (!is_string($prepared) || $prepared === '') return null;
        $wpdb->last_error = '';
        $found = $wpdb->get_col($prepared);
        if (!is_array($found) || (string) $wpdb->last_error !== '') return null;
        return $found;
    };
    $remaining = array();
    $keys = lyf_pccc_plaintext_order_meta_keys();
    $placeholders = implode(',', array_fill(0, count($keys), '%s'));
    $found = $query_keys(
        "SELECT meta_key FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key IN ($placeholders)",
        array_merge(array($oid), $keys));
    if ($found === null) return null;
    foreach ($found as $k) $remaining[] = 'order:' . $k;
    $hpos_state = lyf_pccc_hpos_table_state();
    if ($hpos_state === null) return null;
    if ($hpos_state) {
        $hpos = $wpdb->prefix . 'wc_orders_meta';
        $found = $query_keys(
            "SELECT meta_key FROM $hpos WHERE order_id=%d AND meta_key IN ($placeholders)",
            array_merge(array($oid), $keys));
        if ($found === null) return null;
        foreach ($found as $k) $remaining[] = 'order-hpos:' . $k;
    }
    $customer_id = (int) $order->get_customer_id();
    if ($customer_id > 0) {
        $ukeys = lyf_pccc_plaintext_customer_meta_keys();
        $uph = implode(',', array_fill(0, count($ukeys), '%s'));
        $found = $query_keys(
            "SELECT meta_key FROM {$wpdb->usermeta} WHERE user_id=%d AND meta_key IN ($uph)",
            array_merge(array($customer_id), $ukeys));
        if ($found === null) return null;
        foreach ($found as $k) $remaining[] = 'user:' . $k;
    }
    return array_values(array_unique($remaining));
}

/**
 * Purge plaintext, persist, verify from DB; on residual rows retry
 * once with direct row deletion, then flag + log + schedule a
 * retry instead of silently assuming success. Returns true only
 * when the database proves no plaintext key remains.
 *
 * GPT c8fda98 P1: a null from lyf_pccc_plaintext_remaining() (a DB
 * check failed, so zero remaining was NOT proven) takes exactly the
 * same fail-closed path as residual rows -- direct-delete retry,
 * re-verify, then flag + log + scheduled retry + false. It is never
 * read as an empty result.
 */
function lyf_purge_plaintext_pccc_verified($order) {
    global $wpdb;
    if (!($order instanceof WC_Order)) return false;
    lyf_purge_plaintext_pccc_meta($order);
    $order->save_meta_data();
    $remaining = lyf_pccc_plaintext_remaining($order);
    if ($remaining === null || $remaining) {
        // Direct row deletion retry (object-layer delete did not
        // stick, or the first verification query failed). Deletes are
        // idempotent; the re-verification below is what decides.
        $oid = (int) $order->get_id();
        if ($oid > 0 && isset($wpdb) && is_object($wpdb)
            && method_exists($wpdb, 'delete')) {
            // null (existence check failed): still attempt the HPOS
            // delete -- if the table truly is absent the delete just
            // errors, and the re-verification stays fail-closed.
            $hpos_state = lyf_pccc_hpos_table_state();
            foreach (lyf_pccc_plaintext_order_meta_keys() as $k) {
                $wpdb->delete($wpdb->postmeta, array('post_id' => $oid, 'meta_key' => $k));
                if ($hpos_state !== false) {
                    $wpdb->delete($wpdb->prefix . 'wc_orders_meta',
                        array('order_id' => $oid, 'meta_key' => $k));
                }
            }
            $customer_id = (int) $order->get_customer_id();
            if ($customer_id > 0) {
                foreach (lyf_pccc_plaintext_customer_meta_keys() as $k) {
                    $wpdb->delete($wpdb->usermeta, array('user_id' => $customer_id, 'meta_key' => $k));
                }
            }
        }
        wp_cache_delete($oid, 'post_meta');
        $remaining = lyf_pccc_plaintext_remaining($order);
    }
    if ($remaining === null || $remaining) {
        error_log(sprintf('[lyf] PCCC plaintext purge NOT verified order=%d remaining=%s',
            (int) $order->get_id(),
            $remaining === null
                ? 'DB-VERIFICATION-ERROR (fail-closed, zero remaining not proven)'
                : implode(',', $remaining)));
        if ((int) $order->get_id() > 0) {
            $order->update_meta_data('_lyf_pccc_purge_failed', 'yes');
            $order->add_order_note('LYF: PCCC plaintext purge could not be verified; retry scheduled.');
            $order->save_meta_data();
            if (function_exists('wp_schedule_single_event')
                && !wp_next_scheduled('lyf_pccc_purge_retry', array((int) $order->get_id()))) {
                wp_schedule_single_event(time() + 300, 'lyf_pccc_purge_retry',
                    array((int) $order->get_id()));
            }
        }
        return false;
    }
    if ((string) $order->get_meta('_lyf_pccc_purge_failed') !== '') {
        $order->delete_meta_data('_lyf_pccc_purge_failed');
        $order->save_meta_data();
    }
    return true;
}
add_action('lyf_pccc_purge_retry', function ($order_id) {
    $order = function_exists('wc_get_order') ? wc_get_order((int) $order_id) : null;
    if ($order) lyf_purge_plaintext_pccc_verified($order);
});

/** Purge plaintext PCCC from ALL customer meta (migration/cleanup backstop).
 *  Store API address-field keys are always purged; legacy billing_pccc
 *  usermeta is purged unless explicitly allowed by constant. */
function lyf_purge_all_customer_plaintext_pccc_meta() {
    $keys = array('_wc_billing/lyf/pccc', '_wc_shipping/lyf/pccc',
                  'billing_lyf/pccc', 'shipping_lyf/pccc');
    if (!defined('LYF_ALLOW_SAVE_PCCC_TO_USERMETA') || !LYF_ALLOW_SAVE_PCCC_TO_USERMETA) {
        $keys[] = '_billing_pccc';
        $keys[] = 'billing_pccc';
    }
    foreach ($keys as $k) {
        delete_metadata('user', 0, $k, '', true);
    }
}

/**
 * Store PCCC encrypted in _billing_pccc_enc; always delete plaintext meta.
 * Returns true when encrypted value was stored.
 */
function lyf_store_pccc_encrypted($order, $pccc) {
    lyf_purge_plaintext_pccc_meta($order);
    $enc = lyf_pccc_encrypt($pccc);
    if ($enc === null) {
        $order->delete_meta_data('_billing_pccc_enc');
        $order->update_meta_data('_billing_pccc_mask', lyf_pccc_mask($pccc));
        $order->update_meta_data('_lyf_pccc_key_missing', 'yes');
        $order->add_order_note('LYF: LYF_PCCC_KEY missing/invalid, PCCC plaintext NOT stored (mask only).');
        return false;
    }
    $order->update_meta_data('_billing_pccc_enc', $enc);
    $order->update_meta_data('_billing_pccc_mask', lyf_pccc_mask($pccc));
    $order->delete_meta_data('_lyf_pccc_key_missing');
    return true;
}

function lyf_get_pccc_decrypted($order) {
    return lyf_pccc_decrypt((string) $order->get_meta('_billing_pccc_enc'));
}

/** OTP: encrypted + expiry timestamp; plaintext meta always deleted. */
function lyf_store_customs_auth_encrypted($order, $auth) {
    $order->delete_meta_data('_billing_customs_auth');
    $enc = lyf_pccc_encrypt($auth);
    if ($enc === null) {
        $order->delete_meta_data('_billing_customs_auth_enc');
        $order->delete_meta_data('_billing_customs_auth_expires');
        $order->add_order_note('LYF: LYF_PCCC_KEY missing/invalid, customs OTP NOT stored.');
        return false;
    }
    $order->update_meta_data('_billing_customs_auth_enc', $enc);
    $order->update_meta_data('_billing_customs_auth_expires', time() + LYF_CUSTOMS_AUTH_TTL_SECONDS);
    return true;
}

/** Immediate purge: call after successful customs confirmation / consumption.
   $save=false defers persistence to the caller's single $order->save()
   (confirm flow: purge only AFTER final lock-ownership check, so no meta
   is written before that check) and returns null (unverified here).
   With $save=true (GPT 629e78f #12): check save_meta_data() and verify
   by cache-cleared fresh reread that all three OTP rows are actually
   gone; returns true only then. A failed/unverifiable purge returns
   false and is logged -- callers must not count it as purged. */
function lyf_purge_customs_auth($order, $save = true) {
    $order->delete_meta_data('_billing_customs_auth');
    $order->delete_meta_data('_billing_customs_auth_enc');
    $order->delete_meta_data('_billing_customs_auth_expires');
    if (!$save) return null;
    $oid = method_exists($order, 'get_id') ? (int) $order->get_id() : 0;
    if ($order->save_meta_data() === false) {
        error_log('LYF OTP purge: save_meta_data failed for order ' . $oid . '; OTP may remain, retry scheduled by caller.');
        return false;
    }
    $fresh = $oid > 0 && function_exists('lyf_pccc_fresh_order')
        ? lyf_pccc_fresh_order($oid) : null;
    if (!$fresh) {
        error_log('LYF OTP purge: fresh reread unavailable for order ' . $oid . '; purge NOT verified.');
        return false;
    }
    foreach (array('_billing_customs_auth', '_billing_customs_auth_enc',
                   '_billing_customs_auth_expires') as $k) {
        if (lyf_order_meta_all_values($fresh, $k)) {
            error_log('LYF OTP purge: verify failed for order ' . $oid . ', key ' . $k . ' still present.');
            return false;
        }
    }
    return true;
}

/* Purge OTP the moment PCCC confirmation succeeds (existing confirm flow
   sets pccc_confirmed=yes; hook both meta update and order status change). */
add_action('woocommerce_order_object_updated_props', function ($order) {
    if ($order instanceof WC_Order && $order->get_meta('pccc_confirmed') === 'yes') {
        if ((string) $order->get_meta('_billing_customs_auth_enc') !== ''
            || (string) $order->get_meta('_billing_customs_auth') !== '') {
            if (lyf_purge_customs_auth($order) !== true) {
                // Not verified purged: retry via the expiry-sweep
                // continuation instead of assuming it is gone.
                error_log('LYF OTP purge after buyer confirmation not verified for order '
                    . (int) $order->get_id() . '; retry scheduled.');
                if (function_exists('wp_schedule_single_event')
                    && !wp_next_scheduled('lyf_purge_expired_customs_auth_continue')) {
                    wp_schedule_single_event(time() + 60, 'lyf_purge_expired_customs_auth_continue');
                }
            }
        }
    }
});

/* 15-minute expiry sweep (5-minute cron). */
add_filter('cron_schedules', function ($schedules) {
    $schedules['lyf_five_minutes'] = array('interval' => 300, 'display' => 'Every 5 minutes (LYF)');
    return $schedules;
});
add_action('init', function () {
    if (!wp_next_scheduled('lyf_purge_expired_customs_auth')) {
        wp_schedule_event(time() + 300, 'lyf_five_minutes', 'lyf_purge_expired_customs_auth');
    }
});
function lyf_purge_expired_customs_auth_run() {
    if (!function_exists('wc_get_orders')) {
        // P2-4: alert + log + retry, never a silent "nothing expired".
        update_option('lyf_otp_cleanup_alert', array('time' => time(), 'reason' => 'wc_get_orders_missing'), false);
        error_log('LYF OTP cleanup: wc_get_orders missing; expiry sweep NOT run, retry scheduled.');
        if (function_exists('wp_schedule_single_event')
            && !wp_next_scheduled('lyf_purge_expired_customs_auth_continue')) {
            wp_schedule_single_event(time() + 300, 'lyf_purge_expired_customs_auth_continue');
        }
        return;
    }
    // Paginated sweep: verified-purged orders drop out of the query, so
    // loop batches until none remain or the safety cap is hit. Only a
    // verified purge counts (GPT 629e78f #12); failures are logged,
    // excluded from re-querying within this run (they would otherwise
    // refill every batch), and retried via the continuation event.
    $batch_size = 200;
    $max_batches = 50; // up to 10,000 orders per run
    $purged = 0;
    $failed = 0;
    $failed_ids = array();
    $batches = 0;
    $hit_cap = false;
    $query_failed = 0;
    $queries = array(
        // Expired OTP.
        array(array(
            'key' => '_billing_customs_auth_expires',
            'value' => time(),
            'compare' => '<=',
            'type' => 'NUMERIC',
        )),
        // Buyer-confirmed orders still holding an OTP (immediate purge
        // failed/unverified earlier; do not wait for expiry). Any of
        // the three OTP rows counts: a plaintext-only or expiry-only
        // leftover must be swept too, not just the encrypted row.
        array('relation' => 'AND',
            array('key' => 'pccc_confirmed', 'value' => 'yes'),
            array('relation' => 'OR',
                array('key' => '_billing_customs_auth', 'compare' => 'EXISTS'),
                array('key' => '_billing_customs_auth_enc', 'compare' => 'EXISTS'),
                array('key' => '_billing_customs_auth_expires', 'compare' => 'EXISTS'))),
    );
    foreach ($queries as $meta_query) {
        if ($batches >= $max_batches) {
            // Cap reached on an earlier query: this query never ran,
            // so the sweep is incomplete even if the last batch was
            // short. Continuation below re-runs both queries.
            $hit_cap = true;
            break;
        }
        while ($batches < $max_batches) {
            // P2-4: an empty wc_get_orders() result is NOT proof that
            // nothing expired -- it is also what a failed query
            // returns. Clear $wpdb->last_error before the query and
            // check it (plus result type / exception) afterwards;
            // any failure alerts + schedules a retry instead of
            // silently reporting a clean sweep.
            global $wpdb;
            if (isset($wpdb) && is_object($wpdb)) $wpdb->last_error = '';
            $orders = null;
            $query_error = '';
            try {
                $orders = wc_get_orders(array(
                    'type' => 'shop_order',
                    'limit' => $batch_size,
                    'meta_query' => $meta_query,
                ));
            } catch (Throwable $e) {
                $query_error = $e->getMessage();
            }
            if ($query_error === '' && isset($wpdb) && is_object($wpdb)
                && (string) $wpdb->last_error !== '') {
                $query_error = (string) $wpdb->last_error;
            }
            if ($query_error !== '' || !is_array($orders)) {
                $query_failed++;
                error_log('LYF OTP cleanup: order query FAILED ('
                    . ($query_error !== '' ? $query_error : 'non-array result')
                    . '); expiry state unknown, alert + retry scheduled.');
                break;
            }
            if (empty($orders)) break;
            $fresh = array();
            foreach ($orders as $order) {
                if ($order instanceof WC_Order
                    && !isset($failed_ids[(int) $order->get_id()])) {
                    $fresh[] = $order;
                }
            }
            if (!$fresh) {
                // Only known failures remain this run -- unless the
                // query returned non-order rows, which is a query
                // integrity failure, not a clean sweep.
                $known = 0;
                foreach ($orders as $order) {
                    if ($order instanceof WC_Order
                        && isset($failed_ids[(int) $order->get_id()])) $known++;
                }
                if ($known < count($orders)) {
                    $query_failed++;
                    error_log('LYF OTP cleanup: order query returned non-order rows; alert + retry scheduled.');
                }
                break;
            }
            $batches++;
            foreach ($fresh as $order) {
                if (lyf_purge_customs_auth($order) === true) {
                    $purged++;
                } else {
                    $failed++;
                    $failed_ids[(int) $order->get_id()] = true;
                    error_log('LYF OTP cleanup: purge not verified for order '
                        . (int) $order->get_id() . '; not counted, retry scheduled.');
                }
            }
            if (count($orders) < $batch_size) break;
            if ($batches >= $max_batches) $hit_cap = true;
        }
    }
    update_option('lyf_otp_cleanup_last', array(
        'time' => time(),
        'purged' => $purged,
        'failed' => $failed,
        'batches' => $batches,
        'hit_cap' => $hit_cap,
        'query_failed' => $query_failed,
    ), false);
    if ($hit_cap || $failed > 0 || $query_failed > 0) {
        // Auto-reschedule immediate continuation + alert record.
        update_option('lyf_otp_cleanup_alert', array(
            'time' => time(),
            'reason' => $query_failed > 0 ? 'query_failed'
                : ($hit_cap ? 'hit_cap' : 'purge_verify_failed'),
            'purged' => $purged,
            'failed' => $failed,
            'query_failed' => $query_failed,
            'failed_ids' => array_keys($failed_ids),
        ), false);
        // Independent continuation hook: not blocked by the periodic event.
        if (!wp_next_scheduled('lyf_purge_expired_customs_auth_continue')) {
            wp_schedule_single_event(time() + 60, 'lyf_purge_expired_customs_auth_continue');
        }
    } elseif (function_exists('delete_option')) {
        // A fully clean, fully queried sweep clears any stale alert.
        delete_option('lyf_otp_cleanup_alert');
    }
}
add_action('lyf_purge_expired_customs_auth', 'lyf_purge_expired_customs_auth_run');
add_action('lyf_purge_expired_customs_auth_continue', 'lyf_purge_expired_customs_auth_run');

/* ---------- admin display: mask only, never full PCCC/OTP ---------- */
add_action('woocommerce_admin_order_data_after_billing_address', function ($order) {
    if (!($order instanceof WC_Order) || !current_user_can('manage_woocommerce')) {
        return;
    }
    $mask = (string) $order->get_meta('_billing_pccc_mask');
    if ($mask === '' && (string) $order->get_meta('_billing_pccc_enc') !== '') {
        $plain = lyf_get_pccc_decrypted($order);
        $mask = $plain !== null ? lyf_pccc_mask($plain) : '(encrypted, key unavailable)';
    }
    if ($mask !== '') {
        echo '<p><strong>PCCC:</strong> ' . esc_html($mask) . '</p>';
    }
    if ((string) $order->get_meta('_billing_customs_auth_enc') !== '') {
        $expires = (int) $order->get_meta('_billing_customs_auth_expires');
        echo '<p><strong>Customs OTP:</strong> stored (encrypted), expires '
            . esc_html($expires ? gmdate('Y-m-d H:i:s', $expires) . ' UTC' : 'unknown') . '</p>';
    }
}, 20);

/* ---------- historical plaintext migration ----------
   Encrypt -> decrypt-verify round-trip -> only then delete plaintext.
   On any failure the original plaintext is left untouched and reported. */
/**
 * P1-1: customer-meta keys the residual scan ALWAYS covers. Even
 * when LYF_ALLOW_SAVE_PCCC_TO_USERMETA=true deliberately keeps
 * _billing_pccc / billing_pccc in usermeta, the scan must not
 * exclude them and report clean: plaintext that is allowed to stay
 * is still residual plaintext, migration stays not-done, and the
 * alert stays up until the constant is turned off and the rows are
 * purged. (Purge paths may respect the constant; the scan may not.)
 */
function lyf_pccc_residual_usermeta_keys() {
    return lyf_pccc_plaintext_customer_meta_keys();
}
/**
 * P1-1 tri-state residual scan, unified with the per-order
 * lyf_pccc_plaintext_remaining() semantics (empty = clean,
 * non-empty = residual, null = unknown):
 *   'clean'    -- every check ran successfully and found nothing;
 *   'residual' -- positive evidence of a plaintext row;
 *   'unknown'  -- a check could not be confirmed successful
 *                 (wc_get_orders missing / throwing / non-array /
 *                 empty-with-$wpdb->last_error, $wpdb missing,
 *                 prepare() failure, get_var() failure). Unknown is
 *                 NEVER clean and must never mark migration done.
 * Positive evidence wins over a failed sibling check: a found row
 * is residual even if the other query errored.
 */
function lyf_pccc_plaintext_remaining_state() {
    global $wpdb;
    $unknown = false;
    // Order-meta check (bounded: existence only, never all IDs).
    if (!function_exists('wc_get_orders')) {
        $unknown = true;
    } else {
        $meta_query = array('relation' => 'OR');
        foreach (array_merge(lyf_pccc_plaintext_order_meta_keys(),
                             array('_billing_customs_auth')) as $k) {
            $meta_query[] = array('key' => $k, 'compare' => 'EXISTS');
        }
        if (isset($wpdb) && is_object($wpdb)) $wpdb->last_error = '';
        $ids = null;
        try {
            $ids = wc_get_orders(array(
                'type' => 'shop_order', 'limit' => 1, 'return' => 'ids',
                'orderby' => 'ID', 'order' => 'ASC',
                'meta_query' => $meta_query,
            ));
        } catch (Throwable $e) {
            $unknown = true;
            error_log('LYF PCCC residual scan: wc_get_orders threw: ' . $e->getMessage());
        }
        if (is_array($ids) && !empty($ids)) {
            return 'residual';
        }
        if (!is_array($ids)) {
            $unknown = true;
        } elseif (isset($wpdb) && is_object($wpdb)
            && (string) $wpdb->last_error !== '') {
            // Empty result + DB error: the query failed, it did not
            // prove zero plaintext orders.
            $unknown = true;
            error_log('LYF PCCC residual scan: wc_get_orders DB error: '
                . (string) $wpdb->last_error);
        }
    }
    // Customer-meta check: ALL plaintext keys, unconditionally
    // (see lyf_pccc_residual_usermeta_keys).
    if (!isset($wpdb) || !is_object($wpdb)
        || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) {
        return 'unknown';
    }
    $keys = lyf_pccc_residual_usermeta_keys();
    $placeholders = implode(',', array_fill(0, count($keys), '%s'));
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only, values prepared.
    $prepared = $wpdb->prepare(
        "SELECT umeta_id FROM {$wpdb->usermeta} WHERE meta_key IN ($placeholders) LIMIT 1",
        $keys);
    if (!is_string($prepared) || $prepared === '') {
        return 'unknown';
    }
    $wpdb->last_error = '';
    $found = $wpdb->get_var($prepared);
    if ($found !== null && $found !== '' && $found !== false) {
        return 'residual';
    }
    if ($found === false || (string) $wpdb->last_error !== '') {
        // get_var() returns null for both "no row" and a failed
        // query; last_error (cleared above) tells them apart.
        error_log('LYF PCCC residual scan: usermeta query failed: '
            . (string) $wpdb->last_error);
        return 'unknown';
    }
    return $unknown ? 'unknown' : 'clean';
}
/**
 * Back-compat wrapper, now tri-state: true = residual, false =
 * proven clean, null = unknown (a check failed). Callers must treat
 * null exactly like residual for done/alert purposes -- only an
 * explicit false may mark migration done.
 */
function lyf_plaintext_residual_exists() {
    $state = lyf_pccc_plaintext_remaining_state();
    if ($state === 'residual') return true;
    if ($state === 'clean') return false;
    return null;
}
/** All distinct non-empty plaintext PCCC values on an order (any key). */
function lyf_order_plaintext_pccc_values($order) {
    $values = array();
    foreach (lyf_pccc_plaintext_order_meta_keys() as $k) {
        $v = trim((string) $order->get_meta($k));
        if ($v !== '') {
            $values[$v] = true;
        }
    }
    return array_keys($values);
}
/** Cache-cleared fresh order reread (HPOS + CPT groups), or null. */
function lyf_pccc_fresh_order($oid) {
    foreach (array('post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order') as $g) {
        if (function_exists('wp_cache_delete')) wp_cache_delete((int)$oid, $g);
    }
    if (function_exists('wc_delete_shop_order_transients')) {
        wc_delete_shop_order_transients((int)$oid);
    }
    $order = function_exists('wc_get_order') ? wc_get_order((int)$oid) : null;
    return ($order instanceof WC_Order) ? $order : null;
}
/** All stored values for a meta key (duplicate rows included). */
function lyf_order_meta_all_values($order, $key) {
    $rows = $order->get_meta($key, false);
    $values = array();
    foreach ((array) $rows as $row) {
        $values[] = is_object($row) && isset($row->value) ? (string) $row->value : (string) $row;
    }
    return $values;
}
/**
 * Verify, from a fresh DB reread, that ciphertext is actually persisted:
 * every _billing_pccc_enc row decrypts to $plain and every mask row
 * matches. In-memory encrypt/decrypt round-trip alone is NOT proof of
 * persistence (2027-01-01: save_meta_data() result was ignored and
 * plaintext was deleted in the same save, so a failed enc insert could
 * still count as migrated / lose the only copy).
 */
function lyf_verify_pccc_ciphertext_persisted($oid, $plain) {
    $fresh = lyf_pccc_fresh_order($oid);
    if (!$fresh) return false;
    $encs = lyf_order_meta_all_values($fresh, '_billing_pccc_enc');
    if (!$encs) return false;
    foreach ($encs as $enc) {
        if ($enc === '' || lyf_pccc_decrypt($enc) !== $plain) return false;
    }
    foreach (lyf_order_meta_all_values($fresh, '_billing_pccc_mask') as $mask) {
        if ($mask !== lyf_pccc_mask($plain)) return false;
    }
    return true;
}
/** Verify from a fresh reread that no plaintext PCCC/OTP row remains. */
function lyf_verify_no_plaintext_persisted($oid) {
    $fresh = lyf_pccc_fresh_order($oid);
    if (!$fresh) return false;
    foreach (array_merge(lyf_pccc_plaintext_order_meta_keys(),
                         array('_billing_customs_auth')) as $k) {
        foreach (lyf_order_meta_all_values($fresh, $k) as $v) {
            if (trim($v) !== '') return false;
        }
        // Even an empty-string row counts as residual for EXISTS scans;
        // require the row itself to be gone.
        if (lyf_order_meta_all_values($fresh, $k)) return false;
    }
    return true;
}
/**
 * Migrate one order, two-phase:
 *  1) write enc+mask, save, fresh-reread verify ciphertext persisted.
 *     Plaintext is untouched until this passes.
 *  2) purge plaintext PCCC + plaintext OTP, save, fresh-reread verify
 *     plaintext rows are gone AND ciphertext still decrypts.
 * Returns array(ok, pccc_migrated, otp_purged). On any failure ok=false
 * and nothing is counted; a phase-2 failure leaves enc + plaintext both
 * present, which a retry safely re-verifies and finishes.
 * Conflicting plaintext copies, or an existing ciphertext decrypting to
 * a different value, fail without overwriting anything.
 */
function lyf_migrate_one_order($oid) {
    $out = array('ok' => false, 'pccc_migrated' => 0, 'otp_purged' => 0);
    $order = lyf_pccc_fresh_order($oid);
    if (!$order) return $out;
    $plain_values = lyf_order_plaintext_pccc_values($order);
    if (count($plain_values) > 1) return $out;
    $plain = $plain_values ? $plain_values[0] : '';
    $had_otp = false;
    foreach (lyf_order_meta_all_values($order, '_billing_customs_auth') as $v) {
        if (trim($v) !== '') $had_otp = true;
    }
    if ($plain !== '') {
        foreach (lyf_order_meta_all_values($order, '_billing_pccc_enc') as $enc) {
            if ($enc !== '' && lyf_pccc_decrypt($enc) !== $plain) return $out;
        }
        $enc = lyf_pccc_encrypt($plain);
        if ($enc === null || lyf_pccc_decrypt($enc) !== $plain) return $out;
        $order->update_meta_data('_billing_pccc_enc', $enc);
        $order->update_meta_data('_billing_pccc_mask', lyf_pccc_mask($plain));
        $order->save_meta_data();
        if (!lyf_verify_pccc_ciphertext_persisted($oid, $plain)) {
            error_log('LYF PCCC migration: ciphertext persistence verification failed for order '
                . (int)$oid . '; plaintext left untouched.');
            return $out;
        }
    }
    $order = lyf_pccc_fresh_order($oid);
    if (!$order) return $out;
    lyf_purge_plaintext_pccc_meta($order);
    $order->delete_meta_data('_billing_customs_auth');
    $order->save_meta_data();
    if (!lyf_verify_no_plaintext_persisted($oid)) {
        error_log('LYF PCCC migration: plaintext purge verification failed for order '
            . (int)$oid . '; ciphertext is persisted, retry will finish the purge.');
        return $out;
    }
    if ($plain !== '' && !lyf_verify_pccc_ciphertext_persisted($oid, $plain)) {
        error_log('LYF PCCC migration: ciphertext missing after purge for order ' . (int)$oid);
        return $out;
    }
    $out['ok'] = true;
    $out['pccc_migrated'] = $plain !== '' ? 1 : 0;
    $out['otp_purged'] = $had_otp ? 1 : 0;
    return $out;
}
function lyf_migrate_plaintext_customs_meta($limit = 100, $after_id = 0) {
    // Bounded stable scan: processed orders lose plaintext meta and leave
    // the result set, so always take the first $limit ascending IDs.
    // On ANY failure stop immediately WITHOUT advancing next_cursor past
    // the failed order: it stays at the head of the next scan / retry list
    // and can never be skipped by the cursor.
    $result = array('scanned' => 0, 'migrated' => 0, 'migrated_total' => 0,
                    'failed' => 0, 'otp_purged' => 0, 'otp_purged_total' => 0, 'recovered_total' => 0,
                    'failed_ids' => array(), 'next_cursor' => (int) $after_id,
                    'done' => false, 'residual_plaintext' => null,
                    'residual_state' => 'unknown', 'query_failed' => false);
    if (!function_exists('wc_get_orders') || lyf_pccc_key() === null) {
        $result['failed'] = -1; // no key: refuse to migrate
        $prev0 = get_option('lyf_pccc_migration_progress', array());
        $result['migrated_total'] = isset($prev0['migrated']) ? (int) $prev0['migrated'] : 0;
        $result['otp_purged_total'] = isset($prev0['otp_purged']) ? (int) $prev0['otp_purged'] : 0;
        $result['recovered_total'] = isset($prev0['recovered']) ? (int) $prev0['recovered'] : 0;
        return $result;
    }
    lyf_purge_all_customer_plaintext_pccc_meta();
    $limit = max(1, min(500, (int) $limit));
    $batch_meta_query = array('relation' => 'OR');
    foreach (array_merge(lyf_pccc_plaintext_order_meta_keys(),
                         array('_billing_customs_auth')) as $k) {
        $batch_meta_query[] = array('key' => $k, 'compare' => 'EXISTS');
    }
    // P1-1: a failed batch query returns empty/false exactly like
    // "nothing left to migrate". Clear last_error first, then check
    // result type + last_error + exception; on failure migrate
    // nothing, mark query_failed (failed=-2), and let the residual
    // tri-state + cron alert/retry govern -- never done.
    global $wpdb;
    if (isset($wpdb) && is_object($wpdb)) $wpdb->last_error = '';
    $batch = null;
    try {
        $batch = wc_get_orders(array(
            'type' => 'shop_order', 'limit' => $limit, 'return' => 'ids',
            'orderby' => 'ID', 'order' => 'ASC',
            'meta_query' => $batch_meta_query,
        ));
    } catch (Throwable $e) {
        error_log('LYF PCCC migration: batch wc_get_orders threw: ' . $e->getMessage());
        $batch = null;
    }
    if (!is_array($batch)
        || (isset($wpdb) && is_object($wpdb) && (string) $wpdb->last_error !== '')) {
        if (is_array($batch) && !empty($batch)
            && isset($wpdb) && is_object($wpdb) && (string) $wpdb->last_error !== '') {
            // IDs came back but the query errored: the batch may be
            // partial. Do not migrate from a partial batch.
            error_log('LYF PCCC migration: batch query DB error with partial results: '
                . (string) $wpdb->last_error);
        }
        $result['query_failed'] = true;
        $result['failed'] = -2;
        $batch = array();
    }
    $batch = array_map('intval', (array) $batch);
    sort($batch, SORT_NUMERIC);
    foreach ($batch as $oid) {
        if ($oid <= (int) $after_id && (int) $after_id > 0) {
            // Caller cursor already past a still-plaintext order: it was
            // failed before. Do not skip it; report blocked, cursor frozen.
            $result['failed']++; $result['failed_ids'][] = $oid;
            break;
        }
        $result['scanned']++;
        $one = lyf_migrate_one_order($oid);
        if (!$one['ok']) {
            $result['failed']++; $result['failed_ids'][] = $oid;
            break;
        }
        $result['migrated'] += $one['pccc_migrated'];
        $result['otp_purged'] += $one['otp_purged'];
        $result['next_cursor'] = $oid; // advance only after verified success
    }
    $result['residual_state'] = lyf_pccc_plaintext_remaining_state();
    $result['residual_plaintext'] = $result['residual_state'] === 'residual' ? true
        : ($result['residual_state'] === 'clean' ? false : null);
    // done ONLY when: no failure this run, no recorded failures, and the
    // tri-state residual scan proves clean. 'unknown' (a scan query
    // failed) and 'residual' both keep done=false (P1-1).
    $prev = get_option('lyf_pccc_migration_progress', array());
    $failed_all = array_values(array_unique(array_merge(
        isset($prev['failed_ids']) ? (array) $prev['failed_ids'] : array(), $result['failed_ids'])));
    $result['done'] = ($result['failed'] === 0 && empty($failed_all)
        && $result['residual_plaintext'] === false);
    // migrated/otp_purged in progress are CUMULATIVE totals across runs;
    // per-run counts stay in the returned $result.
    $result['migrated_total'] = (isset($prev['migrated']) ? (int) $prev['migrated'] : 0)
        + $result['migrated'];
    $result['otp_purged_total'] = (isset($prev['otp_purged']) ? (int) $prev['otp_purged'] : 0)
        + $result['otp_purged'];
    // Preserve recovered cumulative written by lyf_migrate_retry_failed();
    // a normal migration run must never drop it from progress.
    $result['recovered_total'] = isset($prev['recovered']) ? (int) $prev['recovered'] : 0;
    update_option('lyf_pccc_migration_progress', array(
        'time' => time(), 'next_cursor' => $result['next_cursor'],
        'migrated' => $result['migrated_total'],
        'otp_purged' => $result['otp_purged_total'],
        'recovered' => $result['recovered_total'],
        'failed_ids' => $failed_all,
        'residual_plaintext' => $result['residual_plaintext'],
        'residual_state' => $result['residual_state'],
        'done' => $result['done']), false);
    return $result;
}
/* Retry only previously failed orders by ID (after fixing key/cause).
   An ID is cleared only after the same two-phase verified migration:
   ciphertext persisted+decryptable (when plaintext existed) and no
   plaintext rows remain on a fresh reread. */
function lyf_migrate_retry_failed() {
    $prev = get_option('lyf_pccc_migration_progress', array());
    $failed = isset($prev['failed_ids']) ? array_map('intval', (array) $prev['failed_ids']) : array();
    $out = array('retried' => 0, 'recovered' => 0, 'pccc_migrated' => 0, 'otp_purged' => 0, 'still_failed' => array(),
                 'migrated_total' => isset($prev['migrated']) ? (int) $prev['migrated'] : 0,
                 'residual_plaintext' => null, 'residual_state' => 'unknown', 'done' => false);
    if (!$failed) {
        lyf_purge_all_customer_plaintext_pccc_meta();
        $out['residual_state'] = lyf_pccc_plaintext_remaining_state();
        $out['residual_plaintext'] = $out['residual_state'] === 'residual' ? true
            : ($out['residual_state'] === 'clean' ? false : null);
        // Unknown is not done (P1-1): only proven clean completes.
        $out['done'] = ($out['residual_state'] === 'clean');
        if (!$out['done']) {
            $prev['done'] = false;
            $prev['residual_plaintext'] = $out['residual_plaintext'];
            $prev['residual_state'] = $out['residual_state'];
            $prev['time'] = time();
            update_option('lyf_pccc_migration_progress', $prev, false);
        }
        return $out;
    }
    if (lyf_pccc_key() === null) { $out['still_failed'] = $failed; return $out; }
    lyf_purge_all_customer_plaintext_pccc_meta();
    foreach ($failed as $oid) {
        $out['retried']++;
        $one = lyf_migrate_one_order($oid);
        if ($one['ok']) {
            $out['recovered']++;
            $out['pccc_migrated'] += $one['pccc_migrated'];
            $out['otp_purged'] += $one['otp_purged'];
        } else {
            $out['still_failed'][] = $oid;
        }
    }
    $out['residual_state'] = lyf_pccc_plaintext_remaining_state();
    $out['residual_plaintext'] = $out['residual_state'] === 'residual' ? true
        : ($out['residual_state'] === 'clean' ? false : null);
    $out['done'] = (empty($out['still_failed']) && $out['residual_state'] === 'clean');
    $prev['failed_ids'] = $out['still_failed']; $prev['time'] = time();
    // Separate cumulative stats: PCCC migrated / OTP purged / recovered.
    $prev['migrated'] = (isset($prev['migrated']) ? (int) $prev['migrated'] : 0)
        + $out['pccc_migrated'];
    $prev['otp_purged'] = (isset($prev['otp_purged']) ? (int) $prev['otp_purged'] : 0)
        + $out['otp_purged'];
    $prev['recovered'] = (isset($prev['recovered']) ? (int) $prev['recovered'] : 0)
        + $out['recovered'];
    $out['migrated_total'] = $prev['migrated'];
    $out['otp_purged_total'] = $prev['otp_purged'];
    $out['recovered_total'] = $prev['recovered'];
    $prev['residual_plaintext'] = $out['residual_plaintext'];
    $prev['residual_state'] = $out['residual_state'];
    $prev['done'] = $out['done'];
    update_option('lyf_pccc_migration_progress', $prev, false);
    return $out;
}

/* ---------- P0-2 (2026-12-31 v2): migration auto-mount ----------
   Previously lyf_migrate_plaintext_customs_meta() had no caller, so
   deploying never cleared historical plaintext. Now:
   - init/admin_init schedule a one-off cron run whenever progress is
     not done (covers deploy day without anyone opening wp-admin);
   - the cron runner migrates in batches of 100, continues itself
     every 5 minutes while progress is made, retries failed IDs, and
     on failure / missing key records an alert option + error_log and
     retries hourly instead of silently stopping;
   - a daily residual scan re-arms migration if plaintext reappears
     after done (e.g. a Store API order from an old cached checkout);
   - wp-admin shows a persistent error notice while residual
     plaintext or failed IDs exist (manage_woocommerce only);
   - WP-CLI: wp lyf-pccc migrate|status for manual VM verification. */
function lyf_pccc_migration_is_done() {
    $progress = get_option('lyf_pccc_migration_progress', array());
    return !empty($progress['done'])
        && empty($progress['failed_ids'])
        && isset($progress['residual_plaintext'])
        && $progress['residual_plaintext'] === false
        && (!isset($progress['residual_state'])
            || $progress['residual_state'] === 'clean');
}
function lyf_pccc_schedule_migration($delay = 60) {
    if (!wp_next_scheduled('lyf_pccc_migration_cron')) {
        wp_schedule_single_event(time() + max(0, (int) $delay), 'lyf_pccc_migration_cron');
    }
}
function lyf_pccc_migration_cron_run() {
    $progress = get_option('lyf_pccc_migration_progress', array());
    $failed_ids = isset($progress['failed_ids']) ? (array) $progress['failed_ids'] : array();
    if (!empty($failed_ids)) {
        $out = lyf_migrate_retry_failed();
        $done = !empty($out['done']);
        $still_failed = isset($out['still_failed']) ? (array) $out['still_failed'] : array();
        if ($done) {
            delete_option('lyf_pccc_migration_alert');
            return;
        }
        $retry_state = isset($out['residual_state']) ? (string) $out['residual_state'] : 'unknown';
        update_option('lyf_pccc_migration_alert', array(
            'time' => time(),
            'reason' => !empty($still_failed) ? 'retry_failed'
                : ($retry_state === 'unknown' ? 'residual_scan_unknown' : 'residual_plaintext'),
            'failed_ids' => $still_failed,
            'residual_plaintext' => isset($out['residual_plaintext']) ? $out['residual_plaintext'] : null,
            'residual_state' => $retry_state), false);
        error_log('LYF PCCC migration: retry not done (residual_state=' . $retry_state
            . '), failed order IDs '
            . implode(',', array_map('intval', $still_failed)));
        lyf_pccc_schedule_migration(HOUR_IN_SECONDS);
        return;
    }
    $result = lyf_migrate_plaintext_customs_meta(100);
    if (!empty($result['done'])) {
        delete_option('lyf_pccc_migration_alert');
        return;
    }
    if ((int) $result['failed'] < 0) {
        $query_failed = !empty($result['query_failed']);
        update_option('lyf_pccc_migration_alert', array(
            'time' => time(),
            'reason' => $query_failed ? 'migration_query_failed'
                : 'key_missing_or_woocommerce_unavailable',
            'failed_ids' => array(),
            'residual_plaintext' => isset($result['residual_plaintext']) ? $result['residual_plaintext'] : null,
            'residual_state' => isset($result['residual_state']) ? $result['residual_state'] : 'unknown'), false);
        error_log($query_failed
            ? 'LYF PCCC migration: batch query failed; migration state unknown, NOT done, hourly retry scheduled.'
            : 'LYF PCCC migration: refused to run (LYF_PCCC_KEY missing/invalid or WooCommerce unavailable); plaintext left untouched.');
        lyf_pccc_schedule_migration(HOUR_IN_SECONDS);
        return;
    }
    if ((int) $result['failed'] > 0) {
        update_option('lyf_pccc_migration_alert', array(
            'time' => time(), 'reason' => 'migration_failed',
            'failed_ids' => isset($result['failed_ids']) ? (array) $result['failed_ids'] : array(),
            'residual_plaintext' => isset($result['residual_plaintext']) ? $result['residual_plaintext'] : null), false);
        error_log('LYF PCCC migration: failed order IDs '
            . implode(',', array_map('intval', (array) $result['failed_ids'])));
        lyf_pccc_schedule_migration(HOUR_IN_SECONDS);
        return;
    }
    // Clean batch but not done: residual remains (more than one
    // batch, customer meta only, or LYF_ALLOW_SAVE_PCCC_TO_USERMETA
    // keeping usermeta plaintext the scan still counts), or the
    // residual scan was 'unknown'. Either way: alert + keep going,
    // never done. Customer-only residual is purged by the daily
    // cleanup in lyf-store-custom (unless the allow-constant keeps
    // it, in which case this alert correctly stays up).
    $cron_state = isset($result['residual_state']) ? (string) $result['residual_state'] : 'unknown';
    if ((int) $result['scanned'] > 0 && $cron_state === 'residual') {
        lyf_pccc_schedule_migration(300);
    } else {
        update_option('lyf_pccc_migration_alert', array(
            'time' => time(),
            'reason' => $cron_state === 'unknown' ? 'residual_scan_unknown'
                : 'residual_without_order_batch',
            'failed_ids' => array(),
            'residual_plaintext' => isset($result['residual_plaintext']) ? $result['residual_plaintext'] : null,
            'residual_state' => $cron_state), false);
        error_log('LYF PCCC migration: not done (residual_state=' . $cron_state
            . ', scanned=' . (int) $result['scanned'] . '); will re-check hourly.');
        lyf_pccc_schedule_migration(HOUR_IN_SECONDS);
    }
}
add_action('lyf_pccc_migration_cron', 'lyf_pccc_migration_cron_run');
add_action('init', function () {
    if (!lyf_pccc_migration_is_done()) {
        lyf_pccc_schedule_migration(60);
    }
    if (!wp_next_scheduled('lyf_pccc_residual_scan')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'lyf_pccc_residual_scan');
    }
});
add_action('admin_init', function () {
    if (!lyf_pccc_migration_is_done()) {
        lyf_pccc_schedule_migration(0);
    }
});
add_action('lyf_pccc_residual_scan', function () {
    // Tri-state (P1-1): 'unknown' re-arms exactly like 'residual' --
    // a failed scan must never leave a stale done=true standing.
    $scan_state = lyf_pccc_plaintext_remaining_state();
    if ($scan_state !== 'clean') {
        $progress = get_option('lyf_pccc_migration_progress', array());
        $progress['done'] = false;
        $progress['residual_plaintext'] = $scan_state === 'residual' ? true : null;
        $progress['residual_state'] = $scan_state;
        update_option('lyf_pccc_migration_progress', $progress, false);
        update_option('lyf_pccc_migration_alert', array(
            'time' => time(),
            'reason' => $scan_state === 'residual'
                ? 'residual_scan_found_plaintext' : 'residual_scan_unknown',
            'failed_ids' => isset($progress['failed_ids']) ? (array) $progress['failed_ids'] : array(),
            'residual_plaintext' => $progress['residual_plaintext'],
            'residual_state' => $scan_state), false);
        error_log('LYF PCCC residual scan: state=' . $scan_state . '; migration re-armed, not done.');
        lyf_pccc_schedule_migration(60);
    } elseif (lyf_pccc_migration_is_done()) {
        delete_option('lyf_pccc_migration_alert');
    }
});
add_action('admin_notices', function () {
    if (!current_user_can('manage_woocommerce')) {
        return;
    }
    $alert = get_option('lyf_pccc_migration_alert', array());
    if (empty($alert) && lyf_pccc_migration_is_done()) {
        return;
    }
    if (empty($alert)) {
        return; // first run still pending; cron will report if it fails
    }
    $failed = isset($alert['failed_ids']) ? array_map('intval', (array) $alert['failed_ids']) : array();
    echo '<div class="notice notice-error"><p><strong>LYF PCCC:</strong> '
        . esc_html('Plaintext PCCC migration is not complete (reason: '
            . (isset($alert['reason']) ? (string) $alert['reason'] : 'unknown')
            . ($failed ? '; failed order IDs: ' . implode(',', $failed) : '')
            . '). Historical plaintext may still exist. Check LYF_PCCC_KEY, then run: wp lyf-pccc migrate')
        . '</p></div>';
});
if (defined('WP_CLI') && WP_CLI) {
    WP_CLI::add_command('lyf-pccc', function ($args) {
        $sub = isset($args[0]) ? $args[0] : 'status';
        if ($sub === 'migrate') {
            lyf_pccc_migration_cron_run();
            WP_CLI::log(wp_json_encode(get_option('lyf_pccc_migration_progress', array())));
            WP_CLI::log('residual_state=' . lyf_pccc_plaintext_remaining_state());
            return;
        }
        WP_CLI::log(wp_json_encode(get_option('lyf_pccc_migration_progress', array())));
        WP_CLI::log(wp_json_encode(get_option('lyf_pccc_migration_alert', array())));
        WP_CLI::log('residual_state=' . lyf_pccc_plaintext_remaining_state());
    });
}
