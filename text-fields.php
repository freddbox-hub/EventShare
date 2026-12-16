<?php
namespace EventShare;

defined('ABSPATH') || exit;

const TRIP_DESCRIPTION_LIMIT = 1500;

function normalize_textarea($value) {
    return str_replace(["\r\n", "\r"], "\n", wp_check_invalid_utf8($value));
}

function textarea_length($value) {
    return preg_match_all('/./us', normalize_textarea($value));
}

function render_counted_textarea($name, $label, $value, $limit, $rows, $allow_unchanged = false, $required = false) {
    $id = wp_unique_id('es-text-');
    wp_enqueue_script('eventshare-text-counter', plugins_url('text-counter.js', __FILE__), [], '1.0', true);
    ?>
    <label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?>
        <textarea id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" rows="<?php echo esc_attr($rows); ?>"
            data-es-text-limit="<?php echo esc_attr($limit); ?>" aria-describedby="<?php echo esc_attr($id . '-count'); ?>"
            <?php if ($allow_unchanged): ?>data-es-allow-unchanged<?php endif; ?><?php if ($required): ?> required<?php endif; ?>><?php echo esc_textarea($value); ?></textarea>
        <small id="<?php echo esc_attr($id . '-count'); ?>"><?php printf(esc_html__('%1$s / %2$s caractères', 'eventshare'), esc_html(textarea_length($value)), esc_html($limit)); ?></small>
    </label>
    <?php
}
