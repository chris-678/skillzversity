<?php
/**
 * Plugin Name: SV Backup
 * Description: Manual and scheduled ZIP backups of database and wp-content, with restore points. Replaces UpdraftPlus/Duplicator routine use.
 * Version: 1.0.1
 * Author: Skillzversity
 * Text Domain: sv-backup
 * Requires at least: 6.0
 * Requires PHP: 8.0
 *
 * Restore scope (honest): DB restore replays database.sql from the ZIP
 * (statement-by-statement). Files restore extracts wp-content/ entries back
 * into wp-content. A pre-restore safety backup is always created first.
 * wp-config.php is NOT included or overwritten (credentials stay put);
 * after a full restore, verify wp-config.php table prefix and salts manually.
 *
 * Filters:
 *  - sv_backup_exclude_dirs (array)  Relative wp-content dirs to skip.
 *  - sv_backup_retention (int)       Backups to keep.
 *
 * WP-CLI: wp sv-backup run | list | restore <file> [--scope=db|files|both] [--yes]
 * Recovery runbook: docs/RECOVERY.md
 *
 * @package Skillzversity\Backup
 */
declare(strict_types=1);

namespace Skillzversity\Backup;

if (!defined('ABSPATH')) {
    exit;
}

const VERSION = '1.0.1';
const OPTION  = 'sv_backup_settings';
const CRON    = 'sv_backup_cron';

final class Plugin {
    public static function boot(): void {
        register_activation_hook(__FILE__, [self::class, 'activate']);
        register_deactivation_hook(__FILE__, [self::class, 'deactivate']);
        add_action('init', [self::class, 'load_textdomain']);
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('admin_menu', [self::class, 'admin_menu']);
        add_action('admin_post_sv_backup_run', [self::class, 'handle_run']);
        add_action('admin_post_sv_backup_download', [self::class, 'handle_download']);
        add_action('admin_post_sv_backup_delete', [self::class, 'handle_delete']);
        add_action('admin_post_sv_backup_restore', [self::class, 'handle_restore']);
        add_action(CRON, [self::class, 'cron_run']);
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('sv-backup', CLI::class);
        }
    }

    public static function load_textdomain(): void {
        load_plugin_textdomain('sv-backup', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }

    public static function defaults(): array {
        return ['schedule' => 'weekly', 'retention' => 5, 'include_uploads' => 1];
    }

    public static function settings(): array {
        $s = get_option(OPTION, []);
        return wp_parse_args(is_array($s) ? $s : [], self::defaults());
    }

    public static function activate(): void {
        if (!get_option(OPTION)) {
            add_option(OPTION, self::defaults());
        }
        self::ensure_storage();
        self::reschedule();
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook(CRON);
    }

    public static function register_settings(): void {
        register_setting('sv_backup_group', OPTION, [
            'type' => 'array',
            'sanitize_callback' => [self::class, 'sanitize_settings'],
            'default' => self::defaults(),
        ]);
        add_action('update_option_' . OPTION, [self::class, 'reschedule']);
    }

    public static function sanitize_settings($input): array {
        $d = self::defaults();
        if (!is_array($input)) {
            return $d;
        }
        $schedule = sanitize_key($input['schedule'] ?? 'weekly');
        if (!in_array($schedule, ['off', 'daily', 'weekly'], true)) {
            $schedule = 'weekly';
        }
        return [
            'schedule' => $schedule,
            'retention' => max(1, min(50, absint($input['retention'] ?? 5))),
            'include_uploads' => !empty($input['include_uploads']) ? 1 : 0,
        ];
    }

    public static function reschedule(): void {
        wp_clear_scheduled_hook(CRON);
        $s = self::settings();
        if ($s['schedule'] === 'off') {
            return;
        }
        $interval = $s['schedule'] === 'daily' ? DAY_IN_SECONDS : WEEK_IN_SECONDS;
        $recurrence = $s['schedule'] === 'daily' ? 'daily' : 'weekly';
        if (!wp_next_scheduled(CRON)) {
            wp_schedule_event(time() + $interval, $recurrence, CRON);
        }
    }

    public static function storage_dir(): string {
        // Outside the webroot (Aegis, Chris approved 2026-12-30): backups in
        // uploads are one server misconfiguration away from download.
        $default = dirname(rtrim(ABSPATH, '/')) . '/private-backups/sv-backups/';
        return trailingslashit((string) apply_filters('sv_backup_storage_dir', $default));
    }

    public static function ensure_storage(): void {
        $dir = self::storage_dir();
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }
        if (!file_exists($dir . 'index.php')) {
            file_put_contents($dir . 'index.php', "<?php // Silence is golden\n");
        }
        if (!file_exists($dir . '.htaccess')) {
            file_put_contents($dir . '.htaccess', "Require all denied\nDeny from all\n");
        }
        if (!file_exists($dir . 'web.config')) {
            file_put_contents($dir . 'web.config', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n");
        }
    }

    public static function admin_menu(): void {
        add_menu_page(
            __('Backups', 'sv-backup'),
            __('Backups', 'sv-backup'),
            'manage_options',
            'sv-backup',
            [self::class, 'render_page'],
            'dashicons-backup',
            27
        );
    }

    /* ---------------- Backup engine ---------------- */

    public static function cron_run(): void {
        self::run_backup('cron');
    }

    /**
     * @return array{ok:bool,message:string,file?:string}
     */
    public static function run_backup(string $trigger = 'manual'): array {
        if (!class_exists('ZipArchive')) {
            $msg = __('ZipArchive PHP extension is missing.', 'sv-backup');
            self::log($msg, false);
            return ['ok' => false, 'message' => $msg];
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0); // phpcs:ignore
        }
        self::ensure_storage();
        $stamp = gmdate('Ymd-His');
        // Random suffix: backup names must not be guessable from the
        // clock alone (the store is .htaccess-protected, but servers
        // that ignore .htaccess should not expose a predictable URL).
        $filename = 'sv-backup-' . $stamp . '-' . bin2hex(random_bytes(4)) . '.zip';
        $path = self::storage_dir() . $filename;
        $tmp_sql = self::storage_dir() . '.db-' . $stamp . '.sql';

        try {
            $tables = self::dump_database($tmp_sql);
            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException(__('Could not create ZIP file.', 'sv-backup'));
            }
            $zip->addFile($tmp_sql, 'database.sql');

            $file_count = 0;
            $settings = self::settings();
            $exclude = apply_filters('sv_backup_exclude_dirs', ['cache', 'uploads/sv-backups', 'node_modules', 'upgrade', 'wflogs']);
            $roots = ['themes', 'plugins', 'mu-plugins'];
            if (!empty($settings['include_uploads'])) {
                $roots[] = 'uploads';
            }
            foreach ($roots as $root) {
                $base = WP_CONTENT_DIR . '/' . $root;
                if (!is_dir($base)) {
                    continue;
                }
                $file_count += self::add_dir_to_zip($zip, $base, 'wp-content/' . $root, $exclude);
            }
            // Loose files directly under wp-content (e.g. index.php).
            foreach (glob(WP_CONTENT_DIR . '/*') ?: [] as $f) {
                if (is_file($f)) {
                    $zip->addFile($f, 'wp-content/' . basename($f));
                    $file_count++;
                }
            }

            $manifest = [
                'created_at' => gmdate('c'),
                'trigger' => $trigger,
                'wp_version' => get_bloginfo('version'),
                'siteurl' => site_url(),
                'table_prefix' => $GLOBALS['wpdb']->prefix,
                'tables' => $tables,
                'file_count' => $file_count,
                'plugin' => 'sv-backup ' . VERSION,
            ];
            $zip->addFromString('manifest.json', wp_json_encode($manifest, JSON_PRETTY_PRINT));
            $zip->close();
            @unlink($tmp_sql); // phpcs:ignore

            self::prune();
            $msg = sprintf(__('Backup created: %s (%s, %d files).', 'sv-backup'), $filename, size_format((int) filesize($path)), $file_count);
            self::log($msg, true, $filename);
            return ['ok' => true, 'message' => $msg, 'file' => $filename];
        } catch (\Throwable $e) {
            @unlink($tmp_sql); // phpcs:ignore
            if (file_exists($path)) {
                @unlink($path); // phpcs:ignore
            }
            $msg = sprintf(__('Backup failed: %s', 'sv-backup'), $e->getMessage());
            self::log($msg, false);
            return ['ok' => false, 'message' => $msg];
        }
    }

    /**
     * Stream a SQL dump to $file incrementally (chunked INSERTs).
     * @return string[] table names dumped
     */
    private static function dump_database(string $file): array {
        global $wpdb;
        $fh = fopen($file, 'wb');
        if ($fh === false) {
            throw new \RuntimeException(__('Cannot write temporary SQL file.', 'sv-backup'));
        }
        fwrite($fh, "-- SV Backup dump " . gmdate('c') . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n");
        $tables = $wpdb->get_col('SHOW TABLES');
        $dumped = [];
        foreach ($tables as $table) {
            $table = (string) $table;
            $create = $wpdb->get_row("SHOW CREATE TABLE `{$table}`", ARRAY_N); // phpcs:ignore WordPress.DB.PreparedSQL
            if (!$create || empty($create[1])) {
                continue;
            }
            fwrite($fh, "DROP TABLE IF EXISTS `{$table}`;\n" . $create[1] . ";\n\n");
            $dumped[] = $table;

            $offset = 0;
            $batch = 500;
            while (true) {
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM `{$table}` LIMIT %d OFFSET %d", $batch, $offset), ARRAY_A);
                if (!$rows) {
                    break;
                }
                foreach ($rows as $row) {
                    $cols = array_map(static fn($c) => "`{$c}`", array_keys($row));
                    $vals = [];
                    foreach ($row as $v) {
                        $vals[] = $v === null ? 'NULL' : "'" . $wpdb->_real_escape((string) $v) . "'";
                    }
                    fwrite($fh, "INSERT INTO `{$table}` (" . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ");\n");
                }
                $offset += $batch;
                if (count($rows) < $batch) {
                    break;
                }
            }
            fwrite($fh, "\n");
        }
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        return $dumped;
    }

    private static function add_dir_to_zip(\ZipArchive $zip, string $dir, string $prefix, array $exclude): int {
        $count = 0;
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($it as $item) {
            /** @var \SplFileInfo $item */
            $path = $item->getPathname();
            $rel = ltrim(str_replace('\\', '/', substr($path, strlen(WP_CONTENT_DIR))), '/');
            $skip = false;
            foreach ($exclude as $ex) {
                if ($rel === $ex || str_starts_with($rel, rtrim($ex, '/') . '/') || str_contains($rel, '/' . trim($ex, '/') . '/')) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }
            if ($item->isDir()) {
                $zip->addEmptyDir($prefix . '/' . ltrim(str_replace('\\', '/', substr($path, strlen($dir))), '/'));
            } elseif ($item->isFile()) {
                $zip->addFile($path, $prefix . '/' . ltrim(str_replace('\\', '/', substr($path, strlen($dir))), '/'));
                $count++;
            }
        }
        return $count;
    }

    public static function list_backups(): array {
        self::ensure_storage();
        $files = glob(self::storage_dir() . 'sv-backup-*.zip') ?: [];
        $out = [];
        foreach ($files as $f) {
            $out[] = ['name' => basename($f), 'path' => $f, 'size' => (int) filesize($f), 'mtime' => (int) filemtime($f)];
        }
        usort($out, static fn($a, $b) => $b['mtime'] <=> $a['mtime']);
        return $out;
    }

    private static function prune(): void {
        $keep = (int) apply_filters('sv_backup_retention', (int) self::settings()['retention']);
        $keep = max(1, $keep);
        $list = self::list_backups();
        foreach (array_slice($list, $keep) as $old) {
            @unlink($old['path']); // phpcs:ignore
        }
    }

    private static function log(string $message, bool $ok, string $file = ''): void {
        update_option('sv_backup_last', [
            'time' => current_time('mysql'),
            'ok' => $ok,
            'message' => $message,
            'file' => $file,
        ], false);
    }

    /** Resolve a backup file name inside the store, or null. Accepts current (random-suffix) and legacy names. */
    public static function resolve_backup(string $name): ?string {
        $name = basename(sanitize_file_name($name));
        if (!preg_match('/^sv-backup-[0-9]{8}-[0-9]{6}(-[a-f0-9]{8})?\.zip$/', $name)) {
            return null;
        }
        $path = self::storage_dir() . $name;
        $real_dir = realpath(self::storage_dir());
        $real = realpath($path);
        if ($real === false || $real_dir === false || !str_starts_with($real, $real_dir)) {
            return null;
        }
        return $real;
    }

    /* ---------------- Handlers ---------------- */

    public static function handle_run(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'sv-backup'));
        }
        check_admin_referer('sv_backup_run');
        $r = self::run_backup('manual');
        wp_safe_redirect(add_query_arg(['page' => 'sv-backup', 'sv_msg' => rawurlencode($r['message']), 'sv_ok' => $r['ok'] ? 1 : 0], admin_url('admin.php')));
        exit;
    }

    public static function handle_download(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'sv-backup'));
        }
        $name = isset($_GET['file']) ? sanitize_file_name(wp_unslash($_GET['file'])) : ''; // phpcs:ignore
        check_admin_referer('sv_backup_download_' . $name);
        $path = self::resolve_backup($name);
        if (!$path) {
            wp_die(esc_html__('Backup not found.', 'sv-backup'));
        }
        nocache_headers();
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path); // phpcs:ignore
        exit;
    }

    public static function handle_delete(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'sv-backup'));
        }
        $name = isset($_POST['file']) ? sanitize_file_name(wp_unslash($_POST['file'])) : '';
        check_admin_referer('sv_backup_delete_' . $name);
        $path = self::resolve_backup($name);
        if ($path) {
            @unlink($path); // phpcs:ignore
        }
        wp_safe_redirect(admin_url('admin.php?page=sv-backup&sv_ok=1&sv_msg=' . rawurlencode(__('Backup deleted.', 'sv-backup'))));
        exit;
    }

    public static function handle_restore(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'sv-backup'));
        }
        $name = isset($_POST['file']) ? sanitize_file_name(wp_unslash($_POST['file'])) : '';
        check_admin_referer('sv_backup_restore_' . $name);
        $confirm = isset($_POST['confirm']) ? sanitize_text_field(wp_unslash($_POST['confirm'])) : '';
        $scope = isset($_POST['scope']) ? sanitize_key(wp_unslash($_POST['scope'])) : 'db';
        if ($confirm !== 'RESTORE') {
            wp_safe_redirect(admin_url('admin.php?page=sv-backup&sv_ok=0&sv_msg=' . rawurlencode(__('Type RESTORE to confirm.', 'sv-backup'))));
            exit;
        }
        if (!in_array($scope, ['db', 'files', 'both'], true)) {
            $scope = 'db';
        }
        $path = self::resolve_backup($name);
        if (!$path) {
            wp_die(esc_html__('Backup not found.', 'sv-backup'));
        }
        $r = self::restore($path, $scope);
        wp_safe_redirect(add_query_arg(['page' => 'sv-backup', 'sv_msg' => rawurlencode($r['message']), 'sv_ok' => $r['ok'] ? 1 : 0], admin_url('admin.php')));
        exit;
    }

    /**
     * Restore DB and/or files. Always takes a pre-restore safety backup first.
     * @return array{ok:bool,message:string}
     */
    public static function restore(string $zip_path, string $scope): array {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0); // phpcs:ignore
        }
        $safety = self::run_backup('pre-restore');
        if (!$safety['ok']) {
            return ['ok' => false, 'message' => __('Pre-restore safety backup failed; restore aborted.', 'sv-backup')];
        }
        $zip = new \ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return ['ok' => false, 'message' => __('Could not open backup ZIP.', 'sv-backup')];
        }
        try {
            if ($scope === 'db' || $scope === 'both') {
                $sql = $zip->getFromName('database.sql');
                if ($sql === false) {
                    throw new \RuntimeException(__('database.sql missing from backup.', 'sv-backup'));
                }
                self::restore_database($sql);
            }
            if ($scope === 'files' || $scope === 'both') {
                self::restore_files($zip);
            }
            $zip->close();
            $msg = sprintf(__('Restore complete (%s). Safety backup: %s. Verify wp-config.php prefix/salts and permalinks.', 'sv-backup'), $scope, $safety['file'] ?? '');
            self::log($msg, true, basename($zip_path));
            return ['ok' => true, 'message' => $msg];
        } catch (\Throwable $e) {
            $zip->close();
            $msg = sprintf(__('Restore failed: %s (safety backup kept: %s)', 'sv-backup'), $e->getMessage(), $safety['file'] ?? '');
            self::log($msg, false);
            return ['ok' => false, 'message' => $msg];
        }
    }

    private static function restore_database(string $sql): void {
        global $wpdb;
        $statements = self::split_sql($sql);
        $wpdb->query('SET FOREIGN_KEY_CHECKS=0'); // phpcs:ignore
        foreach ($statements as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '' || str_starts_with($stmt, '--')) {
                continue;
            }
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- replaying our own dump
            $ok = $wpdb->query($stmt);
            if ($ok === false && $wpdb->last_error) {
                $wpdb->query('SET FOREIGN_KEY_CHECKS=1'); // phpcs:ignore
                throw new \RuntimeException($wpdb->last_error);
            }
        }
        $wpdb->query('SET FOREIGN_KEY_CHECKS=1'); // phpcs:ignore
        wp_cache_flush();
    }

    /** Split SQL on semicolons outside single quotes (handles \' and '' escapes). */
    private static function split_sql(string $sql): array {
        $out = [];
        $buf = '';
        $in = false;
        $len = strlen($sql);
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            if ($in) {
                $buf .= $c;
                if ($c === '\\' && $i + 1 < $len) {
                    $buf .= $sql[++$i];
                } elseif ($c === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $buf .= $sql[++$i];
                    } else {
                        $in = false;
                    }
                }
            } else {
                if ($c === "'") {
                    $in = true;
                    $buf .= $c;
                } elseif ($c === ';') {
                    $out[] = $buf;
                    $buf = '';
                } else {
                    $buf .= $c;
                }
            }
        }
        if (trim($buf) !== '') {
            $out[] = $buf;
        }
        return $out;
    }

    private static function restore_files(\ZipArchive $zip): void {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (!str_starts_with($name, 'wp-content/') || str_contains($name, '..')) {
                continue;
            }
            $rel = substr($name, strlen('wp-content/'));
            if ($rel === '' || str_starts_with($rel, 'uploads/sv-backups/')) {
                continue; // never overwrite the backup store
            }
            $target = WP_CONTENT_DIR . '/' . $rel;
            if (str_ends_with($name, '/')) {
                wp_mkdir_p($target);
                continue;
            }
            wp_mkdir_p(dirname($target));
            $data = $zip->getFromIndex($i);
            if ($data !== false) {
                file_put_contents($target, $data);
            }
        }
    }

    /* ---------------- Admin page ---------------- */

    public static function render_page(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'sv-backup'));
        }
        $s = self::settings();
        $last = get_option('sv_backup_last', []);
        $next = wp_next_scheduled(CRON);
        $backups = self::list_backups();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('SV Backup', 'sv-backup'); ?></h1>
            <?php if (isset($_GET['sv_msg'])) : // phpcs:ignore ?>
                <div class="notice notice-<?php echo !empty($_GET['sv_ok']) ? 'success' : 'error'; ?> is-dismissible"><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['sv_msg']))); ?></p></div>
            <?php endif; ?>
            <p>
                <?php esc_html_e('Storage:', 'sv-backup'); ?> <code><?php echo esc_html(self::storage_dir()); ?></code><br>
                <?php esc_html_e('Last result:', 'sv-backup'); ?> <?php echo esc_html(is_array($last) && $last ? ($last['time'] . ' — ' . $last['message']) : __('none yet', 'sv-backup')); ?><br>
                <?php esc_html_e('Next scheduled run:', 'sv-backup'); ?> <?php echo esc_html($next ? wp_date('Y-m-d H:i:s', $next) : __('not scheduled', 'sv-backup')); ?>
            </p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="sv_backup_run">
                <?php wp_nonce_field('sv_backup_run'); ?>
                <?php submit_button(__('Run backup now', 'sv-backup'), 'primary', 'submit', false); ?>
            </form>
            <hr>
            <h2><?php esc_html_e('Restore points', 'sv-backup'); ?></h2>
            <table class="widefat striped">
                <thead><tr><th><?php esc_html_e('File', 'sv-backup'); ?></th><th><?php esc_html_e('Date', 'sv-backup'); ?></th><th><?php esc_html_e('Size', 'sv-backup'); ?></th><th><?php esc_html_e('Actions', 'sv-backup'); ?></th></tr></thead>
                <tbody>
                <?php if (!$backups) : ?><tr><td colspan="4"><?php esc_html_e('No backups yet.', 'sv-backup'); ?></td></tr><?php endif; ?>
                <?php foreach ($backups as $b) : ?>
                    <tr>
                        <td><code><?php echo esc_html($b['name']); ?></code></td>
                        <td><?php echo esc_html(wp_date('Y-m-d H:i:s', $b['mtime'])); ?></td>
                        <td><?php echo esc_html(size_format($b['size'])); ?></td>
                        <td>
                            <a class="button button-small" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=sv_backup_download&file=' . rawurlencode($b['name'])), 'sv_backup_download_' . $b['name'])); ?>"><?php esc_html_e('Download', 'sv-backup'); ?></a>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
                                <input type="hidden" name="action" value="sv_backup_delete"><input type="hidden" name="file" value="<?php echo esc_attr($b['name']); ?>">
                                <?php wp_nonce_field('sv_backup_delete_' . $b['name']); ?>
                                <button class="button button-small" onclick="return confirm('<?php echo esc_js(__('Delete this backup?', 'sv-backup')); ?>')"><?php esc_html_e('Delete', 'sv-backup'); ?></button>
                            </form>
                            <details style="display:inline-block;vertical-align:top">
                                <summary class="button button-small"><?php esc_html_e('Restore…', 'sv-backup'); ?></summary>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:8px">
                                    <input type="hidden" name="action" value="sv_backup_restore"><input type="hidden" name="file" value="<?php echo esc_attr($b['name']); ?>">
                                    <?php wp_nonce_field('sv_backup_restore_' . $b['name']); ?>
                                    <label><?php esc_html_e('Scope', 'sv-backup'); ?>
                                        <select name="scope"><option value="db"><?php esc_html_e('Database only', 'sv-backup'); ?></option><option value="files"><?php esc_html_e('Files only', 'sv-backup'); ?></option><option value="both"><?php esc_html_e('Database + files', 'sv-backup'); ?></option></select>
                                    </label>
                                    <label><?php esc_html_e('Type RESTORE to confirm', 'sv-backup'); ?> <input name="confirm" required></label>
                                    <p class="description"><?php esc_html_e('A safety backup is created first. wp-config.php is never overwritten.', 'sv-backup'); ?></p>
                                    <button class="button button-primary button-small"><?php esc_html_e('Restore now', 'sv-backup'); ?></button>
                                </form>
                            </details>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <hr>
            <h2><?php esc_html_e('Settings', 'sv-backup'); ?></h2>
            <form method="post" action="options.php">
                <?php settings_fields('sv_backup_group'); ?>
                <table class="form-table">
                    <tr><th scope="row"><label for="sv-bk-schedule"><?php esc_html_e('Schedule', 'sv-backup'); ?></label></th><td>
                        <select id="sv-bk-schedule" name="<?php echo esc_attr(OPTION); ?>[schedule]">
                            <?php foreach (['off' => __('Off', 'sv-backup'), 'daily' => __('Daily', 'sv-backup'), 'weekly' => __('Weekly', 'sv-backup')] as $k => $label) : ?>
                                <option value="<?php echo esc_attr($k); ?>" <?php selected($s['schedule'], $k); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select></td></tr>
                    <tr><th scope="row"><label for="sv-bk-ret"><?php esc_html_e('Retention (keep N)', 'sv-backup'); ?></label></th><td><input id="sv-bk-ret" type="number" min="1" max="50" name="<?php echo esc_attr(OPTION); ?>[retention]" value="<?php echo esc_attr((string) $s['retention']); ?>"></td></tr>
                    <tr><th scope="row"><?php esc_html_e('Include uploads', 'sv-backup'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(OPTION); ?>[include_uploads]" value="1" <?php checked(!empty($s['include_uploads'])); ?>> <?php esc_html_e('Include wp-content/uploads in file backups', 'sv-backup'); ?></label></td></tr>
                </table>
                <?php submit_button(); ?>
            </form>
            <p class="description"><?php esc_html_e('Restore scope: database.sql is replayed statement-by-statement; files extract back into wp-content (backup store excluded). wp-config.php is not in the ZIP. After restoring, check Settings → Permalinks and re-save if needed.', 'sv-backup'); ?></p>
        </div>
        <?php
    }
}

/** WP-CLI commands: wp sv-backup run | list | restore */
final class CLI {
    /** Run a backup now. */
    public function run(): void {
        $r = Plugin::run_backup('cli');
        if ($r['ok']) {
            \WP_CLI::success($r['message']);
        } else {
            \WP_CLI::error($r['message']);
        }
    }
    /** List restore points. */
    public function list(): void {
        foreach (Plugin::list_backups() as $b) {
            \WP_CLI::line($b['name'] . '  ' . size_format($b['size']) . '  ' . wp_date('Y-m-d H:i:s', $b['mtime']));
        }
    }

    /**
     * Restore a backup (headless recovery path; see docs/RECOVERY.md).
     *
     * ## OPTIONS
     *
     * <file>
     * : Backup file name as shown by `wp sv-backup list` (name only, not a path).
     *
     * [--scope=<scope>]
     * : What to restore: db, files, or both.
     * ---
     * default: both
     * options:
     *   - db
     *   - files
     *   - both
     * ---
     *
     * [--yes]
     * : Skip the confirmation prompt.
     *
     * A pre-restore safety backup is always created first; the restore
     * aborts if that safety backup fails.
     *
     * @param array<int,string> $args
     * @param array<string,mixed> $assoc_args
     */
    public function restore(array $args, array $assoc_args): void {
        $name = (string) ($args[0] ?? '');
        $scope = isset($assoc_args['scope']) ? sanitize_key((string) $assoc_args['scope']) : 'both';
        if (!in_array($scope, ['db', 'files', 'both'], true)) {
            \WP_CLI::error("Invalid --scope '{$scope}' (use db, files, or both).");
        }
        $path = Plugin::resolve_backup($name);
        if (!$path) {
            \WP_CLI::error("Backup not found: {$name}. Run `wp sv-backup list` to see restore points.");
        }
        \WP_CLI::confirm("Restore {$name} (scope: {$scope})? The current database/files will be replaced (a safety backup is taken first).", $assoc_args);
        $r = Plugin::restore($path, $scope);
        if ($r['ok']) {
            \WP_CLI::success($r['message']);
        } else {
            \WP_CLI::error($r['message']);
        }
    }
}

Plugin::boot();
