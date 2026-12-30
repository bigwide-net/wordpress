<?php

namespace BigWide;

defined('ABSPATH') || exit;

/** Comments → Mentions: the list of mentions.php. The list of posts gets a column with the reactions and shares. */

const MENTIONS_PAGE = 'bigwide-mentions';
const MENTIONS_PER_PAGE = 50;

function initMentionsPage(): void
{
    add_action('admin_menu', function () {
        if (!settings()['mentions'])
            return;
        $hook = add_comments_page(__('Mentions', 'bigwide'), __('Mentions', 'bigwide'), 'moderate_comments', MENTIONS_PAGE, __NAMESPACE__ . '\mentionsPage');
        if ($hook)
            add_action("load-$hook", __NAMESPACE__ . '\deleteMentions');
    });
    $s = settings();
    if (!$s['mentions'] && !$s['comments'])
        return;
    add_filter('manage_post_posts_columns', fn($columns) => $columns + ['bigwide' => __('Big Wide', 'bigwide')]);
    add_action('manage_post_posts_custom_column', fn($column, $id) => $column === 'bigwide' && print(esc_html(interactionsLine((int) $id))), 10, 2);
}

/** E.g. "👍 3 · 2 shares", or a dash. */
function interactionsLine(int $post): string
{
    $s = settings();
    $parts = [];
    foreach ($s['comments'] ? reactionCounts('post', $post) : [] as $emoji => $n)
        $parts[] = "$emoji $n";
    if ($s['mentions'] && $n = shareCount($post))
        /* translators: %d: a number */
        $parts[] = sprintf(_n('%d share', '%d shares', $n, 'bigwide'), $n);
    return implode(' · ', $parts) ?: '—';
}

function deleteMentions(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')
        return;
    if (!current_user_can('moderate_comments'))
        wp_die(esc_html__('Sorry, you are not allowed to moderate comments on this site.', 'bigwide'), 403);
    check_admin_referer(MENTIONS_PAGE);
    foreach (array_map('absint', (array) ($_POST['mentions'] ?? [])) as $id)
        if (($m = get_post($id)) && $m->post_type === MENTION_TYPE)
            deleteMention($m);
    wp_safe_redirect(admin_url('edit-comments.php?page=' . MENTIONS_PAGE));
    exit;
}

function mentionsPage(): void
{
    $page = max(1, absint($_GET['paged'] ?? 1));
    $q = new \WP_Query(['post_type' => MENTION_TYPE, 'post_status' => 'private', 'posts_per_page' => MENTIONS_PER_PAGE, 'paged' => $page]);
    echo '<div class="wrap"><h1>' . esc_html__('Mentions', 'bigwide') . '</h1><p>'
        . esc_html__('Posts on other sites that name this site, or answer, share or link to its posts. Only you see this list; feeds show how often a post was shared.', 'bigwide') . '</p>';
    if (!$q->posts) {
        echo '<p>' . esc_html__('There are none yet.', 'bigwide') . '</p></div>';
        return;
    }
    echo '<form method="post">';
    wp_nonce_field(MENTIONS_PAGE);
    echo '<table class="widefat striped"><thead><tr><td class="check-column"><input type="checkbox" aria-label="' . esc_attr__('Select all', 'bigwide') . '"></td><th scope="col">' . esc_html__('Mention', 'bigwide') . '</th><th scope="col">' . esc_html__('Date', 'bigwide') . '</th></tr></thead><tbody>';
    foreach ($q->posts as $m) {
        $data = mentionData($m->ID) + ['kind' => '', 'url' => '', 'author' => '', 'host' => '', 'account' => ''];
        $about = $m->post_parent ? get_post($m->post_parent) : null;
        $line = mentionLine($data, $about);
        /* translators: %s: who did what */
        echo '<tr><th scope="row" class="check-column"><input type="checkbox" name="mentions[]" value="' . (int) $m->ID . '" aria-label="' . esc_attr(sprintf(__('Select “%s”', 'bigwide'), $line)) . '"></th><td><strong>'
            . esc_html($line) . '</strong><br>' . ($m->post_title !== '' ? esc_html($m->post_title) . ': ' : '') . wp_kses($m->post_content, [])
            . '<br><a href="' . esc_url($data['url']) . '" rel="nofollow ugc noreferrer">' . esc_html__('Open the post', 'bigwide') . '</a>'
            . ($about ? ' | <a href="' . esc_url(get_permalink($about)) . '">' . esc_html__('Your post', 'bigwide') . '</a>' : '')
            . '</td><td>' . esc_html(get_the_date('', $m) . ' ' . get_the_time('', $m)) . '</td></tr>';
    }
    echo '</tbody></table><p><button class="button">' . esc_html__('Delete selected', 'bigwide') . '</button></p></form>';
    echo wp_kses_post((string) paginate_links(['base' => add_query_arg('paged', '%#%'), 'format' => '', 'current' => $page, 'total' => $q->max_num_pages])) . '</div>';
}
