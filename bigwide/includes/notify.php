<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * Tells people on other domains about published comments (Mentions "Sending"): who wrote the comment that is answered,
 * unless they opted out, and everybody whose handle the comment names. Comments written on the website count, too: that
 * is how the authors of comments learn about the site owner's answers.
 */

const MENTION_REL = 'https://bigwide.net/ns/mention';
const MAX_NOTIFIED = 20;
/** Seconds until a delivery is tried again, after a network error, a 5xx or a 429. */
const RETRIES = [300, HOUR_IN_SECONDS, 6 * HOUR_IN_SECONDS];

function initNotify(): void
{
    add_action('wp_insert_comment', fn($id, $comment) => notifyAbout($comment), 10, 2);
    add_action('transition_comment_status', fn($new, $old, $comment) => notifyAbout(get_comment($comment->comment_ID)), 10, 3);
    add_action('edit_comment', fn($id) => notifyAbout(get_comment($id)));
}

/** Whom a comment notifies: [host => target]. */
function recipients(\WP_Comment $c): array
{
    $out = [];
    $parent = $c->comment_parent ? get_comment($c->comment_parent) : null;
    $author = $parent ? (string) get_comment_meta($parent->comment_ID, 'bigwide_account', true) : '';
    if ($author !== '' && get_comment_meta($parent->comment_ID, 'bigwide_notify', true) !== 'no')
        $out[$author] = commentAddress($parent);
    foreach (handles(visibleText($c->comment_content, true)) as $host)
        $out[$host] ??= "https://$host/";
    unset($out[ownHost()], $out[(string) get_comment_meta($c->comment_ID, 'bigwide_account', true)]);
    return $out;
}

/** Queues the notifications of a comment, each domain once, also over edits. */
function notifyAbout(?\WP_Comment $c): void
{
    if (!$c || $c->comment_approved !== '1' || isStub($c) || !in_array($c->comment_type, ['', 'comment'], true) || !settings()['comments'] || defined('WP_IMPORTING')
        || !($post = get_post($c->comment_post_ID)) || !isPublic($post))
        return;
    $before = get_comment_meta($c->comment_ID, 'bigwide_notified', true) ?: [];
    $new = array_slice(array_diff_key(recipients($c), array_flip($before)), 0, max(0, MAX_NOTIFIED - count($before)), true);
    if (!$new)
        return;
    update_comment_meta($c->comment_ID, 'bigwide_notified', [...$before, ...array_keys($new)]);
    foreach ($new as $host => $target)
        enqueue(md5("send $c->comment_ID $host"), ['kind' => 'send', 'comment' => (int) $c->comment_ID, 'host' => (string) $host, 'target' => $target]);
}

/** A domain's mention endpoint from its host-meta.json (Mentions "Discovery"), or ''. Remembered for an hour, also if there is none. */
function mentionEndpointOf(string $host): string
{
    $key = 'bigwide_endpoint_' . md5($host);
    $known = get_transient($key);
    if (is_string($known))
        return $known;
    $href = '';
    try {
        $doc = fetchDocument("https://$host" . HOST_META_PATH);
        $links = str_starts_with($doc['url'], 'https://') && urlHost($doc['url']) === $host ? json_decode($doc['body'], true)['links'] ?? null : null;
        foreach (is_array($links) ? $links : [] as $l)
            if (is_array($l) && ($l['rel'] ?? null) === MENTION_REL) {
                $href = is_string($l['href'] ?? null) && str_starts_with($l['href'], 'https://') && urlHost($l['href']) !== ownHost() ? $l['href'] : '';
                break;
            }
    } catch (FetchError) {
    }
    set_transient($key, $href, HOUR_IN_SECONDS);
    return $href;
}

/** Sends a notification. Returns the job if it is to be tried again. */
function processSend(array $job): ?array
{
    $c = get_comment($job['comment']);
    if (!$c || $c->comment_approved !== '1' || !($to = mentionEndpointOf($job['host'])))
        return null;
    $r = publicRequest($to, ['method' => 'POST', 'timeout' => FETCH_TIMEOUT, 'limit_response_size' => 16384, 'body' => ['source' => commentAddress($c), 'target' => $job['target']]]);
    $status = is_wp_error($r) ? 0 : (int) wp_remote_retrieve_response_code($r);
    $tries = $job['tries'] ?? 0;
    return ($status && $status !== 429 && $status < 500) || !isset(RETRIES[$tries]) ? null
        : ['attempts' => 0, 'tries' => $tries + 1, 'due' => time() + RETRIES[$tries]] + $job;
}
