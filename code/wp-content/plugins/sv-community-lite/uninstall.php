<?php
declare(strict_types=1);
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
global $wpdb;
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}sv_activity");
delete_option('sv_community_settings');
wp_clear_scheduled_hook('sv_community_cleanup');
