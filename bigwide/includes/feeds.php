<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * The site's feeds. A feed of the settings has a `source`:
 *  - `main`: the feed of all posts;
 *  - `term:<taxonomy>:<id>`: the feed of a category, tag or other term;
 *  - `type:<post type>`: the feed of a post type's archive;
 *  - `url`: a feed somewhere else, with its `url` and `type`, e.g. a podcast.
 * Local feeds are the RSS feeds that WordPress has anyway.
 */

const NAMESPACES = [
    'source' => 'http://source.scripting.com/',
    'cards' => 'https://bigwide.net/ns/cards',
    'media' => 'http://search.yahoo.com/mrss/',
    'rm' => 'https://rssmention.bigwide.net/',
];
const RSS = 'application/rss+xml';
const FEED_MAX_BYTES = 5 * 1024 * 1024;

function initFeeds(): void
{
    // The first and the last callback, so that a namespace that another plugin declares isn't declared twice.
    add_action('rss2_ns', fn() => ob_start(), PHP_INT_MIN);
    add_action('rss2_ns', __NAMESPACE__ . '\printNamespaces', PHP_INT_MAX);
    add_action('rss2_head', __NAMESPACE__ . '\printFeedHead');
    add_filter('wp_headers', __NAMESPACE__ . '\feedHeaders', 10, 2);
    add_filter('get_lastpostmodified', __NAMESPACE__ . '\feedModified', 10, 2);
}

/** The address and the default title of a local feed: ['url', 'title'], or null if the site has no such feed. */
function localFeed(string $source): ?array
{
    $parts = explode(':', $source);
    if ($source === 'main')
        return ['url' => get_feed_link('rss2'), 'title' => plainText(get_option('blogname'))];
    if ($parts[0] === 'term' && count($parts) === 3) {
        $term = is_taxonomy_viewable($parts[1]) ? get_term((int) $parts[2], $parts[1]) : null;
        $url = $term instanceof \WP_Term ? get_term_feed_link($term->term_id, $term->taxonomy, 'rss2') : false;
        return $url ? ['url' => $url, 'title' => plainText($term->name)] : null;
    }
    if ($parts[0] === 'type' && count($parts) === 2) {
        $url = is_post_type_viewable($parts[1]) ? get_post_type_archive_feed_link($parts[1], 'rss2') : false;
        return $url ? ['url' => $url, 'title' => plainText(get_post_type_object($parts[1])->labels->name)] : null;
    }
    return null;
}

/** The feeds of the settings with their `url`, `type` and `default` title, without those that no longer exist. */
function feeds(array $settings): array
{
    $out = [];
    foreach ($settings['feeds'] as $f)
        if ($f['source'] === 'url')
            $out[] = $f + ['default' => (string) parse_url($f['url'], PHP_URL_HOST)];
        elseif ($local = localFeed($f['source']))
            $out[] = $f + ['url' => $local['url'], 'type' => RSS, 'default' => $local['title']];
    return $out;
}

/** The `source` of the RSS 2.0 feed that this request asks for; null for other requests, and for feeds of comments. */
function currentSource(): ?string
{
    if (!is_feed(['rss2', 'feed']) || is_comment_feed() || is_search() || is_singular())
        return null;
    if (is_category() || is_tag() || is_tax()) {
        $term = get_queried_object();
        return $term instanceof \WP_Term ? "term:$term->taxonomy:$term->term_id" : null;
    }
    if (is_post_type_archive())
        return is_string($type = get_query_var('post_type')) ? "type:$type" : null;
    return is_home() ? 'main' : null;
}

/** The settings of the feed that this request asks for, or null. */
function currentFeed(): ?array
{
    $source = currentSource();
    foreach ($source ? settings()['feeds'] : [] as $f)
        if ($f['source'] === $source)
            return $f;
    return null;
}

/** The site's handle, `@` and its domain; '' if WordPress runs in a folder, where the site isn't the domain. */
function handle(): string
{
    $p = parse_url(home_url('/'));
    $host = ($p['path'] ?? '/') === '/' ? asciiHost($p['host'] ?? '') : '';
    return $host === '' ? '' : "@$host";
}

/** Ends the buffer of the rss2_ns action and declares the namespaces that no other plugin has declared. */
function printNamespaces(): void
{
    $declared = (string) ob_get_clean();
    echo $declared;
    foreach (NAMESPACES as $prefix => $uri)
        if (!preg_match('/\bxmlns:' . $prefix . '\s*=/', $declared))
            echo "\n\txmlns:$prefix=\"" . esc_attr($uri) . '"';
}

/** The channel's elements: the site's handle, and the card hint (Card Feeds). */
function printFeedHead(): void
{
    if (settings()['profile'] && handle() !== '' && !is_comment_feed())
        echo '<source:account service="socialspec">' . esc_xml(handle()) . "</source:account>\n\t";
    $feed = currentFeed();
    if (empty($feed['layout']))
        return;
    echo "<cards:layout>{$feed['layout']}</cards:layout>\n\t";
    if ($feed['orientation'])
        echo "<cards:orientation>{$feed['orientation']}</cards:orientation>\n\t";
}

/** Lets readers that run in a browser read the feeds. */
function feedHeaders(array $headers, \WP $wp): array
{
    return empty($wp->query_vars['feed']) ? $headers : $headers + ['Access-Control-Allow-Origin' => '*'];
}

/**
 * WordPress answers a feed reader with "304 Not Modified" while no post changes. Our settings, and the counts of comments
 * and reactions, change the feeds, too, so a feed is at least as new as they are.
 */
function feedModified(mixed $modified, string $timezone): mixed
{
    $changed = max(settings()['changed'], (int) get_option('bigwide_activity'));
    if (strtolower($timezone) !== 'gmt' || !$changed || empty($GLOBALS['wp']->query_vars['feed']))
        return $modified;
    return max((string) $modified, gmdate('Y-m-d H:i:s', $changed));
}

/** Notes that a count in the feeds changed. At least a second later than before, the resolution of Last-Modified. */
function touchFeeds(): void
{
    update_option('bigwide_activity', max(time(), 1 + (int) get_option('bigwide_activity')));
}

/**
 * What a document is: ['type', 'title', 'layout', 'orientation'] of an RSS, Atom or JSON feed, or null.
 */
function detectFeed(string $body): ?array
{
    $hints = fn($layout, $orientation) => ['layout' => $l = oneOf($layout, LAYOUTS), 'orientation' => $l === 'cards' ? oneOf($orientation, ORIENTATIONS) : ''];
    $body = ltrim($body, "\xEF\xBB\xBF \t\r\n");
    if (str_starts_with($body, '{')) {
        $j = json_decode($body, true);
        $cards = is_array($j['_cards'] ?? null) ? $j['_cards'] : [];
        return is_string($j['version'] ?? null) && str_starts_with($j['version'], 'https://jsonfeed.org/version/')
            ? ['type' => 'application/feed+json', 'title' => cleanLine($j['title'] ?? '', MAX_LABEL)] + $hints($cards['layout'] ?? '', $cards['orientation'] ?? '') : null;
    }
    // No DTDs: they are the way to entity expansion attacks, and feeds don't need them.
    if (!str_starts_with($body, '<') || preg_match('/<!DOCTYPE/i', $body) || !function_exists('simplexml_load_string'))
        return null;
    $before = libxml_use_internal_errors(true);
    $x = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($before);
    if (!$x)
        return null;
    if ($x->getName() === 'rss' && isset($x->channel)) {
        $cards = $x->channel->children(NAMESPACES['cards']);
        return ['type' => RSS, 'title' => cleanLine((string) $x->channel->title, MAX_LABEL)] + $hints(trim((string) $cards->layout), trim((string) $cards->orientation));
    }
    return $x->getName() === 'feed' ? ['type' => 'application/atom+xml', 'title' => cleanLine(plainText((string) $x->title), MAX_LABEL)] + $hints('', '') : null;
}

/** Fetches a feed by its address for the settings. Returns the feed, or a message why it can't be added. */
function externalFeed(string $address): array|string
{
    $url = cleanUrl(str_contains($address, '://') ? $address : "https://$address", ['https']);
    if ($url === '')
        /* translators: %s: what the user entered */
        return sprintf(__('“%s” is not an https address.', 'bigwide'), cleanLine($address, 200));
    for ($i = 0, $next = $url; $next && $i <= MAX_REDIRECTS; $i++) {
        $r = publicRequest($next, ['timeout' => FETCH_TIMEOUT, 'limit_response_size' => FEED_MAX_BYTES,
            'headers' => ['Accept' => 'application/feed+json, application/rss+xml, application/atom+xml, application/json;q=0.9, application/xml;q=0.9, */*;q=0.1']]);
        $next = redirectOf($r, $next);
    }
    if (is_wp_error($r))
        /* translators: 1: a URL, 2: an error message */
        return sprintf(__('%1$s could not be loaded: %2$s', 'bigwide'), $url, $r->get_error_message());
    $status = wp_remote_retrieve_response_code($r);
    if ($status !== 200)
        /* translators: 1: a URL, 2: an HTTP status code */
        return sprintf(__('%1$s could not be loaded: the server answered %2$s.', 'bigwide'), $url, $status);
    $feed = detectFeed(wp_remote_retrieve_body($r));
    /* translators: %s: a URL */
    return $feed ? ['source' => 'url', 'url' => $url, 'listed' => true] + $feed : sprintf(__('%s is not an RSS, Atom or JSON feed.', 'bigwide'), $url);
}

/** The local feeds that can be added, by group: [group => [source => title]]. */
function availableFeeds(array $settings): array
{
    $have = array_column($settings['feeds'], 'source');
    $out = [];
    $add = function (string $group, string $source, string $title) use (&$out, $have) {
        if (!in_array($source, $have, true))
            $out[$group][$source] = $title;
    };
    $add(__('Site', 'bigwide'), 'main', __('All posts', 'bigwide'));
    foreach (get_taxonomies(['public' => true], 'objects') as $tax) {
        // The most used ones; empty categories, too, since a new one may be meant for photos.
        $terms = is_taxonomy_viewable($tax) ? get_terms(['taxonomy' => $tax->name, 'hide_empty' => !$tax->hierarchical, 'orderby' => 'count', 'order' => 'DESC', 'number' => 200]) : [];
        foreach (is_array($terms) ? $terms : [] as $t)
            $add($tax->labels->name, "term:$tax->name:$t->term_id", plainText($t->name));
    }
    foreach (get_post_types(['public' => true, 'has_archive' => true], 'objects') as $type)
        if (localFeed("type:$type->name"))
            $add(__('Post types', 'bigwide'), "type:$type->name", plainText($type->labels->name));
    return $out;
}
