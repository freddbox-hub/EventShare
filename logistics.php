<?php
namespace EventShare;

defined('ABSPATH') || exit;

function action_fields($action, $item = null) {
    printf('<input type="hidden" name="action" value="%s">', esc_attr($action));
    if ($item !== null) {
        printf('<input type="hidden" name="item" value="%d">', (int) $item);
    }
}

function action_feedback() {
    echo '<output aria-live="polite"></output>';
}

function format_expense($cents) {
    return number_format_i18n((int) $cents / 100, 2) . ' €';
}

function render_expense_form($categories, $present, $expense = null, $has_receipt = false) {
    $category = $expense['category'] ?? '';
    if ($category && !isset($categories[$category])) {
        $categories[$category] = eventshare_options()['category_labels'][$category] ?? $category;
    }
    ?>
    <form class="es-form es-task-form" data-return-to="es-expenses" aria-label="<?php echo $expense ? 'Modifier cette dépense' : 'Saisir une dépense'; ?>">
        <?php action_fields($expense ? 'expense_edit' : 'expense', $expense['id'] ?? null); ?>
        <?php if ($present): ?>
            <label>Payé par
                <select name="payer" required>
                    <option value="">Choisir un participant présent</option>
                    <?php foreach ($present as $person): ?>
                        <option value="<?php echo esc_attr($person['user_id']); ?>"<?php selected((int) $person['user_id'], (int) ($expense['payer_id'] ?? get_current_user_id())); ?>>
                            <?php echo esc_html(get_the_author_meta('display_name', $person['user_id'])); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php endif; ?>
        <label>Motif de la dépense <input name="title" maxlength="200" placeholder="Ex. Péage aller-retour" required value="<?php echo esc_attr($expense['title'] ?? ''); ?>"></label>
        <label>Catégorie <select name="category"><?php foreach ($categories as $value => $label): ?>
            <option value="<?php echo esc_attr($value); ?>"<?php selected($category, $value); ?>><?php echo esc_html($label); ?></option>
        <?php endforeach; ?></select></label>
        <label>Montant en euros <input name="amount_euros" inputmode="decimal" placeholder="Ex. 12,50" required
            value="<?php echo esc_attr($expense ? number_format((int) $expense['amount'] / 100, 2, ',', '') : ''); ?>"></label>
        <?php if (expense_receipts_enabled()): ?>
            <label>Justificatif facultatif <input type="file" name="receipt" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"></label>
            <?php if ($has_receipt): ?><label class="es-receipt-remove"><input type="checkbox" name="remove_receipt" value="1"> Retirer le justificatif actuel</label><?php endif; ?>
        <?php endif; ?>
        <div class="es-expense-save">
            <button class="es-button"><?php echo $expense ? 'Enregistrer les modifications' : 'Ajouter la dépense'; ?></button>
            <?php if ($expense): ?><button type="button" class="es-button es-secondary" data-expense-cancel>Annuler</button><?php endif; ?>
        </div>
        <?php action_feedback(); ?>
    </form>
    <?php
}

function expense_exclusions($id, $expense_id) {
    $excluded = get_post_meta($id, '_es_expense_excluded_' . (int) $expense_id, true);
    return is_array($excluded) ? array_map('intval', $excluded) : [];
}

function expense_split_people($id, $participants) {
    $people = array_values(array_filter($participants, static fn($person) => $person['status'] === 'present'));
    foreach (guest_participant_rows($id) as $guest) {
        if ($guest['status'] === 'present') {
            $people[] = ['user_id' => -(int) $guest['id'], 'guest_name' => $guest['guest_name'],
                'sponsor' => guest_sponsor($id, $guest['id'])];
        }
    }
    return $people;
}

function expense_payers($people) {
    $payers = [];
    foreach ($people as $person) {
        $id = (int) ($person['sponsor'] ?? $person['user_id']);
        if ($id > 0) {
            $payers[$id] = ['user_id' => $id];
        }
    }
    return $payers;
}

function expense_eligible_payer($id, $user_id) {
    return isset(expense_payers(expense_split_people($id, rows('participants', $id)))[$user_id]);
}

function can_split_own_expense($expense, $eligible_payer) {
    return $eligible_payer
        && (int) $expense['payer_id'] === get_current_user_id()
        && in_array($expense['status'], ['pending', 'approved'], true);
}

function expense_balances($id, $with_breakdown = false) {
    $participants = rows('participants', $id);
    if (pending_attendance_count($participants, $id)) {
        throw new \RuntimeException('Attendance incomplete');
    }
    $paid = [];
    $responsible = $credit_key = [];
    foreach (expense_split_people($id, $participants) as $person) {
        $key = (int) $person['user_id'];
        $payer = (int) ($person['sponsor'] ?? $key);
        $paid[$key] = 0;
        $responsible[$key] = $payer;
        if ($payer && !isset($credit_key[$payer])) {
            $credit_key[$payer] = $key;
        }
    }

    $common = $paid;
    $restricted_shares = $paid;
    $common_transport = $paid;
    $restricted_transport = $paid;
    foreach (rows('expenses', $id) as $expense) {
        if ($expense['status'] === 'pending') {
            throw new \RuntimeException('Pending expenses');
        }
        if ($expense['status'] !== 'approved') {
            continue;
        }
        $payer = $credit_key[$expense['payer_id']] ?? null;
        if ($payer === null) {
            throw new \RuntimeException('Payer absent');
        }
        if (in_array(0, $responsible, true)) {
            throw new \RuntimeException('Guest sponsor missing');
        }
        $amount = (int) $expense['amount'];
        $paid[$payer] += $amount;
        $included = array_diff_key($paid, array_flip(expense_exclusions($id, $expense['id'])));
        if (count($included) === count($paid)) {
            $common[$payer] += $amount;
            if ($with_breakdown && $expense['category'] === 'transport') {
                $common_transport[$payer] += $amount;
            }
            continue;
        }
        if (!$included) {
            throw new \RuntimeException('Choisis au moins un participant présent pour la dépense « ' . $expense['title'] . ' ».');
        }
        ksort($included, SORT_NUMERIC);
        $count = count($included);
        $share = intdiv($amount, $count);
        $remainder = $amount % $count;
        foreach ($included as $uid => $unused) {
            $part = $share + ($remainder-- > 0 ? 1 : 0);
            $restricted_shares[$uid] += $part;
            if ($with_breakdown && $expense['category'] === 'transport') {
                $restricted_transport[$uid] += $part;
            }
        }
    }

    if (!$paid) {
        return [];
    }
    $balances = Engine::balances($common);
    $transport = $with_breakdown ? Engine::balances($common_transport) : [];
    $grouped = [];
    foreach ($balances as $uid => $balance) {
        $balance['paid'] = $paid[$uid];
        $balance['share'] += $restricted_shares[$uid];
        $balance['balance'] = $balance['paid'] - $balance['share'];
        if ($with_breakdown) {
            $balance['transport_share'] = $transport[$uid]['share'] + $restricted_transport[$uid];
        }
        $member = $responsible[$uid];
        if (!$member) {
            continue;
        }
        foreach ($balance as $name => $amount) {
            $grouped[$member][$name] = ($grouped[$member][$name] ?? 0) + $amount;
        }
        if ($uid < 0 && $with_breakdown) {
            $grouped[$member]['guest_count'] = ($grouped[$member]['guest_count'] ?? 0) + 1;
        }
    }
    ksort($grouped, SORT_NUMERIC);
    return $grouped;
}

function render_expense_preview($id) {
    try {
        $balances = expense_balances($id, true);
    } catch (\RuntimeException $error) {
        $messages = [
            'Attendance incomplete' => 'Confirme les présences avant de calculer l’aperçu.',
            'Pending expenses' => 'Valide ou refuse les dépenses en attente pour voir l’aperçu.',
            'Payer absent' => 'Une dépense validée est attribuée à un participant absent. Corrige-la ou refuse-la.',
            'Guest sponsor missing' => 'Associe chaque invité présent à un membre dans le bloc Invités avant de répartir les frais.',
        ];
        echo '<p>' . esc_html($messages[$error->getMessage()] ?? $error->getMessage()) . '</p>';
        return false;
    }
    if (!array_sum(array_column($balances, 'paid'))) {
        echo '<p>Aucune dépense à répartir.</p>';
        return true;
    }
    ?>
    <h3>Aperçu avant finalisation</h3>
    <div class="es-table-scroll" tabindex="0" role="region" aria-label="Aperçu de la répartition des frais">
        <table class="es-data-table">
            <thead><tr>
                <th scope="col">Participant</th><th scope="col" class="es-amount">Transport</th>
                <th scope="col" class="es-amount">Autres frais</th><th scope="col" class="es-amount">A avancé</th>
                <th scope="col">Solde</th>
            </tr></thead>
            <tbody>
                <?php foreach ($balances as $uid => $line): ?>
                    <tr>
                        <th scope="row"><?php echo esc_html(get_the_author_meta('display_name', $uid)); ?>
                            <?php if (!empty($line['guest_count'])): ?>
                                <small><?php printf(esc_html(_n('avec %s invité', 'avec %s invités', $line['guest_count'], 'eventshare')), esc_html($line['guest_count'])); ?></small>
                            <?php endif; ?>
                        </th>
                        <td class="es-amount"><?php echo esc_html(format_expense($line['transport_share'])); ?></td>
                        <td class="es-amount"><?php echo esc_html(format_expense($line['share'] - $line['transport_share'])); ?></td>
                        <td class="es-amount"><?php echo esc_html(format_expense($line['paid'])); ?></td>
                        <td><?php echo esc_html($line['balance'] === 0 ? 'Équilibré' : ($line['balance'] > 0 ? 'Reçoit ' : 'Doit ') . format_expense(abs($line['balance']))); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
    return true;
}

function render_expense_table($id, $expenses, $categories, $present, $can_manage, $admin, $eligible_payer = false) {
    $receipts = expense_receipt_ids($id);
    $category_labels = eventshare_options()['category_labels'];
    $labels = ['pending' => 'À valider', 'approved' => 'Validée', 'rejected' => 'Refusée'];
    $pending_expenses = array_filter($expenses, static fn($expense) => $expense['status'] === 'pending');
    $approved_expenses = array_filter($expenses, static fn($expense) => $expense['status'] === 'approved');
    $pending = count($pending_expenses);
    $pending_total = array_sum(array_column($pending_expenses, 'amount'));
    $approved_total = array_sum(array_column($approved_expenses, 'amount'));
    if ($can_manage) {
        $expenses = $pending_expenses + array_diff_key($expenses, $pending_expenses);
    }
    ?>
    <?php if ($can_manage && $pending): ?>
        <form class="es-form es-inline es-expense-bulk" data-return-to="es-expenses">
            <?php action_fields('expense_approve_all'); ?>
            <button class="es-button">Tout valider (<?php echo esc_html($pending); ?>)</button>
            <?php action_feedback(); ?>
        </form>
    <?php endif; ?>
    <div class="es-table-scroll" tabindex="0" role="region" aria-label="Tableau des dépenses">
        <table class="es-data-table">
            <thead>
                <tr>
                    <th scope="col">Dépense</th>
                    <th scope="col">Payé par</th>
                    <th scope="col">Catégorie</th>
                    <th scope="col" class="es-amount">Montant</th>
                    <th scope="col">Statut</th>
                    <th scope="col">Répartition</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($expenses as $expense): ?>
                <?php
                $excluded = expense_exclusions($id, $expense['id']);
                $can_split = $present && ($can_manage || can_split_own_expense($expense, $eligible_payer));
                $receipt_payer = (int) ($receipts[$expense['id']] ?? 0);
                $can_read_receipt = can_read_expense_receipt($receipt_payer, $expense['payer_id'], $admin);
                ?>
                <tr>
                    <th scope="row">
                        <?php echo esc_html($expense['title']); ?>
                        <?php if ($can_read_receipt): ?><br><a class="es-receipt-link" href="<?php echo esc_url(expense_receipt_url($expense['id'])); ?>">Justificatif</a><?php endif; ?>
                    </th>
                    <td><?php echo esc_html(get_the_author_meta('display_name', $expense['payer_id'])); ?></td>
                    <td><?php echo esc_html($category_labels[$expense['category']] ?? $expense['category']); ?></td>
                    <td class="es-amount"><?php echo esc_html(format_expense($expense['amount'])); ?></td>
                    <td><span class="es-expense-status es-expense-<?php echo esc_attr($expense['status']); ?>"><?php echo esc_html($labels[$expense['status']] ?? $expense['status']); ?></span></td>
                    <td><?php echo $excluded ? 'Participants sélectionnés' : 'Tous les présents'; ?></td>
                </tr>
                <?php if ($can_manage || $can_split): ?>
                    <?php $editor_id = 'es-expense-editor-' . (int) $expense['id']; ?>
                    <tr class="es-expense-tools-row">
                        <td colspan="6">
                            <?php if ($can_manage): ?>
                            <div class="es-expense-toolbar" role="group" aria-label="<?php echo esc_attr('Actions pour ' . $expense['title']); ?>">
                                <form class="es-form es-inline" data-return-to="es-expenses">
                                    <?php action_fields('expense_status', $expense['id']); ?>
                                    <?php if ($expense['status'] !== 'approved'): ?><button class="es-button" name="status" value="approved">Valider</button><?php endif; ?>
                                    <?php if ($expense['status'] !== 'rejected'): ?><button class="es-button es-secondary" name="status" value="rejected">Refuser</button><?php endif; ?>
                                    <?php action_feedback(); ?>
                                </form>
                                <?php if ($present): ?>
                                    <button type="button" class="es-button es-secondary" data-expense-editor aria-controls="<?php echo esc_attr($editor_id); ?>" aria-expanded="false"><?php echo $expense['status'] === 'approved' ? 'Corriger' : 'Modifier'; ?></button>
                                <?php endif; ?>
                                <form class="es-form es-inline" data-return-to="es-expenses" data-confirm="Retirer cette dépense de la sortie ?">
                                    <?php action_fields('expense_remove', $expense['id']); ?>
                                    <button class="es-button es-secondary">Retirer</button>
                                    <?php action_feedback(); ?>
                                </form>
                            </div>
                            <?php if ($present): ?>
                                <div id="<?php echo esc_attr($editor_id); ?>" class="es-expense-editor" hidden>
                                    <?php if ($expense['status'] === 'approved' && trip_requires_validation($id, 'manual_expenses')): ?>
                                        <p>Après correction, cette dépense devra être validée à nouveau.</p>
                                    <?php endif; ?>
                                    <?php render_expense_form($categories, expense_payers($present), $expense, (bool) $receipt_payer); ?>
                                </div>
                            <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($can_split): ?>
                                <details class="es-expense-edit">
                                    <summary>Modifier la répartition</summary>
                                    <form class="es-form es-expense-split" data-return-to="es-expenses">
                                        <?php action_fields('expense_split', $expense['id']); ?>
                                        <?php if (!$can_manage && $expense['status'] === 'approved' && trip_requires_validation($id, 'manual_expenses')): ?>
                                            <p>Si tu modifies la répartition, l’organisateur devra valider la dépense à nouveau.</p>
                                        <?php endif; ?>
                                        <fieldset><legend>À répartir entre</legend>
                                            <?php foreach ($present as $person): ?>
                                                <label><input type="checkbox" name="included" value="<?php echo esc_attr($person['user_id']); ?>"<?php checked(!in_array((int) $person['user_id'], $excluded, true)); ?>> <?php echo esc_html(isset($person['guest_name']) ? $person['guest_name'] . ' · Invité' : get_the_author_meta('display_name', $person['user_id'])); ?></label>
                                            <?php endforeach; ?>
                                        </fieldset>
                                        <button class="es-button">Enregistrer la répartition</button>
                                        <?php action_feedback(); ?>
                                    </form>
                                </details>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row" colspan="3">Total en cours</th>
                    <td class="es-amount"><strong><?php echo esc_html(format_expense($approved_total + $pending_total)); ?></strong></td>
                    <td colspan="2">
                        <?php echo esc_html(format_expense($approved_total)); ?> validés
                        <?php if ($pending): ?> · <?php echo esc_html(format_expense($pending_total)); ?> à valider<?php endif; ?>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
    <?php
}

function render_settlement_details($id) {
    $settlements = rows('settlements', $id);
    $snapshot = json_decode($settlements[0]['snapshot'] ?? '', true);
    $balances = $snapshot['balances'] ?? [];
    if (!$balances) {
        return;
    }
    $total = array_sum(array_column($balances, 'paid'));
    ?>
    <details class="es-advanced es-settlement-details">
        <summary>Détail du calcul</summary>
        <p><?php echo esc_html(format_expense($total)); ?> répartis entre <?php echo esc_html(count($balances)); ?> personnes présentes.</p>
        <div class="es-table-scroll" tabindex="0" role="region" aria-label="Détail des remboursements">
            <table class="es-data-table">
                <thead><tr><th scope="col">Participant</th><th scope="col" class="es-amount">A avancé</th><th scope="col" class="es-amount">Sa part</th><th scope="col">Solde</th></tr></thead>
                <tbody>
                    <?php foreach ($balances as $user_id => $amounts): ?>
                        <tr>
                            <th scope="row"><?php echo esc_html(get_the_author_meta('display_name', (int) $user_id)); ?></th>
                            <td class="es-amount"><?php echo esc_html(format_expense($amounts['paid'])); ?></td>
                            <td class="es-amount"><?php echo esc_html(format_expense($amounts['share'])); ?></td>
                            <td><?php
                                $balance = (int) $amounts['balance'];
                                echo esc_html($balance === 0 ? 'Soldé' : ($balance > 0 ? 'Reçoit ' : 'Doit ') . format_expense(abs($balance)));
                            ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </details>
    <?php
}

function render_vehicle_proposal($vehicles, $options, $activate_carpool = false) {
    $own_vehicle = null;
    foreach ($vehicles as $vehicle) {
        if ((int) $vehicle['driver_id'] === get_current_user_id() && $vehicle['status'] !== 'removed') {
            $own_vehicle = $vehicle;
            break;
        }
    }
    if (($own_vehicle['status'] ?? '') === 'approved') {
        printf('<p>%s : véhicule validé.</p>', esc_html($own_vehicle['name']));
    } elseif (!$own_vehicle && $options['max_vehicles'] && active_vehicle_count($vehicles) >= $options['max_vehicles']) {
        echo '<p>La limite de véhicules pour cette sortie est atteinte.</p>';
    } else {
        ?>
        <?php if ($activate_carpool): ?>
            <p>Proposer ce véhicule activera le covoiturage et retirera la limite d’inscrits de la sortie.</p>
        <?php endif; ?>
        <form class="es-form es-task-form" aria-label="Proposer un véhicule">
            <?php action_fields('vehicle'); ?>
            <?php render_vehicle_fields($own_vehicle, $options); ?>
            <button class="es-button"><?php echo $own_vehicle ? 'Modifier ma proposition' : ($activate_carpool ? 'Activer le covoiturage et proposer mon véhicule' : 'Proposer mon véhicule'); ?></button>
            <?php action_feedback(); ?>
        </form>
        <?php
    }
    if ($own_vehicle) {
        render_own_vehicle_withdrawal($own_vehicle);
    }
}

function render_vehicle_fields($own_vehicle, $options) {
    $saved_vehicles = saved_member_vehicles(get_current_user_id());
    ?>
            <?php if ($saved_vehicles): ?>
                <label>Choisir un véhicule du profil
                    <select data-es-saved-vehicle>
                        <option value="">Saisir un véhicule manuellement</option>
                        <?php foreach ($saved_vehicles as $id => $saved): ?>
                            <option value="<?php echo esc_attr($id); ?>" data-name="<?php echo esc_attr($saved['name']); ?>" data-seats="<?php echo esc_attr($saved['seats']); ?>"><?php echo esc_html($saved['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endif; ?>
            <label>Nom du véhicule <input name="name" required value="<?php echo esc_attr($own_vehicle['name'] ?? ''); ?>" placeholder="Ex. Clio"></label>
            <label>Places, conducteur compris <input type="number" name="seats" min="1" max="<?php echo esc_attr($options['max_vehicle_seats']); ?>" required value="<?php echo esc_attr($own_vehicle['seats'] ?? ''); ?>"></label>
            <small>Pour emmener 1 passager, indique 2 places.</small>
    <?php
}

function render_own_vehicle_withdrawal($own_vehicle) {
    ?>
        <form class="es-form es-inline">
            <?php action_fields('vehicle_status', $own_vehicle['id']); ?>
            <input type="hidden" name="status" value="removed">
            <button class="es-button es-secondary">Retirer mon véhicule</button>
            <?php action_feedback(); ?>
        </form>
    <?php
}

function render_vehicle_table($vehicles, $can_manage, $legacy_review = false) {
    $vehicles = array_filter($vehicles, static fn($vehicle) => $vehicle['status'] !== 'removed');
    if (!$vehicles) {
        echo '<p>Aucun véhicule proposé.</p>';
        return;
    }
    ?>
    <div class="es-table-scroll" tabindex="0" role="region" aria-label="Tableau des véhicules">
        <table class="es-data-table">
            <thead>
                <tr>
                    <th scope="col">Véhicule</th>
                    <th scope="col">Conducteur</th>
                    <th scope="col" class="es-amount">Places</th>
                    <th scope="col">Statut</th>
                    <?php if ($can_manage || $legacy_review): ?><th scope="col">Actions</th><?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($vehicles as $vehicle): ?>
                    <tr>
                        <th scope="row"><?php echo esc_html($vehicle['name']); ?></th>
                        <td><?php echo esc_html(get_the_author_meta('display_name', $vehicle['driver_id'])); ?></td>
                        <td class="es-amount"><?php echo esc_html($vehicle['seats']); ?></td>
                        <td><span class="es-expense-status <?php echo $vehicle['status'] === 'approved' ? 'es-expense-approved' : 'es-expense-pending'; ?>">
                            <?php echo $vehicle['status'] === 'approved' ? 'Validé' : 'À valider'; ?>
                        </span></td>
                        <?php if ($can_manage || $legacy_review): ?>
                            <td>
                                <?php if ($vehicle['status'] === 'proposed'): ?>
                                    <form class="es-form es-inline" data-return-to="es-workflow">
                                        <?php action_fields('vehicle_status', $vehicle['id']); ?>
                                        <input type="hidden" name="status" value="approved">
                                        <button class="es-button" type="submit">Valider<span class="screen-reader-text"> <?php echo esc_html($vehicle['name']); ?></span></button>
                                        <?php action_feedback(); ?>
                                    </form>
                                <?php endif; ?>
                                <?php if ($can_manage): ?>
                                <details class="es-expense-actions">
                                    <summary>Gérer<span class="screen-reader-text"> <?php echo esc_html($vehicle['name']); ?></span></summary>
                                    <form class="es-form es-task-form">
                                        <?php action_fields('vehicle', $vehicle['id']); ?>
                                        <input type="hidden" name="user" value="<?php echo esc_attr($vehicle['driver_id']); ?>">
                                        <label>Véhicule <input name="name" required value="<?php echo esc_attr($vehicle['name']); ?>"></label>
                                        <label>Places, conducteur compris <input type="number" name="seats" min="1" max="<?php echo esc_attr(eventshare_options()['max_vehicle_seats']); ?>" required value="<?php echo esc_attr($vehicle['seats']); ?>"></label>
                                        <button class="es-button">Remplacer le véhicule</button>
                                        <?php action_feedback(); ?>
                                    </form>
                                    <form class="es-form es-inline" data-return-to="es-workflow" data-confirm="<?php echo esc_attr($vehicle['status'] === 'approved' ? 'Retirer ce véhicule ? Si les inscriptions ont été fermées manuellement et que la date limite le permet, elles rouvriront.' : 'Retirer ce véhicule de la sortie ?'); ?>">
                                        <?php action_fields('vehicle_status', $vehicle['id']); ?>
                                        <input type="hidden" name="status" value="removed">
                                        <button class="es-button es-secondary" type="submit"> <?php echo $vehicle['status'] === 'proposed' ? 'Refuser la proposition' : 'Retirer le véhicule'; ?></button>
                                        <?php action_feedback(); ?>
                                    </form>
                                </details>
                                <?php elseif ($vehicle['status'] === 'proposed'): ?>
                                    <form class="es-form es-inline" data-return-to="es-workflow">
                                        <?php action_fields('vehicle_status', $vehicle['id']); ?>
                                        <input type="hidden" name="status" value="removed">
                                        <button class="es-button es-secondary">Refuser</button>
                                        <?php action_feedback(); ?>
                                    </form>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php
}

function render_trip_logistics($id, $state, $participants, $admin, $can_view, $member_status, $visible_vehicles) {
    $options = eventshare_options();
    $open = in_array($state['status'], ['open', 'full'], true);
    $closed = $state['status'] === 'closed';
    $show_finances = $can_view && trip_expenses_enabled($id);
    $pending_attendance = pending_attendance_count($participants, $id);
    $can_offer = $open && in_array($member_status, ['registered', 'waiting'], true);
    $expenses = $show_finances ? array_filter(rows('expenses', $id), static fn($expense) => $expense['status'] !== 'removed') : [];
    $present = $closed && $show_finances ? expense_split_people($id, $participants) : [];
    $payers = expense_payers($present);
    $eligible_payer = isset($payers[get_current_user_id()]);
    $transfers = $show_finances ? rows('transfers', $id) : [];
    $categories = $options['categories'];
    ?>
    <?php if (trip_carpool_enabled($id, $state) && ($can_view || $can_offer)): ?>
        <section class="es-card es-logistics" aria-labelledby="es-vehicles">
            <h2 id="es-vehicles">Véhicules</h2>
            <p><?php echo $state['mode'] === 'vehicles' ? 'Les véhicules validés déterminent la capacité. Le conducteur compte dans le nombre de places.' : ($state['mode'] === 'event' ? 'Le conducteur est compris dans la capacité de chaque véhicule.' : 'Cette sortie a une capacité manuelle. L’organisateur peut activer le calcul par véhicule dans « Modifier la sortie ».'); ?></p>
            <?php
            $legacy_review = $admin && can_review_legacy_vehicle($id, $state)
                && in_array('proposed', array_column($visible_vehicles, 'status'), true);
            render_vehicle_table($visible_vehicles, $admin && $open, $legacy_review);
            if ($admin && $open):
                $driver_statuses = trip_place_confirmed($id) ? ['registered', 'present'] : ['registered', 'present', 'waiting'];
                $drivers = array_diff(array_column(array_filter($participants, static fn($person) =>
                    in_array($person['status'], $driver_statuses, true)), 'user_id'),
                    array_column(array_filter($visible_vehicles, static fn($vehicle) => $vehicle['status'] !== 'removed'), 'driver_id'));
                if ($drivers):
                ?>
                <details>
                    <summary>Ajouter un véhicule</summary>
                    <form class="es-form es-task-form">
                        <?php action_fields('vehicle'); ?>
                        <label>Conducteur <select name="user" required>
                            <?php foreach ($drivers as $driver): ?>
                                <option value="<?php echo esc_attr($driver); ?>"><?php echo esc_html(get_the_author_meta('display_name', $driver)); ?></option>
                            <?php endforeach; ?>
                        </select></label>
                        <label>Véhicule <input name="name" required></label>
                        <label>Places, conducteur compris <input type="number" name="seats" min="1" max="<?php echo esc_attr($options['max_vehicle_seats']); ?>" required></label>
                        <button class="es-button">Ajouter le véhicule</button>
                        <?php action_feedback(); ?>
                    </form>
                </details>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php render_fixed_fee($id, $state, $admin); ?>
    <?php if ($show_finances): ?>
        <section class="es-card es-logistics" aria-labelledby="es-expenses">
            <h2 id="es-expenses">Dépenses</h2>
            <?php if (!$expenses): ?><p>Aucune dépense enregistrée.</p><?php endif; ?>
            <?php if ($open || ($closed && $pending_attendance)): ?>
                <p>La saisie s’ouvrira après confirmation des présences et ouverture des dépenses par l’organisateur.</p>
            <?php endif; ?>
            <?php if ($expenses): ?>
                <?php render_expense_table($id, $expenses, $categories, $present, $admin && $closed, $admin, $eligible_payer); ?>
            <?php endif; ?>
            <?php if ($closed && !$pending_attendance && (($admin && $payers) || $eligible_payer)): ?>
                <details class="es-expense-add"<?php if (!$expenses): ?> open<?php endif; ?>>
                    <summary><?php echo $admin ? 'Ajouter une dépense pour un participant présent' : 'Ajouter ma dépense'; ?></summary>
                    <?php render_expense_form($categories, $admin ? $payers : []); ?>
                </details>
            <?php endif; ?>
        </section>
        <section class="es-card es-logistics" aria-labelledby="es-refunds">
            <h2 id="es-refunds">Remboursements</h2>
            <?php if ($admin && trip_settlement_can_reopen($id, $state)): ?>
                <form class="es-form es-inline" data-return-to="es-expenses"
                    data-confirm="Rouvrir la répartition ? Le calcul actuel sera retiré et les dépenses seront conservées. Continue uniquement si aucun remboursement n’a déjà été effectué.">
                    <?php action_fields('settlement_reopen'); ?>
                    <button class="es-button es-secondary">Corriger la répartition</button>
                    <?php action_feedback(); ?>
                </form>
            <?php endif; ?>
            <?php if (!$transfers): ?>
                <p><?php echo trip_final_status($id, $state) === 'settled' ? 'Aucun remboursement nécessaire.' : 'Les remboursements seront calculés après confirmation des présences et validation des dépenses.'; ?></p>
            <?php elseif (payment_confirmation_enabled()):
                $can_confirm = $state['status'] === 'settled' && ($admin
                    || in_array(get_current_user_id(), array_map('intval', array_column($transfers, 'to_user_id')), true));
                ?>
                <?php if ($can_confirm): ?>
                    <form class="es-form es-refund-confirmations" data-refund-confirmations data-return-to="es-workflow">
                        <?php action_fields('payment_confirmation'); ?>
                <?php endif; ?>
                <div class="es-table-scroll" tabindex="0" role="region" aria-label="Suivi des remboursements">
                    <table class="es-data-table">
                        <thead><tr>
                            <th scope="col">Qui paie</th><th scope="col">Qui reçoit</th>
                            <th scope="col" class="es-amount">Montant</th><th scope="col">Statut</th>
                            <?php if ($can_confirm): ?><th scope="col">Reçu</th><?php endif; ?>
                        </tr></thead>
                        <tbody>
                            <?php foreach ($transfers as $transfer):
                                $confirmed = $transfer['status'] === 'confirmed';
                                $payer = get_the_author_meta('display_name', $transfer['from_user_id']);
                                $recipient = get_the_author_meta('display_name', $transfer['to_user_id']);
                                ?>
                                <tr>
                                    <th scope="row"><?php echo esc_html($payer); ?></th>
                                    <td><?php echo esc_html($recipient); ?></td>
                                    <td class="es-amount"><?php echo esc_html(format_expense($transfer['amount'])); ?></td>
                                    <td><span class="es-expense-status <?php echo $confirmed ? 'es-expense-approved' : 'es-expense-pending'; ?>"><?php echo $confirmed ? 'Reçu' : 'En attente'; ?></span></td>
                                    <?php if ($can_confirm): ?>
                                        <td>
                                            <?php if ($admin || (int) $transfer['to_user_id'] === get_current_user_id()): ?>
                                                <input type="checkbox" name="received" value="1" data-transfer-id="<?php echo esc_attr($transfer['id']); ?>"<?php checked($confirmed); ?>
                                                       aria-label="<?php echo esc_attr(sprintf('Paiement reçu de %s par %s', $payer, $recipient)); ?>">
                                            <?php else: ?>—<?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($can_confirm): ?>
                        <div class="es-inline">
                            <button class="es-button">Enregistrer les confirmations</button>
                            <?php action_feedback(); ?>
                        </div>
                    </form>
                <?php endif; ?>
            <?php else: ?>
                <ul><?php foreach ($transfers as $transfer): ?>
                    <li><?php echo esc_html(get_the_author_meta('display_name', $transfer['from_user_id']) . ' doit ' . format_expense($transfer['amount']) . ' à ' . get_the_author_meta('display_name', $transfer['to_user_id'])); ?></li>
                <?php endforeach; ?></ul>
            <?php endif; ?>
            <?php if ($options['show_settlement_details'] && trip_final_status($id, $state) === 'settled'): ?>
                <?php render_settlement_details($id); ?>
            <?php endif; ?>
            <?php if ($admin && $closed && render_expense_preview($id)): ?>
                <?php $has_expenses = trip_has_active_expenses($id); ?>
                <form class="es-form es-inline" data-return-to="es-workflow" data-confirm="<?php echo esc_attr($has_expenses ? 'Finaliser les dépenses ? Après le calcul, les dépenses et leurs répartitions seront verrouillées.' : 'Finaliser sans remboursement ? La saisie des dépenses sera verrouillée.'); ?>">
                    <?php action_fields('settle'); ?>
                    <button class="es-button"><?php echo $has_expenses ? 'Finaliser les dépenses et calculer les remboursements' : 'Finaliser sans remboursement'; ?></button>
                    <?php action_feedback(); ?>
                </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>
    <?php
}

function render_trip_workflow($id, $state, $participants, $vehicles) {
    $status = $state['status'];
    $open = in_array($status, ['open', 'full'], true);
    $pending = pending_attendance_count($participants, $id);
    $finances = trip_expenses_enabled($id);
    $action = $anchor = $confirmation = '';

    if ($open && !trip_place_confirmed($id)) {
        $title = 'Vérifier le lieu de rendez-vous';
        $description = 'Le lieu doit être validé avant de terminer la sortie.';
        $anchor = 'es-meeting';
    } elseif ($open && trip_registration_open($id, $state) && trip_requires_validation($id, 'manual_registration_close')) {
        $proposed = count(array_filter($vehicles, static fn($vehicle) => $vehicle['status'] === 'proposed'));
        if ($proposed && trip_carpool_enabled($id, $state)) {
            $title = 'Vérifier les véhicules';
            $description = 'Valide ou refuse les véhicules proposés avant de confirmer la liste des inscrits.';
            $anchor = 'es-vehicles';
        } else {
            $title = 'Confirmer la liste des inscrits';
            $description = 'Vérifie les places et la liste d’attente, puis ferme les nouvelles inscriptions.';
            $action = 'close_registration';
            $confirmation = 'Confirmer la liste et fermer les nouvelles inscriptions ?';
        }
    } elseif (($open || $status === 'closed') && $pending) {
        $title = 'Confirmer les présences';
        $description = sprintf(_n('%s personne attend une confirmation de présence.', '%s personnes attendent une confirmation de présence.', $pending, 'eventshare'), number_format_i18n($pending));
        $anchor = 'es-attendance';
    } elseif (($status === 'settled' || ($status === 'closed' && !$finances)) && ($fixed_pending = fixed_fee_pending_count($id))) {
        $title = __('Confirmer les participations fixes', 'eventshare');
        /* translators: %s: number of fixed payments awaiting confirmation. */
        $description = sprintf(_n('%s règlement fixe reste à confirmer avant l’archivage.', '%s règlements fixes restent à confirmer avant l’archivage.', $fixed_pending, 'eventshare'), number_format_i18n($fixed_pending));
        if (fixed_fee_enabled()) {
            $anchor = 'es-fixed-fee';
        } else {
            $description .= ' ' . __('Réactive le module de participation fixe pour enregistrer les règlements.', 'eventshare');
        }
    } elseif (trip_archive_allowed($id, $state) || trip_can_finish_directly($id, $state)) {
        $title = 'Archiver la sortie';
        $description = 'La sortie restera consultable dans les archives.';
        $action = $open ? 'trip_finish' : 'trip_archive';
        $confirmation = 'Archiver cette sortie ?';
    } elseif ($open) {
        $title = $finances ? 'Ouvrir la saisie des dépenses' : 'Clôturer la sortie';
        $description = $finances ? 'Les présences sont confirmées. Les personnes présentes pourront saisir leurs frais.' : 'La clôture termine la gestion de la sortie.';
        $action = 'close';
        $confirmation = $finances ? 'Ouvrir les dépenses et clôturer les inscriptions ?' : 'Clôturer cette sortie ?';
    } elseif ($status === 'closed' && $finances) {
        $expenses = rows('expenses', $id);
        if (in_array('pending', array_column($expenses, 'status'), true)) {
            $title = 'Vérifier les dépenses';
            $description = 'Valide, corrige ou refuse les dépenses en attente.';
            $anchor = 'es-expenses';
        } else {
            $title = 'Vérifier et finaliser le partage';
            $description = 'Quand toutes les dépenses ont été saisies, vérifie l’aperçu puis confirme le partage.';
            $anchor = 'es-refunds';
        }
    } elseif ($status === 'settled') {
        $title = 'Confirmer les remboursements reçus';
        $description = 'L’archivage sera disponible quand tous les paiements attendus auront été confirmés.';
        $anchor = 'es-refunds';
    } else {
        return;
    }
    ?>
    <section class="es-workflow" id="es-workflow" aria-labelledby="es-workflow-title">
        <div><h2 id="es-workflow-title"><?php echo esc_html($title); ?></h2><p><?php echo esc_html($description); ?></p></div>
        <?php if ($action): ?>
            <form class="es-form es-inline" data-confirm="<?php echo esc_attr($confirmation); ?>" data-return-to="<?php echo $action === 'close' && $finances ? 'es-expenses' : 'es-workflow'; ?>">
                <?php action_fields($action); ?>
                <button class="es-button"><?php echo esc_html($action === 'close_registration' ? 'Fermer les inscriptions' : $title); ?></button>
                <?php action_feedback(); ?>
            </form>
        <?php else: ?>
            <a class="es-button" href="<?php echo esc_url('#' . $anchor); ?>"><?php echo esc_html($title); ?></a>
        <?php endif; ?>
    </section>
    <?php
}

function render_trip_attendance($id, $admin, $state, $participants, $member_status) {
    if (trip_attendance_claims_open($id, $state)) {
        if ($member_status === 'registered' && !has_attendance_claim($id, get_current_user_id())) {
            ?>
            <form class="es-form es-inline" aria-label="Ma présence">
                <?php action_fields('attendance_claim'); ?>
                <button class="es-button">Je déclare ma présence</button>
                <?php action_feedback(); ?>
            </form>
            <?php
        } elseif ($member_status === 'registered') {
            echo '<p class="es-attendance-note">Présence déclarée. En attente de confirmation par l’organisateur.</p>';
        } elseif ($member_status === 'present') {
            echo '<p class="es-attendance-note">Ta présence est confirmée.</p>';
        } elseif ($member_status === 'absent') {
            echo '<p class="es-attendance-note">L’organisateur t’a marqué absent.</p>';
        }
    }

    if (!$admin) {
        return;
    }
    if (trip_registration_open($id, $state) && trip_requires_validation($id, 'manual_registration_close')) {
        return;
    }
    if (in_array($state['status'], ['open', 'full', 'closed'], true)) {
        ?>
        <h3 class="es-attendance-title" id="es-attendance">Feuille de présence</h3>
        <?php
        $undecided = pending_attendance_count($participants, $id);
        if ($undecided) {
            ?>
            <form class="es-form es-inline" data-return-to="es-workflow" data-confirm="Confirmer les inscrits sans décision comme présents ? Les invités sans place en voiture restent à traiter individuellement.">
                <?php action_fields('attendance_confirm_all'); ?>
                <button class="es-button">Marquer les inscrits restants présents (<?php echo esc_html($undecided); ?>)</button>
                <?php action_feedback(); ?>
            </form>
            <?php
        }
        $eligible = array_filter($participants, static fn($person) => in_array($person['status'], ['registered', 'present', 'absent'], true));
        $guests = guest_participant_rows($id);
        $seats = guests_with_car_seat($id, $state, $guests);
        foreach ($guests as $guest) {
            if ($guest['status'] !== 'waiting') {
                $eligible[] = ['user_id' => -(int) $guest['id'], 'status' => $guest['status'], 'guest_name' => $guest['guest_name'],
                    'needs_seat' => !in_array((int) $guest['id'], $seats, true)];
            }
        }
        if (!$eligible) {
            echo '<p>Aucun inscrit sur la feuille de présence.</p>';
            return;
        }
        ?>
        <?php $individual = trip_requires_validation($id, 'manual_attendance'); ?>
        <?php if (!$individual): ?><details<?php if ($undecided): ?> open<?php endif; ?>><summary>Corriger les présences et les absences</summary><?php endif; ?>
        <form class="es-form es-attendance-sheet" data-attendance data-return-to="es-workflow" aria-label="Enregistrer les présences">
            <?php action_fields('attendance_save'); ?>
            <div class="es-table-scroll" tabindex="0" role="region" aria-label="Tableau des présences">
                <table class="es-data-table es-attendance-table">
                    <thead>
                        <tr>
                            <th scope="col">Participant</th>
                            <th scope="col">Déclaration</th>
                            <th scope="col">Présent</th>
                            <th scope="col">Absent</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($eligible as $participant):
                        $status = $participant['status'];
                        $user_id = (int) $participant['user_id'];
                        $name = isset($participant['guest_name']) ? $participant['guest_name'] . ' · Invité' : get_the_author_meta('display_name', $user_id);
                        ?>
                        <tr>
                            <th scope="row"><?php echo esc_html($name); ?></th>
                            <td>
                                <?php if (!empty($participant['needs_seat']) && $status === 'registered'): ?>En attente d’une place
                                <?php elseif ($user_id > 0 && has_attendance_claim($id, $user_id)): ?>
                                    <span class="es-expense-status<?php echo $status === 'registered' ? ' es-expense-pending' : ''; ?>">S’est déclaré présent</span>
                                <?php else: ?>—<?php endif; ?>
                            </td>
                            <?php foreach (['present' => 'Présent', 'absent' => 'Absent'] as $value => $label): ?>
                                <td class="es-attendance-choice">
                                    <label>
                                        <input type="radio" name="attendance_<?php echo esc_attr($user_id); ?>" value="<?php echo esc_attr($value); ?>"<?php checked($status, $value); ?>>
                                        <span class="screen-reader-text"><?php echo esc_html($label . ' — ' . $name); ?></span>
                                    </label>
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="es-inline">
                <button class="es-button">Enregistrer les présences</button>
                <?php action_feedback(); ?>
            </div>
        </form>
        <?php if (!$individual): ?></details><?php endif; ?>
        <?php
    }
}
