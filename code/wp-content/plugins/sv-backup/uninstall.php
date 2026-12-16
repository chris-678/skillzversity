<?php
declare(strict_types=1);
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}
delete_option('sv_backup_settings');
delete_option('sv_backup_last');
wp_clear_scheduled_hook('sv_backup_cron');
// Backup ZIPs in uploads/sv-backups are intentionally left on disk.
