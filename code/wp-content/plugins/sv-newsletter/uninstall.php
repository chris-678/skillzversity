<?php
declare(strict_types=1);
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
global $wpdb;
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}sv_send_queue");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}sv_campaigns");
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}sv_subscribers");
delete_option('sv_newsletter_settings');
wp_clear_scheduled_hook('sv_newsletter_queue');
