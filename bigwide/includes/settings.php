<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * The settings, in the option `bigwide`. They are plain values, never the names of host-meta.json: Site Profiles will
 * change these names, and the file is generated from the settings on every request (hostmeta.php).
 */

const OPTION = 'bigwide';
const PROFILE_TYPES = ['person', 'publication', 'organization', 'forum', 'app'];
const AVATAR_SHAPES = ['circle', 'rounded', 'square'];
const LAYOUTS = ['cards', 'list'];
const ORIENTATIONS = ['portrait', 'landscape'];
/** Text fields and their longest values, as in Masthead. */
const TEXT_FIELDS = ['name' => 200, 'title' => 200, 'summary' => 300];
const MAX_LABEL = 200;
const MAX_FEEDS = 100;
const MAX_LINKS = 50;
const MAX_BACKUPS = 10;
const MAX_FORMERS = 20;
/** Former addresses per feed. */
const MAX_REPLACED = 10;
/**
 * The images: `ratio` is width / height, `width` and `height` the size that the cropper makes, `min` the smallest
 * width to publish (Site Profiles), `minSource` the narrowest part of a picture that may be cut out and scaled up.
 */
const IMAGES = [
    'avatar' => ['ratio' => 1, 'width' => 800, 'height' => 800, 'min' => 400, 'minSource' => 400],
    'banner' => ['ratio' => 5, 'width' => 2500, 'height' => 500, 'min' => 2500, 'minSource' => 800],
];

const DEFAULTS = [
    // Whether the profile and the handle in the feeds are published.
    'profile' => true,
    'type' => '', 'name' => '', 'title' => '', 'summary' => '', 'color' => '', 'language' => '',
    // Attachment ids.
    'avatar' => 0, 'avatar_shape' => 'rounded', 'banner' => 0,
    'feeds' => [['source' => 'main', 'title' => '', 'listed' => true, 'layout' => '', 'orientation' => '']],
    'links' => [],
    // The addresses of backup files on other domains.
    'backups' => [],
    // Moving to another domain: where the profile redirects to, and its former domains, as `https://<domain>/`.
    'redirect' => '', 'formers' => [],
    // Whether comments from other domains are taken, and the emoji that are taken as reactions.
    'comments' => false, 'reactions' => '👍❤️😂😮',
    // For how many minutes authors on other domains may edit and delete a published comment: 0 = never, null = without a limit.
    'edit_minutes' => null, 'delete_minutes' => null,
    // Whether the website shows the counts of reactions below posts and comments.
    'show_reactions' => true,
    // Whether mentions and shares are taken, and announced by e-mail.
    'mentions' => false, 'mention_email' => true,
    // When the settings changed, a Unix timestamp: feeds change with them.
    'changed' => 0,
];

function settings(): array
{
    return unpackData(get_option(OPTION)) + DEFAULTS;
}

/** Returns whether the settings are stored now. */
function saveSettings(array $settings): bool
{
    $data = packData(['changed' => time()] + $settings);
    update_option(OPTION, $data);
    return get_option(OPTION) === $data;
}

/**
 * Data as JSON in ASCII. The tables of older sites have the charset `utf8`, which has no emoji, and WordPress then
 * refuses to write a value with one as a whole, without an error.
 */
function packData(array $data): string
{
    return wp_json_encode($data);
}

/** What packData() made; also an array, which versions before 0.2.1 stored. */
function unpackData(mixed $data): array
{
    $data = is_string($data) ? json_decode($data, true) : $data;
    return is_array($data) ? $data : [];
}

/** HTML for a column, with emoji as character references if it can't store them. */
function fitColumn(string $html, string $table, string $column): string
{
    global $wpdb;
    return in_array($wpdb->get_col_charset($table, $column), ['utf8', 'utf8mb3'], true)
        ? preg_replace_callback('/[\x{10000}-\x{10FFFF}]/u', fn($m) => '&#x' . ltrim(bin2hex(iconv('UTF-8', 'UTF-32BE', $m[0])), '0') . ';', $html) : $html;
}

/** One line of plain text without control characters, at most $max characters. */
function cleanLine(mixed $v, int $max): string
{
    if (!is_scalar($v))
        return '';
    $v = preg_replace('/[\p{Cc}\x{2028}\x{2029}]+/u', ' ', wp_check_invalid_utf8((string) $v));
    return trim(mb_substr(trim((string) $v), 0, $max));
}

/** Text that WordPress stores with HTML entities (the site title, the names of categories), as plain text. */
function plainText(string $s): string
{
    return html_entity_decode(wp_strip_all_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** BCP 47 in practice: a language, optionally script, region and variants. */
function isLanguage(string $v): bool
{
    return (bool) preg_match('/^[a-z]{2,3}(-[a-z]{4})?(-([a-z]{2}|\d{3}))?(-([a-z\d]{5,8}|\d[a-z\d]{3}))*$/iD', $v);
}

function oneOf(mixed $v, array $allowed): string
{
    return in_array($v, $allowed, true) ? $v : '';
}

/** An absolute http(s) URL without credentials, or ''. */
function cleanUrl(mixed $v, array $schemes = ['http', 'https']): string
{
    if (!is_string($v) || strlen($v = trim($v)) > 2048)
        return '';
    $p = parse_url($v);
    return $p && in_array(strtolower($p['scheme'] ?? ''), $schemes, true) && ($p['host'] ?? '') !== '' && !isset($p['user']) && !isset($p['pass'])
        ? sanitize_url($v, $schemes) : '';
}

/**
 * The address of a backup file (Site Profiles, "Moving to another domain"), or '' if it can't be one: it needs https,
 * and must not be on the site's own domain, with which it would be lost.
 */
function backupUrl(string $v): string
{
    $url = cleanUrl($v, ['https']);
    $host = rtrim(strtolower((string) parse_url($url, PHP_URL_HOST)), '.');
    $own = strtolower((string) parse_url(home_url(), PHP_URL_HOST));
    return $url === '' || str_contains($url, '#') || str_ends_with(".$host", ".$own") ? '' : $url;
}

/** What a backup file for a domain says as long as nothing has happened. admin.js makes the other ones. */
function backupFile(string $origin): string
{
    return wp_json_encode(['subject' => $origin, 'links' => [['rel' => NS . 'primary', 'href' => $origin]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

/** The profile address `https://<domain>/` for a domain, a handle or a URL, or '' if it is none. */
function profileOrigin(mixed $v): string
{
    if (!is_string($v))
        return '';
    $v = ltrim(trim($v), '@');
    $p = parse_url(str_contains($v, '://') ? $v : "https://$v");
    if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || isset($p['port']) || isset($p['user']) || isset($p['query']) || isset($p['fragment'])
        || !in_array($p['path'] ?? '/', ['', '/'], true))
        return '';
    $host = asciiHost($p['host'] ?? '');
    return $host === '' ? '' : "https://$host/";
}

/** The other domain of a move (Site Profiles, "Moving to another domain") as `https://<domain>/`, or '' if it is none or this site's. */
function moveOrigin(mixed $v): string
{
    $bare = fn(string $url) => preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    $origin = profileOrigin($v);
    return $origin !== '' && $bare($origin) !== $bare(home_url()) ? $origin : '';
}

/** The former address of a feed, or '' if it can't be one: it was on another domain than this site. */
function replacedUrl(string $v): string
{
    $url = cleanUrl($v);
    return $url === '' || str_contains($url, '#') || moveOrigin('https://' . parse_url($url, PHP_URL_HOST)) === '' ? '' : $url;
}

/** A domain in lowercase ASCII, or '' if it isn't one. */
function asciiHost(string $host): string
{
    if (preg_match('/[^\x00-\x7f]/', $host))
        $host = function_exists('idn_to_ascii') ? (string) idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) : '';
    $host = strtolower($host);
    return strlen($host) <= 253 && preg_match('/^([a-z\d]([a-z\d-]{0,61}[a-z\d])?\.)+[a-z]([a-z\d-]{0,61}[a-z\d])?$/D', $host) ? $host : '';
}

/** Why the attachment can't be used as `avatar` or `banner`; null if it can. */
function imageProblem(string $slot, int $id): ?string
{
    $spec = IMAGES[$slot];
    $meta = wp_attachment_is_image($id) ? wp_get_attachment_metadata($id) : null;
    if (empty($meta['width']) || empty($meta['height']))
        return $slot === 'avatar' ? __('The avatar is not an image from the media library.', 'bigwide') : __('The banner is not an image from the media library.', 'bigwide');
    if ($meta['width'] < $spec['min'] || abs($meta['width'] / $meta['height'] / $spec['ratio'] - 1) > .01)
        return $slot === 'avatar'
            ? __('The avatar must be square and at least 400 pixels wide.', 'bigwide')
            : __('The banner must be five times as wide as high, and at least 2500 × 500 pixels.', 'bigwide');
    return null;
}

/**
 * The settings from the form's fields. What isn't right keeps its value from $old and adds a message to $errors.
 * Feeds by address are only added by addExternalFeed(); here, they must be in $old.
 */
function cleanSettings(array $in, array $old, array &$errors): array
{
    $out = ['profile' => !empty($in['profile']), 'type' => oneOf($in['type'] ?? '', PROFILE_TYPES), 'avatar_shape' => oneOf($in['avatar_shape'] ?? '', AVATAR_SHAPES) ?: 'rounded'];
    $out += ['mentions' => !empty($in['mentions']), 'mention_email' => !empty($in['mention_email'])];
    $out += ['show_reactions' => !empty($in['show_reactions'])];
    $out += ['comments' => !empty($in['comments']), 'reactions' => implode('', reactionList(is_string($in['reactions'] ?? null) ? $in['reactions'] : ''))];
    if (($out['comments'] || $out['mentions']) && !(extension_loaded('mbstring') && extension_loaded('dom'))) {
        $errors[] = __('Comments and mentions need the PHP extensions “mbstring” and “dom”. Ask your host to turn them on.', 'bigwide');
        $out['comments'] = $out['mentions'] = false;
    }
    foreach (['edit_minutes', 'delete_minutes'] as $f) {
        $v = cleanLine($in[$f] ?? '', 20);
        $out[$f] = $v === '' ? null : (int) $v;
        if ($v !== '' && !preg_match('/^\d{1,8}$/D', $v)) {
            $errors[] = __('The time for editing and deleting comments must be a number of minutes.', 'bigwide');
            $out[$f] = $old[$f];
        }
    }
    foreach (TEXT_FIELDS as $f => $max)
        $out[$f] = cleanLine($in[$f] ?? '', $max);

    $out['color'] = strtolower(cleanLine($in['color'] ?? '', 20));
    if ($out['color'] !== '' && !preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/D', $out['color'])) {
        $errors[] = __('The color must be a hex color like #b0412e.', 'bigwide');
        $out['color'] = $old['color'];
    }
    $out['language'] = cleanLine($in['language'] ?? '', 35);
    if ($out['language'] !== '' && !isLanguage($out['language'])) {
        $errors[] = __('The language must be a language tag like en, de or pt-BR.', 'bigwide');
        $out['language'] = $old['language'];
    }
    foreach (array_keys(IMAGES) as $slot) {
        $id = absint($in[$slot] ?? 0);
        // An image that was fine when it was chosen isn't checked again, so that a deleted one doesn't block the form.
        $problem = $id && $id !== $old[$slot] ? imageProblem($slot, $id) : null;
        if ($problem)
            $errors[] = $problem;
        $out[$slot] = $problem ? $old[$slot] : $id;
    }

    $external = array_column(array_filter($old['feeds'], fn($f) => $f['source'] === 'url'), null, 'url');
    $out['feeds'] = $seen = $replaced = [];
    foreach (is_array($in['feeds'] ?? null) ? $in['feeds'] : [] as $f) {
        if (!is_array($f) || !is_string($f['source'] ?? null) || !empty($f['remove']))
            continue;
        $feed = $f['source'] === 'url' ? $external[is_string($f['url'] ?? null) ? $f['url'] : ''] ?? null : (localFeed($f['source']) ? ['source' => $f['source']] : null);
        $key = $feed['url'] ?? $f['source'];
        if (!$feed || isset($seen[$key]) || count($out['feeds']) >= MAX_FEEDS)
            continue;
        $seen[$key] = true;
        $feed = ['title' => cleanLine($f['title'] ?? '', MAX_LABEL), 'listed' => !empty($f['listed'])] + $feed;
        if ($f['source'] !== 'url') {
            // One menu: '', 'cards', 'cards portrait', 'cards landscape' or 'list'.
            [$layout, $orientation] = explode(' ', is_string($f['layout'] ?? null) ? $f['layout'] : '') + ['', ''];
            $feed['layout'] = oneOf($layout, LAYOUTS);
            $feed['orientation'] = $feed['layout'] === 'cards' ? oneOf($orientation, ORIENTATIONS) : '';
        }
        // Former addresses, one per line; each has one feed that replaces it.
        unset($feed['replaces']);
        $former = $f['replaces'] ?? '';
        foreach (preg_split('/\s+/', is_array($former) ? implode(' ', $former) : (is_string($former) ? $former : ''), -1, PREG_SPLIT_NO_EMPTY) as $address) {
            $url = replacedUrl($address);
            if ($url === '')
                /* translators: %s: what the user entered */
                $errors[] = sprintf(__('“%s” can’t be the former address of a feed. Enter the full address, with https://, that it had on your former domain.', 'bigwide'), cleanLine($address, 200));
            elseif (($replaced[$url] ?? $key) !== $key)
                /* translators: %s: a URL */
                $errors[] = sprintf(__('%s is the former address of two feeds. Only the first one keeps it.', 'bigwide'), $url);
            elseif (!isset($replaced[$url]) && count($feed['replaces'] ?? []) < MAX_REPLACED) {
                $replaced[$url] = $key;
                $feed['replaces'][] = $url;
            }
        }
        $out['feeds'][] = $feed;
    }

    $out['links'] = $seen = [];
    foreach (is_array($in['links'] ?? null) ? $in['links'] : [] as $l) {
        $address = is_array($l) ? cleanLine($l['url'] ?? '', 2048) : '';
        if ($address === '')
            continue;
        $kind = ($l['kind'] ?? '') === 'profile' ? 'profile' : 'web';
        $url = $kind === 'profile' ? profileOrigin($address) : cleanUrl(str_contains($address, '://') ? $address : "https://$address");
        if ($url === '')
            $errors[] = sprintf($kind === 'profile'
                /* translators: %s: what the user entered */
                ? __('“%s” is not a domain. A profile link needs only the domain, like club.example.org.', 'bigwide')
                /* translators: %s: what the user entered */
                : __('“%s” is not a web address.', 'bigwide'), $address);
        elseif (!isset($seen[$url]) && count($out['links']) < MAX_LINKS) {
            $seen[$url] = true;
            $out['links'][] = ['kind' => $kind, 'url' => $url, 'label' => cleanLine($l['label'] ?? '', MAX_LABEL)];
        }
    }

    $out['backups'] = [];
    // One address per line.
    foreach (preg_split('/\s+/', is_string($in['backups'] ?? null) ? $in['backups'] : '', -1, PREG_SPLIT_NO_EMPTY) as $address) {
        $url = backupUrl($address);
        if ($url === '')
            /* translators: %s: what the user entered */
            $errors[] = sprintf(__('“%s” can’t be a backup file. It needs an address with https:// on another domain than this site.', 'bigwide'), cleanLine($address, 200));
        elseif (!in_array($url, $out['backups'], true) && count($out['backups']) < MAX_BACKUPS)
            $out['backups'][] = $url;
    }

    /* translators: %s: what the user entered */
    $noDomain = __('“%s” is not another domain. Enter only the domain, like example.com.', 'bigwide');
    $address = cleanLine($in['redirect'] ?? '', 2048);
    $out['redirect'] = moveOrigin($address);
    if ($address !== '' && $out['redirect'] === '')
        $errors[] = sprintf($noDomain, $address);
    $out['formers'] = [];
    foreach (preg_split('/\s+/', is_string($in['formers'] ?? null) ? $in['formers'] : '', -1, PREG_SPLIT_NO_EMPTY) as $address) {
        $origin = moveOrigin($address);
        if ($origin === '')
            $errors[] = sprintf($noDomain, cleanLine($address, 200));
        // Moving back: the old redirect has to go, or readers would go in a circle.
        elseif ($origin === $out['redirect'] && $origin === ($old['redirect'] ?? '') && !in_array($origin, $old['formers'] ?? [], true))
            /* translators: %s: a domain */
            $errors[] = sprintf(__('The profile redirects to %s. Remove the redirect before you add it as a former domain.', 'bigwide'), parse_url($origin, PHP_URL_HOST));
        elseif (!in_array($origin, $out['formers'], true) && count($out['formers']) < MAX_FORMERS)
            $out['formers'][] = $origin;
    }
    return $out + $old;
}
