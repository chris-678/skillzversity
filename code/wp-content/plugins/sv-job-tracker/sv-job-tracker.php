<?php
/**
 * Plugin Name: SV Job Match and Application Tracker
 * Description: Skillzversity AI Job Match and Application Tracker — add a job by paste or link, see an honest explainable match score against your resume, tailor with a checklist and cover letter draft from your real history, and track Saved to Offer with deadline reminders. Guests can try it free; saving across visits needs a free account. Logged-in students: free and unlimited.
 * Version: 1.2.0
 * Author: Skillzversity
 * Text Domain: sv-job-tracker
 * Requires at least: 6.0
 * Requires PHP: 8.0
 *
 * Hard boundary: the user reviews and submits every application
 * themselves. There is no auto-apply here, by design.
 *
 * Agent-ready data model: profiles carry saved resume, target role,
 * location and an agent settings block; job records carry source,
 * external id, match data, pipeline status and full status history,
 * so a future Career Agent layer can add found jobs (source agent)
 * and an approval queue without a rebuild.
 *
 * @package Skillzversity\JobTracker
 */
declare(strict_types=1);

namespace Skillzversity\JobTracker;

if (!defined('ABSPATH')) {
    exit;
}

const VERSION = '1.2.0';
const NONCE = 'svjt_nonce';
const PAGE_SLUG = 'tools/job-tracker';
const GUEST_DAILY_MATCHES = 5;         // AI job analyses per guest IP per day
const GUEST_GLOBAL_DAILY_MATCHES = 150; // site-wide guest cap per day
const GUEST_MAX_JOBS = 10;             // jobs a guest tracker can hold
const GUEST_TTL = 7200;                // guest tracker kept 2 hours so login can claim it, then auto-deleted
const GUEST_COOKIE = 'svjt_guest_token';
const DEVICE_COOKIE = 'svjt_device'; // long-lived guest-limit device marker (JT-4)
const DB_OPTION = 'svjt_db_version';
const DB_VERSION = '1';
const CRON_HOOK = 'svjt_daily_reminders';
const STATUSES = ['saved', 'applied', 'interview', 'offer', 'closed'];

require_once __DIR__ . '/includes/class-svjt-ai.php';
require_once __DIR__ . '/includes/class-svjt-partner.php';
require_once __DIR__ . '/includes/class-svjt-mail.php';
require_once __DIR__ . '/includes/class-svca-agent.php';

final class Plugin {

    public static function boot(): void {
        register_activation_hook(__FILE__, [self::class, 'install']);
        add_action('init', [self::class, 'maybe_install'], 5);
        add_shortcode('sv_job_tracker', [self::class, 'shortcode']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
        add_action('template_redirect', [self::class, 'maybe_claim_guest']);
        add_action('wp_login', [self::class, 'claim_on_login'], 10, 2);
        add_filter('login_redirect', [self::class, 'login_redirect'], 99, 3);
        add_filter('registration_redirect', [self::class, 'registration_redirect'], 99);
        add_action('user_register', [self::class, 'claim_on_register']);
        add_filter('sv_seo_title', [self::class, 'seo_title'], 20);
        add_filter('sv_seo_description', [self::class, 'seo_description'], 20);
        add_action('wp_head', [self::class, 'og_image_dims'], 5);
        add_filter('login_message', [self::class, 'login_message']);
        add_filter('sv_dashboard_sections', [self::class, 'dashboard_section'], 50, 2);
        add_action(CRON_HOOK, [self::class, 'run_daily']);

        foreach (['bootstrap', 'save_profile', 'pull_saved_resume', 'add_job', 'jobs_fit', 'move', 'update_job', 'delete_job', 'prefs', 'test_reminder', 'delete_all', 'delete_account'] as $action) {
            add_action('wp_ajax_svjt_' . $action, [self::class, 'ajax_' . $action]);
            add_action('wp_ajax_nopriv_svjt_' . $action, [self::class, 'ajax_' . $action]);
        }
        \SVJT_Partner::register_admin();
        \SVCA_Agent::boot();
        add_action('admin_post_svjt_export', [self::class, 'handle_export']);
        add_action('admin_post_nopriv_svjt_export', [self::class, 'handle_export']); // guests: login prompt, never a file
        add_action('admin_post_svjt_unsubscribe', [self::class, 'handle_unsubscribe']);
        add_action('admin_post_nopriv_svjt_unsubscribe', [self::class, 'handle_unsubscribe']);
    }

    // ------------------------------------------------------------ storage

    public static function profiles_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'svjt_profiles';
    }

    public static function jobs_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'svjt_jobs';
    }

    public static function install(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        $p = self::profiles_table();
        $j = self::jobs_table();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$p} (
            user_id BIGINT UNSIGNED NOT NULL,
            partner VARCHAR(40) NOT NULL DEFAULT '',
            reminders TINYINT NOT NULL DEFAULT 0,
            digest TINYINT NOT NULL DEFAULT 0,
            unsub_token VARCHAR(64) NOT NULL DEFAULT '',
            profile_json LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (user_id),
            KEY unsub_token (unsub_token)
        ) {$charset};");
        dbDelta("CREATE TABLE {$j} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'paste',
            external_id VARCHAR(190) NOT NULL DEFAULT '',
            title VARCHAR(190) NOT NULL DEFAULT '',
            company VARCHAR(190) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'saved',
            match_score INT NULL,
            deadline DATE NULL,
            partner VARCHAR(40) NOT NULL DEFAULT '',
            data_json LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY status (status),
            KEY deadline (deadline)
        ) {$charset};");
        update_option(DB_OPTION, DB_VERSION, false);
        if (!wp_next_scheduled(CRON_HOOK)) {
            // Daily at about 14:00 UTC, morning in Toronto and afternoon in Lagos.
            wp_schedule_event(strtotime('tomorrow 14:00 UTC'), 'daily', CRON_HOOK);
        }
    }

    public static function maybe_install(): void {
        if (get_option(DB_OPTION) !== DB_VERSION) {
            self::install();
        }
    }

    public static function tool_url(): string {
        $page = get_page_by_path(PAGE_SLUG);
        return $page ? get_permalink($page) : home_url('/tools/job-tracker/');
    }

    /** Only http and https links are ever shown or stored (JT S-1). */
    public static function safe_url(string $url): string {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }
        return esc_url_raw($url);
    }

    /** Honour redirect_to back to our tool pages after login (CA-19). */
    public static function login_redirect($redirectTo, $requested, $user) {
        $target = is_string($requested) && $requested !== '' ? $requested : (string) $redirectTo;
        $path = (string) wp_parse_url($target, PHP_URL_PATH);
        if (in_array($path, ['/tools/job-tracker/', '/tools/career-agent/'], true)) {
            return home_url($path);
        }
        return $redirectTo;
    }

    public static function registration_redirect($redirectTo) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display redirect only.
        $requested = isset($_REQUEST['redirect_to']) ? esc_url_raw(wp_unslash((string) $_REQUEST['redirect_to'])) : '';
        $path = (string) wp_parse_url($requested, PHP_URL_PATH);
        if (in_array($path, ['/tools/job-tracker/', '/tools/career-agent/'], true)) {
            return home_url($path);
        }
        return $redirectTo;
    }

    private static function is_page_slug(string $slug): bool {
        if (!is_page()) {
            return false;
        }
        $page = get_page_by_path($slug);
        return $page && (int) get_queried_object_id() === (int) $page->ID;
    }

    private static function is_tool_page(): bool {
        return self::is_page_slug(PAGE_SLUG);
    }

    // ------------------------------------------------------- guest access
    // Same pattern as the other Career Tools: guests reach the full
    // outcome, saving across visits prompts a free login, the guest
    // tracker lives in a 2-hour server record claimed at login.

    public static function client_ip(): string {
        // Trust CF-Connecting-IP only when the request actually came
        // through Cloudflare (REMOTE_ADDR is a Cloudflare edge range
        // is hard to pin down, so instead: CF header wins only when
        // present AND the forwarded chain agrees it came via a
        // proxy; a bare client-supplied X-Forwarded-For is never
        // trusted on its own - JT-4 hardening).
        $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $cf = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)
            && (isset($_SERVER['HTTP_CF_RAY']) || isset($_SERVER['HTTP_CF_VISITOR']))) {
            return $cf;
        }
        if ($remote !== '' && filter_var($remote, FILTER_VALIDATE_IP)) {
            return $remote;
        }
        return 'unknown';
    }

    private static function guest_ip(): string {
        return self::client_ip();
    }

    /** Long-lived device marker so a fresh guest token alone does not reset the daily limit. */
    private static function device_id(bool $create = true): string {
        $raw = isset($_COOKIE[DEVICE_COOKIE]) ? sanitize_text_field(wp_unslash((string) $_COOKIE[DEVICE_COOKIE])) : '';
        if (preg_match('/^[a-f0-9]{32}$/', $raw)) {
            return $raw;
        }
        if (!$create) {
            return '';
        }
        $id = bin2hex(random_bytes(16));
        if (!headers_sent()) {
            setcookie(DEVICE_COOKIE, $id, [
                'expires' => time() + 30 * DAY_IN_SECONDS,
                'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
                'secure' => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }
        $_COOKIE[DEVICE_COOKIE] = $id;
        return $id;
    }

    private static function device_counter_key(): string {
        $id = self::device_id(false);
        return $id === '' ? '' : 'svjt_gday_' . current_time('Ymd') . '_dev' . hash('sha256', $id . '|' . wp_salt());
    }

    private static function guest_counter_key(): string {
        return 'svjt_gday_' . current_time('Ymd') . '_' . hash('sha256', self::guest_ip() . '|' . wp_salt());
    }

    private static function guest_global_key(): string {
        return 'svjt_gday_' . current_time('Ymd') . '_global';
    }

    public static function guest_usage(): array {
        $used = (int) get_option(self::guest_counter_key(), 0);
        $devKey = self::device_counter_key();
        if ($devKey !== '') {
            $used = max($used, (int) get_option($devKey, 0));
        }
        $limit = (int) apply_filters('svjt_guest_daily_matches', GUEST_DAILY_MATCHES);
        return ['used' => $used, 'limit' => $limit, 'remaining' => max(0, $limit - $used)];
    }

    private static function guest_consume(): bool {
        $usage = self::guest_usage();
        if ($usage['remaining'] <= 0) {
            return false;
        }
        $global = (int) get_option(self::guest_global_key(), 0);
        if ($global >= (int) apply_filters('svjt_guest_global_daily_matches', GUEST_GLOBAL_DAILY_MATCHES)) {
            return false;
        }
        update_option(self::guest_counter_key(), (int) get_option(self::guest_counter_key(), 0) + 1, false);
        self::device_id(true);
        $devKey = self::device_counter_key();
        if ($devKey !== '') {
            update_option($devKey, max((int) get_option($devKey, 0), $usage['used']) + 1, false);
        }
        update_option(self::guest_global_key(), $global + 1, false);
        self::cleanup_guest_storage();
        return true;
    }

    private static function guest_refund(): void {
        $used = (int) get_option(self::guest_counter_key(), 0);
        if ($used > 0) {
            update_option(self::guest_counter_key(), $used - 1, false);
        }
        $devKey = self::device_counter_key();
        if ($devKey !== '') {
            $devUsed = (int) get_option($devKey, 0);
            if ($devUsed > 0) {
                update_option($devKey, $devUsed - 1, false);
            }
        }
        $global = (int) get_option(self::guest_global_key(), 0);
        if ($global > 0) {
            update_option(self::guest_global_key(), $global - 1, false);
        }
    }

    private static function cleanup_guest_storage(): void {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'svjt_guest_%' OR option_name LIKE 'svjt_gday_%' OR option_name LIKE 'svjt_pev_%' LIMIT 200",
            ARRAY_A
        );
        $today = current_time('Ymd');
        foreach ((array) $rows as $row) {
            $name = (string) $row['option_name'];
            if (str_starts_with($name, 'svjt_gday_') || str_starts_with($name, 'svjt_pev_')) {
                if (!str_contains($name, '_' . $today . '_')) {
                    delete_option($name);
                }
                continue;
            }
            $data = maybe_unserialize($row['option_value']);
            if (!is_array($data) || (int) ($data['expiresAt'] ?? 0) < time()) {
                delete_option($name);
            }
        }
    }

    private static function guest_token_from_request(): string {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- token is the credential; nonce checked by callers where applicable.
        $token = isset($_POST['guestToken']) ? sanitize_text_field(wp_unslash((string) $_POST['guestToken'])) : '';
        if ($token === '' && isset($_COOKIE[GUEST_COOKIE])) {
            $token = sanitize_text_field(wp_unslash((string) $_COOKIE[GUEST_COOKIE]));
        }
        // phpcs:enable
        return preg_match('/^[a-f0-9]{32}$/', $token) ? $token : '';
    }

    private static function guest_data(string $token): ?array {
        if ($token === '') {
            return null;
        }
        $data = get_option('svjt_guest_' . $token, null);
        if (!is_array($data) || !isset($data['profile'])) {
            return null;
        }
        if ((int) ($data['expiresAt'] ?? 0) < time()) {
            delete_option('svjt_guest_' . $token);
            return null;
        }
        return $data;
    }

    private static function set_guest_cookie(string $token): void {
        if (headers_sent()) {
            return;
        }
        setcookie(GUEST_COOKIE, $token, [
            'expires' => time() + GUEST_TTL,
            'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function clear_guest_cookie(): void {
        if (headers_sent()) {
            return;
        }
        setcookie(GUEST_COOKIE, '', [
            'expires' => time() - HOUR_IN_SECONDS,
            'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static $guestExpiredNotice = false;

    /** Get or create the guest tracker record. Returns [token, data]. */
    private static function guest_tracker(): array {
        $token = self::guest_token_from_request();
        $data = self::guest_data($token);
        if ($data === null) {
            if ($token !== '') {
                // A token was presented but no record exists: it
                // expired (2h auto-delete) or was already claimed.
                // Say so instead of silently showing an empty tracker.
                self::$guestExpiredNotice = true;
            }
            $token = bin2hex(random_bytes(16));
            $data = [
                'profile' => self::blank_profile(),
                'jobs' => [],
                'expiresAt' => time() + GUEST_TTL,
            ];
            update_option('svjt_guest_' . $token, $data, false);
            self::set_guest_cookie($token);
        }
        return [$token, $data];
    }

    private static function save_guest_tracker(string $token, array $data): void {
        $existing = self::guest_data($token);
        $data['expiresAt'] = $existing !== null ? (int) $existing['expiresAt'] : time() + GUEST_TTL;
        update_option('svjt_guest_' . $token, $data, false);
    }

    // --------------------------------------------------- profile and jobs

    private static function blank_profile(): array {
        return [
            'resumeText' => '',
            'resumeSource' => '',
            'targetRole' => '',
            'location' => '',
            'partner' => '',
            'reminders' => false,
            'digest' => false,
            'unsubToken' => '',
            // Agent-ready: a future Career Agent layer reads the saved
            // profile and writes found jobs into an approval queue.
            'agent' => ['enabled' => false, 'approvalQueue' => []],
            'createdAt' => current_time('mysql'),
            'updatedAt' => current_time('mysql'),
        ];
    }

    public static function load_profile(int $uid): array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . self::profiles_table() . ' WHERE user_id = %d',
            $uid
        ), ARRAY_A);
        if (!$row) {
            return self::blank_profile();
        }
        $profile = json_decode((string) $row['profile_json'], true);
        $profile = is_array($profile) ? array_merge(self::blank_profile(), $profile) : self::blank_profile();
        $profile['partner'] = (string) $row['partner'];
        $profile['reminders'] = (bool) $row['reminders'];
        $profile['digest'] = (bool) $row['digest'];
        $profile['unsubToken'] = (string) $row['unsub_token'];
        return $profile;
    }

    public static function save_profile(int $uid, array $profile): void {
        global $wpdb;
        $now = current_time('mysql');
        $profile['updatedAt'] = $now;
        if (empty($profile['unsubToken'])) {
            $profile['unsubToken'] = bin2hex(random_bytes(24));
        }
        $existing = $wpdb->get_var($wpdb->prepare(
            'SELECT user_id FROM ' . self::profiles_table() . ' WHERE user_id = %d',
            $uid
        ));
        $data = [
            'partner' => (string) ($profile['partner'] ?? ''),
            'reminders' => !empty($profile['reminders']) ? 1 : 0,
            'digest' => !empty($profile['digest']) ? 1 : 0,
            'unsub_token' => (string) $profile['unsubToken'],
            'profile_json' => wp_json_encode($profile),
            'updated_at' => $now,
        ];
        if ($existing) {
            $wpdb->update(self::profiles_table(), $data, ['user_id' => $uid]);
        } else {
            $data['user_id'] = $uid;
            $data['created_at'] = $now;
            $wpdb->insert(self::profiles_table(), $data);
        }
    }

    public static function load_jobs(int $uid): array {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::jobs_table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT 200',
            $uid
        ), ARRAY_A);
        $jobs = [];
        foreach ((array) $rows as $row) {
            $job = json_decode((string) $row['data_json'], true);
            if (!is_array($job)) {
                continue;
            }
            $job['id'] = (int) $row['id'];
            $job['status'] = (string) $row['status'];
            $jobs[] = $job;
        }
        return $jobs;
    }

    public static function insert_job(int $uid, array $job): int {
        global $wpdb;
        $now = current_time('mysql');
        $wpdb->insert(self::jobs_table(), [
            'user_id' => $uid,
            'source' => (string) ($job['source'] ?? 'paste'),
            'external_id' => mb_substr((string) ($job['externalId'] ?? ''), 0, 190),
            'title' => mb_substr((string) ($job['title'] ?? ''), 0, 190),
            'company' => mb_substr((string) ($job['company'] ?? ''), 0, 190),
            'status' => (string) ($job['status'] ?? 'saved'),
            'match_score' => isset($job['match']['score']) && $job['match']['score'] !== null ? (int) $job['match']['score'] : null,
            'deadline' => !empty($job['deadline']) ? (string) $job['deadline'] : null,
            'partner' => (string) ($job['partner'] ?? ''),
            'data_json' => wp_json_encode($job),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function update_job_row(int $uid, array $job): void {
        global $wpdb;
        $wpdb->update(self::jobs_table(), [
            'title' => mb_substr((string) ($job['title'] ?? ''), 0, 190),
            'company' => mb_substr((string) ($job['company'] ?? ''), 0, 190),
            'status' => (string) ($job['status'] ?? 'saved'),
            'match_score' => isset($job['match']['score']) && $job['match']['score'] !== null ? (int) $job['match']['score'] : null,
            'deadline' => !empty($job['deadline']) ? (string) $job['deadline'] : null,
            'data_json' => wp_json_encode($job),
            'updated_at' => current_time('mysql'),
        ], ['id' => (int) $job['id'], 'user_id' => $uid]);
    }

    /** Unified load: returns [kind, tokenOrUid, profile, jobs]. */
    private static function load_tracker(int $uid): array {
        if ($uid > 0) {
            return ['student', $uid, self::load_profile($uid), self::load_jobs($uid)];
        }
        [$token, $data] = self::guest_tracker();
        return ['guest', $token, (array) $data['profile'], array_values((array) ($data['jobs'] ?? []))];
    }

    private static function persist_tracker(string $kind, $tokenOrUid, array $profile, array $jobs): void {
        if ($kind === 'guest') {
            self::save_guest_tracker((string) $tokenOrUid, ['profile' => $profile, 'jobs' => array_values($jobs)]);
            return;
        }
        self::save_profile((int) $tokenOrUid, $profile);
        // Job rows are written individually by callers; this persists
        // profile-only changes.
    }

    /** Move a guest tracker into the account; deletes the guest record. */
    public static function claim_guest_tracker(int $uid, string $token): int {
        $data = self::guest_data($token);
        if (!$uid || $data === null) {
            return 0;
        }
        $profile = self::load_profile($uid);
        $guestProfile = (array) $data['profile'];
        if (trim((string) ($profile['resumeText'] ?? '')) === '' && trim((string) ($guestProfile['resumeText'] ?? '')) !== '') {
            $profile['resumeText'] = (string) $guestProfile['resumeText'];
            $profile['resumeSource'] = (string) ($guestProfile['resumeSource'] ?? 'guest');
        }
        foreach (['targetRole', 'location', 'partner'] as $field) {
            if (trim((string) ($profile[$field] ?? '')) === '' && trim((string) ($guestProfile[$field] ?? '')) !== '') {
                $profile[$field] = (string) $guestProfile[$field];
            }
        }
        self::save_profile($uid, $profile);
        $claimed = 0;
        foreach ((array) ($data['jobs'] ?? []) as $job) {
            if (!is_array($job)) {
                continue;
            }
            unset($job['id']);
            self::insert_job($uid, $job);
            $claimed++;
        }
        delete_option('svjt_guest_' . $token);
        self::clear_guest_cookie();
        return $claimed;
    }

    public static function claim_on_login($userLogin, $user): void {
        if ($user instanceof \WP_User) {
            self::claim_guest_tracker((int) $user->ID, self::guest_token_from_request());
        }
    }

    public static function claim_on_register($uid): void {
        self::claim_guest_tracker((int) $uid, self::guest_token_from_request());
    }

    public static function maybe_claim_guest(): void {
        if (!self::is_tool_page() || !is_user_logged_in()) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- claim token is a random credential; record is deleted on claim.
        $param = isset($_GET['svjt_claim']) ? sanitize_text_field(wp_unslash((string) $_GET['svjt_claim'])) : '';
        $token = preg_match('/^[a-f0-9]{32}$/', $param) ? $param : self::guest_token_from_request();
        if ($token !== '') {
            self::claim_guest_tracker(get_current_user_id(), $token);
        }
        if ($param !== '') {
            wp_safe_redirect(self::tool_url());
            exit;
        }
    }

    // -------------------------------------------------------------- pages

    public static function seo_title(string $built): string {
        return self::is_tool_page() ? 'AI Job Match and Application Tracker — Free | Skillzversity Career Tools' : $built;
    }

    public static function seo_description(string $desc): string {
        return self::is_tool_page()
            ? 'Add a job by paste or link and see an honest match score against your resume, a tailor checklist and a cover letter draft from your real history. Track every application from Saved to Offer with deadline reminders. Free to try.'
            : $desc;
    }

    public static function og_image_dims(): void {
        if (!self::is_tool_page()) {
            return;
        }
        echo '<meta property="og:image:width" content="1200" />' . "\n";
        echo '<meta property="og:image:height" content="630" />' . "\n";
        echo '<meta property="og:image:type" content="image/jpeg" />' . "\n";
    }

    public static function login_message(string $message): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
        if (isset($_GET['svjt_notice'])) {
            $message .= '<p class="message">Log in (free) to keep your tracker — the jobs you just added will be waiting in your account, and you will come straight back to the tracker.</p>';
        }
        return $message;
    }

    public static function dashboard_section(string $html, int $userId): string {
        $url = esc_url(self::tool_url());
        $html .= '<section class="svjt-dash-card" style="background:#fff;border:2px solid #e3e9f4;border-radius:16px;padding:20px;margin:18px 0">'
            . '<h3 style="margin:0 0 6px;color:#0a1f44">🧭 AI Job Match and Application Tracker — free for students</h3>'
            . '<p style="margin:0 0 12px;color:#4a5a75;line-height:1.5">Add a job, see your honest match score, tailor your application and track it from Saved to Offer with deadline reminders. You review and submit every application yourself. Turn on your <a href="' . esc_url(home_url('/tools/career-agent/')) . '">AI Career Agent</a> and it watches job boards for matches while you sleep.</p>'
            . '<a href="' . $url . '" style="display:inline-block;background:#ff7a00;color:#fff;font-weight:700;padding:11px 20px;border-radius:10px;text-decoration:none">Open my tracker →</a>'
            . '</section>';
        return $html;
    }

    public static function enqueue(): void {
        $base = plugin_dir_url(__FILE__);
        // Deep-link handoff: prefill the posting in Resume Builder and
        // Interview Studio when the user jumps there from a tracked job.
        if (self::is_page_slug('tools/resume-builder') || self::is_page_slug('tools/interview-practice')) {
            wp_enqueue_script('svjt-handoff', $base . 'assets/svjt-handoff.js', [], VERSION, true);
            return;
        }
        if (!self::is_tool_page()) {
            return;
        }
        wp_enqueue_style('svjt', $base . 'assets/svjt.css', [], VERSION);
        // CA-13 within our plugin scope: on tool pages, lift the
        // feedback pill above the Ask pill so they never overlap.
        wp_add_inline_style('svjt', '.sv-fb-btn{bottom:88px !important}.svjt-app{padding-bottom:120px}');
        wp_enqueue_script('svjt', $base . 'assets/svjt.js', [], VERSION, true);
        // Client-side resume file reading reuses the Resume Builder
        // libraries when that plugin is present. Files never upload.
        $rbLib = WP_PLUGIN_DIR . '/sv-resume-builder/assets/lib/';
        if (file_exists($rbLib . 'pdf.min.js')) {
            $rbUrl = plugins_url('sv-resume-builder/assets/lib/');
            wp_enqueue_script('svjt-pdfjs', $rbUrl . 'pdf.min.js', [], VERSION, true);
            wp_enqueue_script('svjt-jszip', $rbUrl . 'jszip.min.js', [], VERSION, true);
            wp_localize_script('svjt', 'SVJT_PDF_WORKER', $rbUrl . 'pdf.worker.min.js');
        }
        wp_localize_script('svjt', 'SVJT', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'exportUrl' => admin_url('admin-post.php'),
            'nonce' => wp_create_nonce(NONCE),
            'isGuest' => !is_user_logged_in(),
            'loginUrl' => add_query_arg('svjt_notice', '1', wp_login_url(self::tool_url())),
            'registerUrl' => self::register_url(self::tool_url()),
            'resumeBuilderUrl' => home_url('/tools/resume-builder/?from=job-tracker'),
            'interviewUrl' => home_url('/tools/interview-practice/?from=job-tracker'),
            'guestDailyMatches' => (int) apply_filters('svjt_guest_daily_matches', GUEST_DAILY_MATCHES),
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public partner tag, aggregate stats only.
            'partner' => isset($_GET['partner']) ? \SVJT_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_GET['partner']))) : '',
        ]);
    }

    /** Registration link that keeps the partner tag (CA-5). */
    public static function register_url(string $backTo): string {
        $args = ['redirect_to' => $backTo];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public partner tag.
        $partner = isset($_GET['partner']) ? \SVJT_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_GET['partner']))) : '';
        if ($partner !== '') {
            $args['partner'] = $partner;
        }
        return add_query_arg($args, wp_registration_url());
    }

    public static function shortcode(): string {
        $guest = !is_user_logged_in();
        ob_start();
        ?>
        <div class="svjt-app" id="svjt-app">
          <header class="svjt-hero">
            <p class="svjt-eyebrow"><a href="<?php echo esc_url(home_url('/career-tools/')); ?>">Skillzversity Career Tools</a></p>
            <h2 class="svjt-hero-title">Know your match. Track every application.</h2>
            <p class="svjt-sub">Add a job by paste or link. See an honest match score against your resume, a tailor checklist and a cover letter draft from your real history. Then track it from Saved to Offer, with reminders before deadlines.</p>
            <?php if ($guest) : ?><p class="svjt-free-pill">Free to try — add jobs and see your match, no account needed</p><?php else : ?><p class="svjt-free-pill">Free for Skillzversity students — unlimited tracking</p><?php endif; ?>
            <p class="svjt-boundary">You stay in control: this tracker prepares and organizes, and you review and submit every application yourself on the employer site.</p>
          </header>
          <p class="svjt-tools-row">
            <button type="button" class="svjt-link" id="svjt-large-text" aria-pressed="false">Larger text</button>
          </p>
          <div id="svca-panel" aria-live="polite"></div>
          <div id="svjt-stage" aria-live="polite">
            <section class="svjt-card"><p>Loading your tracker…</p></section>
          </div>
          <footer class="svjt-foot">
            <p>Skillzversity · Learn the skills the future pays for.</p>
            <p class="svjt-roadmap">Career Tools: <a href="<?php echo esc_url(home_url('/tools/resume-builder/')); ?>">AI Resume Builder</a> · <a href="<?php echo esc_url(home_url('/tools/interview-practice/')); ?>">AI Interview Practice Studio</a> · AI Job Match and Application Tracker · <a href="<?php echo esc_url(home_url('/tools/career-agent/')); ?>">AI Career Agent</a></p>
          </footer>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    // ------------------------------------------------------------- report

    private static function present_profile(array $profile): array {
        return [
            'hasResume' => mb_strlen(trim((string) ($profile['resumeText'] ?? ''))) >= 80,
            'resumeChars' => mb_strlen((string) ($profile['resumeText'] ?? '')),
            'resumeSource' => (string) ($profile['resumeSource'] ?? ''),
            'targetRole' => (string) ($profile['targetRole'] ?? ''),
            'location' => (string) ($profile['location'] ?? ''),
            'reminders' => !empty($profile['reminders']),
            'digest' => !empty($profile['digest']),
        ];
    }

    public static function present_job(array $job): array {
        return [
            'id' => $job['id'] ?? 0,
            'source' => (string) ($job['source'] ?? 'paste'),
            'title' => (string) ($job['title'] ?? ''),
            'company' => (string) ($job['company'] ?? ''),
            'location' => (string) ($job['location'] ?? ''),
            'eligibility' => (string) ($job['eligibility'] ?? ''),
            'url' => self::safe_url((string) ($job['url'] ?? '')),
            'posting' => (string) ($job['posting'] ?? ''),
            'deadline' => (string) ($job['deadline'] ?? ''),
            'requirements' => array_values((array) ($job['requirements'] ?? [])),
            'match' => (array) ($job['match'] ?? []),
            'status' => (string) ($job['status'] ?? 'saved'),
            'history' => array_values((array) ($job['history'] ?? [])),
            'notes' => (string) ($job['notes'] ?? ''),
            'createdAt' => (string) ($job['createdAt'] ?? ''),
            'updatedAt' => (string) ($job['updatedAt'] ?? ''),
            'appliedAt' => (string) ($job['appliedAt'] ?? ''),
            'boardSource' => (string) ($job['boardSource'] ?? ''),
            'datePosted' => (string) ($job['datePosted'] ?? ''),
            'reasons' => array_values((array) ($job['reasons'] ?? [])),
            'approvedAt' => (string) ($job['approvedAt'] ?? ''),
            'laterAt' => (string) ($job['laterAt'] ?? ''),
            'postingNote' => (string) ($job['postingNote'] ?? ''),
            'thinListing' => !empty($job['thinListing']),
        ];
    }

    private static function weekly_report(array $jobs, array $profile): array {
        $jobs = array_values(array_filter($jobs, static fn($j) => in_array(($j['status'] ?? 'saved'), STATUSES, true)));
        $now = current_time('timestamp');
        $weekAgo = $now - 7 * DAY_IN_SECONDS;
        $counts = array_fill_keys(STATUSES, 0);
        $appliedThisWeek = 0;
        $appliedTotal = 0;
        $responses = 0;
        $scores = [];
        $trend = [];
        foreach ($jobs as $job) {
            $status = (string) ($job['status'] ?? 'saved');
            if (isset($counts[$status])) {
                $counts[$status]++;
            }
            // JT-3: interview or offer implies applied, however the
            // user moved the job. Count each job once, by the first
            // applied-or-beyond date.
            $reachedApplied = in_array($status, ['applied', 'interview', 'offer'], true) || !empty($job['appliedAt']);
            $reachedResponse = in_array($status, ['interview', 'offer'], true);
            $firstAppliedAt = !empty($job['appliedAt']) ? strtotime((string) $job['appliedAt']) : false;
            foreach ((array) ($job['history'] ?? []) as $h) {
                if (in_array(($h['status'] ?? ''), ['applied', 'interview', 'offer'], true)) {
                    $reachedApplied = true;
                    $at = strtotime((string) ($h['at'] ?? ''));
                    if ($at !== false && ($firstAppliedAt === false || $at < $firstAppliedAt)) {
                        $firstAppliedAt = $at;
                    }
                }
                if (in_array(($h['status'] ?? ''), ['interview', 'offer'], true)) {
                    $reachedResponse = true;
                }
            }
            if ($reachedApplied && $firstAppliedAt !== false && $firstAppliedAt >= $weekAgo) {
                $appliedThisWeek++;
            }
            if ($reachedApplied) {
                $appliedTotal++;
                if ($reachedResponse) {
                    $responses++;
                }
            }
            $score = $job['match']['score'] ?? null;
            if ($score !== null) {
                $scores[] = (int) $score;
                $trend[] = ['title' => (string) ($job['title'] ?? ''), 'score' => (int) $score, 'at' => (string) ($job['createdAt'] ?? '')];
            }
        }
        usort($trend, static fn($a, $b) => strcmp((string) $a['at'], (string) $b['at']));
        $actions = [];
        $today = current_time('Y-m-d');
        // JT-9: earliest deadline first.
        $byDeadline = array_values(array_filter($jobs, static fn($j) => ($j['status'] ?? '') === 'saved' && !empty($j['deadline']) && \SVJT_AI::valid_date((string) $j['deadline']) && (string) $j['deadline'] >= $today));
        usort($byDeadline, static fn($a, $b) => strcmp((string) $a['deadline'], (string) $b['deadline']));
        foreach ($byDeadline as $job) {
            $actions[] = 'Apply to ' . ((string) ($job['title'] ?: 'your saved job')) . ' before ' . date_i18n('F j', strtotime((string) $job['deadline'])) . '.';
            break;
        }
        foreach ($jobs as $job) {
            if (($job['status'] ?? '') === 'interview') {
                $actions[] = 'Practise for your ' . ((string) ($job['title'] ?: 'upcoming')) . ' interview in the Interview Practice Studio.';
                break;
            }
        }
        foreach ($jobs as $job) {
            if (($job['status'] ?? '') === 'applied' && !empty($job['appliedAt']) && strtotime((string) $job['appliedAt']) <= $weekAgo) {
                $actions[] = 'Follow up on ' . ((string) ($job['title'] ?: 'your application')) . (($job['company'] ?? '') !== '' ? ' at ' . (string) $job['company'] : '') . '.';
                break;
            }
        }
        if (count($actions) < 3) {
            $best = null;
            foreach ($jobs as $job) {
                if (($job['status'] ?? '') === 'saved' && ($job['match']['score'] ?? null) !== null) {
                    if ($best === null || (int) $job['match']['score'] > (int) $best['match']['score']) {
                        $best = $job;
                    }
                }
            }
            if ($best !== null) {
                $actions[] = 'Your strongest saved match is ' . ((string) ($best['title'] ?: 'a saved job')) . ' at ' . (int) $best['match']['score'] . ' of 100. Tailor and apply.';
            }
        }
        if (count($actions) < 3 && mb_strlen(trim((string) ($profile['resumeText'] ?? ''))) < 80) {
            $actions[] = 'Add your resume so every match score is honest.';
        }
        if (count($actions) < 3) {
            $actions[] = 'Add one new job this week and check your match before you apply.';
        }
        return [
            'counts' => $counts,
            'totalJobs' => count($jobs),
            'appliedThisWeek' => $appliedThisWeek,
            'appliedTotal' => $appliedTotal,
            'responseRate' => $appliedTotal >= 3 ? (int) round(100 * $responses / $appliedTotal) : null,
            'responses' => $responses,
            'avgMatch' => $scores ? (int) round(array_sum($scores) / count($scores)) : null,
            'trend' => array_slice($trend, -8),
            'nextActions' => array_slice(array_values(array_unique($actions)), 0, 3),
        ];
    }

    private static function state_payload(string $kind, $tokenOrUid, array $profile, array $jobs): array {
        // Agent queue and skipped rows live in the same table but are
        // not pipeline jobs; the Career Agent panel presents them.
        $jobs = array_values(array_filter($jobs, static fn($j) => in_array(($j['status'] ?? 'saved'), STATUSES, true)));
        return [
            'nonce' => wp_create_nonce(NONCE),
            'isGuest' => $kind === 'guest',
            'guestExpired' => $kind === 'guest' && self::$guestExpiredNotice,
            'partner' => (string) ($profile['partner'] ?? ''),
            'guestToken' => $kind === 'guest' ? (string) $tokenOrUid : '',
            'guest' => $kind === 'guest' ? self::guest_usage() : null,
            'profile' => self::present_profile($profile),
            'jobs' => array_map([self::class, 'present_job'], array_values($jobs)),
            'report' => self::weekly_report($jobs, $profile),
        ];
    }

    // --------------------------------------------------------------- AJAX

    private static function guard_any(): int {
        if (!check_ajax_referer(NONCE, 'nonce', false)) {
            wp_send_json_error(['message' => 'Your session refreshed. Please reload this page and try again. Nothing you typed was sent.'], 403);
        }
        return get_current_user_id();
    }

    public static function ajax_bootstrap(): void {
        self::guard_any();
        $uid = get_current_user_id();
        if ($uid) {
            self::claim_guest_tracker($uid, self::guest_token_from_request());
        }
        [$kind, $tokenOrUid, $profile, $jobs] = self::load_tracker($uid);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public partner tag, aggregate stats only.
        $partner = isset($_REQUEST['partner']) ? \SVJT_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_REQUEST['partner']))) : '';
        if ($partner !== '' && ($profile['partner'] ?? '') === '') {
            $profile['partner'] = $partner;
            self::persist_tracker($kind, $tokenOrUid, $profile, $jobs);
        }
        wp_send_json_success(self::state_payload($kind, $tokenOrUid, $profile, $jobs));
    }

    public static function ajax_save_profile(): void {
        $uid = self::guard_any();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $resume = isset($_POST['resumeText']) ? sanitize_textarea_field(wp_unslash((string) $_POST['resumeText'])) : null;
        $source = isset($_POST['resumeSource']) ? sanitize_key((string) $_POST['resumeSource']) : '';
        $targetRole = isset($_POST['targetRole']) ? sanitize_text_field(wp_unslash((string) $_POST['targetRole'])) : null;
        $location = isset($_POST['location']) ? sanitize_text_field(wp_unslash((string) $_POST['location'])) : null;
        $partner = isset($_POST['partner']) ? \SVJT_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_POST['partner']))) : '';
        // phpcs:enable
        [$kind, $tokenOrUid, $profile, $jobs] = self::load_tracker($uid);
        if ($resume !== null) {
            $profile['resumeText'] = mb_substr(trim($resume), 0, 30000);
            $profile['resumeSource'] = $source !== '' ? $source : 'paste';
        }
        if ($targetRole !== null) {
            $profile['targetRole'] = mb_substr(trim($targetRole), 0, 120);
        }
        if ($location !== null) {
            $profile['location'] = mb_substr(trim($location), 0, 120);
        }
        if ($partner !== '' && ($profile['partner'] ?? '') === '') {
            $profile['partner'] = $partner;
        }
        self::persist_tracker($kind, $tokenOrUid, $profile, $jobs);
        wp_send_json_success(self::state_payload($kind, $tokenOrUid, $profile, $jobs));
    }

    /** Pull the newest saved Resume Builder result into the profile. */
    public static function ajax_pull_saved_resume(): void {
        $uid = self::guard_any();
        if (!$uid) {
            wp_send_json_error(['message' => 'Log in free to pull your saved resume from the Resume Builder.'], 401);
        }
        if (!class_exists('SVRB_Store') || !class_exists('SVRB_Scoring')) {
            wp_send_json_error(['message' => 'The Resume Builder is not available right now. Paste your resume text instead.']);
        }
        $rows = \SVRB_Store::list_for_user($uid, 1);
        if (empty($rows)) {
            wp_send_json_error(['message' => 'No saved resume found yet. Build one free in the AI Resume Builder, or paste your resume text here.']);
        }
        $presented = \SVRB_Store::present($rows[0]);
        $text = '';
        if ($presented !== null) {
            $text = \SVRB_Scoring::resume_text((array) $presented['result']['resume']);
        }
        if (mb_strlen(trim($text)) < 80) {
            $text = (string) ($rows[0]['original_text'] ?? '');
        }
        if (mb_strlen(trim($text)) < 80) {
            wp_send_json_error(['message' => 'Your saved resume could not be read. Paste your resume text here instead.']);
        }
        [$kind, $tokenOrUid, $profile, $jobs] = self::load_tracker($uid);
        $profile['resumeText'] = mb_substr(trim($text), 0, 30000);
        $profile['resumeSource'] = 'resume-builder';
        self::persist_tracker($kind, $tokenOrUid, $profile, $jobs);
        $payload = self::state_payload($kind, $tokenOrUid, $profile, $jobs);
        $payload['notice'] = 'Your saved resume is in. Match scores now use it.';
        wp_send_json_success($payload);
    }

    /** Fetch a posting link server-side with SSRF guards. Returns text or WP_Error. */
    public static function fetch_posting(string $url) {
        $parts = wp_parse_url($url);
        if (!$parts || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host'])) {
            return new \WP_Error('svjt_bad_url', 'That link does not look like a job posting link. Paste the posting text instead.');
        }
        $host = strtolower((string) $parts['host']);
        $path = strtolower((string) ($parts['path'] ?? ''));
        if (str_ends_with($path, '.pdf')) {
            return new \WP_Error('svjt_pdf', 'That link is a PDF, not a posting page. Paste the posting text instead.');
        }
        $ownHost = strtolower((string) wp_parse_url(home_url('/'), PHP_URL_HOST));
        if (($host === $ownHost || $host === 'www.' . $ownHost || 'www.' . $host === $ownHost)
            && preg_match('#^/(wp-admin|wp-login|wp-json|my-account|checkout|cart)(/|$)#', $path)) {
            return new \WP_Error('svjt_internal', 'That link is not a job posting. Paste the posting text instead.');
        }
        $ips = gethostbynamel($host) ?: [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        }
        if (empty($ips)) {
            return new \WP_Error('svjt_dns', 'We could not reach that link. Paste the posting text instead.');
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return new \WP_Error('svjt_blocked', 'That link cannot be fetched from here. Paste the posting text instead.');
            }
        }
        $response = wp_remote_get($url, [
            'timeout' => 15,
            'redirection' => 3,
            'user-agent' => 'SkillzversityJobTracker/1.0 (+https://skillzversity.com)',
            'limit_response_size' => 600000,
        ]);
        if (is_wp_error($response)) {
            return new \WP_Error('svjt_fetch', 'We could not open that link. Some job sites block readers. Paste the posting text instead.');
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        $contentType = strtolower((string) wp_remote_retrieve_header($response, 'content-type'));
        if (str_contains($contentType, 'application/pdf') || str_starts_with(ltrim($body), '%PDF')) {
            return new \WP_Error('svjt_pdf', 'That link is a PDF, not a posting page. Paste the posting text instead.');
        }
        if ($contentType !== '' && !str_contains($contentType, 'text/html') && !str_contains($contentType, 'text/plain')
            && !str_contains($contentType, 'application/xhtml')) {
            return new \WP_Error('svjt_not_html', 'That link did not return a readable posting page. Paste the posting text instead.');
        }
        if ($code < 200 || $code >= 400 || trim($body) === '') {
            return new \WP_Error('svjt_fetch', 'That link did not return a readable posting. Paste the posting text instead.');
        }
        $title = '';
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $body, $m)) {
            $title = html_entity_decode(trim(strip_tags($m[1])), ENT_QUOTES, 'UTF-8');
        }
        $body = (string) preg_replace('#<(script|style|noscript|svg|header|footer|nav)[^>]*>.*?</\1>#is', ' ', $body);
        $text = html_entity_decode(wp_strip_all_tags($body), ENT_QUOTES, 'UTF-8');
        $text = trim((string) preg_replace('/[ \t]+/', ' ', (string) preg_replace("/\n\s*\n+/", "\n\n", $text)));
        if ($title !== '') {
            $text = $title . "\n\n" . $text;
        }
        $text = self::clean_posting_text($text);
        if (mb_strlen($text) < 200) {
            return new \WP_Error('svjt_thin', 'That page did not contain enough posting text to match honestly. Paste the full posting instead.');
        }
        if (!self::looks_like_job_posting($text)) {
            return new \WP_Error('svjt_not_job', 'That page does not look like a job posting, so we did not add it. Paste the posting text instead.');
        }
        return mb_substr($text, 0, 16000);
    }

    /** Strip scraped navigation and menu junk from fetched postings (CA-10). */
    public static function clean_posting_text(string $text): string {
        $lines = preg_split('/\R/', $text) ?: [];
        $kept = [];
        $navWords = ['login', 'signup', 'sign up', 'employers', 'job seekers', 'home', 'menu', 'search jobs', 'post a job', 'register', 'nigeria', 'ghana', 'kenya', 'south africa'];
        foreach ($lines as $line) {
            $t = trim($line);
            if ($t === '') {
                continue;
            }
            $low = strtolower($t);
            $hits = 0;
            foreach ($navWords as $w) {
                if (str_contains($low, $w)) {
                    $hits++;
                }
            }
            // A line that is mostly navigation labels is scrape junk.
            if ($hits >= 3 && mb_strlen($t) < 220) {
                continue;
            }
            if (preg_match('/^(login|sign up|signup|register|home|menu|search|employers|job seekers)$/i', $t)) {
                continue;
            }
            $kept[] = $t;
        }
        return trim(implode("\n", $kept));
    }

    /** Heuristic: real postings name duties, requirements or applying (JT-7). */
    public static function looks_like_job_posting(string $text): bool {
        $low = strtolower($text);
        $signals = ['apply', 'responsibilities', 'requirements', 'qualifications', 'experience', 'vacancy', 'hiring', 'job description', 'duties', 'salary', 'full-time', 'full time', 'part-time', 'part time', 'deadline', 'candidate', 'role', 'position', 'skills'];
        $hits = 0;
        foreach ($signals as $sig) {
            if (str_contains($low, $sig)) {
                $hits++;
            }
        }
        return $hits >= 3;
    }

    public static function ajax_add_job(): void {
        $uid = self::guard_any();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $posting = isset($_POST['posting']) ? sanitize_textarea_field(wp_unslash((string) $_POST['posting'])) : '';
        $url = isset($_POST['url']) ? self::safe_url(wp_unslash((string) $_POST['url'])) : '';
        $source = isset($_POST['source']) ? sanitize_key((string) $_POST['source']) : 'paste';
        $fitTitle = isset($_POST['fitTitle']) ? sanitize_text_field(wp_unslash((string) $_POST['fitTitle'])) : '';
        $fitCompany = isset($_POST['fitCompany']) ? sanitize_text_field(wp_unslash((string) $_POST['fitCompany'])) : '';
        $fitLocation = isset($_POST['fitLocation']) ? sanitize_text_field(wp_unslash((string) $_POST['fitLocation'])) : '';
        $fitEligibility = isset($_POST['fitEligibility']) ? sanitize_text_field(wp_unslash((string) $_POST['fitEligibility'])) : '';
        $partner = isset($_POST['partner']) ? \SVJT_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_POST['partner']))) : '';
        // phpcs:enable
        if (!in_array($source, ['paste', 'link', 'fits'], true)) {
            $source = 'paste';
        }
        [$kind, $tokenOrUid, $profile, $jobs] = self::load_tracker($uid);
        if ($partner !== '' && ($profile['partner'] ?? '') === '') {
            $profile['partner'] = $partner;
        }
        if ($kind === 'guest' && count($jobs) >= GUEST_MAX_JOBS) {
            wp_send_json_success([
                'status' => 'guest_full',
                'message' => 'Your guest tracker is full. Create a free account to keep these jobs and track without limits.',
            ] + self::state_payload($kind, $tokenOrUid, $profile, $jobs));
        }

        $eligibility = '';
        $fitServer = null;
        if ($source === 'fits') {
            // JT-12: fit fields come from our own listing cache, never
            // from the client. Unknown fits fall back to a plain link.
            $fitServer = $url !== '' ? get_transient('svjt_fit_' . md5($url)) : false;
            if (!is_array($fitServer)) {
                $fitServer = null;
                $source = 'link';
                $fitTitle = $fitCompany = $fitLocation = $fitEligibility = '';
                $posting = '';
            }
        }
        if ($source === 'link' || ($source === 'paste' && $posting === '' && $url !== '')) {
            $fetched = self::fetch_posting($url);
            if (is_wp_error($fetched)) {
                wp_send_json_error(['message' => $fetched->get_error_message()]);
            }
            $posting = (string) $fetched;
            $source = 'link';
        }
        $thinListing = false;
        if ($source === 'fits' && is_array($fitServer)) {
            $fitTitle = (string) ($fitServer['title'] ?? '');
            $fitCompany = (string) ($fitServer['company'] ?? '');
            $fitLocation = (string) ($fitServer['location'] ?? '');
            $eligibility = (string) ($fitServer['eligibilityLabel'] ?? '');
            $posting = '';
            if ($url !== '') {
                $fetched = self::fetch_posting($url);
                if (!is_wp_error($fetched)) {
                    $posting = (string) $fetched;
                }
            }
            if (mb_strlen(trim($posting)) < 600) {
                $thinListing = true;
                if (mb_strlen(trim($posting)) < 200) {
                    // Honest thin seed from the listing itself, labelled
                    // as a summary in the UI (CA-10).
                    $posting = trim($fitTitle . "\n" . $fitCompany . "\n" . $fitLocation . "\n" . $eligibility
                        . "\nThis listing summary was scored because the full posting page could not be read. Read the full posting before applying. The role asks for relevant experience, skills and qualifications for the position. Candidates should apply through the employer link.");
                }
            }
        }
        $posting = mb_substr(trim($posting), 0, 16000);
        if (mb_strlen($posting) < 80) {
            wp_send_json_error(['message' => 'That job text is too short to match honestly. Paste the full posting, or add it by link.']);
        }
        // JT-5: duplicates never burn quota and never pollute the report.
        $postingHash = hash('sha256', strtolower((string) preg_replace('/\s+/', ' ', $posting)));
        foreach ($jobs as $existing) {
            if (!in_array(($existing['status'] ?? 'saved'), STATUSES, true)) {
                continue;
            }
            $sameHash = ($existing['postingHash'] ?? '') === $postingHash;
            $sameUrl = $url !== '' && self::safe_url((string) ($existing['url'] ?? '')) === $url;
            if ($sameHash || $sameUrl) {
                $payload = self::state_payload($kind, $tokenOrUid, $profile, $jobs);
                $payload['status'] = 'duplicate';
                $payload['addedId'] = $existing['id'] ?? '';
                $payload['message'] = 'This job is already in your tracker, so we did not add it twice or use a guest match.';
                wp_send_json_success($payload);
            }
        }

        if (!$uid && !self::guest_consume()) {
            wp_send_json_success([
                'status' => 'guest_limit',
                'message' => 'You have used your free guest matches for today. Create a free account for unlimited tracking, reminders and downloads.',
            ] + self::state_payload($kind, $tokenOrUid, $profile, $jobs));
        }
        if ($uid && class_exists('SV_AI')) {
            $rate = \SV_AI::check_rate_limit($uid);
            if (is_wp_error($rate)) {
                wp_send_json_error(['message' => 'Matching is busy right now. Please try again in a little while.']);
            }
        }

        $resume = (string) ($profile['resumeText'] ?? '');
        $candidateName = '';
        if ($uid) {
            $u = get_userdata($uid);
            $candidateName = $u ? (string) $u->display_name : '';
        }
        $analysis = \SVJT_AI::analyse($posting, $resume, (string) ($profile['targetRole'] ?? ''), $candidateName);
        if (is_wp_error($analysis)) {
            if (!$uid) {
                self::guest_refund();
            }
            wp_send_json_error(['message' => $analysis->get_error_message()]);
        }
        $match = \SVJT_AI::match($resume, (array) $analysis['requirements']);
        $newTitle = $analysis['title'] !== '' ? $analysis['title'] : $fitTitle;
        $newCompany = $analysis['company'] !== '' ? $analysis['company'] : $fitCompany;
        foreach ($jobs as $existing) {
            if (!in_array(($existing['status'] ?? 'saved'), STATUSES, true)) {
                continue;
            }
            if ($newTitle !== '' && $newCompany !== ''
                && strtolower(trim((string) ($existing['title'] ?? ''))) === strtolower(trim($newTitle))
                && strtolower(trim((string) ($existing['company'] ?? ''))) === strtolower(trim($newCompany))
                && (string) ($existing['deadline'] ?? '') === (string) $analysis['deadline']) {
                if (!$uid) {
                    self::guest_refund();
                }
                $payload = self::state_payload($kind, $tokenOrUid, $profile, $jobs);
                $payload['status'] = 'duplicate';
                $payload['addedId'] = $existing['id'] ?? '';
                $payload['message'] = 'This job is already in your tracker, so we did not add it twice or use a guest match.';
                wp_send_json_success($payload);
            }
        }
        $gaps = [];
        foreach (array_slice((array) $analysis['gapTopics'], 0, 3) as $topic) {
            $resolved = class_exists('SVIP_Gaps') ? \SVIP_Gaps::resolve((string) $topic) : null;
            $gaps[] = [
                'topic' => (string) $topic,
                'course' => $resolved,
                'catalogueUrl' => 'https://skillzversity.com/courses/',
            ];
        }
        $now = current_time('mysql');
        $job = [
            'id' => $kind === 'guest' ? 'g' . bin2hex(random_bytes(6)) : 0,
            'source' => $source,
            'externalId' => $url !== '' ? md5($url) : '',
            'title' => $analysis['title'] !== '' ? $analysis['title'] : ($fitTitle !== '' ? $fitTitle : 'Untitled job'),
            'company' => $analysis['company'] !== '' ? $analysis['company'] : $fitCompany,
            'location' => $analysis['location'] !== '' ? $analysis['location'] : $fitLocation,
            'eligibility' => $eligibility,
            'url' => $url,
            'posting' => $posting,
            'deadline' => (string) $analysis['deadline'],
            'requirements' => array_values((array) $analysis['requirements']),
            'match' => [
                'score' => $match['score'],
                'matched' => array_values((array) $match['matched']),
                'missing' => array_values((array) $match['missing']),
                'checklist' => array_values((array) $analysis['checklist']),
                'coverLetter' => (string) $analysis['coverLetter'],
                'gaps' => $gaps,
                'explain' => (array) ($match['explain'] ?? []),
            ],
            'postingHash' => $postingHash,
            'thinListing' => $thinListing,
            'postingNote' => $thinListing ? 'Scored from the listing summary because the full posting page could not be read. Read the full posting before you apply.' : '',
            'status' => 'saved',
            'history' => [['status' => 'saved', 'at' => $now]],
            'notes' => '',
            'partner' => (string) ($profile['partner'] ?? ''),
            'createdAt' => $now,
            'updatedAt' => $now,
            'appliedAt' => '',
            'followupAt' => '',
            'remindersSent' => ['deadline' => false, 'followup' => false],
        ];

        if ($kind === 'guest') {
            array_unshift($jobs, $job);
            self::persist_tracker($kind, $tokenOrUid, $profile, $jobs);
        } else {
            $job['id'] = self::insert_job($uid, $job);
            self::save_profile($uid, $profile);
            array_unshift($jobs, $job);
        }
        if (!empty($job['partner'])) {
            \SVJT_Partner::record((string) $job['partner'], 'added', (string) $job['title']);
        }
        $payload = self::state_payload($kind, $tokenOrUid, $profile, $jobs);
        $payload['status'] = 'ok';
        $payload['addedId'] = $job['id'];
        wp_send_json_success($payload);
    }

    /** Jobs that fit, reusing the Resume Builder jobs source and eligibility layer. */
    public static function ajax_jobs_fit(): void {
        $uid = self::guard_any();
        [$kind, $tokenOrUid, $profile, $jobs] = self::load_tracker($uid);
        $resume = trim((string) ($profile['resumeText'] ?? ''));
        if (mb_strlen($resume) < 80) {
            wp_send_json_error(['message' => 'Add your resume first, so jobs that fit are matched to your real skills.']);
        }
        if (!class_exists('SVRB_Jobs')) {
            wp_send_json_error(['message' => 'Job listings are not available right now. Add a job by paste or link instead.']);
        }
        $cacheKey = 'svjt_fits_' . hash('sha256', $resume . '|' . (string) ($profile['location'] ?? '') . '|' . (string) ($profile['targetRole'] ?? ''));
        $cachedFits = get_transient($cacheKey);
        if (is_array($cachedFits)) {
            wp_send_json_success($cachedFits);
        }
        $row = ['original_text' => $resume, 'job_description' => ''];
        $presented = [
            'hasJob' => false,
            'scoreAfter' => null,
            'result' => [
                'resume' => ['skills' => [], 'location' => (string) ($profile['location'] ?? '')],
                'jobTitle' => (string) ($profile['targetRole'] ?? ''),
                'keywords' => [],
                'gaps' => ['groups' => []],
            ],
        ];
        $result = \SVRB_Jobs::for_translation($row, $presented);
        $payload = self::honest_fits_payload($result, $resume);
        set_transient($cacheKey, $payload, 30 * MINUTE_IN_SECONDS);
        wp_send_json_success($payload);
    }

    /**
     * JT-1/JT-6/CA-6: scrub negated and duplicate skills from the
     * shared jobs engine output, label junior roles honestly for
     * mid and senior profiles, and cache each listing server-side so
     * Track-this-job trusts our copy, not the client (JT-12).
     */
    public static function honest_fits_payload(array $result, string $resume): array {
        $profile = is_array($result['profile'] ?? null) ? $result['profile'] : null;
        if ($profile !== null && !empty($profile['skills'])) {
            $skills = [];
            $seen = [];
            foreach ((array) $profile['skills'] as $skill) {
                $canon = \SVJT_AI::canonical((string) $skill);
                if (isset($seen[$canon]) || !\SVJT_AI::proves($resume, (string) $skill)) {
                    continue;
                }
                $seen[$canon] = true;
                $skills[] = \SVJT_AI::display_term((string) $skill);
            }
            $profile['skills'] = $skills;
        }
        $levelLabel = strtolower((string) ($profile['levelLabel'] ?? ''));
        $years = (float) ($profile['years'] ?? 0);
        $isMidOrSenior = str_contains($levelLabel, 'mid') || str_contains($levelLabel, 'senior') || $years >= 3;
        $clean = static function (array $job) use ($resume, $isMidOrSenior): ?array {
            $job['url'] = self::safe_url((string) ($job['url'] ?? ''));
            if ($job['url'] === '') {
                return null;
            }
            $matched = [];
            foreach ((array) ($job['matchedSkills'] ?? []) as $skill) {
                if (\SVJT_AI::proves($resume, (string) $skill)) {
                    $matched[] = \SVJT_AI::display_term((string) $skill);
                }
            }
            $job['matchedSkills'] = array_values(array_unique($matched));
            $reasons = [];
            foreach ((array) ($job['reasons'] ?? []) as $reason) {
                $reason = (string) $reason;
                if (str_starts_with($reason, 'Matches your ')) {
                    if (!empty($job['matchedSkills'])) {
                        $reasons[] = 'Matches your ' . implode(' + ', array_slice($job['matchedSkills'], 0, 3));
                    }
                    continue;
                }
                if ($reason === 'Junior-level role' && $isMidOrSenior) {
                    $reasons[] = 'Junior-level role, below your level';
                    continue;
                }
                $reasons[] = $reason;
            }
            $job['reasons'] = array_values(array_unique($reasons));
            set_transient('svjt_fit_' . md5($job['url']), $job, 6 * HOUR_IN_SECONDS);
            return $job;
        };
        $fits = [];
        $stretch = [];
        foreach ((array) ($result['fits'] ?? []) as $job) {
            $job = $clean((array) $job);
            if ($job === null) {
                continue;
            }
            $title = strtolower((string) ($job['title'] ?? ''));
            $isJunior = (bool) preg_match('/\b(intern|internship|junior|entry.level|trainee|graduate)\b/', $title);
            if ($isJunior && $isMidOrSenior) {
                $job['reasons'][] = 'Shown as a stretch because it is below your level';
                $stretch[] = $job;
            } else {
                $fits[] = $job;
            }
        }
        foreach ((array) ($result['stretch'] ?? []) as $job) {
            $job = $clean((array) $job);
            if ($job !== null) {
                $stretch[] = $job;
            }
        }
        return [
            'profile' => $profile,
            'fits' => array_values($fits),
            'stretch' => array_values(array_slice($stretch, 0, 6)),
            'excludedByEligibility' => (int) ($result['excludedByEligibility'] ?? 0),
            'fetchedAt' => (string) ($result['fetchedAt'] ?? ''),
            'note' => (string) ($result['note'] ?? ''),
            'sources' => is_array($result['sources'] ?? null) ? $result['sources'] : [],
        ];
    }

    private static function find_job(array $jobs, $id): ?int {
        foreach ($jobs as $i => $job) {
            if ((string) ($job['id'] ?? '') === (string) $id) {
                return $i;
            }
        }
        return null;
    }

    public static function ajax_move(): void {
        $uid = self::guard_any();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $id = isset($_POST['id']) ? sanitize_text_field(wp_unslash((string) $_POST['id'])) : '';
        $status = isset($_POST['status']) ? sanitize_key((string) $_POST['status']) : '';
        // phpcs:enable
        if (!in_array($status, STATUSES, true)) {
            wp_send_json_error(['message' => 'That stage was not recognised.']);
        }
        [$kind, $tokenOrUid, $profile, $jobs] = self::load_tracker($uid);
        $i = self::find_job($jobs, $id);
        if ($i === null) {
            wp_send_json_error(['message' => 'That job was not found in your tracker.']);
        }
        $now = current_time('mysql');
        $jobs[$i]['status'] = $status;
        $jobs[$i]['history'][] = ['status' => $status, 'at' => $now];
        $jobs[$i]['updatedAt'] = $now;
        if ($status === 'applied' && empty($jobs[$i]['appliedAt'])) {
            $jobs[$i]['appliedAt'] = $now;
            $jobs[$i]['followupAt'] = date('Y-m-d', strtotime('+7 days', current_time('timestamp')));
        }
        if (in_array($status, ['interview', 'offer'], true) && empty($jobs[$i]['appliedAt'])) {
            // Interview or offer implies an application happened (JT-3).
            $jobs[$i]['appliedAt'] = $now;
        }
        $priorStages = array_map(static fn($h) => (string) ($h['status'] ?? ''), array_slice((array) $jobs[$i]['history'], 0, -1));
        if ($kind === 'guest') {
            self::persist_tracker($kind, $tokenOrUid, $profile, $jobs);
        } else {
            self::update_job_row($uid, $jobs[$i]);
        }
        if (!empty($jobs[$i]['partner']) && in_array($status, ['applied', 'interview', 'offer'], true)
            && !in_array($status, $priorStages, true)) {
            \SVJT_Partner::record((string) $jobs[$i]['partner'], $status, (string) ($jobs[$i]['title'] ?? ''));
        }
        if ($status === 'applied' && ($jobs[$i]['source'] ?? '') === 'agent' && !empty($jobs[$i]['partner'])
            && !in_array('applied', $priorStages, true)) {
            \SVCA_Agent::partner_record((string) $jobs[$i]['partner'], 'applied');
        }
        wp_send_json_success(self::state_payload($kind, $tokenOrUid, $profile, $jobs));
    }

    public static function ajax_update_job(): void {
        $uid = self::guard_any();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $id = isset($_POST['id']) ? sanitize_text_field(wp_unslash((string) $_POST['id'])) : '';
        $deadline = isset($_POST['deadline']) ? sanitize_text_field(wp_unslash((string) $_POST['deadline'])) : null;
        $notes = isset($_POST['notes']) ? sanitize_textarea_field(wp_unslash((string) $_POST['notes'])) : null;
        $coverLetter = isset($_POST['coverLetter']) ? sanitize_textarea_field(wp_unslash((string) $_POST['coverLetter'])) : null;
        // phpcs:enable
        [$kind, $tokenOrUid, $profile, $jobs] = self::load_tracker($uid);
        $i = self::find_job($jobs, $id);
        if ($i === null) {
            wp_send_json_error(['message' => 'That job was not found in your tracker.']);
        }
        if ($deadline !== null && $deadline !== '' && !\SVJT_AI::valid_date($deadline)) {
            wp_send_json_error(['message' => 'That deadline is not a real calendar date. Pick a date and save again. Your notes are still on this screen.']);
        }
        if ($deadline !== null) {
            $jobs[$i]['deadline'] = $deadline;
            if (!empty($jobs[$i]['remindersSent'])) {
                $jobs[$i]['remindersSent']['deadline'] = false;
            }
        }
        if ($notes !== null) {
            $jobs[$i]['notes'] = mb_substr($notes, 0, 4000);
        }
        if ($coverLetter !== null) {
            $jobs[$i]['match']['coverLetter'] = mb_substr(str_replace('*', '', $coverLetter), 0, 8000);
        }
        $jobs[$i]['updatedAt'] = current_time('mysql');
        if ($kind === 'guest') {
            self::persist_tracker($kind, $tokenOrUid, $profile, $jobs);
        } else {
            self::update_job_row($uid, $jobs[$i]);
        }
        wp_send_json_success(self::state_payload($kind, $tokenOrUid, $profile, $jobs));
    }

    public static function ajax_delete_job(): void {
        $uid = self::guard_any();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $id = isset($_POST['id']) ? sanitize_text_field(wp_unslash((string) $_POST['id'])) : '';
        [$kind, $tokenOrUid, $profile, $jobs] = self::load_tracker($uid);
        $i = self::find_job($jobs, $id);
        if ($i === null) {
            wp_send_json_error(['message' => 'That job was not found in your tracker.']);
        }
        $removed = $jobs[$i];
        array_splice($jobs, $i, 1);
        if (!empty($removed['partner'])) {
            \SVJT_Partner::decrement((string) $removed['partner'], 'added', (string) ($removed['title'] ?? ''));
            foreach (['applied', 'interview', 'offer'] as $stage) {
                foreach ((array) ($removed['history'] ?? []) as $h) {
                    if (($h['status'] ?? '') === $stage) {
                        \SVJT_Partner::decrement((string) $removed['partner'], $stage, (string) ($removed['title'] ?? ''));
                        break;
                    }
                }
            }
        }
        if ($kind === 'guest') {
            self::persist_tracker($kind, $tokenOrUid, $profile, $jobs);
        } else {
            global $wpdb;
            $wpdb->delete(self::jobs_table(), ['id' => (int) $id, 'user_id' => $uid]);
        }
        wp_send_json_success(self::state_payload($kind, $tokenOrUid, $profile, $jobs));
    }

    public static function ajax_prefs(): void {
        $uid = self::guard_any();
        if (!$uid) {
            wp_send_json_error(['message' => 'Log in free to turn on email reminders. Your tracker comes with you.'], 401);
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $reminders = isset($_POST['reminders']) ? (bool) (int) $_POST['reminders'] : null;
        $digest = isset($_POST['digest']) ? (bool) (int) $_POST['digest'] : null;
        // phpcs:enable
        [$kind, $tokenOrUid, $profile, $jobs] = self::load_tracker($uid);
        if ($reminders !== null) {
            $profile['reminders'] = $reminders;
        }
        if ($digest !== null) {
            $profile['digest'] = $digest;
        }
        self::save_profile($uid, $profile);
        wp_send_json_success(self::state_payload($kind, $tokenOrUid, $profile, $jobs));
    }

    public static function ajax_test_reminder(): void {
        $uid = self::guard_any();
        if (!$uid) {
            wp_send_json_error(['message' => 'Log in free to turn on email reminders.'], 401);
        }
        $user = get_userdata($uid);
        [$kind, $tokenOrUid, $profile, $jobs] = self::load_tracker($uid);
        if (empty($profile['unsubToken'])) {
            self::save_profile($uid, $profile);
            $profile = self::load_profile($uid);
        }
        $sent = $user ? \SVJT_Mail::test_reminder((string) $user->user_email, (string) $profile['unsubToken']) : false;
        if (!$sent) {
            wp_send_json_error(['message' => 'The test email could not be sent just now. Please try again in a moment.']);
        }
        $payload = self::state_payload($kind, $tokenOrUid, $profile, $jobs);
        $payload['notice'] = 'Test reminder sent to your account email.';
        wp_send_json_success($payload);
    }

    public static function ajax_delete_all(): void {
        $uid = self::guard_any();
        [$kind, $tokenOrUid, $profile, $jobs] = self::load_tracker($uid);
        if ($kind === 'guest') {
            delete_option('svjt_guest_' . $tokenOrUid);
            self::clear_guest_cookie();
            [$kind, $tokenOrUid, $profile, $jobs] = self::load_tracker(0);
            wp_send_json_success(self::state_payload($kind, $tokenOrUid, $profile, $jobs));
        }
        foreach ($jobs as $job) {
            if (!empty($job['partner'])) {
                \SVJT_Partner::decrement((string) $job['partner'], 'added', (string) ($job['title'] ?? ''));
            }
        }
        global $wpdb;
        $wpdb->delete(self::jobs_table(), ['user_id' => $uid]);
        $wpdb->delete(self::profiles_table(), ['user_id' => $uid]);
        wp_send_json_success(self::state_payload('student', $uid, self::blank_profile(), []));
    }

    /** Self-service account deletion (CA-19). Admins cannot self-delete here. */
    public static function ajax_delete_account(): void {
        $uid = self::guard_any();
        if (!$uid) {
            wp_send_json_error(['message' => 'Log in to manage your account.'], 401);
        }
        if (user_can($uid, 'manage_options')) {
            wp_send_json_error(['message' => 'Admin accounts cannot be deleted from here.']);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $confirm = isset($_POST['confirm']) ? sanitize_text_field(wp_unslash((string) $_POST['confirm'])) : '';
        if ($confirm !== 'DELETE') {
            wp_send_json_error(['message' => 'Type DELETE to confirm account deletion.']);
        }
        global $wpdb;
        $wpdb->delete(self::jobs_table(), ['user_id' => $uid]);
        $wpdb->delete(self::profiles_table(), ['user_id' => $uid]);
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($uid);
        wp_logout();
        wp_send_json_success(['deleted' => true, 'redirect' => home_url('/')]);
    }

    // ------------------------------------------------- export, unsubscribe

    public static function handle_export(): void {
        if (!is_user_logged_in()) {
            wp_safe_redirect(add_query_arg('svjt_notice', '1', wp_login_url(self::tool_url())));
            exit;
        }
        if (!isset($_REQUEST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_REQUEST['_wpnonce'])), NONCE)) {
            wp_die('Your session refreshed. Go back to your tracker, reload the page, and download again.', 'Skillzversity Job Tracker', ['response' => 403]);
        }
        $uid = get_current_user_id();
        $jobs = array_values(array_filter(self::load_jobs($uid), static fn($j) => in_array(($j['status'] ?? 'saved'), STATUSES, true)));
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="skillzversity-job-tracker.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['title', 'company', 'location', 'status', 'match_score', 'deadline', 'applied_at', 'url', 'notes', 'added_at']);
        foreach ($jobs as $job) {
            fputcsv($out, [
                (string) ($job['title'] ?? ''),
                (string) ($job['company'] ?? ''),
                (string) ($job['location'] ?? ''),
                (string) ($job['status'] ?? ''),
                isset($job['match']['score']) && $job['match']['score'] !== null ? (int) $job['match']['score'] : '',
                (string) ($job['deadline'] ?? ''),
                (string) ($job['appliedAt'] ?? ''),
                (string) ($job['url'] ?? ''),
                (string) ($job['notes'] ?? ''),
                (string) ($job['createdAt'] ?? ''),
            ]);
        }
        fclose($out);
        exit;
    }

    public static function handle_unsubscribe(): void {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- the unsub token is the credential, one-click mail standard.
        $token = isset($_REQUEST['token']) ? sanitize_text_field(wp_unslash((string) $_REQUEST['token'])) : '';
        // phpcs:enable
        $done = false;
        if (preg_match('/^[a-f0-9]{48}$/', $token)) {
            global $wpdb;
            $uid = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT user_id FROM ' . self::profiles_table() . ' WHERE unsub_token = %s',
                $token
            ));
            if ($uid > 0) {
                $profile = self::load_profile($uid);
                $profile['reminders'] = false;
                $profile['digest'] = false;
                self::save_profile($uid, $profile);
                \SVCA_Agent::pause_for_unsubscribe($uid);
                $done = true;
            }
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            status_header($done ? 200 : 400);
            echo $done ? 'Unsubscribed.' : 'That unsubscribe link was not recognised.';
            exit;
        }
        wp_die(
            $done
                ? 'You are unsubscribed. Job Tracker reminder and digest emails are now off, and your Career Agent is paused. You can turn them back on in your tracker any time.'
                : 'That unsubscribe link was not recognised. Open your tracker and use the reminder switches there.',
            'Skillzversity Job Tracker',
            ['response' => $done ? 200 : 400]
        );
    }

    // ------------------------------------------------------------ cron

    /**
     * Daily: deadline reminders (saved, deadline within 2 days),
     * follow-up reminders (applied 7 or more days, still Applied),
     * and the Monday weekly digest. Opt-in only, each reminder once.
     */
    public static function run_daily(): void {
        global $wpdb;
        $profiles = $wpdb->get_results(
            'SELECT user_id FROM ' . self::profiles_table() . ' WHERE reminders = 1 OR digest = 1 LIMIT 500',
            ARRAY_A
        );
        $today = current_time('Y-m-d');
        $inTwoDays = date('Y-m-d', strtotime('+2 days', current_time('timestamp')));
        $isMonday = (int) current_time('N') === 1;
        foreach ((array) $profiles as $row) {
            $uid = (int) $row['user_id'];
            $user = get_userdata($uid);
            if (!$user || !is_email((string) $user->user_email)) {
                continue;
            }
            $profile = self::load_profile($uid);
            $jobs = self::load_jobs($uid);
            $token = (string) ($profile['unsubToken'] ?? '');
            if ($token === '') {
                continue;
            }
            if (!empty($profile['reminders'])) {
                foreach ($jobs as $job) {
                    $sent = (array) ($job['remindersSent'] ?? []);
                    $changed = false;
                    if (($job['status'] ?? '') === 'saved'
                        && !empty($job['deadline'])
                        && (string) $job['deadline'] >= $today
                        && (string) $job['deadline'] <= $inTwoDays
                        && empty($sent['deadline'])
                    ) {
                        if (\SVJT_Mail::deadline_reminder((string) $user->user_email, $job, $token)) {
                            $job['remindersSent']['deadline'] = true;
                            $changed = true;
                        }
                    }
                    if (($job['status'] ?? '') === 'applied'
                        && !empty($job['followupAt'])
                        && (string) $job['followupAt'] <= $today
                        && empty($sent['followup'])
                    ) {
                        if (\SVJT_Mail::followup_reminder((string) $user->user_email, $job, $token)) {
                            $job['remindersSent']['followup'] = true;
                            $changed = true;
                        }
                    }
                    if ($changed) {
                        self::update_job_row($uid, $job);
                    }
                }
            }
            if ($isMonday && !empty($profile['digest']) && !empty($jobs)) {
                $lastDigest = (string) ($profile['lastDigestAt'] ?? '');
                if (substr($lastDigest, 0, 10) !== $today) {
                    if (\SVJT_Mail::weekly_digest((string) $user->user_email, self::weekly_report($jobs, $profile), $token)) {
                        $profile['lastDigestAt'] = current_time('mysql');
                        self::save_profile($uid, $profile);
                    }
                }
            }
        }
        self::cleanup_guest_storage();
    }
}

Plugin::boot();
