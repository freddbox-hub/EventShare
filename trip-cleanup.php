<?php
namespace EventShare;

defined('ABSPATH') || exit;

function archived_cleanup_url($args = []) {
    return trip_admin_section_url('eventshare-cleanup', $args);
}

function archived_cleanup_candidate($id, $cutoff) {
    if (get_post_type($id) !== 'eventshare_trip' || get_post_status($id) !== 'publish'
        || (state($id)['status'] ?? '') !== 'archived') {
        return false;
    }
    [$start, $end] = trip_date_span($id);
    return $start && ($end ?? $start) < $cutoff
        && !array_filter(rows('transfers', $id), static fn($transfer) => $transfer['status'] !== 'confirmed');
}

function archived_cleanup_allowed($id, $cutoff) {
    return current_user_can('manage_options') && current_user_can('delete_post', $id)
        && archived_cleanup_candidate($id, $cutoff);
}

function archived_cleanup_tables() {
    $tables = ['state', 'participants', 'vehicles', 'guests', 'expenses', 'settlements', 'transfers', 'audit'];
    if (get_option('eventshare_receipts_schema') === '1') {
        $tables[] = 'receipts';
    }
    if (get_option('es_discussion_schema') === '1') {
        $tables[] = 'discussion';
    }
    return $tables;
}

function archived_cleanup_backup($id) {
    global $wpdb;
    $post = get_post($id);
    $terms = wp_get_object_terms($id, get_object_taxonomies('eventshare_trip'), ['orderby' => 'term_id']);
    if (!$post || is_wp_error($terms)) {
        throw new \RuntimeException('Impossible de lire la fiche ou ses catégories.');
    }
    $comments = [];
    foreach (get_comments(['post_id' => $id, 'status' => 'all', 'orderby' => 'comment_ID', 'order' => 'ASC']) as $comment) {
        $comments[] = ['comment' => $comment->to_array(), 'meta' => get_comment_meta($comment->comment_ID)];
    }
    $tables = [];
    foreach (archived_cleanup_tables() as $name) {
        $data = rows($name, $id);
        if ($wpdb->last_error || !is_array($data)) {
            throw new \RuntimeException('Impossible de lire le journal ou les données EventShare.');
        }
        usort($data, static fn($a, $b) => (int) ($a['id'] ?? $a['expense_id'] ?? 0) <=> (int) ($b['id'] ?? $b['expense_id'] ?? 0));
        $tables[$name] = $data;
    }
    return ['post' => $post->to_array(), 'meta' => get_post_meta($id), 'terms' => $terms, 'comments' => $comments, 'eventshare' => $tables];
}

function archived_cleanup_key($token) {
    return 'es_cleanup_plan_' . $token;
}

function archived_cleanup_plan($token) {
    if (!is_string($token) || !preg_match('/^[a-zA-Z0-9]{32}$/D', $token) || !can_moderate_eventshare()) {
        return false;
    }
    $plan = get_transient(archived_cleanup_key($token));
    if (!$plan && current_user_can('manage_options')) {
        $plan = get_transient('es_cleanup_' . get_current_user_id() . '_' . $token);
    }
    return $plan && (current_user_can('manage_options') || (int) ($plan['creator'] ?? 0) === get_current_user_id())
        ? $plan : false;
}

add_action('admin_menu', static function () {
    add_submenu_page(trip_admin_parent(), 'Nettoyage EventShare', 'Nettoyage',
        trip_admin_section_capability(), 'eventshare-cleanup', __NAMESPACE__ . '\render_archived_cleanup');
});

function render_archived_cleanup() {
    if (!can_moderate_eventshare()) {
        return;
    }
    $token = $_GET['plan'] ?? '';
    $plan = archived_cleanup_plan($token);
    $date = isset($_GET['avant']) && is_string($_GET['avant']) ? wp_unslash($_GET['avant']) : '';
    $cutoff = meeting_day($date);
    ?>
    <div class="wrap">
        <h1>Nettoyage des sorties</h1>
        <p class="description"><?php esc_html_e('Choisis une date limite, puis sélectionne les anciennes sorties archivées que tu reconnais comme des tests. La préparation permet de vérifier la liste et de télécharger une sauvegarde JSON des fiches et des données associées. La suppression définitive intervient après confirmation par un administrateur.', 'eventshare'); ?></p>
        <?php if (isset($_GET['supprimees'], $_GET['ignorees'])): ?>
            <div class="notice notice-info"><p><?php printf('Sorties supprimées : %s. Sorties conservées : %s.',
                esc_html(number_format_i18n(absint($_GET['supprimees']))), esc_html(number_format_i18n(absint($_GET['ignorees'])))); ?></p></div>
        <?php endif; ?>
        <?php if (($_GET['aucune'] ?? '') === '1'): ?>
            <div class="notice notice-warning"><p>Sélectionne des sorties de test éligibles.</p></div>
        <?php endif; ?>
        <?php if ($plan): ?>
            <h2>Vérifier la sélection</h2>
            <ul><?php foreach ($plan['ids'] as $id): ?><li><?php echo esc_html(get_the_title($id)); ?></li><?php endforeach; ?></ul>
            <p>La sauvegarde JSON contient les fiches et leurs données liées, y compris les e-mails et les justificatifs éventuels. Conserve-la dans un endroit privé.</p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('es_cleanup_download_' . $token); ?>
                <input type="hidden" name="action" value="es_cleanup_download">
                <input type="hidden" name="plan" value="<?php echo esc_attr($token); ?>">
                <?php submit_button('Télécharger la sauvegarde', 'secondary'); ?>
            </form>
            <?php if (current_user_can('manage_options')): ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('es_cleanup_delete_' . $token); ?>
                <input type="hidden" name="action" value="es_cleanup_delete">
                <input type="hidden" name="plan" value="<?php echo esc_attr($token); ?>">
                <p><label><input type="checkbox" name="confirm" value="1" required> J’ai conservé la sauvegarde et je confirme la suppression définitive de ces sorties de test.</label></p>
                <?php submit_button('Supprimer définitivement les sorties sélectionnées'); ?>
            </form>
            <?php else: ?>
                <p>Transmets le lien de la sélection à un administrateur pour qu’il la vérifie et confirme la suppression.</p>
                <p><label>Lien de la sélection
                    <input type="url" class="large-text" readonly value="<?php echo esc_url(add_query_arg(
                        ['post_type' => 'eventshare_trip', 'page' => 'eventshare-cleanup', 'plan' => $token], admin_url('edit.php')
                    )); ?>">
                </label></p>
            <?php endif; ?>
            <p><a href="<?php echo esc_url(archived_cleanup_url(['avant' => $plan['date']])); ?>">Retour à la sélection</a></p>
        <?php else: ?>
            <p>Sélectionne uniquement les sorties que tu reconnais comme des tests. La date de fin doit être antérieure à la date choisie.</p>
            <?php $restricted = is_restricted_trip_moderator(wp_get_current_user()); ?>
            <form method="get" action="<?php echo esc_url(admin_url($restricted ? 'admin.php' : 'edit.php')); ?>">
                <?php if (!$restricted): ?><input type="hidden" name="post_type" value="eventshare_trip"><?php endif; ?>
                <input type="hidden" name="page" value="eventshare-cleanup">
                <label>Date limite <input type="date" name="avant" value="<?php echo esc_attr($date); ?>" required></label>
                <?php submit_button('Rechercher les sorties archivées', 'secondary', 'search', false); ?>
            </form>
            <?php if ($cutoff):
                $trips = get_posts([
                    'post_type' => 'eventshare_trip', 'post_status' => 'publish', 'numberposts' => -1,
                    'fields' => 'ids', 'eventshare_admin_view' => 'archives', 'suppress_filters' => false,
                ]);
                $trips = array_values(array_filter($trips, static fn($id) => archived_cleanup_candidate($id, $cutoff)));
                $page = max(1, absint($_GET['lots'] ?? 1));
                $total_pages = (int) ceil(count($trips) / 20);
                $trips = array_slice($trips, ($page - 1) * 20, 20);
                ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('es_cleanup_prepare'); ?>
                    <input type="hidden" name="action" value="es_cleanup_prepare">
                    <input type="hidden" name="avant" value="<?php echo esc_attr($date); ?>">
                    <table class="widefat striped">
                        <thead><tr><th scope="col">Choisir</th><th scope="col">Sortie archivée</th><th scope="col">Date</th><th scope="col">Organisateur</th></tr></thead>
                        <tbody>
                        <?php foreach ($trips as $id):
                            $title = get_the_title($id);
                            [$start, $end] = trip_date_span($id);
                            ?>
                            <tr>
                                <td><input type="checkbox" name="trips[]" value="<?php echo esc_attr($id); ?>" aria-label="<?php echo esc_attr('Sélectionner ' . $title); ?>"></td>
                                <th scope="row"><a href="<?php echo esc_url(get_permalink($id)); ?>"><?php echo esc_html($title); ?></a></th>
                                <td><?php echo esc_html(trip_date_label($start, $end)); ?></td>
                                <td><?php echo esc_html(get_the_author_meta('display_name', (int) get_post_field('post_author', $id))); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$trips): ?><tr><td colspan="4">Aucune sortie éligible sur cette page.</td></tr><?php endif; ?>
                        </tbody>
                    </table>
                    <?php if ($trips) { submit_button('Préparer la sauvegarde'); } ?>
                </form>
                <?php echo wp_kses_post(paginate_links(['current' => $page, 'total' => $total_pages,
                    'base' => archived_cleanup_url(['avant' => $date, 'lots' => '%#%'])])); ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php
}

add_action('admin_post_es_cleanup_prepare', static function () {
    if (!can_moderate_eventshare()) {
        wp_die('Accès réservé à la modération EventShare.', '', ['response' => 403]);
    }
    check_admin_referer('es_cleanup_prepare');
    $date = isset($_POST['avant']) && is_string($_POST['avant']) ? wp_unslash($_POST['avant']) : '';
    $cutoff = meeting_day($date);
    $selection = isset($_POST['trips']) && is_array($_POST['trips']) ? array_slice($_POST['trips'], 0, 20) : [];
    $ids = $cutoff ? array_values(array_filter(array_unique(array_map('absint', $selection)),
        static fn($id) => archived_cleanup_candidate($id, $cutoff))) : [];
    if (!$ids) {
        wp_safe_redirect(archived_cleanup_url(['avant' => $date, 'aucune' => '1']));
        exit;
    }
    $token = wp_generate_password(32, false, false);
    if (!set_transient(archived_cleanup_key($token), [
        'ids' => $ids, 'date' => $date, 'creator' => get_current_user_id(),
    ], HOUR_IN_SECONDS)) {
        wp_die('La sélection n’a pas pu être enregistrée.');
    }
    wp_safe_redirect(archived_cleanup_url(['plan' => $token]));
    exit;
});

function require_archived_cleanup_plan($action) {
    $token = $_POST['plan'] ?? '';
    if (!is_string($token) || !can_moderate_eventshare()
        || ($action === 'delete' && !current_user_can('manage_options'))) {
        wp_die('Accès refusé pour cette action.', '', ['response' => 403]);
    }
    check_admin_referer('es_cleanup_' . $action . '_' . $token);
    $plan = archived_cleanup_plan($token);
    if (!$plan) {
        wp_die('La sélection a expiré. Reviens à la liste pour recommencer.');
    }
    return [$token, $plan];
}

add_action('admin_post_es_cleanup_download', static function () {
    [$token, $plan] = require_archived_cleanup_plan('download');
    try {
        $hashes = [];
        $entries = [];
        $cutoff = meeting_day($plan['date']);
        foreach ($plan['ids'] as $id) {
            if (!archived_cleanup_candidate($id, $cutoff)) {
                throw new \RuntimeException('Une sortie a changé de statut. Recommence la sélection.');
            }
            $snapshot = wp_json_encode(archived_cleanup_backup($id));
            if ($snapshot === false) {
                throw new \RuntimeException('Impossible de préparer la sauvegarde.');
            }
            $entries[] = $snapshot;
            $hashes[$id] = hash('sha256', $snapshot);
        }
        $plan['hashes'] = $hashes;
        if (!set_transient(archived_cleanup_key($token), $plan, HOUR_IN_SECONDS) && archived_cleanup_plan($token) !== $plan) {
            throw new \RuntimeException('Impossible de vérifier la sauvegarde avant suppression.');
        }
    } catch (\Throwable $error) {
        wp_die(esc_html($error->getMessage()));
    }
    nocache_headers();
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="eventshare-sauvegarde-' . gmdate('Ymd-His') . '.json"');
    echo '{"format":"eventshare-backup-v1","sorties":[' . implode(',', $entries) . ']}';
    exit;
});

function delete_archived_test_trip($id, $cutoff, $hash) {
    global $wpdb;
    try {
        write($wpdb->query('START TRANSACTION'));
        $locked = $wpdb->get_var($wpdb->prepare(
            'SELECT trip_id FROM ' . table('state') . ' WHERE trip_id=%d FOR UPDATE', $id
        ));
        if (!$locked || !archived_cleanup_allowed($id, $cutoff)) {
            throw new \RuntimeException();
        }
        $snapshot = wp_json_encode(archived_cleanup_backup($id));
        if ($snapshot === false || !hash_equals($hash, hash('sha256', $snapshot))) {
            throw new \RuntimeException();
        }
        foreach (archived_cleanup_tables() as $name) {
            write($wpdb->delete(table($name), ['trip_id' => $id]));
        }
        if (!wp_delete_post($id, true)) {
            throw new \RuntimeException();
        }
        write($wpdb->query('COMMIT'));
        return true;
    } catch (\Throwable $error) {
        $wpdb->query('ROLLBACK');
        clean_post_cache($id);
        return false;
    }
}

add_action('admin_post_es_cleanup_delete', static function () {
    [$token, $plan] = require_archived_cleanup_plan('delete');
    if (($_POST['confirm'] ?? '') !== '1' || empty($plan['hashes'])) {
        wp_die('Télécharge la sauvegarde et confirme la suppression avant de continuer.');
    }
    delete_transient(archived_cleanup_key($token));
    delete_transient('es_cleanup_' . get_current_user_id() . '_' . $token);
    $cutoff = meeting_day($plan['date']);
    $deleted = 0;
    foreach ($plan['ids'] as $id) {
        if (isset($plan['hashes'][$id]) && delete_archived_test_trip($id, $cutoff, $plan['hashes'][$id])) {
            $deleted++;
        }
    }
    wp_safe_redirect(archived_cleanup_url(['avant' => $plan['date'], 'supprimees' => $deleted,
        'ignorees' => count($plan['ids']) - $deleted]));
    exit;
});
