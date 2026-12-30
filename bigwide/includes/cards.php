<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * Card feeds (Card Feeds): in a feed that is set to cards, every item lists its photos, videos and audio clips as Media
 * RSS, and its body starts with them as fallback HTML, followed by the text. Other feeds stay as they are, also with the
 * same posts: in an article, the pictures belong where the author put them.
 */

function initCards(): void
{
    // After WordPress's own filters.
    add_filter('the_content_feed', __NAMESPACE__ . '\cardContent', 100);
    add_filter('the_excerpt_rss', __NAMESPACE__ . '\cardExcerpt', 100);
    add_action('rss2_item', __NAMESPACE__ . '\printCardMedia');
}

/** Whether this request is for a card feed, and the current post may be shown. */
function isCard(): bool
{
    return is_feed() && (currentFeed()['layout'] ?? '') === 'cards' && get_post() && !post_password_required();
}

/** The current post, split into its media and its text (splitMedia). $html is its content, if it was rendered already. */
function cardItem(?string $html = null): array
{
    static $items = [];
    $id = get_the_ID();
    if ($html === null && isset($items[$id]))
        return $items[$id];
    $item = splitMedia($html ?? apply_filters('the_content', get_the_content()));
    // A photo post may have its photo only as featured image.
    if (!$item['media'] && ($image = (int) get_post_thumbnail_id()) && $files = imageFiles($image))
        $item['media'] = [['kind' => 'image', 'alternates' => $files, 'thumbnails' => [], 'captions' => [],
            'description' => cleanLine(get_post_meta($image, '_wp_attachment_image_alt', true), 1000)]];
    // Only one is needed at a time.
    $items = [$id => $item];
    return $item;
}

/** <content:encoded>: the fallback, then the text. */
function cardContent(string $html): string
{
    if (!isCard())
        return $html;
    $item = cardItem(emojiText($html));
    return fallbackHtml($item['media']) . $item['html'];
}

/** WordPress makes images of emoji in feeds. Cards show no images in their text, so they become characters again. */
function emojiText(string $html): string
{
    return preg_replace_callback('/<img\b[^>]*\bclass="(?:wp-smiley|emoji)"[^>]*>/', fn($m) => preg_match('/\balt="([^"]*)"/', $m[0], $alt) ? $alt[1] : '', $html) ?? $html;
}

/** <description> gets the fallback, too: it is the only body in feeds with excerpts. */
function cardExcerpt(string $excerpt): string
{
    return isCard() ? fallbackHtml(cardItem()['media']) . $excerpt : $excerpt;
}

/** HTML attributes, without the empty ones. */
function attributes(array $attributes): string
{
    $out = '';
    foreach ($attributes as $name => $v)
        if ($v !== '' && $v !== 0)
            $out .= " $name=\"" . esc_attr($v) . '"';
    return $out;
}

/** The media as HTML that every reader shows, unless it supports the extension `multimedia` (Fallback HTML). */
function fallbackHtml(array $media): string
{
    $out = '';
    foreach ($media as $m) {
        $default = $m['alternates'][0];
        if ($m['kind'] === 'image') {
            $srcset = array_map(fn($f) => esc_url_raw($f['url']) . " {$f['width']}w", array_filter($m['alternates'], fn($f) => $f['width']));
            // Images need an alt attribute, also an empty one.
            $out .= '<img src="' . esc_attr($default['url']) . '" alt="' . esc_attr($m['description']) . '"'
                . attributes(['width' => $default['width'], 'height' => $default['height'], 'srcset' => count($srcset) > 1 ? implode(', ', $srcset) : '']) . '>';
            continue;
        }
        $out .= "<{$m['kind']} controls" . attributes(['width' => $default['width'], 'height' => $default['height'],
            'poster' => $m['kind'] === 'video' ? $m['thumbnails'][0]['url'] ?? '' : '', 'aria-label' => $m['description']]) . '>';
        foreach ($m['alternates'] as $f)
            $out .= '<source' . attributes(['src' => $f['url'], 'type' => $f['type']]) . '>';
        foreach ($m['captions'] as $c)
            $out .= '<track kind="captions"' . attributes(['src' => $c['url'], 'srclang' => $c['language'], 'label' => $c['label']]) . '>';
        $out .= "</{$m['kind']}>";
    }
    return $out === '' ? '' : "<div class=\"without-extension-multimedia\">$out</div>\n";
}

/** The item's Media RSS: a <media:group> for each medium, and the featured image as the item's thumbnail. */
function printCardMedia(): void
{
    if (!isCard())
        return;
    $xml = fn(array $attributes) => implode('', array_map(fn($k, $v) => $v === '' || $v === 0 ? '' : " $k=\"" . esc_xml((string) $v) . '"', array_keys($attributes), $attributes));
    $out = '';
    $media = cardItem()['media'];
    foreach ($media as $m) {
        $out .= "<media:group>\n";
        foreach ($m['alternates'] as $i => $f)
            $out .= '<media:content' . $xml(['url' => $f['url'], 'type' => $f['type'], 'medium' => $m['kind'], 'width' => $f['width'], 'height' => $f['height'],
                'duration' => $f['duration'], 'fileSize' => $f['size'], 'isDefault' => $i ? '' : 'true']) . "/>\n";
        foreach ($m['thumbnails'] as $f)
            $out .= '<media:thumbnail' . $xml(['url' => $f['url'], 'width' => $f['width'], 'height' => $f['height']]) . "/>\n";
        foreach ($m['captions'] as $c)
            $out .= '<media:subTitle' . $xml(['type' => 'text/vtt', 'lang' => $c['language'], 'href' => $c['url']]) . "/>\n";
        if ($m['description'] !== '')
            $out .= '<media:description>' . esc_xml($m['description']) . "</media:description>\n";
        $out .= "</media:group>\n";
    }
    $featured = $media && ($id = (int) get_post_thumbnail_id()) ? imageFiles($id) : [];
    if ($featured) {
        // The smallest that is sharp in a grid of thumbnails.
        usort($featured, fn($a, $b) => $a['width'] <=> $b['width']);
        $f = array_values(array_filter($featured, fn($f) => $f['width'] >= 600))[0] ?? end($featured);
        $out .= '<media:thumbnail' . $xml(['url' => $f['url'], 'width' => $f['width'], 'height' => $f['height']]) . "/>\n";
    }
    echo $out;
}
