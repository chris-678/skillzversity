<?php
declare(strict_types=1);
defined('WP_UNINSTALL_PLUGIN') || exit;
global $wpdb;
delete_option('sv_social_settings');
$table = $wpdb->prefix . 'sv_social_log';
// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query("DROP TABLE IF EXISTS {$table}");
// User meta (sv_social_* provider links and avatars) is intentionally kept:
// it is harmless if the plugin returns, and deleting it would silently
// unlink every social account.
