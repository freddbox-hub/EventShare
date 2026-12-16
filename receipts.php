<?php
namespace EventShare;

defined('ABSPATH') || exit;

function expense_receipts_enabled() {
    $settings = eventshare_options();
    return $settings['enabled_expenses'] && $settings['enabled_receipts'];
}

function install_expense_receipts() {
    global $wpdb;
    if (get_option('eventshare_receipts_schema') === '1') {
        return true;
    }
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = table('receipts');
    $charset = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $table (
        expense_id bigint unsigned NOT NULL,
        trip_id bigint unsigned NOT NULL,
        payer_id bigint unsigned NOT NULL,
        mime varchar(30) NOT NULL,
        payload longtext NOT NULL,
        PRIMARY KEY  (expense_id),
        KEY trip (trip_id)
    ) ENGINE=InnoDB $charset;");
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
        return false;
    }
    update_option('eventshare_receipts_schema', '1', false);
    return true;
}

add_action('admin_init', static function () {
    if (expense_receipts_enabled() && current_user_can('manage_options')) {
        install_expense_receipts();
    }
});
add_action('update_option_eventshare_options', static function ($old_value, $value) {
    if (!empty($value['enabled_expenses']) && !empty($value['enabled_receipts'])) {
        install_expense_receipts();
    }
}, 10, 2);

function expense_receipt_upload($request) {
    $files = $request->get_file_params();
    $file = $files['receipt'] ?? null;
    if (!$file || ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if (!expense_receipts_enabled()) {
        throw new \RuntimeException('Les justificatifs sont désactivés.');
    }
    if (get_option('eventshare_receipts_schema') !== '1') {
        throw new \RuntimeException('Le stockage des justificatifs est indisponible.');
    }
    if (!is_array($file) || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
        || !is_string($file['name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
        throw new \RuntimeException('Le justificatif n’a pas pu être téléversé.');
    }
    $size = filesize($file['tmp_name']);
    if (!$size || $size > 2 * MB_IN_BYTES) {
        throw new \RuntimeException('Le justificatif doit faire entre 1 octet et 2 Mo.');
    }

    $allowed = ['pdf' => 'application/pdf', 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png'];
    $type = wp_check_filetype_and_ext($file['tmp_name'], $file['name'], $allowed);
    $actual = function_exists('finfo_open') ? (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) : '';
    if (!in_array($actual, $allowed, true) || $actual !== $type['type']) {
        throw new \RuntimeException('Choisis un justificatif au format PDF, JPEG ou PNG.');
    }
    $data = file_get_contents($file['tmp_name']);
    if ($data === false) {
        throw new \RuntimeException('Le justificatif n’a pas pu être lu.');
    }
    return ['mime' => $actual, 'payload' => base64_encode($data)];
}

function expense_receipt_ids($id) {
    global $wpdb;
    if (!expense_receipts_enabled() || get_option('eventshare_receipts_schema') !== '1') {
        return [];
    }
    $receipts = $wpdb->get_results($wpdb->prepare(
        'SELECT expense_id, payer_id FROM ' . table('receipts') . ' WHERE trip_id=%d', $id
    ), ARRAY_A);
    return array_column($receipts ?: [], 'payer_id', 'expense_id');
}

function can_read_expense_receipt($receipt_payer, $expense_payer, $organizer) {
    $uid = get_current_user_id();
    $receipt_payer = (int) $receipt_payer;
    return $uid > 0 && $receipt_payer > 0
        && ($organizer || ($receipt_payer === $uid && (int) $expense_payer === $uid));
}

function expense_receipt_url($expense_id) {
    return wp_nonce_url(add_query_arg([
        'action' => 'eventshare_receipt', 'expense' => $expense_id,
    ], admin_url('admin-post.php')), 'eventshare_receipt_' . $expense_id);
}

add_action('admin_post_eventshare_receipt', static function () {
    global $wpdb;
    $expense_id = absint($_GET['expense'] ?? 0);
    check_admin_referer('eventshare_receipt_' . $expense_id);
    if (!expense_receipts_enabled() || get_option('eventshare_receipts_schema') !== '1') {
        wp_die('Les justificatifs sont indisponibles.', '', ['response' => 404]);
    }
    $expenses = table('expenses');
    $receipts = table('receipts');
    $record = $wpdb->get_row($wpdb->prepare(
        "SELECT receipt.trip_id, receipt.payer_id AS receipt_payer, expense.payer_id AS expense_payer
         FROM $receipts receipt JOIN $expenses expense ON expense.id=receipt.expense_id AND expense.trip_id=receipt.trip_id
         WHERE expense.id=%d AND expense.status<>'removed'",
        $expense_id
    ), ARRAY_A);
    if (!$record || get_post_status((int) $record['trip_id']) !== 'publish'
        || !can_read_expense_receipt($record['receipt_payer'], $record['expense_payer'], owner((int) $record['trip_id']))) {
        wp_die('Ce justificatif est indisponible pour ton compte.', '', ['response' => 404]);
    }
    $file = $wpdb->get_row($wpdb->prepare(
        "SELECT mime, payload FROM $receipts WHERE expense_id=%d AND payer_id=%d", $expense_id, (int) $record['receipt_payer']
    ), ARRAY_A);
    $extensions = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];
    $mime = $file['mime'] ?? '';
    $data = $file ? base64_decode($file['payload'], true) : false;
    if (!isset($extensions[$mime]) || !$data) {
        wp_die('Ce justificatif est indisponible.', '', ['response' => 404]);
    }
    nocache_headers();
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="justificatif-' . $expense_id . '.' . $extensions[$mime] . '"');
    header('Content-Length: ' . strlen($data));
    echo $data;
    exit;
});

add_action('before_delete_post', static function ($id, $post) {
    if ($post->post_type === 'eventshare_trip' && get_option('eventshare_receipts_schema') === '1') {
        global $wpdb;
        $wpdb->delete(table('receipts'), ['trip_id' => $id]);
    }
}, 10, 2);
