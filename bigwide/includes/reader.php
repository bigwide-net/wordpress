<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * Reads the posts that webmentions name: fetches them with limits, parses JSON Feed, RSS 2.0 and HTML pages (h-entry)
 * into one shape, and finds an item by its id, also on further pages of a feed (Feed Submissions "Archived items").
 * Mostly from pups-php's feeds.php and content.php.
 *
 * A feed: ['url', 'title', 'account', 'submissions' (bool), 'next' (?string), 'page' (true for an HTML page), 'items'].
 * An item: ['id' (?string), 'url', 'title', 'html', 'text', 'markdown', 'author', 'account', 'inReplyTo', 'date'
 * (?int), 'notifyReplies'].
 */

const SOURCE_MAX_BYTES = 1024 * 1024;
const FETCH_TIMEOUT = 10;
const MAX_REDIRECTS = 3;
/** Pages of a feed searched for an item, the feed itself included (Feed Submissions asks for at least 10). */
const MAX_PAGES = 11;
const NS_RM = ['https://rssmention.bigwide.net/', 'http://rssmention.bigwide.net/'];
const NS_ATOM = 'http://www.w3.org/2005/Atom';

/** Control and invisible characters; tabs and line breaks are separate. */
const UNSAFE = '[\x{0000}-\x{001f}\x{007f}-\x{009f}\x{061c}\x{200b}\x{200e}\x{200f}\x{202a}-\x{202e}\x{2060}-\x{2069}\x{fdd0}-\x{fdef}\x{feff}\x{fff0}-\x{ffff}]';
/** Elements that separate words in the visible text. */
const BLOCK_TAGS = ['address', 'article', 'aside', 'blockquote', 'br', 'dd', 'div', 'dl', 'dt', 'figcaption', 'figure', 'footer',
    'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'td', 'th', 'tr', 'ul'];
/** Elements whose content is never shown. */
const HIDDEN_TAGS = ['script', 'style', 'template', 'noscript', 'iframe', 'object', 'embed', 'svg', 'math', 'head', 'title', 'select', 'textarea', 'button'];
/**
 * A handle (Mentions "Handles"): `@` and a host name of at least two labels, the last one starting with a letter; no
 * e-mail addresses, fediverse addresses or paths. `@a.example/@b.example` names both.
 */
const HANDLE_HOST = '(?:[\p{L}\p{N}](?:[\p{L}\p{M}\p{N}-]*[\p{L}\p{M}\p{N}])?\.)+\p{L}(?:[\p{L}\p{M}\p{N}-]*[\p{L}\p{M}\p{N}])?';
const HANDLE_RE = '/(?:^|(?<=[\s\p{P}\p{S}]))(?<![._\-+\/@])@(' . HANDLE_HOST . '(?:\/@' . HANDLE_HOST . ')*)(?![\p{L}\p{M}\p{N}_\-\/@]|\.[\p{L}\p{N}])/u';

/** A document that can't be read. `status`: the HTTP status it answered, if any. */
final class FetchError extends \Exception
{
    public function __construct(string $message, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}

// ---- Addresses ----

function ownHost(): string
{
    $host = (string) parse_url(home_url('/'), PHP_URL_HOST);
    return asciiHost($host) ?: strtolower($host);
}

/** The host of a URL in ASCII, or '' if it isn't a domain. */
function urlHost(?string $url): string
{
    return asciiHost((string) parse_url((string) $url, PHP_URL_HOST));
}

/** The host of a socialspec account such as `@alice.example.com`, or ''. */
function accountHost(?string $account): string
{
    return str_starts_with($account = trim((string) $account), '@') ? asciiHost(substr($account, 1)) : '';
}

/** Splits `feed URL#id` into the URL and the decoded id (null without a fragment). */
function splitRef(string $ref): array
{
    $parts = explode('#', $ref, 2);
    return [$parts[0], ($parts[1] ?? '') !== '' ? rawurldecode($parts[1]) : null];
}

/** The address of a feed's item (Sharing and Linking "Links to feeds and feed items"). */
function itemAddress(string $feedUrl, string $id): string
{
    return "$feedUrl#" . preg_replace_callback('/[^A-Za-z0-9\-._~\/?:@!$&\'()*+,;=]/', fn($m) => rawurlencode($m[0]), $id);
}

/** Resolves a URL from a document (a redirect, next_url) against the document's URL. */
function resolveUrl(string $base, string $ref): string
{
    return \WP_Http::make_absolute_url($ref, $base);
}

// ---- Text ----

/** Replaces invalid UTF-8 with U+FFFD. */
function scrub(string $s): string
{
    return preg_match('//u', $s) ? $s : htmlspecialchars_decode(htmlspecialchars($s, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
}

/** Multi-line text without control and invisible characters. */
function cleanText(string $s): string
{
    return preg_replace('/(?![\t\n\r])' . UNSAFE . '/u', '', scrub($s));
}

/** One line: whitespace collapsed, unsafe characters removed. */
function visible(string $s): string
{
    return trim(preg_replace('/\s+/u', ' ', preg_replace('/' . UNSAFE . '/u', ' ', scrub($s))));
}

function classes(\DOMElement $e): array
{
    return preg_split('/\s+/', trim($e->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY);
}

/** Whether an element's class makes it the fallback of feed actions, which belong to the system the post comes from. */
function isRemovedFallback(?string $class): bool
{
    return preg_match('/(?:^|\s)without-extension-actions(?:\s|$)/', (string) $class) === 1;
}

function parseHtml(string $html): \DOMDocument
{
    $doc = new \DOMDocument();
    $before = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . scrub($html), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($before);
    return $doc;
}

/** The body of an HTML fragment, or null if there is nothing. */
function htmlBody(string $html): ?\DOMElement
{
    return trim($html) === '' ? null : parseHtml("<!DOCTYPE html><html><body>$html</body></html>")->getElementsByTagName('body')->item(0);
}

/** The visible text of HTML. $forHandles leaves out code and sharing cards, where handles don't count (Mentions). */
function visibleText(string $html, bool $forHandles = false): string
{
    $out = '';
    $walk = function (\DOMNode $n) use (&$walk, &$out, $forHandles) {
        foreach ($n->childNodes as $c)
            if ($c instanceof \DOMText)
                $out .= $c->data;
            elseif ($c instanceof \DOMElement && !isRemovedFallback($c->getAttribute('class'))) {
                $space = in_array($c->tagName, BLOCK_TAGS, true) ? ' ' : '';
                $out .= $space;
                if (!in_array($c->tagName, HIDDEN_TAGS, true) && !($forHandles && (in_array($c->tagName, ['code', 'pre'], true) || in_array('sharing-card', classes($c), true))))
                    $walk($c);
                $out .= $space;
            }
    };
    if ($body = htmlBody($html))
        $walk($body);
    return visible($out);
}

/** The hosts of the handles in a text, once each. */
function handles(string $text): array
{
    preg_match_all(HANDLE_RE, $text, $m);
    $hosts = array_map(__NAMESPACE__ . '\asciiHost', array_merge([], ...array_map(fn($h) => explode('/@', $h), $m[1])));
    return array_values(array_unique(array_filter($hosts)));
}

// ---- Fetching ----

/** Fetches a document from another site, following a few redirects: ['url' (after them), 'type', 'body']. Throws FetchError. */
function fetchDocument(string $url): array
{
    for ($i = 0; ; $i++) {
        // Never this site: it could be made to call itself again and again.
        if (!preg_match('#^https?://[^/?\#]+#i', $url) || strtolower((string) parse_url($url, PHP_URL_HOST)) === ownHost())
            throw new FetchError("Refusing to load $url");
        // wp_safe_remote_get() refuses private addresses. Redirects are followed here, since the author is where the feed really is.
        $r = wp_safe_remote_get($url, ['timeout' => FETCH_TIMEOUT, 'redirection' => 0, 'limit_response_size' => SOURCE_MAX_BYTES + 1,
            'headers' => ['Accept' => 'application/feed+json, application/json, application/rss+xml, application/xml;q=0.9, text/html;q=0.8']]);
        if (is_wp_error($r))
            throw new FetchError("$url could not be loaded: " . $r->get_error_message());
        $status = (int) wp_remote_retrieve_response_code($r);
        $location = wp_remote_retrieve_header($r, 'location');
        if (in_array($status, [301, 302, 303, 307, 308], true) && is_string($location) && $location !== '') {
            if ($i >= MAX_REDIRECTS)
                throw new FetchError("$url redirects too often");
            $url = resolveUrl($url, $location);
            continue;
        }
        if ($status !== 200)
            throw new FetchError("$url answered with status $status", $status);
        $body = wp_remote_retrieve_body($r);
        if (strlen($body) > SOURCE_MAX_BYTES)
            throw new FetchError("$url is too large");
        $type = wp_remote_retrieve_header($r, 'content-type');
        return ['url' => $url, 'type' => is_string($type) ? strtolower($type) : '', 'body' => $body];
    }
}

/** A feed or an HTML page. Throws FetchError. */
function loadFeed(string $url): array
{
    $doc = fetchDocument($url);
    $feed = parseFeed($doc['body']) ?? (str_contains($doc['type'], 'html') || preg_match('/^\s*<(!doctype html|html)/i', $doc['body']) ? parsePage($doc['body'], $doc['url']) : null);
    return $feed ? ['url' => $doc['url']] + $feed : throw new FetchError("$url is not a feed", 200);
}

/**
 * Finds the item that `feed URL#id` names; without a fragment, the only item of the feed or the post of a page. Returns
 * ['feed' (the first page), 'item' (?array), 'complete']: `complete` is false if the search gave up, so that a missing
 * item isn't taken as deleted. Throws FetchError if the feed itself can't be read.
 */
function findItem(string $ref): array
{
    [$url, $id] = splitRef($ref);
    $first = $feed = loadFeed($url);
    if ($feed['page'] || $id === null)
        return ['feed' => $first, 'item' => count($feed['items']) === 1 ? $feed['items'][0] : null, 'complete' => count($feed['items']) < 2];
    $seen = [];
    for ($page = 1; ; $page++) {
        foreach ($feed['items'] as $item)
            if ($item['id'] === $id)
                return ['feed' => $first, 'item' => $item, 'complete' => true];
        $seen[$feed['url']] = true;
        $next = $feed['next'] === null ? null : resolveUrl($feed['url'], $feed['next']);
        if ($next === null || isset($seen[$next]))
            return ['feed' => $first, 'item' => null, 'complete' => true];
        $seen[$next] = true;
        try {
            $feed = $page < MAX_PAGES && urlHost($next) === urlHost($first['url']) ? loadFeed($next) : throw new FetchError('Too far');
        } catch (FetchError) {
            return ['feed' => $first, 'item' => null, 'complete' => false];
        }
    }
}

// ---- Parsing ----

/** Parses a JSON Feed or an RSS 2.0 feed. Null if it is neither. */
function parseFeed(string $body): ?array
{
    $body = ltrim($body, "\xEF\xBB\xBF \t\r\n");
    if (str_starts_with($body, '{')) {
        $j = json_decode($body, true, 128);
        return is_string($j['version'] ?? null) && str_starts_with($j['version'], 'https://jsonfeed.org/version/') ? parseJsonFeed($j) : null;
    }
    return preg_match('/<rss[\s>]/', substr($body, 0, 4096)) ? parseRss($body) : null;
}

function toTime(?string $date): ?int
{
    return $date === null || ($t = strtotime($date)) === false ? null : $t;
}

function parseJsonFeed(array $j): array
{
    $str = fn($v) => is_string($v) ? $v : null;
    $list = fn($v) => is_array($v) ? $v : [];
    $author = fn(array $of) => $str($list($list($of['authors'] ?? null)[0] ?? null)['name'] ?? null) ?? $str($list($of['author'] ?? null)['name'] ?? null);
    $account = fn(array $of) => $str($list($list($of['_source'] ?? null)['accounts'] ?? null)['socialspec'] ?? null);
    $items = [];
    foreach ($list($j['items'] ?? null) as $it) {
        $id = $list($it)['id'] ?? null;
        if (!is_string($id) && !is_int($id))
            continue;
        $source = $list($it['_source'] ?? null);
        $reply = $source['inReplyTo'] ?? null;
        $items[] = [
            'id' => (string) $id, 'url' => $str($it['url'] ?? null), 'title' => $str($it['title'] ?? null),
            'html' => $str($it['content_html'] ?? null), 'text' => $str($it['content_text'] ?? null), 'markdown' => $str($source['markdown'] ?? null),
            'author' => $author($it) ?? $author($j), 'account' => $account($it), 'inReplyTo' => $str(is_array($reply) ? $reply['value'] ?? null : $reply),
            'date' => toTime($str($it['date_published'] ?? null)), 'notifyReplies' => ($list($it['_commenting'] ?? null)['notifyReplies'] ?? null) !== false,
        ];
    }
    return ['title' => $str($j['title'] ?? null), 'account' => $account($j), 'submissions' => is_array($j['_submissions'] ?? null),
        'next' => $str($j['next_url'] ?? null) ?? $str($list($j['_archive'] ?? null)['archive_url'] ?? null), 'page' => false, 'items' => $items];
}

function parseRss(string $xml): ?array
{
    // No DTDs: they are the way to entity expansion attacks, and RSS doesn't need them.
    if (preg_match('/<!DOCTYPE/i', $xml) || !function_exists('simplexml_load_string'))
        return null;
    $before = libxml_use_internal_errors(true);
    $x = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($before);
    if (!$x || $x->getName() !== 'rss' || !isset($x->channel))
        return null;
    $text = fn($e) => ($s = trim((string) $e)) === '' ? null : $s;
    $account = function (\SimpleXMLElement $of): ?string {
        foreach ($of->children(NAMESPACES['source'])->account as $a)
            if (strtolower((string) $a->attributes()['service']) === 'socialspec')
                return trim((string) $a);
        return null;
    };
    $links = [];
    foreach ($x->channel->children(NS_ATOM)->link as $l)
        $links[(string) $l->attributes()['rel']] ??= $text($l->attributes()['href']);
    $items = [];
    foreach ($x->channel->item as $it) {
        if (($id = $text($it->guid)) === null)
            continue;
        $notify = true;
        foreach (NS_RM as $ns)
            if (count($it->children($ns)->commenting) && strtolower(trim((string) $it->children($ns)->commenting->children($ns)->notifyReplies)) === 'false')
                $notify = false;
        $items[] = [
            'id' => $id, 'url' => $text($it->link), 'title' => $text($it->title),
            'html' => $text($it->children('http://purl.org/rss/1.0/modules/content/')->encoded) ?? $text($it->description), 'text' => null,
            'markdown' => $text($it->children(NAMESPACES['source'])->markdown),
            'author' => $text($it->children('http://purl.org/dc/elements/1.1/')->creator) ?? $text($it->author), 'account' => $account($it),
            'inReplyTo' => $text($it->children(NAMESPACES['source'])->inReplyTo), 'date' => toTime($text($it->pubDate)), 'notifyReplies' => $notify,
        ];
    }
    return ['title' => $text($x->channel->title), 'account' => $account($x->channel),
        'submissions' => (bool) array_filter(NS_RM, fn($ns) => count($x->channel->children($ns)->submissions)),
        'next' => $links['next'] ?? $links['prev-archive'] ?? null, 'page' => false, 'items' => $items];
}

/** The first descendant (or the element itself) with a class, in document order. */
function firstWithClass(\DOMElement $root, string $class): ?\DOMElement
{
    if (in_array($class, classes($root), true))
        return $root;
    // Not spread into an array: that never ends in PHP 8.1.
    foreach ($root->getElementsByTagName('*') as $e)
        if (in_array($class, classes($e), true))
            return $e;
    return null;
}

/** An HTML page as a feed with one post: the first h-entry, else the body and the page's title (Mentions). */
function parsePage(string $html, string $pageUrl): array
{
    $doc = parseHtml($html);
    $text = fn(?\DOMNode $e) => $e ? (visible($e->textContent) ?: null) : null;
    $title = $text($doc->getElementsByTagName('title')->item(0));
    $body = $doc->getElementsByTagName('body')->item(0);
    $entry = $body ? firstWithClass($body, 'h-entry') : null;
    $find = fn(string $class) => $entry ? firstWithClass($entry, $class) : null;
    $content = $find('e-content');
    $name = $find('p-author');
    $name = $name && in_array('h-card', classes($name), true) ? firstWithClass($name, 'p-name') ?? $name : $name;
    $url = $find('u-url')?->getAttribute('href');
    $date = $find('dt-published');
    // The whole entry, and not only its content: links like u-in-reply-to are often outside.
    $root = $entry ?? $body;
    $item = ['id' => null, 'url' => $url ? resolveUrl($pageUrl, $url) : $pageUrl, 'title' => $entry ? ($content ? $text($find('p-name')) : null) : $title,
        'html' => $root ? $doc->saveHTML($root) : '', 'text' => null, 'markdown' => null, 'author' => $text($name), 'account' => null, 'inReplyTo' => null,
        'date' => toTime($date?->getAttribute('datetime')), 'notifyReplies' => true];
    return ['title' => $title, 'account' => null, 'submissions' => false, 'next' => null, 'page' => true, 'items' => $root ? [$item] : []];
}
