<?php
namespace EventShare;

defined('ABSPATH') || exit;

function is_eventshare_calendar_page($page) {
    return $page instanceof \WP_Post && $page->post_type === 'page' && $page->post_status === 'publish'
        && !post_password_required($page) && has_shortcode($page->post_content, 'eventshare_calendar');
}

function calendar_page_url() {
    if (is_page() && is_eventshare_calendar_page(get_queried_object())) {
        return get_permalink(get_queried_object_id());
    }

    static $calendar_url = null;
    if ($calendar_url !== null) {
        return $calendar_url;
    }

    // Preserve the established destination if several pages contain the calendar.
    $legacy = get_page_by_path('calendrier-des-sorties');
    if (is_eventshare_calendar_page($legacy)) {
        return $calendar_url = get_permalink($legacy);
    }

    $pages = get_posts([
        'post_type' => 'page',
        'post_status' => 'publish',
        'has_password' => false,
        's' => '[eventshare_calendar',
        'search_columns' => ['post_content'],
        'sentence' => true,
        'orderby' => 'ID',
        'order' => 'ASC',
        'numberposts' => -1,
    ]);
    foreach ($pages as $page) {
        if (is_eventshare_calendar_page($page)) {
            return $calendar_url = get_permalink($page);
        }
    }

    return $calendar_url = '';
}

function proposal_url() {
    return add_query_arg('proposer', '1', calendar_page_url());
}

function is_proposal_page() {
    return is_page() && is_eventshare_calendar_page(get_queried_object()) && ($_GET['proposer'] ?? null) === '1';
}

function proposal_carpool_enabled($fields) {
    return $fields['mode'] === 'vehicles'
        || ($fields['mode'] !== 'manual' && category_enables_carpool(absint($fields['category'])));
}

function render_meeting_time_picker($value, $required = false) {
    $id = wp_unique_id('es-meeting-time-');
    wp_enqueue_script('eventshare-meeting-clock', plugins_url('meeting-clock.js', __FILE__), [], '1.2', true);
    ?>
    <div class="es-meeting-time-picker">
        <label for="<?php echo esc_attr($id); ?>">Heure de rendez-vous</label>
        <div class="es-meeting-time-controls">
            <input id="<?php echo esc_attr($id); ?>" type="time" name="es_time" value="<?php echo esc_attr($value); ?>"<?php if ($required): ?> required<?php endif; ?>>
            <button type="button" class="es-clock-trigger" data-clock-input="<?php echo esc_attr($id); ?>" aria-haspopup="dialog" hidden>Choisir sur le cadran</button>
        </div>
    </div>
    <?php
}

function render_guest_booking_option($value) {
    ?>
    <div class="es-option-with-help">
        <label class="es-option-check"><input type="checkbox" name="es_guest_booking" value="1"<?php checked($value, '1'); ?>> Autoriser les membres à inscrire un invité</label>
        <details class="es-option-help">
            <summary aria-label="Comment un invité peut-il participer ?">?</summary>
            <p>Un membre connecté inscrit l’invité. Sa réservation compte dans la jauge et, si le covoiturage est actif, il a besoin d’une place en voiture.</p>
        </details>
    </div>
    <?php
}

function render_event_options($fields, $use_category = false) {
    $carpool = proposal_carpool_enabled($fields);
    wp_enqueue_script('eventshare-event-options', plugins_url('event-options.js', __FILE__), [], '1.4', true);
    ?>
    <?php registration_controls($fields, $use_category); ?>
    <fieldset class="es-event-options"<?php if ($use_category): ?> data-category-default<?php endif; ?>>
        <legend>Options d’inscription</legend>
        <input type="hidden" name="es_mode" value="manual">
        <label class="es-option-check"><input type="checkbox" name="es_mode" value="vehicles"<?php checked($carpool); ?>> Covoiturage actif</label>
        <?php if (expense_module_enabled()): ?>
            <label class="es-option-check"><input type="checkbox" name="es_share_expenses" value="1"<?php checked($fields['share_expenses'], '1'); ?>> Activer le partage des frais pour cet événement</label>
        <?php endif; ?>
        <?php render_fixed_fee_field($fields['fixed_fee'], $fields['fixed_fee_active'] === '1', $fields['fixed_fee_locked'] ?? false); ?>
        <?php render_guest_booking_option($fields['guest_booking']); ?>
        <label data-carpool-limit<?php if ($carpool): ?> hidden<?php endif; ?>> Nombre maximal d’inscrits sans covoiturage
            <input type="number" name="es_capacity" min="1" max="1000" placeholder="Illimité" value="<?php echo esc_attr($fields['capacity'] ?: ''); ?>"<?php disabled($carpool); ?>>
        </label>
    </fieldset>
    <?php
}

function proposal_values() {
    $fields = [];
    foreach (['registration', 'external_url', 'external_label', 'auto_join', 'title', 'category', 'date', 'end_date', 'time', 'place_id', 'description', 'capacity', 'mode', 'guest_booking', 'share_expenses', 'fixed_fee', 'fixed_fee_active', 'fixed_fee_present'] as $name) {
        $value = $_POST['es_' . $name] ?? '';
        $value = is_string($value) ? wp_unslash($value) : '';
        $fields[$name] = $name === 'description' ? normalize_textarea($value) : ($name === 'external_url' ? trim($value) : sanitize_text_field($value));
    }
    return $fields;
}

add_action('template_redirect', function () {
    if (!is_proposal_page() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return;
    }
    if (!is_user_logged_in()) {
        wp_safe_redirect(wp_login_url(proposal_url()));
        exit;
    }
    $nonce = $_POST['es_proposal_nonce'] ?? '';
    if (!is_string($nonce) || !wp_verify_nonce(wp_unslash($nonce), 'es_propose_trip')) {
        wp_die('Le formulaire a expiré. Recharge la page et réessaie.', '', ['response' => 403]);
    }

    $fields = proposal_values();
    $errors = array_filter([prepare_registration($fields)]);
    $mode = 'event';
    $carpool = proposal_carpool_enabled($fields);
    $capacity = $carpool || $fields['capacity'] === '' ? 0 : filter_var($fields['capacity'], FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 1000],
    ]);
    if ($capacity === false) {
        $errors[] = 'Indique une capacité comprise entre 1 et 1 000 places.';
    }
    if ($fields['title'] === '') {
        $errors[] = 'Renseigne le titre.';
    }
    if (textarea_length($fields['description']) > TRIP_DESCRIPTION_LIMIT) {
        $errors[] = 'La description est limitée à ' . TRIP_DESCRIPTION_LIMIT . ' caractères.';
    }
    $meeting = meeting_place_record($fields['place_id'], true);
    if (!$meeting) {
        $errors[] = 'Choisis un lieu validé ou un lieu que tu as proposé.';
    }
    $date_error = meeting_dates_error($fields['date'], $fields['end_date'], true);
    if ($date_error) {
        $errors[] = $date_error;
    }
    if (!meeting_time_valid($fields['time'])) {
        $errors[] = 'Indique une heure de rendez-vous valide.';
    }
    $fee_active = fixed_fee_enabled() && $fields['fixed_fee_active'] === '1';
    $fixed_fee = $fee_active ? fixed_fee_amount($fields['fixed_fee']) : 0;
    if ($fee_active && !$fixed_fee) {
        $errors[] = __('Indique un tarif fixe valide en euros, avec deux décimales au maximum.', 'eventshare');
    }
    if ($errors) {
        add_filter('eventshare_proposal_errors', static fn() => $errors);
        return;
    }

    $id = wp_insert_post(wp_slash([
        'post_type' => 'eventshare_trip',
        'post_status' => 'draft',
        'post_author' => get_current_user_id(),
        'post_title' => $fields['title'],
        'post_content' => description_storage($fields['description']),
        'meta_input' => [
            '_es_registration' => registration_data($fields),
            '_es_validation_defaults' => validation_defaults(),
            '_es_no_carpool' => $carpool ? '0' : '1',
            '_es_guest_booking' => $fields['guest_booking'] === '1' ? '1' : '0',
            '_es_no_expenses' => $fields['share_expenses'] === '1' ? '0' : '1',
            '_es_fixed_fee' => $fixed_fee,
            '_es_meeting_date' => $fields['date'],
            '_es_meeting_end_date' => $fields['end_date'],
            '_es_meeting_time' => $fields['time'],
            '_es_meeting_place_id' => $meeting['place_id'],
            '_es_meeting_place' => $meeting['place'],
            '_es_meeting_details' => $meeting['details'],
            '_es_meeting_map' => $meeting['map'],
        ],
    ]), true);

    if (!is_wp_error($id) && $id > 0) {
        global $wpdb;
        try {
            write($wpdb->query('START TRANSACTION'));
            if (!save_trip_category($id, $fields['category'] ?: '0')) {
                throw new \RuntimeException();
            }
            write($wpdb->insert(table('state'), [
                'trip_id' => $id,
                'status' => 'full',
                'capacity' => $capacity,
                'mode' => $mode,
            ]));
            // Lock the place so its approval and the first registration can be reconciled in either order.
            $place_status = $wpdb->get_var($wpdb->prepare(
                "SELECT post_status FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", (int) $meeting['place_id']
            ));
            if (!in_array($place_status, ['publish', 'pending'], true)) {
                throw new \RuntimeException();
            }
            if ($fields['registration'] === 'internal' && ($fields['auto_join'] === '1' || (!isset($_POST['es_registration']) && eventshare_options()['auto_join_default']))) {
                write($wpdb->insert(table('participants'), [
                    'trip_id' => $id,
                    'user_id' => get_current_user_id(),
                    'status' => $place_status === 'publish' ? 'registered' : 'waiting',
                    'queued_at' => current_time('mysql', true),
                ]));
            }
            if (wp_update_post(['ID' => $id, 'post_status' => 'publish'], true) !== $id) {
                throw new \RuntimeException();
            }
            reconcile($id, ['mode' => $mode, 'capacity' => $capacity]);
            write($wpdb->query('COMMIT'));
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            clean_post_cache($id);
            wp_delete_post($id, true);
            add_filter('eventshare_proposal_errors', static fn() => ['La sortie n’a pas pu être publiée. Réessaie dans un instant.']);
            return;
        }
        notify_trip_publication($id);
        wp_safe_redirect(get_permalink($id), 303);
        exit;
    }
    add_filter('eventshare_proposal_errors', static fn() => ['La sortie n’a pas pu être publiée. Réessaie dans un instant.']);
});

function proposal_form() {
    $fields = proposal_values();
    $errors = apply_filters('eventshare_proposal_errors', []);
    $requested_date = isset($_GET['date']) && is_string($_GET['date']) ? wp_unslash($_GET['date']) : '';
    $date = meeting_day($requested_date);
    $return_url = proposal_url();
    if ($date && $date >= current_datetime()->setTime(0, 0) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        $fields['date'] = $date->format('Y-m-d');
        $return_url = add_query_arg('date', $fields['date'], $return_url);
    }
    ob_start();
    ?>
    <div class="es-calendar es-proposal" id="es-proposer">
        <p><a href="<?php echo esc_url(calendar_page_url()); ?>">← Retour au calendrier</a></p>
        <h2>Proposer une sortie</h2>
        <?php if (!is_user_logged_in()): ?>
            <p>Connecte-toi avec ton compte pour proposer une sortie.</p>
            <a class="es-cal-button" href="<?php echo esc_url(wp_login_url($return_url)); ?>">Se connecter</a>
        <?php else: ?>
            <p>Tu peux choisir un de tes lieux en attente et publier la sortie. Les inscriptions resteront en liste d’attente jusqu’à la validation du lieu.</p>
            <?php if ($errors): ?>
                <ul role="alert" class="es-proposal-errors">
                    <?php foreach ($errors as $error): ?><li><?php echo esc_html($error); ?></li><?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url(proposal_url()); ?>">
                <?php wp_nonce_field('es_propose_trip', 'es_proposal_nonce', false); ?>
                <label>Titre de la sortie <input type="text" name="es_title" required value="<?php echo esc_attr($fields['title']); ?>"></label>
                <?php render_trip_category_select($fields['category']); ?>
                <?php render_event_options($fields, true); ?>
                <div class="es-proposal-row">
                    <label>Date de début <input type="date" name="es_date" required min="<?php echo esc_attr(current_datetime()->format('Y-m-d')); ?>" value="<?php echo esc_attr($fields['date']); ?>"></label>
                    <label>Date de fin (facultative) <input type="date" name="es_end_date" value="<?php echo esc_attr($fields['end_date']); ?>"></label>
                    <?php render_meeting_time_picker($fields['time'], true); ?>
                </div>
                <fieldset>
                    <legend>Rendez-vous</legend>
                    <?php render_meeting_place_select($fields['place_id']); ?>
                </fieldset>
                <?php render_counted_textarea('es_description', 'Description', $fields['description'], TRIP_DESCRIPTION_LIMIT, 4); ?>
                <button class="es-cal-button" type="submit">Publier la sortie</button>
            </form>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}
