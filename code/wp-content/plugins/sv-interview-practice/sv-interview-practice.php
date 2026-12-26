<?php
/**
 * Plugin Name: SV Interview Practice Studio
 * Description: Skillzversity AI Interview Practice Studio — practise real interview questions by voice or typing, honest grading on a published 100-point rubric, coached retries and gap-to-lesson links. Guests can try it free; download requires a free account. Logged-in students: free and unlimited.
 * Version: 1.3.1
 * Author: Skillzversity
 * Text Domain: sv-interview-practice
 * Requires at least: 6.0
 * Requires PHP: 8.0
 *
 * Practice BEFORE the interview only. This tool prepares candidates so
 * they walk in ready. It is never a live interview copilot.
 *
 * @package Skillzversity\InterviewPractice
 */
declare(strict_types=1);

namespace Skillzversity\InterviewPractice;

if (!defined('ABSPATH')) {
    exit;
}

const VERSION = '1.3.1';
const NONCE = 'svip_nonce';
const PAGE_SLUG = 'tools/interview-practice';
const GUEST_DAILY_SESSIONS = 1;        // full practice sessions per guest IP per day (Chris 2026-12-24)
const GUEST_GLOBAL_DAILY_SESSIONS = 100; // site-wide guest cap per day; each session uses several AI grading calls, so this is lower than the Resume Builder cap
const GUEST_TTL = 7200;                // guest session kept 2 hours so login can claim it, then auto-deleted
const GUEST_COOKIE = 'svip_guest_token';
const GUEST_DEVICE_COOKIE = 'svip_guest_device'; // daily-limit identity alongside the IP counter; clearing one alone no longer resets the day
const DB_OPTION = 'svip_db_version';
const DB_VERSION = '1';

require_once __DIR__ . '/includes/class-svip-bank.php';
require_once __DIR__ . '/includes/class-svip-ai.php';
require_once __DIR__ . '/includes/class-svip-gaps.php';
require_once __DIR__ . '/includes/class-svip-partner.php';

final class Plugin {

    public static function boot(): void {
        register_activation_hook(__FILE__, [self::class, 'install']);
        add_action('init', [self::class, 'maybe_install'], 5);
        add_shortcode('sv_interview_practice', [self::class, 'shortcode']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
        add_action('template_redirect', [self::class, 'maybe_claim_guest']);
        add_action('wp_login', [self::class, 'claim_on_login'], 10, 2);
        add_action('user_register', [self::class, 'claim_on_register']);
        add_filter('sv_seo_title', [self::class, 'seo_title'], 20);
        add_filter('sv_seo_description', [self::class, 'seo_description'], 20);
        add_action('wp_head', [self::class, 'og_image_dims'], 5);
        add_filter('login_message', [self::class, 'login_message']);
        add_filter('sv_guard_security_headers', [self::class, 'security_headers']);
        add_action('wp_head', [self::class, 'schema'], 6);
        add_filter('sv_dashboard_sections', [self::class, 'dashboard_section'], 45, 2);

        foreach (['bootstrap', 'start', 'grade', 'finish', 'delete', 'delete_all', 'resume', 'copy'] as $action) {
            add_action('wp_ajax_svip_' . $action, [self::class, 'ajax_' . $action]);
            add_action('wp_ajax_nopriv_svip_' . $action, [self::class, 'ajax_' . $action]);
        }
        \SVIP_Partner::register_admin();
        self::register_bank_admin();
        add_action('admin_post_svip_download', [self::class, 'handle_download']);
        add_action('admin_post_nopriv_svip_download', [self::class, 'handle_download']); // guests: login prompt, never a file
    }

    // ------------------------------------------------------------ storage

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'svip_sessions';
    }

    public static function install(): void {
        global $wpdb;
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            track VARCHAR(40) NOT NULL DEFAULT '',
            level VARCHAR(20) NOT NULL DEFAULT '',
            title VARCHAR(190) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            partner VARCHAR(40) NOT NULL DEFAULT '',
            data_json LONGTEXT NULL,
            avg_first INT NULL,
            avg_final INT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY status (status)
        ) {$charset};";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
        \SVIP_Bank::all(); // seed the question bank option
        update_option(DB_OPTION, DB_VERSION, false);
    }

    public static function maybe_install(): void {
        if (get_option(DB_OPTION) !== DB_VERSION) {
            self::install();
        }
    }

    public static function tool_url(): string {
        $page = get_page_by_path(PAGE_SLUG);
        return $page ? get_permalink($page) : home_url('/tools/interview-practice/');
    }

    private static function is_tool_page(): bool {
        if (!is_page()) {
            return false;
        }
        $page = get_page_by_path(PAGE_SLUG);
        return $page && (int) get_queried_object_id() === (int) $page->ID;
    }

    // ------------------------------------------------------- guest access
    // Same pattern as the Resume Builder: guests reach the full outcome,
    // download and copy prompt a free login, the guest session lives in a
    // 2-hour server record and is claimed into the account at login.

    private static function guest_ip(): string {
        // CF-Connecting-IP is set by Cloudflare in front of this site.
        // X-Forwarded-For is deliberately not trusted: any client can
        // forge it and mint a fresh guest identity per request.
        foreach (['HTTP_CF_CONNECTING_IP', 'REMOTE_ADDR'] as $key) {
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

    private static function guest_counter_key(): string {
        return 'svip_gday_' . current_time('Ymd') . '_' . hash('sha256', self::guest_ip() . '|' . wp_salt());
    }

    private static function guest_global_key(): string {
        return 'svip_gday_' . current_time('Ymd') . '_global';
    }

    /** Stable per-browser device id for the daily guest limit. */
    private static function guest_device_id(bool $create = false): string {
        $raw = isset($_COOKIE[GUEST_DEVICE_COOKIE]) ? sanitize_text_field(wp_unslash((string) $_COOKIE[GUEST_DEVICE_COOKIE])) : '';
        if (preg_match('/^[a-f0-9]{32}$/', $raw)) {
            return $raw;
        }
        if (!$create || headers_sent()) {
            return '';
        }
        $id = bin2hex(random_bytes(16));
        setcookie(GUEST_DEVICE_COOKIE, $id, [
            'expires' => time() + 2 * DAY_IN_SECONDS,
            'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        $_COOKIE[GUEST_DEVICE_COOKIE] = $id;
        return $id;
    }

    private static function guest_device_key(string $deviceId): string {
        return 'svip_gday_' . current_time('Ymd') . '_dev_' . hash('sha256', $deviceId . '|' . wp_salt());
    }

    public static function guest_usage(): array {
        $used = (int) get_option(self::guest_counter_key(), 0);
        $deviceId = self::guest_device_id();
        if ($deviceId !== '') {
            $used = max($used, (int) get_option(self::guest_device_key($deviceId), 0));
        }
        $limit = (int) apply_filters('svip_guest_daily_sessions', GUEST_DAILY_SESSIONS);
        return ['used' => $used, 'limit' => $limit, 'remaining' => max(0, $limit - $used)];
    }

    /**
     * MySQL named lock. Serialises the check-then-write sequences that
     * parallel requests used to race (double start, double grade).
     * Returns the lock name to release, or '' when locking is unavailable.
     */
    private static function acquire_lock(string $name, int $waitSeconds = 10): string {
        global $wpdb;
        $lock = 'svip_' . substr(hash('sha256', $name), 0, 40);
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, $waitSeconds));
        return ((string) $got === '1') ? $lock : '';
    }

    private static function release_lock(string $lock): void {
        if ($lock === '') {
            return;
        }
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }

    private static function guest_consume(): bool {
        $lock = self::acquire_lock('guest_start');
        try {
            $usage = self::guest_usage();
            if ($usage['remaining'] <= 0) {
                return false;
            }
            $global = (int) get_option(self::guest_global_key(), 0);
            if ($global >= (int) apply_filters('svip_guest_global_daily_sessions', GUEST_GLOBAL_DAILY_SESSIONS)) {
                return false;
            }
            update_option(self::guest_counter_key(), (int) get_option(self::guest_counter_key(), 0) + 1, false);
            $deviceId = self::guest_device_id(true);
            if ($deviceId !== '') {
                $devKey = self::guest_device_key($deviceId);
                update_option($devKey, (int) get_option($devKey, 0) + 1, false);
            }
            update_option(self::guest_global_key(), $global + 1, false);
            self::cleanup_guest_storage();
            return true;
        } finally {
            self::release_lock($lock);
        }
    }

    /** Give back a consumed guest slot when session creation then fails. */
    private static function guest_refund(): void {
        $lock = self::acquire_lock('guest_start');
        try {
            foreach ([self::guest_counter_key(), self::guest_global_key()] as $key) {
                update_option($key, max(0, (int) get_option($key, 0) - 1), false);
            }
            $deviceId = self::guest_device_id();
            if ($deviceId !== '') {
                $devKey = self::guest_device_key($deviceId);
                update_option($devKey, max(0, (int) get_option($devKey, 0) - 1), false);
            }
        } finally {
            self::release_lock($lock);
        }
    }

    private static function cleanup_guest_storage(): void {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'svip_guest_%' OR option_name LIKE 'svip_gday_%' OR option_name LIKE 'svip_pev_%' LIMIT 200",
            ARRAY_A
        );
        $today = current_time('Ymd');
        foreach ((array) $rows as $row) {
            $name = (string) $row['option_name'];
            if (str_starts_with($name, 'svip_gday_') || str_starts_with($name, 'svip_pev_')) {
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
        $data = get_option('svip_guest_' . $token, null);
        if (!is_array($data) || !isset($data['session'])) {
            return null;
        }
        if ((int) ($data['expiresAt'] ?? 0) < time()) {
            delete_option('svip_guest_' . $token);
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

    // ----------------------------------------------------- session records

    /** Load a session for the current visitor. Returns [kind, idOrToken, sessionArray] or null. */
    private static function load_session(int $uid, int $id, string $token): ?array {
        if ($uid > 0) {
            global $wpdb;
            $row = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM ' . self::table() . ' WHERE id = %d AND user_id = %d',
                $id,
                $uid
            ), ARRAY_A);
            if (!$row) {
                return null;
            }
            $session = json_decode((string) $row['data_json'], true);
            return is_array($session) ? ['student', (int) $row['id'], $session] : null;
        }
        $data = self::guest_data($token);
        if ($data === null) {
            return null;
        }
        return ['guest', $token, (array) $data['session']];
    }

    private static function save_session(string $kind, $idOrToken, array $session, int $uid = 0): void {
        $now = current_time('mysql');
        $session['updatedAt'] = $now;
        if ($kind === 'guest') {
            $data = self::guest_data((string) $idOrToken);
            $expires = $data !== null ? (int) $data['expiresAt'] : time() + GUEST_TTL;
            update_option('svip_guest_' . $idOrToken, [
                'session' => $session,
                'expiresAt' => $expires,
            ], false);
            return;
        }
        global $wpdb;
        $report = $session['report'] ?? null;
        $wpdb->update(self::table(), [
            'status' => (string) ($session['status'] ?? 'active'),
            'data_json' => wp_json_encode($session),
            'avg_first' => is_array($report) ? (int) $report['avgFirst'] : null,
            'avg_final' => is_array($report) ? (int) $report['avgFinal'] : null,
            'updated_at' => $now,
        ], ['id' => (int) $idOrToken, 'user_id' => $uid]);
    }

    private static function insert_student_session(int $uid, array $session): int {
        global $wpdb;
        $now = current_time('mysql');
        $wpdb->insert(self::table(), [
            'user_id' => $uid,
            'track' => (string) $session['track'],
            'level' => (string) $session['level'],
            'title' => (string) $session['title'],
            'status' => (string) $session['status'],
            'partner' => (string) ($session['partner'] ?? ''),
            'data_json' => wp_json_encode($session),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return (int) $wpdb->insert_id;
    }

    /** Move a guest session into the account; deletes the guest record. */
    public static function claim_guest_session(int $uid, string $token): int {
        $data = self::guest_data($token);
        if (!$uid || $data === null) {
            return 0;
        }
        $id = self::insert_student_session($uid, (array) $data['session']);
        delete_option('svip_guest_' . $token);
        self::clear_guest_cookie();
        return $id;
    }

    public static function claim_on_login($userLogin, $user): void {
        if ($user instanceof \WP_User) {
            self::claim_guest_session((int) $user->ID, self::guest_token_from_request());
        }
    }

    public static function claim_on_register($uid): void {
        self::claim_guest_session((int) $uid, self::guest_token_from_request());
    }

    public static function maybe_claim_guest(): void {
        if (!self::is_tool_page() || !is_user_logged_in()) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- claim token is a random credential; record is deleted on claim.
        $param = isset($_GET['svip_claim']) ? sanitize_text_field(wp_unslash((string) $_GET['svip_claim'])) : '';
        $token = preg_match('/^[a-f0-9]{32}$/', $param) ? $param : self::guest_token_from_request();
        if ($token !== '') {
            self::claim_guest_session(get_current_user_id(), $token);
        }
        if ($param !== '') {
            wp_safe_redirect(self::tool_url());
            exit;
        }
    }

    // -------------------------------------------------------------- pages

    public static function seo_title(string $built): string {
        return self::is_tool_page() ? 'AI Interview Practice — Free Mock Interview Studio | Skillzversity Career Tools' : $built;
    }

    public static function seo_description(string $desc): string {
        return self::is_tool_page()
            ? 'Practise real interview questions by voice or typing. Honest grading on a published 100-point rubric, coached retries and links to real courses for each gap. Free to try.'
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

    /**
     * Voice answers need the microphone on this page only. sv-guard sets
     * microphone=() site-wide; its own filter lets this plugin allow the
     * microphone for the studio page and nowhere else.
     */
    public static function security_headers(array $headers): array {
        if (self::is_tool_page()) {
            $headers['Permissions-Policy'] = 'camera=(), microphone=(self), geolocation=()';
        }
        return $headers;
    }

    public static function schema(): void {
        if (!self::is_tool_page()) {
            return;
        }
        $data = [
            '@context' => 'https://schema.org',
            '@type' => 'SoftwareApplication',
            'name' => 'AI Interview Practice Studio',
            'applicationCategory' => 'EducationalApplication',
            'operatingSystem' => 'Web',
            'url' => self::tool_url(),
            'description' => 'Practise real interview questions by voice or typing before your interview, with honest grading on a published 100-point rubric and coached retries.',
            'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD'],
        ];
        echo '<script type="application/ld+json">' . wp_json_encode($data) . '</script>' . "\n";
    }

    public static function login_message(string $message): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
        if (isset($_GET['svip_notice'])) {
            $message .= '<p class="message">Log in (free) to download your practice report. Log in on this same browser within 2 hours of finishing and the session you just finished will be waiting in your account; after 2 hours guest sessions are deleted for privacy.</p>';
        }
        return $message;
    }

    public static function dashboard_section(string $html, int $userId): string {
        $url = esc_url(self::tool_url());
        $html .= '<section class="svip-dash-card" style="background:#fff;border:2px solid #e3e9f4;border-radius:16px;padding:20px;margin:18px 0">'
            . '<h3 style="margin:0 0 6px;color:#0a1f44">🎤 AI Interview Practice Studio — free for students</h3>'
            . '<p style="margin:0 0 12px;color:#4a5a75;line-height:1.5">Practise real interview questions by voice or typing, get honest grading on a published 100-point rubric, retry with coaching and close each gap with a real course or lesson. Practise here, so you walk in ready.</p>'
            . '<a href="' . $url . '" style="display:inline-block;background:#c25100;color:#fff;font-weight:700;padding:11px 20px;border-radius:10px;text-decoration:none">Start practising →</a>'
            . '</section>';
        return $html;
    }

    public static function enqueue(): void {
        if (!self::is_tool_page()) {
            return;
        }
        $base = plugin_dir_url(__FILE__);
        wp_enqueue_style('svip', $base . 'assets/svip.css', [], VERSION);
        wp_enqueue_script('svip', $base . 'assets/svip.js', [], VERSION, true);
        wp_localize_script('svip', 'SVIP', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'downloadUrl' => admin_url('admin-post.php'),
            'nonce' => wp_create_nonce(NONCE),
            'isGuest' => !is_user_logged_in(),
            'loginUrl' => add_query_arg('svip_notice', '1', wp_login_url(self::tool_url())),
            'registerUrl' => add_query_arg('redirect_to', self::tool_url(), wp_registration_url()),
            'guestDailySessions' => (int) apply_filters('svip_guest_daily_sessions', GUEST_DAILY_SESSIONS),
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public partner tag, aggregate stats only.
            'partner' => isset($_GET['partner']) ? \SVIP_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_GET['partner']))) : '',
            'tracks' => \SVIP_Bank::tracks(),
            'trackGroups' => \SVIP_Bank::groups(),
            'levels' => \SVIP_Bank::levels(),
            'rubric' => \SVIP_AI::RUBRIC,
        ]);
    }

    public static function shortcode(): string {
        $guest = !is_user_logged_in();
        ob_start();
        ?>
        <div class="svip-app" id="svip-app">
          <header class="svip-hero">
            <p class="svip-eyebrow"><a href="<?php echo esc_url(home_url('/career-tools/')); ?>">Skillzversity Career Tools</a></p>
            <h2 class="svip-hero-title">Practise the interview here, so you walk in ready.</h2>
            <p class="svip-sub">Real questions for the job you want. Answer by voice or typing, get honest grading on a published 100-point rubric, fix your answer with coaching and watch your score move. Every gap links to a real Skillzversity course, and to the closest matching lesson where one exists.</p>
            <?php if ($guest) : ?><p class="svip-free-pill">Free to try — one full practice session a day, no account needed</p><?php else : ?><p class="svip-free-pill">Free for Skillzversity students — unlimited practice</p><?php endif; ?>
            <p class="svip-boundary">This studio is for preparation before your interview. Practise here, learn the shape of strong answers, then walk in and answer in your own words.</p>
          </header>
          <p class="svip-tools-row">
            <button type="button" class="svip-link" id="svip-large-text" aria-pressed="false">Larger text</button>
          </p>
          <p class="svip-sr-only" id="svip-announcer" aria-live="polite"></p>
          <div id="svip-stage">
            <section class="svip-card"><p>Loading the studio…</p></section>
          </div>
          <footer class="svip-foot">
            <p>Skillzversity · Learn the skills the future pays for.</p>
            <p class="svip-roadmap">Career Tools: <a href="<?php echo esc_url(home_url('/tools/resume-builder/')); ?>">AI Resume Builder</a> · AI Interview Practice Studio · <a href="<?php echo esc_url(home_url('/tools/job-tracker/')); ?>">AI Job Match and Tracker</a> · <a href="<?php echo esc_url(home_url('/tools/career-agent/')); ?>">AI Career Agent</a></p>
            <p class="svip-roadmap">Your answers are graded to coach you and are never sold. Guest sessions auto-delete after 2 hours. Voice uses your browser speech service to turn speech into text; Skillzversity never records or stores your voice. <a href="<?php echo esc_url(home_url('/privacy-policy/')); ?>">Privacy policy</a></p>
          </footer>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    // --------------------------------------------------------------- AJAX

    private static function guard_any(): int {
        check_ajax_referer(NONCE, 'nonce');
        return get_current_user_id();
    }

    private static function public_questions(array $questions): array {
        $out = [];
        foreach ($questions as $q) {
            $out[] = [
                'id' => (string) $q['id'],
                'type' => (string) $q['type'],
                'topic' => (string) $q['topic'],
                'question' => (string) $q['question'],
                'seconds' => $q['type'] === 'technical' ? 120 : 90,
            ];
        }
        return $out;
    }

    private static function present_session(array $session, $idOrToken, bool $isGuest): array {
        return [
            'id' => $isGuest ? 0 : (int) $idOrToken,
            'guestToken' => $isGuest ? (string) $idOrToken : '',
            'track' => (string) $session['track'],
            'trackLabel' => (string) $session['trackLabel'],
            'level' => (string) $session['level'],
            'levelLabel' => (string) $session['levelLabel'],
            'title' => (string) $session['title'],
            'status' => (string) $session['status'],
            'questions' => self::public_questions((array) $session['questions']),
            'attempts' => (array) ($session['attempts'] ?? []),
            'report' => $session['report'] ?? null,
            'createdAt' => (string) ($session['createdAt'] ?? ''),
        ];
    }

    public static function ajax_bootstrap(): void {
        $uid = self::guard_any();
        if (!$uid) {
            self::guest_device_id(true);
        }
        if ($uid) {
            self::claim_guest_session($uid, self::guest_token_from_request());
            global $wpdb;
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT id, title, status, avg_first, avg_final, created_at FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT 20',
                $uid
            ), ARRAY_A);
            $saved = [];
            foreach ((array) $rows as $row) {
                $saved[] = [
                    'id' => (int) $row['id'],
                    'title' => (string) $row['title'],
                    'status' => (string) $row['status'],
                    'avgFirst' => $row['avg_first'] === null ? null : (int) $row['avg_first'],
                    'avgFinal' => $row['avg_final'] === null ? null : (int) $row['avg_final'],
                    'createdAt' => (string) $row['created_at'],
                ];
            }
            wp_send_json_success([
                'nonce' => wp_create_nonce(NONCE),
                'isGuest' => false,
                'saved' => $saved,
            ]);
        }
        $token = self::guest_token_from_request();
        $data = self::guest_data($token);
        wp_send_json_success([
            'nonce' => wp_create_nonce(NONCE),
            'isGuest' => true,
            'guest' => self::guest_usage(),
            'activeSession' => $data !== null ? self::present_session((array) $data['session'], $token, true) : null,
        ]);
    }

    public static function ajax_start(): void {
        $uid = self::guard_any();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $track = isset($_POST['track']) ? sanitize_key((string) $_POST['track']) : 'general';
        $level = isset($_POST['level']) ? sanitize_key((string) $_POST['level']) : 'entry';
        $count = isset($_POST['count']) ? (int) $_POST['count'] : 5;
        $posting = isset($_POST['posting']) ? sanitize_textarea_field(wp_unslash((string) $_POST['posting'])) : '';
        $partner = isset($_POST['partner']) ? \SVIP_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_POST['partner']))) : '';
        // phpcs:enable
        $tracks = \SVIP_Bank::tracks();
        $levels = \SVIP_Bank::levels();
        $notices = [];
        if (!isset($tracks[$track])) {
            $track = 'general';
            $notices[] = 'That role was not recognised, so this session uses General Interview questions.';
        }
        if (!isset($levels[$level])) {
            $level = 'entry';
            $notices[] = 'That level was not recognised, so this session is set to Entry level.';
        }
        if (!in_array($count, [3, 5, 8], true)) {
            $count = 5;
            $notices[] = 'Session length was set to 5 questions.';
        }
        if (!$uid && $count > 5) {
            $count = 5; // guest sessions are capped at 5 questions
            $notices[] = 'Guest sessions run up to 5 questions, so this session has 5. A free account unlocks 8-question sessions.';
        }
        $postingRaw = trim($posting);
        $posting = mb_substr($postingRaw, 0, 12000);
        if (mb_strlen($postingRaw) > 12000) {
            $notices[] = 'That posting was very long, so we used the first part of it.';
        }
        $usePosting = mb_strlen($posting) >= 120;
        if ($posting !== '' && !$usePosting) {
            $notices[] = 'That posting was too short to build questions from, so these questions come from the ' . $tracks[$track] . ' question bank instead. Paste the full posting to practise for that exact job.';
        }

        if (!$uid && !self::guest_consume()) {
            wp_send_json_success([
                'status' => 'guest_limit',
                'guest' => self::guest_usage(),
                'message' => 'You have used your free guest practice session for today. Create a free account for unlimited practice, saved reports and downloads.',
            ]);
        }
        if ($uid && class_exists('SV_AI')) {
            // One rate-limit tick per session, not per graded answer.
            $rate = \SV_AI::check_rate_limit($uid);
            if (is_wp_error($rate)) {
                wp_send_json_error(['message' => 'Practice is busy right now. Please try again in a little while.']);
            }
        }

        $notice = '';
        $title = str_ends_with($tracks[$track], 'Interview')
            ? $tracks[$track] . ' practice'
            : $tracks[$track] . ' interview practice';
        $questions = [];
        if ($usePosting) {
            $generated = \SVIP_AI::questions_from_posting($posting, $levels[$level], $count);
            if (is_wp_error($generated)) {
                $notices[] = 'We could not build questions from that posting just now, so here is a strong set for your track instead.';
                $questions = \SVIP_Bank::pick($track, $level, $count);
            } else {
                $questions = $generated['questions'];
                $title = $generated['jobTitle'] !== '' ? (str_ends_with($generated['jobTitle'], 'Interview') ? $generated['jobTitle'] . ' practice' : $generated['jobTitle'] . ' interview practice') : 'Job posting interview practice';
            }
        } else {
            $questions = \SVIP_Bank::pick($track, $level, $count);
        }
        if (empty($questions)) {
            if (!$uid) {
                self::guest_refund();
            }
            wp_send_json_error(['message' => 'No questions are available for that track yet. Please choose another track.']);
        }
        $notice = implode(' ', $notices);

        $session = [
            'track' => $usePosting && !empty($generated) && !is_wp_error($generated) ? 'posting' : $track,
            'trackLabel' => $usePosting && !empty($generated) && !is_wp_error($generated) ? 'Your job posting' : $tracks[$track],
            'level' => $level,
            'levelLabel' => $levels[$level],
            'title' => $title,
            'status' => 'active',
            'partner' => $partner,
            'questions' => $questions,
            'attempts' => [],
            'report' => null,
            'createdAt' => current_time('mysql'),
            'updatedAt' => current_time('mysql'),
        ];

        if ($partner !== '') {
            \SVIP_Partner::record($partner, 'started', $session['trackLabel']);
        }

        if (!$uid) {
            $token = bin2hex(random_bytes(16));
            update_option('svip_guest_' . $token, [
                'session' => $session,
                'expiresAt' => time() + GUEST_TTL,
            ], false);
            self::set_guest_cookie($token);
            wp_send_json_success([
                'status' => 'ok',
                'notice' => $notice,
                'guest' => self::guest_usage(),
                'session' => self::present_session($session, $token, true),
            ]);
        }
        $id = self::insert_student_session($uid, $session);
        wp_send_json_success([
            'status' => 'ok',
            'notice' => $notice,
            'session' => self::present_session($session, $id, false),
        ]);
    }

    public static function ajax_grade(): void {
        $uid = self::guard_any();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $qIndex = isset($_POST['qIndex']) ? (int) $_POST['qIndex'] : -1;
        $kind = isset($_POST['kind']) ? sanitize_key((string) $_POST['kind']) : 'first';
        $answer = isset($_POST['answer']) ? sanitize_textarea_field(wp_unslash((string) $_POST['answer'])) : '';
        $followUpQuestion = isset($_POST['followUpQuestion']) ? sanitize_text_field(wp_unslash((string) $_POST['followUpQuestion'])) : '';
        // phpcs:enable
        if (!in_array($kind, ['first', 'retry', 'followup'], true)) {
            $kind = 'first';
        }
        $answerRaw = trim($answer);
        $answer = mb_substr($answerRaw, 0, 4000);
        $truncated = mb_strlen($answerRaw) > 4000;
        if (mb_strlen($answer) < 10) {
            wp_send_json_error(['message' => 'Your answer is very short. Say a little more, like you would in the real interview, then grade it.']);
        }
        $lockName = $uid > 0 ? 'session_' . $uid . '_' . $id : 'guest_' . self::guest_token_from_request();
        $lock = self::acquire_lock($lockName, 20);
        if ($lock === '') {
            wp_send_json_error(['message' => 'This session is busy grading another answer. Wait a moment, then try again. Your answer is still here.']);
        }
        register_shutdown_function(static function () use ($lock): void {
            self::release_lock($lock);
        });
        $loaded = self::load_session($uid, $id, self::guest_token_from_request());
        if ($loaded === null) {
            wp_send_json_error(['message' => 'This practice session has expired. Start a new session to keep practising.']);
        }
        [$kindOfRecord, $idOrToken, $session] = $loaded;
        if (($session['status'] ?? '') === 'finished') {
            wp_send_json_error(['message' => 'This session is finished and its report is final. Start a new session to keep practising.']);
        }
        $questions = (array) $session['questions'];
        if ($qIndex < 0 || $qIndex >= count($questions)) {
            wp_send_json_error(['message' => 'That question was not found in this session.']);
        }
        $attempts = (array) ($session['attempts'] ?? []);
        $existing = (array) ($attempts[$qIndex] ?? []);
        if ($kind === 'first' && isset($existing['first'])) {
            wp_send_json_error(['message' => 'This question is already graded. Use the coached retry to improve it.']);
        }
        if ($kind === 'retry' && (isset($existing['retry']) || !isset($existing['first']))) {
            wp_send_json_error(['message' => 'The coached retry is available once, after your first graded answer.']);
        }
        if ($kind === 'followup' && (isset($existing['followup']) || !isset($existing['first']))) {
            wp_send_json_error(['message' => 'The follow-up is available once, after your first graded answer.']);
        }
        // Abuse guard: bounded grading calls per session.
        $gradeCalls = 0;
        foreach ($attempts as $a) {
            $gradeCalls += count((array) $a);
        }
        if ($gradeCalls >= count($questions) * 3) {
            wp_send_json_error(['message' => 'This session has reached its grading limit. Finish it to see your report, then start a new session.']);
        }

        $question = (array) $questions[$qIndex];
        if ($kind === 'followup' && $followUpQuestion !== '') {
            $question['question'] = mb_substr($followUpQuestion, 0, 500);
            $question['strong'] = 'A strong follow-up answer adds specific true detail and stays consistent with the first answer.';
        }
        $graded = \SVIP_AI::grade($question, $answer, (string) $session['trackLabel'], (string) $session['levelLabel']);
        if (is_wp_error($graded)) {
            wp_send_json_error(['message' => $graded->get_error_message()]);
        }
        $attempt = array_merge(['answer' => $answer, 'question' => (string) $question['question']], $graded);
        $attempts[$qIndex][$kind] = $attempt;
        $session['attempts'] = $attempts;
        self::save_session($kindOfRecord, $idOrToken, $session, $uid);
        wp_send_json_success(['attempt' => $attempt, 'kind' => $kind, 'qIndex' => $qIndex, 'notice' => $truncated ? 'Your answer was very long, so the grader read the first part of it. Shorter, focused answers usually score better.' : '']);
    }

    /** Build the session report from stored attempts. No extra AI call. */
    private static function build_report(array $session): array {
        $questions = (array) $session['questions'];
        $attempts = (array) ($session['attempts'] ?? []);
        $rows = [];
        $firstTotals = [];
        $finalTotals = [];
        $strengths = [];
        $fixes = [];
        $gapTopics = [];
        foreach ($questions as $i => $q) {
            $a = (array) ($attempts[$i] ?? []);
            $first = $a['first'] ?? null;
            if ($first === null) {
                continue;
            }
            // Final means the last attempt, even when the retry scored
            // lower. Regression stays visible; nothing is best-of.
            $final = isset($a['retry']) ? $a['retry'] : $first;
            $firstTotals[] = (int) $first['total'];
            $finalTotals[] = (int) $final['total'];
            if ((int) $final['total'] >= 40) {
                foreach ((array) ($final['strengths'] ?? []) as $s) {
                    $strengths[] = $s;
                }
            }
            foreach ((array) ($final['fixes'] ?? []) as $f) {
                $fixes[] = $f;
            }
            $gap = trim((string) ($final['gapTopic'] ?? ''));
            if ((int) $final['total'] < 70) {
                // Prefer a gap topic that maps to a real course; the
                // question topic is the honest fallback when the AI
                // named something no course covers yet.
                if ($gap === '' || \SVIP_Gaps::resolve($gap) === null) {
                    if (\SVIP_Gaps::resolve((string) $q['topic']) !== null) {
                        $gap = (string) $q['topic'];
                    } elseif ($gap === '') {
                        $gap = (string) $q['topic'];
                    }
                }
            }
            if ($gap !== '') {
                $gapTopics[] = $gap;
            }
            $rows[] = [
                'answer' => (string) ($final['answer'] ?? ''),
                'firstAnswer' => (string) ($first['answer'] ?? ''),
                'question' => (string) $q['question'],
                'type' => (string) $q['type'],
                'topic' => (string) $q['topic'],
                'firstTotal' => (int) $first['total'],
                'finalTotal' => (int) $final['total'],
                'scores' => (array) $final['scores'],
                'verdict' => (string) ($final['verdict'] ?? ''),
                'gapTopic' => $gap,
            ];
        }
        $avgFirst = $firstTotals ? (int) round(array_sum($firstTotals) / count($firstTotals)) : 0;
        $avgFinal = $finalTotals ? (int) round(array_sum($finalTotals) / count($finalTotals)) : 0;
        $gapTopics = array_values(array_unique($gapTopics));
        $gaps = [];
        $seenCourses = [];
        foreach ($gapTopics as $topic) {
            if (count($gaps) >= 4) {
                break;
            }
            $resolved = \SVIP_Gaps::resolve($topic);
            if ($resolved !== null && isset($seenCourses[$resolved['courseUrl']])) {
                // One entry per course; merge the extra topic into it.
                $gaps[$seenCourses[$resolved['courseUrl']]]['topic'] .= ' and ' . $topic;
                continue;
            }
            if ($resolved !== null) {
                $seenCourses[$resolved['courseUrl']] = count($gaps);
            }
            $gaps[] = [
                'topic' => $topic,
                'course' => $resolved,
                'catalogueUrl' => \SVIP_Gaps::CATALOGUE_URL,
            ];
        }
        $usedIds = array_column($questions, 'id');
        $track = (string) $session['track'];
        if (!isset(\SVIP_Bank::tracks()[$track])) {
            $track = 'general'; // posting sessions suggest from the general bank
        }
        $next = [];
        if (isset(\SVIP_Bank::tracks()[$track])) {
            foreach (\SVIP_Bank::suggest($track, $usedIds, $gapTopics, 3, (string) ($session['level'] ?? 'entry')) as $q) {
                $next[] = ['question' => (string) $q['question'], 'type' => (string) $q['type'], 'topic' => (string) $q['topic']];
            }
        }
        return [
            'answered' => count($rows),
            'totalQuestions' => count($questions),
            'avgFirst' => $avgFirst,
            'avgFinal' => $avgFinal,
            'movement' => $avgFinal - $avgFirst,
            'rows' => $rows,
            'strengths' => array_slice(array_values(array_unique($strengths)), 0, 5),
            'fixes' => array_slice(array_values(array_unique($fixes)), 0, 5),
            'gaps' => $gaps,
            'nextPractice' => $next,
        ];
    }

    public static function ajax_finish(): void {
        $uid = self::guard_any();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $lockName = $uid > 0 ? 'session_' . $uid . '_' . $id : 'guest_' . self::guest_token_from_request();
        $lock = self::acquire_lock($lockName, 20);
        if ($lock === '') {
            wp_send_json_error(['message' => 'This session is busy. Wait a moment, then finish again.']);
        }
        register_shutdown_function(static function () use ($lock): void {
            self::release_lock($lock);
        });
        $loaded = self::load_session($uid, $id, self::guest_token_from_request());
        if ($loaded === null) {
            wp_send_json_error(['message' => 'This practice session has expired. Start a new session to keep practising.']);
        }
        [$kindOfRecord, $idOrToken, $session] = $loaded;
        if (($session['status'] ?? '') === 'finished' && is_array($session['report'] ?? null)) {
            // Finished is final: return the stored report unchanged and
            // never count the partner finish twice.
            wp_send_json_success([
                'report' => $session['report'],
                'session' => self::present_session($session, $idOrToken, $uid === 0),
            ]);
        }
        $report = self::build_report($session);
        if ($report['answered'] === 0) {
            wp_send_json_error(['message' => 'Answer and grade at least one question before finishing, so your report has something honest to show.']);
        }
        $session['report'] = $report;
        $session['status'] = 'finished';
        self::save_session($kindOfRecord, $idOrToken, $session, $uid);
        if (!empty($session['partner'])) {
            \SVIP_Partner::record((string) $session['partner'], 'finished', (string) $session['trackLabel'], (int) $report['movement']);
        }
        wp_send_json_success([
            'report' => $report,
            'session' => self::present_session($session, $idOrToken, $uid === 0),
        ]);
    }

    /** Resume an in-progress (or finished) session after refresh or login. */
    public static function ajax_resume(): void {
        $uid = self::guard_any();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $loaded = self::load_session($uid, $id, self::guest_token_from_request());
        if ($loaded === null) {
            wp_send_json_error(['message' => 'That practice session was not found. It may have expired or been deleted.']);
        }
        [, $idOrToken, $session] = $loaded;
        wp_send_json_success(['session' => self::present_session($session, $idOrToken, $uid === 0)]);
    }

    /**
     * One-tap copy is account-gated server-side, like download. Guests
     * still see their full report on screen; this endpoint never
     * returns report text to a guest.
     */
    public static function ajax_copy(): void {
        $uid = self::guard_any();
        if (!$uid) {
            wp_send_json_error(['message' => 'Please log in to copy your report.'], 401);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $loaded = self::load_session($uid, $id, '');
        if ($loaded === null) {
            wp_send_json_error(['message' => 'That practice session was not found.']);
        }
        [, , $session] = $loaded;
        wp_send_json_success(['text' => self::report_text($session)]);
    }

    public static function ajax_delete(): void {
        $uid = self::guard_any();
        if (!$uid) {
            $token = self::guest_token_from_request();
            if ($token === '' || self::guest_data($token) === null) {
                wp_send_json_error(['message' => 'That guest session was not found. It may already be deleted.']);
            }
            delete_option('svip_guest_' . $token);
            self::clear_guest_cookie();
            wp_send_json_success(['ok' => true]);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard_any().
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        global $wpdb;
        $wpdb->delete(self::table(), ['id' => $id, 'user_id' => $uid]);
        wp_send_json_success(['ok' => true]);
    }

    public static function ajax_delete_all(): void {
        $uid = self::guard_any();
        if (!$uid) {
            $token = self::guest_token_from_request();
            if ($token !== '') {
                delete_option('svip_guest_' . $token);
                self::clear_guest_cookie();
            }
            wp_send_json_success(['ok' => true, 'deleted' => 1]);
        }
        global $wpdb;
        $deleted = $wpdb->delete(self::table(), ['user_id' => $uid]);
        wp_send_json_success(['ok' => true, 'deleted' => (int) $deleted]);
    }

    // ------------------------------------------------------------ download

    private static function report_text(array $session): string {
        $report = (array) ($session['report'] ?? self::build_report($session));
        $lines = [];
        $lines[] = 'Skillzversity Interview Practice Report';
        $lines[] = (string) $session['title'] . ' · ' . (string) $session['levelLabel'];
        $lines[] = 'Date: ' . (string) ($session['createdAt'] ?? '');
        $lines[] = '';
        $lines[] = 'Average score: ' . (int) $report['avgFirst'] . ' first try, ' . (int) $report['avgFinal'] . ' after coaching (movement ' . ((int) $report['movement'] >= 0 ? '+' : '') . (int) $report['movement'] . ')';
        $lines[] = 'Questions answered: ' . (int) $report['answered'] . ' of ' . (int) $report['totalQuestions'];
        $lines[] = '';
        foreach ((array) $report['rows'] as $i => $row) {
            $lines[] = 'Question ' . ($i + 1) . ' (' . $row['type'] . ', ' . $row['topic'] . '): ' . $row['question'];
            $lines[] = '  Score: ' . (int) $row['firstTotal'] . ' to ' . (int) $row['finalTotal'] . ' of 100';
            if (!empty($row['answer'])) {
                $lines[] = '  Your final answer: ' . $row['answer'];
            }
            if (($row['verdict'] ?? '') !== '') {
                $lines[] = '  Coach: ' . $row['verdict'];
            }
        }
        if (!empty($report['strengths'])) {
            $lines[] = '';
            $lines[] = 'Your strengths:';
            foreach ($report['strengths'] as $s) {
                $lines[] = '- ' . $s;
            }
        }
        if (!empty($report['fixes'])) {
            $lines[] = '';
            $lines[] = 'Fix these next:';
            foreach ($report['fixes'] as $f) {
                $lines[] = '- ' . $f;
            }
        }
        if (!empty($report['gaps'])) {
            $lines[] = '';
            $lines[] = 'Close each gap:';
            foreach ($report['gaps'] as $gap) {
                if (!empty($gap['course'])) {
                    $c = $gap['course'];
                    $lines[] = '- ' . $gap['topic'] . ': ' . $c['courseTitle'] . ' — ' . $c['courseUrl'];
                    if (($c['lessonUrl'] ?? '') !== '') {
                        $lines[] = '  Start with this lesson: ' . $c['lessonTitle'] . ' — ' . $c['lessonUrl'];
                    }
                } else {
                    $lines[] = '- ' . $gap['topic'] . ': browse courses at ' . $gap['catalogueUrl'];
                }
            }
        }
        if (!empty($report['nextPractice'])) {
            $lines[] = '';
            $lines[] = 'Practise these next:';
            foreach ($report['nextPractice'] as $q) {
                $lines[] = '- ' . $q['question'];
            }
        }
        $lines[] = '';
        $lines[] = 'Practise again free: ' . self::tool_url();
        $lines[] = 'Skillzversity · Learn the skills the future pays for.';
        return implode("\n", $lines) . "\n";
    }

    public static function handle_download(): void {
        if (!is_user_logged_in()) {
            wp_safe_redirect(add_query_arg('svip_notice', '1', wp_login_url(self::tool_url())));
            exit;
        }
        check_admin_referer(NONCE);
        $uid = get_current_user_id();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $loaded = self::load_session($uid, $id, '');
        if ($loaded === null) {
            wp_die('That practice session was not found.');
        }
        [, , $session] = $loaded;
        if (!empty($session['partner'])) {
            \SVIP_Partner::record((string) $session['partner'], 'downloaded', (string) $session['trackLabel']);
        }
        $text = self::report_text($session);
        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="skillzversity-interview-practice-report.txt"');
        header('Content-Length: ' . strlen($text));
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text file download.
        echo $text;
        exit;
    }

    // --------------------------------------------------------- bank admin

    private static function register_bank_admin(): void {
        add_action('admin_menu', static function (): void {
            add_submenu_page(
                'tools.php',
                'Interview Practice Questions',
                'Interview Questions',
                'manage_options',
                'svip-question-bank',
                [self::class, 'render_bank_admin']
            );
        });
        add_action('admin_post_svip_bank_add', [self::class, 'handle_bank_add']);
        add_action('admin_post_svip_bank_delete', [self::class, 'handle_bank_delete']);
    }

    public static function render_bank_admin(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        $counts = \SVIP_Bank::counts();
        $tracks = \SVIP_Bank::tracks();
        echo '<div class="wrap"><h1>Interview Practice Questions</h1>';
        echo '<p>Questions in the bank, by track. Add your own below; new questions join the rotation immediately.</p>';
        echo '<table class="widefat striped" style="max-width:520px"><thead><tr><th>Track</th><th>Questions</th></tr></thead><tbody>';
        foreach ($tracks as $slug => $label) {
            echo '<tr><td>' . esc_html($label) . '</td><td>' . (int) ($counts[$slug] ?? 0) . '</td></tr>';
        }
        echo '</tbody></table>';
        echo '<h2>Add a question</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('svip_bank_add');
        echo '<input type="hidden" name="action" value="svip_bank_add">';
        echo '<table class="form-table">';
        echo '<tr><th>Track</th><td><select name="track">';
        foreach ($tracks as $slug => $label) {
            echo '<option value="' . esc_attr($slug) . '">' . esc_html($label) . '</option>';
        }
        echo '</select></td></tr>';
        echo '<tr><th>Level</th><td><select name="level"><option value="all">All levels</option>';
        foreach (\SVIP_Bank::levels() as $slug => $label) {
            echo '<option value="' . esc_attr($slug) . '">' . esc_html($label) . '</option>';
        }
        echo '</select></td></tr>';
        echo '<tr><th>Type</th><td><select name="type"><option value="behavioural">Behavioural</option><option value="technical">Technical</option><option value="role">Role</option></select></td></tr>';
        echo '<tr><th>Topic</th><td><input type="text" name="topic" class="regular-text" placeholder="For example: sql joins"></td></tr>';
        echo '<tr><th>Question</th><td><textarea name="question" class="large-text" rows="3" required></textarea></td></tr>';
        echo '<tr><th>What a strong answer covers</th><td><textarea name="strong" class="large-text" rows="3"></textarea></td></tr>';
        echo '</table>';
        submit_button('Add question');
        echo '</form>';
        $custom = array_filter(\SVIP_Bank::all(), static fn($q) => !empty($q['custom']));
        if ($custom) {
            echo '<h2>Your added questions</h2><table class="widefat striped"><thead><tr><th>Track</th><th>Question</th><th></th></tr></thead><tbody>';
            foreach ($custom as $q) {
                $url = wp_nonce_url(admin_url('admin-post.php?action=svip_bank_delete&id=' . rawurlencode((string) $q['id'])), 'svip_bank_delete');
                echo '<tr><td>' . esc_html($tracks[$q['track']] ?? $q['track']) . '</td><td>' . esc_html((string) $q['question']) . '</td>'
                    . '<td><a href="' . esc_url($url) . '">Delete</a></td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }

    public static function handle_bank_add(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        check_admin_referer('svip_bank_add');
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked above.
        $track = isset($_POST['track']) ? sanitize_key((string) $_POST['track']) : 'general';
        $level = isset($_POST['level']) ? sanitize_key((string) $_POST['level']) : 'all';
        $type = isset($_POST['type']) ? sanitize_key((string) $_POST['type']) : 'role';
        $topic = isset($_POST['topic']) ? sanitize_text_field(wp_unslash((string) $_POST['topic'])) : '';
        $question = isset($_POST['question']) ? sanitize_textarea_field(wp_unslash((string) $_POST['question'])) : '';
        $strong = isset($_POST['strong']) ? sanitize_textarea_field(wp_unslash((string) $_POST['strong'])) : '';
        // phpcs:enable
        if (!isset(\SVIP_Bank::tracks()[$track])) {
            $track = 'general';
        }
        if (!in_array($level, ['all', 'entry', 'mid', 'senior'], true)) {
            $level = 'all';
        }
        if (!in_array($type, ['behavioural', 'technical', 'role'], true)) {
            $type = 'role';
        }
        if (trim($question) !== '') {
            \SVIP_Bank::add_custom([
                'track' => $track,
                'level' => $level,
                'type' => $type,
                'topic' => mb_substr($topic !== '' ? $topic : 'role skills', 0, 60),
                'question' => mb_substr(trim($question), 0, 500),
                'strong' => mb_substr(trim($strong), 0, 600),
            ]);
        }
        wp_safe_redirect(admin_url('tools.php?page=svip-question-bank'));
        exit;
    }

    public static function handle_bank_delete(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        check_admin_referer('svip_bank_delete');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked above.
        $id = isset($_GET['id']) ? sanitize_text_field(wp_unslash((string) $_GET['id'])) : '';
        \SVIP_Bank::delete_custom($id);
        wp_safe_redirect(admin_url('tools.php?page=svip-question-bank'));
        exit;
    }
}

Plugin::boot();
