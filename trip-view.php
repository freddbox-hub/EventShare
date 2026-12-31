<?php
namespace EventShare;

defined('ABSPATH') || exit;

add_action('add_meta_boxes', function () {
    add_meta_box('eventshare_meeting', 'Rendez-vous', function ($post) {
        wp_nonce_field('eventshare_meeting', 'eventshare_meeting_nonce');
        $fields = [
            'date' => ['Date de début', 'date'],
            'end_date' => ['Date de fin (facultative)', 'date'],
            'time' => ['Heure de rendez-vous', 'time'],
            'place' => ['Commune ou lieu', 'text'],
            'details' => ['Adresse ou point précis', 'text'],
        ];
        foreach ($fields as $key => [$label, $type]) {
            $name = 'es_meeting_' . $key;
            printf('<p><label for="%1$s">%2$s</label><br><input class="widefat" id="%1$s" name="%1$s" type="%3$s" value="%4$s"></p>',
                esc_attr($name), esc_html($label), esc_attr($type), esc_attr(get_post_meta($post->ID, '_' . $name, true)));
        }
    }, 'eventshare_trip');
});

add_action('save_post_eventshare_trip', function ($id) {
    if (wp_is_post_revision($id) || !current_user_can('edit_post', $id)
        || !isset($_POST['eventshare_meeting_nonce'])
        || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['eventshare_meeting_nonce'])), 'eventshare_meeting')) {
        return;
    }
    $before = get_post_status($id) === 'publish' ? trip_notification_snapshot($id, state($id)) : null;
    $dates = [];
    foreach (['date', 'end_date'] as $name) {
        $value = $_POST['es_meeting_' . $name] ?? get_post_meta($id, '_es_meeting_' . $name, true);
        $dates[$name] = is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
    }
    if (!meeting_dates_error($dates['date'], $dates['end_date'])) {
        foreach ($dates as $name => $value) {
            update_post_meta($id, '_es_meeting_' . $name, $value);
        }
    }

    foreach (['time', 'place', 'details'] as $key) {
        $name = 'es_meeting_' . $key;
        if (isset($_POST[$name]) && is_string($_POST[$name])) {
            $value = sanitize_text_field(wp_unslash($_POST[$name]));
            if ($key !== 'time' || $value === '' || meeting_time_valid($value)) {
                update_post_meta($id, '_' . $name, $value);
            }
        }
    }
    if ($before) {
        notify_trip_changes($id, $before, trip_notification_snapshot($id, state($id)));
    }
});

add_action('wp_enqueue_scripts', function () {
    if (is_singular('eventshare_trip')) {
        wp_enqueue_style('eventshare-trip', plugins_url('trip.css', __FILE__), [], '3.8');
        enqueue_appearance_colors('eventshare-trip');
    }
});

function render_trip_response($id, $state, $place_confirmed, $member_status, $free, $inline_vehicles, $carpool = null) {
    $accepting = in_array($state['status'], ['open', 'full'], true);
    $unlimited = $state['mode'] === 'event' && (int) $state['capacity'] === 0;
    $registration_open = trip_registration_open($id, $state);
    $has_place = $place_confirmed && ($unlimited || $free > 0);
    $transport = $carpool['statuses'][get_current_user_id()] ?? '';
    $waiting_for_transport = $transport === 'En attente d’une place en voiture';
    $is_registered = in_array($member_status, ['registered', 'present', 'absent'], true);
    $is_waiting = $member_status === 'waiting';
    $own_vehicle = null;
    foreach ($inline_vehicles ?? [] as $vehicle) {
        if ((int) $vehicle['driver_id'] === get_current_user_id() && $vehicle['status'] !== 'removed') {
            $own_vehicle = $vehicle;
            break;
        }
    }
    $has_vehicle = $own_vehicle !== null;
    $options = eventshare_options();
    $can_propose = $carpool !== null && ($registration_open || $is_registered || $is_waiting)
        && ($has_vehicle || !$options['max_vehicles'] || $inline_vehicles === null
            || active_vehicle_count($inline_vehicles) < $options['max_vehicles']);
    ?>
    <aside class="es-trip-rsvp" aria-labelledby="es-rsvp">
        <h2 id="es-rsvp">Participer</h2>
        <?php if (!$accepting): ?>
            <p>Les inscriptions sont fermées.</p>
            <?php if (is_user_logged_in()): ?><a href="#es-participation">Voir les participants</a><?php endif; ?>
        <?php elseif (!$registration_open && !$is_registered && !$is_waiting): ?>
            <p>Les inscriptions sont fermées.</p>
        <?php elseif (!is_user_logged_in()): ?>
            <a class="es-button" href="<?php echo esc_url(wp_login_url(get_permalink($id))); ?>">Se connecter pour participer</a>
        <?php else: ?>
            <?php if (!$place_confirmed): ?>
                <p>Les inscriptions restent en liste d’attente jusqu’à la validation du lieu.</p>
            <?php elseif (!$unlimited): ?>
                <p class="es-rsvp-count"><?php printf(esc_html(_n('%s place disponible', '%s places disponibles', $free, 'eventshare')), esc_html(number_format_i18n($free))); ?></p>
            <?php endif; ?>
            <?php if ($is_registered || $is_waiting): ?>
                <p class="es-rsvp-state"><?php echo $waiting_for_transport ? 'Tu es en attente d’une place en voiture.' : ($is_registered ? ($member_status === 'absent' ? 'Tu es marqué absent.' : 'Ta participation est confirmée.') : 'Tu es en liste d’attente pour la sortie.'); ?></p>
            <?php endif; ?>
            <?php if ($carpool !== null && !$waiting_for_transport && $transport !== 'Propose sa voiture' && $transport): ?>
                <p class="es-rsvp-transport-status"><?php echo esc_html($transport); ?></p>
            <?php endif; ?>
            <?php if ($carpool !== null || $inline_vehicles !== null): ?>
                <section class="es-rsvp-transport" aria-labelledby="es-rsvp-transport-title">
                    <h3 id="es-rsvp-transport-title">Mon transport</h3>
            <?php endif; ?>
            <?php if ((!$is_registered && !$is_waiting) || $carpool !== null): ?>
                <form class="es-form es-rsvp-form"<?php if ($carpool !== null): ?> data-es-transport<?php endif; ?>>
                    <?php action_fields('join'); ?>
                    <input type="hidden" name="status" value="registered">
                    <?php if ($carpool !== null): ?>
                        <input type="hidden" name="carpool_preference" value="1">
                        <?php
                        $preference = member_carpool_preference($id, get_current_user_id());
                        $preference = $has_vehicle ? 'vehicle' : ($preference === '0' ? '0' : '1');
                        ?>
                        <fieldset class="es-rsvp-transport-options">
                            <legend class="screen-reader-text">Comment viens-tu à la sortie ?</legend>
                            <label><input type="radio" name="needs_carpool" value="1" required<?php checked($preference, '1'); disabled($has_vehicle); ?>>
                                <span>J’ai besoin d’une place en voiture
                                    <small><?php printf(esc_html(_n('%s place libre en voiture', '%s places libres en voiture', $carpool['free'], 'eventshare')), esc_html(number_format_i18n($carpool['free']))); ?>
                                        <?php if (!$carpool['free'] && $transport !== 'Place en voiture attribuée'): ?> · Liste d’attente covoiturage<?php endif; ?>
                                    </small>
                                </span>
                            </label>
                            <label><input type="radio" name="needs_carpool" value="vehicle" aria-controls="es-rsvp-vehicle-fields"<?php checked($preference, 'vehicle'); disabled(!$can_propose); ?>>
                                <span>Je propose un véhicule<?php if (!$can_propose): ?><small>Proposition indisponible pour cette sortie.</small><?php endif; ?></span>
                            </label>
                            <?php if ($can_propose): ?>
                                <fieldset class="es-rsvp-vehicle-fields" id="es-rsvp-vehicle-fields"<?php if (!$has_vehicle): ?> hidden disabled<?php endif; ?>>
                                    <legend class="screen-reader-text">Mon véhicule</legend>
                                    <?php if (($own_vehicle['status'] ?? '') === 'approved'): ?>
                                        <p><?php echo esc_html($own_vehicle['name']); ?> · Véhicule validé</p>
                                    <?php else: ?>
                                        <?php render_vehicle_fields($own_vehicle, $options); ?>
                                    <?php endif; ?>
                                </fieldset>
                            <?php endif; ?>
                            <label><input type="radio" name="needs_carpool" value="0" required<?php checked($preference, '0'); disabled($has_vehicle); ?>> Je viens par mes propres moyens</label>
                        </fieldset>
                    <?php endif; ?>
                    <?php if (($own_vehicle['status'] ?? '') !== 'approved' || $carpool === null): ?>
                        <button class="es-button"><?php echo $is_registered || $is_waiting ? 'Enregistrer mon choix de transport' : ($has_place ? 'M’inscrire' : 'Rejoindre la liste d’attente'); ?></button>
                    <?php endif; ?>
                    <?php action_feedback(); ?>
                </form>
            <?php endif; ?>
            <?php if ($carpool !== null && $has_vehicle): ?>
                <small>Si tu retires ton véhicule, une place en voiture sera demandée automatiquement. Tu pourras ensuite choisir de venir par tes propres moyens.</small>
                <?php render_own_vehicle_withdrawal($own_vehicle); ?>
            <?php elseif ($carpool === null && $inline_vehicles !== null): ?>
                <details class="es-rsvp-vehicle"<?php if ($has_vehicle): ?> open<?php endif; ?>>
                    <summary><?php echo $has_vehicle ? 'Gérer mon véhicule' : 'Je propose mon véhicule'; ?></summary>
                    <?php render_vehicle_proposal($inline_vehicles, eventshare_options(), can_activate_trip_carpool($id, $state)); ?>
                </details>
            <?php endif; ?>
            <?php if ($carpool !== null || $inline_vehicles !== null): ?></section><?php endif; ?>
            <details class="es-rsvp-other">
                <summary><?php echo $is_registered || $is_waiting ? 'Modifier ma réponse' : 'Autres réponses'; ?></summary>
                <form class="es-form es-rsvp-form">
                    <?php action_fields('join'); ?>
                    <label>Ma réponse
                        <select name="status" required>
                            <option value="">Choisir une réponse</option>
                            <option value="interested"<?php selected($member_status, 'interested'); ?>>La sortie m’intéresse</option>
                            <option value="refused"<?php selected($member_status, 'refused'); ?>>Je décline</option>
                            <?php if ($member_status): ?><option value="cancelled"<?php selected($member_status, 'cancelled'); ?>>J’annule ma participation</option><?php endif; ?>
                        </select>
                    </label>
                    <button class="es-button es-secondary">Enregistrer ma réponse</button>
                    <?php action_feedback(); ?>
                </form>
            </details>
        <?php endif; ?>
    </aside>
    <?php
}

add_filter('render_block_core/post-title', function ($html, $block, $instance) {
    $id = (int) ($instance->context['postId'] ?? 0);
    $is_main_heading = (int) ($block['attrs']['level'] ?? 2) === 1;
    return $is_main_heading && is_singular('eventshare_trip') && $id && $id === get_queried_object_id() && state($id)
        ? '' : $html;
}, 10, 3);

add_filter('the_content', function ($content) {
    if (!is_singular('eventshare_trip') || !in_the_loop() || !is_main_query()) {
        return $content;
    }

    $id = get_the_ID();
    $state = state($id);
    if (!$state) {
        return $content;
    }

    if (post_password_required($id)) { return $content; }
    $mode = registration_mode($id);
    $internal = $mode === 'internal';
    $statuses = [
        'open' => 'Inscriptions ouvertes', 'full' => 'Sortie complète',
        'closed' => 'Sortie clôturée', 'settled' => 'Frais soldés', 'cancelled' => 'Sortie annulée', 'archived' => 'Sortie archivée',
    ];
    [$start_day, $end_day] = trip_date_span($id);
    $time = (string) get_post_meta($id, '_es_meeting_time', true);
    $final_status = trip_final_status($id, $state);
    $place = get_post_meta($id, '_es_meeting_place', true);
    $details = get_post_meta($id, '_es_meeting_details', true);
    $map_reference = (string) get_post_meta($id, '_es_meeting_map', true);
    $exact_map = meeting_map_url($map_reference);
    $place_status = trip_place_status($id);
    $place_confirmed = $place_status === 'publish';
    $show_map = $final_status !== 'cancelled' && $place_confirmed;
    $coordinates = $show_map ? meeting_map_pin($map_reference) : '';
    $embed = $show_map && $coordinates ? openstreetmap_embed_url($coordinates) : '';
    $map_query = implode(', ', array_filter([$details, $place], static fn($part) => $part !== ''));
    $map_url = $exact_map ?: ($map_query ? google_maps_search_url($map_query) : '');
    $destination = $coordinates ?: (!$exact_map && $details ? $map_query : '');
    $participants = (is_user_logged_in() || $state['mode'] === 'event') ? rows('participants', $id) : [];
    $registered = array_filter($participants, static fn($person) => in_array($person['status'], ['registered', 'present'], true));
    $waiting = array_filter($participants, static fn($person) => $person['status'] === 'waiting');
    usort($waiting, static fn($first, $second) =>
        [$first['queued_at'], (int) $first['id']] <=> [$second['queued_at'], (int) $second['id']]
    );
    $other_responses = array_filter(array_diff_key($participants, $registered), static fn($person) => $person['status'] !== 'waiting');
    $admin = is_user_logged_in() && owner($id);
    $organizer = get_the_author_meta('display_name', (int) get_post_field('post_author', $id));
    $member_status = is_user_logged_in() ? member($id, get_current_user_id()) : null;
    $can_view = $admin || in_array($member_status, ['registered', 'present'], true)
        || (is_user_logged_in() && in_array($state['status'], ['closed', 'settled', 'archived'], true)
            && expense_eligible_payer($id, get_current_user_id()));
    $guest_rows = can_manage_guests($id) ? rows('guests', $id) : [];
    $registered_guests = guest_count($id, 'registered') + guest_count($id, 'present') + guest_count($id, 'absent');
    $waiting_guests = guest_count($id, 'waiting');
    $can_offer = (trip_carpool_enabled($id, $state) || can_activate_trip_carpool($id, $state)) && in_array($state['status'], ['open', 'full'], true) && in_array($member_status, $state['mode'] === 'event' && $place_confirmed ? ['registered', 'present'] : ['registered', 'present', 'waiting'], true);
    $capacity = $state['mode'] === 'vehicles' ? vehicle_capacity($id) : (int) $state['capacity'];
    $vehicles = $can_view || $can_offer ? rows('vehicles', $id) : [];
    $carpool = null;
    $rsvp_vehicles = $can_offer ? $vehicles : null;
    $carpool_forecast = null;
    if ($state['mode'] === 'event' && trip_carpool_enabled($id, $state)) {
        $carpool_vehicles = $can_view || $can_offer ? $vehicles : rows('vehicles', $id);
        $rsvp_vehicles = $carpool_vehicles;
        $carpool = event_carpool_summary($id, $participants, $carpool_vehicles);
        $proposed_count = 0;
        foreach ($carpool_vehicles as &$vehicle) {
            if ($vehicle['status'] === 'proposed') {
                $proposed_count++;
                $vehicle['status'] = 'approved';
            }
        }
        unset($vehicle);
        if ($proposed_count && (in_array($state['status'], ['open', 'full'], true) || ($admin && can_review_legacy_vehicle($id, $state)))) {
            $carpool_forecast = event_carpool_summary($id, $participants, $carpool_vehicles);
        }
    }
    $proposed_seats = $place_confirmed && is_user_logged_in() && $state['mode'] === 'vehicles' && in_array($state['status'], ['open', 'full'], true)
        ? vehicle_capacity($id, 'proposed') : 0;
    $status = $state['mode'] === 'vehicles' && $capacity === 0 && $state['status'] === 'full'
        ? 'En attente d’un véhicule' : ($statuses[$state['status']] ?? $state['status']);

    if (in_array($state['status'], ['open', 'full'], true) && !trip_registration_open($id, $state)) {
        $status = 'Inscriptions fermées';
    }
    if (!$internal && trip_is_editable($state)) { $status = REGISTRATION_MODES[$mode]; }
    if (!$place_confirmed && in_array($state['status'], ['open', 'full'], true)) {
        $status = $place_status === 'pending' ? 'Lieu en attente de validation' : 'Lieu de rendez-vous à remplacer';
    }

    ob_start();
    ?>
    <div class="es-trip">
        <nav class="es-nav" aria-label="Navigation de la sortie">
            <a href="<?php echo esc_url(home_url('/')); ?>">Accueil</a>
            <?php if (calendar_page_url()): ?>
                <a href="<?php echo esc_url(proposal_url()); ?>">Proposer une sortie</a>
            <?php endif; ?>
            <a href="#es-meeting">Rendez-vous</a>
            <?php if ($internal): ?><a href="#es-participation">Participation</a>
            <?php if (discussion_can_read($id)): ?><a href="#es-discussion">Discussion</a><?php endif; ?>
            <?php if (trip_carpool_enabled($id, $state) && ($can_view || $can_offer)): ?><a href="#es-vehicles">Véhicules</a><?php endif; ?>
            <?php if ($can_view && trip_expenses_enabled($id)): ?><a href="#es-expenses">Dépenses</a><a href="#es-refunds">Remboursements</a><?php endif; endif; ?>
        </nav>
        <?php if (owner($id) && ($_GET['sortie'] ?? null) === 'enregistree'): ?>
            <p class="es-saved" role="status">Sortie enregistrée.</p>
        <?php endif; ?>
        <header class="es-trip-banner">
            <?php if (wp_is_block_theme()): ?><h1><?php echo esc_html(get_the_title($id)); ?></h1><?php endif; ?>
            <?php
            $multiple_days = $start_day && $end_day > $start_day;
            $has_time = meeting_time_valid($time);
            ?>
            <div class="es-meeting-summary">
                <div class="es-meeting-main">
                    <p class="es-meeting-when">
                        <?php echo esc_html(trip_date_label($start_day, $end_day)); ?>
                        <?php if (!$multiple_days && $has_time): ?>
                            <?php esc_html_e('à', 'eventshare'); ?> <time datetime="<?php echo esc_attr($time); ?>"><?php echo esc_html(str_replace(':', 'h', $time)); ?></time>
                        <?php endif; ?>
                    </p>
                    <h2 id="es-meeting"><?php esc_html_e('Rendez-vous', 'eventshare'); ?></h2>
                    <p class="es-place"><?php echo esc_html($place ?: __('Lieu à préciser', 'eventshare')); ?></p>
                    <?php if ($multiple_days && $has_time): ?>
                        <p class="es-meeting-departure">
                            <?php
                            /* translators: 1: date on the first day of the event, 2: meeting time. */
                            printf(esc_html__('Rendez-vous le %1$s à %2$s', 'eventshare'), esc_html(wp_date('j F', $start_day->getTimestamp())), esc_html(str_replace(':', 'h', $time)));
                            ?>
                        </p>
                    <?php elseif (!$has_time): ?>
                        <p class="es-meeting-departure"><?php esc_html_e('Heure à préciser', 'eventshare'); ?></p>
                    <?php endif; ?>
                    <?php if ($details && trim($details) !== trim($place)): ?>
                        <p class="es-details"><?php echo esc_html($details); ?></p>
                    <?php elseif (!$details && !$exact_map): ?>
                        <p class="es-details"><?php esc_html_e('Le point de rendez-vous précis reste à confirmer.', 'eventshare'); ?></p>
                    <?php endif; ?>
                </div>
                <?php if ($organizer): ?>
                    <p class="es-meeting-organizer"><?php esc_html_e('Organisé par', 'eventshare'); ?> <strong><?php echo esc_html($organizer); ?></strong></p>
                <?php endif; ?>
            </div>
            <div class="es-meeting-actions">
            <?php if ($show_map && $destination): ?>
                <a class="es-button" href="<?php echo esc_url(google_maps_directions_url($destination)); ?>">Itinéraire ↗</a>
            <?php elseif ($show_map && $map_url): ?>
                <a class="es-button" href="<?php echo esc_url($map_url); ?>">Voir le lieu ↗</a>
            <?php endif; ?>
            <?php if (trip_ics_available(get_post($id), $start_day, $final_status)): ?>
                <div class="es-agenda-links">
                    <a class="es-button es-secondary" href="<?php echo esc_url(add_query_arg('eventshare_agenda', 'google', get_permalink($id))); ?>"><?php esc_html_e('Google Agenda', 'eventshare'); ?></a>
                    <a class="es-button es-secondary" href="<?php echo esc_url(add_query_arg('eventshare_agenda', 'ics', get_permalink($id))); ?>"><?php esc_html_e('Télécharger .ics', 'eventshare'); ?></a>
                </div>
            <?php endif; ?>
            </div>
            <div class="es-trip-badges"><span class="es-status"><?php echo esc_html($status); ?></span> <?php echo trip_category_badge($id); ?></div>
        </header>
        <?php if (trim($content) !== '' || $mode === 'external'): ?>
            <section class="es-card es-description">
                <h2>À propos de la sortie</h2>
                <?php echo formatted_description($content); ?>
                <?php if (trip_is_editable($state)) { registration_link($id); } ?>
            </section>
        <?php endif; ?>
        <?php if ($admin): ?>
            <?php render_trip_workflow($id, $state, $participants, $vehicles); ?>
        <?php endif; ?>
        <?php $show_logistics = $embed || ($show_map && $map_url && $destination) || $capacity || $state['mode'] === 'vehicles' || $carpool_forecast !== null; ?>
        <div class="es-trip-overview<?php if (!$internal || !$show_logistics): ?> es-trip-overview-single<?php endif; ?>">
        <?php if ($internal) render_trip_response($id, $state, $place_confirmed, $member_status, max(0, $capacity - (count($registered) + $registered_guests)), $rsvp_vehicles, $carpool); ?>
        <?php if ($show_logistics): ?>
        <section class="es-hero" aria-label="Carte et informations pratiques">
            <dl class="es-facts">
                <?php if ($capacity || $state['mode'] === 'vehicles'): ?>
                    <div><dt><?php echo $state['mode'] === 'vehicles' ? 'Places dans les véhicules validés' : 'Capacité totale'; ?></dt><dd><?php printf(esc_html(_n('%s place', '%s places', $capacity, 'eventshare')), esc_html(number_format_i18n($capacity))); ?></dd></div>
                <?php endif; ?>
                <?php if ($admin && ($carpool_forecast !== null || $proposed_seats > 0)): ?>
                    <div><dt>Véhicules proposés</dt><dd><a href="#es-vehicles">Valider les véhicules</a></dd></div>
                <?php endif; ?>
                <?php if ($carpool_forecast !== null): ?>
                    <div><dt>Si les véhicules proposés sont validés</dt><dd>
                        <?php printf(esc_html(_n('%s véhicule à valider', '%s véhicules à valider', $proposed_count, 'eventshare')), esc_html(number_format_i18n($proposed_count))); ?>
                        · <?php printf(esc_html(_n('%s place libre après attribution', '%s places libres après attribution', $carpool_forecast['free'], 'eventshare')), esc_html(number_format_i18n($carpool_forecast['free']))); ?>
                    </dd></div>
                <?php endif; ?>
                <?php if ($proposed_seats > 0): ?>
                    <div>
                        <?php
                        $seats_after_validation = max(0, $capacity + $proposed_seats - (count($registered) + $registered_guests));
                        $seats_for_waiting = min((count($waiting) + $waiting_guests), $seats_after_validation);
                        $free_after_validation = $seats_after_validation - $seats_for_waiting;
                        ?>
                        <dt>Si les véhicules proposés sont validés</dt>
                        <dd>
                            <?php printf(esc_html(_n('%s place pour la liste d’attente', '%s places pour la liste d’attente', $seats_for_waiting, 'eventshare')), esc_html(number_format_i18n($seats_for_waiting))); ?>
                            · <?php printf(esc_html(_n('%s place libre', '%s places libres', $free_after_validation, 'eventshare')), esc_html(number_format_i18n($free_after_validation))); ?>
                        </dd>
                    </div>
                <?php endif; ?>
            </dl>
            <?php if ($show_map && $map_url && $destination): ?>
                <div class="es-map-actions">
                    <a class="es-map" href="<?php echo esc_url($map_url); ?>"><?php echo $exact_map ? 'Ouvrir le repère sur Google Maps ↗' : 'Voir le lieu sur Google Maps ↗'; ?></a>
                </div>
            <?php endif; ?>
            <?php if ($embed): ?>
                <div class="es-meeting-map-frame">
                    <iframe class="es-meeting-map" title="<?php echo esc_attr('Carte du rendez-vous : ' . ($place ?: 'point de rencontre')); ?>"
                            src="<?php echo esc_url($embed); ?>" width="640" height="240" loading="lazy"
                            referrerpolicy="strict-origin-when-cross-origin"></iframe>
                </div>
                <?php render_mobile_meeting_map($coordinates, $map_url); ?>
            <?php endif; ?>
        </section>
        <?php endif; ?>
        </div>
        <?php if ($admin && trip_is_editable($state)): ?>
            <?php if (trip_editor_requested()): ?>
                <?php render_trip_editor($id, $state); ?>
            <?php else: ?>
                <p><a class="es-button" href="<?php echo esc_url(trip_editor_url($id)); ?>">Modifier la sortie</a></p>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($admin && trip_is_editable($state)): ?>
            <form class="es-form es-inline" data-confirm="Annuler cette sortie ? La fiche indiquera que la sortie est annulée.">
                <?php action_fields('trip_cancel'); ?>
                <button class="es-button es-secondary">Annuler la sortie</button>
                <?php action_feedback(); ?>
            </form>
        <?php endif; ?>
        <?php if ($internal): ?>
        <section class="es-card" aria-labelledby="es-participation">
            <h2 id="es-participation">Participation</h2>
            <?php if (!is_user_logged_in()): ?>
                <p>Connecte-toi pour voir la liste des participants.</p>
            <?php else: ?>
                <div class="es-participant-lists">
                    <?php
                    $transport_waiting = array_filter($registered, static fn($person) =>
                        $person['status'] === 'registered'
                        && ($carpool['statuses'][$person['user_id']] ?? '') === 'En attente d’une place en voiture'
                    );
                    uasort($transport_waiting, static fn($a, $b) =>
                        [$a['queued_at'], (int) $a['id']] <=> [$b['queued_at'], (int) $b['id']]
                    );
                    $guests_by_status = ['registered' => [], 'waiting' => []];
                    foreach (guest_participant_rows($id) as $guest) {
                        $guest['transport'] = $carpool['guests'][$guest['id']] ?? '';
                        if ($guest['status'] === 'absent') {
                            $other_responses[] = $guest;
                        } elseif ($guest['status'] === 'waiting' || ($guest['status'] === 'registered'
                            && $guest['transport'] === 'En attente d’une place en voiture')) {
                            $guests_by_status['waiting'][] = $guest;
                        } else {
                            $guests_by_status['registered'][] = $guest;
                        }
                    }
                    $event_waiting = array_merge($waiting, $guests_by_status['waiting']);
                    usort($event_waiting, static fn($a, $b) =>
                        [$a['queued_at'], isset($a['guest_name']), (int) $a['id']] <=> [$b['queued_at'], isset($b['guest_name']), (int) $b['id']]
                    );
                    $show_lists = trip_registration_open($id, $state);
                    $groups = [
                        ['Inscrits', array_merge(array_diff_key($registered, $transport_waiting), $guests_by_status['registered']), 'Aucun inscrit.', false, $show_lists],
                        ['Liste d’attente', array_merge($event_waiting, $transport_waiting), 'Personne en attente.', true, $show_lists],
                        ['Autres réponses', $other_responses, 'Aucune autre réponse.', false, false],
                    ];
                    $response_labels = ['present' => 'Présent', 'interested' => 'Intéressé', 'absent' => 'Absent', 'cancelled' => 'Annulé', 'refused' => 'A décliné'];
                    foreach ($groups as [$label, $people, $empty, $ordered, $expanded]):
                        ?>
                        <details class="es-participant-group"<?php if ($expanded): ?> open<?php endif; ?>>
                            <summary>
                                <span><?php echo esc_html($label); ?></span>
                                <span class="es-participant-count"><?php echo esc_html(count($people)); ?></span>
                            </summary>
                            <div class="es-participant-group-body">
                                <?php if (!$people): ?><p><?php echo esc_html($empty); ?></p>
                                <?php else: ?>
                                    <div class="es-table-scroll" tabindex="0" role="region" aria-label="<?php echo esc_attr($label); ?>">
                                        <table class="es-data-table">
                                            <thead>
                                                <tr>
                                                    <?php if ($ordered): ?><th scope="col">Rang</th><?php endif; ?>
                                                    <th scope="col">Participant</th>
                                                    <th scope="col">Réponse</th>
                                                    <?php if ($carpool !== null): ?><th scope="col">Covoiturage</th><?php endif; ?>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php $event_rank = 0; $transport_rank = 0; ?>
                                                <?php foreach ($people as $person): ?>
                                                    <tr>
                                                        <?php $awaits_transport = $ordered && $person['status'] === 'registered'; ?>
                                                        <?php if ($ordered): ?><td><?php echo esc_html($awaits_transport ? ++$transport_rank : ++$event_rank); ?></td><?php endif; ?>
                                                        <th scope="row"><?php echo esc_html($person['guest_name'] ?? get_the_author_meta('display_name', $person['user_id'])); ?></th>
                                                        <td><?php echo esc_html(isset($person['guest_name'])
                                                            ? ($ordered ? 'Invité en attente' : (['absent' => 'Invité absent', 'present' => 'Invité présent'][$person['status']] ?? 'Invité inscrit'))
                                                            : ($response_labels[$person['status']] ?? ($awaits_transport ? 'Attend une place en voiture' : ($ordered ? 'Attend une place à la sortie' : 'Inscrit')))); ?></td>
                                                        <?php if ($carpool !== null): ?>
                                                            <td><?php echo esc_html(isset($person['user_id']) ? ($carpool['statuses'][$person['user_id']] ?? '—') : ($person['transport'] ?: '—')); ?></td>
                                                        <?php endif; ?>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </details>
                    <?php endforeach; ?>
                </div>
                <?php render_trip_attendance($id, $admin, $state, $participants, $member_status); ?>
                <?php
                wp_enqueue_script('eventshare', plugins_url('app.js', __FILE__), [], '1.1', true);
                wp_localize_script('eventshare', 'ES', ['url' => rest_url('eventshare/v1/trips/' . $id), 'nonce' => wp_create_nonce('wp_rest')]);
                ?>
            <?php endif; ?>
        </section>
        <?php render_trip_discussion($id, $state); ?>
        <?php render_guest_booking($id, $state, $guest_rows); ?>
        <?php render_trip_logistics($id, $state, $participants, $admin, $can_view, $member_status, $vehicles); ?>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
});
