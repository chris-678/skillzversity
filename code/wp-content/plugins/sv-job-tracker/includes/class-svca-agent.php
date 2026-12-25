<?php
/**
 * AI Career Agent layer on top of the Job Tracker.
 *
 * The agent watches the same public job boards the Resume Builder and
 * Tracker fits panel use (Himalayas, MyJobMag, Arbeitnow, RemoteOK),
 * with the same eligibility honesty layer. Found jobs land in an
 * approval queue inside the Tracker with an explainable match score.
 * The user approves, skips or saves for later, then reviews and
 * submits every application themselves on the employer site.
 *
 * Hard boundaries: the agent never submits applications, never
 * creates accounts on job boards and never messages employers.
 * There is no auto-apply here, by design.
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVCA_Agent {

    public const PAGE_SLUG = 'tools/career-agent';
    public const CRON_HOOK = 'svca_agent_scans';
    public const PARTNER_OPTION = 'svca_partner_stats';
    private const QUEUE_CAP = 20;          // pending approval queue cap per user
    private const ANALYSE_PER_SCAN = 5;    // AI analyses per scan, cost guard
    private const DIGEST_MAX = 5;          // matches listed per digest email
    private const MANUAL_SCANS_PER_DAY = 2;
    private const TOTAL_SCANS_PER_DAY = 4;
    private const SOURCES = ['Himalayas', 'MyJobMag', 'Arbeitnow', 'RemoteOK'];
    private const SKIP_REASONS = ['not_my_role', 'location', 'pay', 'level', 'company', 'already_applied', 'other'];

    public static function boot(): void {
        add_shortcode('sv_career_agent', [self::class, 'shortcode']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
        add_filter('sv_seo_title', [self::class, 'seo_title'], 21);
        add_filter('sv_seo_description', [self::class, 'seo_description'], 21);
        add_action('wp_head', [self::class, 'og_image_dims'], 5);
        add_action(self::CRON_HOOK, [self::class, 'run_scheduled']);
        add_action('init', [self::class, 'maybe_schedule'], 20);
        foreach (['bootstrap', 'save_setup', 'scan_now', 'queue_action', 'pause', 'delete_agent', 'test_digest'] as $action) {
            add_action('wp_ajax_svca_' . $action, [self::class, 'ajax_' . $action]);
            add_action('wp_ajax_nopriv_svca_' . $action, [self::class, 'ajax_' . $action]);
        }
        add_action('admin_post_svca_pause', [self::class, 'handle_pause_link']);
        add_action('admin_post_nopriv_svca_pause', [self::class, 'handle_pause_link']);
        add_action('admin_post_svca_export', [self::class, 'handle_export']);
        add_action('admin_post_nopriv_svca_export', [self::class, 'handle_export']);
        self::register_admin();
    }

    public static function maybe_schedule(): void {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 900, 'hourly', self::CRON_HOOK);
        }
    }

    public static function tool_url(): string {
        $page = get_page_by_path(self::PAGE_SLUG);
        return $page ? get_permalink($page) : home_url('/tools/career-agent/');
    }

    private static function is_agent_page(): bool {
        if (!is_page()) {
            return false;
        }
        $page = get_page_by_path(self::PAGE_SLUG);
        return $page && (int) get_queried_object_id() === (int) $page->ID;
    }

    private static function is_tracker_page(): bool {
        if (!is_page()) {
            return false;
        }
        $page = get_page_by_path('tools/job-tracker');
        return $page && (int) get_queried_object_id() === (int) $page->ID;
    }

    // ------------------------------------------------------------ settings

    public static function defaults(): array {
        return [
            'enabled' => false,
            'paused' => false,
            'track' => '',
            'trackLabel' => '',
            'location' => '',
            'remotePref' => 'any',
            'level' => 'entry',
            'salaryFloor' => '',
            'threshold' => 60,
            'frequency' => 'daily',
            'alerts' => true,
            'partner' => '',
            'lastScanAt' => '',
            'lastDigestAt' => '',
            'scans' => ['date' => '', 'manual' => 0, 'total' => 0],
            'log' => [],
            'seen' => [],
            'skipReasons' => [],
            'createdAt' => '',
        ];
    }

    public static function settings(array $profile): array {
        $agent = is_array($profile['agent'] ?? null) ? $profile['agent'] : [];
        unset($agent['approvalQueue']); // v1.0 placeholder, queue lives in job rows now
        return array_merge(self::defaults(), $agent);
    }

    private static function tracks(): array {
        if (class_exists('SVIP_Bank')) {
            return SVIP_Bank::groups();
        }
        return ['Any Job' => ['general' => 'General Interview']];
    }

    private static function track_label(string $slug): string {
        foreach (self::tracks() as $group) {
            if (isset($group[$slug])) {
                return (string) $group[$slug];
            }
        }
        return '';
    }

    // -------------------------------------------------------------- assets

    public static function enqueue(): void {
        if (!self::is_agent_page() && !self::is_tracker_page()) {
            return;
        }
        $base = plugin_dir_url(dirname(__FILE__));
        $version = \Skillzversity\JobTracker\VERSION;
        wp_enqueue_style('svjt', $base . 'assets/svjt.css', [], $version);
        wp_enqueue_style('svca', $base . 'assets/svca.css', ['svjt'], $version);
        wp_enqueue_script('svca', $base . 'assets/svca.js', [], $version, true);
        wp_localize_script('svca', 'SVCA', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'exportUrl' => admin_url('admin-post.php'),
            'nonce' => wp_create_nonce(\Skillzversity\JobTracker\NONCE),
            'isGuest' => !is_user_logged_in(),
            'onTrackerPage' => self::is_tracker_page(),
            'loginUrl' => add_query_arg('svjt_notice', '1', wp_login_url(self::tool_url())),
            'registerUrl' => add_query_arg('redirect_to', self::tool_url(), wp_registration_url()),
            'trackerUrl' => home_url('/tools/job-tracker/'),
            'resumeBuilderUrl' => home_url('/tools/resume-builder/?from=career-agent'),
            'interviewUrl' => home_url('/tools/interview-practice/?from=career-agent'),
            'trackGroups' => self::tracks(),
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public partner tag, aggregate stats only.
            'partner' => isset($_GET['partner']) ? SVJT_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_GET['partner']))) : '',
        ]);
    }

    public static function seo_title(string $built): string {
        return self::is_agent_page() ? 'AI Career Agent — Job Alerts Matched to Your Resume | Skillzversity Career Tools' : $built;
    }

    public static function seo_description(string $desc): string {
        return self::is_agent_page()
            ? 'Your AI Career Agent watches public job boards for roles that match your resume, scores every match honestly and queues them for your approval with a tailor checklist and cover letter draft. You review and submit every application yourself. Free for students.'
            : $desc;
    }

    public static function og_image_dims(): void {
        if (!self::is_agent_page()) {
            return;
        }
        echo '<meta property="og:image:width" content="1200" />' . "\n";
        echo '<meta property="og:image:height" content="630" />' . "\n";
        echo '<meta property="og:image:type" content="image/jpeg" />' . "\n";
    }

    public static function shortcode(): string {
        $guest = !is_user_logged_in();
        ob_start();
        ?>
        <div class="svjt-app svca-app" id="svca-app">
          <header class="svjt-hero">
            <p class="svjt-eyebrow"><a href="<?php echo esc_url(home_url('/career-tools/')); ?>">Skillzversity Career Tools</a></p>
            <h2 class="svjt-hero-title">Your agent watches. You decide.</h2>
            <p class="svjt-sub">Set up your AI Career Agent once. It watches public job boards for roles that match your resume, scores every match honestly, and queues the best ones for your approval with a tailor checklist and cover letter draft ready.</p>
            <?php if ($guest) : ?><p class="svjt-free-pill">Free for students — see how it works below</p><?php else : ?><p class="svjt-free-pill">Free for Skillzversity students</p><?php endif; ?>
            <p class="svjt-boundary">You stay in control: your agent finds and prepares, and you review and submit every application yourself on the employer site. It never applies for you, never creates accounts and never messages employers.</p>
          </header>
          <p class="svjt-tools-row">
            <button type="button" class="svjt-link" id="svca-large-text" aria-pressed="false">Larger text</button>
          </p>
          <div id="svca-panel" aria-live="polite">
            <section class="svjt-card"><p>Loading your agent…</p></section>
          </div>
          <footer class="svjt-foot">
            <p>Skillzversity · Learn the skills the future pays for.</p>
            <p class="svjt-roadmap">Career Tools: <a href="<?php echo esc_url(home_url('/tools/resume-builder/')); ?>">AI Resume Builder</a> · <a href="<?php echo esc_url(home_url('/tools/interview-practice/')); ?>">AI Interview Practice Studio</a> · <a href="<?php echo esc_url(home_url('/tools/job-tracker/')); ?>">AI Job Match and Application Tracker</a> · AI Career Agent</p>
          </footer>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    // --------------------------------------------------------------- state

    private static function present_settings(array $agent): array {
        return [
            'enabled' => !empty($agent['enabled']),
            'paused' => !empty($agent['paused']),
            'track' => (string) $agent['track'],
            'trackLabel' => (string) $agent['trackLabel'],
            'location' => (string) $agent['location'],
            'remotePref' => (string) $agent['remotePref'],
            'level' => (string) $agent['level'],
            'salaryFloor' => (string) $agent['salaryFloor'],
            'threshold' => (int) $agent['threshold'],
            'frequency' => (string) $agent['frequency'],
            'alerts' => !empty($agent['alerts']),
            'lastScanAt' => (string) $agent['lastScanAt'],
            'log' => array_slice(array_values((array) $agent['log']), 0, 8),
            'sources' => self::SOURCES,
        ];
    }

    private static function sample_queue(): array {
        return [
            [
                'id' => 'sample1', 'sample' => true, 'source' => 'agent',
                'title' => 'Junior Data Analyst', 'company' => 'Sample company',
                'location' => 'Remote, Canada', 'eligibility' => 'Remote role. Listing states Canada.',
                'url' => '', 'deadline' => '', 'status' => 'queue',
                'match' => [
                    'score' => 78,
                    'matched' => [['term' => 'excel', 'importance' => 'must'], ['term' => 'pivot tables', 'importance' => 'must'], ['term' => 'reporting', 'importance' => 'nice']],
                    'missing' => [['term' => 'sql joins', 'importance' => 'must']],
                    'checklist' => ['Move your Excel reporting bullet to the top of your resume.', 'Add one true number from your reporting work.'],
                    'coverLetter' => '', 'gaps' => [],
                ],
                'reasons' => ['Matches your Excel and pivot tables', 'In your field'],
                'boardSource' => 'Himalayas', 'datePosted' => '', 'createdAt' => '',
            ],
            [
                'id' => 'sample2', 'sample' => true, 'source' => 'agent',
                'title' => 'Customer Service Representative', 'company' => 'Sample company',
                'location' => 'Toronto, Ontario', 'eligibility' => 'On-site role. Listing states Toronto, Canada.',
                'url' => '', 'deadline' => '', 'status' => 'queue',
                'match' => [
                    'score' => 64,
                    'matched' => [['term' => 'customer service', 'importance' => 'must'], ['term' => 'communication', 'importance' => 'nice']],
                    'missing' => [['term' => 'crm software', 'importance' => 'nice']],
                    'checklist' => ['Name the support tools you have really used.'],
                    'coverLetter' => '', 'gaps' => [],
                ],
                'reasons' => ['Matches your customer service experience'],
                'boardSource' => 'Arbeitnow', 'datePosted' => '', 'createdAt' => '',
            ],
        ];
    }

    private static function state_payload(int $uid): array {
        $profile = \Skillzversity\JobTracker\Plugin::load_profile($uid);
        $agent = self::settings($profile);
        $jobs = \Skillzversity\JobTracker\Plugin::load_jobs($uid);
        $queue = [];
        foreach ($jobs as $job) {
            if (($job['status'] ?? '') === 'queue') {
                $queue[] = \Skillzversity\JobTracker\Plugin::present_job($job);
            }
        }
        usort($queue, static fn($a, $b) => ((int) ($b['match']['score'] ?? 0)) <=> ((int) ($a['match']['score'] ?? 0)));
        return [
            'nonce' => wp_create_nonce(\Skillzversity\JobTracker\NONCE),
            'isGuest' => false,
            'hasResume' => mb_strlen(trim((string) ($profile['resumeText'] ?? ''))) >= 80,
            'targetRole' => (string) ($profile['targetRole'] ?? ''),
            'profileLocation' => (string) ($profile['location'] ?? ''),
            'agent' => self::present_settings($agent),
            'queue' => $queue,
        ];
    }

    private static function guest_payload(): array {
        return [
            'nonce' => wp_create_nonce(\Skillzversity\JobTracker\NONCE),
            'isGuest' => true,
            'hasResume' => false,
            'targetRole' => '',
            'profileLocation' => '',
            'agent' => self::present_settings(self::defaults()),
            'queue' => self::sample_queue(),
            'sample' => true,
        ];
    }

    private static function guard(): int {
        check_ajax_referer(\Skillzversity\JobTracker\NONCE, 'nonce');
        return get_current_user_id();
    }

    public static function ajax_bootstrap(): void {
        $uid = get_current_user_id();
        if (!$uid) {
            wp_send_json_success(self::guest_payload());
        }
        wp_send_json_success(self::state_payload($uid));
    }

    // --------------------------------------------------------------- setup

    public static function ajax_save_setup(): void {
        $uid = self::guard();
        if (!$uid) {
            wp_send_json_error(['message' => 'Create a free account to turn your agent on. It keeps working while you sleep, so it needs your account.'], 401);
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
        $track = isset($_POST['track']) ? sanitize_key((string) $_POST['track']) : '';
        $location = isset($_POST['location']) ? sanitize_text_field(wp_unslash((string) $_POST['location'])) : '';
        $remotePref = isset($_POST['remotePref']) ? sanitize_key((string) $_POST['remotePref']) : 'any';
        $level = isset($_POST['level']) ? sanitize_key((string) $_POST['level']) : 'entry';
        $salaryFloor = isset($_POST['salaryFloor']) ? sanitize_text_field(wp_unslash((string) $_POST['salaryFloor'])) : '';
        $threshold = isset($_POST['threshold']) ? (int) $_POST['threshold'] : 60;
        $frequency = isset($_POST['frequency']) ? sanitize_key((string) $_POST['frequency']) : 'daily';
        $alerts = isset($_POST['alerts']) ? (bool) (int) $_POST['alerts'] : true;
        $resume = isset($_POST['resumeText']) ? sanitize_textarea_field(wp_unslash((string) $_POST['resumeText'])) : '';
        $partner = isset($_POST['partner']) ? SVJT_Partner::sanitize_code(sanitize_text_field(wp_unslash((string) $_POST['partner']))) : '';
        // phpcs:enable
        $label = self::track_label($track);
        if ($label === '') {
            wp_send_json_error(['message' => 'Pick your target job from the suggestions, so your agent knows what to watch for.']);
        }
        if (!in_array($remotePref, ['any', 'remote', 'onsite', 'hybrid'], true)) {
            $remotePref = 'any';
        }
        if (!in_array($level, ['entry', 'mid', 'senior'], true)) {
            $level = 'entry';
        }
        if (!in_array($frequency, ['instant', 'daily', 'weekly'], true)) {
            $frequency = 'daily';
        }
        $threshold = max(30, min(95, $threshold));
        $salaryFloor = mb_substr(trim($salaryFloor), 0, 40);

        $profile = \Skillzversity\JobTracker\Plugin::load_profile($uid);
        if (mb_strlen(trim($resume)) >= 80) {
            $profile['resumeText'] = mb_substr(trim($resume), 0, 30000);
            $profile['resumeSource'] = 'paste';
        }
        if (mb_strlen(trim((string) ($profile['resumeText'] ?? ''))) < 80) {
            wp_send_json_error(['message' => 'Your agent needs your resume to score matches honestly. Paste it here, or build one free in the AI Resume Builder first.']);
        }
        $agent = self::settings($profile);
        $wasEnabled = !empty($agent['enabled']);
        $agent['enabled'] = true;
        $agent['paused'] = false;
        $agent['track'] = $track;
        $agent['trackLabel'] = $label;
        $agent['location'] = mb_substr(trim($location), 0, 120);
        $agent['remotePref'] = $remotePref;
        $agent['level'] = $level;
        $agent['salaryFloor'] = $salaryFloor;
        $agent['threshold'] = $threshold;
        $agent['frequency'] = $frequency;
        $agent['alerts'] = $alerts;
        if ($partner !== '' && ($agent['partner'] ?? '') === '') {
            $agent['partner'] = $partner;
        }
        if (($profile['partner'] ?? '') === '' && $partner !== '') {
            $profile['partner'] = $partner;
        }
        if (empty($agent['createdAt'])) {
            $agent['createdAt'] = current_time('mysql');
        }
        $profile['agent'] = $agent;
        if (trim((string) ($profile['targetRole'] ?? '')) === '') {
            $profile['targetRole'] = $label;
        }
        if (trim((string) ($profile['location'] ?? '')) === '' && $agent['location'] !== '') {
            $profile['location'] = $agent['location'];
        }
        \Skillzversity\JobTracker\Plugin::save_profile($uid, $profile);
        if (!$wasEnabled && !empty($agent['partner'])) {
            self::partner_record((string) $agent['partner'], 'agents');
        }
        $payload = self::state_payload($uid);
        $payload['notice'] = $wasEnabled
            ? 'Agent settings saved. Your next scan uses the new settings.'
            : 'Your agent is on. Press Scan now for your first matches, or let the scheduled scans run.';
        wp_send_json_success($payload);
    }

    public static function ajax_pause(): void {
        $uid = self::guard();
        if (!$uid) {
            wp_send_json_error(['message' => 'Log in to manage your agent.'], 401);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
        $paused = isset($_POST['paused']) ? (bool) (int) $_POST['paused'] : true;
        $profile = \Skillzversity\JobTracker\Plugin::load_profile($uid);
        $agent = self::settings($profile);
        $agent['paused'] = $paused;
        if (!$paused) {
            $agent['enabled'] = true;
        }
        $profile['agent'] = $agent;
        \Skillzversity\JobTracker\Plugin::save_profile($uid, $profile);
        $payload = self::state_payload($uid);
        $payload['notice'] = $paused
            ? 'Agent paused. No scans and no alert emails until you resume. Nothing was deleted.'
            : 'Agent resumed. Scheduled scans are back on.';
        wp_send_json_success($payload);
    }

    /** One-tap pause from a digest email. The unsub token is the credential. */
    public static function handle_pause_link(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token is the credential.
        $token = isset($_REQUEST['token']) ? sanitize_text_field(wp_unslash((string) $_REQUEST['token'])) : '';
        $done = false;
        if (preg_match('/^[a-f0-9]{48}$/', $token)) {
            global $wpdb;
            $uid = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT user_id FROM ' . \Skillzversity\JobTracker\Plugin::profiles_table() . ' WHERE unsub_token = %s',
                $token
            ));
            if ($uid > 0) {
                $profile = \Skillzversity\JobTracker\Plugin::load_profile($uid);
                $agent = self::settings($profile);
                $agent['paused'] = true;
                $agent['alerts'] = false;
                $profile['agent'] = $agent;
                \Skillzversity\JobTracker\Plugin::save_profile($uid, $profile);
                $done = true;
            }
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            status_header($done ? 200 : 400);
            echo $done ? 'Agent paused.' : 'That link was not recognised.';
            exit;
        }
        wp_die(
            $done
                ? 'Your Career Agent is paused. No scans and no alert emails until you resume it in your tracker. Nothing was deleted.'
                : 'That pause link was not recognised. Open your Career Agent page and use the pause switch there.',
            'Skillzversity Career Agent',
            ['response' => $done ? 200 : 400]
        );
    }

    /** Called by the Tracker unsubscribe handler so one click stops agent mail too. */
    public static function pause_for_unsubscribe(int $uid): void {
        $profile = \Skillzversity\JobTracker\Plugin::load_profile($uid);
        $agent = self::settings($profile);
        if (!empty($agent['enabled'])) {
            $agent['paused'] = true;
            $agent['alerts'] = false;
            $profile['agent'] = $agent;
            \Skillzversity\JobTracker\Plugin::save_profile($uid, $profile);
        }
    }

    public static function ajax_delete_agent(): void {
        $uid = self::guard();
        if (!$uid) {
            wp_send_json_error(['message' => 'Log in to manage your agent.'], 401);
        }
        global $wpdb;
        $wpdb->delete(\Skillzversity\JobTracker\Plugin::jobs_table(), ['user_id' => $uid, 'status' => 'queue']);
        $wpdb->delete(\Skillzversity\JobTracker\Plugin::jobs_table(), ['user_id' => $uid, 'status' => 'skipped']);
        $profile = \Skillzversity\JobTracker\Plugin::load_profile($uid);
        $profile['agent'] = self::defaults();
        \Skillzversity\JobTracker\Plugin::save_profile($uid, $profile);
        $payload = self::state_payload($uid);
        $payload['notice'] = 'Agent deleted. Your settings, queue and skipped list are gone. Your tracker jobs stay.';
        wp_send_json_success($payload);
    }

    public static function handle_export(): void {
        if (!is_user_logged_in()) {
            wp_safe_redirect(add_query_arg('svjt_notice', '1', wp_login_url(self::tool_url())));
            exit;
        }
        check_admin_referer(\Skillzversity\JobTracker\NONCE);
        $uid = get_current_user_id();
        $profile = \Skillzversity\JobTracker\Plugin::load_profile($uid);
        $agent = self::settings($profile);
        unset($agent['seen']);
        $jobs = \Skillzversity\JobTracker\Plugin::load_jobs($uid);
        $queue = [];
        foreach ($jobs as $job) {
            if (in_array(($job['status'] ?? ''), ['queue', 'skipped'], true)) {
                $queue[] = \Skillzversity\JobTracker\Plugin::present_job($job);
            }
        }
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="skillzversity-career-agent.json"');
        echo wp_json_encode([
            'exportedAt' => current_time('mysql'),
            'agent' => self::present_settings($agent),
            'queueAndSkipped' => $queue,
        ], JSON_PRETTY_PRINT);
        exit;
    }

    // ---------------------------------------------------------------- scan

    private static function log_entry(array $agent, string $message): array {
        $log = array_values((array) ($agent['log'] ?? []));
        array_unshift($log, ['at' => current_time('mysql'), 'message' => $message]);
        $agent['log'] = array_slice($log, 0, 20);
        return $agent;
    }

    private static function salary_below_floor(string $posting, string $floor): bool {
        $floorNum = (float) preg_replace('/[^0-9.]/', '', $floor);
        if ($floorNum <= 0) {
            return false;
        }
        if (!preg_match_all('/\$\s?([0-9]{2,3}(?:,[0-9]{3})+|[0-9]{4,6})(?:\s?(?:-|to)\s?\$?\s?([0-9]{2,3}(?:,[0-9]{3})+|[0-9]{4,6}))?/', $posting, $m)) {
            return false; // no stated pay, never guess
        }
        $top = 0.0;
        foreach ($m[1] as $i => $low) {
            $hi = ($m[2][$i] ?? '') !== '' ? $m[2][$i] : $low;
            $top = max($top, (float) str_replace(',', '', $hi));
        }
        // Yearly-looking figures only; hourly figures are left alone.
        return $top >= 10000 && $top < $floorNum;
    }

    private static function remote_ok(array $fit, string $pref): bool {
        if ($pref === 'any') {
            return true;
        }
        $hay = strtolower((string) ($fit['location'] ?? '') . ' ' . (string) ($fit['eligibilityLabel'] ?? '') . ' ' . implode(' ', (array) ($fit['reasons'] ?? [])));
        $isRemote = str_contains($hay, 'remote');
        $isHybrid = str_contains($hay, 'hybrid');
        if ($pref === 'remote') {
            return $isRemote;
        }
        if ($pref === 'hybrid') {
            return $isHybrid || $isRemote;
        }
        return !$isRemote || $isHybrid; // onsite preference
    }

    /**
     * One scan for one user. Returns a summary array, or WP_Error with
     * a plain message. Queues only new, eligible matches at or above
     * the user threshold. Never pads the queue.
     */
    public static function scan(int $uid, string $trigger): array|\WP_Error {
        $profile = \Skillzversity\JobTracker\Plugin::load_profile($uid);
        $agent = self::settings($profile);
        if (empty($agent['enabled'])) {
            return new \WP_Error('svca_off', 'Your agent is not set up yet. Choose your target job and turn it on first.');
        }
        if (!empty($agent['paused'])) {
            return new \WP_Error('svca_paused', 'Your agent is paused. Resume it to scan again.');
        }
        $resume = trim((string) ($profile['resumeText'] ?? ''));
        if (mb_strlen($resume) < 80) {
            return new \WP_Error('svca_no_resume', 'Your agent needs your resume to score matches honestly. Add it in setup first.');
        }
        $today = current_time('Y-m-d');
        $scans = is_array($agent['scans'] ?? null) ? $agent['scans'] : ['date' => '', 'manual' => 0, 'total' => 0];
        if (($scans['date'] ?? '') !== $today) {
            $scans = ['date' => $today, 'manual' => 0, 'total' => 0];
        }
        if ($trigger === 'manual' && (int) $scans['manual'] >= self::MANUAL_SCANS_PER_DAY) {
            return new \WP_Error('svca_limit', 'You have used your ' . self::MANUAL_SCANS_PER_DAY . ' manual scans for today. Scheduled scans keep running, and manual scans reset tomorrow.');
        }
        if ((int) $scans['total'] >= self::TOTAL_SCANS_PER_DAY) {
            return new \WP_Error('svca_limit', 'Your agent has scanned ' . self::TOTAL_SCANS_PER_DAY . ' times today, the daily limit that keeps matching careful. It scans again tomorrow.');
        }
        if (!class_exists('SVRB_Jobs')) {
            return new \WP_Error('svca_no_source', 'Job listings are not available right now. Your agent will try again on the next scheduled scan.');
        }

        $jobs = \Skillzversity\JobTracker\Plugin::load_jobs($uid);
        $known = [];
        $queueCount = 0;
        foreach ($jobs as $job) {
            $ext = (string) ($job['externalId'] ?? '');
            if ($ext !== '') {
                $known[$ext] = true;
            }
            if (!empty($job['url'])) {
                $known[md5((string) $job['url'])] = true;
            }
            if (($job['status'] ?? '') === 'queue') {
                $queueCount++;
            }
        }
        foreach ((array) $agent['seen'] as $hash) {
            $known[(string) $hash] = true;
        }

        $location = trim((string) $agent['location']) !== '' ? (string) $agent['location'] : (string) ($profile['location'] ?? '');
        $row = ['original_text' => $resume, 'job_description' => ''];
        $presented = [
            'hasJob' => false,
            'scoreAfter' => null,
            'result' => [
                'resume' => ['skills' => [], 'location' => $location],
                'jobTitle' => (string) $agent['trackLabel'],
                'keywords' => [],
                'gaps' => ['groups' => []],
            ],
        ];
        try {
            $result = SVRB_Jobs::for_translation($row, $presented);
        } catch (\Throwable $e) {
            $agent = self::log_entry($agent, 'Scan could not reach the job boards. It will try again on the next scheduled scan.');
            $profile['agent'] = $agent;
            \Skillzversity\JobTracker\Plugin::save_profile($uid, $profile);
            return new \WP_Error('svca_source_down', 'The job boards could not be reached just now. Your agent logged it and will try again on the next scheduled scan.');
        }
        $sources = is_array($result['sources'] ?? null) ? $result['sources'] : [];
        $checked = [];
        foreach (self::SOURCES as $name) {
            $checked[] = $name . ' (' . (int) ($sources[$name] ?? 0) . ' listings)';
        }
        $candidates = array_values((array) ($result['fits'] ?? []));
        if (($agent['level'] ?? '') === 'senior') {
            $candidates = array_merge($candidates, array_values((array) ($result['stretch'] ?? [])));
        }
        $scanned = count($candidates) + (int) ($result['excludedByEligibility'] ?? 0);

        // Prefer titles that name the target track, keep board order otherwise.
        $trackWords = array_filter(explode(' ', strtolower((string) $agent['trackLabel'])), static fn($w) => strlen($w) > 3);
        usort($candidates, static function ($a, $b) use ($trackWords) {
            $hit = static function ($job) use ($trackWords) {
                $title = strtolower((string) ($job['title'] ?? ''));
                foreach ($trackWords as $w) {
                    if (str_contains($title, $w)) {
                        return 1;
                    }
                }
                return 0;
            };
            return $hit($b) <=> $hit($a);
        });

        $threshold = (int) $agent['threshold'];
        $queued = [];
        $analysed = 0;
        $belowThreshold = 0;
        $filtered = 0;
        $duplicates = 0;
        foreach ($candidates as $fit) {
            if ($analysed >= self::ANALYSE_PER_SCAN || $queueCount + count($queued) >= self::QUEUE_CAP) {
                break;
            }
            $url = (string) ($fit['url'] ?? '');
            if ($url === '') {
                continue;
            }
            $hash = md5($url);
            if (isset($known[$hash])) {
                $duplicates++;
                continue;
            }
            if (!self::remote_ok($fit, (string) $agent['remotePref'])) {
                $filtered++;
                continue;
            }
            $posting = '';
            $fetched = \Skillzversity\JobTracker\Plugin::fetch_posting($url);
            if (!is_wp_error($fetched)) {
                $posting = (string) $fetched;
            }
            if (mb_strlen(trim($posting)) < 200) {
                $posting = trim((string) $fit['title'] . "\n" . (string) $fit['company'] . "\n" . (string) ($fit['location'] ?? '') . "\n" . (string) ($fit['eligibilityLabel'] ?? ''));
            }
            if (self::salary_below_floor($posting, (string) $agent['salaryFloor'])) {
                $filtered++;
                $agent['seen'][] = $hash;
                continue;
            }
            $analysed++;
            $analysis = SVJT_AI::analyse(mb_substr($posting, 0, 16000), $resume, (string) $agent['trackLabel']);
            $agent['seen'][] = $hash;
            if (is_wp_error($analysis)) {
                continue;
            }
            $match = SVJT_AI::match($resume, (array) $analysis['requirements']);
            $score = $match['score'];
            if ($score === null || $score < $threshold) {
                $belowThreshold++;
                continue;
            }
            $gaps = [];
            foreach (array_slice((array) $analysis['gapTopics'], 0, 3) as $topic) {
                $resolved = class_exists('SVIP_Gaps') ? SVIP_Gaps::resolve((string) $topic) : null;
                $gaps[] = ['topic' => (string) $topic, 'course' => $resolved, 'catalogueUrl' => 'https://skillzversity.com/courses/'];
            }
            $now = current_time('mysql');
            $job = [
                'id' => 0,
                'source' => 'agent',
                'externalId' => $hash,
                'title' => $analysis['title'] !== '' ? $analysis['title'] : (string) $fit['title'],
                'company' => $analysis['company'] !== '' ? $analysis['company'] : (string) $fit['company'],
                'location' => $analysis['location'] !== '' ? $analysis['location'] : (string) ($fit['location'] ?? ''),
                'eligibility' => (string) ($fit['eligibilityLabel'] ?? ''),
                'url' => $url,
                'posting' => mb_substr($posting, 0, 16000),
                'deadline' => (string) $analysis['deadline'],
                'requirements' => array_values((array) $analysis['requirements']),
                'match' => [
                    'score' => $score,
                    'matched' => array_values((array) $match['matched']),
                    'missing' => array_values((array) $match['missing']),
                    'checklist' => array_values((array) $analysis['checklist']),
                    'coverLetter' => (string) $analysis['coverLetter'],
                    'gaps' => $gaps,
                ],
                'status' => 'queue',
                'history' => [['status' => 'queue', 'at' => $now]],
                'notes' => '',
                'partner' => (string) ($agent['partner'] ?? ''),
                'boardSource' => (string) ($fit['source'] ?? ''),
                'datePosted' => (string) ($fit['datePosted'] ?? ''),
                'reasons' => array_values((array) ($fit['reasons'] ?? [])),
                'createdAt' => $now,
                'updatedAt' => $now,
                'appliedAt' => '',
                'followupAt' => '',
                'remindersSent' => ['deadline' => false, 'followup' => false],
            ];
            $job['id'] = \Skillzversity\JobTracker\Plugin::insert_job($uid, $job);
            $known[$hash] = true;
            $queued[] = $job;
        }

        $agent['seen'] = array_slice(array_values(array_unique((array) $agent['seen'])), -300);
        $scans['total'] = (int) $scans['total'] + 1;
        if ($trigger === 'manual') {
            $scans['manual'] = (int) $scans['manual'] + 1;
        }
        $agent['scans'] = $scans;
        $agent['lastScanAt'] = current_time('mysql');
        $message = 'Checked ' . implode(', ', $checked) . '. '
            . $scanned . ' roles considered, ' . $analysed . ' scored against your resume, '
            . count($queued) . ' new ' . (count($queued) === 1 ? 'match' : 'matches') . ' at or above your ' . $threshold . ' threshold queued for approval.';
        if ($belowThreshold > 0) {
            $message .= ' ' . $belowThreshold . ' scored below your threshold and were left out.';
        }
        if ($duplicates > 0) {
            $message .= ' ' . $duplicates . ' already in your tracker or seen before.';
        }
        if ((int) ($result['excludedByEligibility'] ?? 0) > 0) {
            $message .= ' ' . (int) $result['excludedByEligibility'] . ' state another country only, so they were excluded.';
        }
        $agent = self::log_entry($agent, $message);
        $profile['agent'] = $agent;
        \Skillzversity\JobTracker\Plugin::save_profile($uid, $profile);

        if (!empty($queued) && !empty($agent['partner'])) {
            foreach ($queued as $job) {
                self::partner_record((string) $agent['partner'], 'matches');
            }
        }
        if (!empty($queued) && !empty($agent['alerts'])) {
            $due = $trigger !== 'manual' || ($agent['frequency'] ?? '') === 'instant';
            if ($due) {
                self::send_digest($uid, $queued);
            }
        }
        return [
            'queued' => count($queued),
            'analysed' => $analysed,
            'scanned' => $scanned,
            'belowThreshold' => $belowThreshold,
            'message' => $message,
        ];
    }

    public static function ajax_scan_now(): void {
        $uid = self::guard();
        if (!$uid) {
            wp_send_json_error(['message' => 'Create a free account to turn your agent on. It keeps working while you sleep, so it needs your account.'], 401);
        }
        $summary = self::scan($uid, 'manual');
        if (is_wp_error($summary)) {
            wp_send_json_error(['message' => $summary->get_error_message()]);
        }
        $payload = self::state_payload($uid);
        $payload['notice'] = $summary['queued'] > 0
            ? 'Scan done. ' . $summary['queued'] . ' new ' . ($summary['queued'] === 1 ? 'match is' : 'matches are') . ' waiting in your approval queue.'
            : 'Scan done. No new matches at or above your threshold this time. Your agent keeps watching; nothing was padded in.';
        $payload['scan'] = $summary;
        wp_send_json_success($payload);
    }

    /** Hourly cron: run due agents by frequency. No duplicate digests. */
    public static function run_scheduled(): void {
        global $wpdb;
        $rows = $wpdb->get_results(
            'SELECT user_id FROM ' . \Skillzversity\JobTracker\Plugin::profiles_table() . ' LIMIT 500',
            ARRAY_A
        );
        $now = current_time('timestamp');
        foreach ((array) $rows as $row) {
            $uid = (int) $row['user_id'];
            $profile = \Skillzversity\JobTracker\Plugin::load_profile($uid);
            $agent = self::settings($profile);
            if (empty($agent['enabled']) || !empty($agent['paused'])) {
                continue;
            }
            $last = !empty($agent['lastScanAt']) ? strtotime((string) $agent['lastScanAt']) : 0;
            $freq = (string) $agent['frequency'];
            $due = false;
            if ($freq === 'instant') {
                $due = ($now - $last) >= 6 * HOUR_IN_SECONDS;
            } elseif ($freq === 'weekly') {
                $due = (int) current_time('N') === 1 && date('Y-m-d', $last) !== current_time('Y-m-d');
            } else {
                $due = date('Y-m-d', $last) !== current_time('Y-m-d') && (int) gmdate('G', $now) >= 13;
            }
            if ($due) {
                self::scan($uid, 'scheduled');
            }
        }
    }

    // --------------------------------------------------------------- queue

    public static function ajax_queue_action(): void {
        $uid = self::guard();
        if (!$uid) {
            wp_send_json_error(['message' => 'Log in to review your agent queue.'], 401);
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $action = isset($_POST['queueAction']) ? sanitize_key((string) $_POST['queueAction']) : '';
        $reason = isset($_POST['reason']) ? sanitize_key((string) $_POST['reason']) : '';
        // phpcs:enable
        if (!in_array($action, ['approve', 'skip', 'later'], true)) {
            wp_send_json_error(['message' => 'That action was not recognised.']);
        }
        $jobs = \Skillzversity\JobTracker\Plugin::load_jobs($uid);
        $found = null;
        foreach ($jobs as $job) {
            if ((int) ($job['id'] ?? 0) === $id && ($job['status'] ?? '') === 'queue') {
                $found = $job;
                break;
            }
        }
        if ($found === null) {
            wp_send_json_error(['message' => 'That match is no longer in your queue.']);
        }
        $profile = \Skillzversity\JobTracker\Plugin::load_profile($uid);
        $agent = self::settings($profile);
        $now = current_time('mysql');
        if ($action === 'approve') {
            $found['status'] = 'saved';
            $found['approvedAt'] = $now;
            $found['history'][] = ['status' => 'saved', 'at' => $now];
            $notice = 'Approved. It is in your Saved list with the tailor checklist and cover letter draft ready. Review everything, then submit on the employer site yourself.';
            if (!empty($agent['partner'])) {
                self::partner_record((string) $agent['partner'], 'approvals');
            }
        } elseif ($action === 'later') {
            $found['status'] = 'saved';
            $found['laterAt'] = $now;
            $found['history'][] = ['status' => 'saved', 'at' => $now];
            $notice = 'Saved for later in your tracker. Your tailor pack stays with it.';
        } else {
            $found['status'] = 'skipped';
            $found['skippedAt'] = $now;
            $found['skipReason'] = in_array($reason, self::SKIP_REASONS, true) ? $reason : '';
            $found['history'][] = ['status' => 'skipped', 'at' => $now];
            if ($found['skipReason'] !== '') {
                $reasons = is_array($agent['skipReasons'] ?? null) ? $agent['skipReasons'] : [];
                $reasons[$found['skipReason']] = (int) ($reasons[$found['skipReason']] ?? 0) + 1;
                $agent['skipReasons'] = $reasons;
                $profile['agent'] = $agent;
                \Skillzversity\JobTracker\Plugin::save_profile($uid, $profile);
            }
            $notice = 'Skipped. Your agent will not show this job again.';
        }
        $found['updatedAt'] = $now;
        \Skillzversity\JobTracker\Plugin::update_job_row($uid, $found);
        $payload = self::state_payload($uid);
        $payload['notice'] = $notice;
        wp_send_json_success($payload);
    }

    // -------------------------------------------------------------- digest

    private static function pause_url(string $token): string {
        return add_query_arg(['action' => 'svca_pause', 'token' => $token], admin_url('admin-post.php'));
    }

    public static function send_digest(int $uid, array $queued): bool {
        $user = get_userdata($uid);
        if (!$user || !is_email((string) $user->user_email) || empty($queued)) {
            return false;
        }
        $profile = \Skillzversity\JobTracker\Plugin::load_profile($uid);
        $agent = self::settings($profile);
        if (empty($agent['alerts']) || !empty($agent['paused'])) {
            return false;
        }
        $token = (string) ($profile['unsubToken'] ?? '');
        if ($token === '') {
            \Skillzversity\JobTracker\Plugin::save_profile($uid, $profile);
            $profile = \Skillzversity\JobTracker\Plugin::load_profile($uid);
            $token = (string) ($profile['unsubToken'] ?? '');
        }
        $shown = array_slice($queued, 0, self::DIGEST_MAX);
        $lines = [];
        $lines[] = 'Hello,';
        $lines[] = '';
        $lines[] = 'Your Career Agent found ' . count($queued) . ' new ' . (count($queued) === 1 ? 'match' : 'matches')
            . ' at or above your ' . (int) $agent['threshold'] . ' threshold for ' . (string) $agent['trackLabel'] . '.';
        $lines[] = 'Boards checked: ' . implode(', ', self::SOURCES) . '. Your agent checks these boards only, not every job on the internet.';
        $lines[] = '';
        foreach ($shown as $i => $job) {
            $lines[] = ($i + 1) . '. ' . (string) $job['title'] . ' at ' . (string) ($job['company'] ?: 'company not stated')
                . ' — match ' . (int) ($job['match']['score'] ?? 0) . ' of 100';
            if (!empty($job['location'])) {
                $lines[] = '   ' . (string) $job['location'];
            }
            if (!empty($job['eligibility'])) {
                $lines[] = '   Eligibility: ' . (string) $job['eligibility'];
            }
            $matched = array_map(static fn($r) => (string) ($r['term'] ?? ''), array_slice((array) ($job['match']['matched'] ?? []), 0, 4));
            if ($matched) {
                $lines[] = '   Your resume proves: ' . implode(', ', $matched);
            }
            if (!empty($job['url'])) {
                $lines[] = '   Posting: ' . (string) $job['url'];
            }
            $lines[] = '';
        }
        if (count($queued) > count($shown)) {
            $lines[] = 'Plus ' . (count($queued) - count($shown)) . ' more in your approval queue.';
            $lines[] = '';
        }
        $lines[] = 'Review your approval queue: ' . self::tool_url();
        $lines[] = 'Approve a match and your tailor checklist and cover letter draft are ready in your tracker.';
        $lines[] = 'You review and submit every application yourself on the employer site. Your agent never applies for you.';
        $lines[] = '';
        $lines[] = 'Pause your agent in one tap: ' . self::pause_url($token);
        $body = implode("\n", $lines) . "\n"
            . "\nYou get these emails because you turned on Career Agent alerts in your Skillzversity account.\n"
            . 'Stop these emails any time: ' . SVJT_Mail::unsubscribe_url($token) . "\n"
            . "Skillzversity Career Tools · Learn the skills the future pays for.\n";
        $subject = 'Your agent found ' . count($queued) . ' new ' . (count($queued) === 1 ? 'job match' : 'job matches');
        $sent = SVJT_Mail::send((string) $user->user_email, $subject, $body, $token);
        if ($sent) {
            $agent['lastDigestAt'] = current_time('mysql');
            $profile['agent'] = $agent;
            \Skillzversity\JobTracker\Plugin::save_profile($uid, $profile);
        }
        return $sent;
    }

    public static function ajax_test_digest(): void {
        $uid = self::guard();
        if (!$uid) {
            wp_send_json_error(['message' => 'Log in to test agent alerts.'], 401);
        }
        $jobs = \Skillzversity\JobTracker\Plugin::load_jobs($uid);
        $queue = array_values(array_filter($jobs, static fn($j) => ($j['status'] ?? '') === 'queue'));
        if (empty($queue)) {
            wp_send_json_error(['message' => 'Your queue is empty, so there is no digest to send. Digests only go out when new matches are waiting. Press Scan now first.']);
        }
        if (!self::send_digest($uid, $queue)) {
            wp_send_json_error(['message' => 'The digest could not be sent just now. Check alerts are on and your agent is not paused.']);
        }
        $payload = self::state_payload($uid);
        $payload['notice'] = 'Digest sent to your account email.';
        wp_send_json_success($payload);
    }

    // ------------------------------------------------------------- partner

    public static function partner_record(string $code, string $event): bool {
        $code = SVJT_Partner::sanitize_code($code);
        if ($code === '' || !in_array($event, ['agents', 'matches', 'approvals', 'applied'], true)) {
            return false;
        }
        $stats = get_option(self::PARTNER_OPTION, []);
        if (!is_array($stats)) {
            $stats = [];
        }
        if (!isset($stats[$code]) || !is_array($stats[$code])) {
            $stats[$code] = ['agents' => 0, 'matches' => 0, 'approvals' => 0, 'applied' => 0, 'last' => ''];
        }
        $stats[$code][$event] = (int) ($stats[$code][$event] ?? 0) + 1;
        $stats[$code]['last'] = current_time('mysql');
        update_option(self::PARTNER_OPTION, $stats, false);
        return true;
    }

    private static function register_admin(): void {
        add_action('admin_menu', static function (): void {
            add_submenu_page(
                'tools.php',
                'Career Agent Partner Report',
                'Career Agent Partner Report',
                'manage_options',
                'svca-partner-report',
                [self::class, 'render_admin']
            );
        });
        add_action('admin_post_svca_partner_csv', [self::class, 'download_csv']);
    }

    public static function render_admin(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        $stats = get_option(self::PARTNER_OPTION, []);
        $stats = is_array($stats) ? $stats : [];
        echo '<div class="wrap"><h1>Career Agent Partner Report</h1>';
        echo '<p>Aggregate counts only. No names, emails or resumes are stored for partners. '
            . 'Share a partner link like <code>' . esc_html(home_url('/tools/career-agent/?partner=skillsforchange')) . '</code> '
            . 'and that partner appears here after the first agent is turned on.</p>';
        if (!$stats) {
            echo '<p>No partner agent activity recorded yet.</p></div>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr>'
            . '<th>Partner code</th><th>Agents active</th><th>Matches queued</th><th>Approvals</th><th>Applied</th><th>Last activity</th>'
            . '</tr></thead><tbody>';
        foreach ($stats as $code => $row) {
            echo '<tr><td><code>' . esc_html((string) $code) . '</code></td>'
                . '<td>' . (int) ($row['agents'] ?? 0) . '</td>'
                . '<td>' . (int) ($row['matches'] ?? 0) . '</td>'
                . '<td>' . (int) ($row['approvals'] ?? 0) . '</td>'
                . '<td>' . (int) ($row['applied'] ?? 0) . '</td>'
                . '<td>' . esc_html((string) ($row['last'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table>';
        $url = wp_nonce_url(admin_url('admin-post.php?action=svca_partner_csv'), 'svca_partner_csv');
        echo '<p><a class="button" href="' . esc_url($url) . '">Download CSV</a></p></div>';
    }

    public static function download_csv(): void {
        if (!current_user_can('manage_options')) {
            wp_die('Not allowed.');
        }
        check_admin_referer('svca_partner_csv');
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="career-agent-partner-report.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['partner', 'agents_active', 'matches_queued', 'approvals', 'applied', 'last_activity']);
        $stats = get_option(self::PARTNER_OPTION, []);
        foreach ((is_array($stats) ? $stats : []) as $code => $row) {
            fputcsv($out, [$code, (int) ($row['agents'] ?? 0), (int) ($row['matches'] ?? 0), (int) ($row['approvals'] ?? 0), (int) ($row['applied'] ?? 0), (string) ($row['last'] ?? '')]);
        }
        fclose($out);
        exit;
    }
}
