<?php
/**
 * Plugin Name: LYF Trilingual Stock Sync
 * Description: Keeps KO/EN/JA versions of each product on one shared stock
 *              level to prevent overselling, including under concurrency.
 *
 * Concurrency model (2027-01-01):
 *  - WooCommerce applies atomic +/- deltas to the one product an order
 *    touched, then fires woocommerce_product_set_stock. Propagating that
 *    product's absolute quantity with 'set' loses concurrent orders
 *    (stale absolute writes resurrect sold stock).
 *  - Instead, a per-group DB lock (add_option claim, stale takeover with
 *    conditional delete) serialises propagation. Inside the lock we
 *    reread every sibling (cache-cleared) and apply DELTAS against the
 *    last synced shared level: new = last + sum(value_i - last) over
 *    siblings that changed since the last sync. Two concurrent sales of
 *    different language versions therefore subtract twice; a restore
 *    adds back once; a manual restock propagates as its delta.
 *  - last_synced is written only AFTER sibling writes, so a crash
 *    mid-sync can only undersell (double-counted delta) until the
 *    hourly force-min reconcile, never oversell.
 *  - If the lock cannot be acquired in time, fall back to a monotonic
 *    atomic LEAST() update (can only lower siblings) and schedule a
 *    reconcile; never do an unlocked absolute 'set'.
 *  - Negative shared levels are preserved (backorder debt), not clamped
 *    to 0, so a later restore does not invent stock.
 */
if (!defined('ABSPATH')) exit;

function lyf_stock_groups() {
    // By product line: [KO, JA, EN]. KO is canonical for the initial sync.
    // Configurable (GPT bd41a5b P2-6): option 'lyf_stock_groups_config'
    // (array of int arrays, e.g. set via WP-CLI when products are
    // rebuilt/replaced) or the lyf_stock_groups filter overrides the
    // built-in defaults. Invalid shapes are ignored, never trusted.
    static $memo = null; if ($memo !== null) return $memo;
    $default = array(
        array(10, 31, 32), // Cream Cloud
        array(11, 33, 34), // Mist Blue
        array(12, 35, 36), // Honey Bubble
        array(13, 37, 38), // Soft Touch Mini Set
        array(14, 39, 40), // Yellow Flower Ritual Set
    );
    $cfg = function_exists('get_option') ? get_option('lyf_stock_groups_config', null) : null;
    if (function_exists('apply_filters')) $cfg = apply_filters('lyf_stock_groups', $cfg);
    if (is_array($cfg) && $cfg) {
        $clean = array(); $seen = array(); $valid = true;
        foreach ($cfg as $g) {
            if (!is_array($g) || count($g) < 2) { $valid = false; break; }
            $row = array();
            foreach ($g as $id) {
                $id = (int)$id;
                if ($id <= 0 || isset($seen[$id])) { $valid = false; break 2; }
                $seen[$id] = true; $row[] = $id;
            }
            $clean[] = $row;
        }
        if ($valid && $clean) return $memo = $clean;
        error_log('[lyf-stock] lyf_stock_groups_config invalid; using built-in defaults');
    }
    return $memo = $default;
}
function lyf_stock_group_for($product_id) {
    foreach (lyf_stock_groups() as $g) if (in_array((int)$product_id, $g, true)) return $g;
    return null;
}
function lyf_stock_raw($product_id, $fresh = false) {
    if ($fresh && function_exists('wp_cache_delete')) {
        wp_cache_delete((int)$product_id, 'post_meta');
    }
    $v = get_post_meta((int)$product_id, '_stock', true);
    return ($v === '' || $v === null) ? null : (int)$v;
}
function lyf_stock_shared_qty($product_id, $fresh = false) {
    $g = lyf_stock_group_for($product_id);
    if (!$g) return lyf_stock_raw($product_id, $fresh);
    $vals = array();
    foreach ($g as $id) { $v = lyf_stock_raw($id, $fresh); if ($v !== null) $vals[] = $v; }
    return $vals ? min($vals) : null;
}
function lyf_stock_lock_key($group) { return 'lyf_stock_lock_' . (int)$group[0]; }
function lyf_stock_last_key($group) { return 'lyf_stock_last_' . (int)$group[0]; }

/** Acquire the per-group lock; returns owner token or null on timeout. */
function lyf_stock_lock_acquire($group, $wait_seconds = 3) {
    global $wpdb;
    $key = lyf_stock_lock_key($group);
    $owner = bin2hex(random_bytes(8)) . '|' . time();
    $deadline = microtime(true) + max(0, (float)$wait_seconds);
    while (true) {
        if (add_option($key, $owner, '', 'no')) return $owner;
        if (function_exists('wp_cache_delete')) wp_cache_delete($key, 'options');
        $cur = (string)get_option($key, '');
        $parts = explode('|', $cur);
        $ts = isset($parts[1]) ? (int)$parts[1] : 0;
        if ($cur !== '' && (!$ts || time() - $ts > 30)) {
            // Stale takeover only via conditional delete of the exact
            // value we read, so a live owner's lock is never stolen.
            $n = $wpdb->delete($wpdb->options,
                array('option_name' => $key, 'option_value' => $cur));
            if ($n === 1 && function_exists('wp_cache_delete')) wp_cache_delete($key, 'options');
            if ($n === 1) continue;
        }
        if (microtime(true) >= $deadline) return null;
        usleep(50000);
    }
}
/**
 * Renew a held lock (GPT bd41a5b P2-3): conditional update of the
 * exact owner value refreshes its timestamp so a slow-but-alive
 * holder is never stale-taken-over at 30s. Returns false if the
 * lock is no longer ours (fencing: caller must stop writing).
 */
function lyf_stock_lock_renew($group, $owner) {
    global $wpdb;
    if (!$owner || !isset($wpdb) || !$wpdb || !method_exists($wpdb, 'update')) return false;
    $parts = explode('|', (string)$owner);
    $new = $parts[0] . '|' . time();
    if ($new === $owner) {
        // Same second: still ours ONLY if the stored value is ours.
        if (function_exists('wp_cache_delete')) wp_cache_delete(lyf_stock_lock_key($group), 'options');
        return (string)get_option(lyf_stock_lock_key($group), '') === (string)$owner
            ? $owner : false;
    }
    $n = $wpdb->update($wpdb->options,
        array('option_value' => $new),
        array('option_name' => lyf_stock_lock_key($group), 'option_value' => $owner));
    if ($n === 1 || $n === true) {
        if (function_exists('wp_cache_delete')) wp_cache_delete(lyf_stock_lock_key($group), 'options');
        return $new;
    }
    return false;
}
function lyf_stock_lock_release($group, $owner) {
    global $wpdb;
    if (!$owner) return;
    $n = $wpdb->delete($wpdb->options,
        array('option_name' => lyf_stock_lock_key($group), 'option_value' => $owner));
    if ($n && function_exists('wp_cache_delete')) {
        wp_cache_delete(lyf_stock_lock_key($group), 'options');
    }
}
/** Monotonic fallback: only ever lower siblings to $qty, atomically. */
function lyf_stock_atomic_least($group, $qty) {
    global $wpdb;
    foreach ($group as $id) {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared below.
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->postmeta} SET meta_value = LEAST(CAST(meta_value AS SIGNED), %d)
             WHERE post_id = %d AND meta_key = '_stock'",
            (int)$qty, (int)$id));
        if (function_exists('wp_cache_delete')) wp_cache_delete((int)$id, 'post_meta');
        if (function_exists('wc_delete_product_transients')) wc_delete_product_transients($id);
    }
    // Always queue a near-term single run: wp_next_scheduled() would
    // always find the hourly recurring event and never queue this.
    // WordPress dedupes identical single events inside 10 minutes.
    wp_schedule_single_event(time() + 60, 'lyf_stock_reconcile');
}
/**
 * Write the shared qty + stock meta to every sibling, verifying each
 * write by cache-cleared read-back (GPT 629e78f #7). update_post_meta()
 * also returns false for an unchanged value, so the read-back -- not
 * the return value -- is the verdict. Returns true only if every
 * sibling verifiably holds $qty with manage_stock/backorders/status.
 */
function lyf_stock_write_all($group, $qty, &$owner = null) {
    $qty = (int)$qty;
    $ok = true;
    foreach ($group as $id) {
        // Fencing DURING the write (GPT 6791bc P2-2): renew + verify
        // ownership before EVERY sibling write, not after write_all.
        // A slow DB/hook can exceed the 30s stale window mid-loop; if
        // the lock was taken over, STOP -- no further sibling writes
        // under someone else's lock (caller schedules reconcile).
        if ($owner !== null) {
            $renewed = lyf_stock_lock_renew($group, $owner);
            if ($renewed === false) {
                error_log(sprintf('[lyf-stock] lock lost during write_all group=%d before product=%d; stopping writes, reconcile queued',
                    (int)$group[0], (int)$id));
                $owner = false;
                if (function_exists('wp_schedule_single_event')
                    && !wp_next_scheduled('lyf_stock_reconcile')) {
                    wp_schedule_single_event(time() + 60, 'lyf_stock_reconcile');
                }
                return false;
            }
            $owner = $renewed;
        }
        // manage_stock first: wc_update_product_stock() is a no-op on a
        // product that does not manage stock.
        $meta = array('_manage_stock' => 'yes', '_backorders' => 'no');
        foreach ($meta as $k => $want) {
            update_post_meta($id, $k, $want);
            if (function_exists('wp_cache_delete')) wp_cache_delete((int)$id, 'post_meta');
            if ((string)get_post_meta((int)$id, $k, true) !== $want) {
                error_log(sprintf('[lyf-stock] meta write verify failed product=%d key=%s want=%s',
                    (int)$id, $k, $want));
                $ok = false;
            }
        }
        if (lyf_stock_raw($id, true) !== $qty) {
            $res = wc_update_product_stock($id, $qty, 'set');
            if ($res === false || lyf_stock_raw($id, true) !== $qty) {
                error_log(sprintf('[lyf-stock] stock write verify failed product=%d want=%d got=%s',
                    (int)$id, $qty, var_export(lyf_stock_raw($id, true), true)));
                $ok = false;
            }
        }
        $want_status = $qty > 0 ? 'instock' : 'outofstock';
        update_post_meta($id, '_stock_status', $want_status);
        if (function_exists('wp_cache_delete')) wp_cache_delete((int)$id, 'post_meta');
        if ((string)get_post_meta((int)$id, '_stock_status', true) !== $want_status) {
            error_log(sprintf('[lyf-stock] meta write verify failed product=%d key=_stock_status want=%s',
                (int)$id, $want_status));
            $ok = false;
        }
        if (function_exists('wc_delete_product_transients')) wc_delete_product_transients($id);
    }
    return $ok;
}
/** True only if every sibling verifiably holds exactly $qty AND full
 * stock config (GPT 8e483a2 #7: qty-only check let baseline advance
 * while _manage_stock/_backorders/_stock_status stayed wrong). */
function lyf_stock_all_at($group, $qty) {
    $want_status = (int)$qty > 0 ? 'instock' : 'outofstock';
    foreach ($group as $id) {
        if (lyf_stock_raw($id, true) !== (int)$qty) return false;
        if (function_exists('wp_cache_delete')) wp_cache_delete((int)$id, 'post_meta');
        if ((string)get_post_meta((int)$id, '_manage_stock', true) !== 'yes') return false;
        if ((string)get_post_meta((int)$id, '_backorders', true) !== 'no') return false;
        if ((string)get_post_meta((int)$id, '_stock_status', true) !== $want_status) return false;
    }
    return true;
}
/**
 * Sync a group. $qty is the triggering product's new quantity (hint only;
 * the authoritative computation rereads siblings under the lock).
 * $force_min is used by reconcile to reset to the minimum and re-baseline.
 */
function lyf_stock_compute_new($vals, $map, $last) {
    if (!$vals) return 0;
    // Baseline integrity (GPT fad8a468 P1): deltas are only trustworthy
    // with a COMPLETE baseline. Map is always written all-equal, so a
    // partial map, non-numeric entries, or unequal map values mean a
    // torn/corrupt write; summing deltas then invents stock (last lost,
    // map 9,10,10, vals 15,15,15 summed to 31). Any incomplete baseline
    // adopts the current minimum: never invents, hourly force-min
    // reconcile re-baselines cleanly.
    $map_complete = is_array($map);
    if ($map_complete) {
        foreach ($vals as $id => $v) {
            if (!isset($map[$id]) || !is_numeric($map[$id])) { $map_complete = false; break; }
        }
    }
    $map_vals = array();
    if ($map_complete) foreach ($vals as $id => $v) $map_vals[] = (int)$map[$id];
    $map_uniform = $map_complete && count(array_unique($map_vals)) === 1;
    if (is_numeric($last)) {
        // Legacy scalar-only baseline (no map yet) is complete; a map
        // that exists but is partial/non-uniform is corrupt.
        if (is_array($map) && !$map_uniform) return min($vals);
        // last and a complete uniform map must AGREE (GPT b12837d P1):
        // torn write can leave last=15 with map=[10,10,10]; mixing the
        // two baselines (15 + (14-10)+(15-10)+(15-10)) invents 29.
        // Metadata disagreement adopts the current minimum.
        if ($map_uniform && (int)$last !== $map_vals[0]) return min($vals);
        $base = (int)$last;
    } elseif ($map_uniform) {
        $base = $map_vals[0]; // last lost, map intact: derive base from map
    } else {
        return min($vals); // first sync or corrupt baseline
    }
    $deltas = array();
    foreach ($vals as $id => $v) {
        $b = $map_complete ? (int)$map[$id] : $base;
        $deltas[] = $v - $b;
    }
    // Common bulk restock: every sibling moved up by the SAME delta to
    // the SAME value (10,10,10 -> 15,15,15) is one shared adjustment,
    // not three independent +5s. Only positive moves collapse; equal
    // negative moves may be concurrent sales and are summed
    // (conservative undersell, never oversell).
    $uniq_v = array_unique(array_values($vals));
    $uniq_d = array_unique($deltas);
    if (count($vals) > 1 && count($uniq_v) === 1 && count($uniq_d) === 1 && $deltas[0] > 0) {
        return (int)$uniq_v[0];
    }
    return $base + array_sum($deltas);
}
function lyf_stock_sync_to($product_id, $qty, $force_min = false) {
    static $syncing = false;
    if ($syncing) return;
    $g = lyf_stock_group_for($product_id);
    if (!$g || !function_exists('wc_update_product_stock')) return;
    $owner = lyf_stock_lock_acquire($g);
    if ($owner === null) {
        // Never unlocked-absolute-set. Lower-only fallback + reconcile.
        $vals = array();
        foreach ($g as $id) { $v = lyf_stock_raw($id, true); if ($v !== null) $vals[] = $v; }
        if ($vals) lyf_stock_atomic_least($g, min($vals));
        error_log('LYF stock sync: lock timeout for group ' . (int)$g[0]
            . ', applied monotonic LEAST fallback and scheduled reconcile.');
        return;
    }
    $syncing = true;
    try {
        $vals = array();
        foreach ($g as $id) { $v = lyf_stock_raw($id, true); if ($v !== null) $vals[$id] = $v; }
        if (!$vals) return;
        if ($force_min) {
            $new = min($vals);
        } else {
            // Per-sibling baselines (GPT ce8c138 P1): a single shared
            // baseline cannot tell "KO and JA each sold 1" (10->9,9,10,
            // truth 8) from a shared move, and the old all-agree /
            // all-moved branches collapsed it to 9 (oversell). Now
            // every sibling's delta vs ITS OWN baseline is summed:
            // new = base + sum(value_i - baseline_i). Ambiguous bulk
            // edits of all siblings undersell (conservative), never
            // oversell; hourly force-min reconcile re-baselines.
            $map = get_option(lyf_stock_last_key($g) . '_map', null);
            $last = get_option(lyf_stock_last_key($g), null);
            $new = lyf_stock_compute_new($vals, $map, $last);
        }
        $written = lyf_stock_write_all($g, (int)$new, $owner);
        if ($owner === false) {
            // Lock lost mid-write: write_all already stopped and queued
            // reconcile. No LEAST/baseline writes under another owner.
            return;
        }
        if (!$written) {
            // Compensation (GPT 629e78f #7): monotonic LEAST can only
            // lower siblings still above $new -- never resurrect stock
            // the way rolling back to the pre-write values could if a
            // concurrent sale landed in between. Baseline/map advance
            // ONLY if every sibling verifiably holds $new afterwards;
            // otherwise they stay put (next sync undersells, never
            // oversells) and reconcile is queued to re-baseline.
            lyf_stock_atomic_least($g, (int)$new);
            if (!lyf_stock_all_at($g, (int)$new)) {
                error_log(sprintf('[lyf-stock] sync write failed group=%d new=%d; baseline NOT advanced, reconcile queued',
                    (int)$g[0], (int)$new));
                if (function_exists('wp_schedule_single_event')
                    && !wp_next_scheduled('lyf_stock_reconcile')) {
                    wp_schedule_single_event(time() + 60, 'lyf_stock_reconcile');
                }
                return;
            }
            error_log(sprintf('[lyf-stock] sync write partially failed group=%d but LEAST compensation verified qty+config all at %d; baseline advanced',
                (int)$g[0], (int)$new));
            if (function_exists('wp_schedule_single_event')
                && !wp_next_scheduled('lyf_stock_reconcile')) {
                wp_schedule_single_event(time() + 60, 'lyf_stock_reconcile');
            }
        }
        // Renew before the baseline write (P2-3): if the lock was
        // stale-taken-over during a slow write_all, do not advance
        // baselines under someone else's lock.
        $renewed = lyf_stock_lock_renew($g, $owner);
        if ($renewed === false) {
            error_log(sprintf('[lyf-stock] lock lost before baseline write group=%d; baseline NOT advanced, reconcile queued', (int)$g[0]));
            if (function_exists('wp_schedule_single_event')
                && !wp_next_scheduled('lyf_stock_reconcile')) {
                wp_schedule_single_event(time() + 60, 'lyf_stock_reconcile');
            }
            return;
        }
        $owner = $renewed;
        // Baselines last, after verified writes: crash before this only
        // undersells. Verify the baseline write itself by read-back; a
        // torn last/map pair is already handled by compute_new (min).
        update_option(lyf_stock_last_key($g), (int)$new, false);
        $map = array();
        foreach ($g as $id) $map[$id] = (int)$new;
        update_option(lyf_stock_last_key($g) . '_map', $map, false);
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete(lyf_stock_last_key($g), 'options');
            wp_cache_delete(lyf_stock_last_key($g) . '_map', 'options');
        }
        if ((int)get_option(lyf_stock_last_key($g), -1) !== (int)$new
            || get_option(lyf_stock_last_key($g) . '_map', null) !== $map) {
            error_log(sprintf('[lyf-stock] baseline write verify failed group=%d new=%d; reconcile queued',
                (int)$g[0], (int)$new));
            if (function_exists('wp_schedule_single_event')
                && !wp_next_scheduled('lyf_stock_reconcile')) {
                wp_schedule_single_event(time() + 60, 'lyf_stock_reconcile');
            }
        }
    } finally {
        $syncing = false;
        lyf_stock_lock_release($g, $owner);
    }
}
// Order reduction/restoration and manual edits all funnel through set_stock.
add_action('woocommerce_product_set_stock', function($product) {
    if (!$product || !method_exists($product, 'get_id')) return;
    $id = $product->get_id();
    if (!lyf_stock_group_for($id)) return;
    $qty = lyf_stock_raw($id);
    if ($qty !== null) lyf_stock_sync_to($id, $qty);
}, 20);
// Display/checks use the shared (minimum) level, so a desync can never oversell.
add_filter('woocommerce_product_get_stock_quantity', function($qty, $product) {
    if (!$product || !method_exists($product, 'get_id')) return $qty;
    $shared = lyf_stock_shared_qty($product->get_id());
    return $shared === null ? $qty : $shared;
}, 20, 2);
add_filter('woocommerce_product_is_in_stock', function($in_stock, $product) {
    if (!$product || !method_exists($product, 'get_id')) return $in_stock;
    $shared = lyf_stock_shared_qty($product->get_id());
    return $shared === null ? $in_stock : ($shared > 0);
}, 20, 2);
// Add-to-cart guard counting what is already in the cart for the same line.
add_filter('woocommerce_add_to_cart_validation', function($passed, $product_id, $quantity, $variation_id = 0) {
    if (!$passed) return $passed;
    $eff = ($variation_id && lyf_stock_group_for($variation_id)) ? $variation_id : $product_id;
    $g = lyf_stock_group_for($eff);
    if (!$g) return $passed;
    $shared = lyf_stock_shared_qty($eff);
    if ($shared === null) return $passed;
    $in_cart = 0;
    if (function_exists('WC') && WC() && WC()->cart) {
        foreach (WC()->cart->get_cart() as $item) {
            $item_eff = (!empty($item['variation_id']) && lyf_stock_group_for($item['variation_id']))
                ? $item['variation_id'] : $item['product_id'];
            if (in_array((int)$item_eff, $g, true)) $in_cart += (int)$item['quantity'];
        }
    }
    if ($in_cart + (int)$quantity > $shared) {
        $msg = __('Sorry, there is not enough stock available.', 'woocommerce');
        if (function_exists('wc_add_notice')
            && (!function_exists('wc_has_notice') || !wc_has_notice($msg, 'error'))) {
            wc_add_notice($msg, 'error');
        }
        return false;
    }
    return $passed;
}, 20, 4);
/**
 * Checkout guard: sum per shared line. WooCommerce core checks each cart
 * line against stock individually, so KO x8 + JA x8 against shared 10
 * would pass line-by-line; the sum must not exceed the shared level.
 * (Mixed-currency guard normally prevents KO+JA in one cart; this is the
 * second line of defence for restored/legacy carts.)
 */
function lyf_stock_cart_overages() {
    $over = array();
    if (!function_exists('WC') || !WC() || !WC()->cart) return $over;
    $sums = array();
    foreach (WC()->cart->get_cart() as $item) {
        $eff = (!empty($item['variation_id']) && lyf_stock_group_for($item['variation_id']))
            ? $item['variation_id'] : $item['product_id'];
        $g = lyf_stock_group_for($eff);
        if (!$g) continue;
        $sums[$g[0]] = (isset($sums[$g[0]]) ? $sums[$g[0]] : 0) + (int)$item['quantity'];
    }
    foreach ($sums as $first_id => $sum) {
        $shared = lyf_stock_shared_qty($first_id);
        if ($shared !== null && $sum > $shared) $over[$first_id] = array($sum, $shared);
    }
    return $over;
}
add_action('woocommerce_check_cart_items', function() {
    if (lyf_stock_cart_overages()) {
        $msg = __('Sorry, there is not enough stock available.', 'woocommerce');
        if (function_exists('wc_add_notice')
            && (!function_exists('wc_has_notice') || !wc_has_notice($msg, 'error'))) {
            wc_add_notice($msg, 'error');
        }
    }
}, 20);
add_action('woocommerce_store_api_checkout_update_order_from_request', function($order, $request) {
    if (lyf_stock_cart_overages()) {
        $msg = __('Sorry, there is not enough stock available.', 'woocommerce');
        if (class_exists('Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
            throw new Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                'lyf_insufficient_stock', $msg, 400);
        }
        throw new Exception($msg);
    }
}, 20, 2);
/**
 * Manage-stock initialisation (GPT 629e78f #8): all 15 SKUs must have
 * manage_stock=yes, backorders=no and a valid stock quantity BEFORE
 * the first order, otherwise Woo never decrements and sync/reserve
 * see null. Idempotent: only writes what is missing/wrong, verifies
 * every write by read-back. A sibling with missing/invalid stock
 * adopts the group minimum; a group with no valid stock at all is
 * set to 0 (fail-closed, cannot oversell) and alerted. A missing
 * product post is alerted, never written to. Returns
 * array('ok'=>bool,'fixed'=>ids,'problems'=>strings).
 */
function lyf_stock_ensure_managed() {
    $fixed = array(); $problems = array();
    // Mapping sanity (GPT bd41a5b P2-6): duplicate SKUs across the
    // shared-stock map mean a rebuilt/copied product silently joined
    // the wrong group. Report, never auto-fix identity.
    $sku_seen = array();
    foreach (lyf_stock_groups() as $g) foreach ($g as $id) {
        $sku = (string)get_post_meta((int)$id, '_sku', true);
        if ($sku === '') continue;
        if (isset($sku_seen[$sku]) && $sku_seen[$sku] !== (int)$id) {
            $problems[] = 'duplicate SKU ' . $sku . ' on products '
                . $sku_seen[$sku] . ' and ' . (int)$id;
        } else $sku_seen[$sku] = (int)$id;
    }
    foreach (lyf_stock_groups() as $g) {
        $valid = array();
        foreach ($g as $id) {
            $v = lyf_stock_raw($id, true);
            if ($v !== null) $valid[] = $v;
        }
        $group_min = $valid ? min($valid) : null;
        foreach ($g as $id) {
            if (function_exists('get_post_status') && !get_post_status((int)$id)) {
                $problems[] = 'product ' . (int)$id . ' missing';
                continue;
            }
            $qty = lyf_stock_raw($id, true);
            $want_qty = $qty;
            if ($qty === null) {
                $want_qty = $group_min !== null ? $group_min : 0;
                if ($group_min === null) {
                    $problems[] = 'group ' . (int)$g[0] . ' has no valid stock; product '
                        . (int)$id . ' set to 0 (fail-closed)';
                }
            }
            $meta = array('_manage_stock' => 'yes', '_backorders' => 'no',
                '_stock_status' => $want_qty > 0 ? 'instock' : 'outofstock');
            $changed = false;
            foreach ($meta as $k => $want) {
                if ((string)get_post_meta((int)$id, $k, true) !== $want) {
                    update_post_meta($id, $k, $want);
                    if (function_exists('wp_cache_delete')) wp_cache_delete((int)$id, 'post_meta');
                    if ((string)get_post_meta((int)$id, $k, true) !== $want) {
                        $problems[] = 'product ' . (int)$id . ' ' . $k . ' write verify failed';
                    } else { $changed = true; }
                }
            }
            if ($qty === null) {
                update_post_meta($id, '_stock', $want_qty);
                if (lyf_stock_raw($id, true) !== $want_qty) {
                    $problems[] = 'product ' . (int)$id . ' _stock write verify failed';
                } else { $changed = true; }
            }
            if ($changed) {
                $fixed[] = (int)$id;
                if (function_exists('wc_delete_product_transients')) wc_delete_product_transients($id);
            }
        }
    }
    $ok = !$problems;
    if ($fixed || $problems) {
        error_log(sprintf('[lyf-stock] ensure_managed fixed=[%s] problems=[%s]',
            implode(',', $fixed), implode('; ', $problems)));
    }
    if ($problems) {
        update_option('lyf_stock_manage_alert',
            array('time' => time(), 'problems' => $problems), false);
    } elseif (get_option('lyf_stock_manage_alert', null)) {
        delete_option('lyf_stock_manage_alert');
    }
    return array('ok' => $ok, 'fixed' => $fixed, 'problems' => $problems);
}
// Run on init (throttled by a 1h transient once fully OK, so the first
// request after deploy/admin edit re-initialises before any order) and
// forced hourly inside reconcile below.
add_action('init', function() {
    if (function_exists('get_transient') && get_transient('lyf_stock_managed_ok')) return;
    $r = lyf_stock_ensure_managed();
    if ($r['ok'] && function_exists('set_transient')) {
        set_transient('lyf_stock_managed_ok', 1,
            defined('HOUR_IN_SECONDS') ? HOUR_IN_SECONDS : 3600);
    }
}, 20);
// Checkout entry points run it unthrottled: whatever an admin changed
// since the last init/reconcile, stock management is verified (and
// repaired/alerted) before the first order can be placed.
// GPT 8e483a2 #6: checkout entry points FAIL CLOSED when stock config
// cannot be verified/repaired for a cart containing shared-stock items
// (previously the return value was ignored and checkout continued).
function lyf_stock_cart_has_group() {
    if (!function_exists('WC') || !WC() || !WC()->cart) return true; // unknown: fail closed
    foreach ((array)WC()->cart->get_cart() as $item) {
        $eff = !empty($item['variation_id']) ? $item['variation_id'] : ($item['product_id'] ?? 0);
        if ($eff && lyf_stock_group_for($eff)) return true;
    }
    return false;
}
function lyf_stock_ensure_or_fail() {
    $r = lyf_stock_ensure_managed();
    return !empty($r['ok']) || !lyf_stock_cart_has_group();
}
add_action('woocommerce_checkout_process', function() {
    if (!lyf_stock_ensure_or_fail()) {
        $msg = __('Sorry, this product is temporarily unavailable. Please try again later.', 'woocommerce');
        if (function_exists('wc_add_notice')
            && (!function_exists('wc_has_notice') || !wc_has_notice($msg, 'error'))) {
            wc_add_notice($msg, 'error');
        }
    }
}, 5);
add_action('woocommerce_store_api_checkout_update_order_from_request',
    function($order, $request) {
        if (!lyf_stock_ensure_or_fail()) {
            $msg = __('Sorry, this product is temporarily unavailable. Please try again later.', 'woocommerce');
            if (class_exists('Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
                throw new Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                    'lyf_stock_config_unverified', $msg, 503);
            }
            throw new Exception($msg);
        }
    }, 5, 2);
add_action('admin_notices', function() {
    $alert = get_option('lyf_stock_manage_alert', null);
    if (!$alert || !is_array($alert) || empty($alert['problems'])) return;
    if (function_exists('current_user_can') && !current_user_can('manage_woocommerce')) return;
    echo '<div class="notice notice-error"><p><strong>LYF stock:</strong> '
        . esc_html(implode('; ', (array)$alert['problems']))
        . '</p></div>';
});
// Hourly reconciliation to the minimum level (self-healing if anything desyncs),
// plus stale stock-lock sweep so a crashed request leaves no lock behind.
add_action('lyf_stock_reconcile', function() {
    global $wpdb;
    foreach (lyf_stock_groups() as $g) {
        $qty = lyf_stock_shared_qty($g[0]);
        if ($qty !== null) lyf_stock_sync_to($g[0], $qty, true);
        $key = lyf_stock_lock_key($g);
        if (function_exists('wp_cache_delete')) wp_cache_delete($key, 'options');
        $cur = (string)get_option($key, '');
        $parts = explode('|', $cur);
        $ts = isset($parts[1]) ? (int)$parts[1] : 0;
        if ($cur !== '' && (!$ts || time() - $ts > 3600)) {
            $wpdb->delete($wpdb->options,
                array('option_name' => $key, 'option_value' => $cur));
            if (function_exists('wp_cache_delete')) wp_cache_delete($key, 'options');
        }
    }
});
add_action('init', function() {
    if (!wp_next_scheduled('lyf_stock_reconcile')) wp_schedule_event(time() + 3600, 'hourly', 'lyf_stock_reconcile');
});
add_action('lyf_stock_reconcile', function() { lyf_stock_ensure_managed(); }, 5);

/**
 * Atomic checkout reservation (2027-01-01, GPT review P1).
 * Sync alone cannot stop two language versions racing for the last unit:
 * both pass the stock check before either order decrements. So at
 * checkout validation we RESERVE under the same per-group DB lock:
 * available = shared_min - sum(active reservations by others); the
 * check-and-insert is serialised by the lock, so only one racer wins.
 * Reservation: attempt key (session token + per-attempt id) =>
 * {qty, expires, order_id, owner, fingerprint, version, claim}.
 * Per-attempt keys (GPT aa86352 P1-2): two tabs of one session hold
 * separate entries and count each other as taken; only same-request
 * re-entry, Express patch, and classic claim reuse an attempt.
 * Checkout reserves for 15 min; on order creation the attempt is
 * bound to the order and extended; released when Woo actually
 * reduces stock, or on cancel/fail; expired entries are swept.
 */
function lyf_stock_res_key($group) { return 'lyf_stock_res_' . (int)$group[0]; }
function lyf_stock_res_token() {
    if (!empty($GLOBALS['lyf_res_token_cached'])) return $GLOBALS['lyf_res_token_cached'];
    $cached = null;
    if (function_exists('WC') && WC() && WC()->session) {
        $t = WC()->session->get('lyf_res_token');
        if (!$t) { $t = bin2hex(random_bytes(8)); WC()->session->set('lyf_res_token', $t); }
        return $GLOBALS['lyf_res_token_cached'] = $t;
    }
    if (!empty($_COOKIE['lyf_res_tok']) && preg_match('/^[a-f0-9]{32}$/', $_COOKIE['lyf_res_tok']))
        return $GLOBALS['lyf_res_token_cached'] = 'anon-' . $_COOKIE['lyf_res_tok'];
    $t = bin2hex(random_bytes(16));
    $_COOKIE['lyf_res_tok'] = $t; // same-request consistency: setcookie does not update $_COOKIE
    if (!headers_sent()) setcookie('lyf_res_tok', $t, time()+86400, '/', '', is_ssl(), true);
    return $GLOBALS['lyf_res_token_cached'] = 'anon-' . $t;
}
/**
 * Rotate the reservation token after an order binds it (GPT 21ece76 P1).
 * Without rotation the same session's next checkout reuses the token and
 * reserve_cart() replaces the first (still unpaid) order's reservation,
 * so two orders share one reservation slot -> oversell. The old entry
 * stays bound to its order under the old token; the session/cookie now
 * carries a fresh token for the next cart. Bind-retry compensation uses
 * the old token explicitly, so rotation never breaks it.
 */
function lyf_stock_res_token_rotate() {
    $GLOBALS['lyf_res_token_cached'] = null;
    if (function_exists('WC') && WC() && WC()->session) {
        $t = bin2hex(random_bytes(8));
        WC()->session->set('lyf_res_token', $t);
        return $GLOBALS['lyf_res_token_cached'] = $t;
    }
    $t = bin2hex(random_bytes(16));
    $_COOKIE['lyf_res_tok'] = $t;
    if (!headers_sent()) setcookie('lyf_res_tok', $t, time()+86400, '/', '', is_ssl(), true);
    return $GLOBALS['lyf_res_token_cached'] = 'anon-' . $t;
}
function lyf_stock_res_save_verified($group, $res, $token, $qty, $expires = null, $order_id = null) {
    update_option(lyf_stock_res_key($group), $res, false);
    $back = lyf_stock_res_load($group);
    if ($qty === null) return !isset($back[$token]); // removal verified
    // order_id verified too when binding (GPT 3dbd1f7 P2-4 adjacent):
    // qty+expires alone could pass with a stale/unbound entry.
    return isset($back[$token]) && (int)$back[$token]['qty'] === (int)$qty
        && isset($back[$token]['expires'])
        && ($expires === null ? $back[$token]['expires'] >= time()
                              : (int)$back[$token]['expires'] === (int)$expires)
        && ($order_id === null
            || (isset($back[$token]['order_id']) && (int)$back[$token]['order_id'] === (int)$order_id));
}
function lyf_stock_res_load($group) {
    if (function_exists('wp_cache_delete')) wp_cache_delete(lyf_stock_res_key($group), 'options');
    $v = get_option(lyf_stock_res_key($group), array());
    return is_array($v) ? $v : array();
}
function lyf_stock_res_owner($key, $e) {
    return isset($e['owner']) && $e['owner'] !== '' ? (string)$e['owner'] : (string)$key;
}
function lyf_stock_res_fingerprint($sums) {
    ksort($sums);
    return md5(json_encode($sums));
}
/** Per-request attempt state; reset simulates a fresh PHP request. */
function lyf_stock_res_reset_request_state() {
    $GLOBALS['lyf_res_attempt_key'] = null;
    $GLOBALS['lyf_res_attempt_fingerprint'] = null;
    $GLOBALS['lyf_res_attempt_created'] = false;
    $GLOBALS['lyf_res_attempt_bound'] = false;
    $GLOBALS['lyf_res_claim_id'] = null;
    $GLOBALS['lyf_res_shutdown_registered'] = false;
}
/**
 * Find an unbound, unclaimed (or stale-claimed) attempt owned by this
 * session token covering exactly this cart, across every group.
 * Legacy token-keyed entries have no fingerprint and are never reused;
 * they count as taken until they expire (15 min after deploy).
 */
function lyf_stock_res_find_reusable($token, $sums, $groups, $fingerprint, $now) {
    $first = null;
    foreach ($sums as $first_id => $qty) { $first = $groups[$first_id]; break; }
    if (!$first) return null;
    foreach (lyf_stock_res_load($first) as $key => $e) {
        if (lyf_stock_res_owner($key, $e) !== (string)$token) continue;
        if (!empty($e['order_id'])) continue;
        if (!isset($e['expires']) || $e['expires'] < $now) continue;
        if (!isset($e['fingerprint']) || $e['fingerprint'] !== $fingerprint) continue;
        if (!empty($e['claimed_at']) && $now - (int)$e['claimed_at'] < 180) continue;
        $ok = true;
        foreach ($sums as $first_id => $qty) {
            $res = lyf_stock_res_load($groups[$first_id]);
            if (!isset($res[$key]) || (int)$res[$key]['qty'] !== (int)$qty
                || !empty($res[$key]['order_id'])) { $ok = false; break; }
        }
        if ($ok) return $key;
    }
    return null;
}
/**
 * Roll back one group entry ONLY if it still carries the version this
 * request wrote (GPT aa86352 P1-2): a newer request may have claimed
 * or rebound the entry meanwhile, and restoring over it would erase
 * that request's reservation.
 */
function lyf_stock_res_rollback_entry($g, $key, $prev, $written_version) {
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $owner = lyf_stock_lock_acquire($g, 5);
        if ($owner === null) { usleep(200000); continue; }
        try {
            $res = lyf_stock_res_load($g);
            if (!isset($res[$key])) return $prev === null;
            $cur_version = isset($res[$key]['version']) ? (int)$res[$key]['version'] : 0;
            if ($cur_version !== (int)$written_version) {
                error_log(sprintf('[lyf-stock] rollback skipped group=%d: entry version %d != written %d (newer request owns it)',
                    (int)$g[0], $cur_version, (int)$written_version));
                return false;
            }
            if ($prev === null) { unset($res[$key]); $q = null; $exp = null; }
            else { $res[$key] = $prev; $q = (int)$prev['qty'];
                   $exp = isset($prev['expires']) ? (int)$prev['expires'] : null; }
            if (lyf_stock_res_save_verified($g, $res, $key, $q, $exp)) return true;
            error_log('lyf stock rollback verify failed group ' . $g[0]);
        } finally { lyf_stock_lock_release($g, $owner); }
        usleep(200000);
    }
    error_log('lyf stock rollback FAILED after retries group ' . $g[0]
        . ' (reservation may linger until expiry sweep)');
    return false;
}
/**
 * Request-end cleanup for classic/Store API claim mode: if no order
 * bound the attempt in this request, release the claim; an attempt
 * created by this request is deleted outright (validation failed, no
 * order), a reused Express attempt only unclaims and stays reserved.
 * Version/claim-id checked so a newer request's entry is untouched.
 */
function lyf_stock_res_shutdown() {
    if (!empty($GLOBALS['lyf_res_attempt_bound'])) return;
    $key = isset($GLOBALS['lyf_res_attempt_key']) ? $GLOBALS['lyf_res_attempt_key'] : null;
    if (!$key) return;
    $claim_id = isset($GLOBALS['lyf_res_claim_id']) ? $GLOBALS['lyf_res_claim_id'] : null;
    $created = !empty($GLOBALS['lyf_res_attempt_created']);
    foreach (lyf_stock_groups() as $g) {
        $owner = lyf_stock_lock_acquire($g, 5);
        if ($owner === null) continue;
        try {
            $res = lyf_stock_res_load($g);
            if (!isset($res[$key]) || !empty($res[$key]['order_id'])) continue;
            if ($claim_id !== null
                && (!isset($res[$key]['claim_id']) || $res[$key]['claim_id'] !== $claim_id)) continue;
            if ($created) unset($res[$key]);
            else { $res[$key]['claimed_at'] = 0; $res[$key]['claim_id'] = '';
                   $res[$key]['version'] = (isset($res[$key]['version']) ? (int)$res[$key]['version'] : 0) + 1; }
            update_option(lyf_stock_res_key($g), $res, false);
        } finally { lyf_stock_lock_release($g, $owner); }
    }
}
/**
 * Reserve the cart atomically. Modes (GPT aa86352 P1-2):
 *  'new'   Express create: a NEW attempt id every request, so two
 *          tabs of the same session hold separate reservations and
 *          the second counts the first as taken.
 *  'reuse' Express patch: reuse the unbound attempt create made.
 *  'claim' Classic/Store API validation: reuse+claim an unclaimed
 *          attempt (e.g. from Express) or create+claim a new one;
 *          a fresh claim by another tab forces a new attempt.
 * Same-request re-entry (both PPCP create filters, guard then
 * checkout_process) reuses this request's attempt. Returns true if
 * reserved (or no grouped items), false if insufficient/unavailable.
 * Cart object missing = fail closed (GPT aa86352 P2-3), never the
 * old silent return true.
 */
function lyf_stock_reserve_cart($mode = 'new') {
    if (!function_exists('WC') || !WC() || !WC()->cart) {
        error_log('[lyf-stock] reserve_cart: cart unavailable, failing closed');
        return false;
    }
    $sums = array(); $groups = array();
    foreach (WC()->cart->get_cart() as $item) {
        $eff = (!empty($item['variation_id']) && lyf_stock_group_for($item['variation_id']))
            ? $item['variation_id'] : $item['product_id'];
        $g = lyf_stock_group_for($eff); if (!$g) continue;
        $groups[$g[0]] = $g;
        $sums[$g[0]] = (isset($sums[$g[0]]) ? $sums[$g[0]] : 0) + (int)$item['quantity'];
    }
    if (!$sums) return true; // nothing grouped to reserve
    $token = lyf_stock_res_token(); $now = time();
    $fingerprint = lyf_stock_res_fingerprint($sums);
    $key = null; $created = false;
    if (!empty($GLOBALS['lyf_res_attempt_key'])
        && isset($GLOBALS['lyf_res_attempt_fingerprint'])
        && $GLOBALS['lyf_res_attempt_fingerprint'] === $fingerprint
        && empty($GLOBALS['lyf_res_attempt_bound'])) {
        $key = $GLOBALS['lyf_res_attempt_key'];
        $created = !empty($GLOBALS['lyf_res_attempt_created']);
    } elseif ($mode === 'reuse' || $mode === 'claim') {
        $key = lyf_stock_res_find_reusable($token, $sums, $groups, $fingerprint, $now);
        if ($key === null) { $key = $token . '#' . bin2hex(random_bytes(6)); $created = true; }
    } else {
        $key = $token . '#' . bin2hex(random_bytes(6)); $created = true;
    }
    $claim_id = null;
    if ($mode === 'claim') {
        $claim_id = !empty($GLOBALS['lyf_res_claim_id'])
            ? $GLOBALS['lyf_res_claim_id'] : bin2hex(random_bytes(6));
    }
    $done = array(); // groups reserved in this call, for rollback
    $rollback = function() use (&$done, $key) {
        foreach ($done as $d) {
            lyf_stock_res_rollback_entry($d['g'], $key, $d['prev'], $d['version']);
        }
    };
    foreach ($sums as $first_id => $qty) {
        $g = $groups[$first_id];
        $owner = lyf_stock_lock_acquire($g, 5);
        if ($owner === null) { $rollback(); return false; } // fail closed
        try {
            // Reread shared stock INSIDE the lock, cache-cleared: a sale
            // that completed while we waited for the lock must count.
            $shared = lyf_stock_shared_qty($first_id, true);
            if ($shared === null) { lyf_stock_lock_release($g,$owner); $owner=null; $rollback(); return false; }
            $res = lyf_stock_res_load($g); $others = 0;
            $prev = isset($res[$key]) ? $res[$key] : null;
            if ($prev !== null) {
                // Attempt already consumed by an order, owned by
                // someone else, or freshly claimed by another tab:
                // never overwrite it (that was the shared-token bug).
                if (!empty($prev['order_id'])
                    || lyf_stock_res_owner($key, $prev) !== (string)$token
                    || (!empty($prev['claimed_at']) && $now - (int)$prev['claimed_at'] < 180
                        && (!isset($prev['claim_id']) || $prev['claim_id'] !== $claim_id))) {
                    lyf_stock_lock_release($g, $owner); $owner = null;
                    $rollback(); return false;
                }
            }
            foreach ($res as $tok => $e) {
                // Inline expiry cleanup shares the sweep's hazard
                // (GPT P1-3): protected() per entry can run past the
                // 30s stale window. Renew per record; on renew
                // failure STOP -- writing this snapshot under a
                // taken-over lock would erase the new owner's
                // reservation. Fail closed, roll back prior groups.
                $renewed = lyf_stock_lock_renew($g, $owner);
                if ($renewed === false) {
                    error_log(sprintf('[lyf-stock] reserve lock LOST during cleanup group=%d; not writing snapshot, failing closed', (int)$g[0]));
                    lyf_stock_lock_release($g, $owner); $owner = null;
                    $rollback(); return false;
                }
                $owner = $renewed;
                if ((!isset($e['expires']) || $e['expires'] < $now) && !lyf_stock_res_protected($tok, $e)) { unset($res[$tok]); continue; }
                if ($tok !== $key) $others += (int)$e['qty'];
            }
            // Fence both write paths below: protected() on the last
            // entry may itself have crossed the stale window.
            $renewed = lyf_stock_lock_renew($g, $owner);
            if ($renewed === false) {
                error_log(sprintf('[lyf-stock] reserve lock LOST before write group=%d; not writing snapshot, failing closed', (int)$g[0]));
                lyf_stock_lock_release($g, $owner); $owner = null;
                $rollback(); return false;
            }
            $owner = $renewed;
            if ($qty > $shared - $others) {
                update_option(lyf_stock_res_key($g), $res, false);
                lyf_stock_lock_release($g, $owner); $owner = null;
                $rollback();
                return false;
            }
            $version = ($prev !== null && isset($prev['version']) ? (int)$prev['version'] : 0) + 1;
            $res[$key] = array(
                'qty' => $qty, 'expires' => $now + 900, 'order_id' => 0,
                'owner' => (string)$token, 'fingerprint' => $fingerprint,
                'version' => $version,
                'created' => ($prev !== null && isset($prev['created'])) ? (int)$prev['created'] : $now,
                'claimed_at' => $mode === 'claim' ? $now
                    : (isset($prev['claimed_at']) ? (int)$prev['claimed_at'] : 0),
                'claim_id' => $mode === 'claim' ? $claim_id
                    : (isset($prev['claim_id']) ? (string)$prev['claim_id'] : ''),
            );
            // Current group joins rollback BEFORE verification (GPT
            // bd41a5b P2-2): if the write landed but read-back failed,
            // the entry must be rolled back too, not linger 15 min.
            // Version CAS in rollback makes this safe when the write
            // never landed (entry still at prev version / absent).
            $done[] = array('g' => $g, 'prev' => $prev, 'version' => $version);
            if (!lyf_stock_res_save_verified($g, $res, $key, $qty, $now + 900, 0)) {
                lyf_stock_lock_release($g, $owner); $owner = null;
                $rollback(); return false; // write failed: fail closed
            }
        } finally { if ($owner) lyf_stock_lock_release($g, $owner); }
    }
    $GLOBALS['lyf_res_attempt_key'] = $key;
    $GLOBALS['lyf_res_attempt_fingerprint'] = $fingerprint;
    $GLOBALS['lyf_res_attempt_created'] = $created;
    $GLOBALS['lyf_res_attempt_bound'] = false;
    if ($mode === 'claim') {
        $GLOBALS['lyf_res_claim_id'] = $claim_id;
        if (empty($GLOBALS['lyf_res_shutdown_registered'])) {
            $GLOBALS['lyf_res_shutdown_registered'] = true;
            register_shutdown_function('lyf_stock_res_shutdown');
        }
    }
    return true;
}

/**
 * Tri-state order lookup (GPT P1-2): 'open' | 'closed' | 'unknown'.
 * 'closed' covers terminal statuses AND a credibly absent order;
 * 'unknown' means the lookup itself failed (exception, WP_Error,
 * malformed object/status, or wc_get_order() === false WITH database
 * error evidence) and must NEVER be treated as absent: cleanup
 * retains the reservation and schedules a retry, because releasing
 * on a transient DB failure oversells a still-open order.
 * Evidence for false: $wpdb->last_error is cleared before the call
 * so any error afterwards was raised by this lookup; if none was
 * recorded, a SELECT 1 probe corroborates the DB is responsive
 * before absence is believed. (Residual risk: a transient query
 * failure whose error WooCommerce cleared internally and which has
 * recovered by probe time still reads as absent.)
 */
function lyf_stock_order_state($order_id){
    global $wpdb;
    $order_id = (int)$order_id;
    if ($order_id <= 0) return 'closed'; // no order to protect
    if (!function_exists('wc_get_order')) return 'unknown';
    $has_wpdb = isset($wpdb) && $wpdb && is_object($wpdb);
    if ($has_wpdb && property_exists($wpdb, 'last_error')) $wpdb->last_error = '';
    try {
        $o = wc_get_order($order_id);
    } catch (Throwable $e) {
        error_log(sprintf('[lyf-stock] order state UNKNOWN order=%d wc_get_order threw %s',
            $order_id, $e->getMessage()));
        return 'unknown';
    }
    $db_error = ($has_wpdb && property_exists($wpdb, 'last_error'))
        ? (string)$wpdb->last_error : '';
    if (is_object($o)) {
        if ((function_exists('is_wp_error') && is_wp_error($o))
            || !method_exists($o, 'get_status')) return 'unknown';
        if (method_exists($o, 'get_id') && (int)$o->get_id() !== $order_id) {
            return 'unknown'; // cache/object mismatch, not this order
        }
        try { $status = $o->get_status(); } catch (Throwable $e) { return 'unknown'; }
        if (!is_string($status)) return 'unknown';
        $status = strtolower(trim($status));
        if (strpos($status, 'wc-') === 0) $status = substr($status, 3);
        if ($status === '') return 'unknown';
        // Open = exists and not in a state that releases the
        // reservation (GPT 6791bc P1-1): pending/on-hold/processing
        // keeps protection however long payment takes; only
        // cancelled/failed/refunded (release hooks), completed
        // (stock already reduced) or trash end it.
        return in_array($status,
            array('cancelled','failed','refunded','completed','trash'), true)
            ? 'closed' : 'open';
    }
    if ($o) return 'unknown'; // truthy non-object: malformed lookup
    // wc_get_order() === false/null: absent, not-an-order, or DB failure.
    if ($db_error !== '') {
        error_log(sprintf('[lyf-stock] order state UNKNOWN order=%d wc_get_order=false db_error=%s',
            $order_id, $db_error));
        return 'unknown';
    }
    if ($has_wpdb && method_exists($wpdb, 'get_var')) {
        if (property_exists($wpdb, 'last_error')) $wpdb->last_error = '';
        try { $probe = $wpdb->get_var('SELECT 1'); }
        catch (Throwable $e) { return 'unknown'; }
        $probe_error = property_exists($wpdb, 'last_error')
            ? (string)$wpdb->last_error : '';
        if ((string)$probe !== '1' || $probe_error !== '') {
            error_log(sprintf('[lyf-stock] order state UNKNOWN order=%d wc_get_order=false db probe failed error=%s',
                $order_id, $probe_error));
            return 'unknown';
        }
    }
    return 'closed'; // absent / not an order, DB demonstrably responsive
}
/** Bool wrapper: unknown fails closed (treated as open/protected). */
function lyf_stock_order_is_open($order_id){
    return lyf_stock_order_state($order_id) !== 'closed';
}
/** Schedule the reservation sweep retry (deduped while one is queued). */
function lyf_stock_schedule_sweep_retry($delay = 300){
    if (function_exists('wp_schedule_single_event')
        && (!function_exists('wp_next_scheduled')
            || !wp_next_scheduled('lyf_stock_sweep_retry'))) {
        wp_schedule_single_event(time() + (int)$delay, 'lyf_stock_sweep_retry');
    }
}
function lyf_stock_meta_tokens($order_id){
    // _lyf_res_bind_pending holds one token (legacy) or a JSON list
    // (multi-candidate compensation, GPT 6791bc P1-1).
    if (!function_exists('wc_get_order')) return array();
    $o = wc_get_order((int)$order_id);
    if (!$o || !method_exists($o,'get_meta')) return array();
    $raw = (string)$o->get_meta('_lyf_res_bind_pending');
    if ($raw === '') return array();
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) return array_values(array_filter(array_map('strval',$decoded)));
    return array($raw);
}
function lyf_stock_bind_pending($token=null){
    if (function_exists('wp_cache_delete')) wp_cache_delete('lyf_stock_bind_pending','options');
    $v=get_option('lyf_stock_bind_pending',array()); if(!is_array($v)) $v=array();
    $now=time(); foreach($v as $t=>$e){
        // Never auto-expire compensation for an OPEN order (P1-1):
        // 'until' is a retry cadence, not a protection deadline.
        // UNKNOWN order state (P1-2, DB failure vs absent) likewise
        // retains the record and queues a sweep retry; only a
        // credibly closed/absent order lets the record expire.
        if (!isset($e['until'])||$e['until']<$now){
            $state=lyf_stock_order_state(isset($e['order_id'])?(int)$e['order_id']:0);
            if ($state==='closed') unset($v[$t]);
            elseif ($state==='unknown') lyf_stock_schedule_sweep_retry();
        }
    }
    return $token===null ? $v : isset($v[$token]);
}
/**
 * Registry lock (GPT 261f06e P1): lyf_stock_bind_pending is a global
 * option; unlocked read-modify-write lets concurrent orders overwrite
 * each other's compensation records. All registry mutations go through
 * this add_option claim lock (stale takeover via conditional delete,
 * same pattern as the per-group lock).
 */
function lyf_stock_registry_lock_acquire($wait_seconds=5){
    global $wpdb;
    $key='lyf_stock_bind_pending_lock';
    $owner=bin2hex(random_bytes(8)).'|'.time();
    $deadline=microtime(true)+max(0,(float)$wait_seconds);
    while(true){
        if(add_option($key,$owner,'','no')) return $owner;
        if(function_exists('wp_cache_delete')) wp_cache_delete($key,'options');
        $cur=(string)get_option($key,'');
        $parts=explode('|',$cur); $ts=isset($parts[1])?(int)$parts[1]:0;
        if($cur!=='' && (!$ts || time()-$ts>30) && isset($wpdb) && $wpdb){
            $n=$wpdb->delete($wpdb->options,array('option_name'=>$key,'option_value'=>$cur));
            if($n===1 && function_exists('wp_cache_delete')) wp_cache_delete($key,'options');
            if($n===1) continue;
        }
        if(microtime(true)>=$deadline) return null;
        usleep(50000);
    }
}
function lyf_stock_registry_lock_release($owner){
    global $wpdb;
    if(!$owner || !isset($wpdb) || !$wpdb) return;
    $n=$wpdb->delete($wpdb->options,array('option_name'=>'lyf_stock_bind_pending_lock','option_value'=>$owner));
    if($n && function_exists('wp_cache_delete')) wp_cache_delete('lyf_stock_bind_pending_lock','options');
}
/**
 * Renew the registry lock (GPT 8a659d P2-1): same fencing as the
 * per-group lock. Conditional update of the exact owner value
 * refreshes the timestamp so a slow-but-alive registry mutation is
 * never stale-taken-over at 30s. Returns the (possibly new) owner
 * value, or false if the lock is no longer ours -- caller must
 * stop writing and let the retry path re-apply the mutation.
 */
function lyf_stock_registry_lock_renew($owner){
    global $wpdb;
    if(!$owner || !isset($wpdb) || !$wpdb || !method_exists($wpdb,'update')) return false;
    $parts=explode('|',(string)$owner);
    $new=$parts[0].'|'.time();
    if($new===$owner){
        if(function_exists('wp_cache_delete')) wp_cache_delete('lyf_stock_bind_pending_lock','options');
        return (string)get_option('lyf_stock_bind_pending_lock','')===(string)$owner
            ? $owner : false;
    }
    $n=$wpdb->update($wpdb->options,
        array('option_value'=>$new),
        array('option_name'=>'lyf_stock_bind_pending_lock','option_value'=>$owner));
    if($n===1 || $n===true){
        if(function_exists('wp_cache_delete')) wp_cache_delete('lyf_stock_bind_pending_lock','options');
        return $new;
    }
    return false;
}
/** Locked registry mutation: $fn(array $v) returns new array. Verified by read-back. */
function lyf_stock_registry_update($fn){
    $owner=lyf_stock_registry_lock_acquire(5);
    if($owner===null){ error_log('[lyf-stock] bind registry lock failed; mutation NOT applied'); return false; }
    try{
        $v=lyf_stock_bind_pending();
        $v=call_user_func($fn,$v);
        // Fencing (GPT 8a659d P2-1): renew + verify ownership
        // immediately before the write. A large registry / slow DB
        // can exceed the 30s stale window during read+$fn; if the
        // lock was taken over, do NOT write over the new owner's
        // registry -- report failure so callers retain protection
        // and schedule a retry.
        $renewed=lyf_stock_registry_lock_renew($owner);
        if($renewed===false){
            error_log('[lyf-stock] bind registry lock LOST before write; mutation NOT applied, retry required');
            $owner=null; return false;
        }
        $owner=$renewed;
        update_option('lyf_stock_bind_pending',$v,false);
        $back=lyf_stock_bind_pending();
        // Verify the complete registry payload, not just token names:
        // a stale entry with the same token but old order_id/until is NOT
        // a successful write. Sort top-level keys for stable comparison.
        $expected=$v; $actual=$back;
        ksort($expected); ksort($actual);
        if($expected!==$actual){ error_log('[lyf-stock] bind registry read-back mismatch'); return false; }
        return true;
    } finally { lyf_stock_registry_lock_release($owner); }
}
// GPT 8e483a2 #8: a reservation is protected from expiry if the registry
// says so OR its bound order still carries the compensation token meta
// (registry write may have failed). Sweep/reserve must check both.
function lyf_stock_res_protected($tok, $e) {
    if (lyf_stock_bind_pending($tok)) return true;
    $oid = isset($e['order_id']) ? (int)$e['order_id'] : 0;
    if ($oid > 0) {
        // Bound/compensated entry for an open order never expires
        // (GPT 6791bc P1-1), even past its 2h 'expires' stamp.
        // UNKNOWN (P1-2) is protected too: a DB failure must not
        // release a possibly-open order's reservation; retry later.
        $state = lyf_stock_order_state($oid);
        if ($state === 'open') return true;
        if ($state === 'unknown') {
            lyf_stock_schedule_sweep_retry();
            return true;
        }
        if (in_array((string)$tok, lyf_stock_meta_tokens($oid), true)) return true;
    }
    return false;
}
function lyf_stock_bind_compensate($order_id,$token,$mismatch=false){
    // GPT 44c7219 #4: compensation counts as protection ONLY when a
    // mechanism is read-back verified. Registry, order meta and every
    // group reservation extension are each verified; any failure is
    // logged, shortens the retry to 60s, and never reported as success.
    // Order-level compensation record (GPT 6791bc P1-1): registry
    // token=>order (+mismatch flag) is the durable association when
    // fingerprint matching cannot bind; retry renews it while the
    // order is open and releases it on cancel/fail/refund.
    $registry_ok=lyf_stock_registry_update(function($v) use ($order_id,$token,$mismatch){
        $v[$token]=array('order_id'=>(int)$order_id,'until'=>time()+7200,
            'mismatch'=>$mismatch?1:0); return $v;
    });
    $meta_ok=false;
    if(function_exists('wc_get_order')){
        $o=wc_get_order($order_id);
        if($o){
            $tokens=lyf_stock_meta_tokens($order_id);
            if(!in_array((string)$token,$tokens,true)) $tokens[]=(string)$token;
            $o->update_meta_data('_lyf_res_bind_pending',
                count($tokens)===1 ? $tokens[0] : json_encode($tokens)); $o->save();
            $meta_ok=in_array((string)$token,lyf_stock_meta_tokens($order_id),true); }
    }
    $groups_ok=true; $held=false;
    foreach(lyf_stock_groups() as $g){
        $owner=lyf_stock_lock_acquire($g,5);
        if($owner===null){ $groups_ok=false;
            error_log(sprintf('[lyf-stock] bind compensate group=%d lock FAILED order=%d',(int)$g[0],(int)$order_id)); continue; }
        try{
            $res=lyf_stock_res_load($g);
            if(isset($res[$token]) && !empty($res[$token]['order_id'])
                && (int)$res[$token]['order_id']!==(int)$order_id){
                // Attempt already bound to a different order (GPT
                // aa86352 P1-2): never steal it; protection for THIS
                // order is not verified by this entry.
                $groups_ok=false;
                error_log(sprintf('[lyf-stock] bind compensate group=%d attempt bound to order=%d, NOT stealing for order=%d',(int)$g[0],(int)$res[$token]['order_id'],(int)$order_id));
            } elseif(isset($res[$token])){
                $held=true;
                $res[$token]['order_id']=(int)$order_id;
                $res[$token]['expires']=time()+7200;
                if(!lyf_stock_res_save_verified($g,$res,$token,(int)$res[$token]['qty'],$res[$token]['expires'],(int)$order_id)){
                    $groups_ok=false;
                    error_log(sprintf('[lyf-stock] bind compensate group=%d extension NOT verified order=%d',(int)$g[0],(int)$order_id));
                }
            }
        } finally { lyf_stock_lock_release($g,$owner); }
    }
    // Protected iff registry verified, or (meta verified AND every held
    // reservation extension verified). Sweep also honours order meta.
    $protected=$registry_ok || ($meta_ok && $groups_ok);
    $delay=($protected && $groups_ok)?300:60; // any group write unverified: retry fast (6791bc P1-1)
    if(function_exists('wp_schedule_single_event')){
        $next=wp_next_scheduled('lyf_stock_bind_retry',array((int)$order_id,$token));
        if(!$next) wp_schedule_single_event(time()+$delay,'lyf_stock_bind_retry',array((int)$order_id,$token));
        elseif(!$protected && $next>time()+120){
            wp_unschedule_event($next,'lyf_stock_bind_retry',array((int)$order_id,$token));
            wp_schedule_single_event(time()+60,'lyf_stock_bind_retry',array((int)$order_id,$token));
        }
    }
    error_log(sprintf('[lyf-stock] bind compensate order=%d held=%s registry=%s meta=%s groups=%s protected=%s retry=%ds',
        (int)$order_id,$held?'yes':'no',$registry_ok?'ok':'FAILED',$meta_ok?'ok':'FAILED',
        $groups_ok?'ok':'FAILED',$protected?'yes':'NO',$delay));
    return $protected;
}
/** Clear pending for a token (locked) + order meta. Only after verified bind/release. */
function lyf_stock_bind_pending_clear($order_id,$token){
    $ok=lyf_stock_registry_update(function($v) use ($token){ unset($v[$token]); return $v; });
    if($ok && function_exists('wc_get_order')){ $o=wc_get_order($order_id);
        $tokens=array_values(array_diff(lyf_stock_meta_tokens($order_id),array((string)$token)));
        if($o){ if($tokens) $o->update_meta_data('_lyf_res_bind_pending',
                count($tokens)===1 ? $tokens[0] : json_encode($tokens));
            else $o->delete_meta_data('_lyf_res_bind_pending'); $o->save();
            if(in_array((string)$token,lyf_stock_meta_tokens($order_id),true)){
                error_log(sprintf('[lyf-stock] bind pending meta delete NOT verified order=%d',(int)$order_id)); return false; } } }
    return $ok;
}
add_action('lyf_stock_bind_retry',function($order_id,$token){
    // Order-state gate (GPT 261f06e P1): cancelled/failed orders must
    // RELEASE the reservation, not keep extending its protection.
    $status=null;
    if(function_exists('wc_get_order')){ $o=wc_get_order($order_id); if($o && method_exists($o,'get_status')) $status=$o->get_status(); }
    // Tri-state gate (GPT P1-2): UNKNOWN (DB failure) must neither
    // bind nor clear -- retain compensation and retry. Credibly
    // ABSENT (closed with no status) releases like a cancellation
    // instead of binding a reservation to a nonexistent order.
    $order_state=lyf_stock_order_state($order_id);
    if($order_state==='unknown' || ($order_state==='closed' && $status===null)){
        if($order_state==='closed'){
            $released=lyf_stock_res_release_order($order_id);
            $cleared=$released && lyf_stock_bind_pending_clear($order_id,$token);
            if($cleared){
                error_log(sprintf('[lyf-stock] bind retry order=%d absent: reservation released and pending cleared',(int)$order_id));
                return;
            }
        }
        lyf_stock_registry_update(function($v) use ($order_id,$token){
            $prev=isset($v[$token])?$v[$token]:array();
            $v[$token]=array('order_id'=>(int)$order_id,'until'=>time()+7200,
                'mismatch'=>!empty($prev['mismatch'])?1:0); return $v;
        });
        if(function_exists('wp_schedule_single_event') && !wp_next_scheduled('lyf_stock_bind_retry',array((int)$order_id,$token)))
            wp_schedule_single_event(time()+300,'lyf_stock_bind_retry',array((int)$order_id,$token));
        error_log(sprintf('[lyf-stock] bind retry order=%d state=%s: protection retained, retry scheduled',(int)$order_id,$order_state));
        return;
    }
    if($status==='completed'){
        // Completed terminal state (GPT 8a659d P2-2): normally
        // woocommerce_reduce_order_stock already released the
        // reservation. If a residual reservation remains, release
        // it ONLY when stock reduction is confirmed
        // (_order_stock_reduced=yes); otherwise the sale may not
        // be reflected in shared stock yet -- never blind-release,
        // keep compensation protection and retry for manual/auto
        // reconciliation.
        $reduced=null;
        if(function_exists('wc_get_order')){ $o=wc_get_order($order_id);
            if($o && method_exists($o,'get_meta')) $reduced=(string)$o->get_meta('_order_stock_reduced'); }
        if($reduced==='yes'){
            $released=lyf_stock_res_release_order($order_id);
            $cleared=$released && lyf_stock_bind_pending_clear($order_id,$token);
            if($cleared){
                error_log(sprintf('[lyf-stock] bind retry order=%d status=completed stock_reduced=yes: residual reservation released and pending cleared',(int)$order_id));
                return;
            }
            error_log(sprintf('[lyf-stock] bind retry order=%d status=completed stock_reduced=yes: release/clear not verified; retry retained',(int)$order_id));
        } else {
            error_log(sprintf('[lyf-stock] bind retry order=%d status=completed stock_reduced=%s: NOT blind-releasing; protection retained for reconciliation',(int)$order_id,$reduced===null||$reduced===''?'unknown':$reduced));
        }
        lyf_stock_registry_update(function($v) use ($order_id,$token){
            $prev=isset($v[$token])?$v[$token]:array();
            $v[$token]=array('order_id'=>(int)$order_id,'until'=>time()+7200,
                'mismatch'=>!empty($prev['mismatch'])?1:0); return $v;
        });
        if(function_exists('wp_schedule_single_event') && !wp_next_scheduled('lyf_stock_bind_retry',array((int)$order_id,$token)))
            wp_schedule_single_event(time()+300,'lyf_stock_bind_retry',array((int)$order_id,$token));
        return;
    }
    if(in_array($status,array('cancelled','failed','refunded'),true)){
        $released=lyf_stock_res_release_order($order_id);
        $cleared=$released && lyf_stock_bind_pending_clear($order_id,$token);
        if($cleared){
            error_log(sprintf('[lyf-stock] bind retry order=%d status=%s: reservation released and pending cleared',(int)$order_id,$status));
            return;
        }
        // Never report success or drop protection when release/registry
        // cleanup could not be verified. Keep the compensation alive.
        lyf_stock_registry_update(function($v) use ($order_id,$token){
            $prev=isset($v[$token])?$v[$token]:array();
            $v[$token]=array('order_id'=>(int)$order_id,'until'=>time()+7200,
                'mismatch'=>!empty($prev['mismatch'])?1:0); return $v;
        });
        if(function_exists('wp_schedule_single_event') && !wp_next_scheduled('lyf_stock_bind_retry',array((int)$order_id,$token)))
            wp_schedule_single_event(time()+300,'lyf_stock_bind_retry',array((int)$order_id,$token));
        error_log(sprintf('[lyf-stock] bind retry order=%d status=%s: release/clear not verified; retry retained',(int)$order_id,$status));
        return;
    }
    // Fingerprint-mismatch compensation (GPT 6791bc P1-1): while the
    // order's items still do not match this attempt, do NOT bind/clear;
    // renew protection across ALL groups (verified) + registry and
    // reschedule. Open orders keep protection indefinitely; the
    // terminal-status branch above releases on cancel/fail/refund.
    $reg = lyf_stock_bind_pending();
    if (!empty($reg[$token]['mismatch'])) {
        $order_fp = lyf_stock_order_fingerprint($order_id);
        $attempt_fp = null;
        foreach (lyf_stock_groups() as $g) {
            $res = lyf_stock_res_load($g);
            if (isset($res[$token]['fingerprint']) && $res[$token]['fingerprint'] !== '') {
                $attempt_fp = $res[$token]['fingerprint']; break;
            }
        }
        if ($order_fp === null || $attempt_fp === null || $order_fp !== $attempt_fp) {
            $ok = lyf_stock_bind_compensate($order_id, $token, true);
            error_log(sprintf('[lyf-stock] bind retry order=%d mismatch compensation renewed protected=%s; pending retained',
                (int)$order_id, $ok ? 'yes' : 'NO'));
            return;
        }
        // Fingerprint now matches: fall through to normal binding.
    }
    // Bind every group that holds this token's reservation. Pending is
    // cleared ONLY when every such group is bound AND read-back verified
    // (order_id + expires). Any lock/write/verify failure retains
    // pending (extended) and reschedules -- never cleared early.
    $all_ok=true;
    foreach(lyf_stock_groups() as $g){
        $group_ok=false;
        for($attempt=0;$attempt<3 && !$group_ok;$attempt++){
            $owner=lyf_stock_lock_acquire($g,5);
            if($owner===null){ usleep(200000); continue; }
            try{
                $res=lyf_stock_res_load($g);
                if(!isset($res[$token])){ $group_ok=true; break; } // nothing held here
                if(!empty($res[$token]['order_id'])
                    && (int)$res[$token]['order_id']!==(int)$order_id){
                    error_log(sprintf('[lyf-stock] bind retry group=%d attempt bound to order=%d, NOT stealing for order=%d',(int)$g[0],(int)$res[$token]['order_id'],(int)$order_id));
                    break; // group_ok stays false; pending retained
                }
                $qty=(int)$res[$token]['qty']; $expires=time()+7200;
                $res[$token]['order_id']=(int)$order_id;
                $res[$token]['expires']=$expires;
                if(lyf_stock_res_save_verified($g,$res,$token,$qty,$expires,(int)$order_id)){
                    $check=lyf_stock_res_load($g);
                    $group_ok=isset($check[$token])
                        && (int)$check[$token]['order_id']===(int)$order_id
                        && (int)$check[$token]['expires']===$expires;
                }
            } finally { lyf_stock_lock_release($g,$owner); }
            if(!$group_ok) usleep(200000);
        }
        if(!$group_ok){ $all_ok=false;
            error_log(sprintf('[lyf-stock] bind retry group=%d order=%d FAILED; pending retained',(int)$g[0],(int)$order_id)); }
    }
    if($all_ok && lyf_stock_bind_pending_clear($order_id,$token)){
        error_log(sprintf('[lyf-stock] bind retry order=%d all groups bound+verified; pending cleared',(int)$order_id));
    } else {
        // This also covers a failed pending-registry clear after all group
        // binds succeeded. Retain/extend protection and schedule another
        // attempt; never log "pending cleared" unless read-back succeeded.
        lyf_stock_registry_update(function($v) use ($order_id,$token){
            $prev=isset($v[$token])?$v[$token]:array();
            $v[$token]=array('order_id'=>(int)$order_id,'until'=>time()+7200,
                'mismatch'=>!empty($prev['mismatch'])?1:0); return $v;
        });
        if(function_exists('wp_schedule_single_event') && !wp_next_scheduled('lyf_stock_bind_retry',array((int)$order_id,$token)))
            wp_schedule_single_event(time()+300,'lyf_stock_bind_retry',array((int)$order_id,$token));
        error_log(sprintf('[lyf-stock] bind retry order=%d bind/clear not fully verified; pending retained and retry scheduled',(int)$order_id));
    }
},10,2);
/**
 * Exact PayPal-order <-> reservation-attempt association (GPT
 * bd41a5b P1-1). At PPCP create, the guard reserves a per-attempt
 * entry and the create RESPONSE (same request) carries the PayPal
 * order id; lyf-paypal-usd records id -> attempt here. WC order
 * creation later binds THAT attempt. Fingerprint matching against
 * the WC order's actual items is the second line: an attempt whose
 * quantities differ from the order is never bound to it.
 */
function lyf_stock_res_current_attempt() {
    return !empty($GLOBALS['lyf_res_attempt_key'])
        ? $GLOBALS['lyf_res_attempt_key'] : null;
}
function lyf_stock_pp_attempts_update($fn) {
    $owner = lyf_stock_registry_lock_acquire(5);
    if ($owner === null) { error_log('[lyf-stock] pp-attempt registry lock failed'); return false; }
    try {
        if (function_exists('wp_cache_delete')) wp_cache_delete('lyf_stock_pp_attempts', 'options');
        $v = get_option('lyf_stock_pp_attempts', array());
        if (!is_array($v)) $v = array();
        $now = time();
        foreach ($v as $k => $e) if (!isset($e['expires']) || $e['expires'] < $now) unset($v[$k]);
        $v = call_user_func($fn, $v);
        // Same registry-lock fencing as lyf_stock_registry_update
        // (GPT 8a659d P2-1): never write under a taken-over lock.
        $renewed = lyf_stock_registry_lock_renew($owner);
        if ($renewed === false) {
            error_log('[lyf-stock] pp-attempt registry lock LOST before write; mutation NOT applied');
            $owner = null; return false;
        }
        $owner = $renewed;
        update_option('lyf_stock_pp_attempts', $v, false);
        if (function_exists('wp_cache_delete')) wp_cache_delete('lyf_stock_pp_attempts', 'options');
        $back = get_option('lyf_stock_pp_attempts', array());
        $a = $v; $b = is_array($back) ? $back : array(); ksort($a); ksort($b);
        return $a === $b;
    } finally { lyf_stock_registry_lock_release($owner); }
}
function lyf_stock_res_note_paypal_order($paypal_order_id) {
    $key = lyf_stock_res_current_attempt();
    if (!$key || !$paypal_order_id) return false;
    return lyf_stock_pp_attempts_update(function($v) use ($paypal_order_id, $key) {
        $v[(string)$paypal_order_id] = array(
            'key' => $key,
            'token' => lyf_stock_res_token(),
            'fingerprint' => isset($GLOBALS['lyf_res_attempt_fingerprint'])
                ? $GLOBALS['lyf_res_attempt_fingerprint'] : '',
            'expires' => time() + 7200);
        return $v;
    });
}
function lyf_stock_res_attempt_for_paypal($paypal_order_id) {
    if (!$paypal_order_id) return null;
    if (function_exists('wp_cache_delete')) wp_cache_delete('lyf_stock_pp_attempts', 'options');
    $v = get_option('lyf_stock_pp_attempts', array());
    if (!is_array($v) || !isset($v[(string)$paypal_order_id])) return null;
    $e = $v[(string)$paypal_order_id];
    if (!isset($e['expires']) || $e['expires'] < time()) return null;
    return isset($e['key']) ? $e['key'] : null;
}
function lyf_stock_res_forget_paypal($paypal_order_id) {
    if (!$paypal_order_id) return;
    lyf_stock_pp_attempts_update(function($v) use ($paypal_order_id) {
        unset($v[(string)$paypal_order_id]); return $v;
    });
}
/** Group-quantity fingerprint of a WC order's items, or null if the
 * order has no grouped items / items unavailable. */
function lyf_stock_order_fingerprint($order_id) {
    if (!function_exists('wc_get_order')) return null;
    $order = wc_get_order($order_id);
    if (!$order || !method_exists($order, 'get_items')) return null;
    $sums = array();
    foreach ((array)$order->get_items() as $item) {
        $pid = is_object($item) && method_exists($item, 'get_product_id')
            ? (int)$item->get_product_id() : (int)($item['product_id'] ?? 0);
        $vid = is_object($item) && method_exists($item, 'get_variation_id')
            ? (int)$item->get_variation_id() : (int)($item['variation_id'] ?? 0);
        $qty = is_object($item) && method_exists($item, 'get_quantity')
            ? (int)$item->get_quantity() : (int)($item['quantity'] ?? 0);
        $eff = ($vid && lyf_stock_group_for($vid)) ? $vid : $pid;
        $g = $eff ? lyf_stock_group_for($eff) : null;
        if (!$g || $qty <= 0) continue;
        $sums[$g[0]] = (isset($sums[$g[0]]) ? $sums[$g[0]] : 0) + $qty;
    }
    return $sums ? lyf_stock_res_fingerprint($sums) : null;
}
function lyf_stock_order_paypal_id($order_id) {
    if (!function_exists('wc_get_order')) return '';
    $order = wc_get_order($order_id);
    if (!$order || !method_exists($order, 'get_meta')) return '';
    foreach (array('_ppcp_paypal_order_id', '_paypal_order_id',
                   '_ppcp_order_id', 'ppcp_paypal_order_id') as $k) {
        $v = (string)$order->get_meta($k);
        if ($v !== '') return $v;
    }
    return '';
}
function lyf_stock_res_bind_order($order_id, $paypal_order_id = null) {
    // Bind THIS checkout attempt's reservation (GPT aa86352 P1-2):
    // the attempt key reserved in this request, or -- when order
    // creation is a later request (Express approval) -- the oldest
    // unbound attempt owned by this session token, claimed atomically
    // under each group lock. An entry already bound to a DIFFERENT
    // order is never overwritten; that order keeps its reservation
    // and this one goes to compensation + manual-review logging.
    $token = lyf_stock_res_token();
    if ($paypal_order_id === null) $paypal_order_id = lyf_stock_order_paypal_id($order_id);
    $order_fp = lyf_stock_order_fingerprint($order_id);
    // 1) Exact: PayPal order id recorded at create time.
    // 2) This request's attempt (classic checkout).
    // 3) Fingerprint match vs the order's actual items (reverse
    //    authorisation order: tab B qty2 finishing before tab A
    //    qty1 binds the qty2 attempt, never the oldest).
    // No match among differing candidates: bind NOTHING, extend all
    // candidates as protection and log for manual review -- guessing
    // by creation time was the P1.
    $key = lyf_stock_res_attempt_for_paypal($paypal_order_id);
    if ($key === null && !empty($GLOBALS['lyf_res_attempt_key'])) {
        $key = $GLOBALS['lyf_res_attempt_key'];
    }
    if ($key === null) {
        $candidates = array(); // key => fingerprint
        foreach (lyf_stock_groups() as $g) {
            foreach (lyf_stock_res_load($g) as $k => $e) {
                if (lyf_stock_res_owner($k, $e) !== (string)$token) continue;
                if (!empty($e['order_id'])) continue;
                if (!isset($candidates[$k])) {
                    $candidates[$k] = isset($e['fingerprint']) ? $e['fingerprint'] : '';
                }
            }
        }
        if (count($candidates) === 1) {
            $key = array_key_first($candidates);
        } elseif ($candidates) {
            $matches = array();
            foreach ($candidates as $k => $fp) {
                if ($order_fp !== null && $fp === $order_fp) $matches[] = $k;
            }
            if ($matches) {
                // Identical quantities: any match protects equally.
                $key = $matches[0];
            } else {
                error_log(sprintf('[lyf-stock] bind_order order=%d: %d unbound attempts, none matches order fingerprint; order-level compensation for ALL candidates/groups, NOT guessing',
                    (int)$order_id, count($candidates)));
                // GPT 6791bc P1-1: compensation record per candidate
                // (registry+meta, every group extended+verified,
                // retry renews while order open). Conservative
                // undersell until manual review / terminal status.
                foreach (array_keys($candidates) as $ck) {
                    lyf_stock_bind_compensate($order_id, $ck, true);
                }
                $GLOBALS['lyf_res_attempt_bound'] = true;
                lyf_stock_res_token_rotate();
                return;
            }
        } else {
            $key = $token; // legacy token-keyed entry
        }
    }
    // Exact/this-request key must still match the order's quantities
    // when both fingerprints are known; a mismatch means the cart
    // changed after create -- protect, do not mis-bind.
    if ($order_fp !== null && $key !== $token) {
        $mismatch = false;
        foreach (lyf_stock_groups() as $g) {
            $res = lyf_stock_res_load($g);
            if (isset($res[$key]) && isset($res[$key]['fingerprint'])
                && $res[$key]['fingerprint'] !== '' && $res[$key]['fingerprint'] !== $order_fp) {
                $mismatch = true; break;
            }
        }
        if ($mismatch) {
            // GPT 6791bc P1-1: extend/verify EVERY group holding the
            // attempt (old code stopped at the first group) and record
            // order-level compensation; retry renews while open.
            error_log(sprintf('[lyf-stock] bind_order order=%d attempt fingerprint mismatch; compensating all groups, NOT binding',
                (int)$order_id));
            lyf_stock_bind_compensate($order_id, $key, true);
            $GLOBALS['lyf_res_attempt_bound'] = true;
            lyf_stock_res_token_rotate();
            return;
        }
    }
    foreach (lyf_stock_groups() as $g) {
        $bound = false;
        for ($attempt = 0; $attempt < 3 && !$bound; $attempt++) {
            $owner = lyf_stock_lock_acquire($g, 5);
            if ($owner === null) { usleep(200000); continue; } // retry, never silent-skip
            try {
                $res = lyf_stock_res_load($g);
                if (!isset($res[$key])) { $bound = true; break; } // nothing to bind
                $existing = isset($res[$key]['order_id']) ? (int)$res[$key]['order_id'] : 0;
                if ($existing === (int)$order_id) { $bound = true; break; }
                if ($existing > 0) {
                    error_log(sprintf('[lyf-stock] bind_order group=%d attempt already bound to order=%d, NOT stealing for order=%d',
                        (int)$g[0], $existing, (int)$order_id));
                    break; // bound stays false -> compensation below
                }
                $qty = (int)$res[$key]['qty'];
                $expires = time() + 7200;
                $res[$key]['order_id'] = (int)$order_id;
                $res[$key]['expires'] = $expires;
                $res[$key]['claimed_at'] = 0;
                $res[$key]['claim_id'] = '';
                $res[$key]['version'] = (isset($res[$key]['version']) ? (int)$res[$key]['version'] : 0) + 1;
                // Verified write: read back key/qty/expires/order_id.
                if (lyf_stock_res_save_verified($g, $res, $key, $qty, $expires, (int)$order_id)) {
                    $check = lyf_stock_res_load($g);
                    $bound = isset($check[$key])
                        && (int)$check[$key]['order_id'] === (int)$order_id;
                }
            } finally { lyf_stock_lock_release($g, $owner); }
            if (!$bound) usleep(200000);
        }
        if (!$bound) {
            error_log(sprintf('[lyf-stock] bind_order failed group=%d order=%d after retries; compensating', (int)$g[0], (int)$order_id));
            lyf_stock_bind_compensate($order_id, $key); // registry+sweep protection+scheduled retry, never log-only
        }
    }
    // This attempt is consumed; the next checkout starts fresh.
    $GLOBALS['lyf_res_attempt_bound'] = true;
    $GLOBALS['lyf_res_attempt_key'] = null;
    $GLOBALS['lyf_res_attempt_fingerprint'] = null;
    $GLOBALS['lyf_res_attempt_created'] = false;
    $GLOBALS['lyf_res_claim_id'] = null;
    if ($paypal_order_id) lyf_stock_res_forget_paypal($paypal_order_id);
    // Isolate this order's reservation from the session's next checkout.
    lyf_stock_res_token_rotate();
}
function lyf_stock_schedule_release_retry($order_id) {
    if(function_exists('wp_schedule_single_event')
        && !wp_next_scheduled('lyf_stock_res_release_retry',array((int)$order_id))){
        wp_schedule_single_event(time()+300,'lyf_stock_res_release_retry',array((int)$order_id));
    }
}
function lyf_stock_res_release_order($order_id) {
    // Compensation tokens (GPT 629e78f #11): when binding failed, the
    // reservation entry still has order_id=0 and only the registry
    // (token => order) + order meta know it belongs to this order.
    // Releasing by order_id alone left it protected forever; collect
    // those tokens first and release by token as well.
    $tokens = array();
    foreach (lyf_stock_bind_pending() as $tok => $e) {
        if (isset($e['order_id']) && (int)$e['order_id'] === (int)$order_id) $tokens[$tok] = true;
    }
    if (function_exists('wc_get_order')) {
        $o = wc_get_order($order_id);
        if ($o && method_exists($o, 'get_meta')) {
            foreach (lyf_stock_meta_tokens($order_id) as $meta_tok) $tokens[$meta_tok] = true;
        }
    }
    $is_ours = function($tok, $e) use ($order_id, $tokens) {
        if (isset($e['order_id']) && (int)$e['order_id'] > 0
            && (int)$e['order_id'] !== (int)$order_id) return false;
        return (isset($e['order_id']) && (int)$e['order_id'] === (int)$order_id)
            || isset($tokens[$tok]);
    };
    $all_released = true;
    foreach (lyf_stock_groups() as $g) {
        $released = false;
        for ($attempt = 0; $attempt < 3 && !$released; $attempt++) {
            $owner = lyf_stock_lock_acquire($g, 5);
            if ($owner === null) { usleep(200000); continue; }
            try {
                $res = lyf_stock_res_load($g); $changed = false;
                foreach ($res as $tok => $e) {
                    if ($is_ours($tok, $e)) {
                        unset($res[$tok]); $changed = true;
                    }
                }
                if (!$changed) { $released = true; break; }
                update_option(lyf_stock_res_key($g), $res, false);
                if (function_exists('wp_cache_delete')) wp_cache_delete(lyf_stock_res_key($g), 'options');
                $check = lyf_stock_res_load($g); $released = true;
                foreach ($check as $tok => $e) {
                    if ($is_ours($tok, $e)) $released = false;
                }
            } finally { lyf_stock_lock_release($g, $owner); }
            if (!$released) usleep(200000);
        }
        if (!$released) {
            $all_released = false;
            error_log(sprintf('[lyf-stock] release_order failed group=%d order=%d after retries', (int)$g[0], (int)$order_id));
        }
    }
    // Do not drop compensation protection until every group release and
    // registry cleanup has been verified. Bound reservations do not expire
    // in the sweep, so a failed release MUST have its own scheduled retry.
    if ($all_released) {
        $registry_ok = lyf_stock_registry_update(function($v) use ($order_id){
            foreach($v as $t=>$e){ if(isset($e['order_id']) && (int)$e['order_id']===(int)$order_id) unset($v[$t]); }
            return $v;
        });
        if (!$registry_ok) {
            $all_released = false;
            error_log(sprintf('[lyf-stock] release registry cleanup failed order=%d', (int)$order_id));
        }
    }
    if (!$all_released) lyf_stock_schedule_release_retry($order_id);
    return $all_released;
}
add_action('lyf_stock_res_release_retry', function($order_id) {
    lyf_stock_res_release_order($order_id);
}, 10, 1);
add_action('woocommerce_checkout_process', function() {
    if (!lyf_stock_reserve_cart('claim')) {
        $msg = __('Sorry, there is not enough stock available.', 'woocommerce');
        if (function_exists('wc_add_notice')
            && (!function_exists('wc_has_notice') || !wc_has_notice($msg, 'error'))) {
            wc_add_notice($msg, 'error');
        }
    }
}, 15);
add_action('woocommerce_store_api_checkout_update_order_from_request', function($order, $request) {
    if (!lyf_stock_reserve_cart('claim')) {
        $msg = __('Sorry, there is not enough stock available.', 'woocommerce');
        if (class_exists('Automattic\WooCommerce\StoreApi\Exceptions\RouteException')) {
            throw new Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                'lyf_insufficient_stock', $msg, 400);
        }
        throw new Exception($msg);
    }
}, 15, 2);
add_action('woocommerce_checkout_order_created', function($order) {
    if ($order && method_exists($order, 'get_id')) lyf_stock_res_bind_order($order->get_id());
}, 20);
add_action('woocommerce_store_api_checkout_order_processed', function($order) {
    if ($order && method_exists($order, 'get_id')) lyf_stock_res_bind_order($order->get_id());
}, 20);
// Stock actually reduced (or order dead): reservation no longer needed,
// the shared level itself now reflects the sale.
add_action('woocommerce_reduce_order_stock', function($order) {
    if ($order && method_exists($order, 'get_id')) lyf_stock_res_release_order($order->get_id());
}, 20);
foreach (array('woocommerce_order_status_cancelled','woocommerce_order_status_failed','woocommerce_order_status_refunded') as $hook) {
    add_action($hook, function($order_id) { lyf_stock_res_release_order($order_id); }, 20);
}
/**
 * Expiry sweep (GPT P1-3). The old loop held the 30s-stale group lock
 * across a per-entry protected() check (registry + order lookups),
 * then wrote its whole snapshot back unconditionally: a slow sweep
 * could be stale-taken-over mid-loop and its stale snapshot erased
 * reservations the new owner had just written.
 * Now, per group:
 *  - lyf_stock_lock_renew() before EVERY record and before every
 *    write attempt; renew failure stops immediately with NO write
 *    (decided removals are abandoned, retry scheduled) -- fencing.
 *  - Snapshot + per-entry hashes recorded at read time. Write-back
 *    re-reads fresh state and merges: a removal is applied only to
 *    an entry still byte-identical to the snapshot; new entries and
 *    changed entries (e.g. just bound/extended) are always kept and
 *    re-evaluated next round. The merged value is written with a
 *    DB-level CAS (conditional UPDATE on the exact serialized
 *    snapshot just read), so a writer landing between re-read and
 *    write causes a conflict + bounded re-merge, never an overwrite.
 *  - Read-back verification after the CAS: mismatch (silent write
 *    failure or a newer writer) schedules a retry and never
 *    rewrites the stale value. Re-running the sweep is idempotent
 *    (no removals => no write), and one group's failure does not
 *    stop the other groups (partial failure stays partial).
 * Returns true when the group is fully swept, false when deferred
 * to the scheduled retry.
 */
function lyf_stock_res_entry_hash($e) { return md5(serialize($e)); }
/** CAS-write $new over exactly $expected. Returns 'ok'|'conflict'|'error'. */
function lyf_stock_res_cas_write($group, $expected, $new) {
    global $wpdb;
    $key = lyf_stock_res_key($group);
    if (isset($wpdb) && $wpdb && is_object($wpdb) && method_exists($wpdb, 'update')) {
        if (property_exists($wpdb, 'last_error')) $wpdb->last_error = '';
        // WP stores array options as serialize(array); the WHERE on
        // the exact serialized snapshot is the compare-and-swap.
        $n = $wpdb->update($wpdb->options,
            array('option_value' => serialize($new)),
            array('option_name' => $key, 'option_value' => serialize($expected)));
        if (function_exists('wp_cache_delete')) {
            wp_cache_delete($key, 'options');
            wp_cache_delete('alloptions', 'options');
        }
        if ($n === 1 || $n === true) return 'ok';
        $err = property_exists($wpdb, 'last_error') ? (string)$wpdb->last_error : '';
        if ($n === 0 && $err === '') return 'conflict'; // snapshot moved
        error_log(sprintf('[lyf-stock] sweep CAS write error group=%d result=%s db_error=%s',
            (int)$group[0], var_export($n, true), $err));
        return 'error';
    }
    // No $wpdb: hash recheck narrows (cannot eliminate) the race;
    // renew fencing above is then the only guard. Fail closed on
    // any snapshot movement instead of overwriting.
    if (lyf_stock_res_load($group) !== $expected) return 'conflict';
    return update_option($key, $new, false) ? 'ok' : 'error';
}
function lyf_stock_res_sweep_group($g, $now = null) {
    if ($now === null) $now = time();
    // Same per-group lock as reserve: an unlocked read-modify-write
    // here could overwrite a reservation created concurrently.
    $owner = null;
    for ($attempt = 0; $attempt < 3 && $owner === null; $attempt++) {
        $owner = lyf_stock_lock_acquire($g, 5);
        if ($owner === null) usleep(200000);
    }
    if ($owner === null) {
        error_log('lyf stock sweep lock failed group ' . $g[0] . '; scheduling retry');
        lyf_stock_schedule_sweep_retry();
        return false;
    }
    try {
        $snapshot = lyf_stock_res_load($g);
        $remove = array(); // tok => entry hash at decision time
        foreach ($snapshot as $tok => $e) {
            $renewed = lyf_stock_lock_renew($g, $owner);
            if ($renewed === false) {
                error_log(sprintf('[lyf-stock] sweep lock LOST group=%d mid-cleanup; stopping, NO write, retry scheduled', (int)$g[0]));
                lyf_stock_schedule_sweep_retry();
                return false;
            }
            $owner = $renewed;
            if ((!isset($e['expires']) || $e['expires'] < $now)
                && !lyf_stock_res_protected($tok, $e)) {
                $remove[$tok] = lyf_stock_res_entry_hash($e);
            }
        }
        if (!$remove) return true; // idempotent: nothing to write
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $renewed = lyf_stock_lock_renew($g, $owner);
            if ($renewed === false) {
                error_log(sprintf('[lyf-stock] sweep lock LOST group=%d before write; stopping, NO write, retry scheduled', (int)$g[0]));
                lyf_stock_schedule_sweep_retry();
                return false;
            }
            $owner = $renewed;
            $fresh = lyf_stock_res_load($g);
            $merged = $fresh; $kept_changed = false;
            foreach ($remove as $tok => $hash) {
                if (!isset($fresh[$tok])) continue; // already gone
                if (lyf_stock_res_entry_hash($fresh[$tok]) === $hash) {
                    unset($merged[$tok]);
                } else {
                    // Changed since snapshot (bound/extended/claimed
                    // meanwhile): keep it, re-evaluate next round.
                    $kept_changed = true;
                }
            }
            if ($merged === $fresh) {
                if ($kept_changed) lyf_stock_schedule_sweep_retry();
                return !$kept_changed;
            }
            $cas = lyf_stock_res_cas_write($g, $fresh, $merged);
            if ($cas === 'conflict') continue; // re-read + re-merge
            if ($cas === 'error') {
                lyf_stock_schedule_sweep_retry();
                return false;
            }
            $back = lyf_stock_res_load($g);
            if ($back === $merged) {
                if ($kept_changed) lyf_stock_schedule_sweep_retry();
                return !$kept_changed;
            }
            // Read-back mismatch: silent failure or a newer writer
            // landed after our CAS. Either way the stored value is
            // at least as new as ours -- never rewrite over it.
            $still = 0;
            foreach ($remove as $tok => $hash) {
                if (isset($back[$tok])
                    && lyf_stock_res_entry_hash($back[$tok]) === $hash) $still++;
            }
            error_log(sprintf('[lyf-stock] sweep read-back mismatch group=%d removals_still_present=%d; retry scheduled, stored value kept',
                (int)$g[0], $still));
            lyf_stock_schedule_sweep_retry();
            return false;
        }
        error_log(sprintf('[lyf-stock] sweep CAS conflict persisted group=%d after retries; abandoning round, retry scheduled', (int)$g[0]));
        lyf_stock_schedule_sweep_retry();
        return false;
    } finally { lyf_stock_lock_release($g, $owner); }
}
function lyf_stock_res_sweep() {
    $now = time(); $all_ok = true;
    foreach (lyf_stock_groups() as $g) {
        if (!lyf_stock_res_sweep_group($g, $now)) $all_ok = false;
    }
    return $all_ok;
}
// Sweep expired reservations hourly alongside reconcile.
add_action('lyf_stock_reconcile', function() { lyf_stock_res_sweep(); }, 30);

add_action('lyf_stock_sweep_retry', function(){ do_action('lyf_stock_reconcile'); });
add_action('trashed_post', function($id){ if(function_exists('wc_get_order') && wc_get_order($id)) lyf_stock_res_release_order($id); });
add_action('before_delete_post', function($id){ if(function_exists('wc_get_order') && wc_get_order($id)) lyf_stock_res_release_order($id); });
