<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * "Check now": fetches host-meta.json and the card feeds as a reader would, through the site's public address, and says
 * what is wrong. Static files, other programs, caches and server configurations can all come before WordPress.
 */

function hostMetaUrl(): string
{
    return preg_replace('#^(https?://[^/]+).*$#', '$1', home_url('/')) . HOST_META_PATH;
}

/** A request to the site itself, as WordPress makes them for its site health checks. */
function fetchOwn(string $url, string $method = 'GET'): array|\WP_Error
{
    return wp_remote_request($url, ['method' => $method, 'timeout' => 10, 'redirection' => 3, 'limit_response_size' => FEED_MAX_BYTES, 'headers' => ['Origin' => 'https://example.com', 'Cache-Control' => 'no-cache'],
        /** This filter is documented in wp-includes/class-wp-http-streams.php */
        'sslverify' => apply_filters('https_local_ssl_verify', false)]);
}

/**
 * The results: a list of ['ok' | 'warning' | 'error', message]. If another host-meta.json is served, it is in
 * $foreign, so that its values can be imported.
 */
function checkSite(?array &$foreign = null): array
{
    $s = settings();
    $foreign = null;
    $out = [];
    if ($s['profile'])
        $out = checkHostMeta($foreign);
    foreach (feeds($s) as $f)
        if ($f['source'] !== 'url' && $f['layout'])
            $out[] = checkCardFeed($f);
    if ($s['comments'])
        $out[] = checkEndpoint('submit', __('Comments from other domains arrive.', 'bigwide'), __('Comments from other domains don’t arrive', 'bigwide'));
    if ($s['mentions'])
        $out[] = checkEndpoint('mention', __('Mentions arrive.', 'bigwide'), __('Mentions don’t arrive', 'bigwide'));
    if (!get_option('blog_public'))
        $out[] = ['warning', __('The site asks search engines not to index it (Settings → Reading). Its profile and feeds are public nevertheless.', 'bigwide')];
    return $out;
}

function checkHostMeta(?array &$foreign): array
{
    $url = hostMetaUrl();
    $out = [];
    if (!str_starts_with($url, 'https://'))
        $out[] = ['error', __('The site has no https address. Readers only load profiles over https.', 'bigwide')];
    if (handle() === '')
        $out[] = ['warning', sprintf(
            /* translators: %s: a URL */
            __('WordPress runs in a folder or without a domain of its own. A profile belongs to a domain, so it must be at %s. Download the file and upload it there, again after every change.', 'bigwide'), $url)];
    $r = fetchOwn($url);
    if (is_wp_error($r))
        /* translators: 1: a URL, 2: an error message */
        return [...$out, ['error', sprintf(__('%1$s could not be loaded from this server: %2$s', 'bigwide'), $url, $r->get_error_message())]];
    $status = wp_remote_retrieve_response_code($r);
    if ($status !== 200)
        return [...$out, ['error', sprintf(get_option('permalink_structure')
            /* translators: 1: a URL, 2: an HTTP status code */
            ? __('%1$s answers with status %2$s. Your web server probably handles /.well-known/ itself. Ask your host to pass this address to WordPress, or download the file and upload it there, again after every change.', 'bigwide')
            /* translators: 1: a URL, 2: an HTTP status code */
            : __('%1$s answers with status %2$s. Choose a permalink structure other than “Plain” under Settings → Permalinks, so that the web server passes the address to WordPress.', 'bigwide'), $url, $status)]];
    $doc = json_decode(wp_remote_retrieve_body($r), true);
    if (!is_array($doc))
        /* translators: %s: a URL */
        return [...$out, ['error', sprintf(__('%s is not JSON. Another program answers for this address.', 'bigwide'), $url)]];
    // Compared as data: the plugin "host-meta" writes the same document in another format.
    if ($doc != json_decode(wp_json_encode(hostMeta()), true)) {
        $foreign = $doc;
        /* translators: %s: a URL */
        $out[] = ['error', sprintf(__('%s is a different file from this plugin’s. If you uploaded a copy, upload the new version. If a file in the folder .well-known, a cache or another program answers for it, remove that, or turn the profile off here.', 'bigwide'), $url)];
    } elseif (!in_array('error', array_column($out, 0), true))
        /* translators: %s: a URL */
        $out[] = ['ok', sprintf(__('The profile is at %s.', 'bigwide'), $url)];
    if (wp_remote_retrieve_header($r, 'access-control-allow-origin') !== '*')
        $out[] = ['error', __('The profile is served without the header “Access-Control-Allow-Origin: *”, so readers that run in a browser can’t load it.', 'bigwide')];
    return $out;
}

/** Whether a webmention endpoint answers: an empty webmention gets an error in JSON. */
function checkEndpoint(string $name, string $good, string $bad): array
{
    $r = fetchOwn(endpoint($name), 'POST');
    if (is_wp_error($r))
        return ['error', "$bad: " . $r->get_error_message()];
    $status = wp_remote_retrieve_response_code($r);
    return $status === 400 && (json_decode(wp_remote_retrieve_body($r), true)['error'] ?? '') === 'invalid_request' ? ['ok', $good]
        /* translators: 1: what is wrong, 2: an HTTP status code */
        : ['error', sprintf(__('%1$s: the address answers with status %2$s. Probably a security plugin or your host’s firewall blocks it.', 'bigwide'), $bad, $status)];
}

function checkCardFeed(array $f): array
{
    $title = $f['title'] ?: $f['default'];
    $r = fetchOwn($f['url']);
    $feed = is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200 ? null : detectFeed(wp_remote_retrieve_body($r));
    if (!$feed)
        /* translators: 1: a feed's title, 2: a URL */
        return ['error', sprintf(__('The feed “%1$s” (%2$s) can’t be loaded, or isn’t a valid feed.', 'bigwide'), $title, $f['url'])];
    return $feed['layout'] === $f['layout'] && $feed['orientation'] === $f['orientation']
        /* translators: %s: a feed's title */
        ? ['ok', sprintf(__('The feed “%s” has its card setting.', 'bigwide'), $title)]
        /* translators: 1: a feed's title, 2: a URL */
        : ['warning', sprintf(__('The feed “%1$s” (%2$s) doesn’t have its card setting yet. Probably a cache still has the old version: empty it, or wait.', 'bigwide'), $title, $f['url'])];
}

/**
 * The settings with the values of another host-meta.json: texts, links and feeds on other sites. Images and entries
 * that this plugin doesn't manage are named in $left.
 */
function importHostMeta(array $doc, array $s, array &$left): array
{
    $p = is_array($doc['properties'] ?? null) ? $doc['properties'] : [];
    $links = array_filter(is_array($doc['links'] ?? null) ? $doc['links'] : [], 'is_array');
    $text = fn(string $k) => is_string($p[NS . $k] ?? null) ? $p[NS . $k] : '';
    $in = [
        'profile' => true, 'type' => strtolower($text('profile-type')) ?: $s['type'], 'name' => $text('name') ?: $s['name'], 'title' => $text('title') ?: $s['title'],
        'summary' => $text('summary') ?: $s['summary'], 'color' => $text('theme-color') ?: $s['color'], 'language' => $text('language') ?: $s['language'],
        'avatar' => $s['avatar'], 'avatar_shape' => strtolower($text('avatar-shape')) ?: $s['avatar_shape'], 'banner' => $s['banner'],
        'feeds' => array_map(fn($f) => ['layout' => trim("{$f['layout']} {$f['orientation']}")] + $f, $s['feeds']), 'links' => $s['links'],
        'backups' => implode("\n", $s['backups']),
        'redirect' => moveOrigin($text('redirect-profile')) ?: $s['redirect'], 'formers' => implode("\n", $s['formers']),
        'comments' => $s['comments'], 'reactions' => $s['reactions'], 'show_reactions' => $s['show_reactions'], 'edit_minutes' => $s['edit_minutes'], 'delete_minutes' => $s['delete_minutes'],
        'mentions' => $s['mentions'], 'mention_email' => $s['mention_email'],
    ];
    $known = array_map(fn($k) => NS . $k, ['profile-type', 'name', 'title', 'summary', 'theme-color', 'language', 'avatar-shape', 'redirect-profile']);
    $left = array_values(array_diff(array_keys($p), $known));
    $have = array_column(feeds($s), 'url');
    $replaces = fn(array $l) => array_filter(array_map(__NAMESPACE__ . '\replacedUrl',
        is_string($v = $l['properties'][NS . 'replaces'] ?? null) ? preg_split('/\s+/', $v, -1, PREG_SPLIT_NO_EMPTY) : []));
    foreach ($links as $l) {
        $rel = is_string($l['rel'] ?? null) ? $l['rel'] : '';
        $href = is_string($l['href'] ?? null) ? $l['href'] : '';
        $label = is_array($l['titles'] ?? null) ? cleanLine($l['titles']['default'] ?? reset($l['titles']), MAX_LABEL) : '';
        if ($rel === NS . 'web-link' || $rel === NS . 'profile-link')
            $in['links'][] = ['kind' => $rel === NS . 'web-link' ? 'web' : 'profile', 'url' => $href, 'label' => $label];
        elseif ($rel === NS . 'backup' && backupUrl($href))
            $in['backups'] .= "\n" . backupUrl($href);
        elseif ($rel === NS . 'former-profile' && moveOrigin($href))
            $in['formers'] .= "\n" . moveOrigin($href);
        elseif ($rel === NS . 'feed' && in_array($href, $have, true)) {
            // A feed that is here already gets its former addresses.
            foreach ($in['feeds'] as &$f)
                if (($f['url'] ?? localFeed($f['source'])['url'] ?? '') === $href)
                    $f['replaces'] = [...$f['replaces'] ?? [], ...$replaces($l)];
            unset($f);
        } elseif ($rel === NS . 'feed' && ($url = cleanUrl($href, ['https'])) && !in_array($url, $have, true)) {
            $props = is_array($l['properties'] ?? null) ? $l['properties'] : [];
            $layout = oneOf($props[NS . 'layout'] ?? '', LAYOUTS);
            $feed = ['source' => 'url', 'url' => $url, 'listed' => true, 'title' => $label, 'layout' => $layout,
                'type' => oneOf($l['type'] ?? '', [RSS, 'application/atom+xml', 'application/feed+json']) ?: RSS,
                'orientation' => $layout === 'cards' ? oneOf($props[NS . 'orientation'] ?? '', ORIENTATIONS) : '', 'replaces' => $replaces($l)];
            $s['feeds'][] = $in['feeds'][] = $feed;
        } elseif ($rel !== NS . 'feed')
            $left[] = $rel;
    }
    $errors = [];
    return cleanSettings($in, $s, $errors);
}
