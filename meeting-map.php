<?php
namespace EventShare;

defined('ABSPATH') || exit;

function google_maps_search_url($query) {
    return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($query);
}

function meeting_coordinates($reference) {
    if (!preg_match('/^([+-]?\d{1,3}(?:\.\d+)?)\s*,\s*([+-]?\d{1,3}(?:\.\d+)?)$/D', trim($reference), $coordinate)) {
        return '';
    }
    return abs((float) $coordinate[1]) <= 90 && abs((float) $coordinate[2]) <= 180
        ? $coordinate[1] . ',' . $coordinate[2] : '';
}

function google_maps_directions_url($destination) {
    return 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($destination);
}

function meeting_map_url($reference) {
    $reference = trim($reference);
    $coordinates = meeting_coordinates($reference);
    if ($coordinates !== '') {
        return google_maps_search_url($coordinates);
    }
    if ($reference === '' || strlen($reference) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $reference)) {
        return '';
    }
    $parts = wp_parse_url($reference);
    if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https'
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
        return '';
    }
    $host = strtolower($parts['host'] ?? '');
    $path = $parts['path'] ?? '';
    $is_maps_link = match ($host) {
        'maps.app.goo.gl' => (bool) preg_match('#^/[A-Za-z0-9_-]+/?$#D', $path),
        'goo.gl' => (bool) preg_match('#^/maps/[A-Za-z0-9_-]+/?$#D', $path),
        'www.google.com', 'google.com', 'www.google.fr', 'google.fr' => $path === '/maps' || str_starts_with($path, '/maps/'),
        'maps.google.com', 'maps.google.fr' => $path === '' || $path === '/' || $path === '/maps' || str_starts_with($path, '/maps/'),
        default => false,
    };
    return $is_maps_link ? esc_url_raw($reference, ['https']) : '';
}

function is_short_meeting_map($url) {
    return in_array(strtolower((string) wp_parse_url($url, PHP_URL_HOST)), ['maps.app.goo.gl', 'goo.gl'], true);
}

function expand_short_meeting_map($url) {
    $key = 'eventshare_map_' . hash('sha256', $url);
    $cached = get_transient($key);
    if (is_string($cached)) {
        return $cached;
    }

    $expanded = '';
    for ($step = 0; $step < 2; $step++) {
        $response = wp_safe_remote_get($url, ['timeout' => 2, 'redirection' => 0, 'limit_response_size' => 1024]);
        if (is_wp_error($response) || !in_array(wp_remote_retrieve_response_code($response), [301, 302, 303, 307, 308], true)) {
            break;
        }
        $target = wp_remote_retrieve_header($response, 'location');
        if (!is_string($target) || !str_starts_with($target, 'https://') || !meeting_map_url($target)) {
            break;
        }
        if (!is_short_meeting_map($target)) {
            $expanded = $target;
            break;
        }
        $url = $target;
    }
    set_transient($key, $expanded, $expanded ? WEEK_IN_SECONDS : 5 * MINUTE_IN_SECONDS);
    return $expanded;
}

function meeting_map_pin($reference) {
    $coordinates = meeting_coordinates($reference);
    if ($coordinates !== '') {
        return $coordinates;
    }
    $url = meeting_map_url($reference);
    if (!$url) {
        return '';
    }
    if (is_short_meeting_map($url)) {
        $url = expand_short_meeting_map($url);
        if (!$url) {
            return '';
        }
    }
    $parts = wp_parse_url($url);
    parse_str($parts['query'] ?? '', $query);
    foreach (['query', 'q', 'destination', 'daddr'] as $name) {
        $value = $query[$name] ?? null;
        if (is_string($value)) {
            $value = preg_replace('/^loc:/i', '', $value);
            $coordinates = meeting_coordinates($value);
            if ($coordinates !== '') {
                return $coordinates;
            }
        }
    }

    // A coordinate search is an explicit destination. A plus after the comma represents a space.
    if (preg_match('~^/maps/(?:search|place)/([^/]+)(?:/|$)~', $parts['path'] ?? '', $match)) {
        $pin = meeting_coordinates(urldecode($match[1]));
        if ($pin !== '') {
            return $pin;
        }
    }

    // Google Maps @coordinates describe the viewport. Only use an unambiguous place marker.
    preg_match_all('/!3d(-?\d{1,3}(?:\.\d+)?)!4d(-?\d{1,3}(?:\.\d+)?)(?=!|$|&)/',
        rawurldecode($url), $matches, PREG_SET_ORDER);
    $pins = [];
    foreach ($matches as [$match, $latitude, $longitude]) {
        $pin = meeting_coordinates($latitude . ',' . $longitude);
        if ($pin !== '') {
            $pins[$pin] = true;
        }
    }
    return count($pins) === 1 ? array_key_first($pins) : '';
}

function openstreetmap_embed_url($coordinates) {
    $coordinates = meeting_coordinates($coordinates);
    if ($coordinates === '') {
        return '';
    }
    [$latitude, $longitude] = array_map('floatval', explode(',', $coordinates));
    if (abs($latitude) >= 85) {
        return '';
    }
    $lat_delta = 0.008;
    $lon_delta = 0.012 / max(0.15, cos(deg2rad($latitude)));
    $box = sprintf('%.6F,%.6F,%.6F,%.6F',
        max(-180, $longitude - $lon_delta), max(-85, $latitude - $lat_delta),
        min(180, $longitude + $lon_delta), min(85, $latitude + $lat_delta));
    return 'https://www.openstreetmap.org/export/embed.html?' . http_build_query([
        'bbox' => $box, 'layer' => 'mapnik', 'marker' => $coordinates,
    ], '', '&', PHP_QUERY_RFC3986);
}

function render_mobile_meeting_map($coordinates, $url) {
    [$latitude, $longitude] = array_map('floatval', explode(',', $coordinates));
    $zoom = 15;
    $world = 2 ** $zoom;
    $latitude = deg2rad(max(-85.051128, min(85.051128, $latitude)));
    $x = ($longitude + 180) / 360 * $world;
    $y = (1 - asinh(tan($latitude)) / M_PI) / 2 * $world;
    $start_x = (int) round($x) - 1;
    $start_y = max(0, min($world - 2, (int) round($y) - 1));
    $pin_x = ($x - $start_x) * 50;
    $pin_y = ($y - $start_y) * 50;
    ?>
    <div class="es-map-mobile">
        <a class="es-map-mobile-preview" href="<?php echo esc_url($url); ?>" aria-label="Ouvrir la carte du rendez-vous dans Google Maps">
            <span class="es-map-mobile-tiles" aria-hidden="true">
                <?php for ($row = 0; $row < 2; $row++): ?>
                    <?php for ($column = 0; $column < 2; $column++):
                        $tile_x = ($start_x + $column + $world) % $world;
                        $tile = "https://tile.openstreetmap.org/$zoom/$tile_x/" . ($start_y + $row) . '.png';
                        ?>
                        <span style="<?php echo esc_attr('--es-tile: url(' . $tile . ')'); ?>"></span>
                    <?php endfor; ?>
                <?php endfor; ?>
                <span class="es-map-mobile-pin" style="<?php echo esc_attr(sprintf('left: %.5F%%; top: %.5F%%', $pin_x, $pin_y)); ?>"></span>
            </span>
        </a>
        <a class="es-map-mobile-credit" href="https://www.openstreetmap.org/copyright">© OpenStreetMap</a>
    </div>
    <?php
}

function render_meeting_map_field($reference, $place, $details) {
    $query = implode(', ', array_filter([$details, $place], static fn($part) => $part !== ''));
    wp_enqueue_script('eventshare-meeting-map', plugins_url('meeting-map.js', __FILE__), [], '1.0', true);
    ?>
    <div class="es-meeting-map-field">
        <label>Lien Google Maps ou coordonnées GPS
            <input type="text" name="es_map" maxlength="2048" placeholder="Ex. 45.765432, 4.876543" value="<?php echo esc_attr($reference); ?>" aria-describedby="es-map-help">
        </label>
        <p id="es-map-help">Pour placer un repère précis, copie les coordonnées GPS, ou sélectionne le repère puis fais <strong>Partager → Copier le lien</strong>. Les coordonnées permettent d’afficher la carte sur la fiche.</p>
        <a data-es-maps-search href="<?php echo esc_url($query ? google_maps_search_url($query) : 'https://www.google.com/maps'); ?>" target="_blank" rel="noopener noreferrer">Chercher sur Google Maps ↗</a>
    </div>
    <?php
}
