<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * Finds the photos, videos and audio clips in a post's finished HTML and takes them out of it. Working on the HTML, not
 * on blocks, covers blocks, the classic editor, shortcodes and the galleries of other plugins alike.
 *
 * A medium is ['kind' => 'image' | 'video' | 'audio', 'alternates' => […], 'thumbnails' => […], 'captions' => […],
 * 'description' => string]. An alternate or thumbnail is ['url', 'type', 'width', 'height', 'duration', 'size'], with 0
 * or '' for what isn't known. The first alternate is the default.
 */

/** Card Feeds: publishers should give at most 20 media per item. The rest stays in the text. */
const MAX_MEDIA = 20;
/** Smaller images are icons and tracking pixels, which stay in the text. */
const MIN_IMAGE_SIDE = 50;
/** Elements that count as content even without text. */
const CONTENT_ELEMENTS = ['img', 'video', 'audio', 'iframe', 'embed', 'object', 'svg', 'canvas', 'table', 'hr', 'input', 'math'];
/** Types of streams, which WordPress doesn't know. */
const STREAM_TYPES = ['m3u8' => 'application/vnd.apple.mpegurl', 'mpd' => 'application/dash+xml'];

/**
 * Splits the HTML of a post: ['media' => the media, in order, 'html' => the rest]. Captions stay in the text, as
 * paragraphs. HTML without media is returned as it is.
 */
function splitMedia(string $html): array
{
    if (!preg_match('/<(img|video|audio)\b/i', $html) || !class_exists('DOMDocument'))
        return ['media' => [], 'html' => $html];
    $doc = new \DOMDocument();
    $before = libxml_use_internal_errors(true);
    $doc->loadHTML('<html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $html . '</body></html>', LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($before);
    $body = $doc->getElementsByTagName('body')->item(0);
    if (!$body)
        return ['media' => [], 'html' => $html];

    $media = [];
    foreach (iterator_to_array((new \DOMXPath($doc))->query('.//img | .//video | .//audio', $body)) as $e) {
        // An image inside a video or audio element is its fallback for old browsers.
        if ($e->nodeName === 'img' && (closest($e, ['video', 'audio']) || isIcon($e)))
            continue;
        $m = $e->nodeName === 'img' ? imageMedium($e) : playerMedium($e);
        // The same picture twice is usually a lazy-loading plugin's <noscript> copy.
        $key = $m ? $m['alternates'][0]['url'] : null;
        if (!$m || (!isset($media[$key]) && count($media) >= MAX_MEDIA))
            continue;
        $media[$key] ??= $m;
        removeWithWrappers(closest($e, ['picture']) ?? $e, $body);
    }
    if (!$media)
        return ['media' => [], 'html' => $html];
    unwrapFigures($body);
    return ['media' => array_values($media), 'html' => trim(implode('', array_map(fn($n) => $doc->saveHTML($n), iterator_to_array($body->childNodes))))];
}

function closest(\DOMNode $e, array $names): ?\DOMElement
{
    for ($p = $e->parentNode; $p instanceof \DOMElement; $p = $p->parentNode)
        if (in_array($p->nodeName, $names, true))
            return $p;
    return null;
}

/** Smileys, emoji and tiny images are part of the text. */
function isIcon(\DOMElement $img): bool
{
    if (preg_match('/(^|\s)(wp-smiley|emoji)(\s|$)/', $img->getAttribute('class')))
        return true;
    foreach (['width', 'height'] as $a)
        if (ctype_digit($v = $img->getAttribute($a)) && $v < MIN_IMAGE_SIDE)
            return true;
    return false;
}

function hasContent(\DOMNode $e): bool
{
    if (trim(str_replace("\u{a0}", ' ', $e->textContent)) !== '')
        return true;
    foreach ($e instanceof \DOMElement ? $e->getElementsByTagName('*') : [] as $c)
        if (in_array($c->nodeName, CONTENT_ELEMENTS, true))
            return true;
    return false;
}

/** Removes an element, and the elements around it that are empty without it. */
function removeWithWrappers(\DOMElement $e, \DOMElement $root): void
{
    do {
        $parent = $e->parentNode;
        $parent?->removeChild($e);
        $e = $parent;
    } while ($e instanceof \DOMElement && $e !== $root && !hasContent($e));
}

/** Figures that have only their caption left become paragraphs. */
function unwrapFigures(\DOMElement $root): void
{
    // The inner ones first: a gallery is a figure of figures.
    foreach (array_reverse(iterator_to_array($root->getElementsByTagName('figure'))) as $figure) {
        foreach ($figure->getElementsByTagName('*') as $c)
            if (in_array($c->nodeName, [...CONTENT_ELEMENTS, 'blockquote', 'pre', 'ul', 'ol'], true))
                continue 2;
        foreach (iterator_to_array($figure->childNodes) as $child) {
            if ($child->nodeName === 'figcaption') {
                $p = $root->ownerDocument->createElement('p');
                while ($child->firstChild)
                    $p->appendChild($child->firstChild);
                $child = $p;
            }
            $figure->parentNode->insertBefore($child, $figure);
        }
        $figure->parentNode->removeChild($figure);
    }
}

/** An absolute http(s) URL of the page, or ''. */
function mediaUrl(string $url): string
{
    $url = trim($url);
    if (str_starts_with($url, '//'))
        $url = (is_ssl() ? 'https:' : 'http:') . $url;
    elseif (str_starts_with($url, '/'))
        $url = preg_replace('#^(https?://[^/]+).*$#', '$1', home_url('/')) . $url;
    // The shortcodes add ?_=1 to the addresses of videos and audio.
    return cleanUrl(preg_replace('/\?_=\d+$/D', '', $url));
}

/** The name of a file without its extension and the parts that WordPress adds: photo-300x200.jpg, photo-scaled.jpg. */
function fileStem(string $url): string
{
    return preg_replace('/(-\d+x\d+|-scaled)$/D', '', pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_FILENAME));
}

/** The attachment that a URL of the page shows; $hint is the id that the HTML names, which can be wrong after an import. */
function attachmentOf(string $url, int $hint = 0): int
{
    $full = $hint ? wp_get_attachment_url($hint) : false;
    if ($full && fileStem($full) === fileStem($url))
        return $hint;
    $original = preg_replace('/-\d+x\d+(\.\w+)$/D', '$1', $url);
    foreach (array_unique([$url, $original, preg_replace('/(\.\w+)$/D', '-scaled$1', $original)]) as $candidate)
        if ($id = attachment_url_to_postid($candidate))
            return $id;
    return 0;
}

function fileType(string $url): string
{
    $path = (string) parse_url($url, PHP_URL_PATH);
    return STREAM_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? (wp_check_filetype($path)['type'] ?: '');
}

function mediaFile(string $url, string $type = '', int $width = 0, int $height = 0, int $duration = 0, int $size = 0): array
{
    return ['url' => $url, 'type' => $type ?: fileType($url), 'width' => $width, 'height' => $height, 'duration' => $duration, 'size' => $size];
}

/**
 * The files of an image of the media library, in all sizes that show the whole image. The default comes first: the
 * smallest that is at least 1000 pixels wide, sharp enough for phones and most columns, else the largest.
 */
function imageFiles(int $id): array
{
    $url = wp_get_attachment_url($id);
    $meta = wp_get_attachment_metadata($id);
    if (!$url || empty($meta['width']) || empty($meta['height']))
        return $url ? [mediaFile($url, (string) get_post_mime_type($id))] : [];
    $files = [$meta['width'] => mediaFile($url, (string) get_post_mime_type($id), $meta['width'], $meta['height'], 0, (int) ($meta['filesize'] ?? 0))];
    foreach (is_array($meta['sizes'] ?? null) ? $meta['sizes'] : [] as $s)
        // Sizes with another shape are cut, like WordPress's thumbnails. A pixel of rounding is fine.
        if (!empty($s['file']) && !empty($s['width']) && !empty($s['height']) && abs($s['width'] * $meta['height'] / $meta['width'] - $s['height']) <= 1.5)
            $files[$s['width']] ??= mediaFile(substr($url, 0, strrpos($url, '/') + 1) . $s['file'], $s['mime-type'] ?? '', $s['width'], $s['height'], 0, (int) ($s['filesize'] ?? 0));
    ksort($files);
    $default = array_key_last($files);
    foreach (array_keys($files) as $width)
        if ($width >= 1000) {
            $default = $width;
            break;
        }
    return [$files[$default], ...array_values(array_diff_key($files, [$default => 0]))];
}

/** The text of the caption that belongs to an element. */
function captionOf(\DOMElement $e): string
{
    $caption = closest($e, ['figure'])?->getElementsByTagName('figcaption')->item(0);
    return $caption ? cleanLine(preg_replace('/\s+/u', ' ', $caption->textContent), 1000) : '';
}

function imageMedium(\DOMElement $img): ?array
{
    $url = mediaUrl($img->getAttribute('src'));
    // Lazy-loading plugins put a placeholder into src.
    if ($url === '' && ($lazy = $img->getAttribute('data-src')))
        $url = mediaUrl($lazy);
    if ($url === '')
        return null;
    $hint = preg_match('/(?:^|\s)wp-image-(\d+)(?:\s|$)/', $img->getAttribute('class'), $m) ? (int) $m[1] : (int) $img->getAttribute('data-id');
    $id = attachmentOf($url, $hint);
    $files = $id && wp_attachment_is_image($id) ? imageFiles($id) : [];
    $alt = $img->getAttribute('alt') ?: ($files ? (string) get_post_meta($id, '_wp_attachment_image_alt', true) : '');
    return [
        'kind' => 'image',
        'alternates' => $files ?: [mediaFile($url, '', (int) $img->getAttribute('width'), (int) $img->getAttribute('height'))],
        'thumbnails' => [], 'captions' => [],
        'description' => cleanLine($alt, 1000) ?: captionOf($img),
    ];
}

/** A video or audio element. */
function playerMedium(\DOMElement $e): ?array
{
    $kind = $e->nodeName;
    $sources = $e->getAttribute('src') !== '' ? [$e] : iterator_to_array($e->getElementsByTagName('source'));
    $files = [];
    $attachment = 0;
    foreach ($sources as $s) {
        $url = mediaUrl($s->getAttribute('src'));
        if ($url === '' || isset($files[$url]))
            continue;
        $id = attachmentOf($url);
        $attachment = $attachment ?: $id;
        $meta = $id ? wp_get_attachment_metadata($id) : [];
        $known = fn(string $k) => $kind === 'video' ? (int) (($meta[$k] ?? 0) ?: $e->getAttribute($k)) : 0;
        $type = $id ? (string) get_post_mime_type($id) : trim(explode(';', $s->getAttribute('type'))[0]);
        $files[$url] = mediaFile($url, $type, $known('width'), $known('height'), (int) ($meta['length'] ?? 0), (int) ($meta['filesize'] ?? 0));
    }
    if (!$files)
        return null;

    $poster = mediaUrl($e->getAttribute('poster'));
    // The media library has cover pictures for audio and video files, as their featured images.
    $image = $poster !== '' ? attachmentOf($poster) : ($attachment ? (int) get_post_thumbnail_id($attachment) : 0);
    $captions = [];
    foreach ($e->getElementsByTagName('track') as $t)
        if (in_array(strtolower($t->getAttribute('kind') ?: 'subtitles'), ['subtitles', 'captions'], true) && ($url = mediaUrl($t->getAttribute('src'))) !== '')
            $captions[] = ['url' => $url, 'language' => $t->getAttribute('srclang'), 'label' => $t->getAttribute('label')];
    return [
        'kind' => $kind, 'alternates' => array_values($files), 'captions' => $captions,
        'thumbnails' => ($image ? imageFiles($image) : []) ?: ($poster !== '' ? [mediaFile($poster)] : []),
        'description' => cleanLine($e->getAttribute('aria-label'), 1000) ?: captionOf($e),
    ];
}
