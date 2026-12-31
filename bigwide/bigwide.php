<?php
/**
 * Plugin Name: Big Wide
 * Plugin URI: https://bigwide.net/
 * Description: Gives your site a Big Wide profile, shows photo and video feeds as cards, and lets people comment, react and mention you from their feed readers.
 * Version: 0.3.1
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * License: MIT
 * License URI: https://opensource.org/licenses/MIT
 * Text Domain: bigwide
 */

namespace BigWide;

defined('ABSPATH') || exit;

const VERSION = '0.3.1';

foreach (['settings', 'feeds', 'hostmeta', 'media', 'cards', 'markdown', 'commenthtml', 'network', 'reader', 'queue', 'comments', 'reactions', 'notify', 'mentions'] as $file)
    require_once __DIR__ . "/includes/$file.php";

initHostMeta();
initFeeds();
initCards();
initQueue();
initComments();
initReactions();
initNotify();
initMentions();
register_deactivation_hook(__FILE__, fn() => wp_clear_scheduled_hook(QUEUE_HOOK));

if (is_admin()) {
    require_once __DIR__ . '/includes/check.php';
    require_once __DIR__ . '/admin/page.php';
    require_once __DIR__ . '/admin/mentions.php';
    initMentionsPage();
    initAdmin(plugin_basename(__FILE__));
}
