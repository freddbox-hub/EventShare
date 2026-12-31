<?php
namespace EventShare;

defined('ABSPATH') || exit;

add_action('init', function () {
    if (get_option('es_guest_schema') === '1') {
        return;
    }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $name = table('guests');
    $charset = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $name (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        trip_id bigint unsigned NOT NULL,
        name varchar(120) NOT NULL,
        email varchar(190) DEFAULT NULL,
        status varchar(20) NOT NULL,
        queued_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY trip_email (trip_id,email),
        KEY trip_status (trip_id,status,queued_at)
    ) ENGINE=InnoDB $charset;");
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name))) === $name) {
        update_option('es_guest_schema', '1');
    }
}, 5);

function guest_booking_open($id) {
    return get_post_meta($id, '_es_guest_booking', true) === '1';
}

function guest_inviter_key($guest_id) {
    return '_es_guest_invited_by_' . (int) $guest_id;
}

function guest_sponsor($id, $guest_id) {
    $account = (int) (get_post_meta($id, '_es_guest_sponsor_' . $guest_id, true)
        ?: get_post_meta($id, guest_inviter_key($guest_id), true));
    return $account && get_userdata($account) ? $account : 0;
}

function guests_need_carpool($id, $state) {
    return $state['mode'] === 'event' && trip_carpool_enabled($id, $state);
}

function can_manage_guests($id) {
    return owner($id) || current_user_can('moderate_comments') || current_user_can('eventshare_manage_guests');
}

function trip_carpool_enabled($id, $state) {
    return registration_mode($id) === 'internal' && ($state['mode'] === 'vehicles' || get_post_meta($id, '_es_no_carpool', true) !== '1');
}

function can_activate_trip_carpool($id, $state) {
    return false; // Seul le formulaire de modification peut réactiver le covoiturage.
}

function member_carpool_preference($id, $user_id) {
    return get_post_meta($id, '_es_carpool_member_' . $user_id, true);
}

function event_carpool_summary($id, $participants, $vehicles, $guests = null) {
    $participants = array_values(array_filter($participants, static fn($person) => in_array($person['status'], ['registered', 'present'], true)));
    usort($participants, static fn($a, $b) => [$a['queued_at'], (int) $a['id']] <=> [$b['queued_at'], (int) $b['id']]);
    $eligible = array_fill_keys(array_column($participants, 'user_id'), true);
    $drivers = [];
    $free = 0;
    foreach ($vehicles as $vehicle) {
        $driver = (int) $vehicle['driver_id'];
        if (!isset($eligible[$driver]) || !in_array($vehicle['status'], ['proposed', 'approved'], true)) {
            continue;
        }
        $drivers[$driver] = $vehicle['status'] === 'approved' ? 'Propose sa voiture' : 'Conducteur · Véhicule à valider';
        if ($vehicle['status'] === 'approved') {
            $free += max(0, (int) $vehicle['seats'] - 1);
        }
    }
    $statuses = $guest_statuses = $queue = [];
    foreach ($participants as $person) {
        $user_id = (int) $person['user_id'];
        $preference = member_carpool_preference($id, $user_id);
        if (isset($drivers[$user_id])) {
            $statuses[$user_id] = $drivers[$user_id];
        } elseif ($preference !== '1') {
            $statuses[$user_id] = $preference === '0' ? 'Vient par ses propres moyens' : 'Transport non renseigné';
        } else {
            $queue[] = ['user_id' => $user_id, 'id' => (int) $person['id'], 'queued_at' => $person['queued_at']];
        }
    }
    foreach ($guests ?? guest_participant_rows($id) as $guest) {
        if (in_array($guest['status'], ['registered', 'present'], true)) {
            $queue[] = ['guest_id' => (int) $guest['id'], 'id' => (int) $guest['id'], 'queued_at' => $guest['queued_at']];
        }
    }
    usort($queue, static fn($a, $b) =>
        [$a['queued_at'], isset($a['guest_id']), $a['id']] <=> [$b['queued_at'], isset($b['guest_id']), $b['id']]);
    foreach ($queue as $person) {
        $status = $free > 0 ? 'Place en voiture attribuée' : 'En attente d’une place en voiture';
        $free = max(0, $free - 1);
        if (isset($person['guest_id'])) {
            $guest_statuses[$person['guest_id']] = $status;
        } else {
            $statuses[$person['user_id']] = $status;
        }
    }
    return ['free' => $free, 'statuses' => $statuses, 'guests' => $guest_statuses];
}

function trip_expenses_enabled($id) {
    return registration_mode($id) === 'internal' && expense_module_enabled() && get_post_meta($id, '_es_no_expenses', true) !== '1';
}

function guest_participant_rows($id) {
    global $wpdb;
    return $wpdb->get_results($wpdb->prepare(
        'SELECT id, name AS guest_name, status, queued_at FROM ' . table('guests') . " WHERE trip_id=%d AND status IN ('registered','waiting','present','absent') ORDER BY queued_at,id", $id
    ), ARRAY_A);
}

function guest_count($id, $status) {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare(
        'SELECT COUNT(*) FROM ' . table('guests') . ' WHERE trip_id=%d AND status=%s',
        $id, $status
    ));
}

function guests_with_car_seat($id, $state, $guests) {
    if (!guests_need_carpool($id, $state)) {
        return array_map('intval', array_column($guests, 'id'));
    }
    return array_keys(array_filter(
        event_carpool_summary($id, rows('participants', $id), rows('vehicles', $id), $guests)['guests'],
        static fn($status) => $status === 'Place en voiture attribuée'
    ));
}

function handle_guest_booking() {
    global $wpdb;
    if (!is_user_logged_in()) {
        wp_die('Connecte-toi pour inscrire un invité.', '', ['response' => 403]);
    }
    $id = absint($_POST['trip_id'] ?? 0);
    $action = $_POST['es_guest_action'] ?? '';
    $nonce = $_POST['es_guest_nonce'] ?? '';
    if (get_post_type($id) !== 'eventshare_trip' || get_post_status($id) !== 'publish'
        || !is_string($nonce) || !wp_verify_nonce(wp_unslash($nonce), 'es_guest_' . $id)) {
        wp_die('Le formulaire de réservation a expiré.', '', ['response' => 403]);
    }
    $manager = can_manage_guests($id);
    $name = isset($_POST['guest_name']) && is_string($_POST['guest_name']) ? sanitize_text_field(wp_unslash($_POST['guest_name'])) : '';
    $raw_email = isset($_POST['guest_email']) && is_string($_POST['guest_email']) ? trim(wp_unslash($_POST['guest_email'])) : '';
    $email = $raw_email ? strtolower(sanitize_email($raw_email)) : null;
    $notice = 'invalid';
    $mail = null;
    $guest_notice_name = '';
    $before = $after = null;
    $guests = table('guests');
    try {
        write($wpdb->query('START TRANSACTION'));
        $state = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . table('state') . ' WHERE trip_id=%d FOR UPDATE', $id), ARRAY_A);
        wp_cache_delete($id, 'post_meta');
        if (!$state || registration_mode($id) !== 'internal' || !in_array($state['status'], ['open', 'full'], true)
            || ($action === 'add' && (!trip_registration_open($id, $state) || !guest_booking_open($id)))
            || (!$manager && $action !== 'add')) {
            throw new \RuntimeException();
        }
        $before = trip_notification_snapshot($id, $state);
        if ($action === 'remove' && $manager) {
            $guest_id = absint($_POST['guest_id'] ?? 0);
            $removed_name = $wpdb->get_var($wpdb->prepare("SELECT name FROM $guests WHERE id=%d AND trip_id=%d", $guest_id, $id));
            if ($wpdb->delete($guests, ['id' => $guest_id, 'trip_id' => $id])) {
                $guest_notice_name = $removed_name ?: '';
                delete_post_meta($id, guest_confirmation_key($guest_id));
                delete_post_meta($id, guest_inviter_key($guest_id));
                delete_post_meta($id, '_es_guest_sponsor_' . $guest_id);
            } elseif ($wpdb->last_error) {
                throw new \RuntimeException();
            }
            reconcile($id, $state);
            $notice = 'removed';
        } elseif ($action === 'add' && preg_match('/^.{1,120}$/uD', $name)
            && ($manager || $email) && (!$raw_email || ($email && strlen($email) <= 190 && is_email($email)))
            && empty($_POST['guest_website'])) {
            $duplicate = $email ? $wpdb->get_row($wpdb->prepare(
                "SELECT id, status FROM $guests WHERE trip_id=%d AND email=%s", $id, $email
            ), ARRAY_A) : null;
            if ($duplicate && $duplicate['status'] !== 'pending_email') {
                $notice = $manager ? 'duplicate' : 'recorded';
            } else {
                $verify_email = !$manager && eventshare_options()['guest_email_confirmation'];
                $guest_id = (int) ($duplicate['id'] ?? 0);
                if ($verify_email && $guest_id && (int) (get_post_meta($id, guest_confirmation_key($guest_id), true)['sent_at'] ?? 0) > time() - MINUTE_IN_SECONDS) {
                    $notice = 'email_pending';
                } elseif ($verify_email && !allow_guest_confirmation_email()) {
                    $notice = 'email_limit';
                } else {
                    $data = ['name' => $name, 'email' => $email, 'status' => $verify_email ? 'pending_email' : 'waiting',
                        'queued_at' => current_time('mysql', true)];
                    if ($guest_id) {
                        write($wpdb->update($guests, $data, ['id' => $guest_id, 'trip_id' => $id]));
                    } else {
                        write($wpdb->insert($guests, ['trip_id' => $id] + $data));
                        $guest_id = $wpdb->insert_id;
                        if (is_user_logged_in()) {
                            write(add_post_meta($id, guest_inviter_key($guest_id), get_current_user_id(), true));
                        }
                    }
                    if ($verify_email) {
                        $token = bin2hex(random_bytes(32));
                        write(update_post_meta($id, guest_confirmation_key($guest_id), [
                            'hash' => hash('sha256', $token), 'sent_at' => time(),
                        ]));
                        $mail = [$email, $guest_id, $token];
                        $notice = 'email_pending';
                    } else {
                        delete_post_meta($id, guest_confirmation_key($guest_id));
                        $notice = assign_guest_place($id, $guest_id, $state);
                        $guest_notice_name = $name;
                    }
                }
            }
        }
        $after = $before ? trip_notification_snapshot($id, state($id)) : null;
        write($wpdb->query('COMMIT'));
    } catch (\Throwable $error) {
        $wpdb->query('ROLLBACK');
        wp_cache_delete($id, 'post_meta');
        $notice = 'invalid';
        $mail = null;
    }
    if ($notice !== 'invalid') {
        notify_trip_changes($id, $before, $after);
        if ($guest_notice_name !== '') {
            guest_registration_notice($id, $notice, $guest_notice_name);
        }
    }
    if ($mail && !send_guest_confirmation_email($id, ...$mail)) {
        $notice = 'email_error';
    }
    guest_booking_redirect($id, $notice);
}
add_action('admin_post_es_guest_booking', __NAMESPACE__ . '\handle_guest_booking');
add_action('admin_post_nopriv_es_guest_booking', __NAMESPACE__ . '\handle_guest_booking');

function guest_fields($id, $action) {
    wp_nonce_field('es_guest_' . $id, 'es_guest_nonce', false);
    printf('<input type="hidden" name="action" value="es_guest_booking"><input type="hidden" name="trip_id" value="%d"><input type="hidden" name="es_guest_action" value="%s">',
        $id, esc_attr($action));
}

function render_guest_booking($id, $state, $guests) {
    $manager = can_manage_guests($id);
    $open = in_array($state['status'], ['open', 'full'], true);
    $registration_open = trip_registration_open($id, $state);

    $url = admin_url('admin-post.php');
    $notices = [
        'registered' => 'Réservation enregistrée. La place est confirmée.',
        'waiting' => 'Réservation enregistrée sur la liste d’attente.',
        'recorded' => 'Aucune nouvelle réservation n’a été créée. Une demande déjà associée à cette adresse est conservée.',
        'email_pending' => 'Un lien de confirmation a été envoyé à l’invité. Après confirmation, sa réservation apparaîtra dans la liste des participants ou en attente.',
        'email_error' => 'L’e-mail n’a pas pu être envoyé. Réessaie dans une minute ou contacte l’organisateur.',
        'email_limit' => 'Trop de demandes d’e-mail. Réessaie dans quelques minutes.',
        'email_invalid' => 'Le lien a expiré, a déjà été utilisé ou les inscriptions sont fermées.',
        'duplicate' => 'Une réservation existe déjà pour cette adresse.',
        'removed' => 'Réservation retirée.',
        'invalid' => 'La réservation n’a pas pu être enregistrée. Vérifie les informations ou l’ouverture des inscriptions.',
    ];
    $notice = $_GET['reservation'] ?? '';
    $has_notice = is_string($notice) && isset($notices[$notice]);
    $accept_guests = is_user_logged_in() && $registration_open && guest_booking_open($id);
    if (!$accept_guests && !($manager && $guests) && !$has_notice) {
        return;
    }
    ?>
    <section class="es-card" aria-labelledby="es-guest-booking">
        <h2 id="es-guest-booking"><?php echo $manager ? 'Invités' : (is_user_logged_in() ? 'Inscrire un invité' : 'Réservation sans compte'); ?></h2>
        <?php if ($has_notice): ?>
            <p role="status"><?php echo esc_html($notices[$notice]); ?></p>
        <?php endif; ?>
        <?php if ($manager && $guests): ?>
            <ul>
                <?php foreach ($guests as $guest): ?>
                    <li>
                        <?php echo esc_html($guest['name'] . ($guest['email'] ? ' · ' . $guest['email'] : '') . ' · ' . (['registered' => 'Inscrit', 'pending_email' => 'E-mail à confirmer', 'present' => 'Présent', 'absent' => 'Absent'][$guest['status']] ?? 'En attente')); ?>
                        <?php $inviter = (int) get_post_meta($id, guest_inviter_key($guest['id']), true); ?>
                        <?php if ($inviter && ($inviter_name = get_the_author_meta('display_name', $inviter))): ?>
                            <small><?php echo esc_html(' · Ajouté par ' . $inviter_name); ?></small>
                        <?php endif; ?>
                        <?php if (!$inviter && ($sponsor = guest_sponsor($id, $guest['id']))): ?>
                            <small><?php echo esc_html(' · Frais suivis par ' . get_the_author_meta('display_name', $sponsor)); ?></small>
                        <?php elseif (!guest_sponsor($id, $guest['id']) && in_array($state['status'], ['open', 'full', 'closed'], true)): ?>
                            <?php $members = get_users(['orderby' => 'display_name', 'fields' => ['ID', 'display_name']]); ?>
                            <form class="es-form es-inline" data-return-to="es-guest-booking">
                                <?php action_fields('guest_sponsor', $guest['id']); ?>
                                <label>Membre qui prend en charge les frais
                                    <select name="user" required><option value="">Choisir un membre</option>
                                        <?php foreach ($members as $account): ?><option value="<?php echo esc_attr($account->ID); ?>"><?php echo esc_html($account->display_name); ?></option><?php endforeach; ?>
                                    </select>
                                </label>
                                <button class="es-button es-secondary">Enregistrer le membre</button><?php action_feedback(); ?>
                            </form>
                        <?php endif; ?>
                        <?php if ($open): ?>
                            <form method="post" class="es-inline" action="<?php echo esc_url($url); ?>">
                                <?php guest_fields($id, 'remove'); ?>
                                <input type="hidden" name="guest_id" value="<?php echo esc_attr($guest['id']); ?>">
                                <button class="es-button es-secondary" type="submit">Retirer la réservation</button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($accept_guests): ?>
            <?php if (!$manager && eventshare_options()['guest_email_confirmation']): ?>
                <p>L’invité recevra un lien pour confirmer sa réservation.</p>
            <?php endif; ?>
            <?php if (trip_carpool_enabled($id, $state)): ?><p>Chaque invité a besoin d’une place en voiture.</p><?php endif; ?>
            <form method="post" class="es-rsvp-form es-task-form" action="<?php echo esc_url($url); ?>">
                <?php guest_fields($id, 'add'); ?>
                <label>Nom du participant <input name="guest_name" maxlength="120" type="text" autocomplete="name" required></label>
                <label>Adresse e-mail<?php if ($manager): ?> (facultative)<?php endif; ?>
                    <input name="guest_email" maxlength="190" type="email" autocomplete="email"<?php if (!$manager): ?> required<?php endif; ?>>
                </label>
                <input type="hidden" name="guest_website" value="">
                <button class="es-button" type="submit"><?php echo $manager ? 'Réserver pour un invité' : 'Réserver une place'; ?></button>
            </form>
        <?php endif; ?>
    </section>
    <?php
}
