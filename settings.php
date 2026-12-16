<?php
namespace EventShare;

defined('ABSPATH') || exit;

function default_expense_categories() {
    return [
        'transport' => 'Transport',
        'hebergement' => 'Hébergement',
        'restauration' => 'Restauration',
        'activite' => 'Activité',
        'divers' => 'Divers',
    ];
}

function eventshare_options() {
    $saved = get_option('eventshare_options', []);
    $defaults = default_expense_categories();
    $options = array_replace([
        'appearance_mode' => 'friendly',
        'appearance_accent' => '#1c594a',
        'appearance_surface' => '#f8faf2',
        'appearance_secondary' => '',
        'appearance_calendar' => '',
        'enabled_expenses' => true,
        'enabled_fixed_fee' => false,
        'show_settlement_details' => true,
        'enabled_receipts' => false,
        'enabled_payment_confirmation' => false,
        'guest_email_confirmation' => false,
        'mail_enabled' => false,
        'mail_test_mode' => false,
        'mail_types' => array_fill_keys(array_keys(notification_types()), true),
        'categories' => $defaults,
        'category_labels' => $defaults,
        'max_vehicles' => 0,
        'max_vehicle_seats' => 100,
    ] + array_fill_keys(array_keys(validation_labels()), true), is_array($saved) ? $saved : []);
    $options['mail_types'] = array_replace(array_fill_keys(array_keys(notification_types()), true), (array) $options['mail_types']);
    return $options;
}

function validation_labels() {
    return [
        'manual_registration_close' => ['Clôturer les inscriptions manuellement', 'Décochée, cette option ferme les nouvelles inscriptions au début de la sortie. La clôture définitive reste manuelle.'],
        'manual_attendance' => ['Confirmer les présences individuellement', 'Décochée, cette option privilégie la confirmation en une fois. La feuille reste accessible pour corriger les absences.'],
        'manual_vehicles' => ['Valider les véhicules proposés', 'Décochée, cette option accepte immédiatement les véhicules proposés.'],
        'manual_expenses' => ['Valider les dépenses saisies', 'Décochée, cette option approuve les dépenses dès leur saisie. Le calcul des remboursements reste manuel.'],
    ];
}

function validation_defaults() {
    return array_intersect_key(eventshare_options(), validation_labels());
}

function trip_requires_validation($id, $key) {
    $settings = get_post_meta($id, '_es_validation_defaults', true);
    return !is_array($settings) || !array_key_exists($key, $settings) || (bool) $settings[$key];
}

function trip_registration_deadline($id) {
    [$day, $end_day] = trip_date_span($id);
    if (!$day) {
        return null;
    }
    if (trip_requires_validation($id, 'manual_registration_close')) {
        return ($end_day ?? $day)->modify('+1 day');
    }
    $time = (string) get_post_meta($id, '_es_meeting_time', true);
    if (meeting_time_valid($time)) {
        [$hours, $minutes] = explode(':', $time);
        $day = $day->setTime((int) $hours, (int) $minutes);
    }
    return $day;
}

function trip_registration_open($id, $state, $ignore_manual_close = false) {
    if (!in_array($state['status'], ['open', 'full'], true)
        || (!$ignore_manual_close && get_post_meta($id, '_es_registration_closed', true) === '1')) {
        return false;
    }
    $deadline = trip_registration_deadline($id);
    return !$deadline || current_datetime() < $deadline;
}

function sanitize_eventshare_options($input) {
    $previous = eventshare_options();
    if (!is_array($input)) {
        return $previous;
    }
    $lines = $input['category_lines'] ?? null;
    $lines = is_string($lines) ? preg_split('/\R/u', $lines) : ($input['categories'] ?? []);
    $categories = [];
    foreach (is_array($lines) ? $lines : [] as $line) {
        $label = is_string($line) ? sanitize_text_field(trim($line)) : '';
        if ($label === '') {
            continue;
        }
        if (!preg_match('/^.{1,80}$/uD', $label)) {
            add_settings_error('eventshare_options', 'category_length', 'Le nom d’une catégorie est limité à 80 caractères.');
            return $previous;
        }
        $key = sanitize_key(sanitize_title($label));
        if ($key === '' || strlen($key) > 40) {
            $key = 'cat-' . substr(hash('sha256', $label), 0, 20);
        }
        $categories[$key] = $label;
    }
    if (!$categories) {
        add_settings_error('eventshare_options', 'categories_required', 'Garde au moins une catégorie de dépense.');
        return $previous;
    }

    $vehicles = filter_var($input['max_vehicles'] ?? null, FILTER_VALIDATE_INT);
    $seats = filter_var($input['max_vehicle_seats'] ?? null, FILTER_VALIDATE_INT);
    if ($vehicles === false || $vehicles < 0 || $vehicles > 1000 || $seats === false || $seats < 1 || $seats > 100) {
        add_settings_error('eventshare_options', 'vehicle_limits', 'Indique entre 0 et 1 000 véhicules et entre 1 et 100 places par véhicule.');
        return $previous;
    }

    $mode = $input['appearance_mode'] ?? $previous['appearance_mode'];
    $mode = is_string($mode) && isset(appearance_modes()[$mode]) ? $mode : $previous['appearance_mode'];
    $validations = validation_defaults();
    if (!empty($input['validation_options_present'])) {
        foreach ($validations as $key => $current) {
            $validations[$key] = in_array($input[$key] ?? false, [true, 1, '1'], true);
        }
    }
    $mail = array_intersect_key($previous, array_flip(['mail_enabled', 'mail_test_mode', 'mail_types']));
    if (!empty($input['mail_options_present'])) {
        $mail = [
            'mail_enabled' => ($input['mail_enabled'] ?? '') === '1',
            'mail_test_mode' => ($input['mail_test_mode'] ?? '') === '1',
            'mail_types' => [],
        ];
        foreach (array_keys(notification_types()) as $type) {
            $mail['mail_types'][$type] = ($input['mail_types'][$type] ?? '') === '1';
        }
    }
    return [
        'appearance_mode' => $mode,
        'appearance_accent' => appearance_hex($input['appearance_accent'] ?? null, $previous['appearance_accent']),
        'appearance_surface' => appearance_hex($input['appearance_surface'] ?? null, $previous['appearance_surface']),
        'appearance_secondary' => appearance_hex($input['appearance_secondary'] ?? null, $previous['appearance_secondary']),
        'appearance_calendar' => appearance_hex($input['appearance_calendar'] ?? null, $previous['appearance_calendar']),
        'enabled_fixed_fee' => isset($input['fixed_fee_present'])
            ? ($input['enabled_fixed_fee'] ?? '') === '1' : $previous['enabled_fixed_fee'],
        'enabled_expenses' => in_array($input['enabled_expenses'] ?? false, [true, 1, '1'], true),
        'show_settlement_details' => in_array($input['show_settlement_details'] ?? false, [true, 1, '1'], true),
        'enabled_receipts' => in_array($input['enabled_receipts'] ?? false, [true, 1, '1'], true),
        'enabled_payment_confirmation' => in_array($input['enabled_payment_confirmation'] ?? false, [true, 1, '1'], true),
        'guest_email_confirmation' => isset($input['guest_confirmation_present'])
            ? ($input['guest_email_confirmation'] ?? '') === '1' : $previous['guest_email_confirmation'],
        'categories' => $categories,
        'category_labels' => array_replace($previous['category_labels'], $categories),
        'max_vehicles' => $vehicles,
        'max_vehicle_seats' => $seats,
    ] + $validations + $mail;
}

function expense_module_enabled() {
    return (bool) eventshare_options()['enabled_expenses'];
}

function payment_confirmation_enabled() {
    $options = eventshare_options();
    return $options['enabled_expenses'] && $options['enabled_payment_confirmation'];
}

function active_vehicle_count($vehicles) {
    return count(array_filter($vehicles, static fn($vehicle) => in_array($vehicle['status'], ['proposed', 'approved'], true)));
}

add_action('admin_init', static function () {
    register_setting('eventshare_options_group', 'eventshare_options', [
        'type' => 'array',
        'sanitize_callback' => __NAMESPACE__ . '\sanitize_eventshare_options',
    ]);
});

add_action('admin_menu', static function () {
    add_submenu_page('edit.php?post_type=eventshare_trip', 'Réglages EventShare', 'Réglages EventShare',
        'manage_options', 'eventshare-options', __NAMESPACE__ . '\render_eventshare_options');
});

function render_eventshare_options() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $settings = eventshare_options();
    ?>
    <div class="wrap">
        <h1>Réglages EventShare</h1>
        <p class="description"><?php
            $plugin = get_file_data(__DIR__ . '/eventshare.php', ['version' => 'Version']);
            /* translators: %s: installed EventShare version. */
            printf(esc_html__('Version installée %s', 'eventshare'), esc_html($plugin['version']));
        ?></p>
        <?php settings_errors(); ?>
        <form method="post" action="<?php echo esc_url(admin_url('options.php')); ?>">
            <?php settings_fields('eventshare_options_group'); ?>
            <h2>Apparence</h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="es_appearance_mode">Palette</label></th>
                    <td><select id="es_appearance_mode" name="eventshare_options[appearance_mode]">
                        <?php foreach (appearance_modes() as $mode => $label): ?>
                            <option value="<?php echo esc_attr($mode); ?>"<?php selected($settings['appearance_mode'], $mode); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select><p class="description">La palette s’applique aux fiches, au calendrier et aux formulaires EventShare.</p></td>
                </tr>
                <tr>
                    <th scope="row"><label for="es_appearance_accent">Couleur principale</label></th>
                    <td><input type="color" id="es_appearance_accent" name="eventshare_options[appearance_accent]"
                               value="<?php echo esc_attr($settings['appearance_accent']); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="es_appearance_secondary">Couleur secondaire</label></th>
                    <td><input type="color" id="es_appearance_secondary" name="eventshare_options[appearance_secondary]"
                               value="<?php echo esc_attr($settings['appearance_secondary'] ?: '#e1ebe4'); ?>">
                        <p class="description">Bandeau des fiches de sortie.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="es_appearance_surface">Fond des encadrés</label></th>
                    <td><input type="color" id="es_appearance_surface" name="eventshare_options[appearance_surface]"
                               value="<?php echo esc_attr($settings['appearance_surface']); ?>">
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="es_appearance_calendar">Fond du calendrier</label></th>
                    <td><input type="color" id="es_appearance_calendar" name="eventshare_options[appearance_calendar]"
                               value="<?php echo esc_attr($settings['appearance_calendar'] ?: '#ffffff'); ?>">
                        <p class="description">Fond de la grille du calendrier. Les catégories gardent leurs propres couleurs.</p>
                    </td>
                </tr>
            </table>
            <p class="description">Ces quatre couleurs sont utilisées avec « Palette personnalisée ».</p>

            <h2>Validations</h2>
            <p>Ces réglages s’appliquent aux nouvelles sorties.</p>
            <input type="hidden" name="eventshare_options[validation_options_present]" value="1">
            <table class="form-table" role="presentation">
                <?php foreach (validation_labels() as $key => [$label, $description]): ?>
                    <tr><th scope="row"><label for="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></th>
                        <td><input id="<?php echo esc_attr($key); ?>" type="checkbox" name="eventshare_options[<?php echo esc_attr($key); ?>]" value="1"<?php checked($settings[$key]); ?>>
                            <p class="description"><?php echo esc_html($description); ?></p></td></tr>
                <?php endforeach; ?>
            </table>

            <h2>Inscriptions des invités</h2>
            <input type="hidden" name="eventshare_options[guest_confirmation_present]" value="1">
            <p><label><input type="checkbox" name="eventshare_options[guest_email_confirmation]" value="1"<?php checked($settings['guest_email_confirmation']); ?>>
                Demander une confirmation par e-mail à l’invité inscrit par un membre</label></p>
            <p class="description">Le lien expire après 24 heures. La place ou la liste d’attente est attribuée à la confirmation. Les invitations ajoutées par l’organisateur ou la modération restent directes.</p>

            <h2><?php esc_html_e('Participation fixe', 'eventshare'); ?></h2>
            <p>
                <input type="hidden" name="eventshare_options[fixed_fee_present]" value="1">
                <label><input type="checkbox" name="eventshare_options[enabled_fixed_fee]" value="1"<?php checked($settings['enabled_fixed_fee']); ?>>
                    <?php esc_html_e('Activer le tarif fixe par personne', 'eventshare'); ?>
                </label>
            </p>

            <p class="description"><?php esc_html_e('L’organisateur active les frais fixes dans la fiche et saisit un montant par personne. Après vérification du règlement, il coche « Payé » dans Participation fixe. Tous les règlements fixes doivent être confirmés avant l’archivage.', 'eventshare'); ?></p>

            <h2>Notifications par e-mail</h2>
            <input type="hidden" name="eventshare_options[mail_options_present]" value="1">
            <p><label><input type="checkbox" name="eventshare_options[mail_enabled]" value="1"<?php checked($settings['mail_enabled']); ?>>
                Activer les notifications EventShare</label></p>
            <p><label><input type="checkbox" name="eventshare_options[mail_test_mode]" value="1"<?php checked($settings['mail_test_mode']); ?>>
                Mode test · envoyer tous les e-mails EventShare à l’adresse d’administration WordPress</label></p>
            <p class="description"><?php printf('Adresse de test : %s. Le mode test couvre aussi les confirmations d’invités.', esc_html(get_option('admin_email'))); ?></p>
            <p class="description"><?php esc_html_e('Choisis les actions qui déclenchent un e-mail. Pour essayer les notifications, active aussi le mode test. Les messages EventShare iront alors à l’adresse d’administration affichée ci-dessus.', 'eventshare'); ?></p>
            <fieldset>
                <legend>Types de notification</legend>
                <?php foreach (notification_types() as $type => $label): ?>
                    <p><label><input type="checkbox" name="eventshare_options[mail_types][<?php echo esc_attr($type); ?>]" value="1"<?php checked(!empty($settings['mail_types'][$type])); ?>>
                        <?php echo esc_html($label); ?></label></p>
                <?php endforeach; ?>
            </fieldset>

            <h2>Covoiturage</h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="es_max_vehicles">Véhicules par sortie</label></th>
                    <td>
                        <input id="es_max_vehicles" class="small-text" type="number" min="0" max="1000" required
                               name="eventshare_options[max_vehicles]" value="<?php echo esc_attr($settings['max_vehicles']); ?>">
                        <p class="description">Nombre maximal de véhicules proposés ou validés. Saisis 0 pour ne fixer aucune limite.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="es_max_vehicle_seats">Places par véhicule</label></th>
                    <td>
                        <input id="es_max_vehicle_seats" class="small-text" type="number" min="1" max="100" required
                               name="eventshare_options[max_vehicle_seats]" value="<?php echo esc_attr($settings['max_vehicle_seats']); ?>">
                        <p class="description">Le conducteur compte dans les places. Les limites s’appliquent aux nouvelles propositions.</p>
                    </td>
                </tr>
            </table>

            <h2>Dépenses et remboursements</h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Module de dépenses</th>
                    <td>
                        <input type="hidden" name="eventshare_options[enabled_expenses]" value="0">
                        <label><input type="checkbox" name="eventshare_options[enabled_expenses]" value="1"<?php checked($settings['enabled_expenses']); ?>>
                            Activer les dépenses et les remboursements
                        </label>
                        <p class="description"><?php esc_html_e('Les dépenses réelles sont les montants avancés par les participants, par exemple pour le carburant. EventShare calcule ensuite les remboursements. Les dépenses saisies restent enregistrées si le module est désactivé.', 'eventshare'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Détail des calculs</th>
                    <td>
                        <input type="hidden" name="eventshare_options[show_settlement_details]" value="0">
                        <label><input type="checkbox" name="eventshare_options[show_settlement_details]" value="1"<?php checked($settings['show_settlement_details']); ?>>
                            Afficher la part, le montant avancé et le solde de chaque présent
                        </label>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Suivi des remboursements</th>
                    <td>
                        <label><input type="checkbox" name="eventshare_options[enabled_payment_confirmation]" value="1"<?php checked($settings['enabled_payment_confirmation']); ?>>
                            Permettre de cocher les paiements reçus
                        </label>
                        <p class="description">L’organisateur ou la personne qui reçoit le remboursement peut mettre à jour la coche. Disponible lorsque le module de dépenses est actif.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Justificatifs</th>
                    <td>
                        <input type="hidden" name="eventshare_options[enabled_receipts]" value="0">
                        <label><input type="checkbox" name="eventshare_options[enabled_receipts]" value="1"<?php checked($settings['enabled_receipts']); ?>>
                            Autoriser un justificatif facultatif par dépense
                        </label>
                        <p class="description">PDF, JPEG ou PNG, 2 Mo maximum. Accès réservé à l’organisateur et à la personne qui a payé.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="es_category_lines">Catégories de dépenses</label></th>
                    <td>
                        <textarea id="es_category_lines" class="regular-text" name="eventshare_options[category_lines]" rows="7"
                                  required><?php echo esc_textarea(implode("\n", $settings['categories'])); ?></textarea>
                        <p class="description">Une catégorie par ligne. Les catégories retirées restent visibles sur les dépenses qui les utilisent déjà.</p>
                    </td>
                </tr>
            </table>
            <?php submit_button('Enregistrer les réglages'); ?>
        </form>
    </div>
    <?php
}

function can_reopen_trip_registration($id, $state) {
    return current_user_can('manage_options') && current_user_can('edit_post', $id)
        && $state && get_post_meta($id, '_es_registration_closed', true) === '1'
        && trip_registration_open($id, $state, true);
}

add_action('add_meta_boxes_eventshare_trip', static function ($post) {
    if (!current_user_can('manage_options') || !state($post->ID)) {
        return;
    }
    add_meta_box('eventshare_registration', 'Inscriptions EventShare', static function ($post) {
        $state = state($post->ID);
        if (trip_registration_open($post->ID, $state)) {
            echo '<p>Les inscriptions sont ouvertes ou sur liste d’attente selon les places disponibles.</p>';
        } elseif (can_reopen_trip_registration($post->ID, $state)) {
            echo '<p>Les inscriptions ont été fermées manuellement.</p>';
            echo '<button type="submit" class="button button-secondary" form="es-reopen-registration">Rouvrir les inscriptions</button>';
        } else {
            echo '<p>La date limite d’inscription est passée ou la sortie est clôturée.</p>';
        }
    }, 'eventshare_trip', 'side');
});

add_action('admin_footer-post.php', static function () {
    global $post;
    if (!$post || $post->post_type !== 'eventshare_trip' || !can_reopen_trip_registration($post->ID, state($post->ID))) {
        return;
    }
    ?>
    <form id="es-reopen-registration" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" hidden>
        <input type="hidden" name="action" value="es_reopen_registration">
        <input type="hidden" name="trip_id" value="<?php echo esc_attr($post->ID); ?>">
        <?php wp_nonce_field('es_reopen_registration_' . $post->ID, '_wpnonce', false); ?>
    </form>
    <?php
});

add_action('admin_post_es_reopen_registration', static function () {
    global $wpdb;
    $id = absint($_POST['trip_id'] ?? 0);
    check_admin_referer('es_reopen_registration_' . $id);
    if (get_post_type($id) !== 'eventshare_trip' || !current_user_can('manage_options')) {
        wp_die('Action réservée à l’administrateur.', '', ['response' => 403]);
    }
    $message = 'indisponible';
    try {
        write($wpdb->query('START TRANSACTION'));
        $state = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . table('state') . ' WHERE trip_id=%d FOR UPDATE', $id
        ), ARRAY_A);
        $before = trip_notification_snapshot($id, $state);
        if (can_reopen_trip_registration($id, $state)) {
            write(delete_post_meta($id, '_es_registration_closed'));
            $message = 'reouvertes';
        }
        $after = $before ? trip_notification_snapshot($id, state($id)) : null;
        write($wpdb->query('COMMIT'));
    } catch (\Throwable $error) {
        $wpdb->query('ROLLBACK');
        wp_cache_delete($id, 'post_meta');
        $message = 'indisponible';
    }
    if ($message === 'reouvertes') {
        notify_trip_changes($id, $before, $after);
    }
    wp_safe_redirect(add_query_arg('es_inscriptions', $message, get_edit_post_link($id, 'raw') ?: admin_url('edit.php?post_type=eventshare_trip')), 303);
    exit;
});

add_action('admin_notices', static function () {
    $screen = get_current_screen();
    $message = $_GET['es_inscriptions'] ?? '';
    if (!$screen || $screen->post_type !== 'eventshare_trip' || !in_array($message, ['reouvertes', 'indisponible'], true)) {
        return;
    }
    if ($message === 'reouvertes') {
        echo '<div class="notice notice-success is-dismissible"><p>Les inscriptions ont été rouvertes.</p></div>';
    } else {
        echo '<div class="notice notice-warning"><p>La réouverture des inscriptions est indisponible pour cette sortie.</p></div>';
    }
});
