<?php
// Comments, reactions and their notifications (included by tests.php).

const RM = 'https://rssmention.bigwide.net/';
const SOURCE = 'http://source.scripting.com/';

/** Puts a document on another site. */
function remote(string $url, string|array|null $body, int $status = 200, array $headers = []): void
{
    file_put_contents(ABSPATH . 'remote/' . md5($url), json_encode(['status' => $status, 'headers' => $headers, 'body' => is_array($body) ? json_encode($body) : (string) $body]));
}

/** What was posted to other sites since the last call: [[url, form]]. */
function posted(): array
{
    $file = ABSPATH . 'remote/log';
    $lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
    @unlink($file);
    return array_map(fn($l) => json_decode($l, true), $lines);
}

/** Drops what this process has cached: the server changes things, too. */
function fresh(): void
{
    wp_cache_flush();
}

/** Publishes an item in the feed of a domain. */
function publish(string $host, string $id, string $target, array $item, array $feed = []): string
{
    $source = $item['_source'] ?? [];
    remote("https://$host/c.json", $feed + ['version' => 'https://jsonfeed.org/version/1.1', 'title' => $host, '_source' => ['accounts' => ['socialspec' => "@$host"]],
        'items' => [['_source' => $source + ['inReplyTo' => ['value' => $target]]] + $item + ['id' => $id, 'authors' => [['name' => ucfirst(strstr($host, '.', true))]]]]]);
    return "https://$host/c.json#" . rawurlencode($id);
}

/** Sends a webmention, and waits for the result: the last status page. */
function submit(string $source, string $target): array
{
    // Not a limit for the tests.
    foreach ($GLOBALS['wpdb']->get_col("SELECT option_name FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%bigwide_rate_%'") as $o)
        delete_option($o);
    $r = http('POST', '/?bigwide=submit', [], ['source' => $source, 'target' => $target]);
    if ($r['status'] !== 201)
        return ['http' => $r['status']] + (json_decode($r['body'], true) ?? ['body' => $r['body']]);
    $url = $r['headers']['location'] ?? '';
    for ($i = 0; $i < 100; $i++) {
        $s = json_decode(http('GET', $url)['body'], true) ?? [];
        if (($s['status'] ?? '') !== 'waiting')
            break;
        usleep(50000);
    }
    // The end of the queue's work, which comes after the status.
    for ($i = 0; $i < 100 && $GLOBALS['wpdb']->get_var("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'bigwide_lock'"); $i++)
        usleep(20000);
    fresh();
    return $s;
}

/** The items of a comment feed by guid, and its channel in ''. */
function thread(string $url): array
{
    $r = http('GET', $url);
    $x = simplexml_load_string($r['body']);
    ok($x, "$url is valid XML", $r['body']);
    $out = ['' => $x->channel];
    foreach ($x ? $x->channel->item : [] as $i)
        $out[(string) $i->guid] = $i;
    return $out;
}

/** The reactions of an item or channel. */
function reactionsOf(SimpleXMLElement $e): array
{
    $out = [];
    foreach ($e->children(RM)->reaction as $r)
        $out[(string) $r->attributes()['emoji']] = (int) $r->attributes()['count'];
    return $out;
}

// ---- Texts ----

foreach (json_decode((string) @file_get_contents(__DIR__ . '/../../PUPS/lib/pups-inbox/test/markdown-cases.json') ?: '[]', true) as [$md, $html])
    same($html, BigWide\markdownHtml($md), 'Markdown: ' . json_encode($md));
foreach (json_decode((string) @file_get_contents(__DIR__ . '/../../PUPS/lib/pups-inbox/test/comment-html-cases.json') ?: '[]', true) as $c) {
    $r = BigWide\commentContent($c['source'], $c['policy']);
    same($c['expect'], isset($r['html']) ? ['html' => $r['html'], 'length' => $r['length']] : $r, "Comment HTML: {$c['name']}");
}
same(['tim.example.com', 'a.example', 'b.example'], BigWide\handles('By @tim.example.com. Not me@mail.example, @x@social.example or https://s.example/@y.example; (@a.example/@b.example) @a.example'), 'handles');
same('A @c.example', BigWide\visibleText('<p>A</p><script>x</script><pre>@a.example</pre><blockquote class="sharing-card h-cite">@b.example</blockquote>@c.example', true), 'handles don’t count in code and cards');
same(['❤️', '👍', '👨‍👩‍👧'], BigWide\reactionList(' ❤️ a1❤👍👍🏽,👨‍👩‍👧'), 'the reactions somebody enters');
$characters = ['👍', '❤️', '😂', '😮', '❤', '👍🏽', '👨‍👩‍👧', '🏳️‍🌈', '👩🏽‍💻', '🇩🇪', '🇳🇴', '🏴󠁧󠁢󠁥󠁮󠁧󠁿', '1️⃣', '⭐', '✌🏿', 'a', "e\u{301}", '한', '©️', '🫶', ' ', '日'];
same($characters, BigWide\graphemes(implode('', $characters)), 'the characters of a text');
same('https://x.example/f?a=1#https://x.example/?p=1%23comment-2%20%25', BigWide\itemAddress('https://x.example/f?a=1', 'https://x.example/?p=1#comment-2 %'), 'item addresses');

// ---- Announcing ----

$feedUrl = "$origin/feed/";
$talk = post('<p>Let’s talk</p>', ['post_title' => 'Talk & more', 'post_category' => [1]]);
$closed = post('<p>Closed</p>', ['post_title' => 'Closed', 'post_category' => [1], 'comment_status' => 'closed']);
$guid = get_post($talk)->guid;
$target = "$feedUrl#$guid";
configure([]);
$off = http('GET', '/feed/')['body'];
lacks('<rm:', $off, 'comments are off by default');
ok(http('POST', '/?bigwide=submit', [], ['source' => 'https://bob.example/f#1', 'target' => $target])['status'] !== 201, 'and not accepted');
configure(['comments' => true]);
$x = simplexml_load_string(http('GET', '/feed/')['body'])->channel;
$sub = $x->children(RM)->submissions->children(RM);
same("$origin/?bigwide=submit", (string) $sub->url, 'the feed names the endpoint');
same('full', (string) $sub->republish, 'and says that comments are published');
same(['true', '5', 'none'], array_map(fn($k) => (string) $sub->policies[0]->attributes()[$k], ['requireSocialSpec', 'maxDepth', 'title']), 'and the rules');
same('👍❤️😂😮', (string) $sub->policies[1], 'and the reactions');
$item = items($feedUrl)[$talk]['xml'];
same(['0', "$origin/?bigwide=comments&post=$talk"], [(string) $item->children(SOURCE)->comments->attributes()['count'], (string) $item->children(SOURCE)->comments->attributes()['feedUrl']], 'a post names its comment feed');
same('false', (string) items($feedUrl)[$closed]['xml']->children(RM)->commenting->children(RM)->allowComments, 'a closed post says so');

// ---- Comments ----

update_option('comment_previously_approved', 1);
$bob = publish('bob.example', 'c-1', $target, ['content_html' => '<p>ignored</p>', '_source' => ['markdown' => "**Agreed**, see https://x.example/a.\n\n```\na\n\n  b\n```\n\n- one\n- two"]]);
$r = http('OPTIONS', '/?bigwide=submit');
same(['*', 'Content-Type'], [$r['headers']['access-control-allow-origin'] ?? '', $r['headers']['access-control-allow-headers'] ?? ''], 'the endpoint answers preflights');
same(405, http('GET', '/?bigwide=submit')['status'], 'only POST');
$s = submit($bob, $target);
same('pending', $s['status'] ?? '', 'the first comment of a domain waits for approval');
$c = BigWide\commentById($s['guid']);
same(['Bob', 'https://bob.example/', '', '0', (string) $talk, 'comment'], [$c->comment_author, $c->comment_author_url, $c->comment_author_email, $c->comment_approved, $c->comment_post_ID, $c->comment_type], 'it is an ordinary comment');
$html = '<p><strong>Agreed</strong>, see <a href="https://x.example/a">https://x.example/a</a>.</p> <pre><code>a

  b
</code></pre> <ul> <li>one</li> <li>two</li> </ul>';
same($html, str_replace(' rel="nofollow ugc"', '', $c->comment_content), 'its formatting is kept');
has('rel="nofollow ugc"', $c->comment_content, 'links are marked for search engines');
same('Bob (@bob.example)', get_comment_author($c), 'the site shows the verified domain');
has('Bob', (string) @file_get_contents(ABSPATH . 'remote/mail'), 'WordPress sends its e-mail about it');
$feed = "$origin/?bigwide=comments&post=$talk";
same([''], array_keys(thread($feed)), 'nothing is published yet');
wp_set_comment_status($c->comment_ID, 'approve');
$t = thread($feed);
$i = $t[$s['guid']] ?? null;
ok($i, 'an approved comment is in the feed');
same($html, (string) $i->description, 'with its HTML');
has('**Agreed**', (string) $i->children(SOURCE)->markdown, 'and its Markdown');
same(['Bob', '@bob.example'], [(string) $i->children('http://purl.org/dc/elements/1.1/')->creator, (string) $i->children(SOURCE)->account], 'and its author');
ok(BigWide\sameTarget($target, (string) $i->children(SOURCE)->inReplyTo), 'and what it answers', (string) $i->children(SOURCE)->inReplyTo);
same('Comments on “Talk & more”', (string) $t['']->title, 'the title of the feed');
ok(count($t['']->children(RM)->submissions), 'the comment feed has the rules, too');
$s = json_decode(http('GET', "/?bigwide=status&id={$s['guid']}")['body'], true);
same(['success', "$feed#{$s['guid']}"], [$s['status'], $s['pubUrl'] ?? ''], 'and the status page knows');
same('1', (string) items($feedUrl)[$talk]['xml']->children(SOURCE)->comments->attributes()['count'], 'the post counts it');
$h = http('GET', $feed);
same(['*', 304], [$h['headers']['access-control-allow-origin'], http('GET', $feed, ['If-None-Match: ' . $h['headers']['etag']])['status']], 'the comment feed has CORS and an ETag');
has('Bob (@bob.example)', http('GET', get_permalink($talk))['body'], 'the website shows it');

// Emoji, which old databases can't store.
wp_set_comment_status(BigWide\commentById(submit(publish('wave.example', '1', $target, ['authors' => [['name' => 'Wave 🌊']], '_source' => ['markdown' => 'Hi 🌊 there']]), $target)['guid'] ?? ''), 'approve');
$i = array_values(array_filter(thread($feed), fn($i) => (string) $i->children(SOURCE)->account === '@wave.example'))[0] ?? null;
same(['<p>Hi 🌊 there</p>', 'Hi 🌊 there'], [html_entity_decode((string) $i?->description), (string) $i?->children(SOURCE)->markdown], 'emoji in a comment');
has('Wave', (string) $i->children('http://purl.org/dc/elements/1.1/')->creator, 'and in a name');
wp_delete_comment(BigWide\commentById('s-' . substr(hash('sha256', 'https://wave.example/c.json#1'), 0, 24)), true);

// Edits.
same('success', submit($bob, $target)['status'], 'sent again without a change');
same(1, (int) get_comments(['post_id' => $talk, 'count' => true]), 'it stays one comment');
publish('bob.example', 'c-1', $target, ['content_text' => "Changed <b>\nmy mind", '_commenting' => ['notifyReplies' => false]]);
same('success', submit($bob, $target)['status'], 'an edit of a known author is published');
$i = thread($feed)[$s['guid']];
same('<p>Changed &lt;b&gt;<br>my mind</p>', (string) $i->description, 'with the new text');
same(['', 'false'], [(string) $i->children(SOURCE)->markdown, (string) $i->children(RM)->commenting->children(RM)->notifyReplies], 'without the old Markdown, and with the wish not to be notified');
publish('bob.example', 'c-1', $target, ['content_text' => "Changed <b>\nmy mind"]);
submit($bob, $target);
same(0, count(thread($feed)[$s['guid']]->children(RM)->commenting), 'only notifyReplies changed');
wp_update_comment(['comment_ID' => $c->comment_ID, 'comment_content' => 'Moderated']);
same('success', submit($bob, $target)['status'], 'sent again after a moderator’s change');
same('Moderated', get_comment($c->comment_ID)->comment_content, 'which stays');

// Replies, on the website and from other domains.
$bobAddress = $s['pubUrl'];
remote('https://bob.example/.well-known/host-meta.json', ['links' => [['rel' => 'https://bigwide.net/ns/mention', 'href' => 'https://bob.example/mention']]]);
remote('https://bob.example/mention', '', 202);
remote('https://carol.example/.well-known/host-meta.json', ['links' => [['rel' => 'https://bigwide.net/ns/mention', 'href' => 'https://inbox.example/carol']]]);
remote('https://inbox.example/carol', '', 503);
posted();
$answer = wp_new_comment(wp_slash(['comment_post_ID' => $talk, 'comment_parent' => $c->comment_ID, 'comment_author' => 'Tim', 'comment_author_email' => 'admin@example.com', 'comment_author_url' => '', 'comment_content' => 'Thanks! @carol.example @bob.example @nobody.example', 'user_id' => 1]), true);
ok(wp_next_scheduled('bigwide_queue') <= time(), 'notifications don’t wait for a visitor');
BigWide\runQueue();
$answerAddress = BigWide\commentAddress(get_comment($answer));
same(['https://bob.example/mention' => ['source' => $answerAddress, 'target' => $bobAddress], 'https://inbox.example/carol' => ['source' => $answerAddress, 'target' => 'https://carol.example/']],
    array_column(posted(), 1, 0), 'the owner’s answer notifies the author, and who is named');
$jobs = array_map(fn($j) => json_decode($j, true), array_values(BigWide\jobs()));
same([1, 'carol.example'], [count($jobs), $jobs[0]['host'] ?? ''], 'a server that is down gets it later');
ok(abs($jobs[0]['due'] - time() - 300) < 10, 'in five minutes');
delete_option(array_key_first(BigWide\jobs()));
wp_update_comment(['comment_ID' => $answer, 'comment_content' => 'Thanks a lot! @carol.example']);
BigWide\runQueue();
same([], posted(), 'nobody is notified twice');
$replies = "$feed&comment=$c->comment_ID";
$i = thread($replies)["$guid#comment-$answer"] ?? null;
ok($i, 'the answer is in the feed of the replies');
same($bobAddress, (string) $i->children(SOURCE)->inReplyTo, 'and names the comment');
same('1', (string) thread($feed)[$s['guid']]->children(SOURCE)->comments->attributes()['count'], 'which counts it');
ok(!isset(thread($feed)["$guid#comment-$answer"]), 'it isn’t in the feed of the post’s comments');
$carol = publish('carol.example', 'https://carol.example/?c=1', $answerAddress, ['content_html' => '<p>Hi</p>']);
$s2 = submit($carol, $answerAddress);
same('pending', $s2['status'], 'a reply to a comment of the website');
same((string) $answer, BigWide\commentById($s2['guid'])->comment_parent, 'is in its thread');

// What isn't accepted.
$bad = function (string $what, string $code, array $item, array $feed = [], ?string $to = null) use ($target) {
    static $n = 0;
    $n++;
    $s = submit(publish('bob.example', "bad-$n", $to ?? $target, $item, $feed), $to ?? $target);
    same(['failure', $code], [$s['status'] ?? $s, $s['code'] ?? null], $what);
    ok(($s['text'] ?? '') !== '', "$what: with a reason");
};
$text = ['content_text' => 'Hello there'];
$bad('without an account', 'socialspec-missing', $text, ['_source' => []]);
$bad('with somebody else’s account', 'socialspec-mismatch', $text, ['_source' => ['accounts' => ['socialspec' => '@alice.example']]]);
$bad('an answer to something else', 'in-reply-to-mismatch', ['_source' => ['inReplyTo' => "$feedUrl#x"]] + $text);
$bad('with a title', 'title-not-allowed', ['title' => 'Hi'] + $text);
$bad('with an image', 'forbidden-element', ['content_html' => '<p>See <img src="https://x.example/i.png"></p>']);
$bad('too long', 'too-long', ['content_text' => str_repeat('a ', 3000)]);
$bad('scripts', 'forbidden-element', ['content_html' => '<p>Hi</p><script>alert(1)</script>']);
$bad('an unknown reaction', 'reaction-not-allowed', ['content_text' => '🦄']);
$s = submit('https://down.example/c.json#1', $target);
same(['failure', 'fetch-failed'], [$s['status'], $s['code']], 'a feed that can’t be loaded');
remote('https://page.example/', '<!doctype html><p>Hi</p>');
same('invalid-feed', submit('https://page.example/', $target)['code'], 'a page is no feed');
foreach (['a post that doesn’t exist' => "$feedUrl#$origin/?p=99999", 'a closed post' => "$feedUrl#" . get_post($closed)->guid, 'another site' => 'https://x.example/feed/#1', 'no feed' => get_permalink($talk),
    'a comment that waits' => "$feed&comment=$answer#{$s2['guid']}"] as $what => $to)
    same(400, submit($bob, $to)['http'] ?? null, "refused at once: $what");
same(400, submit("$origin/feed/#1", $target)['http'] ?? null, 'refused at once: a source on this site');
same(400, submit('http://127.0.0.1/feed#1', $target)['http'] ?? null, 'refused at once: a source without a domain');
// The author is where the feed really is.
remote('https://alice.example/go', '', 302, ['location' => 'https://evil.example/c.json']);
publish('evil.example', 'e', $target, $text, ['_source' => ['accounts' => ['socialspec' => '@alice.example']]]);
same('socialspec-mismatch', submit('https://alice.example/go#e', $target)['code'] ?? '', 'a redirect to another domain');
// An RSS source, on the second page of its feed.
$rss = fn(string $items, string $channel = '') => '<?xml version="1.0"?><rss version="2.0" xmlns:s="http://source.scripting.com/" xmlns:a="http://www.w3.org/2005/Atom" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><title>Dora</title>' . $channel . "$items</channel></rss>";
remote('https://dora.example/feed', $rss('<item><guid>new</guid></item>', '<a:link rel="next" href="/feed/2"/>'));
remote('https://dora.example/feed/2', $rss('<item><guid>https://dora.example/1</guid><description>&lt;p&gt;From RSS&lt;/p&gt;</description><dc:creator>@Dora @alice.example</dc:creator><s:account service="socialspec">@dora.example</s:account><s:inReplyTo>' . esc_xml($target) . '</s:inReplyTo></item>'));
$s = submit('https://dora.example/feed#https://dora.example/1', $target);
same('pending', $s['status'], 'a comment from an RSS feed');
same('Dora alice.example', BigWide\commentById($s['guid'])->comment_author, 'a name can’t have handles');
wp_trash_comment(BigWide\commentById($s['guid']));
same('moderation-rejected', submit('https://dora.example/feed#https://dora.example/1', $target)['code'] ?? '', 'what a moderator threw away stays there');
update_option('disallowed_keys', 'spammer.example');
same('moderation-rejected', submit(publish('spammer.example', '1', $target, $text), $target)['code'] ?? '', 'the disallowed words apply to domains');
update_option('disallowed_keys', '');
same('pending', submit(publish('eve.example', '1', $target, ['authors' => [['name' => 'Bob']]] + $text), $target)['status'], 'a known name on another domain isn’t known');
$long = submit(publish('bob.example', 'links', $target, ['content_text' => 'https://a.example https://b.example https://c.example']), $target);
same('pending', $long['status'], 'the limit for links applies');
update_option('thread_comments', 0);
$bad('a reply without threads', 'max-depth', $text, [], $answerAddress);
update_option('thread_comments', 1);

// ---- Reactions ----

$react = fn(string $host, string $emoji, string $to, string $id = 'r') => submit(publish($host, $id, $to, ['content_text' => $emoji]), $to);
$modified = http('GET', '/feed/')['headers']['etag'];
same(['success', '👍'], array_slice(array_values($react('bob.example', '👍🏽', $target)), 0, 2), 'a reaction');
same(200, http('GET', '/feed/', ["If-None-Match: $modified"])['status'], 'the feed is new for conditional requests');
$react('carol.example', '❤', $target);
$react('dora.example', '👍', $target);
same(['👍' => 2, '❤️' => 1], reactionsOf(items($feedUrl)[$talk]['xml']), 'the post counts them');
$react('bob.example', '❤️', $target, 'r2');
same(['👍' => 1, '❤️' => 2], reactionsOf(items($feedUrl)[$talk]['xml']), 'a new reaction replaces the old one');
same('deleted', $react('carol.example', '', $target, 'r3')['status'], 'an empty comment removes it');
same(['👍' => 1, '❤️' => 1], reactionsOf(items($feedUrl)[$talk]['xml']), 'and is no longer counted');
remote('https://bob.example/c.json', ['version' => 'https://jsonfeed.org/version/1.1', 'items' => []]);
same('item-not-found', submit('https://bob.example/c.json#r', $target)['code'] ?? '', 'an old reaction that is deleted changes nothing');
same('deleted', submit('https://bob.example/c.json#r2', $target)['status'], 'the current one is removed');
$react('carol.example', '😂', $bobAddress);
same(['😂' => 1], reactionsOf(thread($feed)[BigWide\splitRef($bobAddress)[1]]), 'comments have reactions, too');
same(['👍' => 1], reactionsOf(items($feedUrl)[$talk]['xml']), 'apart from the post’s');

// On the website.
$chips = function (string $url): array {
    preg_match_all('#<div class="bigwide-reactions"[^>]*>(.*?)</div>#', http('GET', $url)['body'], $m);
    return $m[1];
};
$talkPage = get_permalink($talk);
same(['<span>👍 1</span>', '<span>😂 1</span>'], $chips($talkPage), 'the website shows the reactions to the post and the comment');
has('.bigwide-reactions{', http('GET', $talkPage)['body'], 'with their style');
$cleaned = [];
add_action('clean_post_cache', $clean = function ($id) use (&$cleaned) { $cleaned[] = $id; });
BigWide\react('comment', (int) BigWide\commentById(BigWide\splitRef($bobAddress)[1])->comment_ID, 'erin.example', '👍', 'x');
same([$talk], $cleaned, 'a new reaction clears the cached page');
remove_action('clean_post_cache', $clean);
same(['<span>👍 1</span>', '<span>👍 1</span><span>😂 1</span>'], $chips($talkPage), 'in the order of the settings');
BigWide\react('comment', (int) BigWide\commentById(BigWide\splitRef($bobAddress)[1])->comment_ID, 'erin.example', null, 'x');
lacks('bigwide-reactions', http('GET', $feedUrl)['body'] . http('GET', $feed)['body'] . http('GET', "/?rest_route=/wp/v2/posts/$talk")['body'], 'but not the feeds and the API');
$quiet = post('<p>Quiet</p>');
same([], $chips(get_permalink($quiet)), 'a post without reactions has none');
wp_delete_post($quiet, true);
wp_update_post(['ID' => $talk, 'post_password' => 'x']);
same([], $chips($talkPage), 'nor has a post with a password');
wp_update_post(['ID' => $talk, 'post_password' => '']);
$was = get_option('bigwide');
BigWide\saveSettings(['show_reactions' => false] + BigWide\settings());
same([], $chips($talkPage), 'the setting turns them off');
lacks('.bigwide-reactions{', http('GET', $talkPage)['body'], 'and the style');
update_option('bigwide', $was);
$before = get_comments_number($talk);
same((int) $before, (int) get_comments(['post_id' => $talk, 'status' => 'approve', 'count' => true]), 'reactions aren’t comments');

// ---- Deleting ----

remote('https://bob.example/c.json', '', 404);
same('fetch-failed', submit($bob, $target)['code'] ?? '', 'a 404 deletes nothing');
ok(get_comment($c->comment_ID), 'the comment is still there');
remote('https://bob.example/c.json', '', 410);
$age = function (int $id, int $minutes) {
    $gmt = gmdate('Y-m-d H:i:s', time() - $minutes * 60);
    wp_update_comment(['comment_ID' => $id, 'comment_date' => get_date_from_gmt($gmt), 'comment_date_gmt' => $gmt]);
};
$rules = fn() => array_map(fn($k) => (string) simplexml_load_string(http('GET', '/feed/')['body'])->channel->children(RM)->submissions->children(RM)->policies[0]->attributes()[$k], ['allowEdit', 'allowDelete']);
same(['true', 'true'], $rules(), 'without limits, the feed allows edits and deletes');
$noLimit = BigWide\settings();
BigWide\saveSettings(['edit_minutes' => 15, 'delete_minutes' => 5] + $noLimit);
same(['15', '5'], $rules(), 'the feed names the limits');
$age((int) $c->comment_ID, 10);
publish('bob.example', 'c-1', $target, ['content_text' => 'In time']);
same('success', submit($bob, $target)['status'], 'an edit within the limit');
same('In time', wp_strip_all_tags(get_comment($c->comment_ID)->comment_content), 'is published');
$age((int) $c->comment_ID, 20);
publish('bob.example', 'c-1', $target, ['content_text' => 'Too late']);
same('edit-not-allowed', submit($bob, $target)['code'] ?? '', 'a later one is refused');
same('In time', wp_strip_all_tags(get_comment($c->comment_ID)->comment_content), 'and changes nothing');
publish('bob.example', 'c-1', $target, ['content_text' => 'In time']);
same('success', submit($bob, $target)['status'], 'sent again without a change after the limit');
remote('https://bob.example/c.json', '', 410);
$s = submit($bob, $target);
same(['item-not-found', '1'], [$s['code'] ?? '', get_comment($c->comment_ID)->comment_approved], 'a delete after the limit changes nothing');
BigWide\saveSettings(['delete_minutes' => 0] + $noLimit);
same(['true', '0'], $rules(), '0 minutes: never');
$age((int) $c->comment_ID, 0);
same('item-not-found', submit($bob, $target)['code'] ?? '', 'then nobody can delete');
BigWide\saveSettings($noLimit);

// A comment with answers becomes a stub.
$bobId = BigWide\splitRef($bobAddress)[1];
$carolId = BigWide\commentById($s2['guid'])->comment_ID;
$total = (int) get_comments_number($talk);
posted();
$s = submit($bob, $target);
same('deleted', $s['status'], 'a 410 deletes the comment');
fresh();
$stub = get_comment($c->comment_ID);
same(['[deleted]', '', '<em>This comment was deleted.</em>', '1'], [$stub->comment_author, $stub->comment_author_url, $stub->comment_content, $stub->comment_approved], 'a stub takes its place');
same(['1', $total], [get_comment($answer)->comment_approved, (int) get_comments_number($talk)], 'and the answers stay');
$i = thread($feed)[$bobId] ?? null;
same(['<p><em>This comment was deleted.</em></p>', '[deleted]', '', '', 'false', '1'], [(string) $i?->description, (string) $i?->children('http://purl.org/dc/elements/1.1/')->creator, (string) $i?->link, (string) $i?->children(SOURCE)->account,
    (string) $i?->children(RM)->commenting->children(RM)->allowComments, (string) $i?->children(SOURCE)->comments->attributes()['count']], 'the feed shows it');
same([], reactionsOf($i), 'without reactions');
$t = thread($replies);
same(['Replies to a deleted comment on “Talk & more”', true], [(string) $t['']->title, isset($t["$guid#comment-$answer"])], 'the feed of the answers stays');
$page = http('GET', $talkPage)['body'];
has('This comment was deleted.', $page, 'and so does the website');
lacks('bob.example)', $page, 'without the author');
BigWide\runQueue();
same([], posted(), 'nobody is notified of it');
same('deleted', submit($bob, $target)['status'], 'deleted again');
delete_transient('bigwide_status_' . $bobId);
same('deleted', json_decode(http('GET', "/?bigwide=status&id=$bobId")['body'], true)['status'], 'the status page still knows');
publish('bob.example', 'c-1', $target, ['content_text' => 'Back again']);
same('edit-not-allowed', submit($bob, $target)['code'] ?? '', 'it can’t be published again');
same(400, submit(publish('erin.example', '1', $bobAddress, $text), $bobAddress)['http'] ?? null, 'a deleted comment takes no answers');

// Moderators: the feeds show a comment in the trash as a stub, too.
wp_set_comment_status($carolId, 'approve');
wp_trash_comment($answer);
$t = thread($replies);
same('[deleted]', (string) $t["$guid#comment-$answer"]?->children('http://purl.org/dc/elements/1.1/')->creator, 'a comment in the trash with an answer');
ok(isset(thread("$feed&comment=$answer")[$s2['guid']]), 'whose answers stay in their feed');
publish('carol.example', 'https://carol.example/?c=1', $answerAddress, ['content_html' => '<p>Hi again</p>']);
same('success', submit($carol, $answerAddress)['status'], 'and can still be edited');
$top = wp_insert_comment(['comment_post_ID' => $talk, 'comment_author' => 'Tim', 'comment_content' => 'Top', 'comment_approved' => '1']);
$below = wp_insert_comment(['comment_post_ID' => $talk, 'comment_parent' => $top, 'comment_author' => 'Tim', 'comment_content' => 'Below', 'comment_approved' => '1']);
$n = fn() => (int) items($feedUrl)[$talk]['xml']->children(SOURCE)->comments->attributes()['count'];
$was = $n();
wp_trash_comment($top);
same([$was, $was + 1], [$n(), count(thread($feed))], 'the post counts it like the feed');
wp_trash_comment($below);
same([$was - 1, 404], [$n(), http('GET', "$feed&comment=$top")['status']], 'until its last answer is gone');

// The last answer takes the stub with it.
remote('https://carol.example/c.json', '', 410);
same('deleted', submit($carol, $answerAddress)['status'], 'the author of an answer deletes it');
fresh();
same([null, null], [get_comment($carolId), get_comment($c->comment_ID)], 'the last answer takes the stub with it');
ok(!isset(thread($feed)[$bobId]), 'also in the feed');

// ---- Limits, and jobs that fail ----

add_filter('pre_option_bigwide', $on = fn() => ['comments' => true] + BigWide\DEFAULTS);
for ($n = 0; $n < 5; $n++)
    BigWide\enqueue("flood-$n", ['kind' => 'none'], 'flood.example');
same(429, http('POST', '/?bigwide=submit', [], ['source' => 'https://flood.example/f#1', 'target' => $target])['status'], 'a host can’t fill the queue');
ok(BigWide\lockQueue(), 'the lock');
ok(!BigWide\lockQueue(), 'is taken once');
update_option('bigwide_lock', time() - 301);
$wpdb->update($wpdb->options, ['option_value' => time() - 301], ['option_name' => 'bigwide_lock']);
ok(BigWide\lockQueue(), 'and again if it was left behind');
$wpdb->delete($wpdb->options, ['option_name' => 'bigwide_lock']);
$crashed = 's-' . str_repeat('a', 24);
BigWide\enqueue($crashed, ['kind' => 'comment', 'id' => $crashed, 'source' => 'https://x.example/f', 'target' => $target, 'attempts' => 3]);
BigWide\runQueue();
same([], BigWide\jobs(), 'the queue is empty in the end');
same('failure', json_decode(http('GET', "/?bigwide=status&id=$crashed")['body'], true)['status'] ?? '', 'a comment whose processing crashes has failed');
remove_filter('pre_option_bigwide', $on);
posted();

require __DIR__ . '/network.php';
