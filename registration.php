<?php
namespace EventShare;
defined('ABSPATH') || exit;

const REGISTRATION_MODES = [
    'internal' => 'Inscription interne',
    'external' => 'Inscription externe',
    'info' => 'Événement informatif',
];

function registration_fields($id) {
    $data = get_post_meta($id, '_es_registration', true);
    return is_array($data) ? $data : [];
}

function registration_mode($id) {
    return registration_fields($id)['registration'] ?? 'internal';
}

function registration_url_valid($url) {
    return preg_match('~^https?://~i', $url) && filter_var($url, FILTER_VALIDATE_URL)
        && !isset(wp_parse_url($url)['user']) && esc_url_raw($url, ['http', 'https']) === $url;
}

function prepare_registration(&$fields, $id = 0) {
    $mode = $fields['registration'] ?: ($id ? registration_mode($id) : 'internal');
    $fields['registration'] = $mode;
    if (!isset(REGISTRATION_MODES[$mode])) {
        return 'Choisis un mode d’inscription valide.';
    }
    if ($mode === 'external' && !registration_url_valid($fields['external_url'])) {
        return 'Indique une adresse complète commençant par https:// ou http://.';
    }
    if ($id && $mode !== registration_mode($id)) {
        foreach (['participants', 'guests', 'vehicles', 'expenses', 'settlements', 'transfers'] as $table) {
            $records = rows($table, $id);
            if ($table === 'participants' && is_array($records)) {
                $records = array_filter($records, static fn($person) => $person['status'] !== 'cancelled');
            }
            if ($records !== [] || !empty($GLOBALS['wpdb']->last_error)) {
                return 'Mode verrouillé pour préserver les réponses, invités, véhicules et opérations existants. Crée un autre événement si nécessaire.';
            }
        }
        if (fixed_fee_payments($id)) {
            return 'Mode verrouillé pour préserver les règlements.';
        }
    }
    if ($mode !== 'internal') {
        foreach (['capacity', 'guest_booking', 'share_expenses', 'fixed_fee_active', 'auto_join'] as $key) {
            $fields[$key] = '';
        }
        $fields['fixed_fee_present'] = '1';
        $fields['mode'] = 'manual';
    }
    return '';
}

function registration_data($fields) {
    return array_intersect_key($fields, array_flip($fields['registration'] === 'external'
        ? ['registration', 'external_url', 'external_label'] : ['registration']));
}

function registration_controls($fields, $create) {
    $mode = $fields['registration'] ?: 'internal';
    ?>
    <fieldset data-es-registration>
        <legend>Inscription</legend>
        <label>Mode d’inscription
            <select name="es_registration">
                <?php foreach (REGISTRATION_MODES as $key => $title): ?>
                    <option value="<?php echo esc_attr($key); ?>" <?php selected($mode, $key); ?>><?php echo esc_html($title); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <small>En interne, EventShare gère les réponses. En externe, le bouton ouvre la billetterie. Un événement informatif ne prend aucune inscription.</small>
        <div data-es-external>
            <label>Adresse du lien d’inscription <input type="url" name="es_external_url" placeholder="https://" value="<?php echo esc_attr($fields['external_url']); ?>"></label>
            <label>Libellé du bouton <input name="es_external_label" placeholder="S’inscrire" value="<?php echo esc_attr($fields['external_label']); ?>"></label>
        </div>
        <?php if ($create): ?>
            <label class="es-option-check" data-es-auto><input type="checkbox" name="es_auto_join" value="1" <?php checked(isset($_POST['es_registration']) ? $fields['auto_join'] === '1' : eventshare_options()['auto_join_default']); ?>> M’inscrire automatiquement en tant que participant</label>
            <small data-es-auto>Tu gardes la gestion de la sortie même sans participer.</small>
        <?php endif; ?>
    </fieldset>
    <?php
}

function registration_link($id) {
    $data = registration_fields($id);
    if (registration_mode($id) === 'external' && registration_url_valid($data['external_url'] ?? '')) {
        printf('<p class="es-ticket"><a class="es-button" href="%s">%s</a></p>',
            esc_url($data['external_url'], ['http', 'https']), esc_html($data['external_label'] ?: 'S’inscrire'));
    }
}

function description_storage($text) {
    return wp_encode_emoji(esc_html(trim(wp_strip_all_tags($text))));
}

function formatted_description($content) {
    $content = preg_replace_callback('~(!?)\[([^\]\r\n<>]+)\]\((https?://[^\s<>]+?)\)~i', static function ($match) {
        $url = html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return registration_url_valid($url)
            ? '<a ' . ($match[1] ? 'class="es-button" ' : '') . 'href="' . esc_url($url) . '">' . esc_html($match[2]) . '</a>' : $match[0];
    }, $content);
    $parts = wp_html_split($content);
    foreach ($parts as &$part) {
        if (!str_starts_with($part, '<')) {
            foreach (['**' => 'strong', '__' => 'u', '~~' => 'em'] as $marker => $tag) {
                $m = preg_quote($marker, '~');
                $part = preg_replace("~$m([^\r\n]+?)$m~u", "<$tag>$1</$tag>", $part);
            }
        }
    }
    return wp_kses_post(make_clickable(implode('', $parts)));
}
