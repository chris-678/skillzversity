<?php
/**
 * Plugin Name:       Skillzversity Guard
 * Plugin URI:        https://skillzversity.com
 * Description:       Lightweight login protection: hidden login slug, attempt limiting, and hardening. Replaces WPS Hide Login and Loginizer. Wordfence remains the deep security layer.
 * Version:           1.0.1
 * Author:            Skillzversity
 * Author URI:        https://skillzversity.com
 * Text Domain:       sv-guard
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * License:           GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Skillzversity\Guard;

defined('ABSPATH') || exit;

/**
 * Filters:
 *  - sv_guard_login_slug (string) Default from settings ("sv-login" on fresh installs;
 *    existing sites keep the slug stored in sv_guard_settings).
 *  - sv_guard_max_attempts (int) Default 5.
 *  - sv_guard_lockout_minutes (int) Default 15.
 *  - sv_guard_settings (array) Final settings.
 *  - sv_guard_security_headers (array) Header name => value.
 *  - sv_guard_client_ip (string) Resolved client IP.
 */

final class Plugin
{
    public const OPTION = 'sv_guard_settings';
    public const VERSION = '1.0.1';
    private const QUERY_VAR = 'sv_guard_login';

    /** @var array<string,mixed>|null */
    private static ?array $settings = null;
    private static bool $servingLogin = false;

    public static function defaults(): array
    {
        return [
            'login_slug' => 'sv-login',
            'hide_login' => 1,
            'max_attempts' => 5,
            'lockout_minutes' => 15,
            'log_success' => 1,
            'email_on_lockout' => 1,
            'disable_xmlrpc' => 1,
            'disable_file_editor' => 1,
            'block_user_enumeration' => 1,
            'security_headers' => 1,
            'block_author_enum' => 1,
            'remove_generator' => 1,
        ];
    }

    public static function settings(): array
    {
        if (self::$settings !== null) {
            return self::$settings;
        }
        $saved = get_option(self::OPTION, []);
        $merged = array_merge(self::defaults(), is_array($saved) ? $saved : []);
        $merged = (array) apply_filters('sv_guard_settings', $merged);
        self::$settings = $merged;
        return $merged;
    }

    public static function slug(): string
    {
        $s = self::settings();
        $slug = sanitize_title((string) ($s['login_slug'] ?? 'sv-login'));
        if ($slug === '' || in_array($slug, ['wp-login', 'wp-admin', 'wp-content', 'wp-includes'], true)) {
            $slug = 'sv-login';
        }
        return (string) apply_filters('sv_guard_login_slug', $slug);
    }

    public static function maxAttempts(): int
    {
        $s = self::settings();
        return max(1, (int) apply_filters('sv_guard_max_attempts', (int) ($s['max_attempts'] ?? 5)));
    }

    public static function lockoutMinutes(): int
    {
        $s = self::settings();
        return max(1, (int) apply_filters('sv_guard_lockout_minutes', (int) ($s['lockout_minutes'] ?? 15)));
    }

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'sv_login_attempts';
    }

    public static function activate(): void
    {
        self::create_table();
        if (get_option(self::OPTION, null) === null) {
            add_option(self::OPTION, self::defaults());
        }
        self::add_rewrite();
        flush_rewrite_rules();
    }

    public static function deactivate(): void
    {
        flush_rewrite_rules();
    }

    private static function create_table(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            ip VARCHAR(45) NOT NULL DEFAULT '',
            username VARCHAR(60) NOT NULL DEFAULT '',
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            locked_until DATETIME NULL,
            last_attempt DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_success DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY ip_user (ip, username),
            KEY locked_until (locked_until)
        ) {$charset};";
        dbDelta($sql);
    }

    public static function init(): void
    {
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('admin_menu', [self::class, 'admin_menu']);
        add_action('init', [self::class, 'add_rewrite']);
        add_filter('query_vars', [self::class, 'query_vars']);
        add_action('template_redirect', [self::class, 'handle_login_request'], 1);
        add_action('init', [self::class, 'block_direct_login'], 1);
        add_filter('site_url', [self::class, 'filter_site_url'], 10, 4);
        add_filter('network_site_url', [self::class, 'filter_site_url'], 10, 3);
        add_filter('login_url', [self::class, 'filter_login_url'], 10, 3);
        add_filter('logout_url', [self::class, 'filter_logout_url'], 10, 2);
        add_filter('lostpassword_url', [self::class, 'filter_lostpassword_url'], 10, 2);
        add_filter('register_url', [self::class, 'filter_register_url']);
        add_filter('wp_redirect', [self::class, 'filter_redirect'], 10, 2);
        add_filter('authenticate', [self::class, 'check_lockout'], 5, 3);
        add_action('wp_login_failed', [self::class, 'record_failure']);
        add_action('wp_login', [self::class, 'record_success'], 10, 2);
        add_filter('login_errors', [self::class, 'generic_errors']);
        add_filter('xmlrpc_enabled', [self::class, 'maybe_disable_xmlrpc']);
        add_action('plugins_loaded', [self::class, 'maybe_define_file_edit'], 1);
        add_filter('map_meta_cap', [self::class, 'deny_file_edit_caps'], 10, 2);
        add_filter('rest_pre_dispatch', [self::class, 'block_rest_user_enum'], 10, 3);
        add_action('send_headers', [self::class, 'security_headers']);
        add_action('template_redirect', [self::class, 'block_author_enum']);
        add_filter('the_generator', [self::class, 'remove_generator']);
        add_action('admin_post_sv_guard_unlock', [self::class, 'handle_unlock']);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [self::class, 'action_links']);
        add_action('admin_notices', [self::class, 'admin_notices']);
    }

    public static function register_settings(): void
    {
        register_setting('sv_guard', self::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [self::class, 'sanitize'],
            'default' => self::defaults(),
        ]);
    }

    public static function sanitize(mixed $input): array
    {
        $in = is_array($input) ? $input : [];
        $out = self::defaults();
        $slug = sanitize_title((string) ($in['login_slug'] ?? 'sv-login'));
        if ($slug === '' || in_array($slug, ['wp-login', 'wp-admin', 'wp-content', 'wp-includes', 'admin', 'login'], true)) {
            $slug = 'sv-login';
            add_settings_error(self::OPTION, 'slug', __('Invalid login slug; reset to sv-login.', 'sv-guard'));
        }
        $out['login_slug'] = $slug;
        $out['max_attempts'] = max(1, min(50, (int) ($in['max_attempts'] ?? 5)));
        $out['lockout_minutes'] = max(1, min(10080, (int) ($in['lockout_minutes'] ?? 15)));
        foreach (['hide_login', 'log_success', 'email_on_lockout', 'disable_xmlrpc', 'disable_file_editor', 'block_user_enumeration', 'security_headers', 'block_author_enum', 'remove_generator'] as $k) {
            $out[$k] = !empty($in[$k]) ? 1 : 0;
        }
        self::$settings = null;
        // Slug may have changed; refresh rules on next init.
        add_action('shutdown', static function (): void {
            flush_rewrite_rules();
        });
        return $out;
    }

    /* ---------------- Hidden login ---------------- */

    public static function add_rewrite(): void
    {
        $s = self::settings();
        if (empty($s['hide_login'])) {
            return;
        }
        $slug = self::slug();
        add_rewrite_rule('^' . preg_quote($slug, '/') . '/?$', 'index.php?' . self::QUERY_VAR . '=1', 'top');
        add_rewrite_rule('^' . preg_quote($slug, '/') . '/(.+)$', 'index.php?' . self::QUERY_VAR . '=1&sv_guard_path=$matches[1]', 'top');
    }

    public static function query_vars(array $vars): array
    {
        $vars[] = self::QUERY_VAR;
        $vars[] = 'sv_guard_path';
        return $vars;
    }

    private static function isLoginRequest(): bool
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash((string) $_SERVER['REQUEST_URI']) : '';
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        return str_ends_with($path, '/wp-login.php') || basename($path) === 'wp-login.php';
    }

    private static function isAdminRequest(): bool
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash((string) $_SERVER['REQUEST_URI']) : '';
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        return str_contains($path, '/wp-admin/') || str_ends_with($path, '/wp-admin');
    }

    /**
     * Block direct wp-login.php access for unauthenticated visitors.
     * Runs early on init. The slug route is served by template_redirect
     * by including wp-login.php with the request normalized, so logged-in
     * users, AJAX and admin-post are untouched.
     */
    public static function block_direct_login(): void
    {
        $s = self::settings();
        if (empty($s['hide_login']) || !self::isLoginRequest()) {
            return;
        }
        if (self::$servingLogin) {
            return;
        }
        // Allow internal actions that must hit wp-login.php directly:
        // logout (nonce-checked by core), postpass, and logged-in users.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- action routing only.
        $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash((string) $_REQUEST['action'])) : '';
        if ($action === 'logout' || $action === 'postpass') {
            return;
        }
        if (is_user_logged_in()) {
            return;
        }
        self::send404();
    }

    public static function handle_login_request(): void
    {
        $s = self::settings();
        if (empty($s['hide_login'])) {
            return;
        }
        if (!get_query_var(self::QUERY_VAR)) {
            // Pretty-permalink fallback: match the slug path directly.
            $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash((string) $_SERVER['REQUEST_URI']) : '';
            $path = trim((string) wp_parse_url($uri, PHP_URL_PATH), '/');
            $homePath = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
            if ($homePath !== '' && str_starts_with($path, $homePath . '/')) {
                $path = substr($path, strlen($homePath) + 1);
            }
            if ($path !== self::slug()) {
                return;
            }
        }
        if (is_user_logged_in() && !isset($_REQUEST['action'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            wp_safe_redirect(admin_url());
            exit;
        }
        self::serve_login();
    }

    private static function serve_login(): void
    {
        self::$servingLogin = true;
        // Normalize the request so wp-login.php behaves as if called directly.
        $_SERVER['PHP_SELF'] = '/wp-login.php';
        // Keep the public slug in REQUEST_URI: wp-login.php derives the password-reset cookie path from REQUEST_URI; a /wp-login.php cookie path is never sent to the slug URL (invalidkey loop). Fixed 2026-12-15.
        $_SERVER["REQUEST_URI"] = "/" . self::slug() . "/" . (isset($_SERVER["QUERY_STRING"]) && $_SERVER["QUERY_STRING"] !== "" ? "?" . (string) $_SERVER["QUERY_STRING"] : "");
        $GLOBALS['pagenow'] = 'wp-login.php';
        // Rewrite any POST target back through the slug via login_url filters (site_url filter handles it).
        status_header(200);
        self::include_login();
        exit;
    }

    /** Include wp-login.php in global scope so its variables behave as core expects. */
    private static function include_login(): void
    {
        global $user_login, $error, $errors, $interim_login, $action, $user;
        $user_login = '';
        $error = '';
        require ABSPATH . 'wp-login.php';
    }

    private static function send404(): void
    {
        status_header(404);
        nocache_headers();
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=UTF-8');
        }
        $template = get_404_template();
        if ($template && file_exists($template)) {
            include $template;
        } else {
            echo '<!doctype html><title>404</title><h1>404 Not Found</h1>';
        }
        exit;
    }

    public static function loginUrl(string $action = '', string $redirect = ''): string
    {
        $s = self::settings();
        if (empty($s['hide_login'])) {
            $url = site_url('wp-login.php', 'login');
        } else {
            $url = home_url('/' . self::slug() . '/');
        }
        $args = [];
        if ($action !== '') {
            $args['action'] = $action;
        }
        if ($redirect !== '') {
            $args['redirect_to'] = $redirect;
        }
        return $args ? add_query_arg($args, $url) : $url;
    }

    public static function filter_site_url(string $url, string $path = '', ?string $scheme = null, $blogId = null): string
    {
        $s = self::settings();
        if (empty($s['hide_login'])) {
            return $url;
        }
        if (str_contains($path, 'wp-login.php')) {
            // Preserve query string (action, redirect_to, key, login).
            $query = (string) wp_parse_url($url, PHP_URL_QUERY);
            $new = home_url('/' . self::slug() . '/');
            return $query !== '' ? $new . '?' . $query : $new;
        }
        return $url;
    }

    public static function filter_login_url(string $url, string $redirect = '', bool $forceReauth = false): string
    {
        $s = self::settings();
        if (empty($s['hide_login'])) {
            return $url;
        }
        $new = self::loginUrl('', $redirect);
        if ($forceReauth) {
            $new = add_query_arg('reauth', '1', $new);
        }
        return $new;
    }

    public static function filter_logout_url(string $url, string $redirect = ''): string
    {
        $s = self::settings();
        if (empty($s['hide_login'])) {
            return $url;
        }
        $new = add_query_arg('action', 'logout', self::loginUrl());
        $new = wp_nonce_url($new, 'log-out');
        if ($redirect !== '') {
            $new = add_query_arg('redirect_to', $redirect, $new);
        }
        return $new;
    }

    public static function filter_lostpassword_url(string $url, string $redirect = ''): string
    {
        $s = self::settings();
        if (empty($s['hide_login'])) {
            return $url;
        }
        return self::loginUrl('lostpassword', $redirect);
    }

    public static function filter_register_url(string $url): string
    {
        $s = self::settings();
        if (empty($s['hide_login'])) {
            return $url;
        }
        return self::loginUrl('register');
    }

    public static function filter_redirect(string $location, int $status = 302): string
    {
        $s = self::settings();
        if (empty($s['hide_login'])) {
            return $location;
        }
        if (str_contains($location, 'wp-login.php')) {
            $query = (string) wp_parse_url($location, PHP_URL_QUERY);
            $new = home_url('/' . self::slug() . '/');
            return $query !== '' ? $new . '?' . $query : $new;
        }
        return $location;
    }

    /* ---------------- Attempt limiting ---------------- */

    public static function clientIp(): string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) wp_unslash((string) $_SERVER['REMOTE_ADDR']) : '';
        // Trust proxy headers only when explicitly filtered in by the site owner.
        $ip = (string) apply_filters('sv_guard_client_ip', $ip);
        $clean = filter_var($ip, FILTER_VALIDATE_IP);
        return $clean !== false ? $clean : '0.0.0.0';
    }

    private static function row(string $ip, string $username): ?object
    {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE ip = %s AND username = %s", $ip, $username));
        return $row ?: null;
    }

    private static function isLocked(string $ip, string $username): bool
    {
        $row = self::row($ip, $username);
        if (!$row || empty($row->locked_until)) {
            return false;
        }
        return strtotime((string) $row->locked_until) > current_time('timestamp');
    }

    /** @param \WP_User|\WP_Error|null $user */
    public static function check_lockout($user, string $username = '', string $password = '')
    {
        if ($username === '') {
            return $user;
        }
        $ip = self::clientIp();
        if (self::isLocked($ip, $username)) {
            return new \WP_Error(
                'sv_guard_locked',
                __('Too many failed login attempts. Please try again later.', 'sv-guard')
            );
        }
        return $user;
    }

    public static function record_failure(string $username): void
    {
        global $wpdb;
        $ip = self::clientIp();
        $username = sanitize_user($username);
        if (self::isLocked($ip, $username)) {
            return; // Already locked: do not extend the lock or re-alert.
        }
        $table = self::table();
        $now = current_time('mysql');
        $row = self::row($ip, $username);
        $attempts = $row ? (int) $row->attempts + 1 : 1;
        $lockedUntil = null;
        $justLocked = false;
        if ($attempts >= self::maxAttempts()) {
            // Site-time string, compared against current_time('timestamp').
            $lockedUntil = date('Y-m-d H:i:s', current_time('timestamp') + self::lockoutMinutes() * MINUTE_IN_SECONDS);
            $justLocked = true;
            $attempts = 0; // reset counter; lock expiry governs re-entry
        }
        if ($row) {
            $wpdb->update($table, [
                'attempts' => $attempts,
                'locked_until' => $lockedUntil,
                'last_attempt' => $now,
            ], ['id' => (int) $row->id], ['%d', '%s', '%s'], ['%d']);
        } else {
            $wpdb->insert($table, [
                'ip' => $ip,
                'username' => $username,
                'attempts' => $attempts,
                'locked_until' => $lockedUntil,
                'last_attempt' => $now,
            ], ['%s', '%s', '%d', '%s', '%s']);
        }
        if ($justLocked) {
            self::maybe_email_lockout($ip, $username);
        }
    }

    public static function record_success(string $username, $user): void
    {
        $s = self::settings();
        global $wpdb;
        $ip = self::clientIp();
        $username = sanitize_user($username);
        $table = self::table();
        $now = current_time('mysql');
        $row = self::row($ip, $username);
        if ($row) {
            $data = ['attempts' => 0, 'locked_until' => null, 'last_attempt' => $now];
            if (!empty($s['log_success'])) {
                $data['last_success'] = $now;
            }
            $wpdb->update($table, $data, ['id' => (int) $row->id]);
        } elseif (!empty($s['log_success'])) {
            $wpdb->insert($table, [
                'ip' => $ip, 'username' => $username, 'attempts' => 0,
                'last_attempt' => $now, 'last_success' => $now,
            ], ['%s', '%s', '%d', '%s', '%s']);
        }
    }

    private static function maybe_email_lockout(string $ip, string $username): void
    {
        $s = self::settings();
        if (empty($s['email_on_lockout'])) {
            return;
        }
        $to = (string) get_option('admin_email', '');
        if (!is_email($to)) {
            return;
        }
        $subject = sprintf(
            /* translators: %s: site name */
            __('[%s] Login lockout', 'sv-guard'),
            get_bloginfo('name')
        );
        $body = sprintf(
            /* translators: 1: username, 2: IP address, 3: minutes */
            __("A login lockout was triggered.\n\nUsername: %1\$s\nIP: %2\$s\nLocked for: %3\$d minutes\n\nManage lockouts in Settings → SV Guard.", 'sv-guard'),
            $username,
            $ip,
            self::lockoutMinutes()
        );
        wp_mail($to, $subject, $body);
    }

    public static function generic_errors(string $error): string
    {
        // Avoid confirming whether a username/email exists. Core messages
        // distinguish unknown user vs wrong password; collapse both.
        $needles = ['incorrect_password', 'invalid_username', 'invalid_email', 'password you entered', 'Unknown username', 'Unknown email address', 'not registered'];
        foreach ($needles as $n) {
            if (stripos($error, $n) !== false) {
                return __('Invalid username or password.', 'sv-guard');
            }
        }
        return $error;
    }

    /* ---------------- Hardening ---------------- */

    public static function maybe_disable_xmlrpc(bool $enabled): bool
    {
        $s = self::settings();
        return !empty($s['disable_xmlrpc']) ? false : $enabled;
    }

    public static function maybe_define_file_edit(): void
    {
        $s = self::settings();
        if (!empty($s['disable_file_editor']) && !defined('DISALLOW_FILE_EDIT')) {
            define('DISALLOW_FILE_EDIT', true);
        }
    }

    public static function deny_file_edit_caps(array $caps, string $cap): array
    {
        $s = self::settings();
        if (!empty($s['disable_file_editor']) && in_array($cap, ['edit_files', 'edit_plugins', 'edit_themes'], true)) {
            return ['do_not_allow'];
        }
        return $caps;
    }

    public static function block_rest_user_enum($result, $server, $request)
    {
        $s = self::settings();
        if (empty($s['block_user_enumeration']) || is_user_logged_in()) {
            return $result;
        }
        $route = (string) $request->get_route();
        if (preg_match('#^/wp/v2/users(?:/\d+)?$#', $route)) {
            return new \WP_Error(
                'sv_guard_rest_forbidden',
                __('Authentication required.', 'sv-guard'),
                ['status' => 401]
            );
        }
        return $result;
    }

    public static function security_headers(): void
    {
        $s = self::settings();
        if (empty($s['security_headers']) || is_admin()) {
            return;
        }
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(self), geolocation=()',
        ];
        $headers = (array) apply_filters('sv_guard_security_headers', $headers);
        foreach ($headers as $name => $value) {
            if (!headers_sent()) {
                header($name . ': ' . $value);
            }
        }
    }

    public static function block_author_enum(): void
    {
        $s = self::settings();
        if (empty($s['block_author_enum']) || is_admin()) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public query var.
        if (isset($_GET['author']) && !is_user_logged_in()) {
            wp_safe_redirect(home_url('/'));
            exit;
        }
    }

    public static function remove_generator(string $generator): string
    {
        $s = self::settings();
        return !empty($s['remove_generator']) ? '' : $generator;
    }

    /* ---------------- Admin ---------------- */

    public static function admin_menu(): void
    {
        add_options_page(
            __('Skillzversity Guard', 'sv-guard'),
            __('SV Guard', 'sv-guard'),
            'manage_options',
            'sv-guard',
            [self::class, 'render_page']
        );
    }

    public static function action_links(array $links): array
    {
        array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=sv-guard')) . '">' . esc_html__('Settings', 'sv-guard') . '</a>');
        return $links;
    }

    public static function admin_notices(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'settings_page_sv-guard') {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['sv_unlocked'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Lockout cleared.', 'sv-guard') . '</p></div>';
        }
        $s = self::settings();
        if (!empty($s['hide_login'])) {
            echo '<div class="notice notice-info"><p>' . sprintf(
                /* translators: %s: login URL */
                esc_html__('Your login URL is %s — bookmark it. Direct wp-login.php access returns 404 for logged-out visitors.', 'sv-guard'),
                '<code>' . esc_html(self::loginUrl()) . '</code>'
            ) . '</p></div>';
        }
    }

    public static function handle_unlock(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized.', 'sv-guard'));
        }
        check_admin_referer('sv_guard_unlock');
        $id = isset($_POST['lock_id']) ? (int) $_POST['lock_id'] : 0;
        global $wpdb;
        if ($id > 0) {
            $wpdb->update(self::table(), ['attempts' => 0, 'locked_until' => null], ['id' => $id], ['%d', '%s'], ['%d']);
        }
        wp_safe_redirect(add_query_arg(['page' => 'sv-guard', 'sv_unlocked' => '1'], admin_url('options-general.php')));
        exit;
    }

    private static function checkbox(string $key, string $label, string $desc = ''): void
    {
        $s = self::settings();
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td><label>';
        echo '<input type="checkbox" name="' . esc_attr(self::OPTION . '[' . $key . ']') . '" value="1" ' . checked(!empty($s[$key]), true, false) . '> ';
        echo esc_html($desc !== '' ? $desc : $label) . '</label></td></tr>';
    }

    public static function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized.', 'sv-guard'));
        }
        $s = self::settings();
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $locks = $wpdb->get_results("SELECT * FROM {$table} ORDER BY last_attempt DESC LIMIT 100");
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Skillzversity Guard', 'sv-guard'); ?></h1>
            <p><?php esc_html_e('Lightweight login protection. Wordfence remains the deep security layer (WAF, malware scan).', 'sv-guard'); ?></p>
            <form method="post" action="options.php">
                <?php settings_fields('sv_guard'); ?>
                <h2><?php esc_html_e('Hidden login', 'sv-guard'); ?></h2>
                <table class="form-table" role="presentation">
                    <?php self::checkbox('hide_login', __('Hide login', 'sv-guard'), __('Serve login at the slug below; wp-login.php returns 404 when logged out.', 'sv-guard')); ?>
                    <tr><th scope="row"><label for="svg-slug"><?php esc_html_e('Login slug', 'sv-guard'); ?></label></th><td>
                        <code><?php echo esc_html(home_url('/')); ?></code>
                        <input type="text" id="svg-slug" name="<?php echo esc_attr(self::OPTION . '[login_slug]'); ?>" value="<?php echo esc_attr((string) $s['login_slug']); ?>" class="regular-text">
                        <code>/</code>
                        <p class="description"><?php esc_html_e('Fresh installs default to sv-login. Change it to something only you know; existing sites keep their saved slug.', 'sv-guard'); ?></p>
                    </td></tr>
                </table>
                <h2><?php esc_html_e('Login attempt limiting', 'sv-guard'); ?></h2>
                <table class="form-table" role="presentation">
                    <tr><th scope="row"><label for="svg-max"><?php esc_html_e('Max failed attempts', 'sv-guard'); ?></label></th><td>
                        <input type="number" id="svg-max" min="1" max="50" name="<?php echo esc_attr(self::OPTION . '[max_attempts]'); ?>" value="<?php echo esc_attr((string) $s['max_attempts']); ?>"></td></tr>
                    <tr><th scope="row"><label for="svg-lock"><?php esc_html_e('Lockout minutes', 'sv-guard'); ?></label></th><td>
                        <input type="number" id="svg-lock" min="1" max="10080" name="<?php echo esc_attr(self::OPTION . '[lockout_minutes]'); ?>" value="<?php echo esc_attr((string) $s['lockout_minutes']); ?>"></td></tr>
                    <?php
                    self::checkbox('log_success', __('Log successful logins', 'sv-guard'), __('Record last successful login time per IP + username.', 'sv-guard'));
                    self::checkbox('email_on_lockout', __('Email admin on lockout', 'sv-guard'), __('Send an email to the site admin when a lockout triggers.', 'sv-guard'));
                    ?>
                </table>
                <h2><?php esc_html_e('Hardening', 'sv-guard'); ?></h2>
                <table class="form-table" role="presentation">
                    <?php
                    self::checkbox('disable_xmlrpc', __('Disable XML-RPC', 'sv-guard'));
                    self::checkbox('disable_file_editor', __('Disable file editor', 'sv-guard'), __('Blocks theme/plugin file editing in wp-admin.', 'sv-guard'));
                    self::checkbox('block_user_enumeration', __('Block REST user enumeration', 'sv-guard'), __('Require authentication for /wp-json/wp/v2/users.', 'sv-guard'));
                    self::checkbox('security_headers', __('Security headers', 'sv-guard'), __('X-Content-Type-Options, X-Frame-Options, Referrer-Policy, Permissions-Policy.', 'sv-guard'));
                    self::checkbox('block_author_enum', __('Block ?author= enumeration', 'sv-guard'));
                    self::checkbox('remove_generator', __('Remove WordPress version', 'sv-guard'), __('Remove the generator meta tag.', 'sv-guard'));
                    ?>
                </table>
                <?php submit_button(); ?>
            </form>

            <h2><?php esc_html_e('Login attempts & lockouts', 'sv-guard'); ?></h2>
            <table class="widefat striped">
                <thead><tr>
                    <th><?php esc_html_e('IP', 'sv-guard'); ?></th>
                    <th><?php esc_html_e('Username', 'sv-guard'); ?></th>
                    <th><?php esc_html_e('Attempts', 'sv-guard'); ?></th>
                    <th><?php esc_html_e('Locked until', 'sv-guard'); ?></th>
                    <th><?php esc_html_e('Last attempt', 'sv-guard'); ?></th>
                    <th><?php esc_html_e('Last success', 'sv-guard'); ?></th>
                    <th><?php esc_html_e('Action', 'sv-guard'); ?></th>
                </tr></thead>
                <tbody>
                <?php if (!$locks) : ?>
                    <tr><td colspan="7"><?php esc_html_e('No attempts recorded yet.', 'sv-guard'); ?></td></tr>
                <?php else : foreach ($locks as $r) :
                    $locked = !empty($r->locked_until) && strtotime((string) $r->locked_until) > current_time('timestamp');
                    ?>
                    <tr>
                        <td><?php echo esc_html((string) $r->ip); ?></td>
                        <td><?php echo esc_html((string) $r->username); ?></td>
                        <td><?php echo esc_html((string) $r->attempts); ?></td>
                        <td><?php echo $locked ? '<strong>' . esc_html((string) $r->locked_until) . '</strong>' : '—'; ?></td>
                        <td><?php echo esc_html((string) $r->last_attempt); ?></td>
                        <td><?php echo esc_html((string) ($r->last_success ?? '—')); ?></td>
                        <td>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="sv_guard_unlock">
                                <input type="hidden" name="lock_id" value="<?php echo esc_attr((string) $r->id); ?>">
                                <?php wp_nonce_field('sv_guard_unlock'); ?>
                                <?php submit_button(__('Unlock', 'sv-guard'), 'small', 'submit', false); ?>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
}

register_activation_hook(__FILE__, [Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [Plugin::class, 'deactivate']);
Plugin::init();
