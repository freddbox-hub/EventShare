<?php
namespace EventShare;

defined('ABSPATH') || exit;

function sanitize_mail_appearance($input) {
    $input = is_array($input) ? $input : [];
    $read = static fn($key) => is_string($input[$key] ?? null) ? $input[$key] : '';
    return [
        'logo' => esc_url_raw($read('logo'), ['https', 'http']),
        'color' => sanitize_hex_color($read('color')) ?: '#1c594a',
        'publication_subject' => sanitize_text_field($read('publication_subject')),
        'publication_heading' => sanitize_text_field($read('publication_heading')),
        'publication_intro' => sanitize_textarea_field($read('publication_intro')),
    ];
}

/** The content fragment is built by EventShare from escaped text and URLs. */
function render_notification_email($content, $appearance, $button_url, $button_label) {
    $color = $appearance['color'];
    $on_color = appearance_contrast($color, '#ffffff') >= 4.5 ? '#ffffff' : '#000000';
    $name = get_bloginfo('name');
    $calendar_url = calendar_page_url();
    $profile_url = $calendar_url ? add_query_arg('profil', '1', $calendar_url) . '#es-profile-mail' : '';
    ob_start();
    ?>
    <div style="max-width:580px;margin:0 auto;padding:24px;color:#172321;font-family:Arial,sans-serif;line-height:1.55;border-top:4px solid <?php echo esc_attr($color); ?>">
        <?php if ($appearance['logo']): ?>
            <img src="<?php echo esc_url($appearance['logo']); ?>" alt="<?php echo esc_attr($name); ?>" width="120" style="display:block;width:120px;max-width:100%;height:auto;margin-bottom:12px">
        <?php endif; ?>
        <p style="font-weight:bold;margin:0 0 16px"><?php echo esc_html($name); ?></p>
        <?php echo wp_kses_post($content); ?>
        <?php if ($button_url): ?>
            <p style="margin:22px 0"><a href="<?php echo esc_url($button_url); ?>" style="display:inline-block;padding:10px 16px;border-radius:5px;text-decoration:none;background-color:<?php echo esc_attr($color); ?>;color:<?php echo esc_attr($on_color); ?>"><?php echo esc_html($button_label); ?></a></p>
        <?php endif; ?>
        <?php if ($profile_url): ?>
            <p style="border-top:1px solid #d5dad9;padding-top:12px;font-size:13px"><a href="<?php echo esc_url($profile_url); ?>"><?php esc_html_e('Gérer mes préférences d’e-mail dans Mon profil', 'eventshare'); ?></a></p>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

function publication_text($template, $id) {
    $title = $id ? get_the_title($id) : __('Stage de percussions (exemple)', 'eventshare');
    return strtr($template, ['{titre}' => html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        '{site}' => get_bloginfo('name')]);
}

function publication_subject($appearance, $id = 0) {
    $template = $appearance['publication_subject'] ?: __('Nouvelle sortie — {titre}', 'eventshare');
    return sanitize_text_field(publication_text($template, $id));
}

function publication_email($appearance, $id = 0) {
    $title = publication_text($appearance['publication_heading'] ?: '{titre}', $id);
    $organizer = $id ? get_the_author_meta('display_name', (int) get_post_field('post_author', $id)) : __('L’équipe du club', 'eventshare');
    $place = $id ? get_post_meta($id, '_es_meeting_place', true) : __('Salle de répétition', 'eventshare');
    $time = $id ? get_post_meta($id, '_es_meeting_time', true) : '14:00';
    [$start, $end] = $id ? trip_date_span($id) : [current_datetime()->modify('+7 days'), null];
    $fee = $id ? (fixed_fee_enabled() ? (int) get_post_meta($id, '_es_fixed_fee', true) : 0) : 3000;
    $intro = $appearance['publication_intro'] ?: __('Une nouvelle sortie a été publiée sur le calendrier.', 'eventshare');
    $when = trip_date_label($start, $end);
    if ($start && meeting_time_valid($time)) {
        $when .= ' · ' . str_replace(':', 'h', $time);
    }

    ob_start();
    ?>
    <h1 style="font-size:24px;margin:0 0 12px"><?php echo esc_html($title); ?></h1>
    <p><?php echo nl2br(esc_html(publication_text($intro, $id))); ?></p>
    <ul>
        <li><strong><?php esc_html_e('Date', 'eventshare'); ?></strong> · <?php echo esc_html($when); ?></li>
        <?php if ($place): ?><li><strong><?php esc_html_e('Lieu', 'eventshare'); ?></strong> · <?php echo esc_html($place); ?></li><?php endif; ?>
        <?php if ($organizer): ?><li><strong><?php esc_html_e('Organisé par', 'eventshare'); ?></strong> · <?php echo esc_html($organizer); ?></li><?php endif; ?>
        <?php if ($fee > 0): ?><li><strong><?php esc_html_e('Participation fixe', 'eventshare'); ?></strong> · <?php
            /* translators: %s: price per person in euros. */
            printf(esc_html__('%s € par personne', 'eventshare'), esc_html(number_format_i18n($fee / 100, 2)));
        ?></li><?php endif; ?>
    </ul>
    <?php
    return render_notification_email(ob_get_clean(), $appearance, $id ? get_permalink($id) : (calendar_page_url() ?: home_url('/')),
        $id ? (registration_mode($id) === 'info' ? __('Voir l’événement', 'eventshare') : __('Voir la sortie et s’inscrire', 'eventshare')) : __('Voir le calendrier', 'eventshare'));
}

function send_publication_email_preview() {
    $settings = eventshare_options();
    return deliver_eventshare_mail(get_option('admin_email'), 'Aperçu · ' . publication_subject($settings['mail_appearance']),
        publication_email($settings['mail_appearance']), true, true);
}

add_action('admin_post_es_publication_mail_preview', function () {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Accès réservé à l’administration.', 'eventshare'), '', ['response' => 403]);
    }
    check_admin_referer('es_publication_mail_preview');
    $url = admin_url('edit.php?post_type=eventshare_trip&page=eventshare-options&tab=eventshare-mail');
    wp_safe_redirect(add_query_arg('es_mail_preview', send_publication_email_preview() ? 'sent' : 'error', $url) . '#es-mail-appearance', 303);
    exit;
});
