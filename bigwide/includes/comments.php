<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * Comments from other domains (Feed Submissions). The author publishes a comment in a feed on their own domain and sends
 * a webmention; the plugin fetches it, checks it (commenthtml.php), and makes an ordinary WordPress comment of it, with
 * WordPress's own rules for moderation, notifications and threads. Every post and comment has a feed of its direct
 * replies, with the comments written on the website, too.
 *
 * Metadata of such a comment: `bigwide_id` (its id in feeds and on its status page, made from the source), `bigwide_account`
 * (the author's domain, which was verified), `bigwide_notify` ("no" if the author doesn't want to hear of replies), and
 * `bigwide_data` (packData()): ['source', 'hash' (of the submitted version), 'saved' (of the stored content), 'markdown'].
 */

/** The rules for comments that the feeds announce; those of WordPress's settings are in commentPolicy(). */
const COMMENT_POLICY = ['title' => 'none', 'minLength' => 2, 'maxLength' => 5000, 'allowStyle' => true, 'allowLinks' => true, 'urlAutoLinking' => true, 'allowCode' => true,
    'allowQuote' => true, 'allowLists' => true, 'allowImages' => false, 'allowTables' => false, 'allowHeadlines' => false, 'requireSocialSpec' => true, 'allowEdit' => true, 'allowDelete' => true,
    'commentLimit' => 1000];
/** A comment keeps its own date if it is at most this far from its submission. */
const DATE_SLACK = 30 * MINUTE_IN_SECONDS;

function initComments(): void
{
    add_action('rss2_head', __NAMESPACE__ . '\printSubmissions');
    add_action('rss2_item', __NAMESPACE__ . '\printInteractions');
    add_action('wp_update_comment_count', fn($id, $new, $old) => $new == $old || touchFeeds(), 10, 3);
    add_filter('get_comment_author', __NAMESPACE__ . '\authorWithHandle', 10, 3);
}

function commentPolicy(): array
{
    return COMMENT_POLICY + ['maxDepth' => get_option('thread_comments') ? max(1, (int) get_option('thread_comments_depth')) : 1];
}

/** The site shows a name with the domain that was verified: anybody can call themselves anything. */
function authorWithHandle(string $author, mixed $id, mixed $comment = null): string
{
    $host = $comment instanceof \WP_Comment ? (string) get_comment_meta($comment->comment_ID, 'bigwide_account', true) : '';
    return $host === '' ? $author : ($author === $host ? "@$host" : "$author (@$host)");
}

// ---- Addresses ----

function isPublic(\WP_Post $post): bool
{
    return is_post_publicly_viewable($post) && $post->post_password === '';
}

/** The feed of the direct replies to a post, or to a comment on it. */
function commentFeedUrl(int $post, int $comment = 0): string
{
    return endpoint('comments', ['post' => $post] + ($comment ? ['comment' => $comment] : []));
}

/** A post's guid as feeds show it. */
function postGuid(\WP_Post $post): string
{
    return html_entity_decode(get_the_guid($post), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function commentGuid(\WP_Comment $c): string
{
    return get_comment_meta($c->comment_ID, 'bigwide_id', true) ?: postGuid(get_post($c->comment_post_ID)) . "#comment-$c->comment_ID";
}

function commentAddress(\WP_Comment $c): string
{
    return itemAddress(commentFeedUrl((int) $c->comment_post_ID, (int) $c->comment_parent), commentGuid($c));
}

/** The feed that has a post: the main one, or that of its type. */
function postFeed(\WP_Post $post): array
{
    return ($post->post_type === 'post' ? null : localFeed("type:$post->post_type")) ?? localFeed('main');
}

function commentById(string $id, string $status = 'any'): ?\WP_Comment
{
    return get_comments(['meta_key' => 'bigwide_id', 'meta_value' => $id, 'status' => $status, 'number' => 1])[0] ?? null;
}

function postByGuid(string $guid): ?\WP_Post
{
    global $wpdb;
    // Nearly every guid ends with the id; the column has no index.
    if (preg_match('/[?&]p=(\d+)$/', $guid, $m) && ($post = get_post((int) $m[1])) && postGuid($post) === $guid)
        return $post;
    $id = $wpdb->get_var($wpdb->prepare("SELECT ID FROM $wpdb->posts WHERE guid IN (%s, %s, %s) AND post_status <> 'inherit' LIMIT 1", $guid, str_replace('&', '&#038;', $guid), str_replace('&', '&amp;', $guid)));
    return $id ? get_post((int) $id) : null;
}

/** The part of a URL after the site's address, or null if it is somewhere else. */
function sitePath(string $url): ?string
{
    $home = preg_replace('#^https?:#i', '', home_url('/'));
    $url = preg_replace('#^https?:#i', '', $url);
    return strncasecmp("$url/", $home, strlen($home)) ? null : substr($url, strlen($home));
}

/** What the address of an item in one of the site's feeds names: ['post', 'comment' (null for the post itself)], or null. */
function findTarget(string $ref): ?array
{
    [$url, $id] = splitRef($ref);
    $path = sitePath($url);
    if ($path === null || $id === null || !preg_match('#(^|/)feed(/|\?|$)|[?&]feed=|[?&]bigwide=comments(&|$)#', $path))
        return null;
    $comment = preg_match('/^s-[0-9a-f]{24}$/D', $id) ? commentById($id, 'approve') : (preg_match('/#comment-(\d+)$/D', $id, $m) ? get_comment((int) $m[1]) : null);
    $post = $comment ? get_post($comment->comment_post_ID) : postByGuid($id);
    if (!$post || !isPublic($post) || $comment && ($comment->comment_approved !== '1' || !in_array($comment->comment_type, ['', 'comment'], true) || commentGuid($comment) !== $id))
        return null;
    return ['post' => $post, 'comment' => $comment];
}

/** Do two addresses name the same post or comment, also through different feeds? */
function sameTarget(string $a, string $b): bool
{
    if (splitRef($a) === splitRef($b))
        return true;
    $key = fn(?array $t) => $t ? [$t['post']->ID, $t['comment']?->comment_ID] : null;
    return ($t = $key(findTarget($a))) && $t === $key(findTarget($b));
}

/** The depth that a reply to a comment would have; a comment on the post has 1. */
function replyDepth(?\WP_Comment $c): int
{
    for ($depth = 1; $c && $depth < 100; $depth++)
        $c = $c->comment_parent ? get_comment($c->comment_parent) : null;
    return $depth;
}

// ---- Submitting ----

/** Remembers how a submission ended, for its status page. What became a comment needs none: serveStatus() looks it up. */
function setStatus(string $id, ?array $status, int $keep = HOUR_IN_SECONDS): void
{
    $status ? set_transient("bigwide_status_$id", packData($status), $keep) : delete_transient("bigwide_status_$id");
}

function failed(string $id, string $code, string $text): void
{
    setStatus($id, ['status' => 'failure', 'code' => $code, 'text' => $text]);
}

/** Takes a webmention for a comment or reaction (Feed Submissions "Response and status"). */
function submitEndpoint(string $source, string $target): never
{
    $t = findTarget($target);
    if (!$t)
        refuse(400, 'target-gone', 'target is not a post or comment in a feed of this site.');
    if (!comments_open($t['post']))
        refuse(400, 'comments-disabled', 'This post takes no comments.');
    // Only the fetched submission says whether it is a reaction, which these limits don't apply to.
    if (settings()['reactions'] === '' && ($problem = threadProblem($t)))
        refuse(400, ...$problem);
    $id = 's-' . substr(hash('sha256', $source), 0, 24);
    $existing = commentById($id);
    if ($existing && [(int) $existing->comment_post_ID, (int) $existing->comment_parent] !== [$t['post']->ID, (int) ($t['comment']->comment_ID ?? 0)])
        refuse(400, 'in-reply-to-mismatch', 'This source was submitted as an answer to something else.');
    checkRoom($id, urlHost($source));
    // Before the job, which another request may finish at once.
    setStatus($id, ['status' => 'waiting']);
    enqueue($id, ['kind' => 'comment', 'id' => $id, 'source' => $source, 'target' => $target], urlHost($source));
    $url = endpoint('status', ['id' => $id]);
    answer(201, ['status' => 'waiting', 'guid' => $id, 'statusUrl' => $url], ['Location' => $url], true);
}

/** Why a thread takes no more comments, [code, message], or null. */
function threadProblem(array $t): ?array
{
    $policy = commentPolicy();
    if (replyDepth($t['comment']) > $policy['maxDepth'])
        /* translators: %d: a number */
        return ['max-depth', sprintf(__('Replies are nested at most %d levels deep here.', 'bigwide'), $policy['maxDepth'])];
    return (int) get_comments_number($t['post']) >= $policy['commentLimit'] ? ['comment-limit', __('This post takes no more comments.', 'bigwide')] : null;
}

function serveStatus(mixed $id): never
{
    $id = is_string($id) && preg_match('/^s-[0-9a-f]{24}$/D', $id) ? $id : '';
    $status = $id === '' ? [] : unpackData(get_transient("bigwide_status_$id"));
    if (!$status && $id !== '' && $c = commentById($id))
        $status = match ($c->comment_approved) {
            '1' => ['status' => 'success', 'pubDate' => gmdate('c', strtotime("$c->comment_date_gmt UTC")), 'pubUrl' => commentAddress($c)],
            'trash' => ['status' => 'failure', 'code' => 'moderation-rejected', 'text' => __('The comment was not accepted.', 'bigwide')],
            // Spam, too: its author needn't know.
            default => ['status' => 'pending'],
        };
    $status ? answer(200, $status + ['guid' => $id]) : refuse(404, 'not_found', 'No such submission, or its status has expired.');
}

/** Fetches and checks a submission, and publishes, changes or deletes the comment or reaction. */
function processComment(array $job): void
{
    ['id' => $id, 'source' => $source, 'target' => $target] = $job;
    $fail = fn(string $code, string $text) => failed($id, $code, $text);
    $t = findTarget($target);
    if (!$t)
        $fail('target-gone', __('What this comment answers doesn’t exist anymore.', 'bigwide'));
    elseif (!comments_open($t['post']))
        $fail('comments-disabled', __('This post takes no comments.', 'bigwide'));
    if (!$t || !comments_open($t['post']))
        return;
    $on = $t['comment'] ? ['comment', (int) $t['comment']->comment_ID] : ['post', $t['post']->ID];
    $existing = commentById($id);
    try {
        $found = findItem($source);
        $gone = !$found['item'] && $found['complete'];
    } catch (FetchError $e) {
        // Only a 410 deletes: a site may answer with a 404 while it is broken.
        if ($e->status !== 410) {
            $fail($e->status === 200 ? 'invalid-feed' : 'fetch-failed', $e->getMessage());
            return;
        }
        $gone = true;
    }
    if ($gone) {
        if (unreact(...$on, source: $id) || $existing && $existing->comment_approved !== 'trash' && deleteThread($existing))
            setStatus($id, ['status' => 'deleted']);
        else
            $fail('item-not-found', __('The comment is not in the author’s feed.', 'bigwide'));
        return;
    }
    ['feed' => $feed, 'item' => $post] = $found;
    if ($feed['page']) {
        $fail('invalid-feed', __('The author’s feed must be RSS 2.0 or JSON Feed.', 'bigwide'));
        return;
    }
    if (!$post) {
        $fail(splitRef($source)[1] === null ? 'ambiguous-source' : 'item-not-found', __('The comment was not found in the author’s feed.', 'bigwide'));
        return;
    }
    if ($post['inReplyTo'] === null) {
        $fail('in-reply-to-missing', __('The comment doesn’t say what it answers (inReplyTo).', 'bigwide'));
        return;
    }
    if (!sameTarget($post['inReplyTo'], $target)) {
        $fail('in-reply-to-mismatch', __('The comment answers something else (inReplyTo).', 'bigwide'));
        return;
    }
    // The author is the domain that the feed is on, after redirects.
    $account = $post['account'] ?? $feed['account'];
    $host = urlHost($feed['url']);
    if ($account === null) {
        $fail('socialspec-missing', __('The comment or its feed must name its author’s domain as socialspec account.', 'bigwide'));
        return;
    }
    if ($host === '' || accountHost($account) !== $host) {
        $fail('socialspec-mismatch', __('The author’s account must be the domain that their feed is on.', 'bigwide'));
        return;
    }
    if (wp_check_comment_disallowed_list($host, '', "https://$host/", '', '', '')) {
        $fail('moderation-rejected', __('The comment was not accepted.', 'bigwide'));
        return;
    }

    $policy = commentPolicy();
    $allowed = reactionList(settings()['reactions']);
    if ($allowed) {
        $any = commentContent($post, array_fill_keys([...COMMENT_FEATURES, 'urlAutoLinking'], true) + ['minLength' => 0, 'maxLength' => PHP_INT_MAX]);
        $text = isset($any['html']) ? visibleText($any['html']) : null;
        $length = $text === null ? (($any['code'] ?? '') === 'empty-content' ? 0 : 2) : count(graphemes($text));
        if ($length < 2) {
            $emoji = $length ? array_values(array_filter($allowed, fn($r) => reactionKey($r) === reactionKey($text)))[0] ?? null : null;
            if ($length && $emoji === null)
                /* translators: %s: a list of emoji */
                $fail('reaction-not-allowed', sprintf(__('The reactions here are %s.', 'bigwide'), implode(' ', $allowed)));
            elseif (!react(...$on, host: $host, emoji: $emoji, source: $id))
                $fail('comment-limit', __('This takes no more reactions.', 'bigwide'));
            else
                setStatus($id, $emoji === null ? ['status' => 'deleted'] : ['status' => 'success', 'reaction' => $emoji]);
            return;
        }
    }
    if ($existing && $existing->comment_approved === 'trash') {
        // Its status page says so.
        setStatus($id, null);
        return;
    }
    if (!$existing && ($problem = threadProblem($t))) {
        $fail(...$problem);
        return;
    }
    if (visible((string) $post['title']) !== '') {
        $fail('title-not-allowed', __('Comments have no title here.', 'bigwide'));
        return;
    }
    $content = commentContent($post, $policy);
    if (isset($content['code'])) {
        $fail($content['code'], $content['text']);
        return;
    }
    // A handle in the name would look like the verified one.
    $name = cleanLine(str_replace('@', '', visible((string) $post['author'])), 100) ?: $host;
    $error = saveComment($t, $existing, $host, $post, [
        'comment_author' => $name, 'comment_content' => preg_replace('~(<pre>.*?</pre>)(*SKIP)(*F)|\s*\n\s*~s', ' ', $content['html'])],
        ['source' => $source, 'hash' => md5("$name\n{$content['html']}\n{$content['markdown']}"), 'markdown' => (string) $content['markdown']], $id);
    // Without an error, the status page tells from the comment.
    $error ? $fail('moderation-rejected', $error) : setStatus($id, null);
}

/** Inserts or changes the comment. Returns why WordPress refuses it, or ''. */
function saveComment(array $t, ?\WP_Comment $existing, string $host, array $post, array $fields, array $data, string $id): string
{
    global $wpdb;
    $fields['comment_content'] = fitColumn($fields['comment_content'], $wpdb->comments, 'comment_content');
    // A name is no HTML everywhere, so it loses its emoji instead.
    if (fitColumn($fields['comment_author'], $wpdb->comments, 'comment_author') !== $fields['comment_author'])
        $fields['comment_author'] = trim(preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $fields['comment_author'])) ?: $host;
    if ($existing) {
        $cid = (int) $existing->comment_ID;
        $old = unpackData(get_comment_meta($cid, 'bigwide_data', true));
        $post['notifyReplies'] ? delete_comment_meta($cid, 'bigwide_notify') : update_comment_meta($cid, 'bigwide_notify', 'no');
        if (($old['hash'] ?? '') === $data['hash'])
            return '';
        $new = $fields + $existing->to_array();
        // An edit is moderated like a new comment, but doesn't get one approved that waits.
        $result = moderated($host, function () use ($new, $existing, $cid) {
            $approved = wp_allow_comment(wp_slash($new), true);
            if (is_wp_error($approved))
                return $approved;
            return wp_update_comment(wp_slash(['comment_ID' => $cid, 'comment_approved' => $existing->comment_approved === '1' ? $approved : $existing->comment_approved]
                + array_intersect_key($new, ['comment_author' => 1, 'comment_content' => 1])), true);
        }, $cid);
        if (is_wp_error($result))
            return wp_strip_all_tags($result->get_error_message());
        if ($existing->comment_approved === '1' && get_comment($cid)->comment_approved === '0')
            wp_new_comment_notify_moderator($cid);
    } else {
        $time = $post['date'] !== null && abs($post['date'] - time()) <= DATE_SLACK ? min($post['date'], time()) : time();
        $gmt = gmdate('Y-m-d H:i:s', $time);
        $cid = moderated($host, fn() => wp_new_comment(wp_slash($fields + [
            'comment_post_ID' => $t['post']->ID, 'comment_parent' => (int) ($t['comment']->comment_ID ?? 0), 'comment_author_email' => '', 'comment_author_url' => "https://$host/",
            'comment_date' => get_date_from_gmt($gmt), 'comment_date_gmt' => $gmt, 'comment_type' => 'comment', 'comment_author_IP' => '', 'comment_agent' => 'Big Wide', 'user_id' => 0,
            'comment_meta' => ['bigwide_id' => $id, 'bigwide_account' => $host] + ($post['notifyReplies'] ? [] : ['bigwide_notify' => 'no']),
        ]), true));
        if (is_wp_error($cid) || !$cid)
            return $cid ? wp_strip_all_tags($cid->get_error_message()) : __('The comment could not be saved.', 'bigwide');
    }
    // The Markdown counts only as long as nobody changes the comment here.
    update_comment_meta($cid, 'bigwide_data', wp_slash(packData($data + ['saved' => md5(get_comment($cid)->comment_content)])));
    return '';
}

/**
 * Calls $do, which saves a comment, with WordPress's rules adapted to authors that are domains: "previously approved"
 * goes by the domain instead of the e-mail address, there is no limit by IP address (the queue has its own), and the
 * formatting of COMMENT_POLICY, which was checked, is kept.
 */
function moderated(string $host, callable $do, int $self = 0): mixed
{
    $known = !get_option('comment_previously_approved') || get_comments(['meta_key' => 'bigwide_account', 'meta_value' => $host, 'status' => 'approve', 'count' => true]);
    $filters = [
        ['pre_option_comment_previously_approved', fn() => '0', 10],
        ['pre_comment_approved', fn($approved) => !is_wp_error($approved) && $approved == 1 && !$known ? 0 : $approved, 5],
        ['wp_is_comment_flood', fn() => false, 99],
        ['duplicate_comment_id', fn($found) => $self && (int) $found === $self ? 0 : $found, 10],
        ['wp_kses_allowed_html', fn($tags, $context) => $context === 'pre_comment_content' ? $tags + array_fill_keys(['p', 'br', 'pre', 'ul', 'ol', 'li'], []) : $tags, 10],
    ];
    foreach ($filters as [$hook, $callback, $priority])
        add_filter($hook, $callback, $priority, 2);
    try {
        return $do();
    } finally {
        foreach ($filters as [$hook, $callback, $priority])
            remove_filter($hook, $callback, $priority);
    }
}

/** Deletes a comment as its author asks, and moves the answers to it to the trash (Feed Submissions "Edits and deletes"). */
function deleteThread(\WP_Comment $c): bool
{
    foreach ($c->get_children(['status' => 'any', 'hierarchical' => 'flat']) as $child)
        wp_trash_comment($child);
    return wp_delete_comment($c, true);
}

// ---- Feeds ----

/** Text for XML, without characters that it can't have. */
function xml(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
}

/** <rm:submissions>: where to send comments, and the rules. */
function submissionsXml(): string
{
    $url = xml(endpoint('submit'));
    $rules = '';
    foreach (commentPolicy() as $k => $v)
        $rules .= " $k=\"" . (is_bool($v) ? ($v ? 'true' : 'false') : $v) . '"';
    $reactions = settings()['reactions'];
    return "<atom:link rel=\"webmention\" href=\"$url\"/>\n<rm:submissions>\n<rm:url>$url</rm:url>\n<rm:policies type=\"comments\"$rules/>\n"
        . ($reactions !== '' ? '<rm:policies type="reactions">' . xml($reactions) . "</rm:policies>\n" : '') . "<rm:republish>full</rm:republish>\n</rm:submissions>\n";
}

function printSubmissions(): void
{
    if (settings()['comments'] && !is_comment_feed())
        echo submissionsXml();
}

function reactionsXml(string $type, int $id): string
{
    $out = '';
    foreach (reactionCounts($type, $id) as $emoji => $n)
        $out .= '<rm:reaction emoji="' . xml((string) $emoji) . "\" count=\"$n\"/>\n";
    return $out;
}

function repliesXml(int $count, string $feed): string
{
    return "<source:comments count=\"$count\" feedUrl=\"" . xml($feed) . "\"/>\n";
}

/** An item of a post feed: where its comments are, how many, its reactions, and whether it is closed. */
function printInteractions(): void
{
    $post = get_post();
    if (!settings()['comments'] || !$post || !isPublic($post))
        return;
    $n = (int) get_comments(['post_id' => $post->ID, 'parent' => 0, 'status' => 'approve', 'type' => 'comment', 'count' => true]);
    $open = comments_open($post);
    echo ($open || $n ? repliesXml($n, commentFeedUrl($post->ID)) : '') . reactionsXml('post', $post->ID)
        . ($open ? '' : "<rm:commenting><rm:allowComments>false</rm:allowComments></rm:commenting>\n");
}

/** A comment's HTML for the feed: as it was checked if it came from another domain, otherwise as the website shows it. */
function commentHtml(\WP_Comment $c): string
{
    if (get_comment_meta($c->comment_ID, 'bigwide_account', true)) {
        // Without the attributes that WordPress adds to links.
        $content = commentContent(['html' => $c->comment_content], ['minLength' => 0, 'maxLength' => PHP_INT_MAX] + COMMENT_POLICY);
        if (isset($content['html']))
            return $content['html'];
    }
    return emojiText(trim(apply_filters('comment_text', $c->comment_content, $c, [])));
}

/** Serves the feed of the direct replies to a post or comment. */
function serveCommentFeed(int $postId, int $commentId): never
{
    $post = $postId ? get_post($postId) : null;
    $parent = $commentId ? get_comment($commentId) : null;
    if (!$post || !isPublic($post) || $commentId && (!$parent || (int) $parent->comment_post_ID !== $postId || $parent->comment_approved !== '1'))
        refuse(404, 'not_found', 'No such post or comment.');
    $all = get_comments(['post_id' => $postId, 'status' => 'approve', 'type' => 'comment', 'orderby' => 'comment_date_gmt', 'order' => 'DESC']);
    $counts = array_count_values(array_column($all, 'comment_parent'));
    $self = commentFeedUrl($postId, $commentId);
    $title = visible(html_entity_decode(wp_strip_all_tags(get_the_title($post)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    /* translators: 1: a name, 2: a post's title */
    $name = $parent ? sprintf(__('Replies to %1$s on “%2$s”', 'bigwide'), $parent->comment_author, $title)
        /* translators: %s: a post's title */
        : sprintf(__('Comments on “%s”', 'bigwide'), $title);
    $feed = postFeed($post);
    $answered = $parent ? ['value' => commentAddress($parent), 'url' => commentFeedUrl($postId, (int) $parent->comment_parent), 'title' => '']
        : ['value' => itemAddress($feed['url'], postGuid($post)), 'url' => $feed['url'], 'title' => $feed['title']];
    $reply = '<source:inReplyTo feedUrl="' . xml($answered['url']) . '"' . ($answered['title'] !== '' ? ' feedTitle="' . xml($answered['title']) . '"' : '') . '>' . xml($answered['value']) . "</source:inReplyTo>\n";
    $out = '<?xml version="1.0" encoding="UTF-8"?>' . "\n<rss version=\"2.0\" xmlns:atom=\"" . NS_ATOM . '" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:source="' . NAMESPACES['source'] . '" xmlns:rm="' . NAMESPACES['rm'] . "\">\n<channel>\n"
        . '<title>' . xml($name) . "</title>\n<link>" . xml($parent ? get_comment_link($parent) : get_permalink($post)) . "</link>\n<description>" . xml($name) . "</description>\n"
        . '<atom:link rel="self" type="' . RSS . '" href="' . xml($self) . "\"/>\n" . submissionsXml();
    foreach ($all as $c) {
        if ((int) $c->comment_parent !== $commentId)
            continue;
        $id = (int) $c->comment_ID;
        $host = (string) get_comment_meta($id, 'bigwide_account', true);
        $data = unpackData(get_comment_meta($id, 'bigwide_data', true));
        $out .= "<item>\n<guid isPermaLink=\"false\">" . xml(commentGuid($c)) . "</guid>\n<link>" . xml(get_comment_link($c)) . "</link>\n"
            . '<pubDate>' . gmdate('D, d M Y H:i:s', strtotime("$c->comment_date_gmt UTC")) . " +0000</pubDate>\n<dc:creator>" . xml($c->comment_author ?: __('Anonymous', 'bigwide')) . "</dc:creator>\n"
            . '<description>' . xml(commentHtml($c)) . "</description>\n"
            . (($data['markdown'] ?? '') !== '' && $data['saved'] === md5($c->comment_content) ? '<source:markdown>' . xml($data['markdown']) . "</source:markdown>\n" : '')
            . ($host !== '' ? '<source:account service="socialspec">@' . xml($host) . "</source:account>\n" : '')
            . $reply . repliesXml($counts[$id] ?? 0, commentFeedUrl($postId, $id)) . reactionsXml('comment', $id)
            . (get_comment_meta($id, 'bigwide_notify', true) === 'no' ? "<rm:commenting><rm:notifyReplies>false</rm:notifyReplies></rm:commenting>\n" : '') . "</item>\n";
    }
    serveDocument("$out</channel>\n</rss>\n", RSS . '; charset=utf-8', 10);
}
