<?php
declare(strict_types=1);
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
global $wpdb;
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}sv_feedback");
delete_option('sv_feedback_settings');
