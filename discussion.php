<?php
namespace EventShare;

defined('ABSPATH') || exit;

const DISCUSSION_MAX_LENGTH = 700;
const DISCUSSION_PAGE_SIZE = 20;

add_action('init', static function () {
    if (get_option('es_discussion_schema') === '1') {
        return;
    }
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $name = table('discussion');
    $charset = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $name (
        id bigint unsigned NOT NULL AUTO_INCREMENT,
        trip_id bigint unsigned NOT NULL,
        user_id bigint unsigned NOT NULL,
        message text NOT NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY  (id),
        KEY trip_message (trip_id,id)
    ) ENGINE=InnoDB $charset;");
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name))) === $name) {
        update_option('es_discussion_schema', '1');
    }
}, 5);

function discussion_can_read($id) {
    return is_user_logged_in() && get_post_type($id) === 'eventshare_trip' && get_post_status($id) === 'publish';
}

function discussion_can_post($id, $state) {
    return discussion_can_read($id) && in_array($state['status'], ['open', 'full', 'closed', 'settled'], true)
        && (owner($id) || in_array(member($id, get_current_user_id()), discussion_response_statuses(), true));
}

function discussion_response_statuses() {
    return ['registered', 'present', 'waiting', 'interested', 'refused', 'cancelled', 'absent'];
}

function save_discussion_message($id, $state, $input) {
    global $wpdb;
    if (!discussion_can_post($id, $state)) {
        throw new \RuntimeException('Réponds à la sortie pour pouvoir publier dans la discussion.');
    }
    $input = is_string($input) ? normalize_textarea($input) : '';
    $message = trim(wp_strip_all_tags($input));
    if ($message === '' || textarea_length($input) > DISCUSSION_MAX_LENGTH) {
        throw new \RuntimeException('Saisis un message de 1 à ' . DISCUSSION_MAX_LENGTH . ' caractères.');
    }
    write($wpdb->insert(table('discussion'), [
        'trip_id' => $id,
        'user_id' => get_current_user_id(),
        'message' => $message,
        'created_at' => current_time('mysql', true),
    ]));
    return $message;
}

function render_trip_discussion($id, $state) {
    if (!discussion_can_read($id) || get_option('es_discussion_schema') !== '1') {
        return;
    }
    global $wpdb;
    $name = table('discussion');
    $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $name WHERE trip_id=%d", $id));
    $pages = max(1, (int) ceil($count / DISCUSSION_PAGE_SIZE));
    $page = min($pages, max(1, absint($_GET['discussion_page'] ?? 1)));
    $messages = $wpdb->get_results($wpdb->prepare(
        "SELECT user_id, message, created_at FROM $name WHERE trip_id=%d ORDER BY id DESC LIMIT %d OFFSET %d",
        $id, DISCUSSION_PAGE_SIZE, ($page - 1) * DISCUSSION_PAGE_SIZE
    ), ARRAY_A);
    $url = get_permalink($id);
    ?>
    <section class="es-card es-discussion" aria-labelledby="es-discussion">
        <h2 id="es-discussion">Discussion</h2>
        <?php if (!$messages): ?><p>Aucun message pour le moment.</p><?php endif; ?>
        <?php foreach (array_reverse($messages ?: []) as $message): ?>
            <article class="es-discussion-message">
                <header>
                    <strong><?php echo esc_html(get_the_author_meta('display_name', (int) $message['user_id']) ?: 'Ancien membre'); ?></strong>
                    <time datetime="<?php echo esc_attr(get_date_from_gmt($message['created_at'], DATE_W3C)); ?>">
                        <?php echo esc_html(wp_date('j F Y à H\hi', strtotime($message['created_at'] . ' UTC'))); ?>
                    </time>
                </header>
                <p><?php echo nl2br(make_clickable(esc_html($message['message'])), false); ?></p>
            </article>
        <?php endforeach; ?>
        <?php if ($pages > 1): ?>
            <nav class="es-inline" aria-label="Pages de discussion">
                <?php if ($page < $pages): ?><a href="<?php echo esc_url(add_query_arg('discussion_page', $page + 1, $url) . '#es-discussion'); ?>">Messages plus anciens</a><?php endif; ?>
                <?php if ($page > 1): ?><a href="<?php echo esc_url(add_query_arg('discussion_page', $page - 1, $url) . '#es-discussion'); ?>">Messages plus récents</a><?php endif; ?>
            </nav>
        <?php endif; ?>
        <?php if (discussion_can_post($id, $state)): ?>
            <form class="es-form es-discussion-form" data-return-to="es-discussion" data-clear-query="discussion_page">
                <?php action_fields('discussion_post'); ?>
                <?php render_counted_textarea('message', 'Ton message', '', DISCUSSION_MAX_LENGTH, 3, false, true); ?>
                <button class="es-button">Publier le message</button>
                <?php action_feedback(); ?>
            </form>
        <?php elseif (in_array($state['status'], ['archived', 'cancelled'], true)): ?>
            <p>La discussion reste accessible en lecture.</p>
        <?php else: ?>
            <p>Réponds à la sortie pour pouvoir publier dans la discussion.</p>
        <?php endif; ?>
    </section>
    <?php
}

add_action('deleted_post', static function ($id, $post) {
    if ($post->post_type === 'eventshare_trip' && get_option('es_discussion_schema') === '1') {
        global $wpdb;
        $wpdb->delete(table('discussion'), ['trip_id' => $id]);
    }
}, 10, 2);
