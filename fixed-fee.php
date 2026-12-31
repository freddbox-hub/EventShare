<?php
namespace EventShare;

defined('ABSPATH') || exit;

function fixed_fee_enabled() {
    return (bool) eventshare_options()['enabled_fixed_fee'];
}

function fixed_fee_amount($value) {
    if ($value === '') {
        return 0;
    }
    if (!is_string($value) || !preg_match('/^\d{1,5}(?:[.,]\d{1,2})?$/D', $value)) {
        return null;
    }
    [$euros, $fraction] = array_pad(explode('.', str_replace(',', '.', $value), 2), 2, '');
    return (int) $euros * 100 + (int) str_pad($fraction, 2, '0');
}

function fixed_fee_payments($id) {
    return (array) (get_post_meta($id, '_es_fixed_fee_payments', true) ?: []);
}

function render_fixed_fee_field($value, $active, $locked = false) {
    if (!fixed_fee_enabled()) {
        return;
    }
    ?>
    <?php wp_enqueue_script('eventshare-event-options', plugins_url('event-options.js', __FILE__), [], '1.4', true); ?>
    <div data-fixed-fee>
        <input type="hidden" name="es_fixed_fee_present" value="1">
        <?php if ($locked): ?><input type="hidden" name="es_fixed_fee_active" value="1"><?php endif; ?>
        <label class="es-option-check">
            <input type="checkbox" name="es_fixed_fee_active" value="1"<?php checked($active); disabled($locked); ?>>
            <?php esc_html_e('Activer les frais fixes', 'eventshare'); ?>
        </label>
        <div data-fixed-fee-amount>
            <label><?php esc_html_e('Montant par personne (€)', 'eventshare'); ?>
                <input type="text" inputmode="decimal" maxlength="8" name="es_fixed_fee" value="<?php echo esc_attr($value); ?>"<?php if ($locked): ?> readonly<?php endif; ?>>
                <?php if ($locked): ?><small><?php esc_html_e('Le tarif est verrouillé tant qu’un règlement est confirmé.', 'eventshare'); ?></small><?php endif; ?>
            </label>
        </div>
    </div>
    <?php
}

function fixed_fee_people($id, $payments) {
    $people = [];
    foreach (rows('participants', $id) as $row) {
        $key = 'member_' . (int) $row['user_id'];
        if (!in_array($row['status'], ['registered', 'present', 'absent'], true)) {
            continue;
        }
        $people[$key] = [
            'name' => (string) get_the_author_meta('display_name', (int) $row['user_id']),
            'account' => (int) $row['user_id'],
        ];
    }
    foreach (rows('guests', $id) as $row) {
        if (in_array($row['status'], ['registered', 'present', 'absent'], true)) {
            $people['guest_' . (int) $row['id']] = ['name' => $row['name'], 'account' => guest_sponsor($id, $row['id'])];
        }
    }
    // Keep confirmed payments visible even if a registration is later removed.
    return $people + $payments;
}

function fixed_fee_pending_count($id) {
    if ((int) get_post_meta($id, '_es_fixed_fee', true) <= 0) {
        return 0;
    }
    $payments = fixed_fee_payments($id);
    return count(array_diff_key(fixed_fee_people($id, $payments), $payments));
}

function fixed_fee_update($id, $amount, $decisions) {
    global $wpdb;
    if (!$decisions || !fixed_fee_enabled() || get_post_type($id) !== 'eventshare_trip'
        || get_post_status($id) !== 'publish' || !owner($id)) {
        return false;
    }

    try {
        write($wpdb->query('START TRANSACTION'));
        $state = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE trip_id=%d FOR UPDATE', table('state'), $id), ARRAY_A);
        wp_cache_delete($id, 'post_meta');
        if (!$state || registration_mode($id) !== 'internal' || in_array($state['status'], ['cancelled', 'archived'], true)
            || $amount <= 0 || $amount !== (int) get_post_meta($id, '_es_fixed_fee', true)) {
            $wpdb->query('ROLLBACK');
            return false;
        }
        $payments = fixed_fee_payments($id);
        $people = fixed_fee_people($id, $payments);
        $updated = $payments;
        foreach ($decisions as $key => $paid) {
            if (!isset($people[$key]) || !in_array($paid, ['0', '1'], true)) {
                $wpdb->query('ROLLBACK');
                return false;
            }
            if ($paid === '1') {
                $updated[$key] = $payments[$key] ?? $people[$key];
            } else {
                unset($updated[$key]);
            }
        }
        if ($updated !== $payments) {
            write(update_post_meta($id, '_es_fixed_fee_payments', wp_slash($updated)));
        }
        write($wpdb->query('COMMIT'));
        wp_cache_delete($id, 'post_meta');
        return true;
    } catch (\Throwable $error) {
        $wpdb->query('ROLLBACK');
        wp_cache_delete($id, 'post_meta');
        return false;
    }
}

add_action('admin_post_es_fixed_fee', function () {
    $id = (int) ($_POST['trip_id'] ?? 0);
    $decisions = isset($_POST['paid']) && is_array($_POST['paid']) ? wp_unslash($_POST['paid']) : [];
    check_admin_referer('es_fixed_fee_' . $id);
    if (!fixed_fee_update($id, (int) ($_POST['amount'] ?? 0), $decisions)) {
        wp_die(esc_html__('Ce règlement ne peut pas être modifié. Recharge la fiche de la sortie.', 'eventshare'), '', ['response' => 403]);
    }
    wp_safe_redirect(add_query_arg('tarifs-enregistres', '1', get_permalink($id)) . '#es-fixed-fee');
    exit;
});

function render_fixed_fee($id, $state, $admin) {
    $amount = (int) get_post_meta($id, '_es_fixed_fee', true);
    if (!fixed_fee_enabled() || $amount <= 0) {
        return;
    }
    $payments = is_user_logged_in() ? fixed_fee_payments($id) : [];
    $people = is_user_logged_in() ? fixed_fee_people($id, $payments) : [];
    if (!$admin) {
        $people = array_filter($people, static fn($person) => $person['account'] === get_current_user_id());
    }
    $editable = $admin && !in_array($state['status'], ['cancelled', 'archived'], true);
    ?>
    <section class="es-card es-logistics" id="es-fixed-fee" aria-labelledby="es-fixed-fee-title">
        <h2 id="es-fixed-fee-title"><?php esc_html_e('Participation fixe', 'eventshare'); ?></h2>
        <p><?php
            /* translators: %s: price per person in euros. */
            printf(esc_html__('%s € par personne', 'eventshare'), esc_html(number_format_i18n($amount / 100, 2)));
        ?> </p>
        <?php if ($admin && ($_GET['tarifs-enregistres'] ?? null) === '1'): ?>
            <p class="es-saved" role="status"><?php esc_html_e('Règlements enregistrés.', 'eventshare'); ?></p>
        <?php endif; ?>
        <?php if ($people): ?>
            <?php if ($editable): ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('es_fixed_fee_' . $id); ?>
                    <input type="hidden" name="action" value="es_fixed_fee">
                    <input type="hidden" name="trip_id" value="<?php echo esc_attr($id); ?>">
                    <input type="hidden" name="amount" value="<?php echo esc_attr($amount); ?>">
            <?php endif; ?>
            <table class="es-table">
                <thead><tr><th scope="col"><?php esc_html_e('Participant', 'eventshare'); ?></th><th scope="col"><?php esc_html_e('Payé', 'eventshare'); ?></th></tr></thead>
                <tbody>
                <?php foreach ($people as $key => $person): ?>
                    <?php $paid = isset($payments[$key]); ?>
                    <tr>
                        <th scope="row"><?php echo esc_html($person['name']); ?></th>
                        <td>
                            <?php if ($editable): ?>
                                <input type="hidden" name="paid[<?php echo esc_attr($key); ?>]" value="0">
                                <input type="checkbox" name="paid[<?php echo esc_attr($key); ?>]" value="1"<?php checked($paid); ?>
                                    aria-label="<?php
                                    /* translators: %s: participant name. */
                                    printf(esc_attr__('Payé — %s', 'eventshare'), esc_attr($person['name']));
                                    ?>">
                            <?php else: ?>
                                <?php echo $paid ? esc_html__('Payé', 'eventshare') : esc_html__('En attente', 'eventshare'); ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($editable): ?>
                    <button class="es-button" type="submit"><?php esc_html_e('Enregistrer', 'eventshare'); ?></button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
    <?php
}
