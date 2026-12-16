<?php
namespace EventShare;

defined('ABSPATH') || exit;

add_action('init', static function () {
    register_post_type('eventshare_place', [
        'label' => 'Lieux de rendez-vous',
        'public' => false,
        'show_ui' => false,
        'rewrite' => false,
        'supports' => ['title', 'author'],
    ]);
});

function place_proposal_url() {
    return add_query_arg('proposer-lieu', '1', calendar_page_url());
}

function is_place_proposal_page() {
    return is_page() && is_eventshare_calendar_page(get_queried_object()) && ($_GET['proposer-lieu'] ?? null) === '1';
}

function meeting_place_record($id, $own_pending = false) {
    $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $post = $id ? get_post($id) : null;
    if (!$post || $post->post_type !== 'eventshare_place'
        || ($post->post_status !== 'publish' && !($own_pending && $post->post_status === 'pending' && (int) $post->post_author === get_current_user_id()))) {
        return null;
    }
    return [
        'place_id' => (string) $post->ID,
        'place' => $post->post_title,
        'details' => get_post_meta($post->ID, '_es_place_details', true),
        'map' => get_post_meta($post->ID, '_es_place_map', true),
    ];
}

function approved_meeting_place($id) {
    return meeting_place_record($id);
}

function trip_place_status($trip_id) {
    $place_id = (int) get_post_meta($trip_id, '_es_meeting_place_id', true);
    return $place_id ? get_post_status($place_id) : 'publish';
}

function trip_place_confirmed($trip_id) {
    return trip_place_status($trip_id) === 'publish';
}

function refresh_trips_for_place($place_id) {
    global $wpdb;
    $ids = get_posts([
        'post_type' => 'eventshare_trip', 'post_status' => 'publish',
        'meta_key' => '_es_meeting_place_id', 'meta_value' => (string) $place_id,
        'numberposts' => -1, 'fields' => 'ids',
    ]);
    $table = table('state');
    foreach ($ids as $id) {
        try {
            write($wpdb->query('START TRANSACTION'));
            $state = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE trip_id=%d FOR UPDATE", $id), ARRAY_A);
            $before = trip_notification_snapshot($id, $state);
            if ($state && in_array($state['status'], ['open', 'full'], true)) {
                reconcile((int) $id, $state, true);
            }
            $after = $before ? trip_notification_snapshot($id, state($id)) : null;
            write($wpdb->query('COMMIT'));
        } catch (\Throwable $error) {
            $wpdb->query('ROLLBACK');
            continue;
        }
        notify_trip_changes($id, $before, $after);
    }
}

function render_meeting_place_select($selected_id = '', $current = null) {
    $places = get_posts([
        'post_type' => 'eventshare_place', 'post_status' => 'publish',
        'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC',
    ]);
    $pending = $current === null && is_user_logged_in() ? get_posts([
        'post_type' => 'eventshare_place', 'post_status' => 'pending',
        'author' => get_current_user_id(), 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC',
    ]) : [];
    $keep_current = $current !== null && !approved_meeting_place($current['place_id']);
    ?>
    <label>Lieu de rendez-vous
        <select name="es_place_id" required>
            <option value="">Choisir un lieu validé</option>
            <?php if ($keep_current): ?>
                <option value="0"<?php selected($selected_id, '0'); ?>><?php
                    echo esc_html($current['place'] ? 'Lieu actuel : ' . $current['place'] : 'Conserver le rendez-vous actuel');
                ?></option>
            <?php endif; ?>
            <?php foreach ($places as $place): ?>
                <option value="<?php echo esc_attr($place->ID); ?>"<?php selected($selected_id, (string) $place->ID); ?>>
                    <?php echo esc_html($place->post_title); ?>
                </option>
            <?php endforeach; ?>
            <?php if ($pending): ?>
                <optgroup label="Mes lieux en attente de validation">
                    <?php foreach ($pending as $place): ?>
                        <option value="<?php echo esc_attr($place->ID); ?>"<?php selected($selected_id, (string) $place->ID); ?>>
                            <?php echo esc_html($place->post_title . ' (en attente)'); ?>
                        </option>
                    <?php endforeach; ?>
                </optgroup>
            <?php endif; ?>
        </select>
    </label>
    <?php if (!$places && !$pending): ?><p>Aucun lieu disponible. Propose ton lieu pour pouvoir le sélectionner.</p><?php endif; ?>
    <p><a href="<?php echo esc_url(place_proposal_url()); ?>" target="_blank" rel="noopener">Proposer un nouveau lieu ↗</a></p>
    <?php
}

function place_submission_fields() {
    $fields = [];
    foreach (['place', 'details', 'map'] as $name) {
        $value = $_POST['es_' . $name] ?? '';
        $value = is_string($value) ? wp_unslash($value) : '';
        $fields[$name] = $name === 'map' ? trim($value) : sanitize_text_field($value);
    }
    return $fields;
}

function create_meeting_place($fields, $status) {
    if (!preg_match('/^.{1,140}$/uD', $fields['place'])) {
        return new \WP_Error('invalid_place', 'Indique un nom de lieu de 140 caractères maximum.');
    }
    if (!meeting_map_url($fields['map'])) {
        return new \WP_Error('invalid_map', 'Renseigne des coordonnées GPS valides ou un lien Google Maps partagé.');
    }
    return wp_insert_post(wp_slash([
        'post_type' => 'eventshare_place',
        'post_status' => $status,
        'post_title' => $fields['place'],
        'post_author' => get_current_user_id(),
        'meta_input' => [
            '_es_place_details' => $fields['details'],
            '_es_place_map' => $fields['map'],
        ],
    ]), true);
}

function render_place_fields($fields) {
    ?>
    <label>Nom du lieu <input type="text" name="es_place" required maxlength="140" value="<?php echo esc_attr($fields['place']); ?>"></label>
    <label>Adresse ou indications <input type="text" name="es_details" value="<?php echo esc_attr($fields['details']); ?>"></label>
    <?php render_meeting_map_field($fields['map'], $fields['place'], $fields['details']); ?>
    <?php
}

add_action('template_redirect', static function () {
    if (!is_place_proposal_page() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        return;
    }
    if (!is_user_logged_in()) {
        wp_safe_redirect(wp_login_url(place_proposal_url()));
        exit;
    }
    check_admin_referer('es_place_proposal', 'es_place_nonce');
    $result = create_meeting_place(place_submission_fields(), 'pending');
    if (is_wp_error($result) || !$result) {
        $error = is_wp_error($result) ? $result->get_error_message() : 'Le lieu n’a pas pu être enregistré.';
        add_filter('eventshare_place_error', static fn() => $error);
        return;
    }
    wp_safe_redirect(add_query_arg('envoye', '1', place_proposal_url()), 303);
    exit;
});

function place_proposal_form() {
    $error = apply_filters('eventshare_place_error', '');
    ob_start();
    ?>
    <div class="es-calendar es-proposal" id="es-proposer">
        <p><a href="<?php echo esc_url(proposal_url()); ?>">← Retour à la proposition de sortie</a></p>
        <h2>Proposer un lieu de rendez-vous</h2>
        <?php if (!is_user_logged_in()): ?>
            <a class="es-cal-button" href="<?php echo esc_url(wp_login_url(place_proposal_url())); ?>">Se connecter</a>
        <?php elseif (($_GET['envoye'] ?? null) === '1' && !$error): ?>
            <p role="status">Proposition envoyée. Tu peux déjà choisir ce lieu pour une sortie. Les inscriptions resteront en attente jusqu’à sa validation.</p>
            <p><a href="<?php echo esc_url(place_proposal_url()); ?>">Proposer un autre lieu</a></p>
        <?php else: ?>
            <p>Un administrateur vérifiera le repère avant de l’ajouter au catalogue.</p>
            <?php if ($error): ?><p class="es-proposal-errors" role="alert"><?php echo esc_html($error); ?></p><?php endif; ?>
            <form method="post" action="<?php echo esc_url(place_proposal_url()); ?>">
                <?php wp_nonce_field('es_place_proposal', 'es_place_nonce', false); ?>
                <?php render_place_fields(place_submission_fields()); ?>
                <button class="es-cal-button">Envoyer la proposition</button>
            </form>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

function places_admin_url() {
    return trip_admin_section_url('eventshare-places');
}

add_action('admin_menu', static function () {
    add_submenu_page(trip_admin_parent(), 'Lieux de rendez-vous', 'Lieux de rendez-vous',
        trip_admin_section_capability(), 'eventshare-places', __NAMESPACE__ . '\render_places_admin');
});

function render_places_admin() {
    if (!can_moderate_eventshare()) {
        return;
    }
    $places = get_posts([
        'post_type' => 'eventshare_place', 'post_status' => ['pending', 'publish'],
        'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC',
    ]);
    $notice = [
        'approved' => 'Lieu validé. Il est disponible dans les propositions de sortie.',
        'rejected' => 'Proposition refusée.',
        'invalid' => 'Le lieu n’a pas pu être enregistré. Vérifie le nom et le repère.',
        'stale' => 'La proposition a déjà été traitée ou est introuvable.',
    ];
    $result = $_GET['lieu'] ?? '';
    ?>
    <div class="wrap">
        <h1>Lieux de rendez-vous</h1>
        <p class="description"><?php esc_html_e('Un membre peut proposer une sortie avec son lieu en attente. Les demandes d’inscription restent en liste d’attente jusqu’à la validation du lieu. Vérifie le repère sur la carte avant de valider. Le lieu devient alors disponible pour les autres sorties.', 'eventshare'); ?></p>
        <?php if (is_string($result) && isset($notice[$result])): ?>
            <div class="notice <?php echo in_array($result, ['approved', 'rejected'], true) ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html($notice[$result]); ?></p></div>
        <?php endif; ?>
        <?php foreach (['pending' => 'Propositions à valider', 'publish' => 'Lieux validés'] as $status => $heading): ?>
            <h2><?php echo esc_html($heading); ?></h2>
            <?php $entries = array_filter($places, static fn($place) => $place->post_status === $status); ?>
            <?php if (!$entries): ?><p>Aucun lieu dans cette liste.</p><?php else: ?>
                <table class="widefat striped">
                    <thead><tr><th scope="col">Lieu</th><th scope="col">Indications</th><th scope="col">Repère</th><?php if ($status === 'pending'): ?><th scope="col">Action</th><?php endif; ?></tr></thead>
                    <tbody><?php foreach ($entries as $place): ?>
                        <tr>
                            <th scope="row"><?php echo esc_html($place->post_title); ?></th>
                            <td><?php echo esc_html(get_post_meta($place->ID, '_es_place_details', true)); ?></td>
                            <td><a href="<?php echo esc_url(meeting_map_url(get_post_meta($place->ID, '_es_place_map', true))); ?>" target="_blank" rel="noopener">Ouvrir sur Google Maps</a></td>
                            <?php if ($status === 'pending'): ?>
                                <td><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                    <input type="hidden" name="action" value="eventshare_review_place">
                                    <input type="hidden" name="place" value="<?php echo esc_attr($place->ID); ?>">
                                    <?php wp_nonce_field('eventshare_review_place_' . $place->ID); ?>
                                    <button class="button button-primary" name="decision" value="publish">Valider</button>
                                    <button class="button" name="decision" value="draft">Refuser</button>
                                </form></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table>
            <?php endif; ?>
        <?php endforeach; ?>
        <?php if (current_user_can('manage_options')): ?>
        <h2>Ajouter un lieu déjà validé</h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="eventshare_add_place">
            <?php wp_nonce_field('eventshare_add_place'); ?>
            <p><label>Nom du lieu <input type="text" name="es_place" required maxlength="140"></label></p>
            <p><label>Adresse ou indications <input type="text" name="es_details"></label></p>
            <p><label>Lien Google Maps ou coordonnées GPS <input type="text" name="es_map" required maxlength="2048"></label></p>
            <button class="button button-primary">Ajouter au catalogue</button>
        </form>
        <?php endif; ?>
    </div>
    <?php
}

function redirect_places_admin($notice) {
    wp_safe_redirect(add_query_arg('lieu', $notice, places_admin_url()), 303);
    exit;
}

add_action('admin_post_eventshare_add_place', static function () {
    if (!current_user_can('manage_options') || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        wp_die('Action réservée à l’administration.', '', ['response' => 403]);
    }
    check_admin_referer('eventshare_add_place');
    $result = create_meeting_place(place_submission_fields(), 'publish');
    redirect_places_admin(!is_wp_error($result) && $result ? 'approved' : 'invalid');
});

add_action('admin_post_eventshare_review_place', static function () {
    if (!can_moderate_eventshare() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        wp_die('Action réservée à l’administration.', '', ['response' => 403]);
    }
    $id = absint($_POST['place'] ?? 0);
    check_admin_referer('eventshare_review_place_' . $id);
    $place = get_post($id);
    $decision = $_POST['decision'] ?? '';
    if (!$place || $place->post_type !== 'eventshare_place' || $place->post_status !== 'pending'
        || !in_array($decision, ['publish', 'draft'], true)) {
        redirect_places_admin('stale');
    }
    if ($decision === 'publish' && !meeting_map_url(get_post_meta($id, '_es_place_map', true))) {
        redirect_places_admin('invalid');
    }
    $result = wp_update_post(['ID' => $id, 'post_status' => $decision], true);
    if ($result === $id && $decision === 'publish') {
        refresh_trips_for_place($id);
    }
    redirect_places_admin($result === $id ? ($decision === 'publish' ? 'approved' : 'rejected') : 'invalid');
});
