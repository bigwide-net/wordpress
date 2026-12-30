<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * Receives mentions (Mentions), and shares, quotes and links (Sharing and Linking): posts on other sites that name the
 * site's handle, or that answer, share or link to one of its posts. Classic webmentions to a post's page arrive here,
 * too. They are never published. Each is a post of the private type `bigwide_mention`, listed under Comments → Mentions
 * (admin/mentions.php), with the site's post it is about as its parent, and the metadata `bigwide_mention`: ['kind',
 * 'source', 'url', 'author', 'host' (of the source), 'account' (if it was verified)]. Feeds show only how many posts
 * share, quote or link to a post, which is counted in the post's `_bigwide_shares`.
 */

const MENTION_TYPE = 'bigwide_mention';
const SHARE_KINDS = ['share', 'quote', 'link'];
const SHARES_META = '_bigwide_shares';

function initMentions(): void
{
    add_action('init', fn() => register_post_type(MENTION_TYPE, ['public' => false, 'rewrite' => false, 'query_var' => false, 'can_export' => false, 'supports' => ['title']]));
    add_filter('host_meta', __NAMESPACE__ . '\addMentionLink', 21);
    add_action('rss2_head', __NAMESPACE__ . '\printMentionLink');
    add_action('rss2_item', __NAMESPACE__ . '\printShares');
    add_action('wp_head', __NAMESPACE__ . '\printWebmentionLink');
    add_action('deleted_post', __NAMESPACE__ . '\forgetMentions');
}

// ---- Announcing ----

/** In host-meta.json, which belongs to the domain. */
function addMentionLink(mixed $doc): mixed
{
    $s = settings();
    if (is_array($doc) && $s['mentions'] && $s['profile'] && handle() !== '')
        $doc['links'][] = ['rel' => MENTION_REL, 'href' => endpoint('mention')];
    return $doc;
}

function printMentionLink(): void
{
    if (settings()['mentions'] && !is_comment_feed())
        echo '<atom:link rel="' . MENTION_REL . '" href="' . xml(endpoint('mention')) . "\"/>\n\t";
}

/** For blogs that only know the page they link to, unless the plugin "Webmention" takes them. */
function printWebmentionLink(): void
{
    if (settings()['mentions'] && is_singular() && isPublic(get_queried_object()) && !webmentionPluginActive())
        echo '<link rel="webmention" href="' . esc_url(endpoint('mention')) . "\">\n";
}

function webmentionPluginActive(): bool
{
    return defined('WEBMENTION_VERSION');
}

function printShares(): void
{
    $n = settings()['mentions'] ? shareCount(get_the_ID()) : 0;
    if ($n)
        echo "<rm:shares count=\"$n\"/>\n";
}

function shareCount(int $post): int
{
    return (int) get_post_meta($post, SHARES_META, true);
}

// ---- Receiving ----

/** Whether a target is the site itself, as in mentions by name. */
function isSiteTarget(string $target): bool
{
    return handle() !== '' && in_array($target, ['https://' . ownHost() . '/', home_url('/')], true);
}

/** The public post that an address in a feed, or the address of a page, names. */
function mentionedPost(string $target): ?\WP_Post
{
    $t = findTarget($target);
    if ($t)
        return $t['comment'] ? null : $t['post'];
    $id = sitePath($target) === null ? 0 : url_to_postid($target);
    $post = $id ? get_post($id) : null;
    return $post && isPublic($post) ? $post : null;
}

/** Takes a webmention for a mention (Mentions "Response"). Only the site and its posts can be mentioned here, which needs no fetching to see. */
function mentionEndpoint(string $source, string $target, array $in): never
{
    if (isset($in['via']))
        refuse(403, 'sender_not_allowed', 'This site takes no forwarded mentions.');
    $post = isSiteTarget($target) ? null : mentionedPost($target);
    if (!$post && !isSiteTarget($target))
        refuse(400, 'invalid_request', 'target must be the root of this site, or a post in its feeds.');
    checkRoom($key = mentionKey($source, $post), urlHost($source));
    enqueue($key, ['kind' => 'mention', 'source' => $source, 'target' => $target], urlHost($source));
    answer(202, ['message' => 'Accepted. The mention is checked shortly.'], [], true);
}

/** One per source and post, through whichever feed; also the post_name of the stored mention. */
function mentionKey(string $source, ?\WP_Post $post): string
{
    return 'm-' . substr(hash('sha256', $source . "\n" . ($post->ID ?? 0)), 0, 24);
}

function findMention(string $key): ?\WP_Post
{
    return get_posts(['post_type' => MENTION_TYPE, 'name' => $key, 'post_status' => 'private', 'numberposts' => 1])[0] ?? null;
}

/**
 * How a post on another site refers to one of ours, or null: `share`, `quote` or `link` by the card around the link
 * (Sharing and Linking "Receiving"), or `reply`. In an HTML page, the classes of microformats count without a card.
 */
function mentionKind(array $item, bool $page, \WP_Post $post): ?string
{
    $isPost = fn(string $url) => $url !== '' && mentionedPost($url)?->ID === $post->ID;
    $found = $item['inReplyTo'] !== null && $isPost($item['inReplyTo']) ? ['reply' => true] : [];
    $body = $item['html'] === null ? null : htmlBody($item['html']);
    foreach ($body ? $body->getElementsByTagName('a') : [] as $a) {
        $href = trim($a->getAttribute('href'));
        $toItem = $isPost(trim($a->getAttribute('data-feed-href')));
        if (!$toItem && !$isPost($page && $href !== '' ? resolveUrl($item['url'], $href) : $href))
            continue;
        $kind = $toItem ? 'item' : 'link';
        if ($page && in_array('in-reply-to', preg_split('/\s+/', strtolower($a->getAttribute('rel'))), true))
            $kind = 'reply';
        for ($e = $a; $e instanceof \DOMElement; $e = $e->parentNode) {
            $c = classes($e);
            $card = in_array('sharing-card', $c, true) && in_array('h-cite', $c, true);
            $of = !$card && !$page ? null : (in_array('u-repost-of', $c, true) ? 'share' : (in_array('u-quotation-of', $c, true) ? 'quote' : ($page && in_array('u-in-reply-to', $c, true) ? 'reply' : null)));
            $kind = $of ?? $kind;
            // The nearest card decides.
            if ($card || $of)
                break;
        }
        $found[$kind] = true;
    }
    // A link to the feed's item says more than inReplyTo; an ordinary link in a reply is just part of it.
    foreach (['share' => 'share', 'quote' => 'quote', 'item' => 'link', 'reply' => 'reply', 'link' => 'link'] as $k => $kind)
        if (isset($found[$k]))
            return $kind;
    return null;
}

/** Verifies a mention and stores or updates it, or removes it if it no longer holds. */
function processMention(array $job): void
{
    ['source' => $source, 'target' => $target] = $job;
    $post = isSiteTarget($target) ? null : mentionedPost($target);
    if (!$post && !isSiteTarget($target))
        return;
    $key = mentionKey($source, $post);
    $old = findMention($key);
    try {
        $found = findItem($source);
        $gone = !$found['item'] && $found['complete'];
    } catch (FetchError $e) {
        // Any other error changes nothing: the site may be down.
        $gone = in_array($e->status, [404, 410], true);
        $found = null;
    }
    $item = $found['item'] ?? null;
    if (!$item) {
        if ($gone && $old)
            deleteMention($old);
        return;
    }
    $text = $item['html'] !== null ? visibleText($item['html'], true) : visible($item['text'] ?? $item['markdown'] ?? '');
    $kind = $post ? mentionKind($item, $found['feed']['page'], $post) : (in_array(ownHost(), handles("{$item['title']} $text"), true) ? 'mention' : null);
    $host = urlHost($found['feed']['url']);
    if (!$kind || $host === '' || wp_check_comment_disallowed_list((string) $item['author'], '', "https://$host/", $text, '', '')) {
        if ($old)
            deleteMention($old);
        return;
    }
    // An account is the author's if it is the source's own domain, or if a server of submissions has checked it (Mentions "Delivering").
    $account = accountHost($item['account'] ?? ($found['feed']['submissions'] ? null : $found['feed']['account']));
    $url = cleanUrl($item['url'] ?? '') ?: cleanUrl($source);
    $data = ['kind' => $kind, 'source' => $source, 'url' => $url, 'author' => cleanLine(str_replace('@', '', visible((string) $item['author'])), 100), 'host' => $host,
        'account' => $account !== '' && ($account === $host || $found['feed']['submissions']) ? $account : ''];
    $fit = fn(string $s, string $column) => fitColumn($s, $GLOBALS['wpdb']->posts, $column);
    $id = wp_insert_post(wp_slash(['ID' => $old->ID ?? 0, 'post_type' => MENTION_TYPE, 'post_status' => 'private', 'post_name' => $key, 'post_parent' => $post->ID ?? 0, 'post_author' => 0,
        'post_title' => $fit(cleanLine(visible((string) $item['title']), 200), 'post_title'), 'post_content' => $fit(esc_html(wp_html_excerpt($text, 500, '…')), 'post_content')]
        + ($old ? ['post_date' => $old->post_date, 'post_date_gmt' => $old->post_date_gmt] : [])), true);
    if (is_wp_error($id))
        throw new \RuntimeException($id->get_error_message());
    update_post_meta($id, 'bigwide_mention', wp_slash(packData($data)));
    if ($post)
        countShares($post->ID);
    if (!$old && settings()['mention_email'])
        mailMention($data, $post, $text);
}

function mentionData(int $id): array
{
    return unpackData(get_post_meta($id, 'bigwide_mention', true));
}

/** Counts a post's shares, quotes and links again. */
function countShares(int $post): void
{
    $kinds = array_map(fn($id) => mentionData($id)['kind'] ?? '',
        get_posts(['post_type' => MENTION_TYPE, 'post_status' => 'private', 'post_parent' => $post, 'numberposts' => -1, 'fields' => 'ids']));
    $n = count(array_intersect($kinds, SHARE_KINDS));
    if ($n === shareCount($post))
        return;
    $n ? update_post_meta($post, SHARES_META, $n) : delete_post_meta($post, SHARES_META);
    touchFeeds();
}

function deleteMention(\WP_Post $m): void
{
    wp_delete_post($m->ID, true);
    if ($m->post_parent)
        countShares($m->post_parent);
}

/** Removes the mentions of a post that is deleted. */
function forgetMentions(int $post): void
{
    if (get_post_type($post) !== MENTION_TYPE)
        foreach (get_posts(['post_type' => MENTION_TYPE, 'post_status' => 'private', 'post_parent' => $post, 'numberposts' => -1]) as $m)
            wp_delete_post($m->ID, true);
}

/** Who mentioned the site: the name, and the domain that is known for sure. */
function mentionAuthor(array $data): string
{
    $domain = $data['account'] !== '' ? "@{$data['account']}" : $data['host'];
    return $data['author'] !== '' ? "{$data['author']} ($domain)" : $domain;
}

/** One line about a mention, as plain text. */
function mentionLine(array $data, ?\WP_Post $post): string
{
    $title = $post ? plainText(get_the_title($post)) ?: get_permalink($post) : '';
    return sprintf(match ($data['kind']) {
        /* translators: 1: who, 2: the title of a post */
        'share' => __('%1$s shared “%2$s”', 'bigwide'),
        /* translators: 1: who, 2: the title of a post */
        'quote' => __('%1$s quoted “%2$s”', 'bigwide'),
        /* translators: 1: who, 2: the title of a post */
        'link' => __('%1$s linked to “%2$s”', 'bigwide'),
        /* translators: 1: who, 2: the title of a post */
        'reply' => __('%1$s answered “%2$s”', 'bigwide'),
        /* translators: 1: who, 2: the handle of the site */
        default => __('%1$s mentioned %2$s', 'bigwide'),
    }, mentionAuthor($data), $post ? $title : handle());
}

function mailMention(array $data, ?\WP_Post $post, string $text): void
{
    $line = mentionLine($data, $post);
    wp_mail(get_option('admin_email'), '[' . plainText(get_option('blogname')) . "] $line", "$line:\n{$data['url']}\n\n" . wp_html_excerpt($text, 500, '…') . "\n\n"
        /* translators: %s: a URL */
        . sprintf(__('All mentions: %s', 'bigwide'), admin_url('edit-comments.php?page=bigwide-mentions')) . "\n");
}
