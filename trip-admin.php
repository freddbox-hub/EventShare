<?php
namespace EventShare;

defined('ABSPATH') || exit;

const MODERATOR_ROLE = 'eventshare_moderator';
const MODERATOR_CAPABILITY = 'eventshare_follow_trips';
const TRIP_FOLLOWUP_PAGE = 'eventshare-trip-followup';

function can_moderate_eventshare() {
    return current_user_can('manage_options') || current_user_can(MODERATOR_CAPABILITY);
}

add_action('init', static function () {
    if (!get_role(MODERATOR_ROLE)) {
        add_role(MODERATOR_ROLE, __('Modérateur EventShare', 'eventshare'), [
            'read' => true,
            MODERATOR_CAPABILITY => true,
        ]);
    }
});

function is_restricted_trip_moderator($user) {
    return $user instanceof \WP_User && in_array(MODERATOR_ROLE, $user->roles, true)
        && !user_can($user, 'manage_options');
}

function trip_followup_url() {
    return admin_url('admin.php?page=' . TRIP_FOLLOWUP_PAGE);
}

function trip_admin_parent() {
    return is_restricted_trip_moderator(wp_get_current_user()) ? TRIP_FOLLOWUP_PAGE : 'edit.php?post_type=eventshare_trip';
}

function trip_admin_section_capability() {
    return is_restricted_trip_moderator(wp_get_current_user()) ? MODERATOR_CAPABILITY : 'manage_options';
}

function trip_admin_section_url($page, $args = []) {
    return add_query_arg(['page' => $page] + $args, admin_url(
        is_restricted_trip_moderator(wp_get_current_user()) ? 'admin.php' : 'edit.php?post_type=eventshare_trip'
    ));
}

add_filter('login_redirect', static function ($redirect, $requested, $user) {
    return is_restricted_trip_moderator($user) ? trip_followup_url() : $redirect;
}, 20, 3);

add_action('admin_init', static function () {
    if (!is_restricted_trip_moderator(wp_get_current_user())) {
        return;
    }
    $screen = $GLOBALS['pagenow'] ?? '';
    $action = $_REQUEST['action'] ?? '';
    if ($screen === 'admin.php' && in_array($_GET['page'] ?? '', [
        TRIP_FOLLOWUP_PAGE, 'eventshare-places', 'eventshare-member-activity', 'eventshare-cleanup',
    ], true)) {
        return;
    }
    if (in_array($screen, ['edit-tags.php', 'term.php'], true) && ($_REQUEST['taxonomy'] ?? '') === TRIP_CATEGORY
        && (($_REQUEST['post_type'] ?? 'eventshare_trip') === 'eventshare_trip')) {
        return;
    }
    if ($screen === 'admin-post.php' && in_array($action, [
        'eventshare_review_place', 'es_cleanup_prepare', 'es_cleanup_download', 'es_guest_booking', 'eventshare_receipt',
    ], true)) {
        return;
    }
    if (wp_doing_ajax() && ($_POST['taxonomy'] ?? '') === TRIP_CATEGORY
        && in_array($action, ['add-tag', 'delete-tag', 'inline-save-tax'], true)) {
        return;
    }
    if (wp_doing_ajax() || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        wp_die(esc_html__('Accès limité à Sorties.', 'eventshare'), '', ['response' => 403]);
    }
    wp_safe_redirect(trip_followup_url());
    exit;
});

function can_follow_trips() {
    return current_user_can('manage_options') || current_user_can('moderate_comments')
        || current_user_can(MODERATOR_CAPABILITY);
}

function selected_trip_admin_view() {
    $view = $_GET['es_view'] ?? '';
    if ($view === 'archives') {
        return 'archives';
    }
    return $view === 'ready' && can_moderate_eventshare() ? 'ready' : 'active';
}

function trip_admin_view_links($url) {
    $selected = selected_trip_admin_view();
    $links = [];
    $labels = ['active' => 'À suivre'];
    if (can_moderate_eventshare()) {
        $labels['ready'] = 'Prêtes à archiver';
    }
    $labels['archives'] = 'Archives';
    foreach ($labels as $view => $label) {
        $current = $selected === $view ? ' class="current" aria-current="page"' : '';
        $links[$view] = sprintf('<a href="%s"%s>%s</a>',
            esc_url(add_query_arg('es_view', $view, $url)), $current, esc_html($label));
    }
    return $links;
}

function trip_admin_status($id) {
    $state = state($id);
    if (trip_is_editable($state) && registration_mode($id) !== 'internal') {
        return REGISTRATION_MODES[registration_mode($id)];
    }
    switch ($state['status'] ?? '') {
        case 'archived': return 'Archivée';
        case 'cancelled': return 'Annulée';
        case 'settled':
            if (fixed_fee_pending_count($id)) {
                return __('Participations fixes en attente', 'eventshare');
            }
            return trip_archive_allowed($id, $state) ? 'Prête à archiver' : 'Remboursements en attente';
        case 'closed':
            if (pending_attendance_count(rows('participants', $id), $id)) {
                return 'Présences à confirmer';
            }
            if (in_array('pending', array_column(rows('expenses', $id), 'status'), true)) {
                return 'Dépenses à valider';
            }
            if (fixed_fee_pending_count($id)) {
                return __('Participations fixes en attente', 'eventshare');
            }
            return trip_archive_allowed($id, $state) ? 'Prête à archiver' : 'Sortie clôturée';
        case 'open':
        case 'full':
            if (!trip_place_confirmed($id)) {
                return 'Lieu à valider';
            }
            if (!trip_registration_open($id, $state)) {
                return 'Inscriptions fermées';
            }
            return $state['status'] === 'full' ? 'Complet · Liste d’attente' : 'Inscriptions ouvertes';
        default: return 'À configurer';
    }
}

function trip_admin_status_label($id) {
    $status = state($id)['status'] ?? '';
    $style = in_array($status, ['archived', 'cancelled'], true) ? $status : 'active';
    return sprintf('<span class="es-admin-trip-status es-admin-trip-%s">%s</span>',
        esc_attr($style), esc_html(trip_admin_status($id)));
}

add_action('admin_enqueue_scripts', static function ($hook) {
    $screen = get_current_screen();
    if ($screen && ($screen->id === 'edit-eventshare_trip' || $hook === 'toplevel_page_eventshare-trip-followup')) {
        wp_enqueue_style('eventshare-trip-admin', plugins_url('trip-admin.css', __FILE__), [], '1.1');
    }
});

add_filter('views_edit-eventshare_trip', static function ($views) {
    return can_follow_trips() ? trip_admin_view_links(admin_url('edit.php?post_type=eventshare_trip')) : $views;
});

add_filter('manage_edit-eventshare_trip_columns', static function ($columns) {
    if (can_follow_trips()) {
        $date = $columns['date'] ?? null;
        unset($columns['date']);
        $columns['eventshare_status'] = 'Statut EventShare';
        if ($date !== null) {
            $columns['date'] = $date;
        }
    }
    return $columns;
});

add_action('manage_eventshare_trip_posts_custom_column', static function ($column, $id) {
    if ($column === 'eventshare_status' && can_follow_trips()) {
        echo trip_admin_status_label($id);
    }
}, 10, 2);

add_action('pre_get_posts', static function ($query) {
    global $pagenow;
    if (is_admin() && $pagenow === 'edit.php' && $query->is_main_query()
        && $query->get('post_type') === 'eventshare_trip' && can_follow_trips()) {
        $view = selected_trip_admin_view();
        if ($view === 'ready') {
            $candidates = get_posts([
                'post_type' => 'eventshare_trip', 'post_status' => 'publish',
                'numberposts' => -1, 'fields' => 'ids', 'eventshare_admin_view' => 'active',
                'suppress_filters' => false,
            ]);
            $ready = array_values(array_filter($candidates, static fn($id) => trip_bulk_archive_action($id) !== ''));
            $limited = $query->get('post__in');
            if ($limited) {
                $ready = array_intersect($ready, $limited);
            }
            $query->set('post__in', $ready ?: [0]);
        } else {
            $query->set('eventshare_admin_view', $view);
        }
    }
});

add_filter('posts_where', static function ($where, $query) {
    global $wpdb;
    $view = $query->get('eventshare_admin_view');
    if (!is_admin() || $query->get('post_type') !== 'eventshare_trip' || !can_follow_trips()
        || !in_array($view, ['active', 'archives'], true)) {
        return $where;
    }
    $operator = $view === 'archives' ? 'EXISTS' : 'NOT EXISTS';
    $state = table('state');
    return $where . " AND $operator (SELECT 1 FROM $state trip_state WHERE trip_state.trip_id={$wpdb->posts}.ID AND trip_state.status='archived')";
}, 10, 2);

// A moderator without post-editing rights can use a read-only list without gaining editing capabilities.
add_action('admin_menu', static function () {
    if (is_restricted_trip_moderator(wp_get_current_user())) {
        add_menu_page('Sorties', 'Sorties', MODERATOR_CAPABILITY, TRIP_FOLLOWUP_PAGE,
            __NAMESPACE__ . '\render_trip_followup', 'dashicons-calendar-alt');
        add_submenu_page(TRIP_FOLLOWUP_PAGE, 'Catégories de sorties', 'Catégories de sorties',
            MODERATOR_CAPABILITY, 'edit-tags.php?taxonomy=' . TRIP_CATEGORY . '&post_type=eventshare_trip');
    }
}, 5);

add_action('admin_menu', static function () {
    if (is_restricted_trip_moderator(wp_get_current_user())) {
        foreach ($GLOBALS['menu'] as $entry) {
            if ($entry[2] !== TRIP_FOLLOWUP_PAGE) {
                remove_menu_page($entry[2]);
            }
        }
    } elseif (current_user_can('moderate_comments') && !current_user_can('edit_posts')) {
        add_menu_page('Sorties', 'Sorties', 'moderate_comments', TRIP_FOLLOWUP_PAGE,
            __NAMESPACE__ . '\render_trip_followup', 'dashicons-calendar-alt');
    }
}, 999);

add_filter('parent_file', static function ($parent) {
    $screen = get_current_screen();
    return is_restricted_trip_moderator(wp_get_current_user()) && $screen && $screen->taxonomy === TRIP_CATEGORY
        ? TRIP_FOLLOWUP_PAGE : $parent;
});

function render_trip_admin_help() {
    ?>
    <details class="es-admin-trip-help">
        <summary><?php esc_html_e('Comment ça marche ?', 'eventshare'); ?></summary>
        <p><?php esc_html_e('À suivre regroupe les sorties en cours et celles qui attendent une action. Prêtes à archiver affiche les sorties dont les étapes requises sont terminées. Archives permet de consulter les sorties archivées. La colonne Statut EventShare indique où en est chaque sortie.', 'eventshare'); ?></p>
        <p>Depuis le calendrier, choisis le mode à la création. Décoche ton inscription pour organiser sans participer. Pour changer le mode, utilise Modifier la sortie sur la fiche. Les inscriptions actives, véhicules, invités et opérations financières verrouillent le changement. Sélectionne le texte de la description puis utilise la barre de mise en forme.</p>
        <ol>
            <li><?php esc_html_e('Publie la sortie, vérifie le lieu et les véhicules si le covoiturage est actif, puis ferme les inscriptions.', 'eventshare'); ?></li>
            <li><?php esc_html_e('Confirme les présences. Si le partage des frais est activé, ouvre la saisie, valide les dépenses et vérifie l’aperçu avant de finaliser le calcul.', 'eventshare'); ?></li>
            <li><?php esc_html_e('Enregistre les règlements fixes et les remboursements suivis, puis archive la sortie quand les confirmations attendues sont terminées.', 'eventshare'); ?></li>
        </ol>
        <p><strong><?php esc_html_e('Stage payant', 'eventshare'); ?></strong> — <?php esc_html_e('Indique 30 € par personne. Dans Participation fixe, coche « Payé » après réception du règlement et enregistre le tableau.', 'eventshare'); ?></p>
        <p><strong><?php esc_html_e('Sortie avec covoiturage', 'eventshare'); ?></strong> — <?php esc_html_e('Si un conducteur avance le carburant, répartis la dépense entre les personnes concernées. Le bénéficiaire peut cocher « Reçu » dans Remboursements lorsque le suivi est activé.', 'eventshare'); ?></p>
    </details>
    <?php
}

add_action('admin_notices', static function () {
    $screen = get_current_screen();
    if ($screen && $screen->id === 'edit-eventshare_trip' && can_follow_trips()) {

        render_trip_admin_help();
    }
});

function render_trip_followup() {
    if (!can_follow_trips()) {
        return;
    }
    $url = trip_followup_url();
    $paged = max(1, absint($_GET['paged'] ?? 1));
    $trips = new \WP_Query([
        'post_type' => 'eventshare_trip',
        'post_status' => 'publish',
        'posts_per_page' => 20,
        'paged' => $paged,
        'eventshare_admin_view' => selected_trip_admin_view(),
    ]);
    ?>
    <div class="wrap">
        <h1>Sorties</h1>
        <?php render_trip_admin_help(); ?>
        <nav class="nav-tab-wrapper" aria-label="Vues des sorties">
            <?php foreach (trip_admin_view_links($url) as $view => $link): ?>
                <span class="nav-tab<?php echo $view === selected_trip_admin_view() ? ' nav-tab-active' : ''; ?>"><?php echo wp_kses_post($link); ?></span>
            <?php endforeach; ?>
        </nav>
        <table class="widefat striped">
            <thead><tr><th scope="col">Sortie</th><th scope="col">Organisateur</th><th scope="col">Date</th><th scope="col">Statut EventShare</th></tr></thead>
            <tbody>
            <?php foreach ($trips->posts as $trip):
                [$start, $end] = trip_date_span($trip->ID);
                ?>
                <tr>
                    <th scope="row"><a href="<?php echo esc_url(get_permalink($trip)); ?>"><?php echo esc_html(get_the_title($trip)); ?></a></th>
                    <td><?php echo esc_html(get_the_author_meta('display_name', $trip->post_author)); ?></td>
                    <td><?php echo esc_html($start ? trip_date_label($start, $end) : '—'); ?></td>
                    <td><?php echo trip_admin_status_label($trip->ID); ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$trips->posts): ?><tr><td colspan="4">Aucune sortie dans cette vue.</td></tr><?php endif; ?>
            </tbody>
        </table>
        <?php echo wp_kses_post(paginate_links(['current' => $paged, 'total' => $trips->max_num_pages,
            'base' => add_query_arg(['es_view' => selected_trip_admin_view(), 'paged' => '%#%'], $url)])); ?>
    </div>
    <?php
}
function trip_bulk_archive_action($id) {
    if (get_post_type($id) !== 'eventshare_trip' || get_post_status($id) !== 'publish' || !owner($id)) {
        return '';
    }
    $state = state($id);
    if (!$state) {
        return '';
    }
    if (trip_archive_allowed($id, $state)) {
        return 'trip_archive';
    }
    if (!trip_can_finish_directly($id, $state)) {
        return '';
    }
    $statuses = array_column(rows('participants', $id), 'status');
    return array_intersect($statuses, ['present', 'absent']) || guest_count($id, 'present') || guest_count($id, 'absent') ? 'trip_finish' : '';
}

add_filter('bulk_actions-edit-eventshare_trip', static function ($actions) {
    if (current_user_can('manage_options') && selected_trip_admin_view() !== 'archives'
        && ($_GET['post_status'] ?? '') !== 'trash') {
        $actions['es_bulk_archive'] = 'Archiver les sorties sélectionnées';
    }
    return $actions;
});

add_filter('wp_list_table_show_post_checkbox', static function ($show, $post) {
    return $show || (current_user_can('manage_options') && trip_bulk_archive_action($post->ID) !== '');
}, 10, 2);

add_filter('handle_bulk_actions-edit-eventshare_trip', static function ($redirect, $action, $ids) {
    if ($action !== 'es_bulk_archive' || !current_user_can('manage_options')) {
        return $redirect;
    }
    $archived = 0;
    $skipped = 0;
    foreach (array_unique(array_map('absint', $ids)) as $id) {
        $trip_action = trip_bulk_archive_action($id);
        if ($trip_action === '') {
            $skipped++;
            continue;
        }
        $request = new \WP_REST_Request('POST');
        $request->set_param('action', $trip_action);
        $result = mutate($id, $request);
        if (is_wp_error($result)) {
            $skipped++;
        } else {
            $archived++;
        }
    }
    return add_query_arg(['es_archived' => $archived, 'es_archive_skipped' => $skipped], $redirect);
}, 10, 3);

add_action('admin_notices', static function () {
    $screen = get_current_screen();
    if (!$screen || $screen->id !== 'edit-eventshare_trip' || !current_user_can('manage_options')
        || !isset($_GET['es_archived'], $_GET['es_archive_skipped'])) {
        return;
    }
    $archived = absint($_GET['es_archived']);
    $skipped = absint($_GET['es_archive_skipped']);
    $messages = [];
    if ($archived) {
        $messages[] = sprintf(_n('%s sortie archivée.', '%s sorties archivées.', $archived, 'eventshare'), number_format_i18n($archived));
    }
    if ($skipped) {
        $messages[] = sprintf(_n('%s sortie ignorée. Vérifie son statut avant de l’archiver.',
            '%s sorties ignorées. Vérifie leurs statuts avant de les archiver.', $skipped, 'eventshare'), number_format_i18n($skipped));
    }
    if ($messages) {
        printf('<div class="notice %s is-dismissible"><p>%s</p></div>',
            $skipped ? 'notice-warning' : 'notice-success', esc_html(implode(' ', $messages)));
    }
});
