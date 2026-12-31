<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * The profile: /.well-known/host-meta.json (Site Profiles), generated from the settings on every request. The file
 * goes through the filter `host_meta` of the plugin "host-meta", which other plugins use to add their links. If that
 * plugin is active, it serves the file, with our part in it.
 */

const NS = 'https://bigwide.net/ns/';
const HOST_META_PATH = '/.well-known/host-meta.json';

function initHostMeta(): void
{
    add_filter('host_meta', __NAMESPACE__ . '\addToHostMeta', 20);
    add_action('parse_request', __NAMESPACE__ . '\serveHostMeta', 1);
}

/** The values of the profile as readers see them: empty fields replaced with WordPress's own settings. */
function profileValues(array $s): array
{
    $language = $s['language'] ?: str_replace('_', '-', get_locale());
    $title = $s['title'] ?: cleanLine(plainText(get_option('blogname')), TEXT_FIELDS['title']);
    return [
        'type' => $s['type'],
        'name' => $s['name'],
        // The title is only for sites that aren't called like their owner.
        'title' => $title === $s['name'] ? '' : $title,
        'summary' => $s['summary'] ?: cleanLine(plainText(get_option('blogdescription')), TEXT_FIELDS['summary']),
        'color' => $s['color'],
        'language' => isLanguage($language) ? $language : substr($language, 0, 2),
        'avatar' => ($s['avatar'] ? wp_get_attachment_url($s['avatar']) : '') ?: get_site_icon_url(512),
        'avatar_shape' => $s['avatar_shape'],
        'banner' => $s['banner'] ? (string) wp_get_attachment_url($s['banner']) : '',
    ];
}

/** Our part of host-meta.json: ['properties' => …, 'links' => […]]. */
function profileDocument(array $s): array
{
    $v = profileValues($s);
    $properties = array_filter([
        NS . 'profile-type' => $v['type'], NS . 'name' => $v['name'], NS . 'title' => $v['title'], NS . 'summary' => $v['summary'],
        NS . 'theme-color' => $v['color'], NS . 'language' => $v['language'], NS . 'avatar' => $v['avatar'],
        // `rounded` is the default.
        NS . 'avatar-shape' => $v['avatar'] && $v['avatar_shape'] !== 'rounded' ? $v['avatar_shape'] : '',
        NS . 'banner' => $v['banner'], NS . 'redirect-profile' => $s['redirect'],
    ], fn($p) => $p !== '');

    $links = [];
    foreach (feeds($s) as $f)
        if ($f['listed']) {
            $props = array_filter([NS . 'layout' => $f['layout'], NS . 'orientation' => $f['layout'] ? $f['orientation'] : '', NS . 'replaces' => implode(' ', $f['replaces'] ?? [])]);
            $links[] = ['rel' => NS . 'feed', 'type' => $f['type'], 'href' => $f['url'], 'titles' => ['default' => $f['title'] ?: $f['default']]] + ($props ? ['properties' => $props] : []);
        }
    foreach ($s['links'] as $l)
        $links[] = ['rel' => NS . ($l['kind'] === 'profile' ? 'profile-link' : 'web-link'), 'href' => $l['url']] + ($l['label'] !== '' ? ['titles' => ['default' => $l['label']]] : []);
    foreach ($s['backups'] as $url)
        $links[] = ['rel' => NS . 'backup', 'type' => 'application/json', 'href' => $url];
    foreach ($s['formers'] as $origin)
        $links[] = ['rel' => NS . 'former-profile', 'href' => $origin];
    return ['properties' => $properties, 'links' => $links];
}

/** The filter `host_meta`: adds our part to what other plugins have. */
function addToHostMeta(mixed $doc): array
{
    $doc = is_array($doc) ? $doc : [];
    $s = settings();
    if (!$s['profile'])
        return $doc;
    $ours = profileDocument($s);
    $doc['properties'] = $ours['properties'] + (is_array($doc['properties'] ?? null) ? $doc['properties'] : []);
    $doc['links'] = array_merge(is_array($doc['links'] ?? null) ? array_values($doc['links']) : [], $ours['links']);
    return $doc;
}

/** The whole document, with the parts of other plugins. */
function hostMeta(): array
{
    /** This filter is documented in the plugin "host-meta". */
    $doc = apply_filters('host_meta', [], ['well-known' => 'host-meta.json']);
    // An empty list would be written as `[]`, which is no object.
    return empty($doc['properties']) ? array_diff_key($doc, ['properties' => 0]) : $doc;
}

function hostMetaText(): string
{
    return wp_json_encode(hostMeta(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
}

/** Whether the plugin "host-meta" serves the file. */
function hostMetaPluginActive(): bool
{
    return class_exists('Host_Meta\Host_Meta');
}

/**
 * Answers for host-meta.json. It looks at the request's path instead of adding a rewrite rule, so there are no rules to
 * flush. The file belongs to the domain: a site in a folder doesn't have one of its own.
 */
function serveHostMeta(): void
{
    if (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) !== HOST_META_PATH || hostMetaPluginActive() || !settings()['profile'])
        return;
    serveDocument(hostMetaText(), 'application/json; charset=utf-8', 300);
}

/** Ends the request with a public document, or with 304 if the client has it. */
function serveDocument(string $body, string $type, int $maxAge): never
{
    $etag = '"' . substr(sha1($body), 0, 16) . '"';
    $same = trim(preg_replace('#^W/#', '', wp_unslash($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''))) === $etag;
    status_header($same ? 304 : 200);
    header('Access-Control-Allow-Origin: *');
    header("Cache-Control: public, max-age=$maxAge");
    header("ETag: $etag");
    if (!$same) {
        header("Content-Type: $type");
        header('X-Content-Type-Options: nosniff');
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD')
            echo $body;
    }
    exit;
}
