<?php
declare(strict_types=1);
defined('WP_UNINSTALL_PLUGIN') || exit;
global $wpdb;
delete_option('sv_guard_settings');
$table = $wpdb->prefix . 'sv_login_attempts';
// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query("DROP TABLE IF EXISTS {$table}");
flush_rewrite_rules();
