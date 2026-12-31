<?php
// The tests (run.sh). Content is created in this process; what readers and administrators see comes from the server.
$_SERVER['HTTP_HOST'] = parse_url(getenv('WP_ORIGIN'), PHP_URL_HOST) . ':' . parse_url(getenv('WP_ORIGIN'), PHP_URL_PORT);
require getenv('WP_DIR') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once WP_PLUGIN_DIR . '/bigwide/includes/check.php';

const NS = 'https://bigwide.net/ns/';
const MEDIA = 'http://search.yahoo.com/mrss/';
$origin = getenv('WP_ORIGIN');
$failed = $passed = 0;

function ok(mixed $condition, string $what, mixed $detail = null): void
{
    global $failed, $passed;
    if ($condition) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAILED: $what\n" . ($detail === null ? '' : '        ' . (is_string($detail) ? $detail : var_export($detail, true)) . "\n");
}

function same(mixed $expected, mixed $actual, string $what): void
{
    ok($expected === $actual, $what, 'expected ' . var_export($expected, true) . "\n        got      " . var_export($actual, true));
}

function has(string $needle, string $text, string $what): void
{
    ok(str_contains($text, $needle), $what, "no “{$needle}” in " . substr($text, 0, 3000));
}

function lacks(string $needle, string $text, string $what): void
{
    ok(!str_contains($text, $needle), $what, "“{$needle}” found");
}

/** ['status', 'headers', 'body']. Cookies are kept. */
function http(string $method, string $url, array $headers = [], ?array $form = null): array
{
    static $curl;
    $curl ??= curl_init();
    curl_reset($curl);
    $got = [];
    curl_setopt_array($curl, [CURLOPT_URL => str_starts_with($url, 'http') ? $url : getenv('WP_ORIGIN') . $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($_, $line) use (&$got) {
            if (str_contains($line, ':'))
                $got[strtolower(strstr($line, ':', true))] = trim(substr(strstr($line, ':'), 1));
            return strlen($line);
        }]);
    if ($method === 'HEAD')
        curl_setopt($curl, CURLOPT_NOBODY, true);
    elseif ($method === 'OPTIONS')
        curl_setopt($curl, CURLOPT_CUSTOMREQUEST, $method);
    if ($form !== null)
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($form)]);
    $body = curl_exec($curl);
    return ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => $got, 'body' => (string) $body];
}

/** Saves settings directly. */
function configure(array $s): void
{
    BigWide\saveSettings($s + BigWide\DEFAULTS);
}

function profile(): array
{
    return json_decode(http('GET', BigWide\HOST_META_PATH)['body'], true) ?? [];
}

function image(string $name, int $width, int $height, string $alt = ''): int
{
    $file = wp_upload_dir()['path'] . "/$name";
    $im = imagecreatetruecolor($width, $height);
    imagefill($im, 0, 0, imagecolorallocate($im, 40, 90, 140));
    imagejpeg($im, $file);
    return attachment($file, 'image/jpeg', $alt);
}

function attachment(string $file, string $type, string $alt = '', ?array $meta = null): int
{
    $id = wp_insert_attachment(['post_mime_type' => $type, 'post_title' => basename($file), 'post_status' => 'inherit'], $file);
    wp_update_attachment_metadata($id, $meta ?? wp_generate_attachment_metadata($id, $file));
    if ($alt !== '')
        update_post_meta($id, '_wp_attachment_image_alt', $alt);
    return $id;
}

function post(string $content, array $more = []): int
{
    global $photos;
    static $minute = 0;
    // As an administrator, so that the content isn't filtered.
    return wp_insert_post(wp_slash($more + ['post_title' => '', 'post_content' => $content, 'post_status' => 'publish', 'post_category' => [$photos],
        'post_date_gmt' => $d = gmdate('Y-m-d H:i:s', strtotime('2026-01-01') + 60 * $minute++), 'post_date' => $d]), true);
}

/** The items of a feed by post id: ['xml' => SimpleXMLElement, 'body' => content, 'description', 'groups' => media groups]. */
function items(string $url): array
{
    $r = http('GET', $url);
    $x = simplexml_load_string($r['body']);
    ok($x, "$url is valid XML", $r['body']);
    $out = [];
    foreach ($x ? $x->channel->item : [] as $i) {
        $out[url_to_postid((string) $i->link)] = ['xml' => $i, 'body' => (string) $i->children('http://purl.org/rss/1.0/modules/content/')->encoded, 'description' => (string) $i->description,
            'groups' => iterator_to_array($i->children(MEDIA)->group, false)];
    }
    return $out;
}

wp_set_current_user(1);
kses_remove_filters();
$photos = wp_insert_term('Photos &amp; Clips', 'category', ['slug' => 'photos'])['term_id'];

// ---- The profile ----

$r = http('GET', BigWide\HOST_META_PATH);
same(200, $r['status'], 'host-meta.json is served without any settings');
same('*', $r['headers']['access-control-allow-origin'] ?? null, 'host-meta.json has CORS');
has('application/json', $r['headers']['content-type'] ?? '', 'host-meta.json is JSON');
$doc = json_decode($r['body'], true);
same("Tim's Photos & Notes", $doc['properties'][NS . 'title'] ?? null, 'the title defaults to the site title, without entities');
same('Fjords & rivers', $doc['properties'][NS . 'summary'] ?? null, 'the summary defaults to the tagline');
same('en-US', $doc['properties'][NS . 'language'] ?? null, 'the language defaults to the locale');
ok(!isset($doc['properties'][NS . 'profile-type']), 'no kind of site unless chosen');
same([['rel' => NS . 'feed', 'type' => 'application/rss+xml', 'href' => "$origin/feed/", 'titles' => ['default' => "Tim's Photos & Notes"]]], $doc['links'] ?? null, 'the main feed is listed');
$again = http('GET', BigWide\HOST_META_PATH, ['If-None-Match: ' . $r['headers']['etag']]);
same([304, ''], [$again['status'], $again['body']], 'host-meta.json answers 304 to its ETag');
$head = http('HEAD', BigWide\HOST_META_PATH);
same([200, ''], [$head['status'], $head['body']], 'HEAD has no body');
same(404, http('GET', '/.well-known/other.json')['status'], 'other well-known files are left alone');
ok(http('GET', '/blog' . BigWide\HOST_META_PATH)['status'] === 404, 'only at the root');

$avatar = image('avatar.jpg', 800, 800);
$banner = image('banner.jpg', 2500, 500);
configure(['type' => 'person', 'name' => 'Tim', 'title' => 'Tim', 'color' => '#b0412e', 'avatar' => $avatar, 'avatar_shape' => 'circle', 'banner' => $banner,
    'feeds' => [
        ['source' => "term:category:$photos", 'title' => 'Photos', 'listed' => true, 'layout' => 'cards', 'orientation' => 'portrait'],
        ['source' => 'main', 'title' => 'Blog', 'listed' => true, 'layout' => '', 'orientation' => ''],
        ['source' => 'term:category:9999', 'title' => 'Gone', 'listed' => true, 'layout' => '', 'orientation' => ''],
        ['source' => 'url', 'url' => 'https://pod.example/feed.xml', 'type' => 'application/rss+xml', 'title' => 'Hidden', 'listed' => false, 'layout' => '', 'orientation' => ''],
    ],
    'links' => [['kind' => 'web', 'url' => 'https://shop.example/', 'label' => 'My shop'], ['kind' => 'profile', 'url' => 'https://club.example/', 'label' => '']]]);
$doc = profile();
$p = $doc['properties'];
same(['person', 'Tim', '#b0412e', 'circle'], [$p[NS . 'profile-type'], $p[NS . 'name'], $p[NS . 'theme-color'], $p[NS . 'avatar-shape']], 'the properties are written');
ok(!isset($p[NS . 'title']), 'a title equal to the name is left out');
same([wp_get_attachment_url($avatar), wp_get_attachment_url($banner)], [$p[NS . 'avatar'], $p[NS . 'banner']], 'the images are linked');
same(['Photos', 'Blog', 'My shop', null], array_map(fn($l) => $l['titles']['default'] ?? null, $doc['links']), 'links are in order, without hidden and missing feeds');
same([NS . 'layout' => 'cards', NS . 'orientation' => 'portrait'], $doc['links'][0]['properties'] ?? null, 'the card hint is repeated');
same([NS . 'web-link', NS . 'profile-link'], array_column(array_slice($doc['links'], 2), 'rel'), 'the links have their relations');

// ---- Card feeds ----

$fjord = image('fjord.jpg', 2400, 1600, 'A fjord ]]> with "quotes" & more');
$river = image('river.jpg', 1080, 1350);
$small = image('small.jpg', 640, 480);
$url = fn(int $id, string $size = 'full') => wp_get_attachment_image_url($id, $size);
$dir = wp_upload_dir()['path'];
file_put_contents("$dir/clip.mp4", 'video');
file_put_contents("$dir/waves.mp3", 'audio');
$clip = attachment("$dir/clip.mp4", 'video/mp4', '', ['width' => 1080, 'height' => 1920, 'length' => 14, 'filesize' => 5]);
$waves = attachment("$dir/waves.mp3", 'audio/mpeg', '', ['length' => 48]);

$gallery = post('<!-- wp:paragraph --><p>Plenty of <strong>water</strong> in Ísland 🌊</p><!-- /wp:paragraph -->
<!-- wp:gallery {"linkTo":"none"} --><figure class="wp-block-gallery has-nested-images columns-default is-cropped">
<!-- wp:image {"id":' . $fjord . ',"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="' . $url($fjord, 'large') . '" alt="" class="wp-image-' . $fjord . '"/><figcaption class="wp-element-caption">The <em>fjord</em></figcaption></figure><!-- /wp:image -->
<!-- wp:image {"id":' . $river . '} --><figure class="wp-block-image size-large"><a href="' . $url($river) . '"><img src="' . $url($river, 'large') . '" alt="A river" class="wp-image-' . $river . '"/></a></figure><!-- /wp:image -->
<figcaption class="blocks-gallery-caption wp-element-caption">Two views</figcaption></figure><!-- /wp:gallery -->');
$video = post('<!-- wp:video --><figure class="wp-block-video"><video controls src="' . wp_get_attachment_url($clip) . '" poster="' . $url($river) . '"><track src="/clip.vtt" srclang="en" label="English" kind="captions"/></video></figure><!-- /wp:video --><!-- wp:audio --><figure class="wp-block-audio"><audio controls src="' . wp_get_attachment_url($waves) . '"></audio></figure><!-- /wp:audio --><p>Listen</p>');
$classic = post("Classic text\n\n[gallery ids=\"$fjord,$small\"]\n\n[video src=\"" . wp_get_attachment_url($clip) . "\"]\n\n<img src=\"https://cdn.example/x.png\" width=\"700\" height=\"500\" alt=\"Elsewhere\"> <img src=\"https://cdn.example/pixel.gif\" width=\"1\" height=\"1\">");
$text = post('<p>Storm warning. Staying ashore.</p>');
$featured = post('<p>Only a featured image</p>');
set_post_thumbnail($featured, $river);
$secret = post('<p><img src="' . $url($fjord) . '" class="wp-image-' . $fjord . '"></p>', ['post_password' => 'x', 'post_title' => 'Secret']);
$wrong = post('<p>Imported <img src="' . $url($small) . '" class="wp-image-' . $fjord . '" alt="x"></p>');
$many = post(implode('', array_map(fn($i) => "<p><img src=\"https://cdn.example/$i.jpg\" alt=\"n$i\"></p>", range(1, 22))) . '</div><p>End</p>');

$feed = http('GET', '/category/photos/feed/');
same('*', $feed['headers']['access-control-allow-origin'] ?? null, 'feeds have CORS');
has('<cards:layout>cards</cards:layout>', $feed['body'], 'the feed has the card hint');
has('<cards:orientation>portrait</cards:orientation>', $feed['body'], 'and the orientation');
$items = items('/category/photos/feed/');

$i = $items[$gallery];
same(2, count($i['groups']), 'a gallery: one group for each photo');
$contents = $i['groups'][0]->children(MEDIA)->content;
same([$url($fjord, 'large'), $url($fjord)], [(string) $contents[0]->attributes()->url, (string) $contents[count($contents) - 1]->attributes()->url], 'the default is sharp on a phone, and the full size is there');
same(['image', 'image/jpeg', 'true', '1024', '683'], array_map(fn($k) => (string) $contents[0]->attributes()->$k, ['medium', 'type', 'isDefault', 'width', 'height']), 'the attributes of an image');
foreach ($contents as $c)
    ok(abs($c->attributes()->width / $c->attributes()->height - 1.5) < .01, 'no size with another shape', (string) $c->attributes()->url);
same('A fjord ]]> with "quotes" & more', (string) $i['groups'][0]->children(MEDIA)->description, 'the alt text comes from the media library');
same('A river', (string) $i['groups'][1]->children(MEDIA)->description, 'or from the post');
ok(str_starts_with($i['body'], '<div class="without-extension-multimedia"><img src="'), 'the body starts with the fallback', $i['body']);
$after = substr($i['body'], strpos($i['body'], '</div>'));
has('Plenty of <strong>water</strong> in Ísland 🌊</p>', $after, 'the text follows, with its emoji as characters');
has('<p>The <em>fjord</em></p>', $after, 'captions stay as text');
has('<p>Two views</p>', $after, 'also the gallery’s');
ok(!preg_match('/<(img|figure|a)\b/', $after), 'no pictures and empty wrappers are left in the text', $after);
ok(str_starts_with($i['description'], '<div class="without-extension-multimedia">'), 'the description has the fallback, too', $i['description']);

$g = $items[$video]['groups'];
same(2, count($g), 'a video and an audio clip');
$c = $g[0]->children(MEDIA)->content->attributes();
same(['video', 'video/mp4', '1080', '1920', '14'], [(string) $c->medium, (string) $c->type, (string) $c->width, (string) $c->height, (string) $c->duration], 'the attributes of a video');
ok(count($g[0]->children(MEDIA)->thumbnail) >= 2, 'the poster is a thumbnail in several sizes');
$t = $g[0]->children(MEDIA)->subTitle->attributes();
same(['text/vtt', 'en', "$origin/clip.vtt"], [(string) $t->type, (string) $t->lang, (string) $t->href], 'captions');
same(['audio', '48'], [(string) $g[1]->children(MEDIA)->content->attributes()->medium, (string) $g[1]->children(MEDIA)->content->attributes()->duration], 'the attributes of an audio clip');
has('<track kind="captions" src="' . $origin . '/clip.vtt" srclang="en" label="English"></video>', $items[$video]['body'], 'the fallback has the captions');
ok(str_ends_with(trim($items[$video]['body']), '<p>Listen</p>'), 'the text follows the players', $items[$video]['body']);

$i = $items[$classic];
same(4, count($i['groups']), 'shortcodes of the classic editor, and a picture from another site');
same($url($fjord, 'large'), (string) $i['groups'][0]->children(MEDIA)->content[0]->attributes()->url, 'the thumbnails of [gallery] lead to the whole photos');
same($url($small), (string) $i['groups'][1]->children(MEDIA)->content[0]->attributes()->url, 'the largest, if none is large');
same(['https://cdn.example/x.png', 'image/png', '700'], [(string) ($c = $i['groups'][3]->children(MEDIA)->content->attributes())->url, (string) $c->type, (string) $c->width], 'the other site’s picture');
has('pixel.gif', substr($i['body'], strpos($i['body'], '</div>')), 'tiny pictures are not media');
has('Classic text', $i['body'], 'the classic text');

same([0, '<p>Storm warning. Staying ashore.</p>'], [count($items[$text]['groups']), trim($items[$text]['body'])], 'a post without media stays as it is');
same(1, count($items[$featured]['groups']), 'the featured image is the photo of a post without others');
ok(count($items[$featured]['xml']->children(MEDIA)->thumbnail) === 1, 'and the thumbnail of the item');
same(0, count($items[$secret]['groups']), 'no media of a post with a password');
lacks('fjord', $items[$secret]['body'] . $items[$secret]['description'], 'nor their addresses');
same($url($small), (string) $items[$wrong]['groups'][0]->children(MEDIA)->content[0]->attributes()->url, 'a wrong attachment id, as after an import, is noticed');
same(20, count($items[$many]['groups']), 'at most 20 media');
$after = substr($items[$many]['body'], strpos($items[$many]['body'], '</div>'));
ok(str_contains($after, '/21.jpg') && str_contains($after, '/22.jpg') && str_contains($after, '<p>End</p>'), 'the rest stays in the text, also after a stray </div>', $after);

// Other feeds and the website don't change.
$main = http('GET', '/feed/');
lacks('<cards:layout>', $main['body'], 'the main feed has no hint');
lacks('media:group', $main['body'], 'nor media');
$i = items('/feed/')[$gallery];
lacks('without-extension', $i['body'], 'nor a fallback');
has('wp-block-gallery', $i['body'], 'the gallery stays in the text');
lacks('without-extension', http('GET', '/category/photos/')['body'], 'the website doesn’t change');
$comments = http('GET', '/comments/feed/');
ok(simplexml_load_string($comments['body']), 'the comment feed is valid XML');
lacks('<cards:layout>', $comments['body'], 'the comment feed has no hint');
same(200, http('GET', '/category/photos/feed/atom/')['status'], 'the Atom feed works');

// Feeds with excerpts.
update_option('rss_use_excerpt', 1);
$i = items('/category/photos/feed/')[$gallery];
ok(str_starts_with($i['description'], '<div class="without-extension-multimedia">') && count($i['groups']) === 2 && $i['body'] === '', 'a feed with excerpts has the media in the description');
update_option('rss_use_excerpt', 0);

// 304, until the settings change.
sleep(1);
$etag = http('GET', '/category/photos/feed/')['headers']['etag'];
same(304, http('GET', '/category/photos/feed/', ["If-None-Match: $etag"])['status'], 'a feed answers 304');
sleep(1);
$s = BigWide\settings();
$s['feeds'][0]['layout'] = 'list';
$s['feeds'][0]['orientation'] = '';
configure($s);
$r = http('GET', '/category/photos/feed/', ["If-None-Match: $etag"]);
same(200, $r['status'], 'changed settings make the feed new');
has('<cards:layout>list</cards:layout>', $r['body'], 'a feed that must not be shown as cards');
lacks('media:group', $r['body'], 'and has no media');

// Another plugin declares a namespace.
@mkdir(WPMU_PLUGIN_DIR);
file_put_contents(WPMU_PLUGIN_DIR . '/other.php', '<?php add_action("rss2_ns", function () { echo \' xmlns:media="http://search.yahoo.com/mrss/"\'; });
add_filter("host_meta", function ($d) { $d["links"][] = ["rel" => "lrdd", "href" => "https://example.com/wf"]; return $d; });');
$r = http('GET', '/feed/');
same(1, substr_count($r['body'], 'xmlns:media='), 'a namespace is declared once');
ok(simplexml_load_string($r['body']), 'so that the feed is valid');
same('lrdd', profile()['links'][0]['rel'] ?? null, 'links of other plugins are in host-meta.json');
$s['profile'] = false;
configure($s);
same(404, http('GET', BigWide\HOST_META_PATH)['status'], 'no host-meta.json with the profile off');
$s['profile'] = true;
configure($s);

// ---- Backup files ----

$errors = [];
$own = parse_url(home_url(), PHP_URL_HOST);
$withBackup = BigWide\cleanSettings(['profile' => 1, 'backups' => "https://a.github.example/backup.json\n\n https://a.github.example/backup.json\nhttp://b.example/x.json\nhttps://www.$own/b.json\nhttps://c.example/b.json#x"], BigWide\DEFAULTS, $errors);
same(['https://a.github.example/backup.json'], $withBackup['backups'], 'backup files are on other domains, with https, and listed once');
same(3, count($errors), 'the other addresses are refused with a message');
configure(['backups' => $withBackup['backups']]);
same([['rel' => NS . 'backup', 'type' => 'application/json', 'href' => 'https://a.github.example/backup.json']],
    array_values(array_filter(profile()['links'], fn($l) => $l['rel'] === NS . 'backup')), 'host-meta.json links the backup files');
$left = [];
$withBackup = BigWide\importHostMeta(['links' => [['rel' => NS . 'backup', 'href' => 'https://d.example/b.json']]], BigWide\settings(), $left);
same([['https://a.github.example/backup.json', 'https://d.example/b.json'], []], [$withBackup['backups'], $left], 'an import takes the backup files, too');
same(['subject' => 'https://x.example/', 'links' => [['rel' => NS . 'primary', 'href' => 'https://x.example/']]], json_decode(BigWide\backupFile('https://x.example/'), true), 'the content of a backup file');
configure($s);

// ---- Moving to another domain ----

$errors = [];
$moving = BigWide\cleanSettings(['profile' => 1, 'redirect' => ' New.example ', 'formers' => "old.example\nhttps://old.example/\n@older.example\nhttps://x.example/me\nwww.$own"], BigWide\DEFAULTS, $errors);
same(['https://new.example/', ['https://old.example/', 'https://older.example/']], [$moving['redirect'], $moving['formers']], 'the domains of a move are stored as origins, each once');
same(2, count($errors), 'addresses that are no other domain are refused with a message');
configure(['redirect' => $moving['redirect'], 'formers' => $moving['formers']]);
$doc = profile();
same('https://new.example/', $doc['properties'][NS . 'redirect-profile'] ?? null, 'host-meta.json redirects the profile');
same([['rel' => NS . 'former-profile', 'href' => 'https://old.example/'], ['rel' => NS . 'former-profile', 'href' => 'https://older.example/']],
    array_values(array_filter($doc['links'], fn($l) => $l['rel'] === NS . 'former-profile')), 'host-meta.json names the former domains');
$errors = [];
$back = BigWide\cleanSettings(['redirect' => 'new.example', 'formers' => 'new.example'], BigWide\settings(), $errors);
same([[], 1], [$back['formers'], count($errors)], 'the target of the redirect can\'t become a former domain, too');
$errors = [];
$back = BigWide\cleanSettings(['redirect' => '', 'formers' => 'new.example'], BigWide\settings(), $errors);
same(['', ['https://new.example/'], 0], [$back['redirect'], $back['formers'], count($errors)], 'without the redirect it can');
$left = [];
$imported = BigWide\importHostMeta(['properties' => [NS . 'redirect-profile' => 'https://n.example/'], 'links' => [['rel' => NS . 'former-profile', 'href' => 'https://o.example/']]], BigWide\DEFAULTS, $left);
same(['https://n.example/', ['https://o.example/'], []], [$imported['redirect'], $imported['formers'], $left], 'an import takes the domains of a move, too');

$errors = [];
$old = 'https://old.example/feed/';
$feeds = BigWide\cleanSettings(['feeds' => [
    ['source' => 'main', 'listed' => 1, 'replaces' => " $old\n$old\nhttp://old.example/?feed=rss2\nold.example/feed/\n$old#x\nhttps://www.$own/old/"],
    ['source' => "term:category:$photos", 'listed' => 1, 'layout' => 'cards', 'replaces' => $old],
]], BigWide\DEFAULTS, $errors)['feeds'];
same([[$old, 'http://old.example/?feed=rss2'], null], [$feeds[0]['replaces'], $feeds[1]['replaces'] ?? null], 'the former addresses of a feed, each with one feed');
same(4, count($errors), 'other addresses are refused with a message');
configure(['feeds' => $feeds]);
$links = array_values(array_filter(profile()['links'], fn($l) => $l['rel'] === NS . 'feed'));
same([[NS . 'replaces' => "$old http://old.example/?feed=rss2"], [NS . 'layout' => 'cards']], array_column($links, 'properties'), 'host-meta.json says what the feeds replace');
$left = [];
$imported = BigWide\importHostMeta(['links' => [
    ['rel' => NS . 'feed', 'href' => $links[1]['href'], 'properties' => [NS . 'replaces' => 'https://old.example/photos']],
    ['rel' => NS . 'feed', 'href' => 'https://pod.example/feed', 'properties' => [NS . 'replaces' => 'https://old.example/pod javascript:x']],
]], BigWide\settings(), $left);
same([[$old, 'http://old.example/?feed=rss2'], ['https://old.example/photos'], ['https://old.example/pod']], array_column($imported['feeds'], 'replaces'), 'an import takes the former addresses, too, and keeps those here');
$errors = [];
same([false, false], array_map(fn($f) => isset($f['replaces']), BigWide\cleanSettings(['feeds' => array_map(fn($f) => ['replaces' => ''] + $f, $feeds)], BigWide\settings(), $errors)['feeds']), 'an empty field removes them');
configure($s);

// The plugin "host-meta" serves the file.
if (version_compare(get_bloginfo('version'), '6.4', '>=')) {
    update_option('active_plugins', ['bigwide/bigwide.php', 'host-meta/host-meta.php']);
    delete_option('rewrite_rules');
    http('GET', '/');
    $doc = profile();
    ok(isset($doc['subject']) && ($doc['properties'][NS . 'name'] ?? '') === 'Tim' && in_array(NS . 'feed', array_column($doc['links'], 'rel'), true), 'together with the plugin host-meta', $doc);
    update_option('active_plugins', ['bigwide/bigwide.php']);
    delete_option('rewrite_rules');
}
unlink(WPMU_PLUGIN_DIR . '/other.php');

// ---- Values ----

same('https://club.example/', BigWide\profileOrigin('@Club.Example'), 'a handle is a profile');
same('https://xn--mnchen-3ya.example/', BigWide\profileOrigin('münchen.example'), 'an international domain');
foreach (['https://club.example/about', 'club', 'https://club.example:8443/', 'javascript:alert(1)', 'https://a:b@club.example/', ''] as $bad)
    same('', BigWide\profileOrigin($bad), "no profile: $bad");
same('', BigWide\cleanUrl('javascript:alert(1)'), 'no script URLs');
same(['type' => 'application/feed+json', 'title' => 'Pod', 'layout' => 'cards', 'orientation' => 'landscape'],
    BigWide\detectFeed('{"version":"https://jsonfeed.org/version/1.1","title":"Pod","_cards":{"layout":"cards","orientation":"landscape"}}'), 'a JSON feed');
same('application/atom+xml', BigWide\detectFeed('<?xml version="1.0"?><feed xmlns="http://www.w3.org/2005/Atom"><title>A</title></feed>')['type'] ?? null, 'an Atom feed');
same(null, BigWide\detectFeed('<!doctype html><html></html>'), 'a web page is no feed');
same(null, BigWide\detectFeed('<!DOCTYPE rss [<!ENTITY a "b">]><rss><channel><title>&a;</title></channel></rss>'), 'no DTDs');
ok(is_string(BigWide\externalFeed('http://pod.example/feed')), 'external feeds need https');
ok(is_string(BigWide\externalFeed('https://127.0.0.1/feed')), 'no private addresses');

// ---- The settings page ----

$page = '/wp-admin/options-general.php?page=bigwide';
ok(http('GET', $page)['status'] === 302, 'the settings need a login');
http('GET', '/wp-login.php');
http('POST', '/wp-login.php', ['Cookie: wordpress_test_cookie=WP%20Cookie%20check'], ['log' => 'admin', 'pwd' => 'testpass', 'testcookie' => 1]);
$r = http('GET', $page);
same(200, $r['status'], 'the settings page');
has('id="bigwide-form"', $r['body'], 'has the form');
has('<optgroup label="Categories">', $r['body'], 'offers the categories');
preg_match('/name="_wpnonce" value="(\w+)"/', $r['body'], $m);
$nonce = $m[1] ?? '';
$send = function (array $form) use ($page, $nonce) {
    $r = http('POST', $page, [], $form + ['_wpnonce' => $nonce]);
    wp_cache_flush();
    return $r['status'] === 302 ? http('GET', $page)['body'] : $r;
};
same(403, http('POST', $page, [], ['do' => 'save', '_wpnonce' => 'x'])['status'], 'a form without a valid nonce is refused');
$base = ['profile' => 1, 'type' => 'publication', 'name' => "O'Neil <b>& Co</b>", 'title' => "Line\none", 'summary' => 'S', 'color' => '#ABC', 'language' => 'de', 'avatar' => $avatar, 'avatar_shape' => 'square', 'banner' => $banner,
    'feeds' => [5 => ['source' => 'main', 'title' => 'Blog', 'listed' => 1, 'layout' => ''], 2 => ['source' => "term:category:$photos", 'title' => '', 'layout' => 'cards landscape', 'listed' => 1]],
    'links' => [['kind' => 'profile', 'url' => 'club.example', 'label' => 'Run by'], ['kind' => 'web', 'url' => 'shop.example/a?b=c&d=e', 'label' => 'Shop'], ['kind' => 'web', 'url' => '', 'label' => 'x']]];
$html = $send(['do' => 'save', 'bigwide' => $base]);
has('Settings saved.', is_string($html) ? $html : '', 'the form is saved');
$s = BigWide\settings();
same(["O'Neil <b>& Co</b>", 'Line one', '#abc', 'square'], [$s['name'], $s['title'], $s['color'], $s['avatar_shape']], 'values are stored as plain text');
lacks('O\'Neil <b>', $html, 'and escaped on the page');
same(['main', "term:category:$photos"], array_column($s['feeds'], 'source'), 'feeds have the order of the form');
same(['cards', 'landscape'], [$s['feeds'][1]['layout'], $s['feeds'][1]['orientation']], 'the card setting');
same(['https://club.example/', 'https://shop.example/a?b=c&d=e'], array_column($s['links'], 'url'), 'links are completed, and empty ones removed');

$html = $send(['do' => 'save', 'bigwide' => ['color' => 'red', 'language' => 'x y', 'avatar' => $fjord, 'banner' => $avatar, 'add_feed' => 'type:nothing', 'links' => [['kind' => 'profile', 'url' => 'https://a.example/b']]] + $base]);
foreach (['hex color', 'language tag', 'must be square', 'five times as wide', 'is not a domain', 'other settings were saved'] as $message)
    has($message, $html, "a message: $message");
$s = BigWide\settings();
same(['#abc', 'de', $avatar, $banner], [$s['color'], $s['language'], $s['avatar'], $s['banner']], 'wrong values don’t replace the old ones');

$tag = wp_insert_term('Clips', 'post_tag')['term_id'];
$send(['do' => 'save', 'bigwide' => ['add_feed' => "term:post_tag:$tag", 'feeds' => [['source' => 'main', 'remove' => 1], ['source' => 'url', 'url' => 'https://evil.example/']]] + $base]);
same(["term:post_tag:$tag"], array_column(BigWide\settings()['feeds'], 'source'), 'adding and removing feeds; no feed by address without loading it');
$html = $send(['do' => 'save', 'bigwide' => $base]);
has('Once you have saved a former domain', $html, 'without a former domain, the page has no fields for former addresses');
$html = $send(['do' => 'save', 'bigwide' => ['formers' => 'old.example'] + $base]);
has('name="bigwide[feeds][0][replaces]"', $html, 'with one, each feed has a field');
$send(['do' => 'save', 'bigwide' => $base]);

// ---- The check ----

$html = $send(['do' => 'check']);
has('no https address', $html, 'the check complains about http');
has('has its card setting', $html, 'the check finds the card setting');
lacks('is a different file', $html, 'and our own file');
$download = $send(['do' => 'download']);
same(BigWide\hostMetaText(), $download['body'] ?? null, 'the download is the file');
has('attachment', $download['headers']['content-disposition'] ?? '', 'as an attachment');

@mkdir(ABSPATH . '.well-known');
file_put_contents(ABSPATH . '.well-known/host-meta.json', json_encode(['properties' => [NS . 'name' => 'Old Name', NS . 'profile-type' => 'forum', NS . 'avatar' => 'https://x.example/a.png'],
    'links' => [['rel' => NS . 'feed', 'type' => 'application/feed+json', 'href' => 'https://old.example/feed.json', 'titles' => ['default' => 'Old'], 'properties' => [NS . 'layout' => 'cards']],
        ['rel' => NS . 'web-link', 'href' => 'https://donate.example/', 'titles' => ['default' => 'Donate']], ['rel' => NS . 'personal-storage', 'href' => 'https://x.example/p.json']]]));
$html = $send(['do' => 'check']);
has('is a different file', $html, 'the check finds a static file that comes first');
has('value="import"', $html, 'and offers to import it');
has('Access-Control-Allow-Origin', $html, 'and that it has no CORS');
$html = $send(['do' => 'import']);
has('avatar, personal-storage', $html, 'the import says what it left out');
$s = BigWide\settings();
same(['Old Name', 'forum', 'Line one'], [$s['name'], $s['type'], $s['title']], 'imported texts');
same(['main', "term:category:$photos", 'url'], array_column($s['feeds'], 'source'), 'an imported feed');
same('landscape', $s['feeds'][1]['orientation'], 'the other feeds keep their settings');
ok(in_array('https://donate.example/', array_column($s['links'], 'url'), true), 'an imported link');
unlink(ABSPATH . '.well-known/host-meta.json');

// Answers of other servers.
$answer = null;
add_filter('pre_http_request', $fake = function () use (&$answer) {
    return ['response' => ['code' => $answer[0], 'message' => ''], 'headers' => [], 'body' => $answer[1], 'cookies' => [], 'filename' => null];
});
$messages = fn() => implode(' ', array_column(BigWide\checkHostMeta($foreign), 1));
$answer = [404, ''];
has('handles /.well-known/ itself', $messages(), 'a server that doesn’t pass the address to WordPress');
$structure = get_option('permalink_structure');
update_option('permalink_structure', '');
has('Settings → Permalinks', $messages(), 'plain permalinks');
update_option('permalink_structure', $structure);
$answer = [200, '<html>'];
has('is not JSON', $messages(), 'another program answers');
$answer = [200, '<rss version="2.0" xmlns:c="https://bigwide.net/ns/cards"><channel><title>Pod &amp; Cast</title><c:layout>cards</c:layout><c:orientation>portrait</c:orientation></channel></rss>'];
same(['source' => 'url', 'url' => 'https://pod.example/feed', 'listed' => true, 'type' => 'application/rss+xml', 'title' => 'Pod & Cast', 'layout' => 'cards', 'orientation' => 'portrait'],
    BigWide\externalFeed('pod.example/feed'), 'an external feed is added with its title and hint');
$answer = [200, '<!doctype html><title>x</title>'];
has('is not an RSS', (string) BigWide\externalFeed('https://pod.example/'), 'a web page is refused');
remove_filter('pre_http_request', $fake);

// A site in a folder has no handle.
add_filter('home_url', $folder = fn($url, $path) => 'https://example.com/blog' . $path, 10, 2);
same('', BigWide\handle(), 'no handle in a folder');
remove_filter('home_url', $folder);
add_filter('home_url', $root = fn($url, $path) => 'https://Example.com' . $path, 10, 2);
same('@example.com', BigWide\handle(), 'the handle is the domain');
ob_start();
do_action('rss2_head');
has('<source:account service="socialspec">@example.com</source:account>', ob_get_clean(), 'and in the feeds');
remove_filter('home_url', $root);

require __DIR__ . '/comments.php';
require __DIR__ . '/mentions.php';

// Uninstalling removes the settings.
$comments = get_comments(['count' => true, 'status' => 'any']);
define('WP_UNINSTALL_PLUGIN', 'bigwide/bigwide.php');
require WP_PLUGIN_DIR . '/bigwide/uninstall.php';
same(false, get_option('bigwide'), 'uninstalling removes the settings');
fresh();
same([[], '0', '0'], [$wpdb->get_col("SELECT option_name FROM $wpdb->options WHERE option_name LIKE '%bigwide%'"), $wpdb->get_var("SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = 'bigwide_mention'"),
    $wpdb->get_var("SELECT (SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key LIKE '%bigwide%') + (SELECT COUNT(*) FROM $wpdb->commentmeta WHERE meta_key LIKE '%bigwide%')")], 'and everything else');
same($comments, get_comments(['count' => true, 'status' => 'any']), 'but no comments');

$log = @file_get_contents(ABSPATH . 'debug.log') ?: '';
$ours = array_filter(explode("\n", $log), fn($l) => str_contains($l, 'plugins/bigwide'));
same([], array_values(array_unique($ours)), 'no PHP warnings from the plugin');

echo "$passed passed, $failed failed (WordPress " . get_bloginfo('version') . ', PHP ' . PHP_VERSION . ")\n";
exit($failed ? 1 : 0);
