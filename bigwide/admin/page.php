<?php

namespace BigWide;

defined('ABSPATH') || exit;

/**
 * Settings → Big Wide. The page handles its own form, and not options.php: adding a feed by its address loads the feed,
 * which must happen once, and not whenever the option is written.
 */

const PAGE = 'bigwide';
const NONCE = 'bigwide-settings';

function pageUrl(): string
{
    return admin_url('options-general.php?page=' . PAGE);
}

function initAdmin(string $plugin): void
{
    add_action('admin_menu', function () {
        $hook = add_options_page(__('Big Wide', 'bigwide'), __('Big Wide', 'bigwide'), 'manage_options', PAGE, __NAMESPACE__ . '\settingsPage');
        if (!$hook)
            return;
        add_action("load-$hook", __NAMESPACE__ . '\handleForm');
        add_action('admin_enqueue_scripts', fn($current) => $current === $hook && enqueueAssets());
    });
    add_filter("plugin_action_links_$plugin", fn($links) => ['settings' => '<a href="' . esc_url(pageUrl()) . '">' . esc_html__('Settings', 'bigwide') . '</a>'] + $links);
}

function enqueueAssets(): void
{
    $base = plugins_url('', __FILE__);
    wp_enqueue_media();
    wp_enqueue_style('bigwide-admin', "$base/admin.css", ['wp-color-picker', 'imgareaselect'], VERSION);
    wp_enqueue_script('bigwide-admin', "$base/admin.js", ['jquery', 'media-views', 'wp-color-picker', 'imgareaselect', 'wp-a11y'], VERSION, true);
    wp_localize_script('bigwide-admin', 'bigwideAdmin', ['images' => IMAGES, 'texts' => [
        'choose' => __('Choose image', 'bigwide'), 'crop' => __('Select and crop', 'bigwide'),
        /* translators: 1: width, 2: height in pixels */
        'tooSmall' => __('This image is too small. It must be at least %1$s × %2$s pixels.', 'bigwide'),
        /* translators: %s: width in pixels */
        'blurred' => __('The chosen part is narrower than %s pixels, so it may look blurred.', 'bigwide'),
        'moved' => __('Moved.', 'bigwide'), 'unsaved' => __('Not saved yet.', 'bigwide'),
        'copy' => __('Copy', 'bigwide'), 'copied' => __('Copied', 'bigwide'), 'notCopied' => __('Select the text to copy it', 'bigwide'),
        'noDomain' => __('Enter a domain, such as example.com.', 'bigwide'),
    ]]);
}

/** Notices that survive the redirect after a form: a list of [type, message]. */
function flash(array $notices): void
{
    set_transient('bigwide_notices_' . get_current_user_id(), packData($notices), 120);
}

function handleForm(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST')
        return;
    if (!current_user_can('manage_options'))
        wp_die(esc_html__('Sorry, you are not allowed to manage options for this site.', 'bigwide'), 403);
    check_admin_referer(NONCE);
    $post = wp_unslash($_POST);
    $notices = [];
    $s = settings();
    $unsaved = ['error', __('The settings could not be saved: the database didn’t accept them.', 'bigwide')];
    switch ($post['do'] ?? '') {
        case 'save':
            $in = is_array($post['bigwide'] ?? null) ? $post['bigwide'] : [];
            $errors = [];
            $new = cleanSettings($in, $s, $errors);
            $source = is_string($in['add_feed'] ?? null) ? $in['add_feed'] : '';
            if ($source !== '' && localFeed($source) && !in_array($source, array_column($new['feeds'], 'source'), true))
                $new['feeds'][] = ['source' => $source, 'title' => '', 'listed' => true, 'layout' => '', 'orientation' => ''];
            $address = cleanLine($in['add_url'] ?? '', 2048);
            if ($address !== '') {
                $feed = externalFeed($address);
                if (is_string($feed))
                    $errors[] = $feed;
                elseif (in_array($feed['url'], array_column(feeds($new), 'url'), true))
                    $errors[] = __('This feed is already in the list.', 'bigwide');
                else
                    $new['feeds'][] = $feed;
            }
            if (!saveSettings($new)) {
                $notices[] = $unsaved;
                break;
            }
            foreach ($errors as $e)
                $notices[] = ['error', $e];
            $notices[] = ['success', $errors ? __('The other settings were saved.', 'bigwide') : __('Settings saved.', 'bigwide')];
            break;
        case 'check':
            foreach (checkSite($foreign) ?: [['ok', __('There is nothing to check: the profile is off, and no feed has a card setting.', 'bigwide')]] as [$type, $message])
                $notices[] = [$type === 'ok' ? 'success' : $type, $message];
            if ($foreign)
                $notices[] = ['import', ''];
            break;
        case 'import':
            // Fetched again: a form field could be changed, and the document can be large.
            checkSite($foreign);
            if (!$foreign) {
                $notices[] = ['error', __('There is no other profile to import.', 'bigwide')];
                break;
            }
            $left = [];
            if (!saveSettings(importHostMeta($foreign, $s, $left))) {
                $notices[] = $unsaved;
                break;
            }
            $notices[] = ['success', __('The texts, links and feeds were imported. Check them below.', 'bigwide')];
            if ($left)
                /* translators: %s: a list of names */
                $notices[] = ['warning', sprintf(__('The file also has entries that were not imported: %s. Choose the images here yourself. The others belong to other programs and are lost if you remove the file.', 'bigwide'),
                    implode(', ', array_unique(array_map(fn($n) => cleanLine(str_replace(NS, '', $n), 100), $left))))];
            break;
        case 'download':
            nocache_headers();
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="host-meta.json"');
            echo hostMetaText();
            exit;
    }
    flash($notices);
    wp_safe_redirect(pageUrl());
    exit;
}

function printNotices(): void
{
    $key = 'bigwide_notices_' . get_current_user_id();
    $notices = unpackData(get_transient($key));
    delete_transient($key);
    foreach ($notices as [$type, $message])
        if ($type === 'import') {
            echo '<div class="notice notice-info"><form method="post"><p>' . esc_html__('You can take over the texts, links and feeds of the other file. They replace what you entered here.', 'bigwide') . '</p><p>';
            wp_nonce_field(NONCE);
            echo '<button class="button" name="do" value="import">' . esc_html__('Import from the other file', 'bigwide') . '</button></p></form></div>';
        } else
            wp_admin_notice(esc_html($message), ['type' => $type, 'dismissible' => true]);
}

function selectField(string $name, string $value, array $options, string $id = '', string $label = ''): string
{
    $out = '<select name="' . esc_attr($name) . '"' . ($id ? ' id="' . esc_attr($id) . '"' : '') . ($label ? ' aria-label="' . esc_attr($label) . '"' : '') . '>';
    foreach ($options as $v => $text)
        $out .= '<option value="' . esc_attr($v) . '"' . selected($value, (string) $v, false) . '>' . esc_html($text) . '</option>';
    return "$out</select>";
}

/** A row of the form's table; $hint and $control are HTML. */
function row(string $id, string $label, string $control, string $hint = ''): void
{
    echo '<tr><th scope="row"><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label></th><td>' . $control
        . ($hint ? '<p class="description" id="' . esc_attr($id) . '-hint">' . $hint . '</p>' : '') . '</td></tr>';
}

function textField(string $key, array $s, string $placeholder = '', string $attributes = 'class="regular-text"'): string
{
    return '<input type="text" name="bigwide[' . $key . ']" id="bigwide-' . $key . '" value="' . esc_attr($s[$key]) . '" placeholder="' . esc_attr($placeholder) . '"'
        . (isset(TEXT_FIELDS[$key]) ? ' maxlength="' . TEXT_FIELDS[$key] . '"' : '') . " aria-describedby=\"bigwide-$key-hint\" $attributes>";
}

function imageField(string $slot, array $s, string $fallback = ''): string
{
    $url = $s[$slot] ? (string) wp_get_attachment_url($s[$slot]) : '';
    $shown = $url ?: $fallback;
    return '<div class="bigwide-image" data-slot="' . $slot . '" data-fallback="' . esc_url($fallback) . '">'
        . '<input type="hidden" name="bigwide[' . $slot . ']" value="' . (int) $s[$slot] . '">'
        . '<img class="bigwide-' . $slot . '" src="' . esc_url($shown) . '" alt=""' . ($shown ? '' : ' hidden') . '>'
        . '<p><button type="button" class="button bigwide-choose" id="bigwide-' . $slot . '" aria-describedby="bigwide-' . $slot . '-hint">' . esc_html__('Choose image', 'bigwide') . '</button> '
        . '<button type="button" class="button-link bigwide-remove-image"' . ($url ? '' : ' hidden') . '>' . esc_html__('Remove', 'bigwide') . '</button></p>'
        . '<p class="bigwide-message" role="status"></p></div>';
}

function moveButtons(string $what): string
{
    /* translators: %s: the title of a feed or link */
    $up = sprintf(__('Move “%s” up', 'bigwide'), $what);
    /* translators: %s: the title of a feed or link */
    $down = sprintf(__('Move “%s” down', 'bigwide'), $what);
    return '<button type="button" class="button bigwide-up" aria-label="' . esc_attr($up) . '">↑</button> <button type="button" class="button bigwide-down" aria-label="' . esc_attr($down) . '">↓</button>';
}

function layoutOptions(): array
{
    return [
        '' => __('Regular feed', 'bigwide'),
        'cards' => __('Cards', 'bigwide'),
        'cards portrait' => __('Cards, mostly portrait', 'bigwide'),
        'cards landscape' => __('Cards, mostly landscape', 'bigwide'),
        'list' => __('Never as cards', 'bigwide'),
    ];
}

function feedRow(int $i, array $f): void
{
    $name = "bigwide[feeds][$i]";
    $title = $f['title'] ?: $f['default'];
    $layout = trim("{$f['layout']} {$f['orientation']}");
    echo '<tr><td><input type="hidden" name="' . $name . '[source]" value="' . esc_attr($f['source']) . '">';
    if ($f['source'] === 'url')
        echo '<input type="hidden" name="' . $name . '[url]" value="' . esc_attr($f['url']) . '">';
    echo '<input type="text" name="' . $name . '[title]" value="' . esc_attr($f['title']) . '" placeholder="' . esc_attr($f['default']) . '" maxlength="' . MAX_LABEL . '" aria-label="' . esc_attr__('Title', 'bigwide') . '">'
        . '<br><a href="' . esc_url($f['url']) . '"><code>' . esc_html(preg_replace('#^https?://#', '', $f['url'])) . '</code></a></td><td>'
        /* translators: %s: a feed's title */
        . '<input type="checkbox" name="' . $name . '[listed]" value="1"' . checked($f['listed'], true, false) . ' aria-label="' . esc_attr(sprintf(__('Show “%s” in the profile', 'bigwide'), $title)) . '"></td><td>'
        . ($f['source'] === 'url'
            // The other site decides.
            ? esc_html(layoutOptions()[$layout] ?? '')
            /* translators: %s: a feed's title */
            : selectField("{$name}[layout]", $layout, layoutOptions(), '', sprintf(__('How readers show “%s”', 'bigwide'), $title)))
        . '</td><td class="bigwide-order">' . moveButtons($title) . '</td><td>'
        /* translators: %s: a feed's title */
        . '<label><input type="checkbox" name="' . $name . '[remove]" value="1" aria-label="' . esc_attr(sprintf(__('Remove “%s”', 'bigwide'), $title)) . '"> ' . esc_html__('Remove', 'bigwide') . '</label></td></tr>';
}

function linkRow(int $i, array $l): void
{
    $name = "bigwide[links][$i]";
    echo '<tr><td>' . selectField("{$name}[kind]", $l['kind'], ['web' => __('Web page', 'bigwide'), 'profile' => __('Profile of another domain', 'bigwide')], '', __('Kind of link', 'bigwide'))
        . '</td><td><input type="text" name="' . $name . '[label]" value="' . esc_attr($l['label']) . '" maxlength="' . MAX_LABEL . '" aria-label="' . esc_attr__('Label', 'bigwide') . '">'
        . '</td><td><input type="text" class="regular-text" name="' . $name . '[url]" value="' . esc_attr($l['url']) . '" inputmode="url" aria-label="' . esc_attr__('Address', 'bigwide') . '">'
        . '</td><td class="bigwide-order">' . moveButtons($l['label'] ?: $l['url']) . '</td></tr>';
}

/** The profile roughly as a reader shows it, from the saved settings. */
function preview(array $s): void
{
    $v = profileValues($s);
    $host = ltrim(handle(), '@') ?: (string) parse_url(home_url(), PHP_URL_HOST);
    echo '<div class="bigwide-preview"' . ($v['color'] ? ' style="--bigwide-color:' . esc_attr($v['color']) . '"' : '') . '>';
    if ($v['banner'])
        echo '<img class="bigwide-banner" src="' . esc_url($v['banner']) . '" alt="">';
    if ($v['avatar'])
        echo '<img class="bigwide-avatar is-' . esc_attr($v['avatar_shape']) . '" src="' . esc_url($v['avatar']) . '" alt="">';
    echo '<p class="bigwide-name">' . esc_html($v['title'] ?: $v['name'] ?: $host) . '</p><p class="bigwide-handle">@' . esc_html($host) . '</p><p>' . esc_html($v['summary']) . '</p>';
    if ($s['links']) {
        echo '<ul>';
        foreach ($s['links'] as $l) {
            $domain = (string) parse_url($l['url'], PHP_URL_HOST);
            echo '<li>' . ($l['kind'] === 'profile'
                ? ($l['label'] !== '' ? esc_html($l['label']) . ': ' : '') . '<a href="' . esc_url($l['url']) . '">' . esc_html($domain) . '</a>'
                : '<a href="' . esc_url($l['url']) . '">' . esc_html($l['label'] ?: $l['url']) . '</a>') . '</li>';
        }
        echo '</ul>';
    }
    $listed = array_filter(feeds($s), fn($f) => $f['listed']);
    if ($listed)
        echo '<p class="bigwide-feeds">' . implode(' ', array_map(fn($f) => '<span>' . esc_html($f['title'] ?: $f['default']) . ($f['layout'] === 'cards' ? ' ▦' : '') . '</span>', $listed)) . '</p>';
    echo '</div>';
}

/** Makes the content of a backup file (admin.js). The fields have no names: nothing here is sent. */
function backupGenerator(): void
{
    $host = (string) parse_url(home_url(), PHP_URL_HOST);
    $field = fn(string $id) => '<input type="text" class="regular-text" id="bigwide-backup-' . $id . '" value="' . esc_attr($host) . '" spellcheck="false" autocapitalize="off">';
    echo '<h2 id="bigwide-generator">' . esc_html__('Make a backup file', 'bigwide') . '</h2><p>' . sprintf(
        /* translators: %s: a file name */
        esc_html__('Save this text as a file, for example %s, and upload it to the other service. Then enter its address above.', 'bigwide'), '<code>backup.json</code>')
        . '</p><div class="bigwide-generator"><table class="form-table" role="presentation">';
    row('bigwide-backup-subject', __('The domain the file is about', 'bigwide'), $field('subject'));
    row('bigwide-backup-primary', __('Where the profile is now', 'bigwide'), $field('primary'),
        esc_html__('The same domain, as long as you have it. If you lose it, enter your new domain here, and replace the file.', 'bigwide'));
    echo '</table><pre class="bigwide-file">' . esc_html(backupFile("https://$host/")) . '</pre><p><button type="button" class="button bigwide-copy">' . esc_html__('Copy', 'bigwide')
        . '</button> <button type="button" class="button bigwide-download">' . esc_html__('Download', 'bigwide') . '</button></p><div class="bigwide-moved" hidden><p>'
        /* translators: %s: a file name */
        . sprintf(esc_html__('The new domain must confirm the move, for example under “Former domains” in its settings. Its %s needs this link:', 'bigwide'), '<code>host-meta.json</code>') . '</p><pre></pre></div></div>';
}

function settingsPage(): void
{
    $s = settings();
    $v = profileValues($s);
    echo '<div class="wrap"><h1>' . esc_html__('Big Wide', 'bigwide') . '</h1>';
    printNotices();
    echo '<p>' . esc_html__('Your profile tells feed readers and social apps who you are and which feeds you have.', 'bigwide') . ' <a href="https://bigwide.net/">' . esc_html__('About Big Wide', 'bigwide') . '</a></p>';
    echo '<form method="post" id="bigwide-form">';
    wp_nonce_field(NONCE);
    // The first button of a form is the one that Enter presses.
    echo '<button name="do" value="save" class="screen-reader-text" tabindex="-1" aria-hidden="true">' . esc_html__('Save Changes', 'bigwide') . '</button>';

    echo '<h2>' . esc_html__('Profile', 'bigwide') . '</h2><table class="form-table" role="presentation">';
    row('bigwide-profile', __('Publish', 'bigwide'), '<label><input type="checkbox" id="bigwide-profile" name="bigwide[profile]" value="1"' . checked($s['profile'], true, false) . '> '
        . esc_html__('Publish the profile of this site', 'bigwide') . '</label>');
    row('bigwide-type', __('Kind of site', 'bigwide'), selectField('bigwide[type]', $s['type'], [
        '' => __('Not set (readers assume a person)', 'bigwide'), 'person' => __('Person', 'bigwide'), 'publication' => __('Publication', 'bigwide'),
        'organization' => __('Organization', 'bigwide'), 'forum' => __('Forum', 'bigwide'), 'app' => __('App', 'bigwide')], 'bigwide-type'));
    row('bigwide-name', __('Owner’s name', 'bigwide'), textField('name', $s), esc_html__('Who is behind the site: a person or an organization, e.g. Jane Doe or Acme Inc.', 'bigwide'));
    row('bigwide-title', __('Title', 'bigwide'), textField('title', $s, $v['title'] ?: $v['name']), esc_html__('What the site itself is called. If empty, the site title of WordPress.', 'bigwide'));
    row('bigwide-summary', __('Summary', 'bigwide'), textField('summary', $s, $v['summary'], 'class="large-text"'), esc_html__('One line about the site. If empty, the tagline of WordPress.', 'bigwide'));
    row('bigwide-language', __('Language', 'bigwide'), textField('language', $s, $v['language'], 'class="small-text bigwide-language"'), esc_html__('E.g. en, de or pt-BR. If empty, the language of WordPress.', 'bigwide'));
    row('bigwide-color', __('Color', 'bigwide'), textField('color', $s, '', ''), esc_html__('For readers that color the profile.', 'bigwide'));
    row('bigwide-avatar', __('Avatar', 'bigwide'), imageField('avatar', $s, get_site_icon_url(512)), esc_html__('A square image, at least 400 × 400 pixels. Without one, the site icon of WordPress.', 'bigwide'));
    row('bigwide-avatar_shape', __('Avatar shape', 'bigwide'), selectField('bigwide[avatar_shape]', $s['avatar_shape'], ['rounded' => __('Rounded corners', 'bigwide'),
        'circle' => __('Circle, for photos of people', 'bigwide'), 'square' => __('As it is, for logos with a transparent background', 'bigwide')], 'bigwide-avatar_shape'));
    row('bigwide-banner', __('Banner', 'bigwide'), imageField('banner', $s), esc_html__('Optional. A wide image, five times as wide as high, best 2500 × 500 pixels or more.', 'bigwide'));
    echo '</table>';

    echo '<h2>' . esc_html__('Feeds', 'bigwide') . '</h2><p>' . esc_html__('The first feed in the profile is your main feed. Choose “Cards” for feeds of photos and videos: readers that support it show them like Instagram or TikTok. In such a feed, all photos and videos come first, followed by the text. Your website and your other feeds don’t change.', 'bigwide') . '</p>';
    echo '<div class="bigwide-scroll"><table class="widefat striped bigwide-table"><thead><tr><th scope="col">' . esc_html__('Title and address', 'bigwide') . '</th><th scope="col">' . esc_html__('In the profile', 'bigwide')
        . '</th><th scope="col">' . esc_html__('Readers show it as', 'bigwide') . '</th><th scope="col">' . esc_html__('Order', 'bigwide') . '</th><th scope="col">' . esc_html__('Remove', 'bigwide') . '</th></tr></thead><tbody>';
    foreach (feeds($s) as $i => $f)
        feedRow($i, $f);
    echo '</tbody></table></div><p><label for="bigwide-add-feed">' . esc_html__('Add a feed of this site:', 'bigwide') . '</label> <select name="bigwide[add_feed]" id="bigwide-add-feed"><option value="">—</option>';
    foreach (availableFeeds($s) as $group => $sources) {
        echo '<optgroup label="' . esc_attr($group) . '">';
        foreach ($sources as $source => $title)
            echo '<option value="' . esc_attr($source) . '">' . esc_html($title) . '</option>';
        echo '</optgroup>';
    }
    echo '</select></p><p><label for="bigwide-add-url">' . esc_html__('Or a feed somewhere else, such as a podcast:', 'bigwide') . '</label> <input type="text" class="regular-text" name="bigwide[add_url]" id="bigwide-add-url" inputmode="url" placeholder="https://"> '
        . '<button class="button" name="do" value="save">' . esc_html__('Add and save', 'bigwide') . '</button></p>';

    echo '<h2>' . esc_html__('Links', 'bigwide') . '</h2><p>' . esc_html__('Pages you want visitors to find, such as a shop, and profiles of other domains, with a label like “Run by”. To remove a link, empty its address.', 'bigwide') . '</p>';
    echo '<div class="bigwide-scroll"><table class="widefat striped bigwide-table" id="bigwide-links"><thead><tr><th scope="col">' . esc_html__('Kind', 'bigwide') . '</th><th scope="col">' . esc_html__('Label', 'bigwide')
        . '</th><th scope="col">' . esc_html__('Address', 'bigwide') . '</th><th scope="col">' . esc_html__('Order', 'bigwide') . '</th></tr></thead><tbody>';
    foreach ([...$s['links'], ['kind' => 'web', 'label' => '', 'url' => '']] as $i => $l)
        linkRow($i, $l);
    echo '</tbody></table></div><p><button type="button" class="button" id="bigwide-add-link">' . esc_html__('Another link', 'bigwide') . '</button></p>';

    echo '<h2>' . esc_html__('Backup', 'bigwide') . '</h2><p>' . esc_html__('If you ever lose your domain, a backup file tells the people who follow you where to find you. It is a small file on another website. Their apps remember its address, so set it up while your domain works: it can’t help anyone who hasn’t seen it before.', 'bigwide')
        . '</p><table class="form-table" role="presentation">';
    row('bigwide-backups', __('Backup files', 'bigwide'), '<textarea name="bigwide[backups]" id="bigwide-backups" class="large-text code" rows="3" spellcheck="false" placeholder="https://example.github.io/backup.json" aria-describedby="bigwide-backups-hint">' . esc_textarea(implode("\n", $s['backups'])) . '</textarea>',
        esc_html__('One address per line. Put the file online first, on a service that doesn’t depend on your domain, such as GitHub Pages. To change an address, add the new one, and keep the old one for a few months.', 'bigwide')
        . ' <a href="#bigwide-generator">' . esc_html__('Make a backup file', 'bigwide') . '</a>');
    echo '</table>';

    echo '<h2>' . esc_html__('Moving to another domain', 'bigwide') . '</h2><p>' . esc_html__('The people who follow you can come along to another domain, if both domains say so: the old one redirects to the new one, and the new one names the old one as a former domain. Set up the new domain first.', 'bigwide')
        . '</p><table class="form-table" role="presentation">';
    $domain = fn(string $origin) => (string) parse_url($origin, PHP_URL_HOST);
    row('bigwide-redirect', __('Redirect to', 'bigwide'), '<input type="text" name="bigwide[redirect]" id="bigwide-redirect" value="' . esc_attr($domain($s['redirect'])) . '" class="regular-text" placeholder="new.example.com" spellcheck="false" autocapitalize="off" aria-describedby="bigwide-redirect-hint">',
        esc_html__('Your new domain, if you leave this one. Keep this site online for at least a year, so that everybody’s apps notice. If you have backup files, change them to the new domain, too: apps warn your followers if the files and the redirect disagree.', 'bigwide'));
    row('bigwide-formers', __('Former domains', 'bigwide'), '<textarea name="bigwide[formers]" id="bigwide-formers" class="large-text code" rows="2" spellcheck="false" placeholder="old.example.com" aria-describedby="bigwide-formers-hint">' . esc_textarea(implode("\n", array_map($domain, $s['formers']))) . '</textarea>',
        esc_html__('The domains where this profile was before, one per line. This confirms that you moved here.', 'bigwide'));
    // The other fields of a feed are in feedRow(), with the same index.
    $moved = array_filter(feeds($s), fn($f) => !empty($f['replaces']) || $s['formers'] && $f['listed']);
    foreach ($moved as $i => $f)
        /* translators: %s: a feed's title */
        row("bigwide-replaces-$i", sprintf(__('Former addresses of “%s”', 'bigwide'), $f['title'] ?: $f['default']), '<textarea name="bigwide[feeds][' . $i . '][replaces]" id="bigwide-replaces-' . $i . '" class="large-text code" rows="2" spellcheck="false" placeholder="https://old.example.com/feed/" aria-describedby="bigwide-replaces-' . $i . '-hint">'
            . esc_textarea(implode("\n", $f['replaces'] ?? [])) . '</textarea>', esc_html__('The addresses that this feed had on your former domain, one per line. Apps that move here replace them with this feed.', 'bigwide'));
    if (!$moved)
        echo '<tr><th scope="row">' . esc_html__('Former addresses of feeds', 'bigwide') . '</th><td>' . esc_html__('Once you have saved a former domain, you can enter here which addresses your feeds had there.', 'bigwide') . '</td></tr>';
    echo '</table>';

    echo '<h2>' . esc_html__('Comments and reactions', 'bigwide') . '</h2><p>' . sprintf(
        /* translators: %s: a link to the settings of WordPress */
        esc_html__('People who read your feeds in an app for Big Wide can comment there, with their own domain and without an account here. Their comments become ordinary comments of this site. The rules under %s apply, also for moderation, e-mails, closed posts and nesting. An author counts as approved before if a comment from the same domain was.', 'bigwide'),
        '<a href="' . esc_url(admin_url('options-discussion.php')) . '">' . esc_html__('Settings → Discussion', 'bigwide') . '</a>') . '</p><table class="form-table" role="presentation">';
    row('bigwide-comments', __('Comments', 'bigwide'), '<label><input type="checkbox" id="bigwide-comments" name="bigwide[comments]" value="1"' . checked($s['comments'], true, false) . '> '
        . esc_html__('Accept comments and reactions from other domains', 'bigwide') . '</label>');
    row('bigwide-reactions', __('Reactions', 'bigwide'), '<input type="text" name="bigwide[reactions]" id="bigwide-reactions" value="' . esc_attr($s['reactions']) . '" class="regular-text" aria-describedby="bigwide-reactions-hint">',
        /* translators: %d: a number */
        esc_html(sprintf(__('The emoji that readers can choose from, at most %d. If empty, there are no reactions. Feeds and the website show only how many there are, never who reacted.', 'bigwide'), MAX_REACTIONS)));
    $minutes = fn(string $key) => '<input type="number" min="0" max="99999999" step="1" name="bigwide[' . $key . ']" id="bigwide-' . $key . '" value="' . esc_attr((string) $s[$key]) . '" class="small-text" aria-describedby="bigwide-' . $key . '-hint"> ' . esc_html__('minutes', 'bigwide');
    row('bigwide-edit_minutes', __('Editing', 'bigwide'), $minutes('edit_minutes'),
        esc_html__('How long people on other domains can edit a comment after it was published. If empty, there is no limit; with 0, they can’t. You can always edit comments here.', 'bigwide'));
    row('bigwide-delete_minutes', __('Deleting', 'bigwide'), $minutes('delete_minutes'),
        esc_html__('How long they can delete it. A deleted comment with replies becomes the note “This comment was deleted.”, so that the replies stay.', 'bigwide'));
    row('bigwide-show_reactions', __('Website', 'bigwide'), '<label><input type="checkbox" id="bigwide-show_reactions" name="bigwide[show_reactions]" value="1"' . checked($s['show_reactions'], true, false) . '> '
        . esc_html__('Show the reactions below posts and comments', 'bigwide') . '</label>');
    echo '</table>';

    echo '<h2>' . esc_html__('Mentions and shares', 'bigwide') . '</h2><p>' . esc_html__('Other sites can tell yours when a post there names your handle, or answers, shares or links to one of your posts. Every mention is checked by loading that post. The list is under Comments → Mentions, and is private.', 'bigwide') . '</p><table class="form-table" role="presentation">';
    row('bigwide-mentions', __('Mentions', 'bigwide'), '<label><input type="checkbox" id="bigwide-mentions" name="bigwide[mentions]" value="1"' . checked($s['mentions'], true, false) . '> '
        . esc_html__('Accept mentions, and show in the feeds how often a post was shared', 'bigwide') . '</label>');
    row('bigwide-mention_email', __('E-mail', 'bigwide'), '<label><input type="checkbox" id="bigwide-mention_email" name="bigwide[mention_email]" value="1"' . checked($s['mention_email'], true, false) . '> '
        /* translators: %s: an e-mail address */
        . esc_html(sprintf(__('Send an e-mail to %s for every new mention', 'bigwide'), get_option('admin_email'))) . '</label>');
    echo '</table>';

    echo '<p class="submit"><button class="button button-primary" name="do" value="save">' . esc_html__('Save Changes', 'bigwide') . '</button></p></form>';
    backupGenerator();

    if ($s['profile']) {
        echo '<h2>' . esc_html__('Preview', 'bigwide') . '</h2><p>' . esc_html__('The saved profile, roughly as readers show it.', 'bigwide') . '</p>';
        preview($s);
    }
    echo '<h2>' . esc_html__('Check', 'bigwide') . '</h2><p>' . sprintf(
        /* translators: %s: a link to the file */
        esc_html__('Loads %s and your card feeds as a reader would, and says what is wrong.', 'bigwide'), '<a href="' . esc_url(hostMetaUrl()) . '"><code>' . esc_html(HOST_META_PATH) . '</code></a>') . '</p><form method="post"><p>';
    wp_nonce_field(NONCE);
    echo '<button class="button" name="do" value="check">' . esc_html__('Check now', 'bigwide') . '</button> <button class="button" name="do" value="download">' . esc_html__('Download host-meta.json', 'bigwide') . '</button></p></form></div>';
}
