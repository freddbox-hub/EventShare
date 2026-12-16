<?php
namespace EventShare;

defined('ABSPATH') || exit;

function appearance_modes() {
    return ['friendly' => 'Fiche conviviale', 'theme' => 'Couleurs du thème WordPress', 'custom' => 'Palette personnalisée'];
}

function appearance_hex($value, $fallback) {
    $color = is_string($value) ? sanitize_hex_color($value) : '';
    if (!$color) {
        return $fallback;
    }
    if (strlen($color) === 4) {
        $color = '#' . $color[1] . $color[1] . $color[2] . $color[2] . $color[3] . $color[3];
    }
    return strtolower($color);
}

function appearance_luminance($color) {
    $channels = array_map(static function ($part) {
        $value = hexdec($part) / 255;
        return $value <= 0.04045 ? $value / 12.92 : pow(($value + 0.055) / 1.055, 2.4);
    }, str_split(substr($color, 1), 2));
    return $channels[0] * 0.2126 + $channels[1] * 0.7152 + $channels[2] * 0.0722;
}

function appearance_contrast($first, $second) {
    $a = appearance_luminance($first);
    $b = appearance_luminance($second);
    return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
}

function appearance_text($background) {
    return appearance_contrast($background, '#000000') >= appearance_contrast($background, '#ffffff') ? '#000000' : '#ffffff';
}

function appearance_tokens($settings) {
    $accent = '#1c594a';
    $surface = '#f8faf2';
    if ($settings['appearance_mode'] === 'custom') {
        $accent = appearance_hex($settings['appearance_accent'], $accent);
        $surface = appearance_hex($settings['appearance_surface'], $surface);
    } elseif ($settings['appearance_mode'] === 'theme') {
        $styles = wp_get_global_styles([], ['transforms' => ['resolve-variables']]);
        $surface = appearance_hex($styles['color']['background'] ?? null, $surface);
        $accent = appearance_hex($styles['elements']['button']['color']['background'] ?? null,
            appearance_hex($styles['elements']['link']['color']['text'] ?? null, $accent));
    }

    $base_ink = appearance_text($surface);
    $panel = $base_ink === '#000000' ? '#ffffff' : '#151d1a';
    $preferred_ink = $base_ink === '#000000' ? '#172f2b' : '#edf6f1';
    $ink = appearance_contrast($preferred_ink, $surface) >= 4.5 ? $preferred_ink : $base_ink;
    $muted = $base_ink === '#000000' && appearance_contrast('#526761', $surface) >= 4.5 ? '#526761' : $ink;
    $link = min(appearance_contrast($accent, $surface), appearance_contrast($accent, $panel)) >= 4.5 ? $accent : $ink;

    $secondary = $settings['appearance_mode'] === 'custom' ? appearance_hex($settings['appearance_secondary'] ?? null, '') : '';
    $calendar = $settings['appearance_mode'] === 'custom' ? appearance_hex($settings['appearance_calendar'] ?? null, $panel) : $panel;
    return [
        '--es-secondary' => $secondary ?: 'color-mix(in srgb, ' . $accent . ' 10%, ' . $surface . ')',
        '--es-on-secondary' => $secondary ? appearance_text($secondary) : $ink,
        '--es-calendar-background' => $calendar,
        '--es-calendar-ink' => appearance_text($calendar),
        '--es-accent' => $accent,
        '--es-on-accent' => appearance_text($accent),
        '--es-accent-ink' => $link,
        '--es-surface' => $surface,
        '--es-panel' => $panel,
        '--es-ink' => $ink,
        '--es-muted' => $muted,
        '--es-line' => 'color-mix(in srgb, ' . $ink . ' 18%, ' . $panel . ')',
        '--es-soft' => 'color-mix(in srgb, ' . $ink . ' 6%, ' . $panel . ')',
    ];
}

function enqueue_appearance_colors($handle) {
    $css = '';
    foreach (appearance_tokens(eventshare_options()) as $property => $value) {
        $css .= $property . ':' . $value . ';';
    }
    wp_add_inline_style($handle, '.es-trip,.es-calendar{' . $css . '}');
}
