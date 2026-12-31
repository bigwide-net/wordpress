# Big Wide for WordPress

A WordPress plugin that connects a site to [Big Wide](https://bigwide.net/): it gives it a profile, turns feeds of photos and videos into card feeds, and lets people comment, react, mention and share from their feed readers.

> **Experimental:** the names in `host-meta.json` will change when Site Profiles moves to SocialSpec. The plugin stores plain settings and generates the file, so an update will be enough.

It implements the publisher's side of:

- [Site Profiles](https://github.com/bigwide-net/RFCs/blob/main/Identity-and-Access/Site-Profiles.md): `/.well-known/host-meta.json` with the site's kind, name, title, summary, language, color, avatar, banner, feeds and links, and the site's handle in its RSS feeds.
- [Card Feeds](https://github.com/bigwide-net/RFCs/blob/main/Feed-Extensions/Card-Feeds.md): the card hint, several photos, videos and audio clips per post as Media RSS, and fallback HTML for older readers.

- [Feed Submissions](https://github.com/bigwide-net/RFCs/blob/main/Interactions/Feed-Submissions.md): comments and reactions from other domains, with edits and deletes, and [Comment HTML](https://github.com/bigwide-net/RFCs/blob/main/HTML/Comment-HTML.md) and Markdown.
- [Mentions](https://github.com/bigwide-net/RFCs/blob/main/Interactions/Mentions.md): receives mentions of the site's handle and answers to its posts, and tells the people whom a comment answers or names.
- [Sharing and Linking](https://github.com/bigwide-net/RFCs/blob/main/Interactions/Sharing-and-Linking.md): receives shares, quotes and links, and shows their number in the feeds.

It doesn't write share cards into posts, nor send mentions for the posts of the site.

## Install

Needs WordPress 6.5 and PHP 8.1 (with the `dom` extension for card feeds, and also `mbstring` for comments and mentions).

1. Download [bigwide.zip](https://github.com/bigwide-net/wordpress/releases/latest/download/bigwide.zip), and upload it under *Plugins → Add New → Upload Plugin*. In a clone, `scripts/make-zip.sh` makes the zip.
2. Open *Settings → Big Wide*. The profile starts with the site title, the tagline, the language and the site icon of WordPress.
3. Press **Check now**. It loads the profile and the card feeds as a reader would, and says what is wrong.

To update, upload the new `bigwide.zip` the same way; WordPress asks whether to replace the installed version.

## Card feeds

Add the feed of a category, tag or post type under *Feeds*, and choose *Cards*. Then publish posts with galleries, images, videos or audio in it, from the block editor or the classic one.

- **Only that feed changes.** Its items start with all photos and videos, followed by the text. The website and the other feeds stay as they are, also for the same posts.
- **Sizes.** Photos from the media library come in all sizes that WordPress made of them, except the cut ones.
- **Descriptions** are the alt texts, else the captions. Captions also stay in the text.
- **The featured image** is the item's thumbnail, and its photo if the post has no other media.
- **At most 20** media per post. The rest stays in the text.

What it doesn't do yet: separate portrait and landscape versions of a photo or video, HLS for uploaded videos, embedded players such as YouTube (they stay in the text), and card feeds in Atom.

## Comments and reactions

Off until you turn them on under *Settings → Big Wide*. The feeds then say where to send comments, and the comments arrive as ordinary WordPress comments.

- **The author is a domain**, which the plugin verifies. The website shows it next to the name: *Bob (@bob.example)*.
- **Your rules apply**: *Settings → Discussion* decides about moderation, e-mails, disallowed words, nesting, and closing old posts. "Previously approved" goes by the domain. Two rules don't apply: that authors must register, and that they must leave an e-mail address.
- **Formatting**: bold, italics, links, code, quotes and lists; no images, tables or headlines. At most 5,000 characters.
- **Authors can edit and delete** their comments, always or only for some minutes after publication, as you choose. An edit is moderated like a new comment.
- **A deleted comment with answers** becomes the note *This comment was deleted.*, so that the answers stay. Without answers, it disappears. If you move a comment with answers to the trash, the feeds show the same note.
- **Answers.** When you or a visitor answers such a comment on the website, its author gets a notification, if their domain accepts them.
- **Reactions** are kept with the post or comment, and not as comments. The website shows their number below posts and comments, unless you turn that off, and so does the list of posts. Nobody sees who reacted, and visitors of the website can't react there. Themes can style `.bigwide-reactions`.

## Mentions and shares

Also off until you turn them on. The plugin loads every post that claims to mention the site, checks it, and lists it under *Comments → Mentions*. Only the number of shares, quotes and links is published. Pages accept classic webmentions, too, unless the plugin [Webmention](https://wordpress.org/plugins/webmention/) is active.

## Good to know

- **The profile belongs to the domain.** If WordPress runs in a folder, or the web server handles `/.well-known/` itself, download the file on the settings page and upload it to the domain's root, again after every change.
- **A backup of the domain.** Under *Backup*, enter the address of a small file on another website, which leads your followers to your new domain if you ever lose this one ([Site Profiles](https://github.com/bigwide-net/RFCs/blob/main/Identity-and-Access/Site-Profiles.md#moving-to-another-domain)). The settings page makes the file's content. Feed readers must have seen the address before, so set it up early.
- **Moving to another domain.** While you have both domains, enter the new one under *Redirect to* on the old site, and the old one under *Former domains* on the new site. Then enter below it which addresses your feeds had on the old domain, so that readers replace them. Feed readers that support it then lead your followers to the new domain.
- **An existing `host-meta.json`** comes before the plugin's. The check finds it and can import its texts, links and feeds.
- **The plugin [host-meta](https://wordpress.org/plugins/host-meta/)** may be active, too. It then serves the file, with this plugin's part in it.
- **Caches** may serve old feeds for a while after a change of the settings, and old counts. They should leave addresses with `?bigwide=` alone.
- **Security plugins** may block webmentions, which are `POST` requests with addresses of other sites. *Check now* finds out.

## Development

```sh
tests/run.sh          # in a fresh WordPress 7.2 with SQLite, downloaded to ~/.cache/bigwide-wp
BIGWIDE_CHARSET=utf8 tests/run.sh   # with a database that can't store emoji, like those of old sites
tests/run.sh 6.5      # in another version; PORT=8898 to run several at the same time
```

### Releasing

Set the version in `bigwide/bigwide.php`, in the plugin header and in `VERSION`, commit and push, then push a tag:

```sh
git tag v0.3.1 && git push origin v0.3.1
```

The [release workflow](.github/workflows/release.yml) runs the tests in WordPress 7.2 and 6.5, builds `bigwide.zip` with `scripts/build-release.sh` and publishes it as a GitHub release.

### Files

| File | What it does |
| --- | --- |
| `bigwide/includes/settings.php` | The settings and their validation |
| `bigwide/includes/feeds.php` | The site's feeds, their channel elements, and feeds on other sites |
| `bigwide/includes/hostmeta.php` | Generates and serves `host-meta.json` |
| `bigwide/includes/media.php` | Takes the media out of a post's HTML |
| `bigwide/includes/cards.php` | Writes them into card feeds |
| `bigwide/includes/network.php` | Requests to other sites, only to public addresses |
| `bigwide/includes/reader.php` | Loads and parses the posts of other sites |
| `bigwide/includes/queue.php` | The endpoints for webmentions, and the queue |
| `bigwide/includes/comments.php` | Comments from other domains, and the comment feeds |
| `bigwide/includes/commenthtml.php`, `markdown.php` | The formatting of comments; copies from [pups-php](https://github.com/bigwide-net/PUPS) |
| `bigwide/includes/reactions.php` | Reactions and their counts |
| `bigwide/includes/mentions.php` | Receives mentions and shares |
| `bigwide/includes/notify.php` | Sends notifications about published comments |
| `bigwide/includes/check.php` | *Check now*, and the import |
| `bigwide/admin/` | The settings page, and the list of mentions |
