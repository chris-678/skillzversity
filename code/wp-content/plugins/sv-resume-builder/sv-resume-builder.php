<?php
/**
 * Plugin Name: SV Resume Builder
 * Description: Skillzversity Resume Builder — honest AI resume translation, ATS scoring and gap-to-course report for logged-in students. Free and unlimited for now.
 * Version: 1.2.0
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

const VERSION = '1.2.0';
const NONCE = 'svrb_nonce';
const PAGE_SLUG = 'tools/resume-builder';

require_once __DIR__ . '/includes/class-svrb-scoring.php';
require_once __DIR__ . '/includes/class-svrb-catalogue.php';
require_once __DIR__ . '/includes/class-svrb-ai.php';
require_once __DIR__ . '/includes/class-svrb-export.php';
require_once __DIR__ . '/includes/class-svrb-store.php';
require_once __DIR__ . '/includes/class-svrb-jobs.php';

final class Plugin {

    public static function boot(): void {
        register_activation_hook(__FILE__, [\SVRB_Store::class, 'install']);
        add_action('init', [self::class, 'maybe_install'], 5);
        add_shortcode('sv_resume_builder', [self::class, 'shortcode']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
        add_action('template_redirect', [self::class, 'guest_gate']);
        add_filter('sv_seo_title', [self::class, 'seo_title'], 20);
        add_action('wp_head', [self::class, 'og_image_dims'], 5);
        add_filter('login_message', [self::class, 'login_message']);
        add_filter('sv_dashboard_sections', [self::class, 'dashboard_section'], 40, 2);

        add_action('wp_ajax_svrb_bootstrap', [self::class, 'ajax_bootstrap']);
        add_action('wp_ajax_svrb_get_state', [self::class, 'ajax_get_state']);
        add_action('wp_ajax_svrb_translate', [self::class, 'ajax_translate']);
        add_action('wp_ajax_svrb_update', [self::class, 'ajax_update']);
        add_action('wp_ajax_svrb_delete', [self::class, 'ajax_delete']);
        add_action('wp_ajax_svrb_delete_all', [self::class, 'ajax_delete_all']);
        add_action('wp_ajax_svrb_jobs', [self::class, 'ajax_jobs']);
        \SVRB_Jobs::register_cron(); // hourly MyJobMag accumulation poll
        add_action('admin_post_svrb_export', [self::class, 'handle_export']);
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

    /**
     * Social/search crawlers must receive the tool page itself (with its
     * branded Open Graph tags), not the login redirect — otherwise shares
     * render as "Log In ‹ Skillzversity — WordPress". Humans still redirect.
     */
    private static function is_crawler(): bool {
        $ua = strtolower((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ('' === $ua) {
            return false;
        }
        foreach (['facebookexternalhit', 'facebot', 'twitterbot', 'whatsapp', 'linkedinbot', 'slackbot', 'discordbot', 'telegrambot', 'googlebot', 'bingbot', 'applebot', 'pinterest', 'redditbot', 'skypeuripreview', 'vkshare', 'bot', 'crawler', 'spider', 'preview'] as $token) {
            if (str_contains($ua, $token)) {
                return true;
            }
        }
        return false;
    }

    /** Guests are redirected to login with a friendly message and returned after sign-in. */
    public static function guest_gate(): void {
        if (!self::is_tool_page() || is_user_logged_in() || self::is_crawler()) {
            return;
        }
        $target = add_query_arg('svrb_notice', '1', wp_login_url(self::tool_url()));
        wp_safe_redirect($target);
        exit;
    }

    /** Branded share/search title for the tool page (sv-seo filter). */
    public static function seo_title(string $built): string {
        return self::is_tool_page() ? 'Resume Builder — Skillzversity Career Tools' : $built;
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
            $message .= '<p class="message">The Resume Builder is free for Skillzversity students. Log in to continue — you will come straight back to the tool.</p>';
        }
        return $message;
    }

    public static function dashboard_section(string $html, int $userId): string {
        $url = esc_url(self::tool_url());
        $html .= '<section class="svrb-dash-card" style="background:#fff;border:2px solid #e3e9f4;border-radius:16px;padding:20px;margin:18px 0">'
            . '<h3 style="margin:0 0 6px;color:#0a1f44">📄 Resume Builder — free for students</h3>'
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
        wp_localize_script('svrb', 'SVRB', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'exportUrl' => admin_url('admin-post.php'),
            'nonce' => wp_create_nonce(NONCE),
            'pdfWorker' => $base . 'assets/lib/pdf.worker.min.js',
            'catalogueUrl' => \SVRB_Catalogue::CATALOGUE_URL,
        ]);
    }

    public static function shortcode(): string {
        if (!is_user_logged_in()) {
            $login = esc_url(add_query_arg('svrb_notice', '1', wp_login_url(self::tool_url())));
            return '<div class="svrb-gate"><h2>Resume Builder</h2><p>This tool is free for Skillzversity students. Log in to continue.</p><p><a class="svrb-btn svrb-btn-primary" href="' . $login . '">Log in →</a></p></div>';
        }
        ob_start();
        ?>
        <div class="svrb-app" id="svrb-app">
          <header class="svrb-hero">
            <p class="svrb-eyebrow">Skillzversity Career Tools</p>
            <h1>Your experience, translated into the language employers hire in.</h1>
            <p class="svrb-sub">Paste your CV, add the job you want, and get a clean global resume with an honest ATS score and a gap report linked to the exact course that closes each gap. Nothing invented — ever.</p>
            <p class="svrb-free-pill">Free for Skillzversity students — unlimited translations</p>
          </header>

          <div class="svrb-grid">
            <section class="svrb-col svrb-inputs" aria-label="Your resume and job">
              <div class="svrb-card svrb-privacy">
                <h2>Your CV stays yours — read this before you upload</h2>
                <ul>
                  <li>Your file is read <strong>in your browser</strong> and is never uploaded. Only the extracted text lands in the box below, for your review.</li>
                  <li>Nothing is sent anywhere until you press <strong>Translate my resume</strong>. Then your text goes to our AI rewrite.</li>
                  <li>Your original CV is stored with each saved version, scoped to your account only. Other students cannot see, edit or delete it.</li>
                  <li>Nothing is shared with employers or sold. You decide what to send, and to whom.</li>
                  <li>Job suggestions use only your skills, field and experience level to search public job boards — your name, email and phone never leave this site.</li>
                  <li>Delete any version, or use <strong>Delete all my data</strong> to erase every saved original. (A bare usage count stays, with no content attached.)</li>
                </ul>
              </div>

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
                <p class="svrb-meta">Free for Skillzversity students. ATS score and gap report included.</p>
                <div class="svrb-alert" id="svrb-error" role="alert" hidden></div>
                <div class="svrb-notice" id="svrb-notice" role="status" hidden></div>
              </div>

              <div class="svrb-card" id="svrb-saved-card" hidden>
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
              </div>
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
            <p class="svrb-roadmap">Coming next: AI Career Agent · Living Resume · Skill Radar</p>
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
            wp_send_json_error(['message' => 'Please log in to use the Resume Builder.'], 401);
        }
        return $uid;
    }

    /**
     * Issues a fresh session nonce + initial state. Page-embedded nonces can
     * go stale behind caches (the links hub uses the same pattern), so the
     * client bootstraps its nonce from here; mutations still require it.
     */
    public static function ajax_bootstrap(): void {
        $uid = get_current_user_id();
        if (!$uid) {
            wp_send_json_error(['message' => 'Please log in to use the Resume Builder.'], 401);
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
            'usage' => \SVRB_Store::usage($uid),
            'translations' => $translations,
        ]);
    }

    public static function ajax_get_state(): void {
        $uid = self::guard();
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
        $uid = self::guard();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
        $resumeText = isset($_POST['resumeText']) ? sanitize_textarea_field(wp_unslash((string) $_POST['resumeText'])) : '';
        $jobDescription = isset($_POST['jobDescription']) ? sanitize_textarea_field(wp_unslash((string) $_POST['jobDescription'])) : '';
        // phpcs:enable
        $resumeText = mb_substr($resumeText, 0, 24000);
        $jobDescription = mb_substr($jobDescription, 0, 16000);
        if (mb_strlen(trim($resumeText)) < 120) {
            wp_send_json_error(['message' => 'Your resume text is too short to translate. Paste your full resume (at least a few lines of experience).']);
        }
        if (\SVRB_Store::at_limit($uid)) {
            wp_send_json_success(['status' => 'free_limit', 'usage' => \SVRB_Store::usage($uid), 'translation' => null]);
        }
        $result = \SVRB_AI::translate($resumeText, $jobDescription, $uid);
        if (is_wp_error($result)) {
            wp_send_json_error(['message' => $result->get_error_message()]);
        }
        $derived = \SVRB_Scoring::derive($resumeText, $result['resume'], $result['keywords']);
        $title = $result['jobTitle'] !== '' ? $result['jobTitle'] : (($result['resume']['headline'] ?? '') !== '' ? $result['resume']['headline'] : 'Translated resume');
        $stored = [
            'resume' => $result['resume'],
            'jobTitle' => $result['jobTitle'],
            'keywords' => $result['keywords'],
            'bulletUpgrades' => $result['bulletUpgrades'],
            'formatNotes' => $result['formatNotes'],
            'warnings' => $result['warnings'],
        ];
        $id = \SVRB_Store::insert($uid, $title, $resumeText, strlen(trim($jobDescription)) >= 80 ? $jobDescription : '', $stored, $derived['scoreBefore'], $derived['scoreAfter']);
        \SVRB_Store::increment_usage($uid);
        $row = \SVRB_Store::get($id, $uid);
        wp_send_json_success([
            'status' => 'ok',
            'usage' => \SVRB_Store::usage($uid),
            'translation' => $row ? \SVRB_Store::present($row) : null,
        ]);
    }

    public static function ajax_update(): void {
        $uid = self::guard();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $resumeJson = isset($_POST['resume']) ? wp_unslash((string) $_POST['resume']) : '';
        // phpcs:enable
        $row = \SVRB_Store::get($id, $uid);
        if (!$row) {
            wp_send_json_error(['message' => 'That version was not found.']);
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
        \SVRB_Store::update_result($id, $uid, $stored, $derived['scoreBefore'], $derived['scoreAfter']);
        $fresh = \SVRB_Store::get($id, $uid);
        wp_send_json_success(['translation' => $fresh ? \SVRB_Store::present($fresh) : null]);
    }

    public static function ajax_delete(): void {
        $uid = self::guard();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        \SVRB_Store::delete($id, $uid);
        wp_send_json_success(['ok' => true, 'usage' => \SVRB_Store::usage($uid)]);
    }

    /** "Jobs that fit you" for one saved translation (owner-scoped). */
    public static function ajax_jobs(): void {
        $uid = self::guard();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in guard().
        $id = isset($_POST['id']) ? (int) $_POST['id'] : 0;
        $row = \SVRB_Store::get($id, $uid);
        if (!$row) {
            wp_send_json_error(['message' => 'That version was not found.']);
        }
        $presented = \SVRB_Store::present($row);
        if ($presented === null) {
            wp_send_json_error(['message' => 'That version could not be read.']);
        }
        wp_send_json_success(\SVRB_Jobs::for_translation($row, $presented));
    }

    public static function ajax_delete_all(): void {
        $uid = self::guard();
        $deleted = \SVRB_Store::delete_all($uid);
        wp_send_json_success(['ok' => true, 'deleted' => $deleted, 'usage' => \SVRB_Store::usage($uid)]);
    }

    // ------------------------------------------------------------ Export

    public static function handle_export(): void {
        if (!is_user_logged_in()) {
            wp_safe_redirect(wp_login_url(self::tool_url()));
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
