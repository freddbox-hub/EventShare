<?php
namespace EventShare;

defined('ABSPATH') || exit;

function trip_editor_requested() {
    return is_singular('eventshare_trip') && (
        ($_GET['modifier-sortie'] ?? null) === '1' || ($_GET['modifier-rendez-vous'] ?? null) === '1'
    );
}

function trip_editor_url($id) {
    return add_query_arg('modifier-sortie', '1', get_permalink($id)) . '#es-edit-trip';
}

function trip_editor_fields($id, $submitted = false) {
    if ($submitted) {
        return proposal_values();
    }
    $post = get_post($id);
    $fixed_fee = (int) get_post_meta($id, '_es_fixed_fee', true);
    return registration_fields($id) + [
        'registration' => 'internal', 'external_url' => '', 'external_label' => '',
        'fixed_fee' => $fixed_fee ? number_format($fixed_fee / 100, 2, '.', '') : '',
        'fixed_fee_active' => $fixed_fee ? '1' : '',
        'fixed_fee_locked' => (bool) fixed_fee_payments($id),
        'title' => $post->post_title,
        'category' => trip_category($id)->term_id ?? 0,
        'description' => html_entity_decode(wp_strip_all_tags($post->post_content), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'date' => get_post_meta($id, '_es_meeting_date', true),
        'end_date' => get_post_meta($id, '_es_meeting_end_date', true),
        'time' => get_post_meta($id, '_es_meeting_time', true),
        'place_id' => get_post_meta($id, '_es_meeting_place_id', true),
        'place' => get_post_meta($id, '_es_meeting_place', true),
        'details' => get_post_meta($id, '_es_meeting_details', true),
        'map' => get_post_meta($id, '_es_meeting_map', true),
        'capacity' => (int) state($id)['capacity'],
        'mode' => get_post_meta($id, '_es_no_carpool', true) === '1' ? 'manual' : 'vehicles',
        'guest_booking' => guest_booking_open($id) ? '1' : '0',
        'share_expenses' => trip_expenses_enabled($id) ? '1' : '0',
    ];
}

function trip_is_editable($state) {
    return $state && in_array($state['status'], ['open', 'full'], true);
}

function trip_capacity_editable($state) {
    return trip_is_editable($state) && $state['mode'] === 'manual';
}

add_filter('map_meta_cap', function ($caps, $cap, $user_id, $args) {
    $post_id = $args[0] ?? null;
    if ($cap !== 'edit_post' || (!is_int($post_id) && !is_string($post_id))) {
        return $caps;
    }
    $id = (int) $post_id;
    if ($id && get_post_type($id) === 'eventshare_trip') {
        $state = state($id);
        if ($state && !trip_is_editable($state)) {
            return ['do_not_allow'];
        }
    }
    return $caps;
}, 10, 4);

function save_trip_edits($id, $fields) {
    global $wpdb;
    $capacity = filter_var($fields['capacity'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
    $state_table = table('state');
    $participants_table = table('participants');

    try {
        write($wpdb->query('START TRANSACTION'));
        $state = $wpdb->get_row($wpdb->prepare("SELECT * FROM $state_table WHERE trip_id=%d FOR UPDATE", $id), ARRAY_A);
        if (!$state) {
            throw new \RuntimeException();
        }
        if (!trip_is_editable($state)) {
            $wpdb->query('ROLLBACK');
            return 'Cette sortie est clôturée. Les informations de la fiche sont verrouillées.';
        }
        wp_cache_delete($id, 'post_meta');
        if ($error = prepare_registration($fields, $id)) {
            $wpdb->query('ROLLBACK');
            return $error;
        }
        if ($state['mode'] !== 'event' && $fields['registration'] !== 'internal') {
            $wpdb->query('ROLLBACK');
            return 'Cette ancienne sortie utilise une capacité liée au transport.';
        }
        $fee_submitted = fixed_fee_enabled() && ($fields['fixed_fee_present'] ?? '') === '1';
        $fee_active = $fee_submitted && $fields['fixed_fee_active'] === '1';
        $old_fee = (int) get_post_meta($id, '_es_fixed_fee', true);
        $fixed_fee = $fields['registration'] !== 'internal' ? 0 : ($fee_submitted ? ($fee_active ? fixed_fee_amount($fields['fixed_fee']) : 0) : $old_fee);
        $invalid_fee = $fee_active && !$fixed_fee;
        if ($invalid_fee || ($fixed_fee !== $old_fee && fixed_fee_payments($id))) {
            $wpdb->query('ROLLBACK');
            return $invalid_fee
                ? __('Indique un tarif fixe valide en euros, avec deux décimales au maximum.', 'eventshare')
                : __('Le tarif ne peut pas changer tant qu’un règlement est confirmé.', 'eventshare');
        }
        $before = trip_notification_snapshot($id, $state);
        $existing = trip_editor_fields($id);
        $description = normalize_textarea($fields['description']);
        if ($description !== normalize_textarea($existing['description']) && textarea_length($description) > TRIP_DESCRIPTION_LIMIT) {
            $wpdb->query('ROLLBACK');
            return 'La description est limitée à ' . TRIP_DESCRIPTION_LIMIT . ' caractères.';
        }
        $place_was_confirmed = trip_place_confirmed($id);
        $selected_place = $fields['place_id'];
        $meeting = $selected_place === '0' || $selected_place === $existing['place_id']
            ? $existing : approved_meeting_place($selected_place);
        if ($selected_place === '' || !$meeting) {
            $wpdb->query('ROLLBACK');
            return 'Choisis un lieu de rendez-vous validé.';
        }
        if ($state['mode'] === 'event') {
            $carpool = proposal_carpool_enabled($fields);
            $limit = $carpool || $fields['capacity'] === '' || $fields['capacity'] === 0 ? 0 : $capacity;
            $registered = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $participants_table WHERE trip_id=%d AND status='registered'", $id
            )) + guest_count($id, 'registered');
            if ($limit === false || ($limit && $limit < $registered)) {
                $wpdb->query('ROLLBACK');
                return 'Indique une limite valide et au moins égale au nombre de personnes déjà inscrites, ou laisse le champ vide.';
            }
            if (!$carpool && trip_carpool_enabled($id, $state) && active_vehicle_count(rows('vehicles', $id))) {
                $wpdb->query('ROLLBACK');
                return 'Retire les véhicules actifs avant de désactiver le covoiturage.';
            }
            update_post_meta($id, '_es_no_carpool', $carpool ? '0' : '1');
            write($wpdb->update($state_table, ['capacity' => $limit], ['trip_id' => $id]));
            $state['capacity'] = $limit;
            reconcile($id, $state);
        }
        if (trip_capacity_editable($state)) {
            $use_vehicles = ($_POST['es_use_vehicles'] ?? null) === '1';
            if (!$use_vehicles && $capacity === false) {
                $wpdb->query('ROLLBACK');
                return 'Indique une capacité comprise entre 1 et 1 000 places.';
            }
            $registered = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $participants_table WHERE trip_id=%d AND status='registered'", $id
            ));
            $registered += guest_count($id, 'registered');
            if ($use_vehicles) {
                $available = vehicle_capacity($id);
                $author = (int) get_post_field('post_author', $id);
                $organizer_only = $registered === 1 && member($id, $author) === 'registered';
                if ($available < $registered && !($available === 0 && $organizer_only)) {
                    $wpdb->query('ROLLBACK');
                    return 'Valide assez de places dans les véhicules pour les personnes déjà inscrites avant de changer de mode.';
                }
                write($wpdb->update($state_table, ['mode' => 'vehicles'], ['trip_id' => $id]));
                $state['mode'] = 'vehicles';
                reconcile($id, $state);
            } elseif ($capacity < $registered) {
                $wpdb->query('ROLLBACK');
                return 'La capacité ne peut pas être inférieure au nombre de personnes déjà inscrites.';
            } elseif ($capacity !== (int) $state['capacity']) {
                write($wpdb->update($state_table, ['capacity' => $capacity], ['trip_id' => $id]));
                $state['capacity'] = $capacity;
                reconcile($id, $state);
            }
        }

        $registration = registration_data($fields);
        if ($registration !== registration_fields($id)) {
            write(update_post_meta($id, '_es_registration', wp_slash($registration)));
        }
        $updates = ['ID' => $id, 'post_title' => $fields['title']];
        if (normalize_textarea($existing['description']) !== $description) {
            $updates['post_content'] = description_storage($description);
        }
        if (is_wp_error(wp_update_post(wp_slash($updates), true))) {
            throw new \RuntimeException();
        }
        $metadata = ['date' => $fields['date'], 'end_date' => $fields['end_date'], 'time' => $fields['time']] + array_intersect_key($meeting, array_flip(['place_id', 'place', 'details', 'map']));
        foreach ($metadata as $name => $value) {
            $key = '_es_meeting_' . $name;
            if ($existing[$name] !== $value
                && update_post_meta($id, $key, wp_slash($value)) === false
                && get_post_meta($id, $key, true) !== $value) {
                throw new \RuntimeException();
            }
        }

        if (!$place_was_confirmed && trip_place_confirmed($id)) {
            reconcile($id, $state, true);
        }
        update_post_meta($id, '_es_guest_booking', $fields['guest_booking'] === '1' ? '1' : '0');
        if (expense_module_enabled()) {
            update_post_meta($id, '_es_no_expenses', $fields['share_expenses'] === '1' ? '0' : '1');
        }
        if ($fixed_fee !== $old_fee) {
            write(update_post_meta($id, '_es_fixed_fee', $fixed_fee));
        }
        if (!save_trip_category($id, $fields['category'] ?: '0')) {
            throw new \RuntimeException();
        }
        $after = $before ? trip_notification_snapshot($id, state($id)) : null;
        write($wpdb->query('COMMIT'));
        clean_post_cache($id);
    } catch (\Throwable $error) {
        $wpdb->query('ROLLBACK');
        clean_post_cache($id);
        wp_cache_delete($id, 'post_meta');
        return 'La sortie n’a pas pu être enregistrée. Réessaie dans un instant.';
    }
    notify_trip_changes($id, $before, $after);
    return '';
}

add_action('template_redirect', function () {
    if (!trip_editor_requested() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return;
    }
    $id = get_queried_object_id();
    $nonce = $_POST['es_edit_trip_nonce'] ?? '';
    if (!is_user_logged_in() || !owner($id) || !is_string($nonce)
        || !wp_verify_nonce(wp_unslash($nonce), 'es_edit_trip_' . $id)) {
        wp_die('Tu dois être connecté avec le compte de l’organisateur pour modifier cette sortie.', '', ['response' => 403]);
    }

    $fields = trip_editor_fields($id, true);
    $errors = [];
    if ($fields['title'] === '') {
        $errors[] = 'Renseigne le titre de la sortie.';
    }
    $date_error = meeting_dates_error($fields['date'], $fields['end_date']);
    if ($date_error) {
        $errors[] = $date_error;
    }
    if ($fields['time'] !== '' && !meeting_time_valid($fields['time'])) {
        $errors[] = 'Indique une heure de rendez-vous valide.';
    }
    if (!$errors) {
        $error = save_trip_edits($id, $fields);
        if ($error === '') {
            wp_safe_redirect(add_query_arg('sortie', 'enregistree', get_permalink($id)) . '#es-meeting', 303);
            exit;
        }
        $errors[] = $error;
    }

    add_filter('eventshare_trip_editor_errors', static fn() => $errors);
});

function render_trip_editor($id, $state) {
    $errors = apply_filters('eventshare_trip_editor_errors', []);
    $values = trip_editor_fields($id, (bool) $errors);
    ?>
    <section class="es-card es-proposal" id="es-edit-trip" aria-labelledby="es-edit-title">
        <h2 id="es-edit-title">Modifier la sortie</h2>
        <?php if ($errors): ?>
            <ul class="es-proposal-errors" role="alert">
                <?php foreach ($errors as $error): ?><li><?php echo esc_html($error); ?></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(trip_editor_url($id)); ?>">
            <?php wp_nonce_field('es_edit_trip_' . $id, 'es_edit_trip_nonce', false); ?>
            <label>Titre de la sortie <input type="text" name="es_title" required value="<?php echo esc_attr($values['title']); ?>"></label>
            <?php render_trip_category_select($values['category']); ?>
            <div class="es-proposal-row">
                <label>Date de début <input type="date" name="es_date" required value="<?php echo esc_attr($values['date']); ?>"></label>
                <label>Date de fin (facultative) <input type="date" name="es_end_date" value="<?php echo esc_attr($values['end_date']); ?>"></label>
                <?php render_meeting_time_picker($values['time']); ?>
                <?php if (trip_capacity_editable($state)): ?>
                    <label>Nombre de places <input type="number" name="es_capacity" min="1" max="1000" required value="<?php echo esc_attr($values['capacity']); ?>"></label>
                <?php endif; ?>
            </div>
            <?php if ($state['mode'] === 'event'): ?>
                <?php render_event_options($values); ?>
            <?php elseif (trip_capacity_editable($state)): ?>
                <label class="es-use-vehicles"><input type="checkbox" name="es_use_vehicles" value="1"<?php checked(($_POST['es_use_vehicles'] ?? null) === '1'); ?>> Calculer les places à partir des véhicules validés</label>
            <?php else: ?>
                <p><?php echo $state['mode'] === 'vehicles' ? 'Le nombre de places est calculé d’après les véhicules validés.' : 'La capacité est figée après la clôture des inscriptions.'; ?></p>
            <?php endif; ?>
            <?php if ($state['mode'] !== 'event'): ?>
            <fieldset>
                <legend>Options d’inscription</legend>
                <?php if (expense_module_enabled()): ?>
                    <label><input type="checkbox" name="es_share_expenses" value="1"<?php checked($values['share_expenses'], '1'); ?>> Activer le partage des frais pour cet événement</label>
                <?php endif; ?>
                <?php render_fixed_fee_field($values['fixed_fee'], $values['fixed_fee_active'] === '1', $values['fixed_fee_locked'] ?? false); ?>
                <?php render_guest_booking_option($values['guest_booking']); ?>
            </fieldset>
            <?php endif; ?>

            <fieldset>
                <legend>Rendez-vous</legend>
                <?php
                $current = $errors ? trip_editor_fields($id) : $values;
                $selected = $errors ? $values['place_id'] : (approved_meeting_place($current['place_id']) ? $current['place_id'] : '0');
                render_meeting_place_select($selected, $current);
                ?>
            </fieldset>
            <?php
            $unchanged_description = textarea_length($values['description']) > TRIP_DESCRIPTION_LIMIT
                && normalize_textarea($values['description']) === normalize_textarea(trip_editor_fields($id)['description']);
            render_counted_textarea('es_description', 'Description', $values['description'], TRIP_DESCRIPTION_LIMIT, 5, $unchanged_description);
            ?>
            <div class="es-meeting-actions">
                <button class="es-button" type="submit">Enregistrer la sortie</button>
                <a href="<?php echo esc_url(get_permalink($id) . '#es-meeting'); ?>">Annuler</a>
            </div>
        </form>
    </section>
    <?php
}

add_action('wp_enqueue_scripts', function () {
    if (trip_editor_requested() && owner(get_queried_object_id())) {
        wp_enqueue_style('eventshare-proposal', plugins_url('proposal.css', __FILE__), [], '2.0');
    }
});
