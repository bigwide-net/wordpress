<?php
// Mentions and shares (included by tests.php, after comments.php).

// Mentions by name need a site on a domain. The server gets it through its must-use plugin; feeds keep the address of the server.
$mention = function (string $source, string $target): array {
    foreach ($GLOBALS['wpdb']->get_col("SELECT option_name FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%bigwide_rate_%'") as $o)
        delete_option($o);
    $r = http('POST', '/?bigwide=mention', [], ['source' => $source, 'target' => $target]);
    for ($i = 0; $i < 100 && $GLOBALS['wpdb']->get_var("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'bigwide_lock' OR option_name LIKE 'bigwide_job_m-%'"); $i++)
        usleep(20000);
    fresh();
    return $r;
};
$mentions = fn() => array_map(fn($m) => BigWide\mentionData($m->ID) + ['post' => $m->post_parent, 'title' => $m->post_title, 'text' => $m->post_content],
    get_posts(['post_type' => 'bigwide_mention', 'post_status' => 'private', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC']));
$article = post('<p>Shared</p>', ['post_title' => 'Worth sharing', 'post_category' => [1]]);
$page = get_permalink($article);
$address = $feedUrl . '#' . get_post($article)->guid;
$sharesOf = function () use ($feedUrl, $article): string {
    $s = items($feedUrl)[$article]['xml']->children(RM)->shares;
    return count($s) ? (string) $s->attributes()['count'] : '';
};
$card = fn(string $class, string $to) => '<blockquote class="' . $class . '"><p><a class="u-url p-name" href="' . $page . '" data-feed-href="' . esc_attr($to) . '">Worth sharing</a></p></blockquote><p>So true</p>';
// An item in the feed of a domain, without inReplyTo unless it is given.
$item = function (string $host, string $id, array $item) {
    $url = "https://$host/feed.json";
    remote($url, ['version' => 'https://jsonfeed.org/version/1.1', 'title' => $host, '_source' => ['accounts' => ['socialspec' => "@$host"]], 'items' => [$item + ['id' => $id, 'url' => "https://$host/$id", 'authors' => [['name' => 'Mara']]]]]);
    return "$url#$id";
};

same(200, http('POST', '/?bigwide=mention', [], ['source' => 'https://mara.example/f#1', 'target' => $address])['status'], 'mentions are off by default');
lacks('ns/mention', http('GET', '/feed/')['body'] . http('GET', $page)['body'], 'and not announced');
configure(['mentions' => true]);
has('<atom:link rel="https://bigwide.net/ns/mention" href="' . $origin . '/?bigwide=mention"/>', http('GET', '/feed/')['body'], 'the feed names the endpoint');
lacks('ns/mention', http('GET', "/?p=$article&feed=rss2")['body'], 'feeds of comments don’t');
has('<link rel="webmention" href="' . $origin . '/?bigwide=mention">', http('GET', $page)['body'], 'and pages do');
@unlink(ABSPATH . 'remote/mail');

// Shares, quotes, links and replies.
$share = $item('mara.example', 's1', ['content_html' => $card('sharing-card h-cite u-repost-of', $address), '_source' => ['inReplyTo' => $address]]);
$r = $mention($share, $address);
same([202, '*'], [$r['status'], $r['headers']['access-control-allow-origin'] ?? ''], 'a share is accepted');
$m = $mentions();
same([1, 'share', 'Mara', 'mara.example', 'https://mara.example/s1', $article], [count($m), $m[0]['kind'], $m[0]['author'], $m[0]['account'], $m[0]['url'], $m[0]['post']], 'and listed');
same('1', $sharesOf(), 'and counted in the feed');
$mails = array_map(fn($l) => json_decode($l, true), file(ABSPATH . 'remote/mail', FILE_IGNORE_NEW_LINES));
same([1, "[Tim's Photos & Notes] Mara (@mara.example) shared “Worth sharing”"], [count($mails), $mails[0]['subject']], 'with an e-mail');
$mention($share, "$origin/category/uncategorized/feed/#" . rawurlencode(get_post($article)->guid));
same([1, '1'], [count($mentions()), $sharesOf()], 'the same through another feed is the same');
same(1, count(file(ABSPATH . 'remote/mail')), 'and sends no other e-mail');
$cases = [
    'quote' => $item('q.example', '1', ['content_html' => $card('sharing-card h-cite u-quotation-of', $address)]),
    'link' => $item('l.example', '1', ['content_html' => $card('sharing-card h-cite', $address), '_source' => ['inReplyTo' => $address]]),
    'reply' => $item('r.example', '1', ['content_html' => '<p>No, <a href="' . $page . '">this</a> is wrong</p>', '_source' => ['inReplyTo' => ['value' => $address]]]),
];
foreach ($cases as $kind => $source) {
    $mention($source, $address);
    $m = $mentions();
    same($kind, end($m)['kind'], "a $kind");
}
same('3', $sharesOf(), 'replies aren’t counted as shares');
// Classic webmentions from web pages to the post's page.
$html = fn(string $class) => '<!doctype html><title>Page</title><body><nav><a href="/">Home</a></nav><article class="h-entry"><h1 class="p-name">Title</h1><a class="p-author h-card" href="/">Nils</a><div class="e-content"><p class="' . $class . '"><a href="' . $page . '">x</a></p></div></article>';
foreach (['u-repost-of' => 'share', 'u-in-reply-to' => 'reply', '' => 'link'] as $class => $kind) {
    remote("https://n.example/$kind", $html($class), 200, ['content-type' => 'text/html']);
    $mention("https://n.example/$kind", $page);
    $m = array_slice($mentions(), -1)[0];
    same([$kind, 'Nils', '', 'Title'], [$m['kind'], $m['author'], $m['account'], $m['title']], "a web page: $kind");
}
same('5', $sharesOf(), 'they are counted, too');

// What doesn't mention the post.
$n = count($mentions());
$mention($item('x.example', '1', ['content_html' => '<p>Nothing</p>']), $address);
$mention($item('x.example', '2', ['content_html' => '<p><a href="' . get_permalink($talk) . '">Another post</a></p>']), $address);
$mention('https://down.example/x', $address);
update_option('disallowed_keys', 'casino');
$mention($item('x.example', '3', ['title' => 'x', 'content_html' => $card('sharing-card h-cite', $address) . 'casino']), $address);
update_option('disallowed_keys', '');
same($n, count($mentions()), 'posts without a link, sites that are down, and disallowed words');
foreach (['another site' => ['target' => 'https://x.example/'], 'a post that doesn’t exist' => ['target' => "$feedUrl#nothing"]] as $what => $form)
    same(400, http('POST', '/?bigwide=mention', [], $form + ['source' => $share])['status'], "refused: $what");
same(403, http('POST', '/?bigwide=mention', [], ['source' => $share, 'target' => $address, 'via' => 'https://a.example/'])['status'], 'refused: forwarded');

// Changes.
remote('https://mara.example/feed.json', '', 500);
$mention($share, $address);
same('5', $sharesOf(), 'an error changes nothing');
$etag = http('GET', '/feed/')['headers']['etag'];
$item('mara.example', 's1', ['content_html' => '<p>Never mind</p>']);
$mention($share, $address);
same('4', $sharesOf(), 'a share that is taken back');
same(200, http('GET', '/feed/', ["If-None-Match: $etag"])['status'], 'changes the feed');
remote('https://n.example/link', '', 410);
$mention('https://n.example/link', $page);
same('3', $sharesOf(), 'a page that is gone');

// By name, on a domain.
add_filter('home_url', $root = fn($url, $path) => 'https://tims.example' . $path, 10, 2);
same(['rel' => NS . 'mention', 'href' => 'https://tims.example/?bigwide=mention'], array_slice(BigWide\hostMeta()['links'], -1)[0], 'the profile names the endpoint');
$n = count($mentions());
$byName = $item('mara.example', 'n1', ['title' => 'Feeds', 'content_html' => '<p>Great talk by <a href="https://tims.example/">@tims.example</a> <b>yesterday</b></p>']);
BigWide\processMention(['source' => $byName, 'target' => 'https://tims.example/']);
$m = $mentions();
same([$n + 1, 'mention', 0, 'Feeds', 'Great talk by @tims.example yesterday'], [count($m), end($m)['kind'], end($m)['post'], end($m)['title'], end($m)['text']], 'a mention by name');
same('Mara (@mara.example) mentioned @tims.example', BigWide\mentionLine(end($m), null), 'as the list says it');
BigWide\processMention(['source' => $item('x.example', '9', ['content_html' => '<p>mail@tims.example</p>']), 'target' => 'https://tims.example/']);
same($n + 1, count($mentions()), 'an e-mail address is no handle');
// A group republishes a post, and has checked the account; elsewhere it is a claim.
foreach ([true, false] as $submissions) {
    remote('https://group.example/g.json', ['version' => 'https://jsonfeed.org/version/1.1'] + ($submissions ? ['_submissions' => ['url' => 'https://group.example/s']] : []) + ['items' => [
        ['id' => "$submissions", 'content_text' => 'Hi @tims.example', 'authors' => [['name' => 'Bob @evil.example']], '_source' => ['accounts' => ['socialspec' => '@bob.example']]]]]);
    BigWide\processMention(['source' => 'https://group.example/g.json', 'target' => 'https://tims.example/']);
    $m = $mentions();
    same($submissions ? 'Bob evil.example (@bob.example)' : 'Bob evil.example (group.example)', BigWide\mentionAuthor(end($m)), $submissions ? 'an account that a group checked' : 'an account that nobody checked');
}
remove_filter('home_url', $root);

// The list in wp-admin.
$list = '/wp-admin/edit-comments.php?page=bigwide-mentions';
$html = http('GET', $list)['body'];
has('Mara (@mara.example) mentioned', $html, 'the list');
has('https://q.example/1', $html, 'with links');
preg_match('/name="_wpnonce" value="([^"]+)"/', $html, $nonce);
$q = get_posts(['post_type' => 'bigwide_mention', 'post_status' => 'private', 'numberposts' => -1, 'post_parent' => $article, 'orderby' => 'ID', 'order' => 'ASC'])[0]->ID;
same(403, http('POST', $list, [], ['mentions' => [$q], '_wpnonce' => 'x'])['status'], 'deleting needs a nonce');
http('POST', $list, [], ['mentions' => [$q, $article], '_wpnonce' => $nonce[1]]);
fresh();
same([null, 'publish'], [get_post($q), get_post_status($article)], 'deletes mentions, and only those');
same('2', $sharesOf(), 'which are no longer counted');
has('2 shares', http('GET', '/wp-admin/edit.php')['body'], 'the list of posts shows the shares');
wp_delete_post($article, true);
same([], array_filter($mentions(), fn($m) => $m['post'] === $article), 'a deleted post takes its mentions with it');

// Settings and checks.
$html = $send(['do' => 'save', 'bigwide' => ['comments' => 1, 'reactions' => 'abc 🎉🎉', 'mentions' => 1] + $base]);
fresh();
$s = BigWide\settings();
same([true, '🎉', true, false], [$s['comments'], $s['reactions'], $s['mentions'], $s['mention_email']], 'the settings are saved');
has('type="checkbox" id="bigwide-comments"', $html, 'the form');
$html = $send(['do' => 'check']);
has('Comments from other domains arrive.', $html, 'the check tries the comments');
has('Mentions arrive.', $html, 'and the mentions');
$errors = [];
same(true, BigWide\cleanSettings(['comments' => 1], $s, $errors)['comments'], 'comments need mbstring and dom');
$left = [];
$imported = BigWide\importHostMeta([], $s, $left);
same([true, '🎉', true], [$imported['comments'], $imported['reactions'], $imported['mentions']], 'an import keeps them');
$interactions = http('GET', '/wp-admin/options-general.php?page=bigwide')['body'];
has('name="bigwide[mentions]" value="1" checked', preg_replace('/\s+/', ' ', str_replace("'", '"', $interactions)), 'the form shows them');
same(false, $s['show_reactions'], 'the reactions can be hidden');
$errors = [];
$timed = BigWide\cleanSettings(['edit_minutes' => ' 15 ', 'delete_minutes' => '0'], $s, $errors);
same([15, 0, []], [$timed['edit_minutes'], $timed['delete_minutes'], $errors], 'editing and deleting can have a time limit');
same([15, 0], array_map(fn($k) => BigWide\importHostMeta([], $timed, $left)[$k], ['edit_minutes', 'delete_minutes']), 'which an import keeps');
$wrong = BigWide\cleanSettings(['edit_minutes' => '-1', 'delete_minutes' => ''], $timed, $errors);
same([15, null, 1], [$wrong['edit_minutes'], $wrong['delete_minutes'], count($errors)], 'only whole minutes, or none');
lacks('name="bigwide[show_reactions]" value="1" checked', preg_replace('/\s+/', ' ', str_replace("'", '"', $interactions)), 'as the form shows');

// The settings of 0.1, and a database that refuses a value.
update_option('bigwide', ['name' => 'Old']);
same('Old', BigWide\settings()['name'], 'settings that an older version stored');
add_filter('pre_update_option_bigwide', $refuse = fn($new, $old) => $old, 10, 2);
ok(!BigWide\saveSettings(['name' => 'New'] + BigWide\settings()), 'settings that can’t be saved');
remove_filter('pre_update_option_bigwide', $refuse);
ok(BigWide\saveSettings(['name' => 'New 🌊'] + BigWide\settings()), 'settings that can');
same('New 🌊', BigWide\settings()['name'], 'with emoji');
