<?php
$_SERVER['HTTP_HOST'] = parse_url(getenv('WP_ORIGIN'), PHP_URL_HOST) . ':' . parse_url(getenv('WP_ORIGIN'), PHP_URL_PORT);
define('WP_INSTALLING', true);
require getenv('WP_DIR') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
wp_install("Tim's Photos & Notes", 'admin', 'admin@example.com', true, '', 'testpass');
update_option('siteurl', getenv('WP_ORIGIN'));
update_option('home', getenv('WP_ORIGIN'));
update_option('blogdescription', 'Fjords & rivers');
update_option('permalink_structure', '/%postname%/');
update_option('active_plugins', ['bigwide/bigwide.php']);
