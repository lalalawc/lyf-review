<?php
/* Plugin Name: LYF PCCC Email Confirm Description: PCCC confirmation email, token link and admin status. */
if (!defined('ABSPATH')) exit;
function lyf_pccc_clear_sess_cookie() {
if (!headers_sent()) setcookie('lyf_pccc_sess', '', ['expires' => time() - 3600, 'path' => '/', 'secure' => function_exists('is_ssl') ? is_ssl() : false, 'httponly' => true, 'samesite' => 'Lax']);
}
function lyf_pccc_is_valid_country_code($country) {
/* P2-2 standalone country validation (store-custom normally owns
   this; its validator is preferred when loaded). Without it, only
   a code WooCommerce itself lists is valid: empty, XX, EU, UK,
   3-letter and unknown codes fail closed, never "non-KR". If the
   WC country list cannot be read, fail closed rather than guess. */
if (function_exists('lyf_is_valid_country_code')) return lyf_is_valid_country_code($country);
$c = strtoupper(trim(sanitize_text_field((string) $country)));
if (!preg_match('/^[A-Z]{2}\z/', $c)) return false;
if (in_array($c, ['XX', 'EU', 'UK', 'UN', 'ZZ', 'AA'], true)) return false;
try {
if (function_exists('WC') && WC() && isset(WC()->countries) && is_object(WC()->countries)
    && method_exists(WC()->countries, 'get_countries')) {
$wc_countries = WC()->countries->get_countries();
return is_array($wc_countries) && isset($wc_countries[$c]);
}
} catch (Throwable $e) {
error_log('lyf-pccc-confirm: WC country list lookup failed: ' . $e->getMessage());
}
return false;
}
function lyf_pccc_otp_rows_remaining($order) {
/* P2-4: every OTP meta row still present on this order object
   (duplicate rows included when the crypto helper is loaded). */
$remaining = [];
if (!$order || !is_a($order, 'WC_Order')) return ['(no-order)'];
foreach (['_billing_customs_auth', '_billing_customs_auth_enc', '_billing_customs_auth_expires'] as $k) {
$values = function_exists('lyf_order_meta_all_values')
? lyf_order_meta_all_values($order, $k)
: (((string) $order->get_meta($k) !== '') ? [(string) $order->get_meta($k)] : []);
if ($values) $remaining[] = $k;
}
return $remaining;
}
function lyf_pccc_verify_otp_purged_after_confirm($order_id) {
/* P2-4: buyer confirmation must purge the customs OTP, and that
   purge is verified by a cache-cleared DB reread -- the deferred
   in-memory delete folded into the confirm save is not proof (a
   save can report success while rows remain, and the crypto
   plugin's confirmed-hook sees the already-deleted in-memory meta
   and does nothing). On residual rows: one immediate verified
   purge attempt, then alert option + error_log + scheduled sweep
   retry. Returns true only when the database shows zero OTP rows.
   Confirmation itself is already persisted by the caller, so a
   false here never un-confirms the buyer; it only keeps the OTP
   purge visibly unfinished until the retry verifies it. */
$order_id = (int) $order_id;
foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
if (function_exists('wp_cache_delete')) wp_cache_delete($order_id, $cache_group);
}
if (function_exists('wc_delete_shop_order_transients')) wc_delete_shop_order_transients($order_id);
$fresh = function_exists('wc_get_order') ? wc_get_order($order_id) : null;
$remaining = $fresh ? lyf_pccc_otp_rows_remaining($fresh) : ['(reread-failed)'];
if ($fresh && !$remaining) return true;
if ($fresh && function_exists('lyf_purge_customs_auth')) {
try {
if (lyf_purge_customs_auth($fresh) === true) {
foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
if (function_exists('wp_cache_delete')) wp_cache_delete($order_id, $cache_group);
}
$recheck = wc_get_order($order_id);
if ($recheck && !lyf_pccc_otp_rows_remaining($recheck)) return true;
$remaining = $recheck ? lyf_pccc_otp_rows_remaining($recheck) : ['(reread-failed)'];
}
} catch (Throwable $e) {
error_log('lyf-pccc-confirm: post-confirm OTP purge threw for order ' . $order_id . ': ' . $e->getMessage());
}
}
error_log('lyf-pccc-confirm: OTP purge after buyer confirmation NOT verified for order '
. $order_id . ' remaining=' . implode(',', $remaining) . '; alert + retry scheduled.');
if (function_exists('update_option')) {
update_option('lyf_otp_confirm_purge_alert', [
'time' => time(), 'order_id' => $order_id,
'reason' => 'otp_purge_unverified_after_confirm',
'remaining' => $remaining], false);
}
if (function_exists('wp_schedule_single_event')
    && !wp_next_scheduled('lyf_purge_expired_customs_auth_continue')) {
wp_schedule_single_event(time() + 60, 'lyf_purge_expired_customs_auth_continue');
}
return false;
}
add_action('woocommerce_checkout_process', function () {
/* Duplicate-error guard (2027-01-01): lyf-store-custom is the single
   classic-checkout PCCC validator (required/format/key-missing). This
   plugin only validates standalone, when store-custom is absent;
   otherwise buyers saw two PCCC errors for one field. */
if (function_exists('lyf_is_valid_pccc')) return;
/* P1-6 (2026-12-31 v2): same country judgment as lyf-store-custom --
   shipping_country only counts when ship_to_different_address is set;
   otherwise the (possibly default/stale) shipping field must not
   mis-block a non-KR order or mask a KR billing address. */
if (function_exists('lyf_get_posted_shipping_country')) {
$sc = lyf_get_posted_shipping_country();
} else {
$bc = isset($_POST['billing_country']) ? strtoupper(trim(sanitize_text_field(wp_unslash($_POST['billing_country'])))) : '';
$ship_diff = !empty($_POST['ship_to_different_address']);
$sc = ($ship_diff && !empty($_POST['shipping_country']))
? strtoupper(trim(sanitize_text_field(wp_unslash($_POST['shipping_country'])))) : $bc;
}
if (!lyf_pccc_is_valid_country_code($sc)) { wc_add_notice('Please select your shipping country. / 배송 국가를 선택해 주세요.', 'error'); return; } // P2-2: empty/invalid/unknown (XX etc.) fail closed
if ($sc !== 'KR') return;
$p = isset($_POST['billing_pccc']) ? strtoupper(trim(sanitize_text_field(wp_unslash($_POST['billing_pccc'])))) : '';
if (!preg_match('/^P[0-9]{12}$/', $p) && !(preg_match('/^[A-Z0-9]{6,20}$/', $p) && preg_match('/[0-9]/', $p))) wc_add_notice("PCCC: P + 12 digits, or passport number. \u{AC1C}\u{C778}\u{D1B5}\u{AD00}\u{ACE0}\u{C720}\u{BD80}\u{D638}", 'error');
elseif (!function_exists('lyf_pccc_key') || lyf_pccc_key() === null) wc_add_notice('PCCC secure storage unavailable. Please try again later.', 'error');
});
function lyf_pccc_send_confirm($order) {
/* Order-level send claim: checkout / Store API / thankyou hooks (and the
   compensation resend) can fire concurrently for the same order. Without
   a claim, two hooks could both read state=failed, generate different
   tokens, both mail, and leave only one hash in the database -- the
   buyer would hold a dead link. add_option is the atomic acquire;
   stale takeover (>300s, e.g. crashed sender) and release use $wpdb
   conditional DELETE matching the exact owner value, so an old sender
   can never delete a new owner's claim. The claim is held for the whole
   read-state -> generate -> persist -> mail -> persist-state chain and
   released in finally on every exit path. A hook that loses the claim
   returns false immediately; the winner's persisted state (sent /
   pending / unknown / failed) governs any later hook. */
if (!$order || !is_a($order, 'WC_Order')) return false;
global $wpdb;
$claim_key = 'lyf_pccc_send_claim_' . $order->get_id();
$claim_val = bin2hex(random_bytes(16)) . '|' . time();
$lyf_claim_cond_delete = function ($key, $val) use ($wpdb) {
$n = $wpdb->delete($wpdb->options, ['option_name' => $key, 'option_value' => $val]);
if ($n) wp_cache_delete($key, 'options');
return $n === 1;
};
$lyf_claim_owned = function () use ($claim_key, $claim_val) {
wp_cache_delete($claim_key, 'options');
return hash_equals((string) get_option($claim_key, ''), $claim_val);
};
if (!add_option($claim_key, $claim_val, '', 'no')) {
wp_cache_delete($claim_key, 'options');
$cur = (string) get_option($claim_key, '');
$parts = explode('|', $cur);
$claim_ts = isset($parts[1]) ? (int) $parts[1] : 0;
if (!($claim_ts && time() - $claim_ts > 300 && $lyf_claim_cond_delete($claim_key, $cur)
      && add_option($claim_key, $claim_val, '', 'no'))) {
return false;
}
}
try {
/* Reread inside the claim: the caller's order object may be stale
   (concurrent hook), so state/hash guards must judge database state. */
foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
wp_cache_delete($order->get_id(), $cache_group);
}
$fresh = wc_get_order($order->get_id());
if (!$fresh) return false;
return lyf_pccc_send_confirm_claimed($fresh, $lyf_claim_owned);
} catch (Throwable $e) {
/* A mail/DB exception must not fatal checkout; persisted state stays
   pending/unknown and keeps protecting any possibly-live link. */
error_log('lyf-pccc-confirm: send exception for order ' . $order->get_id() . ': ' . $e->getMessage());
return false;
} finally {
$lyf_claim_cond_delete($claim_key, $claim_val);
}
}
function lyf_pccc_send_confirm_claimed($order, $claim_owned = null) {
/* Returns true only when the email was sent AND the token hash + sent-at
   marker are verified persisted in the database; false otherwise. The
   token hash is saved and reread-verified BEFORE wp_mail, so a buyer can
   never receive a link whose hash the database does not hold. */
if (!$order || !is_a($order, 'WC_Order')) return false;
$pccc = function_exists('lyf_get_pccc_decrypted') ? strtoupper(trim((string) lyf_get_pccc_decrypted($order))) : '';
if (!preg_match('/^P[0-9]{12}$/', $pccc) && !(preg_match('/^[A-Z0-9]{6,20}$/', $pccc) && preg_match('/[0-9]/', $pccc))) return false; // passport orders confirm too
if ($order->get_meta('_pccc_confirm_email_sent_at')) return false;
if ($order->get_meta('pccc_confirmed') === 'yes') return false;
/* Email send-state machine (_pccc_confirm_email_state), distinguishing:
   pending = hash saved, mail not yet attempted/confirmed (crash before
             or during wp_mail, or sent but sent-at/state persistence
             failed) -> NEVER regenerate, buyer may hold a live link;
   unknown = wp_mail returned false. That does NOT prove non-delivery:
             the mail server may have accepted the message while the
             sender never got confirmation. Treat exactly like pending:
             protect the possibly-delivered link, never regenerate
             while the hash is live. Recovery is hash expiry or the
             explicit compensation/admin resend that clears hash+state;
   failed  = mail provably never attempted (pre-mail save/reread
             failure while still holding the claim) and the stored
             hash is this attempt's own -> safe to regenerate/resend;
   sent    = wp_mail succeeded and state+sent-at persisted+verified.
   Legacy orders with a live hash but no state are treated as pending
   (unknown), preserving the round-20 guard. Only 'failed' (definite
   non-delivery) or an absent/expired hash may generate a fresh token. */
$email_state = (string) $order->get_meta('_pccc_confirm_email_state');
if ($email_state === 'sent') return false;
/* Sent-at persistence boundary: the hash is persisted BEFORE wp_mail, so
   a live (unexpired) hash with no sent-at marker can mean the email was
   already sent but the sent-at save failed. A repeat hook (checkout /
   Store API / thankyou) must never regenerate the token then, or it
   overwrites the hash and kills the link the buyer already received.
   Only an absent or expired hash may generate a fresh token; the
   compensation resend path deletes the hash first, so explicit
   regeneration there still works. */
$existing_hash = (string) $order->get_meta('_pccc_confirm_token_hash');
$existing_exp = (int) $order->get_meta('_pccc_confirm_expires');
if ($existing_hash !== '' && $existing_exp > time() && $email_state !== 'failed') return false;
$email = $order->get_billing_email(); if (!$email) return false;
if ($claim_owned && !$claim_owned()) return false;
/* Persist a send-state transition with save check + cache-cleared
   reread verification, but ONLY while the stored hash is still this
   attempt's hash -- never stamp state onto another attempt's token.
   Returns true only when the database verifiably holds the state. */
$lyf_mark_state = function ($state, $for_hash) use ($order, $claim_owned) {
/* Fencing: a sender that lost the claim (stale takeover during a slow
   save/mail) must not write ANY state -- the new owner governs the order
   now. Skipping the stamp leaves pending/unknown, which keeps protecting
   any possibly-live link; recovery is hash expiry or compensation. */
if ($claim_owned && !$claim_owned()) {
error_log('lyf-pccc-confirm: send claim lost, state ' . $state . ' not written for order ' . $order->get_id());
return false;
}
foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
wp_cache_delete($order->get_id(), $cache_group);
}
$target = wc_get_order($order->get_id());
if (!$target || !hash_equals($for_hash, (string) $target->get_meta('_pccc_confirm_token_hash'))) return false;
$target->update_meta_data('_pccc_confirm_email_state', $state);
if (!$target->save()) {
error_log('lyf-pccc-confirm: email state ' . $state . ' save failed for order ' . $order->get_id());
return false;
}
foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
wp_cache_delete($order->get_id(), $cache_group);
}
$check = wc_get_order($order->get_id());
return $check
&& (string) $check->get_meta('_pccc_confirm_email_state') === $state
&& hash_equals($for_hash, (string) $check->get_meta('_pccc_confirm_token_hash'));
};
$token = wp_generate_password(48, false, false);
$token_hash = hash('sha256', $token);
$order->update_meta_data('_pccc_confirm_token_hash', $token_hash);
$order->update_meta_data("_pccc_confirm_expires", time() + 7 * DAY_IN_SECONDS);
$order->update_meta_data('_pccc_confirm_email_state', 'pending');
if (!$order->get_meta('pccc_confirmed')) $order->update_meta_data('pccc_confirmed', 'no');
if (!$order->get_meta('_pccc_confirmed')) $order->update_meta_data('_pccc_confirmed', 'no');
/* Persist first, mail second: a failed save stops here with no email
   sent, and a cache-cleared reread must see the same hash before the
   link leaves the server. Fencing first: if the claim was lost since
   the guard read, write nothing at all. */
if ($claim_owned && !$claim_owned()) {
error_log('lyf-pccc-confirm: send claim lost before token persist for order ' . $order->get_id() . ', nothing written');
return false;
}
if (!$order->save()) {
error_log('lyf-pccc-confirm: token hash save failed for order ' . $order->get_id() . ', confirmation email not sent');
/* Mail was provably never attempted; if our hash did land despite the
   failed save, mark failed so a later hook may regenerate instead of
   the live-hash guard blocking forever. If the stored hash is not
   ours, mark nothing. */
$lyf_mark_state('failed', $token_hash);
return false;
}
foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
wp_cache_delete($order->get_id(), $cache_group);
}
if (function_exists('wc_delete_shop_order_transients')) wc_delete_shop_order_transients($order->get_id());
$persisted = wc_get_order($order->get_id());
if (!$persisted || !hash_equals($token_hash, (string) $persisted->get_meta('_pccc_confirm_token_hash'))
|| (string) $persisted->get_meta('_pccc_confirm_email_state') !== 'pending') {
error_log('lyf-pccc-confirm: token hash reread mismatch for order ' . $order->get_id() . ', confirmation email not sent');
/* Mail was provably never attempted: mark failed so a later hook may
   safely regenerate and resend instead of being blocked forever by
   the live-hash guard -- but only if the stored hash is this
   attempt's own. A different stored hash belongs to another attempt
   whose link may be live; stamping failed on it would licence
   overwriting that link. If the mark cannot persist, state stays
   pending and the guard keeps protecting the hash (conservative). */
$lyf_mark_state('failed', $token_hash);
return false;
}
$url = add_query_arg(['lyf_pccc_confirm' => '1', 'order_id' => $order->get_id(), 'token' => $token], home_url('/'));
$masked = substr($pccc, 0, 4) . '*********' . substr($pccc, -2);
$name = trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name());
if (!$name) $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
$addr = $order->get_formatted_shipping_address();
if (!$addr) $addr = $order->get_formatted_billing_address();
$addr = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(str_replace(['<br/>', '<br>'], ', ', $addr))));
$phone = $order->get_billing_phone();
$label = "\u{AC1C}\u{C778}\u{D1B5}\u{AD00}\u{ACE0}\u{C720}\u{BD80}\u{D638} (PCCC)";
$subject = '[' . get_bloginfo('name') . '] ' . "\u{C8FC}\u{BB38} #" . $order->get_order_number() . ' ' . $label . " \u{D655}\u{C778}";
$lines = [];
$lines[] = "\u{C548}\u{B155}\u{D558}\u{C138}\u{C694}.";
$lines[] = "\u{C8FC}\u{BB38}\u{BC88}\u{D638}: #" . $order->get_order_number();
$lines[] = $label . ': ' . $masked;
$lines[] = "\u{C218}\u{B839}\u{C778}: " . $name;
$lines[] = "\u{BC30}\u{C1A1} \u{C8FC}\u{C18C}: " . $addr;
if ($phone) $lines[] = "\u{C5F0}\u{B77D}\u{CC98}: " . $phone;
$lines[] = '';
$lines[] = "\u{C544}\u{B798} \u{B9C1}\u{D06C}\u{B97C} \u{D074}\u{B9AD}\u{D558}\u{C5EC} " . $label . "\u{C640} \u{BC30}\u{C1A1} \u{C815}\u{BCF4}\u{B97C} \u{D655}\u{C778}\u{D574} \u{C8FC}\u{C138}\u{C694}.";
$lines[] = $url;
$lines[] = '';
$lines[] = "\u{AC10}\u{C0AC}\u{D569}\u{B2C8}\u{B2E4}.";
/* Fencing: if the send claim was lost (stale takeover) before mail,
   this attempt must not mail and must not write state either -- the new
   claim owner governs. State stays pending; the live-hash guard keeps
   protecting the (never-mailed) hash until expiry or compensation,
   rather than a non-owner stamping failed over the new owner's order. */
if ($claim_owned && !$claim_owned()) {
error_log('lyf-pccc-confirm: send claim lost before wp_mail for order ' . $order->get_id() . ', email not sent by this attempt, no state written');
return false;
}
$sent = wp_mail($email, $subject, implode("\n", $lines));
if (!$sent) {
/* wp_mail false is NOT proof of non-delivery: the receiving server
   may have accepted the message while confirmation back to the
   sender failed. Mark unknown (hash-guarded, save+reread verified)
   and protect the possibly-delivered link exactly like pending --
   no later hook may regenerate while this hash is live. If even the
   unknown mark cannot persist, state remains pending, which blocks
   regeneration the same way. Recovery paths: hash expiry, or the
   explicit compensation resend that clears hash+state first. */
error_log('lyf-pccc-confirm: confirmation email wp_mail returned false for order ' . $order->get_id() . ', delivery unknown, link protected');
$lyf_mark_state('unknown', $token_hash);
return false;
}
/* Post-mail fencing: wp_mail can outlive the 300s claim lease (slow SMTP).
   If the claim was taken over meanwhile, this sender no longer governs
   the order and must write NOTHING -- saving through the stale $order
   object could overwrite the new owner's token hash/state with this
   attempt's values. The mail may already be delivered, so never stamp
   failed either: state stays pending, the live-hash guard keeps
   protecting the delivered link, and the new owner / compensation /
   expiry governs recovery. Same rule on the wp_mail-false path above:
   mark_state refuses to write without the claim, leaving pending. */
if ($claim_owned && !$claim_owned()) {
error_log('lyf-pccc-confirm: send claim lost during wp_mail for order ' . $order->get_id() . ', sent state not written, delivered link stays protected by pending');
return false;
}
/* The emailed link's hash is already persisted above; now persist the
   sent-at marker with save-check + reread verification, writing through
   a cache-cleared FRESH order object (never the pre-mail $order, whose
   meta may be stale) and only while the claim is still ours AND the
   stored hash still equals this attempt's hash. The retry repeats both
   checks and checks its save result. Residual boundary: claim check and
   save are not one DB transaction, so a takeover landing exactly
   between the final check and save cannot be excluded by source alone;
   the reread verification below then judges the persisted state. */
$lyf_write_sent = function () use ($order, $token_hash, $claim_owned) {
if ($claim_owned && !$claim_owned()) return false;
foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
wp_cache_delete($order->get_id(), $cache_group);
}
$target = wc_get_order($order->get_id());
if (!$target || !hash_equals($token_hash, (string) $target->get_meta('_pccc_confirm_token_hash'))) return false;
if ($claim_owned && !$claim_owned()) return false;
$target->update_meta_data('_pccc_confirm_email_state', 'sent');
$target->update_meta_data('_pccc_confirm_email_sent_at', current_time('mysql'));
$target->add_order_note('PCCC confirmation email sent to buyer.');
return (bool) $target->save();
};
if (!$lyf_write_sent()) {
error_log('lyf-pccc-confirm: sent-at write failed or fenced for order ' . $order->get_id() . ', retrying once with same fencing');
$lyf_write_sent();
}
foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
wp_cache_delete($order->get_id(), $cache_group);
}
if (function_exists('wc_delete_shop_order_transients')) wc_delete_shop_order_transients($order->get_id());
$verify = wc_get_order($order->get_id());
if (!$verify
|| !$verify->get_meta('_pccc_confirm_email_sent_at')
|| (string) $verify->get_meta('_pccc_confirm_email_state') !== 'sent'
|| !hash_equals($token_hash, (string) $verify->get_meta('_pccc_confirm_token_hash'))) {
error_log('lyf-pccc-confirm: sent-at reread verification failed for order ' . $order->get_id());
return false;
}
return true;
}
add_action('woocommerce_checkout_order_created', 'lyf_pccc_send_confirm', 20);
add_action('woocommerce_store_api_checkout_order_processed', 'lyf_pccc_send_confirm', 20);
add_action('woocommerce_thankyou', function ($id) { lyf_pccc_send_confirm(wc_get_order($id)); }, 20);
add_action('init', function () {
/* Short-lived exchange: email URL token -> user-clicked POST exchange ->
   server session cookie -> redirect without token. GET never consumes the
   email token (mail scanners/prefetchers cannot burn the link); POST confirm
   accepts ONLY the session cookie, never URL/POST token. */
$is_post = (($_SERVER["REQUEST_METHOD"] ?? "") === "POST");
$src = $is_post ? $_POST : $_GET;
if (!isset($src["lyf_pccc_confirm"]) && !isset($_COOKIE["lyf_pccc_sess"])) return;
if (!isset($src["lyf_pccc_confirm"])) return;
/* P2-5 token-in-URL, code side: every confirm response (GET page,
   POST exchange redirect, session page, errors) is no-referrer +
   no-store + noindex, the token is single-use, stored hash-only,
   exchanged by user-clicked POST into a cookie session, and never
   written to error_log or echoed as visible page text.
   PRODUCTION NOT VERIFIED (生产未验收): code cannot stop the
   first email-link GET URL from reaching the Nginx access log.
   Nginx log redaction for the token query parameter is a server
   config item (sample to be documented separately) and has NOT
   been verified on the production server; do not claim the token
   is absent from production logs until that is checked there. */
if (function_exists('nocache_headers')) nocache_headers();
if (!headers_sent()) { header('Referrer-Policy: no-referrer'); header('Cache-Control: no-store, private'); header('Pragma: no-cache'); header('X-Robots-Tag: noindex, nofollow'); header('X-Content-Type-Options: nosniff'); }
$id = isset($src["order_id"]) ? absint($src["order_id"]) : 0;
$order = $id ? wc_get_order($id) : false;
$hash = $order ? (string) $order->get_meta("_pccc_confirm_token_hash") : "";
$exp = $order ? (int) $order->get_meta("_pccc_confirm_expires") : 0;
if (isset($src["token"])) {
$token = sanitize_text_field(wp_unslash($src["token"]));
if (!$order || !$hash || !$token || !hash_equals($hash, hash("sha256", $token))) wp_die("Invalid link.", "PCCC", ["response" => 403]);
if (!$exp || time() >= $exp) wp_die("Link expired.", "PCCC", ["response" => 410]);
if ($order->get_meta("pccc_confirmed") === "yes") wp_die("Already confirmed by buyer. (Buyer confirmation only; not customs verification.)", "PCCC", ["response" => 200]);
if (!$is_post) {
/* GET is read-only: validate and show the confirmation page WITHOUT
   consuming/rotating the token or creating a session, so mail security
   scanners and link prefetchers cannot burn the buyer's link. Only the
   buyer's own POST below exchanges the token. */
/* P2-5: form action is token-free, so the exchange POST URL never
   carries the token into another access-log line. The token rides
   only in the hidden field of this no-store page (never visible
   text); the inline script strips it from the address bar /
   history entry immediately. Without JS the hidden field still
   lets the buyer confirm. */
$form = "<form method=post autocomplete=off action=\"" . esc_url(add_query_arg(['lyf_pccc_confirm' => '1', 'order_id' => $id], home_url('/'))) . "\"><input type=hidden name=lyf_pccc_confirm value=1>";
$form .= "<input type=hidden name=lyf_pccc_exchange value=1>";
$form .= "<input type=hidden name=order_id value=" . esc_attr($id) . ">";
$form .= "<input type=hidden name=token value=" . esc_attr($token) . ">";
$form .= "<p>Please confirm the PCCC you entered is correct. (Buyer confirmation only; this is not customs verification.)</p><button type=submit>Confirm</button></form>";
$form .= "<script>try{history.replaceState(null,'',location.pathname+'?lyf_pccc_confirm=1&order_id=" . (int) $id . "');}catch(e){}</script>";
wp_die($form, "PCCC", ["response" => 200]);
}
if (!isset($_POST["lyf_pccc_exchange"])) wp_die("Invalid link.", "PCCC", ["response" => 403]);
/* User-clicked POST exchange: consume the original email token with a
   database conditional update -- rotate the stored hash to a fresh
   internal secret nobody holds ONLY IF the stored value still equals the
   old hash. Exactly one concurrent request can rotate the old hash; the loser
   affects 0 rows and is rejected, so the email link can never be
   exchanged twice. Session binds to the rotated hash. */
global $wpdb;
$hpos = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')
    && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
$meta_table = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
$meta_id_col = $hpos ? 'order_id' : 'post_id';
$meta_pk_col = $hpos ? 'id' : 'meta_id';
$new_hash = hash('sha256', bin2hex(random_bytes(32)));
$rotated = $wpdb->update($meta_table,
    ['meta_value' => $new_hash],
    [$meta_id_col => $id, 'meta_key' => '_pccc_confirm_token_hash', 'meta_value' => $hash]);
/* Duplicate meta rows: WP meta tables do not enforce one row per key, so a
   successful rotation may affect more than 1 row. Any affected row means
   this request won the conditional update (a concurrent loser matches the
   old hash nowhere and affects 0); only 0/false is a rejection. */
if (!$rotated) wp_die("Already consumed.", "PCCC", ["response" => 409]);
$old_hash = $hash;
$hash = $new_hash;
/* Failure recovery after rotation: if any later step (duplicate cleanup,
   cache/reread verification, session creation) fails, the email token is
   already rotated and no session exists yet -- never leave the buyer with
   a dead link and no session. First try conditional compensation: restore
   the old hash ONLY where the stored value still equals the new hash, so
   the original email link works again for a retry. If compensation itself
   fails, regenerate a fresh token and resend the confirmation email
   (clearing the sent-at guard), and tell the buyer to use the newest
   link; if even that cannot send, say so plainly instead of claiming a
   new email went out. */
$lyf_fail_exchange = function ($reason) use ($wpdb, $meta_table, $meta_id_col, $id, $old_hash, $new_hash, $hpos) {
    error_log('lyf-pccc-confirm: exchange failed after rotation for order ' . $id . ' (' . $reason . '): ' . $wpdb->last_error);
    $restored = $wpdb->update($meta_table,
        ['meta_value' => $old_hash],
        [$meta_id_col => $id, 'meta_key' => '_pccc_confirm_token_hash', 'meta_value' => $new_hash]);
    foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
        wp_cache_delete($id, $cache_group);
    }
    if (!$hpos && function_exists('clean_post_cache')) clean_post_cache($id);
    if (function_exists('wc_delete_shop_order_transients')) wc_delete_shop_order_transients($id);
    if ($restored) {
        wp_die("Temporary error. Please click the email link again.", "PCCC", ["response" => 500]);
    }
    error_log('lyf-pccc-confirm: compensation restore failed for order ' . $id . ', regenerating token and resending confirmation email: ' . $wpdb->last_error);
    $recover = wc_get_order($id);
    $resent = false;
    if ($recover) {
        $recover->delete_meta_data('_pccc_confirm_token_hash');
        $recover->delete_meta_data('_pccc_confirm_email_sent_at');
        $recover->delete_meta_data('_pccc_confirm_email_state');
        /* Recovery save failure stops the resend entirely: never email a
           link whose token state the database has not reliably recorded. */
        if (!$recover->save()) {
            error_log('lyf-pccc-confirm: recovery save failed for order ' . $id . ', resend aborted');
        } else {
            /* lyf_pccc_send_confirm saves+verifies the new hash before
               mailing and returns true only with sent-at persisted; the
               extra cache-cleared reread here judges success from the
               database state, not the in-memory object. */
            $send_ok = lyf_pccc_send_confirm($recover);
            foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
                wp_cache_delete($id, $cache_group);
            }
            if (!$hpos && function_exists('clean_post_cache')) clean_post_cache($id);
            if (function_exists('wc_delete_shop_order_transients')) wc_delete_shop_order_transients($id);
            $check = wc_get_order($id);
            /* sent-at was cleared above, so a persisted sent-at+hash
               now proves a post-clear send landed -- whether this
               call won the send claim or a concurrent hook did. */
            $resent = $check
                && (bool) $check->get_meta('_pccc_confirm_email_sent_at')
                && (string) $check->get_meta('_pccc_confirm_email_state') === 'sent'
                && (string) $check->get_meta('_pccc_confirm_token_hash') !== '';
            if (!$resent) {
                error_log('lyf-pccc-confirm: recovery resend not verified persisted for order ' . $id);
            }
        }
    }
    if ($resent) {
        wp_die("Temporary error. A new confirmation email has been sent; please use the newest link.", "PCCC", ["response" => 500]);
    }
    error_log('lyf-pccc-confirm: recovery resend did not send for order ' . $id);
    wp_die("Temporary error. Please contact the store to confirm your PCCC.", "PCCC", ["response" => 500]);
};
/* Collapse duplicates to the single rotated row: keep the first row holding
   the new hash, delete every other row for this key (extra rotated copies
   and any stray different-value rows that get_meta() might return first). */
$meta_rows = $wpdb->get_results($wpdb->prepare(
    "SELECT {$meta_pk_col} AS pk, meta_value FROM {$meta_table} WHERE {$meta_id_col} = %d AND meta_key = %s ORDER BY {$meta_pk_col} ASC",
    $id, '_pccc_confirm_token_hash'));
/* DB error (false result or last_error) must not be mistaken for a clean
   exchange: stop before creating any session and log it. */
if ($meta_rows === false || $wpdb->last_error) {
    $lyf_fail_exchange('duplicate-meta lookup failed');
}
$keep_pk = 0;
foreach ($meta_rows as $meta_row) {
    if (!$keep_pk && hash_equals($new_hash, (string) $meta_row->meta_value)) { $keep_pk = (int) $meta_row->pk; continue; }
    $deleted = $wpdb->delete($meta_table, [$meta_pk_col => (int) $meta_row->pk, 'meta_key' => '_pccc_confirm_token_hash']);
    if (!$deleted) {
        $lyf_fail_exchange('duplicate-meta delete failed pk ' . (int) $meta_row->pk);
    }
}
if (!$keep_pk) $lyf_fail_exchange('no rotated meta row found');
/* Cache invalidation for both storage modes: HPOS order/meta caches live
   under orders/order_meta (not post_meta), CPT under post_meta. Clear all
   candidate groups, plus WooCommerce shop-order transients. */
foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
    wp_cache_delete($id, $cache_group);
}
if (!$hpos && function_exists('clean_post_cache')) clean_post_cache($id);
if (function_exists('wc_delete_shop_order_transients')) wc_delete_shop_order_transients($id);
/* Verify a fresh order read sees the rotated hash; if a persistent object
   cache still serves the old value, write the same new hash back through
   the WooCommerce data store (HPOS-aware) so DB and cache agree. Safe here:
   this request already won the conditional update and no session exists
   yet, so no confirm can interleave. */
/* Reread must succeed and agree with the rotated hash before any session
   is created; a false order, a failed repair save, or a still-mismatched
   reread all go through compensation recovery above. */
$fresh = wc_get_order($id);
if (!$fresh) $lyf_fail_exchange('order reread returned false');
if ((string) $fresh->get_meta('_pccc_confirm_token_hash') !== $new_hash) {
    $fresh->update_meta_data('_pccc_confirm_token_hash', $new_hash);
    if (!$fresh->save()) $lyf_fail_exchange('order repair save failed');
    foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
        wp_cache_delete($id, $cache_group);
    }
    $verify = wc_get_order($id);
    if (!$verify || (string) $verify->get_meta('_pccc_confirm_token_hash') !== $new_hash) {
        $lyf_fail_exchange('order reread hash mismatch after repair');
    }
}
$sess = bin2hex(random_bytes(32));
/* Only set the cookie and redirect once the session record actually
   exists; on failure, compensation restores the email link for retry. */
if (!add_option('lyf_pccc_sess_' . hash('sha256', $sess), $id . '|' . $hash . '|' . (time() + 900), '', 'no')) {
    $lyf_fail_exchange('session record creation failed');
}
setcookie('lyf_pccc_sess', $sess, ['expires' => time() + 900, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
wp_safe_redirect(add_query_arg(['lyf_pccc_confirm' => '1', 'order_id' => $id], home_url('/')));
exit;
}
/* Session validation (GET form + POST confirm). */
$sess = isset($_COOKIE["lyf_pccc_sess"]) ? sanitize_text_field(wp_unslash($_COOKIE["lyf_pccc_sess"])) : "";
$sess_key = $sess ? 'lyf_pccc_sess_' . hash('sha256', $sess) : '';
$sess_val = $sess_key ? (string) get_option($sess_key, '') : '';
$sp = explode('|', $sess_val);
/* Idempotent retry: a session holder whose confirm already persisted
   (token hash deleted by the successful save) gets "Already confirmed"
   instead of an invalid-session error, so a save that succeeded but
   whose verification read was stale can be retried safely. Requires the
   live session record for this order; order id alone reveals nothing. */
if ($order && count($sp) === 3 && (int) $sp[0] === $id && time() < (int) $sp[2]
    && $order->get_meta("pccc_confirmed") === "yes"
    && $order->get_meta("_pccc_confirmed") === "yes") {
/* P2-4: an earlier confirm may have persisted while its OTP purge
   did not; verify/retry that purge (alert inside) before answering,
   so this idempotent path cannot strand a live OTP. */
lyf_pccc_verify_otp_purged_after_confirm($id);
delete_option($sess_key); lyf_pccc_clear_sess_cookie();
wp_die("Already confirmed by buyer. (Buyer confirmation only; not customs verification.)", "PCCC", ["response" => 200]);
}
if (!$order || count($sp) !== 3 || (int) $sp[0] !== $id || !$hash
    || !hash_equals($hash, $sp[1]) || time() >= (int) $sp[2]) {
if ($sess_key) delete_option($sess_key); lyf_pccc_clear_sess_cookie();
wp_die("Invalid or expired session. Please use the email link again.", "PCCC", ["response" => 403]);
}
if (!$exp || time() >= $exp) { delete_option($sess_key); lyf_pccc_clear_sess_cookie(); $order->delete_meta_data("_pccc_confirm_token_hash"); $order->delete_meta_data("_pccc_confirm_expires"); $order->save(); wp_die("Link expired.", "PCCC", ["response" => 410]); }
if ($order->get_meta("pccc_confirmed") === "yes") { delete_option($sess_key); lyf_pccc_clear_sess_cookie(); wp_die("Already confirmed by buyer. (Buyer confirmation only; not customs verification.)", "PCCC", ["response" => 200]); }
if (!$is_post) { $form = "<form method=post autocomplete=off action=\"" . esc_url(add_query_arg(['lyf_pccc_confirm' => '1', 'order_id' => $id], home_url('/'))) . "\"><input type=hidden name=lyf_pccc_confirm value=1>"; // session page: no token anywhere
$form .= "<input type=hidden name=order_id value=" . esc_attr($id) . ">";
$form .= "<p>Please confirm the PCCC you entered is correct. (Buyer confirmation only; this is not customs verification.)</p><button type=submit>Confirm</button></form>";
wp_die($form, "PCCC", ["response" => 200]); }
/* Atomic consume: add_option is the atomic acquire; stale takeover and
   release use $wpdb conditional DELETE matching the exact owner value,
   so a new owner's lock can never be deleted by an old request. */
global $wpdb;
$lock_key = 'lyf_pccc_confirm_lock_' . $id;
$lock_owner = bin2hex(random_bytes(16));
$lock_val = $lock_owner . '|' . time();
$lyf_cond_delete = function ($key, $val) use ($wpdb) {
$n = $wpdb->delete($wpdb->options, ['option_name' => $key, 'option_value' => $val]);
if ($n) wp_cache_delete($key, 'options');
return $n === 1;
};
$lyf_lock_owned = function () use ($lock_key, $lock_val) {
wp_cache_delete($lock_key, 'options');
return hash_equals((string) get_option($lock_key, ''), $lock_val);
};
if (!add_option($lock_key, $lock_val, '', 'no')) {
wp_cache_delete($lock_key, 'options');
$cur = (string) get_option($lock_key, '');
$parts = explode('|', $cur);
$lock_ts = isset($parts[1]) ? (int) $parts[1] : 0;
if (!($lock_ts && time() - $lock_ts > 300 && $lyf_cond_delete($lock_key, $cur)
      && add_option($lock_key, $lock_val, '', 'no')))
wp_die("Already consumed.", "PCCC", ["response" => 409]);
}
$order = wc_get_order($id);
$hash2 = $order ? (string) $order->get_meta("_pccc_confirm_token_hash") : "";
if (!$order || !$hash2 || !hash_equals($hash2, $sp[1])) { $lyf_cond_delete($lock_key, $lock_val); delete_option($sess_key); wp_die("Already consumed.", "PCCC", ["response" => 409]); }
if (!$lyf_lock_owned()) wp_die("Already consumed.", "PCCC", ["response" => 409]);
$order->update_meta_data("pccc_confirmed", "yes");
$order->update_meta_data("_pccc_confirmed", "yes");
$order->update_meta_data("_pccc_confirmed_at", current_time("mysql"));
$order->delete_meta_data("_pccc_confirm_token_hash");
$order->delete_meta_data("_pccc_confirm_expires");
/* Final lock-ownership check BEFORE any meta persistence; OTP purge runs
   after it with $save=false so confirm state + token deletion + OTP purge
   all land in the single $order->save() below. */
if (!$lyf_lock_owned()) wp_die("Already consumed.", "PCCC", ["response" => 409]);
if (function_exists('lyf_purge_customs_auth')) lyf_purge_customs_auth($order, false);
/* Never report success on an unpersisted confirm: check the save, then
   cache-cleared reread must show both confirmed flags yes and the token
   cleared. On any failure the session and cookie are KEPT (only our own
   lock is released) so the buyer can retry instead of seeing
   "Confirmed" for a confirm the database never recorded. */
if (!$order->save()) {
error_log('lyf-pccc-confirm: final confirm save failed for order ' . $id . ', session kept for retry');
$lyf_cond_delete($lock_key, $lock_val);
wp_die("Temporary error. Please try confirming again.", "PCCC", ["response" => 500]);
}
foreach (['post_meta', 'orders', 'order_meta', 'wc_orders', 'shop_order'] as $cache_group) {
wp_cache_delete($id, $cache_group);
}
if (function_exists('wc_delete_shop_order_transients')) wc_delete_shop_order_transients($id);
$confirmed = wc_get_order($id);
if (!$confirmed
|| $confirmed->get_meta("pccc_confirmed") !== "yes"
|| $confirmed->get_meta("_pccc_confirmed") !== "yes"
|| (string) $confirmed->get_meta("_pccc_confirm_token_hash") !== '') {
error_log('lyf-pccc-confirm: final confirm reread verification failed for order ' . $id . ', session kept for retry');
$lyf_cond_delete($lock_key, $lock_val);
wp_die("Temporary error. Please try confirming again.", "PCCC", ["response" => 500]);
}
/* P2-4: DB-reread verification that the OTP rows folded into the
   confirm save are really gone; failure alerts + schedules the
   sweep retry inside the helper. Confirmation is already proven
   persisted above, so the buyer still gets the thank-you. */
lyf_pccc_verify_otp_purged_after_confirm($id);
$lyf_cond_delete($lock_key, $lock_val);
delete_option($sess_key);
lyf_pccc_clear_sess_cookie();
wp_die("Thank you. Your buyer confirmation has been recorded. (This confirms the PCCC you entered; it is not customs verification.)", "PCCC", ["response" => 200]);
});
function lyf_pccc_status_text($order) {
/* GPT 629e78f #10: "confirmed" means the BUYER confirmed the PCCC they
   entered (email link). It is NOT customs verification -- the code is
   never checked against Korea Customs. Wording must say so wherever
   staff could read it as an official validation. Meta keys unchanged. */
if (!$order || (!$order->get_meta('_billing_pccc_mask') && !$order->get_meta('_billing_pccc_enc'))) return '-';
if ($order->get_meta('pccc_confirmed') === 'yes') return 'PCCC buyer-confirmed ' . $order->get_meta('_pccc_confirmed_at') . ' (buyer confirmation only, not customs-verified)';
return 'PCCC not buyer-confirmed (not customs-verified)';
}
add_filter('manage_woocommerce_page_wc-orders_columns', function ($cols) { $cols['pccc_confirmed'] = 'PCCC (buyer-confirmed)'; return $cols; });
add_filter('manage_edit-shop_order_columns', function ($cols) { $cols['pccc_confirmed'] = 'PCCC (buyer-confirmed)'; return $cols; });
add_action('manage_woocommerce_page_wc-orders_custom_column', function ($col, $order) {
if ($col === 'pccc_confirmed' && current_user_can('manage_woocommerce')) echo esc_html(lyf_pccc_status_text($order));
}, 10, 2);
add_action('manage_shop_order_posts_custom_column', function ($col, $id) {
if ($col === 'pccc_confirmed' && current_user_can('manage_woocommerce')) echo esc_html(lyf_pccc_status_text(wc_get_order($id)));
}, 10, 2);
add_action('woocommerce_admin_order_data_after_billing_address', function ($order) {
/* P2: permission check, matching crypto/store-custom admin display. */
if (!current_user_can('manage_woocommerce')) return;
echo '<p><strong>PCCC status (buyer confirmation, not customs verification):</strong> ' . esc_html(lyf_pccc_status_text($order)) . '</p>';
});
add_action('woocommerce_init', function () {
if (!function_exists('woocommerce_register_additional_checkout_field')) return;
woocommerce_register_additional_checkout_field([
'id' => 'lyf/pccc',
'label' => "\u{AC1C}\u{C778}\u{D1B5}\u{AD00}\u{ACE0}\u{C720}\u{BD80}\u{D638} (PCCC)",
'location' => 'address', 'type' => 'text', 'required' => false,
'attributes' => ['maxlength' => '20', 'title' => 'PCCC (P + 12 digits) or passport number'],
'sanitize_callback' => function ($v) { return strtoupper(trim((string) $v)); },
'validate_callback' => function ($v) {
$v = strtoupper(trim((string) $v));
if ($v !== '' && !preg_match('/^P[0-9]{12}$/', $v) && !(preg_match('/^[A-Z0-9]{6,20}$/', $v) && preg_match('/[0-9]/', $v))) return new WP_Error('lyf_pccc_format', 'PCCC: P + 12 digits, or passport number.');
},
]);
});
/* Store API PCCC handling: single entry point lives in lyf-store-custom (reads _wc_shipping/_wc_billing lyf/pccc, validates, encrypts, then deletes the plaintext _wc_* meta from order+customer in a finally block, P0-1 v2). This plugin intentionally registers NO store_api checkout hook to avoid double-processing. */
/* Expired exchange-session cleanup (2027-01-01 rewrite): sessions live
   15 minutes in options. The old hourly LIMIT 500 scan with no ordering
   could starve expired rows behind 500 live ones forever, and never
   swept crashed send-claim / confirm-lock records. Now: 5-minute sweep,
   keyset pagination by option_name across all three prefixes, bounded
   batches, and conditional delete matching the exact value read (a
   claim/lock taken over since the read is never deleted). Sessions
   expire at their stored timestamp; claims/locks are swept only after
   1 hour (their stale-takeover threshold is 300s, so this never races
   a live sender/confirmer). */
add_filter('cron_schedules', function ($schedules) {
if (!isset($schedules['lyf_five_minutes'])) {
$schedules['lyf_five_minutes'] = array('interval' => 300, 'display' => 'Every 5 minutes (LYF)');
}
return $schedules;
});
add_action('init', function () {
// Replace the old hourly event: wp_next_scheduled() alone would keep it.
$existing = function_exists('wp_get_scheduled_event')
? wp_get_scheduled_event('lyf_pccc_sess_cleanup') : null;
if ($existing && isset($existing->schedule) && $existing->schedule !== 'lyf_five_minutes') {
wp_unschedule_event($existing->timestamp, 'lyf_pccc_sess_cleanup');
$existing = null;
}
if (!$existing && !wp_next_scheduled('lyf_pccc_sess_cleanup')) {
wp_schedule_event(time() + 300, 'lyf_five_minutes', 'lyf_pccc_sess_cleanup');
}
});
add_action('lyf_pccc_sess_cleanup', function () {
global $wpdb;
$prefixes = array(
'lyf_pccc_sess_' => 0,        // expiry timestamp is in the value
'lyf_pccc_send_claim_' => 3600,
'lyf_pccc_confirm_lock_' => 3600,
);
$lyf_cleanup_failed = 0;
foreach ($prefixes as $prefix => $max_age) {
$last_name = '';
for ($batch = 0; $batch < 20; $batch++) {
$wpdb->last_error = '';
$rows = $wpdb->get_results($wpdb->prepare(
"SELECT option_name, option_value FROM {$wpdb->options}
 WHERE option_name LIKE %s AND option_name > %s
 ORDER BY option_name ASC LIMIT 500",
$wpdb->esc_like($prefix) . '%', $last_name));
/* Query failure is not "nothing expired": alert + log, and the
   5-minute periodic sweep is the retry. */
if ($rows === false || $wpdb->last_error) {
$lyf_cleanup_failed++;
error_log('lyf-pccc-confirm: session cleanup query failed prefix=' . $prefix . ': ' . $wpdb->last_error);
break;
}
if (!$rows) break;
foreach ((array) $rows as $row) {
$last_name = (string) $row->option_name;
$parts = explode('|', (string) $row->option_value);
if ($max_age === 0) {
$expired = (count($parts) !== 3 || time() >= (int) $parts[2]);
} else {
$ts = isset($parts[1]) ? (int) $parts[1] : 0;
$expired = (!$ts || time() - $ts > $max_age);
}
if (!$expired) continue;
$wpdb->last_error = '';
$n = $wpdb->delete($wpdb->options, array(
'option_name' => $row->option_name,
'option_value' => $row->option_value));
if ($wpdb->last_error) {
$lyf_cleanup_failed++;
error_log('lyf-pccc-confirm: session cleanup delete failed ' . $row->option_name . ': ' . $wpdb->last_error);
}
if ($n && function_exists('wp_cache_delete')) {
wp_cache_delete($row->option_name, 'options');
}
}
if (count($rows) < 500) break;
}
}
if ($lyf_cleanup_failed > 0 && function_exists('update_option')) {
update_option('lyf_pccc_sess_cleanup_alert', [
'time' => time(), 'reason' => 'query_or_delete_failed',
'failed' => $lyf_cleanup_failed], false);
} elseif (function_exists('delete_option')) {
delete_option('lyf_pccc_sess_cleanup_alert');
}
});
