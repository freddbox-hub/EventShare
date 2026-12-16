<?php
namespace EventShare;

defined('ABSPATH') || exit;

function saved_member_vehicles($user_id) {
    global $wpdb;
    $key = '_eventshare_saved_vehicle';
    $ids = $wpdb->get_col($wpdb->prepare(
        "SELECT umeta_id FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id ASC",
        $user_id, $key
    ));
    $vehicles = [];
    foreach ($ids as $id) {
        $entry = get_metadata_by_mid('user', $id);
        if ($entry && (int) $entry->user_id === (int) $user_id && $entry->meta_key === $key && is_array($entry->meta_value)) {
            $vehicles[$id] = $entry->meta_value;
        }
    }
    return $vehicles;
}

function member_profile_url() {
    return add_query_arg('profil', '1', calendar_page_url());
}

add_action('template_redirect', function () {
    if (($_GET['profil'] ?? null) !== '1' || !is_singular()) {
        return;
    }
    $page = get_queried_object();
    if (!$page instanceof \WP_Post || !has_shortcode($page->post_content, 'eventshare_calendar')) {
        return;
    }
    nocache_headers();
    $action = $_POST['es_profile_action'] ?? '';
    if ($action === '') {
        return;
    }
    if (!is_user_logged_in()) {
        auth_redirect();
        return;
    }
    $nonce = $_POST['es_profile_nonce'] ?? '';
    if (!is_string($nonce) || !wp_verify_nonce(wp_unslash($nonce), 'es_member_profile')) {
        wp_die('Recharge la page avant de réessayer.', '', ['response' => 403]);
    }
    $user_id = get_current_user_id();
    $read = static function ($field) {
        $value = $_POST[$field] ?? '';
        return is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
    };
    $notice = 'invalid';
    $section = 'es-profile-vehicles';
    if ($action === 'details') {
        $section = 'es-profile-details';
        $name = $read('display_name');
        if ($name !== '') {
            $result = wp_update_user(wp_slash([
                'ID' => $user_id, 'display_name' => $name,
                'first_name' => $read('first_name'), 'last_name' => $read('last_name'),
            ]));
            if (!is_wp_error($result)) {
                update_user_meta($user_id, '_eventshare_phone', $read('phone'));
                $notice = 'details';
            }
        }
    } elseif ($action === 'mail_preferences') {
        $section = 'es-profile-mail';
        $receive_mail = $read('es_receive_mail');
        if (in_array($receive_mail, ['0', '1'], true)
            && (get_user_meta($user_id, '_eventshare_receive_mail', true) === $receive_mail
                || update_user_meta($user_id, '_eventshare_receive_mail', $receive_mail))) {
            $notice = 'mail';
        }
    } elseif (in_array($action, ['vehicle_save', 'vehicle_remove'], true)) {
        $id = absint($read('vehicle_id'));
        $entry = $id ? get_metadata_by_mid('user', $id) : null;
        $owned = $entry && (int) $entry->user_id === $user_id && $entry->meta_key === '_eventshare_saved_vehicle';
        if ($action === 'vehicle_remove') {
            if ($owned && delete_metadata_by_mid('user', $id)) {
                $notice = 'removed';
            }
        } elseif (!$id || $owned) {
            $name = $read('vehicle_name');
            $seats = filter_var($read('vehicle_seats'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
            if ($name !== '' && $seats !== false) {
                $vehicle = ['name' => $name, 'seats' => $seats];
                $saved = $owned
                    ? ($entry->meta_value === $vehicle || update_metadata_by_mid('user', $id, wp_slash($vehicle)))
                    : add_user_meta($user_id, '_eventshare_saved_vehicle', wp_slash($vehicle));
                if ($saved) {
                    $notice = 'vehicle';
                }
            }
        }
    }
    $url = add_query_arg(['profil' => '1', 'es_profile_notice' => $notice], get_permalink($page));
    wp_safe_redirect($url . '#' . $section, 303);
    exit;
});

function render_saved_vehicle_fields($id, $vehicle) {
    ?>
    <form method="post" class="es-profile-form">
        <?php wp_nonce_field('es_member_profile', 'es_profile_nonce'); ?>
        <input type="hidden" name="vehicle_id" value="<?php echo esc_attr($id); ?>">
        <div class="es-profile-fields">
            <label>Nom du véhicule<input name="vehicle_name" maxlength="200" required value="<?php echo esc_attr($vehicle['name'] ?? ''); ?>" placeholder="Ex. Clio 2 rouge"></label>
            <label>Places, conducteur compris<input name="vehicle_seats" type="number" min="1" max="100" required value="<?php echo esc_attr($vehicle['seats'] ?? ''); ?>"></label>
        </div>
        <div class="es-profile-actions">
            <button class="es-cal-button" name="es_profile_action" value="vehicle_save"><?php echo $id ? 'Enregistrer' : 'Ajouter le véhicule'; ?></button>
            <?php if ($id): ?>
                <button class="es-profile-remove" name="es_profile_action" value="vehicle_remove" formnovalidate>Supprimer du profil</button>
            <?php endif; ?>
        </div>
    </form>
    <?php
}


function render_member_activity($calendar_url) {
    global $wpdb;
    $user = wp_get_current_user();
    if (!$user->exists()) {
        $login = wp_login_url(add_query_arg('profil', '1', $calendar_url));
        return '<p><a href="' . esc_url($login) . '">Se connecter pour consulter mon profil</a></p>';
    }

    $participants = table('participants');
    $vehicles = table('vehicles');
    $trips = $wpdb->get_results($wpdb->prepare(
        "SELECT trip.ID, trip.post_author, participant.status AS participation,
                vehicle.name AS vehicle_name, vehicle.status AS vehicle_status
         FROM {$wpdb->posts} trip
         LEFT JOIN $participants participant ON participant.trip_id = trip.ID AND participant.user_id = %d
         LEFT JOIN $vehicles vehicle ON vehicle.trip_id = trip.ID AND vehicle.driver_id = %d
            AND vehicle.status IN ('proposed', 'approved')
         WHERE trip.post_type = 'eventshare_trip' AND trip.post_status = 'publish'
            AND (trip.post_author = %d OR participant.status IN ('registered', 'waiting', 'present', 'absent')
                 OR vehicle.id IS NOT NULL)
         ORDER BY trip.post_date DESC, trip.ID DESC",
        $user->ID, $user->ID, $user->ID
    ));
    $responses = [
        'registered' => 'Inscrit',
        'waiting' => 'En liste d’attente',
        'present' => 'Présent',
        'absent' => 'Absent',
    ];
    ob_start();
    ?>
    <div class="es-calendar es-profile">
        <header class="es-cal-hero">
            <a href="<?php echo esc_url($calendar_url); ?>">← Retour au calendrier</a>
            <h2>Mon profil EventShare</h2>
            <p><?php echo esc_html($user->display_name); ?></p>
        </header>
        <nav class="es-profile-nav" aria-label="Rubriques du profil">
            <a href="#es-profile-details">Mes informations</a>
            <a href="#es-profile-mail"><?php esc_html_e('Notifications', 'eventshare'); ?></a>
            <a href="#es-profile-vehicles">Mes véhicules</a>
            <a href="#es-profile-activity">Mes sorties</a>
        </nav>
        <?php
        $notices = [
            'details' => 'Tes informations ont été enregistrées.',
            'mail' => __('Ta préférence de notification a été enregistrée.', 'eventshare'),
            'vehicle' => 'Le véhicule a été enregistré.',
            'removed' => 'Le véhicule a été supprimé de ton profil.',
            'invalid' => 'Impossible d’enregistrer le changement. Vérifie les informations saisies.',
        ];
        $notice = $_GET['es_profile_notice'] ?? '';
        ?>
        <?php if (is_string($notice) && isset($notices[$notice])): ?>
            <p class="es-profile-notice" role="<?php echo $notice === 'invalid' ? 'alert' : 'status'; ?>"><?php echo esc_html($notices[$notice]); ?></p>
        <?php endif; ?>
        <section class="es-profile-card" id="es-profile-details">
            <h3>Mes informations</h3>
            <form method="post" class="es-profile-form">
                <?php wp_nonce_field('es_member_profile', 'es_profile_nonce'); ?>
                <div class="es-profile-fields">
                    <label>Nom affiché sur les sorties<input name="display_name" maxlength="250" required value="<?php echo esc_attr($user->display_name); ?>"></label>
                    <label>Téléphone (facultatif, privé)<input type="tel" name="phone" autocomplete="tel" value="<?php echo esc_attr(get_user_meta($user->ID, '_eventshare_phone', true)); ?>"></label>
                    <label>Prénom<input name="first_name" autocomplete="given-name" value="<?php echo esc_attr($user->first_name); ?>"></label>
                    <label>Nom<input name="last_name" autocomplete="family-name" value="<?php echo esc_attr($user->last_name); ?>"></label>
                </div>
                <div class="es-profile-actions"><button class="es-cal-button" name="es_profile_action" value="details">Enregistrer mes informations</button></div>
            </form>
        </section>
        <section class="es-profile-card" id="es-profile-mail">
            <h3><?php esc_html_e('Notifications par e-mail', 'eventshare'); ?></h3>
            <form method="post" class="es-profile-form">
                <?php wp_nonce_field('es_member_profile', 'es_profile_nonce'); ?>
                <input type="hidden" name="es_receive_mail" value="0">
                <label>
                    <input type="checkbox" name="es_receive_mail" value="1"<?php checked(member_receives_eventshare_mail($user->ID)); ?>>
                    <?php esc_html_e('Recevoir les e-mails EventShare', 'eventshare'); ?>
                </label>
                <div class="es-profile-actions">
                    <button class="es-cal-button" name="es_profile_action" value="mail_preferences"><?php esc_html_e('Enregistrer ma préférence', 'eventshare'); ?></button>
                </div>
            </form>
        </section>
        <section class="es-profile-card" id="es-profile-vehicles">
            <h3>Mes véhicules</h3>
            <p>Retrouve tes véhicules enregistrés lorsque tu proposes une voiture sur une sortie.</p>
            <?php foreach (saved_member_vehicles($user->ID) as $id => $vehicle): ?>
                <details class="es-profile-vehicle">
                    <summary><?php echo esc_html($vehicle['name']); ?> · <?php echo esc_html(sprintf(_n('%d place', '%d places', $vehicle['seats'], 'eventshare'), $vehicle['seats'])); ?></summary>
                    <?php render_saved_vehicle_fields($id, $vehicle); ?>
                </details>
            <?php endforeach; ?>
            <details class="es-profile-vehicle">
                <summary>Ajouter un véhicule</summary>
                <?php render_saved_vehicle_fields(0, []); ?>
            </details>
        </section>
        <section class="es-profile-card" id="es-profile-activity">
        <h3>Mes sorties</h3>
        <?php if (!$trips): ?>
            <p>Aucune sortie organisée, participation ou proposition de véhicule.</p>
        <?php else: ?>
            <div class="es-profile-table" role="region" aria-label="Mes sorties" tabindex="0">
                <table>
                    <thead><tr>
                        <th scope="col">Sortie</th>
                        <th scope="col">Organisation</th>
                        <th scope="col">Ma participation</th>
                        <th scope="col">Mon véhicule</th>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($trips as $trip):
                            [$start, $end] = trip_date_span($trip->ID);
                            ?>
                            <tr>
                                <th scope="row">
                                    <a href="<?php echo esc_url(get_permalink($trip->ID)); ?>"><?php echo esc_html(get_the_title($trip->ID)); ?></a>
                                    <?php if ($start): ?><br><?php echo esc_html(trip_date_label($start, $end)); ?><?php endif; ?>
                                </th>
                                <td><?php echo esc_html((int) $trip->post_author === $user->ID
                                    ? 'Tu organises' : get_the_author_meta('display_name', $trip->post_author)); ?></td>
                                <td><?php echo esc_html($responses[$trip->participation] ?? '—'); ?></td>
                                <td><?php echo esc_html($trip->vehicle_status
                                    ? $trip->vehicle_name . ' · ' . ($trip->vehicle_status === 'approved' ? 'Validé' : 'À valider')
                                    : '—'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        </section>
    </div>
    <?php
    return ob_get_clean();
}
add_action('admin_menu', function () {
    add_submenu_page(
        trip_admin_parent(),
        'Activité des membres',
        'Activité des membres',
        trip_admin_section_capability(),
        'eventshare-member-activity',
        __NAMESPACE__ . '\render_admin_member_activity'
    );
});

function render_admin_member_activity() {
    if (!can_moderate_eventshare()) {
        return;
    }
    global $wpdb;
    $participants = table('participants');
    $vehicles = table('vehicles');
    $activity = $wpdb->get_results(
        "SELECT member.ID AS user_id, member.display_name, activity.trip_id,
                activity.kind, activity.status, activity.vehicle_name
         FROM (
             SELECT post_author AS user_id, ID AS trip_id, 'organized' AS kind,
                    '' AS status, '' AS vehicle_name
             FROM {$wpdb->posts} WHERE post_type = 'eventshare_trip' AND post_status = 'publish'
             UNION ALL
             SELECT user_id, trip_id, 'participation', status, ''
             FROM $participants WHERE status IN ('registered', 'waiting', 'present', 'absent')
             UNION ALL
             SELECT driver_id, trip_id, 'vehicle', status, name
             FROM $vehicles WHERE status IN ('proposed', 'approved')
         ) activity
         JOIN {$wpdb->users} member ON member.ID = activity.user_id
         JOIN {$wpdb->posts} trip ON trip.ID = activity.trip_id
         WHERE trip.post_type = 'eventshare_trip' AND trip.post_status = 'publish'
         ORDER BY member.display_name, member.ID, trip.post_date DESC, trip.ID DESC"
    );
    $members = [];
    foreach ($activity as $item) {
        $members[$item->user_id]['name'] = $item->display_name;
        $members[$item->user_id][$item->kind][] = $item;
    }
    $columns = [
        'organized' => 'Sorties organisées',
        'participation' => 'Participations',
        'vehicle' => 'Véhicules proposés',
    ];
    $statuses = [
        'registered' => 'Inscrit',
        'waiting' => 'En liste d’attente',
        'present' => 'Présent',
        'absent' => 'Absent',
        'proposed' => 'À valider',
        'approved' => 'Validé',
    ];
    ?>
    <div class="wrap">
        <h1>Activité des membres</h1>
        <?php if (!$members): ?>
            <p>Aucune activité enregistrée sur les sorties publiées.</p>
        <?php else: ?>
            <table class="widefat striped">
                <thead><tr>
                    <th scope="col">Membre</th>
                    <?php foreach ($columns as $label): ?><th scope="col"><?php echo esc_html($label); ?></th><?php endforeach; ?>
                </tr></thead>
                <tbody>
                    <?php foreach ($members as $id => $member): ?>
                        <tr>
                            <th scope="row">
                                <?php if ($profile_link = get_edit_user_link($id)): ?>
                                    <a href="<?php echo esc_url($profile_link); ?>"><?php echo esc_html($member['name']); ?></a>
                                <?php else: ?>
                                    <?php echo esc_html($member['name']); ?>
                                <?php endif; ?>
                            </th>
                            <?php foreach ($columns as $kind => $label): ?>
                                <td>
                                    <?php $entries = $member[$kind] ?? []; ?>
                                    <?php if ($entries): ?>
                                        <details>
                                            <summary><?php echo esc_html(number_format_i18n(count($entries))); ?> <span class="screen-reader-text"><?php echo esc_html($label); ?></span></summary>
                                            <ul>
                                                <?php foreach ($entries as $entry): ?>
                                                    <li>
                                                        <a href="<?php echo esc_url(get_permalink($entry->trip_id)); ?>"><?php echo esc_html(get_the_title($entry->trip_id)); ?></a>
                                                        <?php if ($entry->vehicle_name !== ''): ?> · <?php echo esc_html($entry->vehicle_name); ?><?php endif; ?>
                                                        <?php if (isset($statuses[$entry->status])): ?> · <?php echo esc_html($statuses[$entry->status]); ?><?php endif; ?>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </details>
                                    <?php else: ?>0<?php endif; ?>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php
}
