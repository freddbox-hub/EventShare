<?php
namespace EventShare;

defined('ABSPATH') || exit;

function guest_confirmation_key($guest_id) {
    return '_es_guest_confirmation_' . (int) $guest_id;
}

function assign_guest_place($id, $guest_id, $state) {
    global $wpdb;
    reconcile($id, $state);
    $status = $wpdb->get_var($wpdb->prepare(
        'SELECT status FROM ' . table('guests') . ' WHERE id=%d AND trip_id=%d', $guest_id, $id
    ));
    if (!in_array($status, ['registered', 'waiting'], true)) {
        throw new \RuntimeException('Guest allocation unavailable');
    }
    if ($status === 'registered' && guests_need_carpool($id, $state)
        && (event_carpool_summary($id, rows('participants', $id), rows('vehicles', $id))['guests'][$guest_id] ?? '') !== 'Place en voiture attribuée') {
        return 'waiting';
    }
    return $status;
}

function guest_booking_redirect($id, $notice) {
    wp_safe_redirect(add_query_arg('reservation', $notice, get_permalink($id)) . '#es-guest-booking', 303);
    exit;
}

function allow_guest_confirmation_email() {
    $address = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!filter_var($address, FILTER_VALIDATE_IP)) {
        return true;
    }
    $window = (int) floor(time() / (10 * MINUTE_IN_SECONDS));
    $key = 'es_guest_mail_' . hash_hmac('sha256', $address . '|' . $window, wp_salt());
    $sent = (int) get_transient($key);
    if ($sent >= 10) {
        return false;
    }
    set_transient($key, $sent + 1, 10 * MINUTE_IN_SECONDS);
    return true;
}

function send_guest_confirmation_email($id, $email, $guest_id, $token) {
    $url = add_query_arg([
        'action' => 'es_confirm_guest', 'trip_id' => $id, 'guest_id' => $guest_id, 'token' => $token,
    ], admin_url('admin-post.php'));
    $title = wp_strip_all_tags(get_the_title($id));
    $message = "Pour confirmer ta réservation pour « {$title} », ouvre ce lien et confirme :\n\n{$url}\n\n"
        . "Le lien expire après 24 heures. La place ou la liste d’attente sera attribuée à la confirmation.";
    try {
        return deliver_eventshare_mail($email, 'Confirme ta réservation EventShare', $message);
    } catch (\Throwable $error) {
        return false;
    }
}

function guest_confirmation_valid($id, $guest_id, $token) {
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        return false;
    }
    $key = get_post_meta($id, guest_confirmation_key($guest_id), true);
    return guest_sponsor($id, $guest_id) && is_array($key) && isset($key['sent_at'], $key['hash'])
        && time() - (int) $key['sent_at'] < DAY_IN_SECONDS
        && hash_equals($key['hash'], hash('sha256', $token));
}

function confirm_guest_email($id, $guest_id, $token) {
    global $wpdb;
    try {
        write($wpdb->query('START TRANSACTION'));
        $state = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . table('state') . ' WHERE trip_id=%d FOR UPDATE', $id
        ), ARRAY_A);
        if (!$state || !trip_registration_open($id, $state) || !guest_booking_open($id)) {
            throw new \RuntimeException();
        }
        $before = trip_notification_snapshot($id, $state);
        // Reload the key after taking the same lock used by reservations and resends.
        wp_cache_delete($id, 'post_meta');
        if (!guest_confirmation_valid($id, $guest_id, $token)) {
            throw new \RuntimeException();
        }
        $updated = $wpdb->update(table('guests'), ['status' => 'waiting', 'queued_at' => current_time('mysql', true)],
            ['id' => $guest_id, 'trip_id' => $id, 'status' => 'pending_email']);
        if ($updated !== 1) {
            throw new \RuntimeException();
        }
        write(delete_post_meta($id, guest_confirmation_key($guest_id)));
        $notice = assign_guest_place($id, $guest_id, $state);
        $name = $wpdb->get_var($wpdb->prepare('SELECT name FROM ' . table('guests') . ' WHERE id=%d AND trip_id=%d', $guest_id, $id));
        $after = $before ? trip_notification_snapshot($id, state($id)) : null;
        write($wpdb->query('COMMIT'));
    } catch (\Throwable $error) {
        $wpdb->query('ROLLBACK');
        wp_cache_delete($id, 'post_meta');
        return 'email_invalid';
    }
    notify_trip_changes($id, $before, $after);
    guest_registration_notice($id, $notice, $name ?: '');
    return $notice;
}

function handle_guest_email_confirmation() {
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $request = $post ? $_POST : $_GET;
    $id = absint($request['trip_id'] ?? 0);
    $guest_id = absint($request['guest_id'] ?? 0);
    $token = isset($request['token']) && is_string($request['token']) ? wp_unslash($request['token']) : '';
    if (get_post_type($id) !== 'eventshare_trip' || get_post_status($id) !== 'publish') {
        wp_die('Cette sortie est indisponible.', '', ['response' => 404]);
    }
    if ($post) {
        guest_booking_redirect($id, confirm_guest_email($id, $guest_id, $token));
    }
    if (!guest_confirmation_valid($id, $guest_id, $token)) {
        guest_booking_redirect($id, 'email_invalid');
    }
    nocache_headers();
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex, nofollow');
    $content = '<p>Confirmer la réservation pour « ' . esc_html(get_the_title($id)) . ' ».</p>'
        . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
        . '<input type="hidden" name="action" value="es_confirm_guest">'
        . '<input type="hidden" name="trip_id" value="' . esc_attr($id) . '">'
        . '<input type="hidden" name="guest_id" value="' . esc_attr($guest_id) . '">'
        . '<input type="hidden" name="token" value="' . esc_attr($token) . '">'
        . '<button class="button button-large" type="submit">Confirmer ma réservation</button></form>';
    wp_die($content, 'Confirmer une réservation EventShare', ['response' => 200]);
}

add_action('admin_post_es_confirm_guest', __NAMESPACE__ . '\handle_guest_email_confirmation');
add_action('admin_post_nopriv_es_confirm_guest', __NAMESPACE__ . '\handle_guest_email_confirmation');
