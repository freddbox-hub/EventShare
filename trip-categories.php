<?php
namespace EventShare;

defined('ABSPATH') || exit;

const TRIP_CATEGORY = 'es_trip_category';
const TRIP_CATEGORY_CAPABILITY = 'eventshare_manage_trip_categories';

add_filter('map_meta_cap', static function ($caps, $cap, $user_id) {
    if ($cap !== TRIP_CATEGORY_CAPABILITY) {
        return $caps;
    }
    $user = get_userdata($user_id);
    if ($user && !empty($user->allcaps[MODERATOR_CAPABILITY])) {
        return [MODERATOR_CAPABILITY];
    }
    return ['manage_categories'];
}, 10, 3);

add_action('init', function () {
    register_taxonomy(TRIP_CATEGORY, 'eventshare_trip', [
        'labels' => [
            'name' => 'Catégories de sorties',
            'singular_name' => 'Catégorie de sortie',
            'menu_name' => 'Catégories de sorties',
            'add_new_item' => 'Ajouter une catégorie de sortie',
            'edit_item' => 'Modifier la catégorie de sortie',
        ],
        'hierarchical' => true,
        'capabilities' => [
            'manage_terms' => TRIP_CATEGORY_CAPABILITY,
            'edit_terms' => TRIP_CATEGORY_CAPABILITY,
            'delete_terms' => TRIP_CATEGORY_CAPABILITY,
        ],
        'public' => false,
        'show_ui' => true,
        'show_in_quick_edit' => false,
        'meta_box_cb' => false,
        'rewrite' => false,
    ]);
    if (get_option('es_trip_categories_initialized')) {
        return;
    }
    $defaults = [
        'Sortie vol' => '#2563a6', 'Rando-vol' => '#456633', 'Gonflage' => '#087579',
        'Cross' => '#71459b', 'Permanence' => '#975311', 'Club' => '#a13458',
        'Conférence' => '#445585', 'Théorie' => '#47616a', 'Jeux' => '#9e432a',
    ];
    foreach ($defaults as $name => $color) {
        if (term_exists($name, TRIP_CATEGORY)) {
            continue;
        }
        $term = wp_insert_term($name, TRIP_CATEGORY);
        if (!is_wp_error($term)) {
            update_term_meta($term['term_id'], '_es_category_color', $color);
        } elseif ($term->get_error_code() !== 'term_exists') {
            return;
        }
    }
    update_option('es_trip_categories_initialized', '1');
}, 20);

function trip_category_color($id) {
    return sanitize_hex_color(get_term_meta($id, '_es_category_color', true)) ?: '#204f45';
}

function category_enables_carpool($id) {
    $value = $id ? get_term_meta($id, '_es_category_carpool', true) : '';
    if ($value !== '') {
        return $value === '1';
    }
    $term = $id ? get_term($id, TRIP_CATEGORY) : null;
    return !$term || is_wp_error($term) || !in_array($term->slug, ['permanence', 'club', 'conference', 'theorie', 'jeux'], true);
}

function category_registration_defaults($id) {
    return [
        'guests' => $id && get_term_meta($id, '_es_category_guests', true) === '1',
        'expenses' => $id && get_term_meta($id, '_es_category_expenses', true) === '1',
        'fixed_fee' => $id && get_term_meta($id, '_es_category_fixed_fee', true) === '1',
        'capacity' => $id ? (absint(get_term_meta($id, '_es_category_capacity', true)) ?: '') : '',
    ];
}

function category_carpool_field($enabled, $id = 0) {
    $defaults = category_registration_defaults($id);
    ?>
    <p class="description"><?php esc_html_e('Ces réglages préremplissent les options des nouveaux événements de cette catégorie. L’organisateur peut les adapter dans son formulaire. Les événements déjà créés conservent leurs options.', 'eventshare'); ?></p>
    <input type="hidden" name="es_category_carpool_present" value="1">
    <p><label><input type="checkbox" name="es_category_carpool" value="1"<?php checked($enabled); ?>> Activer le covoiturage par défaut</label></p>
    <p><label><input type="checkbox" name="es_category_guests" value="1"<?php checked($defaults['guests']); ?>> Autoriser les membres à inscrire un invité</label></p>
    <p><label><input type="checkbox" name="es_category_expenses" value="1"<?php checked($defaults['expenses']); ?>> Activer le partage des frais</label></p>
    <?php if (fixed_fee_enabled()): ?>
        <input type="hidden" name="es_category_fixed_fee_present" value="1">
        <p><label><input type="checkbox" name="es_category_fixed_fee" value="1"<?php checked($defaults['fixed_fee']); ?>> <?php esc_html_e('Activer les frais fixes par défaut', 'eventshare'); ?></label></p>
    <?php endif; ?>
    <?php if (fixed_fee_enabled()): ?>
        <p class="description"><?php esc_html_e('Le montant de la participation fixe se saisit pour chaque événement.', 'eventshare'); ?></p>
    <?php endif; ?>
    <p><label>Maximum d’inscrits sans covoiturage <input type="number" name="es_category_capacity" class="small-text" min="1" max="1000" placeholder="Illimité" value="<?php echo esc_attr($defaults['capacity']); ?>"></label></p>
    <?php
}

add_action(TRIP_CATEGORY . '_add_form_fields', function () {
    echo '<div class="form-field">';
    category_carpool_field(true);
    echo '</div>';
    ?>
    <div class="form-field"><label for="es_category_color">Couleur</label>
        <input type="color" id="es_category_color" name="es_category_color" value="#204f45"></div>
    <?php
});

add_action(TRIP_CATEGORY . '_edit_form_fields', function ($term) {
    echo '<tr class="form-field"><th scope="row">Options d’inscription par défaut</th><td>';
    category_carpool_field(category_enables_carpool($term->term_id), $term->term_id);
    echo '</td></tr>';
    ?>
    <tr class="form-field"><th scope="row"><label for="es_category_color">Couleur</label></th>
        <td><input type="color" id="es_category_color" name="es_category_color" value="<?php echo esc_attr(trip_category_color($term->term_id)); ?>"></td></tr>
    <?php
});

function save_trip_category_color($id) {
    if (isset($_POST['es_category_carpool_present']) && current_user_can('edit_term', $id)) {
        update_term_meta($id, '_es_category_carpool', ($_POST['es_category_carpool'] ?? '') === '1' ? '1' : '0');
        foreach (['guests', 'expenses'] as $setting) {
            update_term_meta($id, '_es_category_' . $setting, ($_POST['es_category_' . $setting] ?? '') === '1' ? '1' : '0');
        }
        if (fixed_fee_enabled() && isset($_POST['es_category_fixed_fee_present'])) {
            update_term_meta($id, '_es_category_fixed_fee', ($_POST['es_category_fixed_fee'] ?? '') === '1' ? '1' : '0');
        }
        $capacity = filter_var($_POST['es_category_capacity'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        update_term_meta($id, '_es_category_capacity', $capacity === false ? '' : (string) $capacity);
    }
    $value = $_POST['es_category_color'] ?? '';
    $color = is_string($value) ? sanitize_hex_color(wp_unslash($value)) : '';
    if ($color && current_user_can('edit_term', $id)) {
        update_term_meta($id, '_es_category_color', $color);
    }
}
add_action('created_' . TRIP_CATEGORY, __NAMESPACE__ . '\save_trip_category_color');
add_action('edited_' . TRIP_CATEGORY, __NAMESPACE__ . '\save_trip_category_color');

function trip_category($id) {
    $terms = get_the_terms($id, TRIP_CATEGORY);
    return is_array($terms) ? reset($terms) : null;
}

function render_trip_category_select($selected_id = 0) {
    $terms = get_terms(['taxonomy' => TRIP_CATEGORY, 'hide_empty' => false]);
    ?>
    <label>Catégorie de sortie
        <select name="es_category">
            <option value="0" data-carpool="1">Sans catégorie</option>
            <?php foreach (is_array($terms) ? $terms : [] as $term):
                $defaults = category_registration_defaults($term->term_id);
                ?>
                <option value="<?php echo esc_attr($term->term_id); ?>" data-carpool="<?php echo category_enables_carpool($term->term_id) ? '1' : '0'; ?>"
                    data-guests="<?php echo $defaults['guests'] ? '1' : '0'; ?>" data-expenses="<?php echo $defaults['expenses'] ? '1' : '0'; ?>" data-fixed-fee="<?php echo $defaults['fixed_fee'] ? '1' : '0'; ?>" data-capacity="<?php echo esc_attr($defaults['capacity']); ?>"<?php selected($selected_id, $term->term_id); ?>><?php echo esc_html($term->name); ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php
}

function save_trip_category($id, $value) {
    $category = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($category === false || ($category && !term_exists($category, TRIP_CATEGORY))) {
        return false;
    }
    return !is_wp_error(wp_set_object_terms($id, $category ? [$category] : [], TRIP_CATEGORY));
}

function trip_category_badge($id) {
    $term = trip_category($id);
    if (!$term) {
        return '';
    }
    $color = appearance_hex(trip_category_color($term->term_id), '#204f45');
    return sprintf(
        '<span class="es-category-badge" style="display:inline-block;padding:.12em .5em;border-radius:.35em;font-size:.8em;background:%s;color:%s">%s</span>',
        esc_attr($color), esc_attr(appearance_text($color)), esc_html($term->name)
    );
}

add_action('add_meta_boxes_eventshare_trip', function () {
    add_meta_box('es_trip_category', 'Catégorie de sortie', function ($post) {
        wp_nonce_field('es_trip_category', 'es_trip_category_nonce');
        render_trip_category_select(trip_category($post->ID)->term_id ?? 0);
    }, 'eventshare_trip', 'side');
});

add_action('save_post_eventshare_trip', function ($id) {
    $nonce = $_POST['es_trip_category_nonce'] ?? '';
    if (is_string($nonce) && wp_verify_nonce(wp_unslash($nonce), 'es_trip_category')
        && !wp_is_post_revision($id) && current_user_can('edit_post', $id)) {
        save_trip_category($id, $_POST['es_category'] ?? '0');
    }
});
add_action(TRIP_CATEGORY . '_edit_form', function () {
    submit_button('Enregistrer et passer à la catégorie suivante', 'secondary', 'es_save_next_category');
});

add_filter('redirect_term_location', function ($location, $taxonomy) {
    if ($taxonomy->name !== TRIP_CATEGORY || ($_POST['action'] ?? '') !== 'editedtag'
        || !isset($_POST['es_save_next_category'])) {
        return $location;
    }

    // WordPress has already checked the nonce, permissions and the update result.
    parse_str((string) wp_parse_url($location, PHP_URL_QUERY), $args);
    if (($args['message'] ?? '') !== '3' || isset($args['error'])) {
        return $location;
    }

    $current_id = (int) ($_POST['tag_ID'] ?? 0);
    $terms = get_terms([
        'taxonomy' => TRIP_CATEGORY,
        'hide_empty' => false,
        'orderby' => 'name',
        'order' => 'ASC',
        'fields' => 'ids',
    ]);
    if (is_wp_error($terms) || !in_array($current_id, $terms, true)) {
        return $location;
    }

    $position = array_search($current_id, $terms, true);
    foreach (array_slice($terms, $position + 1) as $next_id) {
        $url = get_edit_term_link($next_id, TRIP_CATEGORY, 'eventshare_trip');
        if ($url) {
            return add_query_arg('message', 3, $url);
        }
    }

    return add_query_arg([
        'taxonomy' => TRIP_CATEGORY,
        'post_type' => 'eventshare_trip',
        'message' => 3,
    ], admin_url('edit-tags.php'));
}, 10, 2);
