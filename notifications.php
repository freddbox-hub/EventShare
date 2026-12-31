<?php
namespace EventShare;

defined('ABSPATH') || exit;

const MAIL_HOOK = 'eventshare_send_notification_batch';
const REGISTRATION_DEADLINE_HOOK = 'eventshare_registration_deadline';

function notification_types() {
    return [
        'publication' => 'Nouvelle sortie publiée · tous les membres',
        'registration' => 'Inscription, liste d’attente ou désistement · organisateur',
        'vehicle' => 'Véhicule proposé ou modifié · organisateur',
        'place' => 'Place attribuée ou perdue · membre concerné',
        'trip' => 'État de la sortie et changements de rendez-vous · inscrits',
        'refund' => 'Partage des frais finalisé ou rouvert · personnes concernées',
        'discussion' => 'Nouveau message · membres ayant répondu et organisateur, hors auteur',
    ];
}

function notification_enabled($type) {
    $settings = eventshare_options();
    return !empty($settings['mail_enabled']) && !empty($settings['mail_types'][$type])
        && isset(notification_types()[$type]);
}

function deliver_eventshare_mail($recipient, $subject, $body, $force_test = false, $html = false) {
    if (!is_email($recipient)) {
        return false;
    }
    if ($force_test || eventshare_options()['mail_test_mode']) {
        $admin_address = get_option('admin_email');
        if (!is_email($admin_address)) {
            return false;
        }
        $body = $html
            ? '<p>' . esc_html('Destinataire prévu : ' . $recipient) . '</p>' . $body
            : 'Destinataire prévu : ' . $recipient . "\n\n" . $body;
        $recipient = $admin_address;
        $subject = '[Test EventShare] ' . $subject;
    }
    try {
        $headers = $html ? ['Content-Type: text/html; charset=UTF-8'] : [];
        return (bool) wp_mail($recipient, $subject, $body, $headers);
    } catch (\Throwable $error) {
        return false;
    }
}

function member_receives_eventshare_mail($user_id) {
    return get_user_meta($user_id, '_eventshare_receive_mail', true) !== '0';
}

function queue_trip_notification($type, $id, $recipients, $label, $body = '', $anchor = '') {
    if (!notification_enabled($type) || get_post_status($id) !== 'publish') {
        return;
    }
    $recipients = array_values(array_filter(array_unique(array_map('intval', $recipients))));
    $subject = $type === 'publication'
        ? publication_subject(eventshare_options()['mail_appearance'], $id)
        : sanitize_text_field($label . ' — ' . get_the_title($id));
    $body = trim($body) . "\n\n" . get_permalink($id) . $anchor;
    $test = (bool) eventshare_options()['mail_test_mode'];
    foreach (array_chunk($recipients, 20) as $index => $batch) {
        wp_schedule_single_event(time() + $index * MINUTE_IN_SECONDS, MAIL_HOOK,
            [$type, $id, $batch, $subject, trim($body), wp_generate_uuid4(), 0, $test]);
    }
}

add_action(MAIL_HOOK, static function ($type, $id, $recipients, $subject, $body, $batch, $attempt, $test) {
    if (!notification_enabled($type) || get_post_status($id) !== 'publish') {
        return;
    }
    $appearance = eventshare_options()['mail_appearance'];
    if ($type === 'publication') {
        $message = publication_email($appearance, $id);
    } else {
        $url = get_permalink($id);
        $label = __('Voir la sortie', 'eventshare');
        if ($type === 'discussion') {
            $url .= '#es-discussion';
            $label = __('Voir la discussion', 'eventshare');
        }
        $text = str_ends_with($body, "\n\n" . $url) ? substr($body, 0, -strlen($url) - 2) : $body;
        $message = render_notification_email(wpautop(make_clickable(esc_html($text))), $appearance, $url, $label);
    }

    $failed = [];
    foreach ($recipients as $user_id) {
        if (!member_receives_eventshare_mail($user_id)) {
            continue;
        }
        $user = get_userdata($user_id);
        if ($user && is_email($user->user_email) && !deliver_eventshare_mail($user->user_email, $subject, $message, $test, true)) {
            $failed[] = $user_id;
        }
    }
    if ($failed && $attempt < 2) {
        wp_schedule_single_event(time() + 5 * MINUTE_IN_SECONDS, MAIL_HOOK,
            [$type, $id, $failed, $subject, $body, $batch, $attempt + 1, $test]);
    }
}, 10, 8);

function notify_trip_publication($id) {
    schedule_registration_deadline($id);
    if (notification_enabled('publication') && add_post_meta($id, '_es_publication_announced', '1', true)) {
        queue_trip_notification('publication', $id, get_users(['fields' => 'ID']),
            'Nouvelle sortie', 'Une nouvelle sortie a été publiée sur le calendrier.');
    }
}

function schedule_registration_deadline($id) {
    $deadline = trip_registration_deadline($id);
    $state = state($id);
    if (get_post_status($id) !== 'publish' || !$deadline || $deadline->getTimestamp() <= time()
        || !$state || !trip_registration_open($id, $state, true)) {
        return;
    }
    $arguments = [$id, $deadline->getTimestamp()];
    if (!wp_next_scheduled(REGISTRATION_DEADLINE_HOOK, $arguments)) {
        wp_schedule_single_event($deadline->getTimestamp(), REGISTRATION_DEADLINE_HOOK, $arguments);
    }
}

add_action(REGISTRATION_DEADLINE_HOOK, static function ($id, $timestamp) {
    $state = state($id);
    $deadline = trip_registration_deadline($id);
    if (registration_mode($id) !== 'internal' || !notification_enabled('trip') || !$state || !in_array($state['status'], ['open', 'full'], true)
        || get_post_meta($id, '_es_registration_closed', true) === '1'
        || !$deadline || $deadline->getTimestamp() !== $timestamp || time() < $timestamp) {
        return;
    }
    queue_trip_notification('trip', $id, notification_members(array_column(rows('participants', $id), 'status', 'user_id')),
        'Inscriptions fermées automatiquement', 'La date limite d’inscription est passée.', '#es-participation');
}, 10, 2);

add_action('update_option_eventshare_options', static function ($before, $after) {
    if (empty($after['mail_enabled']) || empty($after['mail_types']['trip'])
        || (!empty($before['mail_enabled']) && !empty($before['mail_types']['trip']))) {
        return;
    }
    foreach (get_posts(['post_type' => 'eventshare_trip', 'post_status' => 'publish', 'fields' => 'ids', 'numberposts' => -1]) as $id) {
        schedule_registration_deadline($id);
    }
}, 10, 2);

function notification_members($participants, $include_waiting = false) {
    $statuses = ['registered', 'present', 'absent'];
    if ($include_waiting) {
        $statuses[] = 'waiting';
    }
    return array_keys(array_intersect($participants, $statuses));
}

function guest_registration_notice($id, $notice, $guest_name = '') {
    if (!in_array($notice, ['registered', 'waiting', 'removed'], true)) {
        return;
    }
    $title = ['registered' => 'Invité inscrit', 'waiting' => 'Invité en liste d’attente', 'removed' => 'Réservation d’un invité retirée'][$notice];
    queue_trip_notification('registration', $id, [(int) get_post_field('post_author', $id)], $title,
        $guest_name, '#es-guest-booking');
}

function trip_notification_snapshot($id, $state) {
    if (!$state || !array_filter(['registration', 'vehicle', 'place', 'trip', 'refund'], __NAMESPACE__ . '\notification_enabled')) {
        return null;
    }
    $participants = rows('participants', $id);
    $carpool = notification_enabled('place') && $state['mode'] === 'event' && trip_carpool_enabled($id, $state)
        ? event_carpool_summary($id, $participants, rows('vehicles', $id)) : [];
    return [
        'status' => $state['status'],
        'registration_closed' => get_post_meta($id, '_es_registration_closed', true) === '1',
        'meeting' => array_map(static fn($field) => get_post_meta($id, '_es_meeting_' . $field, true),
            ['date', 'end_date', 'time', 'place_id', 'place', 'details', 'map']),
        'participants' => array_column($participants, 'status', 'user_id'),
        'vehicle_proposals' => notification_enabled('vehicle')
            ? array_column(array_filter(rows('vehicles', $id), static fn($vehicle) => in_array($vehicle['status'], ['proposed', 'approved'], true)), null, 'driver_id') : [],
        'carpool' => $carpool['statuses'] ?? [],
        'guest_carpool' => $carpool['guests'] ?? [],
        'transfers' => notification_enabled('refund') && $state['status'] === 'settled' ? rows('transfers', $id) : [],
    ];
}

function notify_trip_changes($id, $before, $after, $action = '', $actor = 0) {
    if (!$before || !$after) {
        return;
    }
    if ($action === 'join' || $action === 'join_vehicle') {
        $old = $before['participants'][$actor] ?? '';
        $new = $after['participants'][$actor] ?? '';
        $labels = [
            'registered' => 'Nouvelle inscription',
            'waiting' => 'Nouvelle demande en liste d’attente',
            'cancelled' => 'Désistement',
            'refused' => 'Participation déclinée',
        ];
        if ($old !== $new && isset($labels[$new])) {
            queue_trip_notification('registration', $id, [(int) get_post_field('post_author', $id)],
                $labels[$new], get_the_author_meta('display_name', $actor), '#es-participation');
        }
    }
    if ($action === 'vehicle' || $action === 'join_vehicle') {
        $organizer = (int) get_post_field('post_author', $id);
        foreach ($after['vehicle_proposals'] as $driver_id => $vehicle) {
            $previous = $before['vehicle_proposals'][$driver_id] ?? [];
            if ($actor !== $organizer && (($previous['name'] ?? '') !== $vehicle['name']
                || ($previous['seats'] ?? '') !== $vehicle['seats'])) {
                queue_trip_notification('vehicle', $id, [$organizer], $vehicle['status'] === 'proposed' ? 'Véhicule à valider' : 'Véhicule proposé',
                    get_the_author_meta('display_name', $driver_id) . ' propose « ' . $vehicle['name'] . ' » (' . $vehicle['seats'] . ' places, conducteur compris).',
                    '#es-vehicles');
            }
        }
    }
    foreach ($after['participants'] as $user_id => $new) {
        $old = $before['participants'][$user_id] ?? '';
        if ($old === 'waiting' && $new === 'registered') {
            queue_trip_notification('place', $id, [$user_id], 'Place à la sortie confirmée',
                'Ta place sur la liste principale est confirmée.', '#es-participation');
        }
        $carpool = $after['carpool'][$user_id] ?? '';
        $previous_carpool = $before['carpool'][$user_id] ?? '';
        if ($carpool !== $previous_carpool && $carpool === 'Place en voiture attribuée') {
            queue_trip_notification('place', $id, [$user_id], 'Place en voiture attribuée', $carpool . '.', '#es-rsvp');
        } elseif ($previous_carpool === 'Place en voiture attribuée' && $carpool === 'En attente d’une place en voiture') {
            queue_trip_notification('place', $id, [$user_id], 'Place en voiture à retrouver', $carpool . '.', '#es-rsvp');
        }
    }
    if ($before['guest_carpool'] !== $after['guest_carpool']) {
        foreach (guest_participant_rows($id) as $guest) {
            $guest_id = $guest['id'];
            $old = $before['guest_carpool'][$guest_id] ?? '';
            $new = $after['guest_carpool'][$guest_id] ?? '';
            if ($old !== $new && ($new === 'Place en voiture attribuée'
                || ($old === 'Place en voiture attribuée' && $new === 'En attente d’une place en voiture'))) {
                queue_trip_notification('place', $id, [guest_sponsor($id, $guest_id)], 'Covoiturage de ton invité',
                    $guest['guest_name'] . ' · ' . $new, '#es-participation');
            }
        }
    }

    $status_labels = ['closed' => 'Sortie clôturée', 'cancelled' => 'Sortie annulée', 'archived' => 'Sortie archivée'];
    if ($before['status'] !== $after['status'] && isset($status_labels[$after['status']])) {
        $label = $status_labels[$after['status']];
        queue_trip_notification('trip', $id, notification_members($before['participants'], $after['status'] === 'cancelled'), $label, $label . '.');
    } elseif ($before['registration_closed'] !== $after['registration_closed']) {
        $label = $after['registration_closed'] ? 'Inscriptions fermées' : 'Inscriptions rouvertes';
        queue_trip_notification('trip', $id, notification_members($after['participants']), $label, $label . '.', '#es-participation');
    }
    if ($before['meeting'] !== $after['meeting']) {
        schedule_registration_deadline($id);
        [$start, $end] = trip_date_span($id);
        $time = get_post_meta($id, '_es_meeting_time', true);
        $details = trim(trip_date_label($start, $end) . ' ' . str_replace(':', ' h ', $time) . "\n"
            . get_post_meta($id, '_es_meeting_place', true));
        queue_trip_notification('trip', $id, notification_members($after['participants'], true),
            'Rendez-vous modifié', $details, '#es-meeting');
    }

    if ($action === 'settle' || $action === 'settlement_reopen') {
        $transfers = $action === 'settle' ? $after['transfers'] : $before['transfers'];
        $label = $action === 'settle' ? 'Partage des frais finalisé' : 'Partage des frais rouvert';
        queue_trip_notification('refund', $id, array_merge(array_column($transfers, 'from_user_id'), array_column($transfers, 'to_user_id')),
            $label, 'Consulte la fiche pour voir la situation de tes remboursements.', '#es-refunds');
    }
}

function notify_discussion_message($id, $actor, $message) {
    if (!notification_enabled('discussion')) {
        return;
    }
    $participants = array_column(rows('participants', $id), 'status', 'user_id');
    $recipients = array_keys(array_intersect($participants, discussion_response_statuses()));
    $recipients[] = (int) get_post_field('post_author', $id);
    queue_trip_notification('discussion', $id, array_diff($recipients, [$actor]), 'Nouveau message dans la discussion',
        get_the_author_meta('display_name', $actor) . "\n\n" . $message, '#es-discussion');
}
