<?php
namespace EventShare;

defined('ABSPATH') || exit;

function render_trip_archives() {
    $trips = get_posts([
        'post_type' => 'eventshare_trip', 'post_status' => 'publish',
        'posts_per_page' => -1, 'orderby' => 'date', 'order' => 'DESC',
    ]);
    $archived = array_filter($trips, static fn($trip) => (state($trip->ID)['status'] ?? '') === 'archived');
    ob_start();
    ?>
    <div class="es-calendar">
        <p><a href="<?php echo esc_url(calendar_page_url()); ?>">← Retour au calendrier</a></p>
        <h2>Archives des sorties</h2>
        <?php if (!$archived): ?><p>Aucune sortie archivée.</p><?php else: ?>
            <ul><?php foreach ($archived as $trip):
                [$start, $end] = trip_date_span($trip->ID);
                ?>
                <li><a href="<?php echo esc_url(get_permalink($trip)); ?>"><?php echo esc_html(get_the_title($trip)); ?></a>
                    <?php if ($start): ?> · <?php echo esc_html(trip_date_label($start, $end)); ?><?php endif; ?>
                </li>
            <?php endforeach; ?></ul>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

function calendar_month_trips($spans, $month) {
    $day_after_month = $month->modify('first day of next month');
    $last_day = $day_after_month->modify('-1 day');
    $by_date = [];
    $this_month = [];
    foreach ($spans as [$trip, $start_day, $end_day]) {
        if ($end_day < $month || $start_day >= $day_after_month) {
            continue;
        }
        $this_month[] = [$trip, $start_day, $end_day];
        $end = min($end_day, $last_day);
        for ($day = max($start_day, $month); $day <= $end; $day = $day->modify('+1 day')) {
            $by_date[$day->format('Y-m-d')][] = $trip;
        }
    }
    return [$by_date, $this_month];
}

add_shortcode('eventshare_calendar', function () {
    if (($_GET['profil'] ?? null) === '1') {
        return render_member_activity(get_permalink());
    }
    if (is_place_proposal_page()) {
        return place_proposal_form();
    }
    if (is_proposal_page()) {
        return proposal_form();
    }
    if (($_GET['archives'] ?? null) === '1') {
        return render_trip_archives();
    }
    $today = current_datetime();
    $show_archived = ($_GET['afficher_archives'] ?? '') === '1';
    $trips = get_posts([
        'post_type' => 'eventshare_trip',
        'post_status' => 'publish',
        'posts_per_page' => -1,
        'meta_key' => '_es_meeting_date',
        'orderby' => ['meta_value' => 'ASC', 'title' => 'ASC'],
    ]);
    $spans = [];
    $calendar_statuses = [];
    foreach ($trips as $trip) {
        $status = state($trip->ID)['status'] ?? '';
        if ($status === 'archived' && !$show_archived) {
            continue;
        }
        if (in_array($status, ['cancelled', 'archived'], true)) {
            $calendar_statuses[$trip->ID] = $status;
        }
        [$start_day, $end_day] = trip_date_span($trip->ID);
        if ($start_day) {
            $spans[] = [$trip, $start_day, $end_day];
        }
    }

    $default = $today->format('Y-m');
    $today_day = $today->setTime(0, 0);
    foreach ($spans as [$trip, $start_day, $end_day]) {
        if ($end_day >= $today_day && !isset($calendar_statuses[$trip->ID])) {
            $default = max($start_day, $today_day)->format('Y-m');
            break;
        }
    }
    $requested = isset($_GET['mois']) && is_string($_GET['mois']) ? wp_unslash($_GET['mois']) : '';
    $value = preg_match('/^[2-9]\d{3}-(0[1-9]|1[0-2])$/D', $requested) ? $requested : $default;
    $month = \DateTimeImmutable::createFromFormat('!Y-m', $value, wp_timezone());
    $start = (int) $month->format('N') - 1;
    $days = (int) $month->format('t');
    $cells = (int) ceil(($start + $days) / 7) * 7;
    $url = get_permalink();
    $caption = wp_date('F Y', $month->getTimestamp());
    $prefix = $month->format('Y-m') . '-';
    $categories = get_terms(['taxonomy' => TRIP_CATEGORY, 'hide_empty' => false]);
    $categories = is_wp_error($categories) ? [] : $categories;
    $selection = isset($_GET['categorie_sortie']) && is_string($_GET['categorie_sortie'])
        ? absint($_GET['categorie_sortie']) : 0;
    if (!in_array($selection, array_map('intval', wp_list_pluck($categories, 'term_id')), true)) {
        $selection = 0;
    }
    $month_url = $selection ? add_query_arg('categorie_sortie', $selection, $url) : $url;
    if ($show_archived) {
        $month_url = add_query_arg('afficher_archives', '1', $month_url);
    }
    if ($selection) {
        $spans = array_filter($spans, static function ($span) use ($selection) {
            return has_term($selection, TRIP_CATEGORY, $span[0]);
        });
    }
    [$by_date, $this_month] = calendar_month_trips($spans, $month);
    ob_start();
    ?>
    <div class="es-calendar es-calendar-home">
        <header class="es-cal-hero">
            <div class="es-cal-actions">
                <a class="es-cal-button" href="<?php echo esc_url(proposal_url()); ?>">Proposer une sortie</a>
                <?php if (is_user_logged_in()): ?><a href="<?php echo esc_url(add_query_arg('profil', '1', $url)); ?>">Mon profil</a><?php endif; ?>
                <a href="<?php echo esc_url(add_query_arg('archives', '1', $url)); ?>">Archives</a>
            </div>
        </header>
            <form class="es-cal-filter" method="get" action="<?php echo esc_url($url); ?>">
                <?php if (!get_option('permalink_structure')): ?>
                    <input type="hidden" name="page_id" value="<?php echo esc_attr(get_queried_object_id()); ?>">
                <?php endif; ?>
                <input type="hidden" name="mois" value="<?php echo esc_attr($value); ?>">
                <?php if ($categories): ?>
                <label for="es-cal-category">Catégorie</label>
                <select id="es-cal-category" name="categorie_sortie">
                    <option value="0">Toutes les catégories</option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?php echo esc_attr($category->term_id); ?>" <?php selected($selection, $category->term_id); ?>><?php echo esc_html($category->name); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php endif; ?>
                <label class="es-cal-archive-filter"><input type="checkbox" name="afficher_archives" value="1"<?php checked($show_archived); ?>> Afficher les sorties archivées</label>
                <button type="submit">Filtrer</button>
            </form>
        <nav class="es-cal-nav" aria-label="Naviguer par mois">
            <a href="<?php echo esc_url(add_query_arg('mois', $month->modify('-1 month')->format('Y-m'), $month_url)); ?>">← Mois précédent</a>
            <strong><?php echo esc_html($caption); ?></strong>
            <a href="<?php echo esc_url(add_query_arg('mois', $month->modify('+1 month')->format('Y-m'), $month_url)); ?>">Mois suivant →</a>
        </nav>
        <?php if (array_filter($this_month, static fn($entry) => isset($calendar_statuses[$entry[0]->ID]))): ?>
            <ul class="es-cal-legend" aria-label="Légende du calendrier">
                <li class="es-cal-legend-current">En cours</li>
                <li class="es-cal-legend-archived">Archivée</li>
                <?php if (array_filter($this_month, static fn($entry) => ($calendar_statuses[$entry[0]->ID] ?? '') === 'cancelled')): ?>
                    <li class="es-cal-legend-cancelled">Annulée</li>
                <?php endif; ?>
            </ul>
        <?php endif; ?>
        <table class="es-cal-grid" aria-label="<?php echo esc_attr($caption); ?>">
            <thead><tr>
                <?php foreach (['Lundi', 'Mardi', 'Mercredi', 'Jeudi', 'Vendredi', 'Samedi', 'Dimanche'] as $day): ?>
                    <th scope="col"><?php echo esc_html(substr($day, 0, 3)); ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php for ($index = 0; $index < $cells; $index++): ?>
                <?php if ($index % 7 === 0): ?><tr><?php endif; ?>
                <?php $day = $index - $start + 1; ?>
                <?php if ($day < 1 || $day > $days): ?><td class="es-cal-empty"></td>
                <?php else:
                    $date = $prefix . sprintf('%02d', $day);
                    $entries = $by_date[$date] ?? [];
                    ?>
                    <td<?php if ($entries): ?> class="es-cal-event-day"<?php endif; ?>>
                        <?php if ($date >= $today->format('Y-m-d')): ?>
                            <a class="es-cal-add-day" href="<?php echo esc_url(add_query_arg('date', $date, proposal_url())); ?>" aria-label="<?php echo esc_attr('Proposer une sortie le ' . wp_date('j F Y', $month->setDate((int) $month->format('Y'), (int) $month->format('n'), $day)->getTimestamp())); ?>">
                                <time datetime="<?php echo esc_attr($date); ?>"<?php if ($date === $today->format('Y-m-d')): ?> aria-current="date"<?php endif; ?>><?php echo esc_html($day); ?></time><span aria-hidden="true">+</span>
                            </a>
                        <?php else: ?>
                            <time datetime="<?php echo esc_attr($date); ?>"><?php echo esc_html($day); ?></time>
                        <?php endif; ?>
                        <?php foreach ($entries as $trip): ?>
                            <?php $status = $calendar_statuses[$trip->ID] ?? ''; ?>
                            <a class="<?php echo esc_attr('es-cal-trip ' . ($status ? 'es-cal-trip-' . $status : '')); ?>" href="<?php echo esc_url(get_permalink($trip)); ?>">
                                <span><?php echo esc_html(get_the_title($trip)); ?></span>
                                <?php if ($status): ?><span class="screen-reader-text"> · <?php echo $status === 'cancelled' ? 'Annulée' : 'Archivée'; ?></span>
                                <?php else: ?><?php echo trip_category_badge($trip->ID); ?><?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </td>
                <?php endif; ?>
                <?php if ($index % 7 === 6): ?></tr><?php endif; ?>
            <?php endfor; ?>
            </tbody>
        </table>
        <?php if (!$this_month): ?><p>Aucune sortie prévue ce mois-ci.</p>
        <?php else: ?>
            <h2 class="es-cal-list-heading">Les sorties du mois</h2>
            <ul class="es-cal-list">
                <?php foreach ($this_month as [$trip, $start_day, $end_day]): ?>
                    <li><span class="es-cal-span"><?php echo esc_html(trip_date_label($start_day, $end_day)); ?></span>
                        <?php $status = $calendar_statuses[$trip->ID] ?? ''; ?>
                        <a class="<?php echo esc_attr('es-cal-trip ' . ($status ? 'es-cal-trip-' . $status : '')); ?>" href="<?php echo esc_url(get_permalink($trip)); ?>"><span><?php echo esc_html(get_the_title($trip)); ?></span></a>
                        <?php if ($status): ?> · <?php echo $status === 'cancelled' ? 'Annulée' : 'Archivée'; ?>
                        <?php else: ?><?php echo trip_category_badge($trip->ID); ?><?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
});

add_action('wp_enqueue_scripts', function () {
    $post = get_queried_object();
    if (is_singular() && $post instanceof \WP_Post && has_shortcode($post->post_content, 'eventshare_calendar')) {
        wp_enqueue_style('eventshare-calendar', plugins_url('calendar.css', __FILE__), [], '1.9');
        wp_enqueue_script('eventshare-calendar-filter', plugins_url('calendar-filter.js', __FILE__), [], '1.1', true);
        enqueue_appearance_colors('eventshare-calendar');
        wp_enqueue_style('eventshare-proposal', plugins_url('proposal.css', __FILE__), ['eventshare-calendar'], '1.9');
    }
});
