<?php
defined('WP_UNINSTALL_PLUGIN') || exit;

// Comments from other domains stay: they are part of the site.
$bigwideClean = function () {
    global $wpdb;
    foreach ($wpdb->get_col("SELECT option_name FROM $wpdb->options WHERE option_name = 'bigwide' OR option_name LIKE 'bigwide\\_%' OR option_name LIKE '\\_transient\\_bigwide\\_%'") as $name)
        str_starts_with($name, '_transient_') ? delete_transient(substr($name, 11)) : delete_option($name);
    foreach (['bigwide_id', 'bigwide_account', 'bigwide_notify', 'bigwide_data', 'bigwide_notified', 'bigwide_deleted', '_bigwide_reaction'] as $key)
        delete_metadata('comment', 0, $key, '', true);
    foreach ($wpdb->get_col("SELECT ID FROM $wpdb->posts WHERE post_type = 'bigwide_mention'") as $id)
        wp_delete_post($id, true);
    foreach (['_bigwide_reaction', '_bigwide_shares'] as $key)
        delete_metadata('post', 0, $key, '', true);
    wp_clear_scheduled_hook('bigwide_queue');
};
if (is_multisite())
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $id) {
        switch_to_blog($id);
        $bigwideClean();
        restore_current_blog();
    }
else
    $bigwideClean();
