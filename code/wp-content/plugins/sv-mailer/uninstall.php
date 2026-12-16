<?php
declare(strict_types=1);
defined('WP_UNINSTALL_PLUGIN') || exit;
global $wpdb;
delete_option('sv_mailer_settings');
wp_clear_scheduled_hook('sv_mailer_trim_log');
$table = $wpdb->prefix . 'sv_mail_log';
// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query("DROP TABLE IF EXISTS {$table}");
