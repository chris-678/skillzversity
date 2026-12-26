<?php
/**
 * Plugin Name: SV Resume Builder
 * Description: Skillzversity AI Resume Builder — honest AI resume translation, ATS scoring and gap-to-course report. Guests can try it free, with or without an existing resume. Logged-in students: free and unlimited.
 * Version: 1.5.0
 * Author: Skillzversity
 * Text Domain: sv-resume-builder
 * Requires at least: 6.0
 * Requires PHP: 8.0
 *
 * @package Skillzversity\ResumeBuilder
 */
declare(strict_types=1);

namespace Skillzversity\ResumeBuilder;

if (!defined('ABSPATH')) {
    exit;
}

const VERSION = '1.5.0';
const NONCE = 'svrb_nonce';
const PAGE_SLUG = 'tools/resume-builder';
const GUEST_DAILY_LIMIT = 3;          // translations per guest IP per day (cost guard; Chris 2026-12-21)
const GUEST_GLOBAL_DAILY_LIMIT = 300; // site-wide guest safety cap per day
const GUEST_TTL = 7200;               // guest result kept 2 hours so login can claim it, then auto-deleted
const GUEST_COOKIE = 'svrb_guest_token';
const GUEST_COOKIE_LIST = 'svrb_guest_tokens';
const DEVICE_COOKIE = 'svrb_device';

require_once __DIR__ . '/includes/class-svrb-scoring.php';
require_once __DIR__ . '/includes/class-svrb-catalogue.php';
require_once __DIR__ . '/includes/class-svrb-ai.php';
require_once __DIR__ . '/includes/class-svrb-export.php';
require_once __DIR__ . '/includes/class-svrb-store.php';
require_once __DIR__ . '/includes/class-svrb-jobs.php';
require_once __DIR__ . '/includes/class-svrb-partner.php';
require_once __DIR__ . '/includes/class-svrb-ocr.php';

final class Plugin {

    public static function boot(): void {
        register_activation_hook(__FILE__, [\SVRB_Store::class, 'install']);
        add_action('init', [self::class, 'maybe_install'], 5);
        add_shortcode('sv_resume_builder', [self::class, 'shortcode']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
        add_action('template_redirect', [self::class, 'maybe_claim_guest']);
        add_action('wp_login', [self::class, 'claim_on_login'], 10, 2);
        add_action('user_register', [self::class, 'claim_on_register']);
        add_filter('sv_seo_title', [self::class, 'seo_title'], 20);
        add_filter('sv_seo_description', [self::class, 'seo_description'], 20);
        add_filter('sv_guard_security_headers', [self::class, 'security_headers'], 20);
        add_action('register_form', [self::class, 'claim_form_field']);
        add_action('login_form', [self::class, 'claim_form_field']);
        add_action('svrb_cleanup_guest_storage', [self::class, 'cleanup_guest_storage_cron']);
        add_action('init', [self::class, 'schedule_cleanup'], 20);
        add_action('wp_head', [self::class, 'og_image_dims'], 5);
        add_filter('login_message', [self::class, 'login_message']);
        add_filter('sv_dashboard_sections', [self::class, 'dashboard_section'], 40, 2);

        add_action('wp_ajax_svrb_bootstrap', [self::class, 'ajax_bootstrap']);
        add_action('wp_ajax_nopriv_svrb_bootstrap', [self::class, 'ajax_bootstrap']);
        add_action('wp_ajax_svrb_get_state', [self::class, 'ajax_get_state']);
        add_action('wp_ajax_svrb_translate', [self::class, 'ajax_translate']);
        add_action('wp_ajax_nopriv_svrb_translate', [self::class, 'ajax_translate']);
        add_action('wp_ajax_svrb_update', [self::class, 'ajax_update']);
        add_action('wp_ajax_nopriv_svrb_update', [self::class, 'ajax_update']);
        add_action('wp_ajax_svrb_delete', [self::class, 'ajax_delete']);
        add_action('wp_ajax_nopriv_svrb_delete', [self::class, 'ajax_delete']);
        add_action('wp_ajax_svrb_delete_all', [self::class, 'ajax_delete_all']);
        add_action('wp_ajax_nopriv_svrb_delete_all', [self::class, 'ajax_delete_all']);
        add_action('wp_ajax_nopriv_svrb_get_state', [self::class, 'ajax_get_state']);
        add_action('wp_ajax_svrb_jobs', [self::class, 'ajax_jobs']);
        add_action('wp_ajax_nopriv_svrb_jobs', [self::class, 'ajax_jobs']);
        add_action('wp_ajax_svrb_partner_event', [self::class, 'ajax_partner_event']);
        add_action('wp_ajax_nopriv_svrb_partner_event', [self::class, 'ajax_partner_event']);
        add_action('wp_ajax_svrb_ocr', [self::class, 'ajax_ocr']);
        add_action('wp_ajax_nopriv_svrb_ocr', [self::class, 'ajax_ocr']);
        \SVRB_Partner::register_admin();
        \SVRB_Jobs::register_cron(); // hourly MyJobMag accumulation poll
        add_action('admin_post_svrb_export', [self::class, 'handle_export']);
        add_action('admin_post_nopriv_svrb_export', [self::class, 'handle_export']); // guests: login prompt, never a file
    }

    public static function maybe_install(): void {
        if (get_option(\SVRB_Store::OPTION_DB) !== \SVRB_Store::DB_VERSION) {
            \SVRB_Store::install();
        }
    }

    public static function tool_url(): string {
        $page = get_page_by_path(PAGE_SLUG);
        return $page ? get_permalink($page) : home_url('/tools/resume-builder/');
    }

    private static function is_tool_page(): bool {
        if (!is_page()) {
            return false;
        }
        $page = get_page_by_path(PAGE_SLUG);
        return $page && (int) get_queried_object_id() === (int) $page->ID;
    }

    // ------------------------------------------------------- guest access
    // Chris (2026-12-21): no login wall to try the tool — guests upload and
    // view the full outcome; DOWNLOAD (PDF/DOCX/copy) requires a free
    // account. Guest results live in a 2-hour transient and are claimed
    // into the account at login/registration, then deleted. Logged-in
    // students stay free and unlimited (svrb_limit_enabled stays off).

    private static function guest_ip(): string {
        foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
            $raw = (string) ($_SERVER[$key] ?? '');
            if ($raw === '') {
                continue;
            }
            $candidate = trim(explode(',', $raw)[0]);
            if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                return $candidate;
            }
        }
        return 'unknown';
    }

    /** Daily counter keys. Raw IPs/devices/fingerprints are never stored,
     * only salted hashes. Options (not transients) so an object-cache
     * flush cannot reset limits or lose a guest result in its window. */
    private static function counter_key(string $kind, string $identity): string {
        return 'svrb_gday_' . current_time('Ymd') . '_' . $kind . '_' . hash('sha256', $identity . '|' . wp_salt());
    }

    private static function guest_counter_key(): string {
        return self::counter_key('ip', self::guest_ip());
    }

    private static function guest_global_key(): string {
        return 'svrb_gday_' . current_time('Ymd') . '_global';
    }

    /** Device identity: client token (localStorage) or device cookie. */
    private static function guest_device(): string {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- identity token, nonce checked by callers.
        $device = isset($_POST['guestDevice']) ? sanitize_text_field(wp_unslash((string) $_POST['guestDevice'])) : '';
        if (!preg_match('/^[a-f0-9]{32}$/', $device) && isset($_COOKIE[DEVICE_COOKIE])) {
            $device = sanitize_text_field(wp_unslash((string) $_COOKIE[DEVICE_COOKIE]));
        }
        // phpcs:enable
        return preg_match('/^[a-f0-9]{32}$/', $device) ? $device : '';
    }

    /** Coarse browser fingerprint, hashed server-side, never stored raw. */
    private static function guest_fingerprint(): string {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- identity signal, nonce checked by callers.
        $fp = isset($_POST['guestFp']) ? sanitize_text_field(wp_unslash((string) $_POST['guestFp'])) : '';
        // phpcs:enable
        if ($fp === '' || strlen($fp) > 200) {
            return '';
        }
        return hash('sha256', $fp . '|' . (string) ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' . wp_salt());
    }

    private static function set_device_cookie(string $device): void {
        if (headers_sent() || !preg_match('/^[a-f0-9]{32}$/', $device)) {
            return;
        }
        setcookie(DEVICE_COOKIE, $device, [
            'expires' => time() + 30 * DAY_IN_SECONDS,
            'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** Counter value straight from the DB (cache-proof). */
    private static function counter_value(string $key): int {
        global $wpdb;
        $value = $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            $key
        ));
        return $value === null ? 0 : (int) $value;
    }

    /** Atomic increment; returns the new value. Parallel requests
     * cannot both slip under a limit: the excess caller refunds. */
    private static function counter_increment(string $key): int {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')
             ON DUPLICATE KEY UPDATE option_value = option_value + 1",
            $key
        ));
        wp_cache_delete($key, 'options');
        return self::counter_value($key);
    }

    private static function counter_decrement(string $key): void {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = GREATEST(option_value - 1, 0) WHERE option_name = %s",
            $key
        ));
        wp_cache_delete($key, 'options');
    }

    /**
     * Guest identity buckets with their daily limits. IP and device
     * each allow the guest limit; the shared-machine fingerprint
     * bucket allows double, so a counsellor centre PC is not blocked
     * while IP rotation plus cookie clearing still hits a ceiling.
     * @return array<int,array{key:string,limit:int}>
     */
    private static function guest_buckets(): array {
        $limit = (int) apply_filters('svrb_guest_daily_limit', GUEST_DAILY_LIMIT);
        $buckets = [['key' => self::guest_counter_key(), 'limit' => $limit]];
        $device = self::guest_device();
        if ($device !== '') {
            $buckets[] = ['key' => self::counter_key('dev', $device), 'limit' => $limit];
        }
        $fp = self::guest_fingerprint();
        if ($fp !== '') {
            $buckets[] = ['key' => self::counter_key('fp', $fp), 'limit' => $limit * 2];
        }
        return $buckets;
    }

    public static function guest_usage(): array {
        $limit = (int) apply_filters('svrb_guest_daily_limit', GUEST_DAILY_LIMIT);
        $used = 0;
        foreach (self::guest_buckets() as $bucket) {
            // Report usage against the standard limit, scaled for the
            // double-size fingerprint bucket.
            $scaled = (int) ceil(self::counter_value($bucket['key']) * $limit / max(1, $bucket['limit']));
            $used = max($used, $scaled);
        }
        return ['used' => min($used, $limit), 'limit' => $limit, 'remaining' => max(0, $limit - $used)];
    }

    /** Returns true when a guest translation may proceed (and counts it atomically). */
    private static function guest_consume(): bool {
        $globalLimit = (int) apply_filters('svrb_guest_global_daily_limit', GUEST_GLOBAL_DAILY_LIMIT);
        $counted = [];
        foreach (self::guest_buckets() as $bucket) {
            $value = self::counter_increment($bucket['key']);
            $counted[] = $bucket['key'];
            if ($value > $bucket['limit']) {
                foreach ($counted as $key) {
                    self::counter_decrement($key);
                }
                return false;
            }
        }
        if (self::counter_increment(self::guest_global_key()) > $globalLimit) {
            self::counter_decrement(self::guest_global_key());
            foreach ($counted as $key) {
                self::counter_decrement($key);
            }
            return false;
        }
        self::cleanup_guest_storage();
        return true;
    }

    private static function guest_refund(): void {
        foreach (self::guest_buckets() as $bucket) {
            self::counter_decrement($bucket['key']);
        }
        self::counter_decrement(self::guest_global_key());
    }

    public static function schedule_cleanup(): void {
        if (!wp_next_scheduled('svrb_cleanup_guest_storage')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'svrb_cleanup_guest_storage');
        }
    }

    public static function cleanup_guest_storage_cron(): void {
        self::cleanup_guest_storage();
    }

    /** Delete expired guest results and stale daily counters. */
    private static function cleanup_guest_storage(): void {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options}
             WHERE option_name LIKE 'svrb_guest_%' OR option_name LIKE 'svrb_gday_%'
                OR option_name LIKE 'svrb_oday_%' OR option_name LIKE 'svrb_pev_%'
                OR option_name LIKE 'svrb_pstart_%' LIMIT 500",
            ARRAY_A
        );
        $today = current_time('Ymd');
        foreach ((array) $rows as $row) {
            $name = (string) $row['option_name'];
            if (!str_starts_with($name, 'svrb_guest_')) {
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
        // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.NonceVerification.Recommended -- token is the credential; nonce checked by callers where applicable.
        $token = isset($_POST['guestToken']) ? sanitize_text_field(wp_unslash((string) $_POST['guestToken'])) : '';
        if ($token === '' && isset($_POST['svrb_claim'])) {
            $token = sanitize_text_field(wp_unslash((string) $_POST['svrb_claim']));
        }
        if ($token === '' && isset($_GET['svrb_claim'])) {
            $token = sanitize_text_field(wp_unslash((string) $_GET['svrb_claim']));
        }
        if ($token === '' && isset($_COOKIE[GUEST_COOKIE])) {
            $token = sanitize_text_field(wp_unslash((string) $_COOKIE[GUEST_COOKIE]));
        }
        // phpcs:enable
        return preg_match('/^[a-f0-9]{32}$/', $token) ? $token : '';
    }

    /** All claimable guest tokens carried by this browser (latest first). */
    private static function guest_tokens_from_request(): array {
        $tokens = [];
        $primary = self::guest_token_from_request();
        if ($primary !== '') {
            $tokens[] = $primary;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- tokens are credentials.
        $list = isset($_COOKIE[GUEST_COOKIE_LIST]) ? sanitize_text_field(wp_unslash((string) $_COOKIE[GUEST_COOKIE_LIST])) : '';
        foreach (explode(',', $list) as $token) {
            $token = trim($token);
            if (preg_match('/^[a-f0-9]{32}$/', $token) && !in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        }
        return array_slice($tokens, 0, 3);
    }

    private static function guest_data(string $token): ?array {
        if ($token === '') {
            return null;
        }
        $data = get_option('svrb_guest_' . $token, null);
        if (!is_array($data) || !isset($data['stored'])) {
            return null;
        }
        if ((int) ($data['expiresAt'] ?? 0) < time()) {
            delete_option('svrb_guest_' . $token);
            return null;
        }
        return $data;
    }

    private static function guest_row(array $data): array {
        return [
            'id' => 0,
            'title' => (string) $data['title'],
            'original_text' => (string) $data['original'],
            'job_description' => (string) $data['job'],
            'result_json' => wp_json_encode($data['stored']),
            'created_at' => (string) $data['createdAt'],
            'updated_at' => (string) $data['updatedAt'],
        ];
    }

    private static function set_guest_cookie(string $token): void {
        if (headers_sent()) {
            return;
        }
        $existing = [];
        if (isset($_COOKIE[GUEST_COOKIE_LIST])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- own cookie.
            $existing = array_filter(array_map('trim', explode(',', sanitize_text_field(wp_unslash((string) $_COOKIE[GUEST_COOKIE_LIST])))));
        }
        $list = array_slice(array_values(array_unique(array_merge([$token], $existing))), 0, 3);
        setcookie(GUEST_COOKIE_LIST, implode(',', $list), [
            'expires' => time() + GUEST_TTL,
            'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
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
        setcookie(GUEST_COOKIE_LIST, '', [
            'expires' => time() - HOUR_IN_SECONDS,
            'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        setcookie(GUEST_COOKIE, '', [
            'expires' => time() - HOUR_IN_SECONDS,
            'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /** Move a guest result into the user's saved versions; deletes the guest record. */
    public static function claim_guest_result(int $uid, string $token): int {
        $data = self::guest_data($token);
        if (!$uid || $data === null) {
            return 0;
        }
        $derived = \SVRB_Scoring::derive((string) $data['original'], (array) $data['stored']['resume'], (array) ($data['stored']['keywords'] ?? []));
        $id = \SVRB_Store::insert($uid, (string) $data['title'], (string) $data['original'], (string) $data['job'], (array) $data['stored'], $derived['scoreBefore'], $derived['scoreAfter']);
        \SVRB_Store::increment_usage($uid);
        delete_option('svrb_guest_' . $token);
        self::clear_guest_cookie();
        return $id;
    }

    public static function claim_on_login($userLogin, $user): void {
        if ($user instanceof \WP_User) {
            foreach (self::guest_tokens_from_request() as $token) {
                self::claim_guest_result((int) $user->ID, $token);
            }
        }
    }

    public static function claim_on_register($uid): void {
        foreach (self::guest_tokens_from_request() as $token) {
            self::claim_guest_result((int) $uid, $token);
        }
    }

    /** Carry the claim token through register/login forms, so verifying
     * email in another app or browser does not lose the guest result. */
    public static function claim_form_field(): void {
        $token = self::guest_token_from_request();
        if ($token === '') {
            // The token may ride inside redirect_to.
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only carry-through.
            $redirect = isset($_REQUEST['redirect_to']) ? sanitize_text_field(wp_unslash((string) $_REQUEST['redirect_to'])) : '';
            if ($redirect !== '' && preg_match('/[?&]svrb_claim=([a-f0-9]{32})/', $redirect, $m)) {
                $token = $m[1];
            }
        }
        if ($token !== '') {
            echo '<input type="hidden" name="svrb_claim" value="' . esc_attr($token) . '" />';
        }
    }

    /** Tool page: claim any pending guest result for a signed-in visitor. */
    public static function maybe_claim_guest(): void {
        if (!self::is_tool_page() || !is_user_logged_in()) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- claim token is a random credential; result is deleted on claim.
        $param = isset($_GET['svrb_claim']) ? sanitize_text_field(wp_unslash((string) $_GET['svrb_claim'])) : '';
        foreach (self::guest_tokens_from_request() as $token) {
            self::claim_guest_result(get_current_user_id(), $token);
        }
        if ($param !== '') {
            wp_safe_redirect(self::tool_url());
            exit;
        }
    }

    /** Branded share/search title for the tool page (sv-seo filter). */
    public static function seo_title(string $built): string {
        return self::is_tool_page() ? 'AI Resume Builder — Free, Honest ATS Score | Skillzversity Career Tools' : $built;
    }

    /** Meta/OG description for the tool page; never advertises the download gate. */
    public static function seo_description(string $built): string {
        if (!self::is_tool_page()) {
            return $built;
        }
        return 'AI Resume Builder: turn your CV into a global resume with an honest ATS score, a gap report linked to courses, and real jobs that fit you. Free to try, no account needed.';
    }

    /** Voice answers need microphone on this page only; the site-wide
     * header (sv-guard) denies it everywhere by default. */
    public static function security_headers(array $headers): array {
        if (self::is_tool_page()) {
            $headers['Permissions-Policy'] = 'camera=(), microphone=(self), geolocation=()';
        }
        return $headers;
    }

    /** og:image dimensions so share platforms render the large card immediately. */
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
        if (isset($_GET['svrb_notice'])) {
            $message .= '<p class="message">Log in (free) to download your resume — the result you just made will be waiting in your account, and you will come straight back to the tool.</p>';
        }
        return $message;
    }

    public static function dashboard_section(string $html, int $userId): string {
        $url = esc_url(self::tool_url());
        $html .= '<section class="svrb-dash-card" style="background:#fff;border:2px solid #e3e9f4;border-radius:16px;padding:20px;margin:18px 0">'
            . '<h3 style="margin:0 0 6px;color:#0a1f44">📄 AI Resume Builder — free for students</h3>'
            . '<p style="margin:0 0 12px;color:#4a5a75;line-height:1.5">Translate your CV into the language employers hire in: matched to a real job description, honest ATS score, and a gap report linked to the exact course that closes each gap. Nothing invented — ever.</p>'
            . '<a href="' . $url . '" style="display:inline-block;background:#ff7a00;color:#fff;font-weight:700;padding:11px 20px;border-radius:10px;text-decoration:none">Build my resume →</a>'
            . '</section>';
        return $html;
    }

    public static function enqueue(): void {
        if (!self::is_tool_page()) {
            return;
        }
        $base = plugin_dir_url(__FILE__);
        wp_enqueue_style('svrb', $base . 'assets/svrb.css', [], VERSION);
        wp_enqueue_script('svrb-pdfjs', $base . 'assets/lib/pdf.min.js', [], '3.11.174', true);
        wp_enqueue_script('svrb-jszip', $base . 'assets/lib/jszip.min.js', [], '3.10.1', true);
        wp_enqueue_script('svrb', $base . 'assets/svrb.js', ['svrb-pdfjs', 'svrb-jszip'], VERSION, true);
        wp_enqueue_style('svrb-noresume', $base . 'assets/svrb-noresume.css', ['svrb'], VERSION);
        wp_enqueue_script('svrb-noresume', $base . 'assets/svrb-noresume.js', ['svrb'], VERSION, true);
        wp_localize_script('svrb', 'SVRB', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'exportUrl' => admin_url('admin-post.php'),
            'nonce' => wp_create_nonce(NONCE),
            'pdfWorker' => $base . 'assets/lib/pdf.worker.min.js',
            'catalogueUrl' => \SVRB_Catalogue::CATALOGUE_URL,
            'isGuest' => !is_user_logged_in(),
            'loginUrl' => add_query_arg('svrb_notice', '1', wp_login_url(self::tool_url())),
            'registerUrl' => add_query_arg('redirect_to', self::tool_url(), wp_registration_url()),
            'guestDailyLimit' => (int) apply_filters('svrb_guest_daily_limit', GUEST_DAILY_LIMIT),
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public partner tag, aggregate stats only.
            'partner' => isset($_GET['partner']) ? \SVRB_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_GET['partner']))) : '',
            'partnerToken' => isset($_GET['partner']) ? \SVRB_Partner::issue_token(sanitize_text_field(wp_unslash((string) $_GET['partner']))) : '',
        ]);
    }

    public static function shortcode(): string {
        $guest = !is_user_logged_in();
        ob_start();
        ?>
        <div class="svrb-app" id="svrb-app">
          <header class="svrb-hero">
            <p class="svrb-eyebrow"><a href="<?php echo esc_url(home_url('/career-tools/')); ?>">Skillzversity Career Tools</a></p>
            <h2 class="svrb-hero-title">Your experience, translated into the language employers hire in.</h2>
            <p class="svrb-sub">Have a resume? We translate it into the language employers hire in. No resume yet? Answer simple questions and we build one with you. Either way you get an honest ATS score and a gap report linked to the exact course that closes each gap. Nothing invented — ever.</p>
            <?php if ($guest) : ?><p class="svrb-free-pill">Free to try — no account needed</p><?php else : ?><p class="svrb-free-pill">Free for Skillzversity students — unlimited translations</p><?php endif; ?>
          </header>

          <div class="svrb-doors" role="group" aria-label="Choose how to start">
            <button type="button" class="svrb-door svrb-door-active" id="svrb-door-have" aria-pressed="true">
              <span class="svrb-door-title">I have a resume</span>
              <span class="svrb-door-sub">Upload or paste it. We translate it and score it against the job you want.</span>
            </button>
            <button type="button" class="svrb-door" id="svrb-door-none" aria-pressed="false">
              <span class="svrb-door-title">I don't have a resume</span>
              <span class="svrb-door-sub">No resume? Build one free in about 10 minutes by answering simple questions.</span>
            </button>
          </div>
          <p class="svrb-door-tools">
            <button type="button" class="svrb-link" id="svrb-large-text" aria-pressed="false">Larger text</button>
          </p>

          <section id="svrb-noresume" hidden aria-label="Build a resume from scratch"></section>

          <div class="svrb-grid" id="svrb-door1">
            <section class="svrb-col svrb-inputs" aria-label="Your resume and job">

              <div class="svrb-card">
                <h2>Step 1 — Your resume</h2>
                <div class="svrb-drop" id="svrb-drop" tabindex="0" role="button" aria-label="Upload PDF or DOCX">
                  <p><strong>Upload PDF or DOCX</strong> — or paste below</p>
                  <p class="svrb-drop-note" id="svrb-drop-note">Click or drag your file here. It is read on this device only.</p>
                  <input type="file" id="svrb-file" accept=".pdf,.docx,.txt" hidden>
                </div>
                <label class="svrb-label" for="svrb-resume">Resume text</label>
                <textarea id="svrb-resume" rows="9" placeholder="Paste your resume text here…"></textarea>
                <p class="svrb-meta"><span id="svrb-resume-count">Nothing added yet</span> · <button type="button" class="svrb-link" id="svrb-example">Load an example to see it work</button></p>
              </div>

              <div class="svrb-card">
                <h2>Step 2 — The job you want <span class="svrb-optional">(optional)</span></h2>
                <label class="svrb-label" for="svrb-job">Job description</label>
                <textarea id="svrb-job" rows="7" placeholder="Paste the job posting here to get an ATS score and gap report. Leave blank for format translation and stronger bullets only."></textarea>
                <p class="svrb-meta">Leave blank and you still get the format translation and stronger bullets.</p>
                <button type="button" class="svrb-btn svrb-btn-primary svrb-cta" id="svrb-translate">Translate my resume</button>
                <?php if ($guest) : ?><p class="svrb-meta">Free to try — ATS score, gap report and jobs included.</p><?php else : ?><p class="svrb-meta">Free for Skillzversity students. ATS score and gap report included.</p><?php endif; ?>
                <div class="svrb-alert" id="svrb-error" role="alert" hidden></div>
                <div class="svrb-notice" id="svrb-notice" role="status" hidden></div>
              </div>

              <?php if (!$guest) : ?><div class="svrb-card" id="svrb-saved-card" hidden>
                <h2>Your saved versions</h2>
                <div id="svrb-saved"></div>
                <div class="svrb-delete-all">
                  <button type="button" class="svrb-btn svrb-btn-danger-ghost" id="svrb-delete-all">Delete all my data</button>
                  <div id="svrb-delete-all-confirm" hidden>
                    <p id="svrb-delete-all-text"></p>
                    <button type="button" class="svrb-btn svrb-btn-danger" id="svrb-delete-all-yes">Yes, delete all my data</button>
                    <button type="button" class="svrb-btn" id="svrb-delete-all-no">Keep my versions</button>
                  </div>
                </div>
              </div><?php endif; ?>
            </section>

            <section class="svrb-col svrb-result" aria-label="Your translated resume">
              <div class="svrb-card svrb-loading" id="svrb-loading"><p>Loading your builder…</p></div>
              <div class="svrb-card" id="svrb-empty" hidden>
                <h2>What you get</h2>
                <ul class="svrb-features">
                  <li><strong>Any CV in</strong> — PDF, DOCX or paste; old-style CVs welcome.</li>
                  <li><strong>Matched to the job</strong> — rewritten around the posting's real priorities.</li>
                  <li><strong>Bullets that prove</strong> — duties become achievements, using only your numbers.</li>
                  <li><strong>Honest ATS score</strong> — before and after, computed from the actual text.</li>
                  <li><strong>Gap → course</strong> — every missing skill links to the exact Skillzversity course.</li>
                  <li><strong>ATS-safe export</strong> — clean PDF, DOCX and plain text.</li>
                  <li><strong>Jobs that fit you</strong> — real live listings matched to the field and level your resume proves today.</li>
                </ul>
                <p class="svrb-honesty">Our honesty rule: experience, skills and numbers are never invented. If your resume doesn't show it, we flag it as a gap — we don't fake it.</p>
              </div>
              <div id="svrb-output" hidden></div>
            </section>
          </div>

          <footer class="svrb-foot">
            <p>Skillzversity · Learn the skills the future pays for.</p>
            <p class="svrb-roadmap">More Career Tools: <a href="<?php echo esc_url(home_url('/tools/interview-practice/')); ?>">AI Interview Practice Studio</a> · <a href="<?php echo esc_url(home_url('/tools/job-tracker/')); ?>">AI Job Match and Tracker</a> · <a href="<?php echo esc_url(home_url('/tools/career-agent/')); ?>">AI Career Agent</a></p>
          </footer>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    // ------------------------------------------------------------- AJAX

    private static function guard(): int {
        check_ajax_referer(NONCE, 'nonce');
        $uid = get_current_user_id();
        if (!$uid) {
            wp_send_json_error(['message' => 'Please log in to use this part of the AI Resume Builder.'], 401);
        }
        return $uid;
    }

    /** Nonce-only guard for guest-allowed endpoints; returns uid (0 = guest). */
    private static function guard_any(): int {
        check_ajax_referer(NONCE, 'nonce');
        return get_current_user_id();
    }

    /**
     * Issues a fresh session nonce + initial state. Page-embedded nonces can
     * go stale behind caches (the links hub uses the same pattern), so the
     * client bootstraps its nonce from here; mutations still require it.
     */
    public static function ajax_bootstrap(): void {
        $uid = get_current_user_id();
        $device = self::guest_device();
        if ($device === '') {
            $device = bin2hex(random_bytes(16));
        }
        self::set_device_cookie($device);
        if ($uid) {
            // Claim pending guest results even if the page came from cache.
            foreach (self::guest_tokens_from_request() as $token) {
                self::claim_guest_result($uid, $token);
            }
            $translations = [];
            foreach (\SVRB_Store::list_for_user($uid) as $row) {
                $presented = \SVRB_Store::present($row);
                if ($presented !== null) {
                    $translations[] = $presented;
                }
            }
            wp_send_json_success([
                'nonce' => wp_create_nonce(NONCE),
                'guestDevice' => $device,
                'isGuest' => false,
                'usage' => \SVRB_Store::usage($uid),
                'translations' => $translations,
            ]);
        }
        $token = self::guest_token_from_request();
        $data = self::guest_data($token);
        $presented = $data !== null ? \SVRB_Store::present(self::guest_row($data)) : null;
        wp_send_json_success([
            'nonce' => wp_create_nonce(NONCE),
            'guestDevice' => $device,
            'isGuest' => true,
            'guest' => self::guest_usage(),
            'guestToken' => $presented !== null ? $token : '',
            'translations' => $presented !== null ? [$presented] : [],
        ]);
    }

    public static function ajax_get_state(): void {
        $uid = self::guard_any();
        if (!$uid) {
            $token = self::guest_token_from_request();
            $data = self::guest_data($token);
            $presented = $data !== null ? \SVRB_Store::present(self::guest_row($data)) : null;
            wp_send_json_success([
                'isGuest' => true,
                'guest' => self::guest_usage(),
                'translations' => $presented !== null ? [$presented] : [],
            ]);
        }
        $translations = [];
        foreach (\SVRB_Store::list_for_user($uid) as $row) {
            $presented = \SVRB_Store::present($row);
            if ($presented !== null) {
                $translations[] = $presented;
            }
        }
        wp_send_json_success([
            'usage' => \SVRB_Store::usage($uid),
            'translations' => $translations,
        ]);
    }

    public static function ajax_translate(): void {
        $uid = self::guard_any();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
        $resumeText = isset($_POST['resumeText']) ? sanitize_textarea_field(wp_unslash((string) $_POST['resumeText'])) : '';
        $jobDescription = isset($_POST['jobDescription']) ? sanitize_textarea_field(wp_unslash((string) $_POST['jobDescription'])) : '';
        // phpcs:enable
        $resumeTruncated = mb_strlen($resumeText) > 24000;
        $jobTruncated = mb_strlen($jobDescription) > 16000;
        $resumeText = mb_substr($resumeText, 0, 24000);
        $jobDescription = mb_substr($jobDescription, 0, 16000);
        if (mb_strlen(trim($resumeText)) < 120) {
            wp_send_json_error(['message' => 'Your resume text is too short to translate. Paste your full resume (at least a few lines of experience).']);
        }
        // Nonsense guard: repeated-word filler must not burn a guest
        // generation or AI cost.
        $words = preg_split('/\s+/', strtolower(trim($resumeText))) ?: [];
        if (count($words) > 200) {
            $unique = count(array_unique($words));
            if ($unique < 25 || $unique / count($words) < 0.02) {
                wp_send_json_error(['message' => 'That text does not look like a resume yet. Paste your real resume text, with your jobs, duties and skills, then try again.']);
            }
        }
        if ($uid && \SVRB_Store::at_limit($uid)) {
            wp_send_json_success(['status' => 'free_limit', 'usage' => \SVRB_Store::usage($uid), 'translation' => null]);
        }
        if (!$uid && !self::guest_consume()) {
            wp_send_json_success([
                'status' => 'guest_limit',
                'guest' => self::guest_usage(),
                'translation' => null,
                'message' => 'You have used your ' . (int) apply_filters('svrb_guest_daily_limit', GUEST_DAILY_LIMIT) . ' free guest translations for today. Create a free account for unlimited translations and downloads.',
            ]);
        }
        $result = \SVRB_AI::translate($resumeText, $jobDescription, $uid);
        if (is_wp_error($result)) {
            if (!$uid) {
                self::guest_refund();
            }
            wp_send_json_error(['message' => $result->get_error_message()]);
        }
        $derived = \SVRB_Scoring::derive($resumeText, $result['resume'], $result['keywords']);
        $title = $result['jobTitle'] !== '' ? $result['jobTitle'] : (($result['resume']['headline'] ?? '') !== '' ? $result['resume']['headline'] : 'Translated resume');
        if ($resumeTruncated) {
            $result['warnings'][] = 'Your resume was longer than 24,000 characters, so only the first part was translated. Shorten it and translate again if your education or recent jobs were at the end.';
        }
        if ($jobTruncated) {
            $result['warnings'][] = 'That job description was longer than 16,000 characters, so only the first part was scored against.';
        }
        $stored = [
            'resume' => $result['resume'],
            'jobTitle' => $result['jobTitle'],
            'keywords' => $result['keywords'],
            'bulletUpgrades' => $result['bulletUpgrades'],
            'formatNotes' => $result['formatNotes'],
            'warnings' => $result['warnings'],
        ];
        $jobStored = strlen(trim($jobDescription)) >= 80 ? $jobDescription : '';
        // Partner "finished" is recorded here, from a real completed
        // translation, with the server-computed score. Never client-asserted.
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $partnerCode = isset($_POST['partner']) ? \SVRB_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_POST['partner']))) : '';
        $partnerRole = isset($_POST['partnerRole']) ? sanitize_text_field(wp_unslash((string) $_POST['partnerRole'])) : '';
        // phpcs:enable
        if ($partnerCode !== '') {
            \SVRB_Partner::record_server($partnerCode, 'finished', $partnerRole !== '' ? $partnerRole : (string) $result['jobTitle'], $derived['scoreAfter']);
        }
        if (!$uid) {
            // Guest: short-lived server record only, claimed into an account at
            // login or auto-deleted after GUEST_TTL. Never in the DB tables.
            $token = bin2hex(random_bytes(16));
            $now = current_time('mysql');
            $data = [
                'title' => $title,
                'original' => $resumeText,
                'job' => $jobStored,
                'stored' => $stored,
                'createdAt' => $now,
                'updatedAt' => $now,
                'expiresAt' => time() + GUEST_TTL,
            ];
            update_option('svrb_guest_' . $token, $data, false);
            self::set_guest_cookie($token);
            wp_send_json_success([
                'status' => 'ok',
                'isGuest' => true,
                'guest' => self::guest_usage(),
                'guestToken' => $token,
                'translation' => \SVRB_Store::present(self::guest_row($data)),
            ]);
        }
        $id = \SVRB_Store::insert($uid, $title, $resumeText, $jobStored, $stored, $derived['scoreBefore'], $derived['scoreAfter']);
        \SVRB_Store::increment_usage($uid);
        $row = \SVRB_Store::get($id, $uid);
        wp_send_json_success([
            'status' => 'ok',
            'usage' => \SVRB_Store::usage($uid),
            'translation' => $row ? \SVRB_Store::present($row) : null,
        ]);
    }

    public static function ajax_update(): void {
        $uid = self::guard_any();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $resumeJson = isset($_POST['resume']) ? wp_unslash((string) $_POST['resume']) : '';
        // phpcs:enable
        $guestToken = '';
        $guestData = null;
        if (!$uid) {
            $guestToken = self::guest_token_from_request();
            $guestData = self::guest_data($guestToken);
            if ($guestData === null) {
                wp_send_json_error(['message' => 'Your guest result has expired. Translate again, or log in to keep your versions.']);
            }
            $row = self::guest_row($guestData);
        } else {
            $row = \SVRB_Store::get($id, $uid);
            if (!$row) {
                wp_send_json_error(['message' => 'That version was not found.']);
            }
        }
        $resumeData = json_decode($resumeJson, true);
        if (!is_array($resumeData)) {
            wp_send_json_error(['message' => 'Could not read your edits.']);
        }
        // Edits keep education/projects from the stored version (not in-form editable in v1).
        $stored = json_decode((string) $row['result_json'], true);
        $storedResume = \SVRB_AI::sanitize_resume((array) ($stored['resume'] ?? []));
        $resume = \SVRB_AI::sanitize_resume($resumeData);
        $resume['education'] = $storedResume['education'];
        $resume['projects'] = $storedResume['projects'];
        $stored['resume'] = $resume;
        $derived = \SVRB_Scoring::derive((string) $row['original_text'], $resume, (array) ($stored['keywords'] ?? []));
        if (!$uid && $guestData !== null) {
            $guestData['stored'] = $stored;
            $guestData['updatedAt'] = current_time('mysql');
            update_option('svrb_guest_' . $guestToken, $guestData, false);
            wp_send_json_success(['translation' => \SVRB_Store::present(self::guest_row($guestData)), 'guestToken' => $guestToken]);
        }
        \SVRB_Store::update_result($id, $uid, $stored, $derived['scoreBefore'], $derived['scoreAfter']);
        $fresh = \SVRB_Store::get($id, $uid);
        wp_send_json_success(['translation' => $fresh ? \SVRB_Store::present($fresh) : null]);
    }

    public static function ajax_delete(): void {
        $uid = self::guard_any();
        if (!$uid) {
            // Guests can delete their own result now, not only by expiry.
            $token = self::guest_token_from_request();
            if ($token === '' || self::guest_data($token) === null) {
                wp_send_json_error(['message' => 'That guest result was not found. It may already be deleted.']);
            }
            delete_option('svrb_guest_' . $token);
            self::clear_guest_cookie();
            wp_send_json_success(['ok' => true, 'isGuest' => true]);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        \SVRB_Store::delete($id, $uid);
        wp_send_json_success(['ok' => true, 'usage' => \SVRB_Store::usage($uid)]);
    }

    /** "Jobs that fit you" for one saved translation (owner-scoped). */
    public static function ajax_jobs(): void {
        $uid = self::guard_any();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        if (!$uid) {
            $guestData = self::guest_data(self::guest_token_from_request());
            if ($guestData === null) {
                wp_send_json_error(['message' => 'Your guest result has expired. Translate again to see jobs that fit you.']);
            }
            $row = self::guest_row($guestData);
        } else {
            $row = \SVRB_Store::get($id, $uid);
            if (!$row) {
                wp_send_json_error(['message' => 'That version was not found.']);
            }
        }
        $presented = \SVRB_Store::present($row);
        if ($presented === null) {
            wp_send_json_error(['message' => 'That version could not be read.']);
        }
        wp_send_json_success(\SVRB_Jobs::for_translation($row, $presented));
    }

    public static function ajax_delete_all(): void {
        $uid = self::guard_any();
        if (!$uid) {
            $deleted = 0;
            foreach (self::guest_tokens_from_request() as $token) {
                if (self::guest_data($token) !== null) {
                    delete_option('svrb_guest_' . $token);
                    $deleted++;
                }
            }
            self::clear_guest_cookie();
            wp_send_json_success(['ok' => true, 'deleted' => $deleted, 'isGuest' => true]);
        }
        $deleted = \SVRB_Store::delete_all($uid);
        wp_send_json_success(['ok' => true, 'deleted' => $deleted, 'usage' => \SVRB_Store::usage($uid)]);
    }

    // ------------------------------------------- partner mode + photo OCR

    /** Aggregate-only partner counters. No individual data is accepted or stored. */
    public static function ajax_partner_event(): void {
        self::guard_any();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $code = isset($_POST['partner']) ? \SVRB_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_POST['partner']))) : '';
        $event = isset($_POST['event']) ? sanitize_key((string) $_POST['event']) : '';
        $token = isset($_POST['partnerToken']) ? sanitize_text_field(wp_unslash((string) $_POST['partnerToken'])) : '';
        // phpcs:enable
        // Only "started" is client-reported, and only with the signed
        // token issued on the partner-tagged page load. Finished and
        // downloaded are recorded server-side from real completions.
        wp_send_json_success(['recorded' => \SVRB_Partner::record($code, $event, '', null, $token)]);
    }

    /** Photo of a paper resume -> text for user review. Image is never stored. */
    public static function ajax_ocr(): void {
        $uid = self::guard_any();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $image = isset($_POST['image']) ? (string) wp_unslash((string) $_POST['image']) : '';
        $mime = isset($_POST['mime']) ? sanitize_text_field(wp_unslash((string) $_POST['mime'])) : '';
        // phpcs:enable
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            wp_send_json_error(['message' => 'Please choose a JPG, PNG or WebP photo of your resume.']);
        }
        if ($image === '' || strlen($image) > 5600000) {
            wp_send_json_error(['message' => 'That photo is too large. Please choose a smaller photo.']);
        }
        $binary = base64_decode($image, true);
        if ($binary === false || strlen($binary) < 1000 || strlen($binary) > 4200000) {
            wp_send_json_error(['message' => 'That photo could not be read. Please try another photo, or paste your resume text.']);
        }
        $info = @getimagesizefromstring($binary);
        if ($info === false || !in_array($info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
            wp_send_json_error(['message' => 'That file does not look like a photo. Please choose a JPG, PNG or WebP photo.']);
        }
        // Daily OCR guard, same identity buckets as guest translations
        // (IP + device + fingerprint), counted atomically and refunded
        // when the provider fails. Logged-in students: 20/day.
        $ocrCounted = [];
        if ($uid) {
            $key = 'svrb_oday_' . current_time('Ymd') . '_u' . $uid;
            if (self::counter_increment($key) > 20) {
                self::counter_decrement($key);
                wp_send_json_error(['message' => 'You have reached today\'s photo-reading limit. Please paste your resume text instead.']);
            }
            $ocrCounted[] = $key;
        } else {
            $limit = (int) apply_filters('svrb_guest_daily_limit', GUEST_DAILY_LIMIT);
            $buckets = [['key' => 'svrb_oday_' . current_time('Ymd') . '_ip_' . hash('sha256', self::guest_ip() . '|' . wp_salt()), 'limit' => $limit]];
            $device = self::guest_device();
            if ($device !== '') {
                $buckets[] = ['key' => 'svrb_oday_' . current_time('Ymd') . '_dev_' . hash('sha256', $device . '|' . wp_salt()), 'limit' => $limit];
            }
            $fp = self::guest_fingerprint();
            if ($fp !== '') {
                $buckets[] = ['key' => 'svrb_oday_' . current_time('Ymd') . '_fp_' . hash('sha256', $fp . '|' . wp_salt()), 'limit' => $limit * 2];
            }
            $globalKey = 'svrb_oday_' . current_time('Ymd') . '_global';
            $buckets[] = ['key' => $globalKey, 'limit' => (int) apply_filters('svrb_guest_global_daily_limit', GUEST_GLOBAL_DAILY_LIMIT)];
            foreach ($buckets as $bucket) {
                $value = self::counter_increment($bucket['key']);
                $ocrCounted[] = $bucket['key'];
                if ($value > $bucket['limit']) {
                    foreach ($ocrCounted as $countedKey) {
                        self::counter_decrement($countedKey);
                    }
                    wp_send_json_success(['status' => 'guest_limit', 'message' => 'You have used your free guest photo reads for today. Create a free account, or paste your resume text instead.']);
                }
            }
        }
        $text = \SVRB_OCR::extract(base64_encode($binary), (string) $info['mime']);
        if (is_wp_error($text)) {
            foreach ($ocrCounted as $countedKey) {
                self::counter_decrement($countedKey); // provider failure never burns quota
            }
            wp_send_json_error(['message' => $text->get_error_message()]);
        }
        wp_send_json_success(['status' => 'ok', 'text' => $text]);
    }

    // ------------------------------------------------------------ Export

    public static function handle_export(): void {
        if (!is_user_logged_in()) {
            wp_safe_redirect(add_query_arg('svrb_notice', '1', wp_login_url(self::tool_url())));
            exit;
        }
        check_admin_referer(NONCE);
        $uid = get_current_user_id();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above.
        $format = isset($_POST['format']) ? sanitize_key((string) $_POST['format']) : 'pdf';
        $resumeJson = isset($_POST['resume']) ? wp_unslash((string) $_POST['resume']) : '';
        // phpcs:enable
        $resumeData = json_decode($resumeJson, true);
        if (!is_array($resumeData)) {
            wp_die('Could not read the resume to export.');
        }
        $resume = \SVRB_AI::sanitize_resume($resumeData);
        if ($format === 'docx') {
            $data = \SVRB_Export::docx($resume);
            $type = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
            $filename = \SVRB_Export::filename($resume, 'docx');
        } else {
            $data = \SVRB_Export::pdf($resume);
            $type = 'application/pdf';
            $filename = \SVRB_Export::filename($resume, 'pdf');
        }
        if ($data === '') {
            wp_die('Export failed. Please try again, or use Copy text.');
        }
        // Partner "downloaded" only from a real completed export.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
        $partnerCode = isset($_POST['partner']) ? \SVRB_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_POST['partner']))) : '';
        if ($partnerCode !== '') {
            \SVRB_Partner::record_server($partnerCode, 'downloaded');
        }
        nocache_headers();
        header('Content-Type: ' . $type);
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($data));
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary file download.
        echo $data;
        exit;
    }
}

Plugin::boot();
