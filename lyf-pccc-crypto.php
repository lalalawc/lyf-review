<?php
/**
 * Plugin Name: LYF PCCC Crypto (P0 fix, GPT round 5)
 * Description: PCCC AES-256-GCM encrypted storage, masked admin display,
 *              customs OTP immediate purge + 15-minute expiry,
 *              plaintext migration with decrypt verification.
 * Version: 0.1.0-20261231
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
 * Store PCCC encrypted in _billing_pccc_enc; always delete plaintext meta.
 * Returns true when encrypted value was stored.
 */
function lyf_store_pccc_encrypted($order, $pccc) {
    $order->delete_meta_data('_billing_pccc');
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
   is written before that check). */
function lyf_purge_customs_auth($order, $save = true) {
    $order->delete_meta_data('_billing_customs_auth');
    $order->delete_meta_data('_billing_customs_auth_enc');
    $order->delete_meta_data('_billing_customs_auth_expires');
    if ($save) $order->save_meta_data();
}

/* Purge OTP the moment PCCC confirmation succeeds (existing confirm flow
   sets pccc_confirmed=yes; hook both meta update and order status change). */
add_action('woocommerce_order_object_updated_props', function ($order) {
    if ($order instanceof WC_Order && $order->get_meta('pccc_confirmed') === 'yes') {
        if ((string) $order->get_meta('_billing_customs_auth_enc') !== ''
            || (string) $order->get_meta('_billing_customs_auth') !== '') {
            lyf_purge_customs_auth($order);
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
        update_option('lyf_otp_cleanup_alert', array('time' => time(), 'reason' => 'wc_get_orders_missing'), false);
        return;
    }
    // Paginated sweep: purged orders drop out of the query, so loop batches
    // until none remain or the safety cap is hit; record the run.
    $batch_size = 200;
    $max_batches = 50; // up to 10,000 orders per run
    $purged = 0;
    $batches = 0;
    $hit_cap = false;
    while ($batches < $max_batches) {
        $orders = wc_get_orders(array(
            'type' => 'shop_order',
            'limit' => $batch_size,
            'meta_query' => array(array(
                'key' => '_billing_customs_auth_expires',
                'value' => time(),
                'compare' => '<=',
                'type' => 'NUMERIC',
            )),
        ));
        if (empty($orders)) {
            break;
        }
        $batches++;
        foreach ($orders as $order) {
            if ($order instanceof WC_Order) {
                lyf_purge_customs_auth($order);
                $purged++;
            }
        }
        if (count($orders) < $batch_size) {
            break;
        }
        if ($batches >= $max_batches) {
            $hit_cap = true;
        }
    }
    update_option('lyf_otp_cleanup_last', array(
        'time' => time(),
        'purged' => $purged,
        'batches' => $batches,
        'hit_cap' => $hit_cap,
    ), false);
    if ($hit_cap) {
        // Auto-reschedule immediate continuation + alert record.
        update_option('lyf_otp_cleanup_alert', array(
            'time' => time(), 'reason' => 'hit_cap', 'purged' => $purged,
        ), false);
        // Independent continuation hook: not blocked by the periodic event.
        if (!wp_next_scheduled('lyf_purge_expired_customs_auth_continue')) {
            wp_schedule_single_event(time() + 60, 'lyf_purge_expired_customs_auth_continue');
        }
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
function lyf_plaintext_residual_exists() {
    // Bounded residual scan: existence only, never load all IDs.
    $ids = wc_get_orders(array(
        'type' => 'shop_order', 'limit' => 1, 'return' => 'ids',
        'orderby' => 'ID', 'order' => 'ASC',
        'meta_query' => array('relation' => 'OR',
            array('key' => '_billing_pccc', 'compare' => 'EXISTS'),
            array('key' => '_billing_customs_auth', 'compare' => 'EXISTS')),
    ));
    return !empty($ids);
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
                    'done' => false, 'residual_plaintext' => null);
    if (!function_exists('wc_get_orders') || lyf_pccc_key() === null) {
        $result['failed'] = -1; // no key: refuse to migrate
        $prev0 = get_option('lyf_pccc_migration_progress', array());
        $result['migrated_total'] = isset($prev0['migrated']) ? (int) $prev0['migrated'] : 0;
        $result['otp_purged_total'] = isset($prev0['otp_purged']) ? (int) $prev0['otp_purged'] : 0;
        $result['recovered_total'] = isset($prev0['recovered']) ? (int) $prev0['recovered'] : 0;
        return $result;
    }
    $limit = max(1, min(500, (int) $limit));
    $batch = wc_get_orders(array(
        'type' => 'shop_order', 'limit' => $limit, 'return' => 'ids',
        'orderby' => 'ID', 'order' => 'ASC',
        'meta_query' => array('relation' => 'OR',
            array('key' => '_billing_pccc', 'compare' => 'EXISTS'),
            array('key' => '_billing_customs_auth', 'compare' => 'EXISTS')),
    ));
    $batch = array_map('intval', (array) $batch);
    sort($batch, SORT_NUMERIC);
    foreach ($batch as $oid) {
        if ($oid <= (int) $after_id && (int) $after_id > 0) {
            // Caller cursor already past a still-plaintext order: it was
            // failed before. Do not skip it; report blocked, cursor frozen.
            $result['failed']++; $result['failed_ids'][] = $oid;
            break;
        }
        $order = wc_get_order($oid);
        if (!($order instanceof WC_Order)) {
            $result['failed']++; $result['failed_ids'][] = $oid; break;
        }
        $result['scanned']++;
        $plain_pccc = (string) $order->get_meta('_billing_pccc');
        if ($plain_pccc !== '') {
            $enc = lyf_pccc_encrypt($plain_pccc);
            if ($enc !== null && lyf_pccc_decrypt($enc) === $plain_pccc) {
                $order->update_meta_data('_billing_pccc_enc', $enc);
                $order->update_meta_data('_billing_pccc_mask', lyf_pccc_mask($plain_pccc));
                $order->delete_meta_data('_billing_pccc');
                $result['migrated']++;
            } else {
                $result['failed']++; $result['failed_ids'][] = $oid;
                $order->save_meta_data(); break;
            }
        }
        if ((string) $order->get_meta('_billing_customs_auth') !== '') {
            $order->delete_meta_data('_billing_customs_auth');
            $result['otp_purged']++;
        }
        $order->save_meta_data();
        $result['next_cursor'] = $oid; // advance only after full success
    }
    $result['residual_plaintext'] = lyf_plaintext_residual_exists();
    // done ONLY when: no failure this run, no recorded failures, and the
    // bounded residual scan finds no plaintext meta anywhere.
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
        'done' => $result['done']), false);
    return $result;
}
/* Retry only previously failed orders by ID (after fixing key/cause).
   Unreadable orders stay in still_failed and are NEVER cleared; an ID is
   cleared only after verifying no plaintext PCCC/OTP remains on it. */
function lyf_migrate_retry_failed() {
    $prev = get_option('lyf_pccc_migration_progress', array());
    $failed = isset($prev['failed_ids']) ? array_map('intval', (array) $prev['failed_ids']) : array();
    $out = array('retried' => 0, 'recovered' => 0, 'pccc_migrated' => 0, 'otp_purged' => 0, 'still_failed' => array(),
                 'migrated_total' => isset($prev['migrated']) ? (int) $prev['migrated'] : 0,
                 'residual_plaintext' => null, 'done' => false);
    if (!$failed) {
        $out['residual_plaintext'] = function_exists('wc_get_orders')
            ? lyf_plaintext_residual_exists() : null;
        $out['done'] = ($out['residual_plaintext'] === false);
        return $out;
    }
    if (lyf_pccc_key() === null) { $out['still_failed'] = $failed; return $out; }
    foreach ($failed as $oid) {
        $order = wc_get_order($oid);
        if (!($order instanceof WC_Order)) { $out['still_failed'][] = $oid; continue; }
        $out['retried']++;
        $plain = (string) $order->get_meta('_billing_pccc');
        $ok = true;
        if ($plain !== '') {
            $enc = lyf_pccc_encrypt($plain);
            if ($enc !== null && lyf_pccc_decrypt($enc) === $plain) {
                $order->update_meta_data('_billing_pccc_enc', $enc);
                $order->update_meta_data('_billing_pccc_mask', lyf_pccc_mask($plain));
                $order->delete_meta_data('_billing_pccc');
                $out['pccc_migrated']++;
            } else { $ok = false; }
        }
        if ($ok && (string) $order->get_meta('_billing_customs_auth') !== '') {
            $order->delete_meta_data('_billing_customs_auth');
            $out['otp_purged']++;
        }
        $order->save_meta_data();
        // Clear only after re-reading: no plaintext of either kind remains.
        $check = wc_get_order($oid);
        if ($ok && $check instanceof WC_Order
            && (string) $check->get_meta('_billing_pccc') === ''
            && (string) $check->get_meta('_billing_customs_auth') === '') {
            $out['recovered']++;
        } else { $out['still_failed'][] = $oid; }
    }
    $out['residual_plaintext'] = lyf_plaintext_residual_exists();
    $out['done'] = (empty($out['still_failed']) && $out['residual_plaintext'] === false);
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
    $prev['done'] = $out['done'];
    update_option('lyf_pccc_migration_progress', $prev, false);
    return $out;
}
