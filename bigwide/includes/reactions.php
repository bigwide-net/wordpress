<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * Reactions (Feed Submissions "Reactions"): which emoji the site takes, and who gave which. A reaction is a row of the
 * post's or comment's metadata, `_bigwide_reaction` => packData() of ['host', 'emoji', 'source' (the id of its submission)], so it
 * goes with the post or comment, and never shows up as a comment. Only the counts are published.
 */

const REACTION_META = '_bigwide_reaction';
const MAX_REACTIONS = 20;
/** An item takes reactions from at most this many domains. */
const REACTION_LIMIT = 1000;
/** Colors that go with light and dark themes. */
const REACTION_CSS = '.bigwide-reactions{display:flex;flex-wrap:wrap;gap:.4em;margin-block:1em;font-size:.9em;line-height:1.4}'
    . '.bigwide-reactions span{padding:.15em .65em;border:1px solid rgb(127 127 127/.35);border-radius:2em;background:rgb(127 127 127/.1);white-space:nowrap}';

function initReactions(): void
{
    // Late, so that nothing changes the HTML.
    add_filter('the_content', __NAMESPACE__ . '\withPostReactions', 1000);
    add_filter('comment_text', __NAMESPACE__ . '\withCommentReactions', 1000, 2);
    add_action('wp_enqueue_scripts', function () {
        if (!showsReactions())
            return;
        wp_register_style('bigwide', false, [], VERSION);
        wp_enqueue_style('bigwide');
        wp_add_inline_style('bigwide', REACTION_CSS);
    });
}

/** Does this page of the website show reactions? */
function showsReactions(): bool
{
    $s = settings();
    return $s['comments'] && $s['show_reactions'] && !is_admin() && !is_feed();
}

/** Only for the posts of the page itself, not for those in widgets, lists of related posts or excerpts. */
function withPostReactions(string $html): string
{
    $post = get_post();
    return $post && in_the_loop() && is_main_query() && (!is_singular() || $post->ID === get_queried_object_id()) && !doing_filter('get_the_excerpt') && isPublic($post) && showsReactions()
        ? $html . reactionsHtml('post', $post->ID) : $html;
}

function withCommentReactions(mixed $html, mixed $comment = null): string
{
    return $comment instanceof \WP_Comment && is_singular() && !post_password_required((int) $comment->comment_post_ID) && showsReactions()
        ? $html . reactionsHtml('comment', (int) $comment->comment_ID) : (string) $html;
}

/** The counts for the website, or '' if there are none. */
function reactionsHtml(string $type, int $id): string
{
    $out = '';
    foreach (reactionCounts($type, $id) as $emoji => $n)
        $out .= '<span>' . esc_html((string) $emoji) . ' ' . number_format_i18n($n) . '</span>';
    return $out === '' ? '' : "\n" . '<div class="bigwide-reactions" role="group" aria-label="' . esc_attr__('Reactions', 'bigwide') . "\">$out</div>\n";
}

/**
 * A user-perceived character: an emoji with its modifiers, and those that zero-width joiners add, else \X. Until PCRE2
 * 10.44, \X takes adjacent emoji as one, and many servers have an older version.
 */
const EMOJI = '[\x{A9}\x{AE}\x{203C}\x{2049}\x{2122}\x{2139}\x{2190}-\x{2BFF}\x{3030}\x{303D}\x{3297}\x{3299}\x{1F000}-\x{1F1E5}\x{1F200}-\x{1FAFF}\x{1FC00}-\x{1FFFD}]'
    . '[\p{M}\x{200C}\x{1F3FB}-\x{1F3FF}\x{E0020}-\x{E007F}]*';
const GRAPHEME = EMOJI . '(?:\x{200D}+' . EMOJI . ')*\x{200D}*|\X';

/** The user-perceived characters of a text. */
function graphemes(string $s): array
{
    preg_match_all('/' . GRAPHEME . '/u', $s, $m);
    return $m[0];
}

/** A reaction as compared: without variation selectors and skin tones. */
function reactionKey(string $s): string
{
    return (string) preg_replace('/[\x{FE0E}\x{FE0F}\x{1F3FB}-\x{1F3FF}]/u', '', $s);
}

/** The emoji in a text that somebody entered, once each. Letters, digits and ASCII are no reactions. */
function reactionList(string $text): array
{
    $out = [];
    foreach (graphemes($text) as $g)
        if (!preg_match('/^[\x00-\x7f\p{L}\p{N}\s\p{C}]/u', $g) && ($key = reactionKey($g)) !== '')
            $out[$key] ??= $g;
    return array_slice(array_values($out), 0, MAX_REACTIONS);
}

/** The reactions to a post or comment ($type). */
function reactions(string $type, int $id): array
{
    return array_filter(array_map(__NAMESPACE__ . '\unpackData', get_metadata($type, $id, REACTION_META)), fn($r) => isset($r['host'], $r['emoji'], $r['source']));
}

/** [emoji => count], in the order of the settings, then those that are no longer in them. */
function reactionCounts(string $type, int $id): array
{
    $counts = array_count_values(array_column(reactions($type, $id), 'emoji'));
    $order = array_fill_keys(graphemes(settings()['reactions']), 0);
    return array_replace(array_intersect_key($order, $counts), $counts);
}

/** Sets a domain's reaction, or removes it without $emoji. False if the item takes no more. */
function react(string $type, int $id, string $host, ?string $emoji, string $source): bool
{
    $all = reactions($type, $id);
    $old = array_values(array_filter($all, fn($r) => $r['host'] === $host))[0] ?? null;
    if ($emoji !== null && !$old && count($all) >= REACTION_LIMIT)
        return false;
    $new = $emoji === null ? null : ['host' => $host, 'emoji' => $emoji, 'source' => $source];
    if ($old === $new)
        return true;
    if ($old)
        delete_metadata($type, $id, REACTION_META, wp_slash(packData($old)));
    if ($new)
        add_metadata($type, $id, REACTION_META, wp_slash(packData($new)));
    touchFeeds();
    // Plugins that cache pages listen to this, and drop the post's page.
    clean_post_cache($type === 'post' ? $id : (int) get_comment($id)?->comment_post_ID);
    return true;
}

/** Removes the reaction that a deleted submission gave, if it is still its author's current one. */
function unreact(string $type, int $id, string $source): bool
{
    foreach (reactions($type, $id) as $r)
        if ($r['source'] === $source)
            return react($type, $id, $r['host'], null, $source);
    return false;
}
