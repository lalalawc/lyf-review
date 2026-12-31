<?php
/* DEPRECATED 2026-12-31: old GET-confirm + plaintext version. DO NOT DEPLOY. Kept for audit history only. */
return;
/* Plugin Name: LYF PCCC Email Confirm Description: PCCC confirmation email, token link and admin status. */
if (!defined('ABSPATH')) exit;
add_action('woocommerce_checkout_process', function () {
$bc = isset($_POST['billing_country']) ? sanitize_text_field(wp_unslash($_POST['billing_country'])) : '';
$sc = isset($_POST['shipping_country']) ? sanitize_text_field(wp_unslash($_POST['shipping_country'])) : $bc;
if ($sc !== 'KR' || $bc === 'KR') return;
$p = isset($_POST['billing_pccc']) ? strtoupper(trim(sanitize_text_field(wp_unslash($_POST['billing_pccc'])))) : '';
if (!preg_match('/^P[0-9]{12}$/', $p)) wc_add_notice("PCCC: P + 12 digits. \u{AC1C}\u{C778}\u{D1B5}\u{AD00}\u{ACE0}\u{C720}\u{BD80}\u{D638}", 'error');
});
function lyf_pccc_send_confirm($order) {
if (!$order || !is_a($order, 'WC_Order')) return;
$pccc = strtoupper(trim((string) $order->get_meta('_billing_pccc')));
if (!preg_match('/^P[0-9]{12}$/', $pccc)) return;
if ($order->get_meta('_pccc_confirm_email_sent_at')) return;
$email = $order->get_billing_email(); if (!$email) return;
$token = wp_generate_password(48, false, false);
$order->update_meta_data('_pccc_confirm_token_hash', hash('sha256', $token));
if (!$order->get_meta('pccc_confirmed')) $order->update_meta_data('pccc_confirmed', 'no');
if (!$order->get_meta('_pccc_confirmed')) $order->update_meta_data('_pccc_confirmed', 'no');
$url = add_query_arg(['lyf_pccc_confirm' => '1', 'order_id' => $order->get_id(), 'token' => $token], home_url('/'));
$masked = substr($pccc, 0, 4) . '********' . substr($pccc, -2);
$name = trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name());
if (!$name) $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
$addr = $order->get_formatted_shipping_address();
if (!$addr) $addr = $order->get_formatted_billing_address();
$addr = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags(str_replace(['<br/>', '<br>'], ', ', $addr))));
$phone = $order->get_billing_phone();
$label = "\u{AC1C}\u{C778}\u{D1B5}\u{AD00}\u{ACE0}\u{C720}\u{BD80}\u{D638}(PCCC)";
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
$sent = wp_mail($email, $subject, implode("\n", $lines));
if ($sent) {
$order->update_meta_data('_pccc_confirm_email_sent_at', current_time('mysql'));
$order->add_order_note('PCCC confirmation email sent to buyer.');
}
$order->save();
}
add_action('woocommerce_checkout_order_created', 'lyf_pccc_send_confirm', 20);
add_action('woocommerce_store_api_checkout_order_processed', 'lyf_pccc_send_confirm', 20);
add_action('woocommerce_thankyou', function ($id) { lyf_pccc_send_confirm(wc_get_order($id)); }, 20);
add_action('init', function () {
if (!isset($_GET['lyf_pccc_confirm'])) return;
$id = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
$token = isset($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : '';
$order = $id ? wc_get_order($id) : false;
$hash = $order ? (string) $order->get_meta('_pccc_confirm_token_hash') : '';
if (!$order || !$hash || !$token || !hash_equals($hash, hash('sha256', $token))) {
wp_die("\u{C720}\u{D6A8}\u{D558}\u{C9C0} \u{C54A}\u{C740} \u{B9C1}\u{D06C}\u{C785}\u{B2C8}\u{B2E4}.", 'PCCC', ['response' => 403]);
}
$done = "\u{D655}\u{C778}\u{C644}\u{B8CC}";
if ($order->get_meta('pccc_confirmed') === 'yes') {
wp_die($done . ' (' . esc_html($order->get_meta('_pccc_confirmed_at')) . ')', 'PCCC', ['response' => 200]);
}
$now = current_time('mysql');
$order->update_meta_data('pccc_confirmed', 'yes');
$order->update_meta_data('_pccc_confirmed', 'yes');
$order->update_meta_data('pccc_confirmed_at', $now);
$order->update_meta_data('_pccc_confirmed_at', $now);
$order->add_order_note('PCCC confirmed by buyer at ' . $now . '.');
$order->save();
wp_die("\u{AC10}\u{C0AC}\u{D569}\u{B2C8}\u{B2E4}. " . $done . ' (' . esc_html($now) . ')', 'PCCC', ['response' => 200]);
});
function lyf_pccc_status_text($order) {
if (!$order || !$order->get_meta('_billing_pccc')) return '-';
if ($order->get_meta('pccc_confirmed') === 'yes') return 'PCCC confirmed ' . $order->get_meta('_pccc_confirmed_at');
return 'PCCC not confirmed';
}
add_filter('manage_woocommerce_page_wc-orders_columns', function ($cols) { $cols['pccc_confirmed'] = 'PCCC'; return $cols; });
add_filter('manage_edit-shop_order_columns', function ($cols) { $cols['pccc_confirmed'] = 'PCCC'; return $cols; });
add_action('manage_woocommerce_page_wc-orders_custom_column', function ($col, $order) {
if ($col === 'pccc_confirmed') echo esc_html(lyf_pccc_status_text($order));
}, 10, 2);
add_action('manage_shop_order_posts_custom_column', function ($col, $id) {
if ($col === 'pccc_confirmed') echo esc_html(lyf_pccc_status_text(wc_get_order($id)));
}, 10, 2);
add_action('woocommerce_admin_order_data_after_billing_address', function ($order) {
echo '<p><strong>PCCC status:</strong> ' . esc_html(lyf_pccc_status_text($order)) . '</p>';
});
add_action('woocommerce_init', function () {
if (!function_exists('woocommerce_register_additional_checkout_field')) return;
woocommerce_register_additional_checkout_field([
'id' => 'lyf/pccc',
'label' => "\u{AC1C}\u{C778}\u{D1B5}\u{AD00}\u{ACE0}\u{C720}\u{BD80}\u{D638} (PCCC)",
'location' => 'address', 'type' => 'text', 'required' => false,
'attributes' => ['pattern' => '[Pp][0-9]{12}', 'maxlength' => '13', 'title' => 'P + 12 digits'],
'sanitize_callback' => function ($v) { return strtoupper(trim((string) $v)); },
'validate_callback' => function ($v) {
$v = strtoupper(trim((string) $v));
if ($v !== '' && !preg_match('/^P[0-9]{12}$/', $v)) return new WP_Error('lyf_pccc_format', 'PCCC: P + 12 digits.');
},
]);
});
add_action('woocommerce_store_api_checkout_update_order_from_request', function ($order, $request) {
$p = strtoupper(trim((string) $order->get_meta('_wc_shipping/lyf/pccc')));
if (!$p) $p = strtoupper(trim((string) $order->get_meta('_wc_billing/lyf/pccc')));
if ($p) $order->update_meta_data('_billing_pccc', $p);
$ship = $order->get_shipping_country(); $kr = ($ship !== '' ? $ship : $order->get_billing_country()) === 'KR';
if ($kr && !preg_match('/^P[0-9]{12}$/', $p)) {
$cls = 'Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException';
if (class_exists($cls)) throw new $cls('lyf_pccc_required', 'PCCC: P + 12 digits.', 400);
throw new Exception('PCCC: P + 12 digits.');
}
}, 20, 2);
