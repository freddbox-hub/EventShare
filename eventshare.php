<?php
/**
 * Plugin Name: EventShare
 * Description: Événements associatifs, covoiturage et partage des frais.
 * Version: 1.2.2
 * Requires PHP: 8.2
 * Requires at least: 6.6
 * License: GPL-2.0-or-later
 * Text Domain: eventshare
 */
namespace EventShare;
if(!defined('ABSPATH'))exit;
require_once __DIR__.'/engine.php';
require_once __DIR__.'/registration.php';
function table($name){global $wpdb;return $wpdb->prefix.'eventshare_'.$name;}
function install(){global $wpdb;require_once ABSPATH.'wp-admin/includes/upgrade.php';$charset=$wpdb->get_charset_collate();$schemas=[
'state'=>'trip_id bigint unsigned NOT NULL, status varchar(20) NOT NULL DEFAULT \'draft\', capacity int unsigned NOT NULL DEFAULT 0, mode varchar(12) NOT NULL DEFAULT \'manual\', PRIMARY KEY  (trip_id)',
'participants'=>'id bigint unsigned NOT NULL AUTO_INCREMENT, trip_id bigint unsigned NOT NULL, user_id bigint unsigned NOT NULL, status varchar(20) NOT NULL, queued_at datetime NOT NULL, PRIMARY KEY  (id), UNIQUE KEY member (trip_id,user_id), KEY queue (trip_id,status,queued_at,id)',
'vehicles'=>'id bigint unsigned NOT NULL AUTO_INCREMENT, trip_id bigint unsigned NOT NULL, driver_id bigint unsigned NOT NULL, name varchar(200) NOT NULL, seats int unsigned NOT NULL, status varchar(20) NOT NULL, PRIMARY KEY  (id), UNIQUE KEY driver (trip_id,driver_id), KEY state (trip_id,status)',
'expenses'=>'id bigint unsigned NOT NULL AUTO_INCREMENT, trip_id bigint unsigned NOT NULL, payer_id bigint unsigned NOT NULL, title varchar(200) NOT NULL, category varchar(40) NOT NULL, amount bigint unsigned NOT NULL, status varchar(20) NOT NULL, PRIMARY KEY  (id), KEY state (trip_id,status), KEY payer (payer_id,trip_id)',
'settlements'=>'trip_id bigint unsigned NOT NULL, snapshot longtext NOT NULL, PRIMARY KEY  (trip_id)',
 'transfers'=>'id bigint unsigned NOT NULL AUTO_INCREMENT, trip_id bigint unsigned NOT NULL, from_user_id bigint unsigned NOT NULL, to_user_id bigint unsigned NOT NULL, amount bigint unsigned NOT NULL, status varchar(20) NOT NULL DEFAULT \'pending\', PRIMARY KEY  (id), KEY sender (from_user_id,status), KEY receiver (to_user_id,status)',
 'audit'=>'id bigint unsigned NOT NULL AUTO_INCREMENT, trip_id bigint unsigned NOT NULL, actor bigint unsigned NOT NULL, action varchar(40) NOT NULL, created_at datetime NOT NULL, PRIMARY KEY  (id), KEY history (trip_id,created_at)'];foreach($schemas as $name=>$schema)dbDelta('CREATE TABLE '.table($name).' ('.$schema.') ENGINE=InnoDB '.$charset.';');}
register_activation_hook(__FILE__,function($network){if(is_multisite()&&$network){foreach(get_sites(['number'=>0,'fields'=>'ids']) as $id){switch_to_blog($id);install();restore_current_blog();}}else install();});
add_action('wp_initialize_site',function($site){if(isset(get_site_option('active_sitewide_plugins',[])[plugin_basename(__FILE__)])){switch_to_blog($site->blog_id);install();restore_current_blog();}});
add_action('init',function(){register_post_type('eventshare_trip',['label'=>__('Sorties','eventshare'),'labels'=>['singular_name'=>'Sortie','add_new'=>'Ajouter une sortie','add_new_item'=>'Ajouter une sortie'],'public'=>true,'show_in_rest'=>false,'supports'=>['title','editor','author'],'capability_type'=>'post','map_meta_cap'=>true]);});
function owner($id) {
    return current_user_can('manage_options')
        || (get_post_type($id) === 'eventshare_trip' && current_user_can(MODERATOR_CAPABILITY))
        || (get_current_user_id() && (int) get_post_field('post_author', $id) === get_current_user_id());
}
function state($id){global $wpdb;return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.table('state').' WHERE trip_id=%d',$id),ARRAY_A);}
function rows($name,$id){global $wpdb;return $wpdb->get_results($wpdb->prepare('SELECT * FROM '.table($name).' WHERE trip_id=%d',$id),ARRAY_A);}
function write($result){if($result===false)throw new \RuntimeException('Database error');}
function member($id,$uid){global $wpdb;return $wpdb->get_var($wpdb->prepare('SELECT status FROM '.table('participants').' WHERE trip_id=%d AND user_id=%d',$id,$uid));}
function vehicle_capacity($id, $status = 'approved') {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare(
        'SELECT SUM(seats) FROM ' . table('vehicles') . ' WHERE trip_id=%d AND status=%s',
        $id, $status
    ));
}

function can_review_legacy_vehicle($id, $state) {
    return $state['status'] === 'closed'
        && get_post_meta($id, '_es_vehicle_review_locked', true) !== '1'
        && trip_carpool_enabled($id, $state);
}

function reconcile($id, $state, $place_just_confirmed = false) {
    global $wpdb;
    if (!trip_place_confirmed($id)) {
        write($wpdb->update(table('state'), ['status' => 'full'], ['trip_id' => $id]));
        return;
    }
    $uses_vehicles = $state['mode'] === 'vehicles';
    $capacity = $uses_vehicles ? vehicle_capacity($id) : (int) $state['capacity'];
    if ($state['mode'] === 'event' && !$capacity) {
        $capacity = PHP_INT_MAX;
    }
    $participants = table('participants');
    $used = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $participants WHERE trip_id=%d AND status IN ('registered','present','absent')", $id
    ));
    $used += guest_count($id, 'registered') + guest_count($id, 'present') + guest_count($id, 'absent');
    $author = (int) get_post_field('post_author', $id);
    if ($place_just_confirmed && $uses_vehicles && $capacity === 0 && $used === 0 && member($id, $author) === 'waiting') {
        write($wpdb->update($participants, ['status' => 'registered'], ['trip_id' => $id, 'user_id' => $author]));
        $used++;
    }
    // The organizer can hold an inscription while the first vehicle is still missing.
    $awaiting_vehicle = $uses_vehicles && $capacity === 0 && $used === 1 && member($id, $author) === 'registered';
    if ($used > $capacity && !$awaiting_vehicle) {
        throw new \RuntimeException('Il reste plus d’inscrits que de places. Ajoute des places avant de retirer ce véhicule.');
    }
    $free = $capacity - $used;
    if ($free > 0) {
        $vehicles = table('vehicles');
        $guests = table('guests');
        $waiting = $wpdb->get_results($wpdb->prepare(
            "SELECT id, kind FROM (
                 SELECT participant.id, 'member' AS kind, (vehicle.id IS NULL) AS priority, participant.queued_at
                 FROM $participants participant
                 LEFT JOIN $vehicles vehicle ON vehicle.trip_id=participant.trip_id
                   AND vehicle.driver_id=participant.user_id AND vehicle.status='approved'
                 WHERE participant.trip_id=%d AND participant.status='waiting'
                 UNION ALL
                 SELECT id, 'guest', 1, queued_at FROM $guests WHERE trip_id=%d AND status='waiting'
             ) queue ORDER BY priority, queued_at, kind DESC, id LIMIT %d",
            $id, $id, $free
        ), ARRAY_A);
        foreach ($waiting as $person) {
            $queue_table = $person['kind'] === 'guest' ? $guests : $participants;
            write($wpdb->update($queue_table, ['status' => 'registered'], ['id' => $person['id'], 'trip_id' => $id]));
            $used++;
        }
    }
    write($wpdb->update(table('state'), ['status' => $used >= $capacity ? 'full' : 'open'], ['trip_id' => $id]));
}

function expense_amount($request) {
    $euros = $request['amount_euros'];
    if ($euros === null) {
        return filter_var($request['amount'], FILTER_VALIDATE_INT);
    }
    if (!is_string($euros) || !preg_match('/^([0-9]{1,7})(?:[,.]([0-9]{1,2}))?$/D', trim($euros), $matches)) {
        return false;
    }
    return (int) $matches[1] * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
}

function attendance_claim_key($user_id) {
    return '_es_attendance_claim_' . (int) $user_id;
}

function has_attendance_claim($trip_id, $user_id) {
    return get_post_meta($trip_id, attendance_claim_key($user_id), true) === 'present';
}

function meeting_day($value) {
    if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
        return null;
    }
    $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, wp_timezone());
    return $day && $day->format('Y-m-d') === $value ? $day : null;
}

function meeting_dates_error($start_value, $end_value, $future = false) {
    $start = meeting_day($start_value);
    if (!$start || ($future && $start_value < current_datetime()->format('Y-m-d'))) {
        return $future ? 'Choisis une date de début valide à partir d’aujourd’hui.' : 'Choisis une date de début valide.';
    }
    if ($end_value !== '' && (!meeting_day($end_value) || $end_value < $start_value)) {
        return 'La date de fin doit être valide et égale ou postérieure à la date de début.';
    }
    return '';
}

function trip_date_span($id) {
    $start = meeting_day(get_post_meta($id, '_es_meeting_date', true));
    $end = meeting_day(get_post_meta($id, '_es_meeting_end_date', true));
    return [$start, $start && $end && $end >= $start ? $end : $start];
}

function trip_date_label($start, $end) {
    if (!$start) {
        return 'À préciser';
    }
    $first = wp_date('j F Y', $start->getTimestamp());
    if (!$end || $end <= $start) {
        return $first;
    }
    $start_format = match (true) {
        $start->format('Y-m') === $end->format('Y-m') => 'j',
        $start->format('Y') === $end->format('Y') => 'j F',
        default => 'j F Y',
    };
    return 'Du ' . wp_date($start_format, $start->getTimestamp()) . ' au ' . wp_date('j F Y', $end->getTimestamp());
}

function meeting_time_valid($value) {
    return is_string($value) && (bool) preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $value);
}

function pending_attendance_count($participants, $id) {
    return count(array_filter($participants, static fn($person) => $person['status'] === 'registered'))
        + guest_count($id, 'registered');
}

function trip_attendance_claims_open($id, $state) {
    return $state['status'] === 'closed'
        || (in_array($state['status'], ['open', 'full'], true) && !trip_registration_open($id, $state));
}

function trip_archive_allowed($id, $state) {
    if ($state['status'] === 'cancelled') {
        return true;
    }
    if (fixed_fee_pending_count($id)) {
        return false;
    }
    if ($state['status'] === 'settled') {
        return !payment_confirmation_enabled() || !trip_expenses_enabled($id)
            || !array_filter(rows('transfers', $id), static fn($transfer) => $transfer['status'] !== 'confirmed');
    }
    return $state['status'] === 'closed'
        && !trip_expenses_enabled($id)
        && !pending_attendance_count(rows('participants', $id), $id)
        && !trip_has_active_expenses($id);
}

function trip_settlement_can_reopen($id, $state) {
    return $state['status'] === 'settled'
        && trip_expenses_enabled($id)
        && !in_array('confirmed', array_column(rows('transfers', $id), 'status'), true);
}

function trip_has_active_expenses($id) {
    return (bool) array_intersect(['pending', 'approved'], array_column(rows('expenses', $id), 'status'));
}

function trip_can_finish_directly($id, $state) {
    if (!in_array($state['status'], ['open', 'full'], true) || !trip_place_confirmed($id)) {
        return false;
    }
    $participants = rows('participants', $id);
    if (pending_attendance_count($participants, $id) || trip_has_active_expenses($id) || fixed_fee_pending_count($id)) {
        return false;
    }
    return !trip_expenses_enabled($id)
        || (guest_count($id, 'absent') > 0 && !guest_count($id, 'present')
            && !in_array('present', array_column($participants, 'status'), true));
}

function trip_final_status($id, $state) {
    return $state['status'] === 'archived' ? get_post_meta($id, '_es_archived_from', true) : $state['status'];
}

function mutate($id,$r){global $wpdb;$uid=get_current_user_id();$a=$r->get_param('action');$admin=owner($id);
if (in_array($a, ['expense', 'expense_edit', 'expense_split', 'expense_status', 'expense_remove', 'expense_approve_all', 'settle', 'payment_confirmation'], true)
    && !trip_expenses_enabled($id)) {
    return new \WP_Error('eventshare_expenses_disabled', 'Les dépenses et les remboursements sont désactivés.', ['status' => 403]);
}
$wpdb->query('START TRANSACTION');try{$s=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.table('state').' WHERE trip_id=%d FOR UPDATE',$id),ARRAY_A);if(!$s)throw new \RuntimeException('Trip not initialized');$open=in_array($s['status'],['open','full'],true);$p=table('participants');$v=table('vehicles');$e=table('expenses');
wp_cache_delete($id, 'post_meta');
if (registration_mode($id) !== 'internal' && !in_array($a, ['trip_cancel', 'trip_finish', 'trip_archive'], true)) {
    throw new \RuntimeException('Les inscriptions internes sont désactivées.');
}
$before = in_array($a, ['join', 'join_vehicle', 'vehicle', 'vehicle_status', 'close_registration', 'close', 'trip_cancel',
    'trip_finish', 'trip_archive', 'settle', 'settlement_reopen'], true) ? trip_notification_snapshot($id, $s) : null;
$discussion_message = '';
 switch($a){case 'join':if(!$open)throw new \RuntimeException('Closed');$status=$r['status'];if(!in_array($status,['registered','interested','cancelled','refused'],true))throw new \RuntimeException('Invalid status');$old=member($id,$uid);
    if ($status === 'registered' && !in_array($old, ['registered', 'present', 'absent', 'waiting'], true) && !trip_registration_open($id, $s)) {
        throw new \RuntimeException('Les inscriptions sont fermées.');
    }
    if ($s['mode'] === 'event' && $status === 'registered' && trip_carpool_enabled($id, $s) && $r['carpool_preference'] === '1') {
        update_post_meta($id, '_es_carpool_member_' . $uid, $r['needs_carpool'] === '1' ? '1' : '0');
    }
    if($status!=='registered'&&$wpdb->get_var($wpdb->prepare("SELECT id FROM $v WHERE trip_id=%d AND driver_id=%d AND status='approved'",$id,$uid)))throw new \RuntimeException('Remove vehicle first');if($status==='registered'&&in_array($old,['registered','waiting','present','absent'],true))break;write($wpdb->replace($p,['trip_id'=>$id,'user_id'=>$uid,'status'=>$status==='registered'?'waiting':$status,'queued_at'=>current_time('mysql',true)]));reconcile($id,$s);break;
 case 'join_vehicle':
 case 'vehicle':
    $join_with_vehicle = $a === 'join_vehicle';
    $activate_carpool = can_activate_trip_carpool($id, $s);
    $driver = !$join_with_vehicle && $admin && (int) $r['user'] > 0 ? (int) $r['user'] : $uid;
    $replace = !$join_with_vehicle && $admin ? (int) $r['item'] : 0;
    if ($join_with_vehicle) {
        if (!$open || $s['mode'] !== 'event' || !trip_carpool_enabled($id, $s)) {
            throw new \RuntimeException('La proposition de véhicule est indisponible pour cette sortie.');
        }
        if (!in_array(member($id, $driver), ['registered', 'present', 'waiting', 'absent'], true)) {
            if (!trip_registration_open($id, $s)) {
                throw new \RuntimeException('Les inscriptions sont fermées.');
            }
            write($wpdb->replace($p, ['trip_id' => $id, 'user_id' => $driver, 'status' => 'waiting', 'queued_at' => current_time('mysql', true)]));
            reconcile($id, $s);
        }
    }
    if (!$open || (!$activate_carpool && !trip_carpool_enabled($id, $s))
        || !in_array(member($id, $driver), ($s['mode'] === 'event' || $activate_carpool) && trip_place_confirmed($id) ? ['registered', 'present'] : ['registered', 'present', 'waiting'], true)) {
        throw new \RuntimeException('Inscris-toi à la sortie avant de proposer un véhicule.');
    }
    $options = eventshare_options();
    $seats = filter_var($r['seats'], FILTER_VALIDATE_INT);
    $name = sanitize_text_field($r['name']);
    if ($seats === false || $seats < 1 || $seats > $options['max_vehicle_seats'] || $name === '') {
        throw new \RuntimeException(sprintf('Indique le nom du véhicule et entre 1 et %d places, conducteur compris.', $options['max_vehicle_seats']));
    }
    $vehicles = rows('vehicles', $id);
    $has_proposal = false;
    foreach ($vehicles as $vehicle) {
        if ((int) $vehicle['driver_id'] !== $driver) {
            continue;
        }
        if ($replace && $replace === (int) $vehicle['id'] && in_array($vehicle['status'], ['approved', 'proposed'], true)) {
            write($wpdb->update($v, ['name' => $name, 'seats' => $seats], ['id' => $replace, 'trip_id' => $id]));
            reconcile($id, $s);
            break 2;
        }
        if ($vehicle['status'] === 'approved') {
            throw new \RuntimeException('Ton véhicule est déjà validé.');
        }
        $has_proposal = $vehicle['status'] === 'proposed';
    }
    if ($replace) {
        throw new \RuntimeException('Véhicule à remplacer introuvable.');
    }
    if (!$has_proposal && $options['max_vehicles'] && active_vehicle_count($vehicles) >= $options['max_vehicles']) {
        throw new \RuntimeException('La limite de véhicules pour cette sortie est atteinte.');
    }
    $organizer_vehicle = ($activate_carpool || in_array($s['mode'], ['vehicles', 'event'], true))
        && $driver === (int) get_post_field('post_author', $id);
    $approved = $organizer_vehicle || !trip_requires_validation($id, 'manual_vehicles');
    write($wpdb->replace($v, [
        'trip_id' => $id, 'driver_id' => $driver, 'name' => $name, 'seats' => $seats,
        'status' => $approved ? 'approved' : 'proposed',
    ]));
    if ($activate_carpool) {
        update_post_meta($id, '_es_no_carpool', '0');
        write($wpdb->update(table('state'), ['mode' => 'event', 'capacity' => 0], ['trip_id' => $id]));
        $s['mode'] = 'event';
        $s['capacity'] = 0;
        reconcile($id, $s);
    } elseif ($approved) {
        if ($s['mode'] !== 'event' && trip_place_confirmed($id) && member($id, $driver) === 'waiting') {
            write($wpdb->update($p, ['status' => 'registered'], ['trip_id' => $id, 'user_id' => $driver]));
        }
        reconcile($id, $s);
    }
    break;
 case 'vehicle_status':
    $status = $r['status'];
    $legacy_review = !$open && $admin && can_review_legacy_vehicle($id, $s);
    if ((!$open && !$legacy_review) || !trip_carpool_enabled($id, $s) || !in_array($status, ['approved', 'removed'], true)) {
        throw new \RuntimeException('Not allowed');
    }
    $target = (int) $r['item'];
    $vehicle = $wpdb->get_row($wpdb->prepare("SELECT * FROM $v WHERE id=%d AND trip_id=%d", $target, $id), ARRAY_A);
    $can_withdraw = $status === 'removed' && $uid > 0 && (int) ($vehicle['driver_id'] ?? 0) === $uid;
    if (!$admin && !$can_withdraw) {
        throw new \RuntimeException('Tu peux uniquement retirer ton propre véhicule.');
    }
    if (!$vehicle || ($legacy_review && $vehicle['status'] !== 'proposed')) {
        throw new \RuntimeException('Véhicule introuvable ou hors validation.');
    }
    if ($status === 'removed' && $vehicle['status'] === 'removed') {
        break;
    }
    if ($status === 'approved') {
        $driver_status = member($id, $vehicle['driver_id']);
        if (!in_array($driver_status, ['registered', 'present', 'waiting'], true)) {
            throw new \RuntimeException('Driver not registered');
        }
        if ($vehicle['status'] === 'removed') {
            $options = eventshare_options();
            if ((int) $vehicle['seats'] > $options['max_vehicle_seats']
                || ($options['max_vehicles'] && active_vehicle_count(rows('vehicles', $id)) >= $options['max_vehicles'])) {
                throw new \RuntimeException('Ce véhicule dépasse les limites de covoiturage de la sortie.');
            }
        }
        if ($open && $s['mode'] !== 'event' && trip_place_confirmed($id) && $driver_status === 'waiting') {
            write($wpdb->update($p, ['status' => 'registered'], ['trip_id' => $id, 'user_id' => $vehicle['driver_id']]));
        }
    }
    write($wpdb->update($v, ['status' => $status], ['id' => $target, 'trip_id' => $id]));
    if ($can_withdraw && $s['mode'] === 'event'
        && in_array(member($id, $uid), ['registered', 'present', 'waiting'], true)
        && member_carpool_preference($id, $uid) !== '1') {
        write(update_post_meta($id, '_es_carpool_member_' . $uid, '1'));
    }
    if ($open) {
        reconcile($id, $s);
        if ($status === 'removed' && $vehicle['status'] === 'approved'
            && get_post_meta($id, '_es_registration_closed', true) === '1'
            && trip_registration_open($id, $s, true)) {
            write(delete_post_meta($id, '_es_registration_closed'));
        }
    }
    break;
 case 'payment_confirmation':
    if (!payment_confirmation_enabled() || $s['status'] !== 'settled') {
        throw new \RuntimeException('Le suivi des remboursements est indisponible pour cette sortie.');
    }
    $transfers = table('transfers');
    $decisions = $r['decisions'] ?? [(int) $r['item'] => $r['received'] === '1' ? '1' : '0'];
    if (!is_array($decisions) || !$decisions) {
        throw new \RuntimeException('Aucune confirmation à enregistrer.');
    }
    foreach ($decisions as $transfer_id => $received) {
        if (!is_int($transfer_id) || $transfer_id < 1 || !in_array($received, ['0', '1'], true)) {
            throw new \RuntimeException('Confirmation de remboursement invalide.');
        }
        $transfer = $wpdb->get_row($wpdb->prepare(
            "SELECT to_user_id FROM $transfers WHERE id=%d AND trip_id=%d", $transfer_id, $id
        ), ARRAY_A);
        if (!$transfer || (!$admin && (int) $transfer['to_user_id'] !== $uid)) {
            throw new \RuntimeException('Seuls l’organisateur et le destinataire peuvent mettre à jour ce remboursement.');
        }
        write($wpdb->update($transfers, ['status' => $received === '1' ? 'confirmed' : 'pending'],
            ['id' => $transfer_id, 'trip_id' => $id]));
    }
    break;
 case 'trip_cancel':
    if (!$admin || !$open) {
        throw new \RuntimeException('Seul l’organisateur peut annuler la sortie avant sa clôture.');
    }
    write($wpdb->update(table('state'), ['status' => 'cancelled'], ['trip_id' => $id]));
    break;
 case 'trip_finish':
 case 'trip_archive':
    $direct_finish = $a === 'trip_finish';
    wp_cache_delete($id, 'post_meta');
    if ($admin && $s['status'] !== 'cancelled' && fixed_fee_pending_count($id)) {
        throw new \RuntimeException(__('Confirme tous les règlements de participation fixe avant d’archiver la sortie.', 'eventshare'));
    }
    if (!$admin || !($direct_finish ? trip_can_finish_directly($id, $s) : trip_archive_allowed($id, $s))) {
        throw new \RuntimeException('Cette sortie ne peut pas encore être archivée.');
    }
    $archived_from = $direct_finish ? 'closed' : $s['status'];
    if (get_post_meta($id, '_es_archived_from', true) !== $archived_from) {
        write(update_post_meta($id, '_es_archived_from', $archived_from));
    }
    write($wpdb->update(table('state'), ['status' => 'archived'], ['trip_id' => $id]));
    break;
 case 'close_registration':
    if (!$admin || !$open || !trip_requires_validation($id, 'manual_registration_close')) {
        throw new \RuntimeException('Seul l’organisateur peut fermer les inscriptions manuellement.');
    }
    if (get_post_meta($id, '_es_registration_closed', true) !== '1') {
        write(update_post_meta($id, '_es_registration_closed', '1'));
    }
    break;
 case 'close':if(!$admin||!$open)throw new \RuntimeException('Not allowed');if(!trip_place_confirmed($id))throw new \RuntimeException('Valide le lieu de rendez-vous avant de clôturer les inscriptions.');write(update_post_meta($id, '_es_vehicle_review_locked', '1'));write($wpdb->update(table('state'),['status'=>'closed'],['trip_id'=>$id]));break;
 case 'attendance_claim':
    if (!trip_attendance_claims_open($id, $s) || member($id, $uid) !== 'registered') {
        throw new \RuntimeException('Tu peux déclarer ta présence après la fermeture des inscriptions, tant que ta présence n’a pas été confirmée.');
    }
    if (!has_attendance_claim($id, $uid)) {
        write(add_post_meta($id, attendance_claim_key($uid), 'present', true));
    }
    break;
 case 'attendance_confirm_all':
    if (!$admin || (!$open && $s['status'] !== 'closed')) {
        throw new \RuntimeException('Seul l’organisateur peut confirmer les présences.');
    }
    write($wpdb->update($p, ['status' => 'present'], ['trip_id' => $id, 'status' => 'registered']));
    foreach (guests_with_car_seat($id, $s, guest_participant_rows($id)) as $guest_id) {
        write($wpdb->update(table('guests'), ['status' => 'present'],
            ['trip_id' => $id, 'id' => $guest_id, 'status' => 'registered']));
    }
    break;
 case 'attendance':
 case 'attendance_save':
    if (!$admin || (!$open && $s['status'] !== 'closed')) {
        throw new \RuntimeException('Seul l’organisateur peut modifier les présences.');
    }
    $decisions = $a === 'attendance' ? [(int) $r['user'] => $r['status']] : $r['decisions'];
    if (!is_array($decisions) || !$decisions) {
        throw new \RuntimeException('Choisis au moins une présence à enregistrer.');
    }
    foreach ($decisions as $user_id => $status) {
        if (!is_int($user_id) || !$user_id || !in_array($status, ['present', 'absent'], true)) {
            throw new \RuntimeException('Une décision concerne une personne qui ne figure pas sur la feuille de présence.');
        }
        if ($a === 'attendance_save' && $user_id < 0) {
            $guests = array_column(guest_participant_rows($id), null, 'id');
            $guest_id = -$user_id;
            if (!in_array($guests[$guest_id]['status'] ?? '', ['registered', 'present', 'absent'], true)) {
                throw new \RuntimeException('Cet invité ne figure pas sur la feuille de présence.');
            }
            if ($status === 'present' && $guests[$guest_id]['status'] !== 'present') {
                $guests[$guest_id]['status'] = 'registered';
                if (!in_array($guest_id, guests_with_car_seat($id, $s, $guests), true)) {
                    throw new \RuntimeException('Une place en voiture doit être attribuée à cet invité avant de le marquer présent.');
                }
            }
            write($wpdb->update(table('guests'), ['status' => $status], ['trip_id' => $id, 'id' => $guest_id]));
            continue;
        }
        if ($user_id < 1 || !in_array(member($id, $user_id), ['registered', 'present', 'absent'], true)) {
            throw new \RuntimeException('Ce membre ne figure pas sur la feuille de présence.');
        }
        write($wpdb->update($p, ['status' => $status], ['trip_id' => $id, 'user_id' => $user_id]));
    }
    break;
 case 'guest_sponsor':
    $guest_id = absint($r['item']);
    $account = get_userdata(absint($r['user']));
    if (!$admin || (!$open && $s['status'] !== 'closed') || !$account
        || !$wpdb->get_var($wpdb->prepare('SELECT id FROM ' . table('guests') . ' WHERE id=%d AND trip_id=%d', $guest_id, $id))) {
        throw new \RuntimeException('Impossible d’associer ce membre à cet invité.');
    }
    if (guest_sponsor($id, $guest_id) !== $account->ID) {
        write(update_post_meta($id, '_es_guest_sponsor_' . $guest_id, $account->ID));
    }
    break;
 case 'expense_approve_all':
    if (!$admin || $s['status'] !== 'closed') {
        throw new \RuntimeException('Seul l’organisateur peut valider les dépenses en attente avant le calcul des remboursements.');
    }
    $eligible_payers = expense_payers(expense_split_people($id, rows('participants', $id)));
    $expenses = rows('expenses', $id);
    if (!is_array($expenses)) {
        throw new \RuntimeException('Impossible de vérifier les dépenses.');
    }
    foreach ($expenses as $item) {
        if ($item['status'] === 'pending' && !isset($eligible_payers[$item['payer_id']])) {
            throw new \RuntimeException('Une dépense est attribuée à un membre absent qui ne prend en charge aucun invité présent.');
        }
    }
    write($wpdb->update($e, ['status' => 'approved'], ['trip_id' => $id, 'status' => 'pending']));
    break;
 case 'expense':
 case 'expense_edit':
 case 'expense_split':
 case 'expense_remove':
 case 'expense_status':
    if ($s['status'] !== 'closed' || (!in_array($a, ['expense', 'expense_split'], true) && !$admin)) {
        throw new \RuntimeException('Cette action est réservée à l’organisateur après la clôture et avant le calcul des remboursements.');
    }
    if ($a === 'expense' && pending_attendance_count(rows('participants', $id), $id)) {
        throw new \RuntimeException('L’organisateur doit confirmer toutes les présences avant la saisie des dépenses.');
    }
    $expense = null;
    if ($a !== 'expense') {
        $expense = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $e WHERE trip_id=%d AND id=%d AND status<>%s", $id, (int) $r['item'], 'removed'
        ), ARRAY_A);
        if (!$expense) {
            throw new \RuntimeException('Cette dépense est introuvable.');
        }
    }

    if ($a === 'expense_split') {
        if (!$admin && !can_split_own_expense($expense, expense_eligible_payer($id, $uid))) {
            throw new \RuntimeException('Tu peux uniquement répartir tes propres dépenses lorsque tu es marqué présent.');
        }
        $included = $r['included'];
        $present_ids = array_map('intval', array_column(expense_split_people($id, rows('participants', $id)), 'user_id'));
        if (!is_array($included) || !$included) {
            throw new \RuntimeException('Sélectionne au moins une personne pour cette dépense.');
        }
        foreach ($included as $user_id) {
            $validated = filter_var($user_id, FILTER_VALIDATE_INT);
            if ($validated === false || !in_array($validated, $present_ids, true)) {
                throw new \RuntimeException('La répartition est réservée aux participants présents.');
            }
        }
        $excluded = array_values(array_diff($present_ids, array_map('intval', $included)));
        $key = '_es_expense_excluded_' . (int) $expense['id'];
        if ($excluded !== expense_exclusions($id, $expense['id'])) {
            write(update_post_meta($id, $key, $excluded));
            if (!$admin && $expense['status'] === 'approved' && trip_requires_validation($id, 'manual_expenses')) {
                write($wpdb->update($e, ['status' => 'pending'], ['id' => (int) $expense['id'], 'trip_id' => $id]));
            }
        }
        break;
    }

    if ($a === 'expense_remove' || $a === 'expense_status') {
        $status = $a === 'expense_remove' ? 'removed' : $r['status'];
        if (!in_array($status, $a === 'expense_remove' ? ['removed'] : ['approved', 'rejected'], true)) {
            throw new \RuntimeException('Statut de dépense invalide.');
        }
        if ($status === 'approved' && !expense_eligible_payer($id, (int) $expense['payer_id'])) {
            throw new \RuntimeException('Seuls les frais des personnes présentes peuvent être validés.');
        }
        write($wpdb->update($e, ['status' => $status], ['trip_id' => $id, 'id' => (int) $expense['id']]));
        break;
    }

    $payer = $admin ? (int) ($r['payer'] ?? $expense['payer_id'] ?? $uid) : $uid;
    if (!$admin && $r['payer'] !== null && (string) $r['payer'] !== (string) $uid) {
        throw new \RuntimeException('Tu peux seulement saisir tes propres dépenses.');
    }
    if ($payer < 1 || !expense_eligible_payer($id, $payer)) {
        throw new \RuntimeException('Choisis un membre présent ou un membre qui prend en charge un invité présent.');
    }
    $title = sanitize_text_field($r['title']);
    $category = sanitize_key($r['category']);
    $amount = expense_amount($r);
    if (!preg_match('/^.{1,200}$/uD', $title) || $category === '' || strlen($category) > 40) {
        throw new \RuntimeException('Renseigne un motif et une catégorie de dépense.');
    }
    $categories = eventshare_options()['categories'];
    if (!isset($categories[$category]) && $category !== ($expense['category'] ?? null)) {
        throw new \RuntimeException('Choisis une catégorie de dépense disponible.');
    }
    if ($amount === false || $amount < 1 || $amount > 100000000) {
        throw new \RuntimeException('Invalid amount');
    }
    $receipt = expense_receipt_upload($r);
    $remove_receipt = $expense && $r['remove_receipt'] === '1' && expense_receipts_enabled();
    $changes = ['payer_id' => $payer, 'title' => $title, 'category' => $category, 'amount' => $amount, 'status' => trip_requires_validation($id, 'manual_expenses') ? 'pending' : 'approved'];
    if ($expense) {
        $expense_id = (int) $expense['id'];
        write($wpdb->update($e, $changes, ['trip_id' => $id, 'id' => $expense_id]));
    } else {
        write($wpdb->insert($e, ['trip_id' => $id] + $changes));
        $expense_id = (int) $wpdb->insert_id;
    }
    if ($receipt) {
        write($wpdb->replace(table('receipts'), [
            'expense_id' => $expense_id, 'trip_id' => $id, 'payer_id' => $payer,
        ] + $receipt));
    } elseif ($remove_receipt && get_option('eventshare_receipts_schema') === '1') {
        write($wpdb->delete(table('receipts'), ['expense_id' => $expense_id, 'trip_id' => $id]));
    }
    break;
 case 'settlement_reopen':
    if (!$admin || !trip_settlement_can_reopen($id, $s)) {
        throw new \RuntimeException('La répartition peut être rouverte par l’organisateur ou l’administrateur avant toute confirmation de remboursement et avant archivage.');
    }
    write($wpdb->delete(table('transfers'), ['trip_id' => $id]));
    write($wpdb->delete(table('settlements'), ['trip_id' => $id]));
    write($wpdb->update(table('state'), ['status' => 'closed'], ['trip_id' => $id]));
    break;
 case 'settle':if(!$admin||$s['status']!=='closed')throw new \RuntimeException('Not allowed');$balances=expense_balances($id);$plan=Engine::transfers(array_column($balances,'balance')===[]?[]:array_map(fn($x)=>$x['balance'],$balances));write($wpdb->insert(table('settlements'),['trip_id'=>$id,'snapshot'=>wp_json_encode(['balances'=>$balances,'plan'=>$plan])]));foreach($plan['transfers'] as $t)write($wpdb->insert(table('transfers'),['trip_id'=>$id,'from_user_id'=>$t['from'],'to_user_id'=>$t['to'],'amount'=>$t['amount']]));write($wpdb->update(table('state'),['status'=>'settled'],['trip_id'=>$id]));break;
 case 'discussion_post':
    $discussion_message = save_discussion_message($id, $s, $r['message']);
    break;
 default:throw new \RuntimeException('Unknown action');}
    write($wpdb->insert(table('audit'), ['trip_id' => $id, 'actor' => $uid, 'action' => $a, 'created_at' => current_time('mysql', true)]));
    $after = $before ? trip_notification_snapshot($id, state($id)) : null;
    write($wpdb->query('COMMIT'));
} catch (\Throwable $ex) {
    $wpdb->query('ROLLBACK');
    wp_cache_delete($id, 'post_meta');
    return new \WP_Error('eventshare_conflict', $ex->getMessage(), ['status' => 409]);
}
    notify_trip_changes($id, $before, $after, $a, $uid);
    if ($discussion_message !== '') {
        notify_discussion_message($id, $uid, $discussion_message);
    }
    return ['ok' => true];
}
add_action('rest_api_init',function(){register_rest_route('eventshare/v1','/trips/(?P<id>\d+)',['methods'=>'POST','permission_callback'=>fn($r)=>is_user_logged_in()&&get_post_type((int)$r['id'])==='eventshare_trip'&&(get_post_status((int)$r['id'])==='publish'||owner((int)$r['id'])),'callback'=>fn($r)=>mutate((int)$r['id'],$r)]);});
add_action('add_meta_boxes_eventshare_trip', function () {
    add_meta_box('eventshare_config', 'EventShare', static function ($post) {
        if (state($post->ID)) {
            echo '<p>' . esc_html(REGISTRATION_MODES[registration_mode($post->ID)]) . '</p>';
            if (owner($post->ID) && trip_is_editable(state($post->ID))) {
                printf('<a href="%s">Modifier les options d’inscription sur la fiche</a>', esc_url(trip_editor_url($post->ID)));
            }
        } else {
            wp_nonce_field('es_config', 'es_nonce');
            if (calendar_page_url()) { printf('<p><a href="%s">Créer depuis le calendrier avec choix du mode et de la participation</a></p>', esc_url(proposal_url())); }
            echo '<p>La catégorie fournit les options d’inscription à la première publication. Elles peuvent ensuite être modifiées sur la fiche de la sortie.</p>';
        }
    }, 'eventshare_trip');
});

add_action('save_post_eventshare_trip', function ($id, $post) {
    global $wpdb;
    if ($post->post_status !== 'publish' || state($id) || !isset($_POST['es_nonce'])
        || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['es_nonce'])), 'es_config')
        || !current_user_can('edit_post', $id)) {
        return;
    }
    $category = trip_category($id)->term_id ?? 0;
    $defaults = category_registration_defaults($category);
    $carpool = category_enables_carpool($category);
    $initialized = $wpdb->insert(table('state'), [
        'trip_id' => $id, 'status' => 'open', 'capacity' => $carpool ? 0 : (int) $defaults['capacity'], 'mode' => 'event',
    ]);
    update_post_meta($id, '_es_no_carpool', $carpool ? '0' : '1');
    update_post_meta($id, '_es_guest_booking', $defaults['guests'] ? '1' : '0');
    update_post_meta($id, '_es_no_expenses', $defaults['expenses'] && expense_module_enabled() ? '0' : '1');
    add_post_meta($id, '_es_validation_defaults', validation_defaults(), true);
    if ($initialized) {
        notify_trip_publication($id);
    }
}, 20, 2);

require_once __DIR__ . '/trip-ics.php';
require_once __DIR__ . '/trip-view.php';
require_once __DIR__ . '/calendar.php';
require_once __DIR__ . '/trip-admin.php';
require_once __DIR__ . '/trip-cleanup.php';
require_once __DIR__ . '/profile.php';
require_once __DIR__ . '/proposal.php';
require_once __DIR__ . '/meeting-editor.php';
require_once __DIR__ . '/logistics.php';
require_once __DIR__ . '/meeting-map.php';
require_once __DIR__ . '/places.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/fixed-fee.php';
require_once __DIR__ . '/receipts.php';
require_once __DIR__ . '/appearance.php';
require_once __DIR__ . '/trip-categories.php';
require_once __DIR__ . '/guests.php';
require_once __DIR__ . '/guest-confirmation.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/mail-template.php';
require_once __DIR__ . '/discussion.php';
require_once __DIR__ . '/text-fields.php';

