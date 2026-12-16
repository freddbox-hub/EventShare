<?php
namespace EventShare;

defined('ABSPATH') || exit;

function trip_ics_available($trip, $start, $status) {
    return $trip instanceof \WP_Post && $trip->post_type === 'eventshare_trip'
        && $trip->post_status === 'publish' && !post_password_required($trip)
        && $start && $status !== 'cancelled';
}

function ics_text($value) {
    return str_replace(["\\", "\r\n", "\r", "\n", ';', ','], ["\\\\", "\\n", "\\n", "\\n", '\;', '\,'], $value);
}

function ics_fold_line($line) {
    $parts = [];
    while (strlen($line) > 75) {
        $length = 75;
        while ((ord($line[$length]) & 0xC0) === 0x80) {
            $length--;
        }
        $parts[] = substr($line, 0, $length);
        $line = ' ' . substr($line, $length);
    }
    $parts[] = $line;
    return implode("\r\n", $parts);
}

function trip_calendar_details($trip) {
    $id = $trip->ID;
    $url = get_permalink($trip);
    $place = (string) get_post_meta($id, '_es_meeting_place', true);
    $details = trim((string) get_post_meta($id, '_es_meeting_details', true));
    $location = implode(', ', array_unique(array_filter([trim($place), $details], 'strlen')));
    $title = html_entity_decode(wp_strip_all_tags(get_the_title($trip)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return [$title, $location, $url];
}

function trip_calendar_dates($id, $start, $end) {
    $time = get_post_meta($id, '_es_meeting_time', true);
    $next_day = $end->modify('+1 day');
    if (!meeting_time_valid($time)) {
        return [$start->format('Ymd'), $next_day->format('Ymd'), true];
    }

    [$hour, $minute] = array_map('intval', explode(':', $time));
    $utc = new \DateTimeZone('UTC');
    return [
        $start->setTime($hour, $minute)->setTimezone($utc)->format('Ymd\THis\Z'),
        $end > $start ? $next_day->setTimezone($utc)->format('Ymd\THis\Z') : null,
        false,
    ];
}

function trip_google_calendar_url($trip, $start, $end) {
    [$title, $location, $url] = trip_calendar_details($trip);
    [$from, $to] = trip_calendar_dates($trip->ID, $start, $end);
    return 'https://calendar.google.com/calendar/render?' . http_build_query([
        'action' => 'TEMPLATE',
        'text' => $title,
        'dates' => $from . '/' . ($to ?? $from),
        'details' => $url,
        'location' => $location,
    ], '', '&', PHP_QUERY_RFC3986);
}

function trip_ics_content($trip, $start, $end) {
    $id = $trip->ID;
    [$title, $location, $url] = trip_calendar_details($trip);
    $uid = 'eventshare-' . $id . '-' . hash('sha256', home_url('/'));
    $lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//EventShare//Calendar export//EN',
        'CALSCALE:GREGORIAN',
        'BEGIN:VEVENT',
        'UID:' . $uid,
        'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'SUMMARY:' . ics_text($title),
        'DESCRIPTION:' . ics_text($url),
        'URL:' . $url,
    ];

    if ($location !== '') {
        $lines[] = 'LOCATION:' . ics_text($location);
    }

    [$from, $to, $all_day] = trip_calendar_dates($id, $start, $end);
    $date_type = $all_day ? ';VALUE=DATE' : '';
    $lines[] = 'DTSTART' . $date_type . ':' . $from;
    if ($to !== null) {
        $lines[] = 'DTEND' . $date_type . ':' . $to;
    }

    $lines[] = 'END:VEVENT';
    $lines[] = 'END:VCALENDAR';
    return implode("\r\n", array_map(__NAMESPACE__ . '\ics_fold_line', $lines)) . "\r\n";
}

add_action('template_redirect', function () {
    $format = $_GET['eventshare_agenda'] ?? (isset($_GET['eventshare_ics']) ? 'ics' : null);
    if (!in_array($format, ['google', 'ics'], true) || !is_singular('eventshare_trip')) {
        return;
    }

    $trip = get_queried_object();
    [$start, $end] = trip_date_span($trip->ID);
    $state = state($trip->ID);
    if (!$state || !trip_ics_available($trip, $start, trip_final_status($trip->ID, $state))) {
        wp_die(esc_html__('Ce rendez-vous ne peut pas être ajouté à un agenda.', 'eventshare'), '', ['response' => 404]);
    }

    if ($format === 'google') {
        nocache_headers();
        wp_redirect(trip_google_calendar_url($trip, $start, $end));
        exit;
    }

    $calendar = trip_ics_content($trip, $start, $end);
    nocache_headers();
    header('Content-Type: text/calendar; charset=UTF-8');
    header('Content-Disposition: attachment; filename="eventshare-' . (int) $trip->ID . '.ics"');
    // iCalendar text is escaped and folded when the calendar is built.
    echo $calendar; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    exit;
}, 0);
