<?php
/**
 * Plugin Name: SV LinkedIn Profile Optimizer
 * Description: Career Tool that scores and rewrites a LinkedIn profile from content the user supplies themselves. No LinkedIn login, no scraping, no automation.
 * Version: 1.1.0
 * Author: Skillzversity
 */
declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

final class SVLO {
    public const VERSION = '1.1.0';
    private const NONCE = 'svlo_nonce';
    private const GUEST_LIMIT = 3;
    private const SITE_LIMIT = 150;
    private const OCR_LIMIT = 3;
    private const USER_LIMIT = 30;

    public const RUBRIC = [
        'headline' => ['label' => 'Headline', 'max' => 20, 'about' => 'Says your role, your skills and the value you bring, in searchable words.'],
        'about' => ['label' => 'About section', 'max' => 20, 'about' => 'First-person story with proof, keywords and a clear next step.'],
        'experience' => ['label' => 'Experience evidence', 'max' => 20, 'about' => 'Bullets that start with action verbs and show true results.'],
        'skills' => ['label' => 'Skills and keywords', 'max' => 20, 'about' => 'The words recruiters search for, supported by your history.'],
        'completeness' => ['label' => 'Completeness', 'max' => 10, 'about' => 'Photo, banner, featured section, custom URL and recommendations.'],
        'proof' => ['label' => 'Proof links', 'max' => 10, 'about' => 'Portfolio, projects or certificates an employer can open.'],
    ];

    public static function init(): void {
        register_activation_hook(__FILE__, [self::class, 'install']);
        add_action('init', [self::class, 'maybe_install'], 5);
        add_shortcode('sv_linkedin_optimizer', [self::class, 'shortcode']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_menu', [self::class, 'admin_menu']);
        add_action('svlo_cleanup', [self::class, 'cleanup']);
        foreach (['load', 'parse', 'ocr', 'pull', 'optimize', 'my_reports'] as $a) {
            add_action('wp_ajax_svlo_' . $a, [self::class, 'ajax_' . $a]);
            add_action('wp_ajax_nopriv_svlo_' . $a, [self::class, 'ajax_' . $a]);
        }
        add_action('admin_post_svlo_download', [self::class, 'download']);
        add_action('admin_post_nopriv_svlo_download', [self::class, 'download']);
        add_action('wp_login', [self::class, 'claim_on_login'], 10, 2);
        add_action('wp_ajax_svlo_delete_report', [self::class, 'ajax_delete_report']);
        add_filter('sv_seo_breadcrumbs_trail', [self::class, 'breadcrumb_trail']);
        add_filter('sv_seo_title', [self::class, 'seo_title'], 20, 2);
        add_action('wp_head', [self::class, 'schema_head'], 30);
        add_action('wp_enqueue_scripts', [self::class, 'dequeue_heavy_assets'], 100);
        add_action('user_register', [self::class, 'claim_on_register']);
    }

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'svlo_reports';
    }

    public static function maybe_install(): void {
        if (get_option('svlo_db_version') !== self::VERSION) {
            self::install();
        }
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $t = self::table();
        dbDelta("CREATE TABLE {$t} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            guest_hash VARCHAR(64) NOT NULL DEFAULT '',
            claim_token VARCHAR(64) NOT NULL DEFAULT '',
            partner VARCHAR(40) NOT NULL DEFAULT '',
            track VARCHAR(60) NOT NULL DEFAULT '',
            score_before INT NOT NULL DEFAULT 0,
            score_after INT NOT NULL DEFAULT 0,
            report_json LONGTEXT NOT NULL,
            created_at DATETIME NOT NULL,
            expires_at DATETIME NULL,
            PRIMARY KEY  (id),
            KEY user_id (user_id),
            KEY claim_token (claim_token)
        ) {$charset};");
        update_option('svlo_db_version', self::VERSION);
        if (!wp_next_scheduled('svlo_cleanup')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'svlo_cleanup');
        }
    }

    public static function cleanup(): void {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . ' WHERE expires_at IS NOT NULL AND expires_at < %s', current_time('mysql')));
        // Remove dated limit counters older than two days so options do not grow forever.
        $cutoff = 'svlo_' . gmdate('Ymd', time() - 2 * DAY_IN_SECONDS) . '_';
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name < %s", $wpdb->esc_like('svlo_20') . '%', $cutoff));
        $dedupe = get_option('svlo_partner_dedupe', []);
        if (is_array($dedupe)) {
            $today = current_time('Ymd');
            foreach (array_keys($dedupe) as $k) { if (!str_contains((string) $k, $today)) { unset($dedupe[$k]); } }
            update_option('svlo_partner_dedupe', $dedupe, false);
        }
    }

    public static function breadcrumb_trail(array $trail): array {
        if (is_page('linkedin-profile-optimizer')) {
            return [
                ['name' => 'Home', 'url' => home_url('/')],
                ['name' => 'Career Tools', 'url' => home_url('/career-tools/')],
                ['name' => 'AI LinkedIn Profile Optimizer', 'url' => ''],
            ];
        }
        return $trail;
    }

    public static function seo_title(string $built, string $raw): string {
        if (is_page('linkedin-profile-optimizer')) {
            return 'AI LinkedIn Profile Optimizer - Free Honest Score | Skillzversity';
        }
        return $built;
    }

    public static function schema_head(): void {
        if (!is_page('linkedin-profile-optimizer')) { return; }
        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'WebApplication',
            'name' => 'AI LinkedIn Profile Optimizer',
            'url' => home_url('/tools/linkedin-profile-optimizer/'),
            'applicationCategory' => 'BusinessApplication',
            'operatingSystem' => 'Web',
            'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD'],
            'publisher' => ['@type' => 'Organization', 'name' => 'Skillzversity'],
        ];
        echo '<script type="application/ld+json">' . wp_json_encode($schema) . '</script>' . "\n";
    }

    public static function dequeue_heavy_assets(): void {
        if (!is_page('linkedin-profile-optimizer')) { return; }
        foreach (['woocommerce-general', 'woocommerce-layout', 'woocommerce-smallscreen', 'wc-blocks-style', 'wc-blocks-vendors-style'] as $h) { wp_dequeue_style($h); }
        foreach (['woocommerce', 'wc-cart-fragments', 'wc-add-to-cart', 'jquery-blockui', 'js-cookie'] as $h) { wp_dequeue_script($h); }
    }

    /* ---------- helpers ---------- */

    private static function clean(string $s, int $max = 4000): string {
        $s = str_replace(['*', '`'], '', $s);
        $s = trim((string) preg_replace('/[ \t]+/', ' ', $s));
        if (mb_strlen($s) > $max) {
            $cut = mb_substr($s, 0, $max);
            $space = mb_strrpos($cut, ' ');
            if ($space !== false && $space > $max * 0.6) { $cut = mb_substr($cut, 0, $space); }
            $s = rtrim($cut, " ,;:");
        }
        return $s;
    }

    private static function char_count(string $s): int {
        return function_exists('grapheme_strlen') ? (int) grapheme_strlen($s) : mb_strlen($s);
    }

    private static function str_field(array $data, string $key): ?string {
        if (!isset($data[$key])) { return ''; }
        return is_string($data[$key]) ? $data[$key] : null;
    }

    private static function clean_line(string $s, int $max = 220): string {
        return self::clean(str_replace(["\r", "\n"], ' ', $s), $max);
    }

    private static function partner_code(string $s): string {
        return substr(preg_replace('/[^a-z0-9-]/', '', strtolower(trim($s))) ?? '', 0, 40);
    }

    private static function ip_hash(): string {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return hash('sha256', $ip . '|' . wp_salt());
    }

    private static function guest_hash(): string {
        $token = isset($_COOKIE['svlo_guest']) ? sanitize_text_field(wp_unslash((string) $_COOKIE['svlo_guest'])) : '';
        if ($token === '' || !preg_match('/^[a-f0-9]{32}$/', $token)) {
            $token = bin2hex(random_bytes(16));
            if (!headers_sent()) {
                setcookie('svlo_guest', $token, ['expires' => time() + 30 * DAY_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
            }
        }
        return hash('sha256', $token . '|' . wp_salt());
    }

    private static function check_nonce(): void {
        if (!isset($_POST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash((string) $_POST['nonce'])), self::NONCE)) {
            wp_send_json_error(['message' => 'Your session expired. Please reload the page and try again.'], 403);
        }
    }

    private static function read_payload(): array {
        $raw = isset($_POST['payload']) ? wp_unslash((string) $_POST['payload']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $data = json_decode((string) $raw, true);
        return is_array($data) ? $data : [];
    }

    /** Atomic dated counter. Scope: ip, user, or site (one shared ceiling). */
    private static function counter_allow(string $bucket, int $max, string $scope): bool {
        global $wpdb;
        $suffix = $scope === 'site' ? 'site' : ($scope === 'user' ? 'u' . get_current_user_id() : substr(self::ip_hash(), 0, 24));
        $key = 'svlo_' . current_time('Ymd') . '_' . $bucket . '_' . $suffix;
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')", $key));
        if ($inserted) { return true; }
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $key, $max));
        return (bool) $updated;
    }

    private static function limit_allow(string $bucket, int $guestMax): bool {
        if (is_user_logged_in()) {
            return self::counter_allow($bucket, self::USER_LIMIT, 'user');
        }
        // Check the shared site ceiling without burning the per-IP allowance first:
        // site counter is the cost guard; per-IP is the fairness guard.
        if (!self::counter_allow('site', self::SITE_LIMIT, 'site')) { return false; }
        return self::counter_allow($bucket, $guestMax, 'ip');
    }

    private static function partner_allowlist(): array {
        $list = get_option('svlo_partner_allowlist', []);
        return is_array($list) ? array_values(array_filter(array_map('strval', $list))) : [];
    }

    private static function partner_record(string $code, string $event, int $before = 0, int $after = 0): void {
        if ($code === '' || !in_array($code, self::partner_allowlist(), true)) {
            return;
        }
        // One started and one finished per visitor per partner per day: replays do not inflate.
        $visitor = is_user_logged_in() ? 'u' . get_current_user_id() : substr(self::guest_hash(), 0, 16);
        $dedupeKey = $code . '|' . $event . '|' . $visitor . '|' . current_time('Ymd');
        $dedupe = get_option('svlo_partner_dedupe', []);
        if (!is_array($dedupe)) { $dedupe = []; }
        if (isset($dedupe[$dedupeKey])) { return; }
        $dedupe[$dedupeKey] = 1;
        update_option('svlo_partner_dedupe', $dedupe, false);
        $stats = get_option('svlo_partner_stats', []);
        if (!is_array($stats)) { $stats = []; }
        if (!isset($stats[$code])) {
            $stats[$code] = ['started' => 0, 'finished' => 0, 'before_sum' => 0, 'after_sum' => 0];
        }
        if ($event === 'started') {
            $stats[$code]['started']++;
        } elseif ($event === 'finished') {
            $stats[$code]['finished']++;
            $stats[$code]['before_sum'] += $before;
            $stats[$code]['after_sum'] += $after;
        }
        update_option('svlo_partner_stats', $stats, false);
    }

    /** Replace any number in generated text that the user never gave in the same form. */
    private static function honesty_guard_numbers(string $candidate, string $input): string {
        $allowed = [];
        if (preg_match_all('/(\d[\d,.]*)\s*(%|percent|per cent)?/i', $input, $m, PREG_SET_ORDER)) {
            foreach ($m as $row) {
                $num = preg_replace('/[^0-9]/', '', $row[1]);
                if ($num === '') { continue; }
                $allowed[$num . (!empty($row[2]) ? '%' : '')] = true;
            }
        }
        $candidate = (string) preg_replace_callback('/(\d[\d,.]*)\s*(%|percent|per cent)?/i', static function ($m) use ($allowed) {
            $num = preg_replace('/[^0-9]/', '', $m[1]);
            $key = $num . (!empty($m[2]) ? '%' : '');
            if ($num === '' || isset($allowed[$key])) { return $m[0]; }
            return '[add your true number]' . (!empty($m[2]) ? '' : '');
        }, $candidate);
        // Spelled-out and multiplier claims the user did not give.
        $claimWords = 'doubled|tripled|quadrupled|halved|fifty percent|forty percent|thirty percent|twenty percent|ten percent|five percent|hundreds of|thousands of|millions of|top ten|number one';
        $candidate = (string) preg_replace_callback('/\b(' . $claimWords . ')\b/i', static function ($m) use ($input) {
            return stripos($input, $m[1]) !== false ? $m[0] : '[add your true result]';
        }, $candidate);
        return $candidate;
    }

    /** Fill a placeholder only when the same number and noun appear in the user input. */
    private static function fill_known_placeholders(string $text, string $input): string {
        return (string) preg_replace_callback('/\[add your true number\]\s+([a-z][a-z-]{2,})/i', static function ($m) use ($input) {
            if (preg_match('/(\d[\d,.]*)\s+' . preg_quote($m[1], '/') . '\b/i', $input, $hit)) {
                return $hit[1] . ' ' . $m[1];
            }
            return $m[0];
        }, $text);
    }

    /* ---------- tracks and keywords ---------- */

    public static function track_groups(): array {
        $groups = class_exists('SVIP_Bank') ? SVIP_Bank::groups() : ['Any Job' => ['general' => 'General']];
        // LinkedIn labels, not interview labels; every industry has a home.
        if (isset($groups['Any Job']['general'])) { $groups['Any Job']['general'] = 'General'; }
        $groups['Trades, Care and Services'] = [
            'trades-construction' => 'Trades and Construction',
            'transport-driving' => 'Transport and Driving',
            'cleaning-services' => 'Cleaning Services',
            'childcare' => 'Childcare and Nanny',
            'beauty-personal-care' => 'Beauty and Personal Care',
            'agriculture' => 'Agriculture and Farming',
            'photography-video' => 'Photography and Video',
            'translation-languages' => 'Translation and Languages',
            'legal' => 'Legal',
            'medical-healthcare' => 'Medical and Healthcare',
            'pharmacy' => 'Pharmacy',
            'social-work-community' => 'Social Work and Community',
            'real-estate' => 'Real Estate',
            'ministry-faith' => 'Ministry and Faith Work',
            'student-newcomer' => 'Student and Newcomer',
        ];
        return $groups;
    }

    public static function tracks(): array {
        $out = [];
        foreach (self::track_groups() as $group) {
            foreach ($group as $slug => $label) { $out[$slug] = $label; }
        }
        return $out;
    }

    /** Job-title words that earn headline role credit for each track. */
    private static function title_words(): array {
        return [
            'data-analyst' => ['data analyst', 'analyst', 'analytics'],
            'excel' => ['excel', 'spreadsheet'],
            'sql' => ['sql', 'database'],
            'power-bi' => ['power bi', 'business intelligence', 'bi analyst'],
            'business-analyst' => ['business analyst', 'analyst'],
            'software-developer' => ['developer', 'programmer', 'software engineer', 'coder'],
            'it-support' => ['it support', 'help desk', 'technician', 'technical support'],
            'cybersecurity' => ['cybersecurity', 'security analyst', 'soc analyst'],
            'ai-machine-learning' => ['machine learning', 'ai engineer', 'data scientist', 'artificial intelligence'],
            'project-manager' => ['project manager', 'program manager', 'programme manager', 'project coordinator'],
            'product-manager' => ['product manager', 'product owner'],
            'admin-office-assistant' => ['administrator', 'administrative assistant', 'office assistant', 'secretary', 'office clerk', 'personal assistant'],
            'virtual-assistant' => ['virtual assistant', 'remote assistant'],
            'finance-accounting' => ['accountant', 'bookkeeper', 'finance officer', 'accounting'],
            'human-resources' => ['human resources', 'hr officer', 'recruiter', 'hr assistant'],
            'banking-financial-services' => ['bank teller', 'banker', 'loan officer', 'financial advisor', 'banking'],
            'data-entry' => ['data entry', 'typist', 'data capture'],
            'receptionist' => ['receptionist', 'front desk'],
            'digital-marketing' => ['digital marketer', 'marketing specialist', 'marketer', 'seo specialist'],
            'social-media-manager' => ['social media manager', 'content creator', 'community manager'],
            'graphic-designer' => ['graphic designer', 'designer', 'ui designer', 'ux designer'],
            'content-writer' => ['content writer', 'copywriter', 'writer', 'editor', 'blogger'],
            'customer-service' => ['customer service', 'customer support', 'client service', 'call centre', 'call center'],
            'sales' => ['sales representative', 'sales rep', 'account executive', 'salesperson', 'business development'],
            'retail-store-associate' => ['retail associate', 'cashier', 'store associate', 'sales assistant', 'shop assistant'],
            'warehouse-logistics' => ['warehouse', 'logistics', 'forklift operator', 'picker', 'packer', 'storekeeper'],
            'healthcare-support' => ['personal support worker', 'psw', 'care worker', 'caregiver', 'nurse', 'healthcare aide', 'patient care'],
            'teaching-education' => ['teacher', 'tutor', 'educator', 'lecturer', 'instructor', 'enseignante', 'enseignant', 'professeur', 'maestra', 'maestro', 'profesora', 'profesor'],
            'hospitality-food-service' => ['server', 'waiter', 'waitress', 'chef', 'cook', 'barista', 'hospitality'],
            'security-guard' => ['security guard', 'security officer', 'guard', 'watchman'],
            'trades-construction' => ['electrician', 'plumber', 'carpenter', 'welder', 'mechanic', 'construction worker', 'builder', 'painter', 'mason', 'technician'],
            'transport-driving' => ['driver', 'truck driver', 'delivery driver', 'chauffeur'],
            'cleaning-services' => ['cleaner', 'janitor', 'housekeeper', 'custodian', 'cleaning'],
            'childcare' => ['nanny', 'childcare worker', 'babysitter', 'early childhood educator', 'child minder'],
            'beauty-personal-care' => ['hairdresser', 'barber', 'esthetician', 'makeup artist', 'nail technician', 'tailor', 'seamstress'],
            'agriculture' => ['farmer', 'farm worker', 'agricultural worker', 'gardener', 'landscaper'],
            'photography-video' => ['photographer', 'videographer', 'video editor', 'filmmaker'],
            'translation-languages' => ['translator', 'interpreter', 'linguist'],
            'legal' => ['lawyer', 'attorney', 'paralegal', 'legal assistant', 'solicitor'],
            'medical-healthcare' => ['doctor', 'physician', 'surgeon', 'dentist', 'nurse', 'midwife', 'medical officer', 'clinician'],
            'pharmacy' => ['pharmacist', 'pharmacy technician', 'dispenser'],
            'social-work-community' => ['social worker', 'community worker', 'case worker', 'youth worker', 'support worker'],
            'real-estate' => ['real estate agent', 'realtor', 'property manager', 'estate agent'],
            'ministry-faith' => ['pastor', 'minister', 'chaplain', 'missionary', 'church worker'],
            'student-newcomer' => ['student', 'graduate', 'newcomer', 'intern', 'trainee'],
            'general' => [],
        ];
    }

    private static function keyword_bank(): array {
        return [
            'data-analyst' => ['Excel', 'SQL', 'Power BI', 'data analysis', 'dashboards', 'reporting', 'data cleaning', 'pivot tables', 'KPI reporting', 'data visualization'],
            'excel' => ['Excel', 'pivot tables', 'VLOOKUP', 'XLOOKUP', 'formulas', 'Power Query', 'data cleaning', 'dashboards', 'reporting', 'Microsoft Office'],
            'sql' => ['SQL', 'MySQL', 'database queries', 'joins', 'data modeling', 'reporting', 'data cleaning', 'PostgreSQL', 'stored procedures', 'database management'],
            'power-bi' => ['Power BI', 'DAX', 'dashboards', 'Power Query', 'data modeling', 'business intelligence', 'KPI reporting', 'data visualization', 'Excel', 'SQL'],
            'business-analyst' => ['requirements gathering', 'process improvement', 'stakeholder management', 'Excel', 'SQL', 'documentation', 'user stories', 'data analysis', 'reporting', 'Agile'],
            'software-developer' => ['JavaScript', 'HTML', 'CSS', 'Git', 'APIs', 'debugging', 'web development', 'testing', 'databases', 'problem solving'],
            'it-support' => ['technical support', 'troubleshooting', 'help desk', 'Windows', 'networking basics', 'ticketing systems', 'customer service', 'hardware', 'software installation', 'documentation'],
            'cybersecurity' => ['cybersecurity', 'network security', 'incident response', 'risk assessment', 'access control', 'security monitoring', 'compliance', 'vulnerability scanning', 'documentation', 'SIEM'],
            'ai-machine-learning' => ['machine learning', 'Python', 'data analysis', 'AI tools', 'prompt engineering', 'model evaluation', 'statistics', 'SQL', 'automation', 'data visualization'],
            'project-manager' => ['project management', 'Agile', 'Scrum', 'stakeholder management', 'risk management', 'project planning', 'budget tracking', 'reporting', 'team coordination', 'delivery'],
            'product-manager' => ['product management', 'roadmap', 'user research', 'prioritization', 'stakeholder management', 'Agile', 'data analysis', 'product strategy', 'documentation', 'delivery'],
            'admin-office-assistant' => ['Microsoft Office', 'data entry', 'scheduling', 'filing', 'email management', 'customer service', 'documentation', 'Excel', 'organization', 'communication'],
            'virtual-assistant' => ['virtual assistance', 'email management', 'scheduling', 'data entry', 'research', 'social media', 'Microsoft Office', 'Google Workspace', 'customer service', 'organization'],
            'finance-accounting' => ['accounting', 'bookkeeping', 'Excel', 'financial reporting', 'reconciliation', 'payroll', 'invoicing', 'budgeting', 'QuickBooks', 'attention to detail'],
            'human-resources' => ['recruitment', 'onboarding', 'HR administration', 'employee relations', 'interviewing', 'documentation', 'HR analytics', 'communication', 'confidentiality', 'training coordination'],
            'banking-financial-services' => ['customer service', 'cash handling', 'financial products', 'compliance', 'sales', 'account opening', 'risk awareness', 'documentation', 'attention to detail', 'communication'],
            'data-entry' => ['data entry', 'typing speed', 'Excel', 'accuracy', 'data cleaning', 'Microsoft Office', 'filing', 'attention to detail', 'databases', 'organization'],
            'receptionist' => ['front desk', 'customer service', 'scheduling', 'phone handling', 'Microsoft Office', 'data entry', 'communication', 'organization', 'visitor management', 'email management'],
            'digital-marketing' => ['digital marketing', 'Google Ads', 'Meta Ads', 'SEO', 'Google Analytics', 'email marketing', 'social media', 'content marketing', 'campaign reporting', 'copywriting'],
            'social-media-manager' => ['social media management', 'content creation', 'Instagram', 'TikTok', 'community management', 'Canva', 'copywriting', 'analytics', 'scheduling tools', 'engagement'],
            'graphic-designer' => ['graphic design', 'Photoshop', 'Illustrator', 'Canva', 'branding', 'layout design', 'typography', 'social media design', 'print design', 'visual communication'],
            'content-writer' => ['content writing', 'copywriting', 'SEO writing', 'editing', 'research', 'blogging', 'proofreading', 'storytelling', 'content strategy', 'communication'],
            'customer-service' => ['customer service', 'problem solving', 'communication', 'call handling', 'CRM', 'complaint resolution', 'empathy', 'documentation', 'teamwork', 'attention to detail'],
            'sales' => ['sales', 'lead generation', 'negotiation', 'customer relationships', 'CRM', 'prospecting', 'closing', 'communication', 'target achievement', 'product knowledge'],
            'retail-store-associate' => ['customer service', 'cash handling', 'merchandising', 'stock management', 'sales', 'point of sale', 'teamwork', 'product knowledge', 'communication', 'reliability'],
            'warehouse-logistics' => ['warehouse operations', 'inventory management', 'picking and packing', 'shipping', 'receiving', 'safety procedures', 'forklift operation', 'stock control', 'teamwork', 'reliability'],
            'healthcare-support' => ['patient care', 'personal support', 'vital signs', 'infection control', 'documentation', 'empathy', 'teamwork', 'safety procedures', 'communication', 'reliability'],
            'teaching-education' => ['lesson planning', 'classroom management', 'student assessment', 'communication', 'curriculum delivery', 'mentoring', 'documentation', 'patience', 'teamwork', 'technology in education'],
            'hospitality-food-service' => ['customer service', 'food safety', 'cash handling', 'teamwork', 'communication', 'cleanliness standards', 'order taking', 'reliability', 'problem solving', 'time management'],
            'security-guard' => ['security patrol', 'access control', 'incident reporting', 'de-escalation', 'observation', 'safety procedures', 'communication', 'reliability', 'documentation', 'teamwork'],
            'trades-construction' => ['electrical wiring', 'panel installation', 'troubleshooting', 'safety procedures', 'blueprint reading', 'hand tools', 'power tools', 'installation', 'maintenance', 'building codes'],
            'transport-driving' => ['safe driving', 'route planning', 'vehicle inspection', 'delivery', 'customer service', 'logbook', 'load securing', 'time management', 'navigation', 'reliability'],
            'cleaning-services' => ['cleaning standards', 'sanitation', 'deep cleaning', 'chemical safety', 'attention to detail', 'reliability', 'time management', 'equipment handling', 'waste disposal', 'customer service'],
            'childcare' => ['childcare', 'child safety', 'meal preparation', 'homework support', 'patience', 'communication', 'first aid', 'play-based learning', 'routine management', 'reliability'],
            'beauty-personal-care' => ['customer service', 'hair styling', 'hygiene standards', 'appointment scheduling', 'product knowledge', 'communication', 'creativity', 'attention to detail', 'cash handling', 'reliability'],
            'agriculture' => ['crop production', 'livestock care', 'equipment operation', 'irrigation', 'soil management', 'harvesting', 'safety procedures', 'record keeping', 'teamwork', 'reliability'],
            'photography-video' => ['photography', 'video editing', 'lighting', 'composition', 'Adobe Premiere', 'color correction', 'storytelling', 'client communication', 'portfolio', 'social media content'],
            'translation-languages' => ['translation', 'interpretation', 'proofreading', 'terminology', 'cultural awareness', 'accuracy', 'document translation', 'subtitling', 'communication', 'deadline management'],
            'legal' => ['legal research', 'case management', 'drafting', 'client communication', 'documentation', 'confidentiality', 'court procedures', 'attention to detail', 'negotiation', 'compliance'],
            'medical-healthcare' => ['patient care', 'clinical assessment', 'diagnosis', 'treatment planning', 'medical records', 'infection control', 'communication', 'teamwork', 'emergency care', 'documentation'],
            'pharmacy' => ['dispensing', 'medication safety', 'patient counselling', 'inventory management', 'prescription processing', 'attention to detail', 'customer service', 'documentation', 'compliance', 'teamwork'],
            'social-work-community' => ['case management', 'community outreach', 'counselling', 'advocacy', 'documentation', 'crisis intervention', 'communication', 'empathy', 'program coordination', 'confidentiality'],
            'real-estate' => ['property sales', 'client relationships', 'negotiation', 'market analysis', 'property viewing', 'documentation', 'customer service', 'lead generation', 'communication', 'closing'],
            'ministry-faith' => ['preaching', 'pastoral care', 'counselling', 'community outreach', 'teaching', 'event coordination', 'communication', 'mentoring', 'volunteer coordination', 'administration'],
            'student-newcomer' => ['communication', 'teamwork', 'computer skills', 'customer service', 'organization', 'reliability', 'problem solving', 'time management', 'adaptability', 'attention to detail'],
            'general' => ['communication', 'teamwork', 'problem solving', 'Microsoft Office', 'customer service', 'organization', 'reliability', 'attention to detail', 'time management', 'adaptability'],
        ];
    }

    /* ---------- scoring ---------- */

    private static function fold_text(string $text): string {
        $text = mb_strtolower($text);
        if (function_exists('iconv')) {
            $folded = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
            if ($folded !== false) { $text = $folded; }
        }
        return $text;
    }

    /** French and Spanish equivalents so non-English profiles score fairly. */
    private static function keyword_aliases(string $kw): array {
        $map = [
            'lesson planning' => ['planification des cours', 'planification des lecons', 'planificacion de clases', 'planificacion de lecciones'],
            'classroom management' => ['gestion de classe', 'gestion del aula', 'manejo del aula'],
            'student assessment' => ['evaluation des eleves', 'evaluacion de estudiantes', 'evaluacion del alumnado'],
            'curriculum delivery' => ['enseignement du programme', 'entrega del curriculo', 'imparticion de clases'],
            'mentoring' => ['mentor', 'mentored', 'mentorat', 'mentoria', 'accompagnement'],
            'patience' => ['paciencia'],
            'teamwork' => ["travail d'equipe", 'trabajo en equipo'],
            'communication' => ['comunicacion'],
            'documentation' => ['documentacion'],
            'organization' => ['organisation', 'organizacion'],
            'customer service' => ['service client', 'service a la clientele', 'servicio al cliente', 'atencion al cliente'],
            'problem solving' => ['resolution de problemes', 'resolucion de problemas'],
            'attention to detail' => ['souci du detail', 'atencion al detalle'],
            'reliability' => ['fiabilite', 'confiabilidad', 'responsabilidad'],
            'time management' => ['gestion du temps', 'gestion del tiempo'],
            'adaptability' => ['adaptabilite', 'adaptabilidad'],
            'scheduling' => ['planification', 'programacion de horarios', 'agenda'],
            'filing' => ['classement', 'archivo'],
            'data entry' => ['saisie de donnees', 'entrada de datos', 'captura de datos'],
            'patient care' => ['soins aux patients', 'atencion al paciente', 'cuidado de pacientes'],
            'personal support' => ['soutien personnel', 'apoyo personal'],
            'empathy' => ['empathie', 'empatia'],
            'safety procedures' => ['procedures de securite', 'procedimientos de seguridad'],
            'sales' => ['ventes', 'ventas'],
            'negotiation' => ['negociation', 'negociacion'],
            'cash handling' => ['manutention d especes', 'manejo de efectivo', 'caisse'],
            'microsoft office' => ['suite microsoft office', 'paquete office'],
            'technology in education' => ['technologie en education', 'tecnologia en educacion'],
        ];
        return array_merge([$kw], $map[strtolower($kw)] ?? []);
    }

    /**
     * Word-boundary keyword matching with negation handling.
     * "excellent" never credits Excel; "no Excel experience" never credits Excel.
     */
    private static function keyword_hits(string $text, array $keywords): array {
        $folded = self::fold_text($text);
        $hits = [];
        foreach ($keywords as $kw) {
            foreach (self::keyword_aliases($kw) as $alias) {
                $needle = self::fold_text($alias);
                if (!preg_match_all('/(?<![a-z0-9])' . preg_quote($needle, '/') . '(?![a-z0-9])/', $folded, $m, PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                $credited = false;
                foreach ($m[0] as $match) {
                    $before = substr($folded, max(0, $match[1] - 80), min(80, $match[1]));
                    $after = substr($folded, $match[1] + strlen($match[0]), 40);
                    // Negation in the same clause before the keyword, or right after it.
                    $clause = preg_split('/[.;\n]/', $before);
                    $clause = (string) end($clause);
                    if (preg_match('/\b(no|not|never|without|lacking|lack of|do not|does not|did not|don t|doesn t|isn t|aren t|aucun|aucune|pas de|sin|nunca|no tengo|no tengo experiencia)\b[^,]*$/', $clause)) {
                        continue;
                    }
                    if (preg_match('/^\s*[:\-]?\s*(no experience|none|not yet|beginner only|sin experiencia|aucune experience)/', $after)) {
                        continue;
                    }
                    $credited = true;
                    break;
                }
                if ($credited) { $hits[] = $kw; break; }
            }
        }
        return $hits;
    }

    private static function proof_score(string $proof): array {
        $pr = 0;
        $verifiedPortfolio = '';
        $invalidPortfolio = false;
        if (preg_match_all('#https?://[^\s]+#i', $proof, $urls)) {
            foreach ($urls[0] as $url) {
                $url = rtrim($url, '.,)');
                if (preg_match('#skillzversity\.com/portfolio/([a-z0-9-]+)#i', $url, $m)) {
                    global $wpdb;
                    $t = $wpdb->prefix . 'svpb_portfolios';
                    $exists = false;
                    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) === $t) {
                        $exists = (bool) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t} WHERE slug=%s AND status='published' LIMIT 1", $m[1]));
                    }
                    if ($exists) { $pr = max($pr, 6); $verifiedPortfolio = $url; }
                    else { $invalidPortfolio = true; }
                    continue;
                }
                $parts = parse_url($url);
                $host = strtolower((string) ($parts['host'] ?? ''));
                $path = trim((string) ($parts['path'] ?? ''), '/');
                if ($host === '' || $path === '') { continue; }
                if (in_array($host, ['github.com', 'www.github.com'], true) && substr_count($path, '/') < 1) {
                    $pr = max($pr, 2); // profile only, weaker than a project
                    continue;
                }
                $pr = max($pr, 4);
                if (preg_match('/github\.com|tableau|powerbi|youtube\.com|behance|medium\.com/i', $url)) {
                    $pr = min(10, $pr + 2);
                }
            }
        }
        return ['score' => min(10, $pr), 'verifiedPortfolio' => $verifiedPortfolio, 'invalidPortfolio' => $invalidPortfolio];
    }

    private static function score_profile(array $p, string $track, string $posting): array {
        $bank = self::keyword_bank()[$track] ?? self::keyword_bank()['general'];
        $allText = implode("\n", [$p['headline'], $p['about'], $p['experience'], $p['skills'], $p['education'] ?? '']);
        $hits = self::keyword_hits($allText, $bank);
        $parts = [];
        $why = [];

        $headlineLen = self::char_count(trim($p['headline']));
        $headlineHits = self::keyword_hits($p['headline'], $bank);
        $titleHit = self::keyword_hits($p['headline'], self::title_words()[$track] ?? []);
        $h = 0;
        if ($titleHit) { $h += 8; }
        if ($headlineLen >= 20) { $h += 5; }
        if ($headlineLen >= 60) { $h += 3; }
        $h += min(6, count($headlineHits) * 3);
        if (preg_match('/\||help|build|deliver|support|drive|grow|aide|ayudo/i', $p['headline'])) { $h += 2; }
        if (!$headlineHits) { $h = min($h, $titleHit ? 15 : 13); }
        if ($headlineLen > 220) { $h = max(0, $h - 4); }
        $parts['headline'] = min(20, $h);
        $why['headline'] = $headlineLen === 0 ? 'No headline yet. Recruiters search headline words first.'
            : count($headlineHits) . ' target keywords in your headline' . ($titleHit ? ', with a clear job title.' : '. Add a clear job title recruiters search for.')
            . ($headlineLen > 220 ? ' It is over the 220 character LinkedIn limit.' : '');

        $aboutLen = self::char_count(trim($p['about']));
        $a = 0;
        if ($aboutLen >= 200) { $a += 6; }
        if ($aboutLen >= 600) { $a += 5; }
        if (preg_match('/\b(I|je|yo)\b/i', $p['about'])) { $a += 3; }
        $a += min(4, count(self::keyword_hits($p['about'], $bank)));
        if (preg_match('/contact|message|connect|reach|open to|looking for|contactez|ecrivez|contactame|escribeme|busco/i', self::fold_text($p['about']))) { $a += 2; }
        // Keyword stuffing: repeated sentences or a keyword list with no story.
        $sentences = array_filter(array_map('trim', preg_split('/[.!?\n]+/', self::fold_text($p['about'])) ?: []));
        if (count($sentences) >= 2 && count(array_unique($sentences)) < count($sentences)) { $a = min($a, 10); }
        $parts['about'] = min(20, $a);
        $why['about'] = $aboutLen === 0 ? 'No About section yet. This is your story in your own voice.'
            : 'About is ' . $aboutLen . ' characters. Strong About sections run more than 600 characters, first person, with proof and a next step.';

        $bullets = array_filter(array_map('trim', preg_split('/\n+/', $p['experience']) ?: []), static fn($b) => !preg_match('/^(role|poste|puesto)\s*:/i', $b));
        $verbPattern = '/^(built|led|managed|delivered|improved|reduced|increased|created|designed|analyzed|analysed|supported|trained|taught|served|sold|handled|organized|organised|developed|automated|reported|coordinated|maintained|processed|resolved|achieved|launched|wrote|prepared|monitored|assisted|cared|operated|planned|assessed|mentored|scheduled|answered|filed|generated|negotiated|wired|installed|checked|followed|cleaned|cooked|drove|repaired|painted|translated|photographed|edited|dispensed|counselled|counseled|advised|represented|harvested|planted|styled|cut|sewed|preached|visited|enjoy|planifie|evalue|enseigne|accompagne|organise|gere|planifique|evalue|ensene|organice|atendi|prepare)/i';
        $verbs = 0; $numbers = 0; $substantive = 0;
        foreach ($bullets as $b) {
            $line = ltrim($b, "-• \t");
            if (self::char_count($line) >= 25) { $substantive++; }
            if (preg_match($verbPattern, self::fold_text($line))) { $verbs++; }
            // A year alone is a date, not a result.
            $withoutYears = preg_replace('/\b(19|20)\d{2}\b/', '', $line);
            if (preg_match('/\d/', (string) $withoutYears) && self::char_count($line) >= 25) { $numbers++; }
        }
        $e = min(8, $substantive * 2) + min(6, $verbs * 2) + min(6, $numbers * 3);
        $parts['experience'] = min(20, $e);
        $why['experience'] = count($bullets) . ' experience lines, ' . $verbs . ' starting with action verbs, ' . $numbers . ' with true result numbers. Evidence beats duties.';

        $skillList = array_filter(array_map('trim', preg_split('/[,\n]+/', $p['skills']) ?: []));
        $coverage = count($bank) ? count($hits) / count($bank) : 0;
        $s = (int) round(14 * $coverage) + min(6, count($skillList));
        if (count($hits) < count($bank)) { $s = min($s, 18); }
        if ($posting !== '') {
            $postingHits = self::keyword_hits($allText, self::posting_keywords($posting, $track));
            $s = min(20, $s + min(2, count($postingHits)));
            if (count($hits) < count($bank)) { $s = min($s, 19); }
        }
        $parts['skills'] = min(20, $s);
        $why['skills'] = count($hits) . ' of ' . count($bank) . ' target-role keywords found across your profile.';

        $checks = ['photo', 'banner', 'featured', 'custom_url', 'recommendations'];
        $done = 0;
        foreach ($checks as $c) { if (!empty($p['checks'][$c])) { $done++; } }
        $parts['completeness'] = $done * 2;
        $why['completeness'] = $done . ' of 5 completeness items marked done by you: photo, banner, featured, custom URL, recommendations. We cannot verify these from text.';

        $proof = self::proof_score(trim($p['proof_links']));
        $parts['proof'] = $proof['score'];
        $why['proof'] = trim($p['proof_links']) === '' ? 'No proof links yet. A portfolio link turns claims into evidence.'
            : ($proof['score'] > 0 ? 'Working proof links found. Keep them current.' : 'Those links could not be verified as working proof. Add a full link to a published portfolio or project.');

        return ['parts' => $parts, 'why' => $why, 'total' => array_sum($parts), 'keywordHits' => $hits, 'proof' => $proof];
    }

    private static function posting_keywords(string $posting, string $track = 'general'): array {
        $words = [];
        $trackBank = self::keyword_bank()[$track] ?? [];
        $generic = ['delivery', 'reporting', 'communication', 'teamwork', 'organization', 'reliability', 'documentation', 'adaptability'];
        foreach (self::keyword_bank() as $list) {
            foreach ($list as $kw) {
                if (in_array($kw, $generic, true) && !in_array($kw, $trackBank, true)) { continue; }
                if (self::keyword_hits($posting, [$kw])) { $words[] = $kw; }
            }
        }
        return array_values(array_unique($words));
    }

    /* ---------- page ---------- */

    public static function enqueue(): void {
        if (!is_page('tools/linkedin-profile-optimizer') && !is_page('linkedin-profile-optimizer')) {
            global $post;
            if (!$post || !str_contains((string) $post->post_content, 'sv_linkedin_optimizer')) {
                return;
            }
        }
        wp_enqueue_style('svlo', plugins_url('assets/svlo.css', __FILE__), [], self::VERSION);
        wp_enqueue_script('svlo', plugins_url('assets/svlo.js', __FILE__), [], self::VERSION, true);
        $portfolio = '';
        if (is_user_logged_in()) {
            global $wpdb;
            $t = $wpdb->prefix . 'svpb_portfolios';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) === $t) {
                $slug = $wpdb->get_var($wpdb->prepare("SELECT slug FROM {$t} WHERE user_id=%d AND status='published' ORDER BY id DESC LIMIT 1", get_current_user_id()));
                if ($slug) {
                    $portfolio = home_url('/portfolio/' . $slug . '/');
                }
            }
        }
        wp_localize_script('svlo', 'SVLO_CFG', [
            'ajax' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE),
            'loggedIn' => is_user_logged_in(),
            'loginUrl' => wp_login_url(home_url('/tools/linkedin-profile-optimizer/')),
            'partner' => isset($_GET['partner']) ? self::partner_code(sanitize_text_field(wp_unslash((string) $_GET['partner']))) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            'trackGroups' => self::track_groups(),
            'rubric' => self::RUBRIC,
            'portfolioUrl' => $portfolio,
            'downloadBase' => admin_url('admin-post.php?action=svlo_download'),
        ]);
    }

    public static function shortcode(): string {
        ob_start();
        ?>
        <section class="svlo" id="svlo-app" aria-label="AI LinkedIn Profile Optimizer">
          <p class="svlo-kicker">Skillzversity Career Tools</p>
          <h2 class="svlo-title">AI LinkedIn Profile Optimizer</h2>
          <p class="svlo-lead">Make your LinkedIn profile easier for recruiters to find. Answer plain questions, upload screenshots, or bring your own profile text, then get an honest score and copy-ready rewrites.</p>
          <p class="svlo-note">The LinkedIn phone app makes copying your own profile hard, so start with guided questions or screenshots. No copying needed. You supply your own content and apply changes yourself. We never ask for your LinkedIn login, never scrape LinkedIn, and never automate your account. This tool is not affiliated with LinkedIn. <button type="button" class="svlo-textbtn" id="svlo-larger" aria-pressed="false">Larger text</button></p>
          <div id="svlo-saved"></div>
          <div class="svlo-card" id="svlo-source-card">
            <h2>1. Bring your profile your way</h2>
            <div class="svlo-tabs" role="tablist" aria-label="Ways to bring your profile">
              <button type="button" class="svlo-tab svlo-active" role="tab" id="svlo-tab-guided" aria-selected="true" aria-controls="svlo-pane-guided" data-tab="guided">Answer questions</button>
              <button type="button" class="svlo-tab" role="tab" id="svlo-tab-upload" aria-selected="false" aria-controls="svlo-pane-upload" tabindex="-1" data-tab="upload">Screenshots or PDF</button>
              <button type="button" class="svlo-tab" role="tab" id="svlo-tab-paste" aria-selected="false" aria-controls="svlo-pane-paste" tabindex="-1" data-tab="paste">Paste profile text</button>
              <button type="button" class="svlo-tab" role="tab" id="svlo-tab-pull" aria-selected="false" aria-controls="svlo-pane-pull" tabindex="-1" data-tab="pull">Pull my Skillzversity data</button>
            </div>
            <div class="svlo-pane" id="svlo-pane-guided" role="tabpanel" aria-labelledby="svlo-tab-guided">
              <p class="svlo-hint">Best on a phone. Answer in your own words, by voice or typing. We build your profile sections from your answers. Voice uses your browser speech tool; we do not record or store your voice.</p>
              <label>Your name <input type="text" id="svlo-g-name" autocomplete="name"></label>
              <label>Your current or most recent job <input type="text" id="svlo-g-role" placeholder="For example: primary school teacher, electrician, cashier"></label>
              <label>Your current LinkedIn headline, if you have one <input type="text" id="svlo-g-headline" maxlength="220" placeholder="Leave blank if you do not have one"></label>
              <label>About you, in your own words <textarea id="svlo-g-about" rows="4" placeholder="What work do you do, who do you help, and what are you proud of?"></textarea></label>
              <button type="button" class="svlo-btn svlo-voice" data-voice="svlo-g-about">Answer by voice</button>
              <label>Your experience, one achievement or duty per line <textarea id="svlo-g-experience" rows="5" placeholder="Taught a class of 28 students&#10;Mentored 3 new teachers"></textarea></label>
              <button type="button" class="svlo-btn svlo-voice" data-voice="svlo-g-experience">Add experience by voice</button>
              <label>Your skills, separated by commas <textarea id="svlo-g-skills" rows="2" placeholder="Lesson planning, classroom management, communication"></textarea></label>
              <label>Education and certificates <textarea id="svlo-g-education" rows="2" placeholder="School, course or certificate names, only what you truly completed"></textarea></label>
              <div class="svlo-actions"><button type="button" class="svlo-btn svlo-btn-primary" id="svlo-guided-build">Build my profile sections</button></div>
            </div>
            <div class="svlo-pane" id="svlo-pane-upload" role="tabpanel" aria-labelledby="svlo-tab-upload" hidden>
              <p class="svlo-hint"><strong>On your phone:</strong> open the LinkedIn app, go to your profile, and take screenshots of your headline, About section and Experience. On most phones, press Power and Volume Down together; on iPhone, press Side button and Volume Up together. Then upload up to 5 screenshots here. We read and merge them into sections you can correct.</p>
              <p class="svlo-hint"><strong>PDF export:</strong> on a computer, open your LinkedIn profile, choose More or Resources, then Save to PDF if LinkedIn shows it. The phone app may not offer PDF export; screenshots work just as well here.</p>
              <label for="svlo-file">Upload profile screenshots or a LinkedIn PDF export
                <input type="file" id="svlo-file" accept="image/jpeg,image/png,image/webp,application/pdf" multiple></label>
              <p class="svlo-hint">Screenshots are sent to Google Gemini only to read the text, and are never stored on our server. Check the extracted text before you optimize.</p>
              <button type="button" class="svlo-btn" id="svlo-ocr">Read my screenshots or PDF</button>
            </div>
            <div class="svlo-pane" id="svlo-pane-paste" role="tabpanel" aria-labelledby="svlo-tab-paste" hidden>
              <p class="svlo-hint">Easiest on a computer. The LinkedIn phone app limits copying, so use Answer questions or Screenshots on a phone.</p>
              <label for="svlo-raw">Paste your LinkedIn profile text (headline, About, Experience, Skills)
                <textarea id="svlo-raw" rows="7" placeholder="Paste from your own profile page. We split it into sections for you to review."></textarea></label>
              <button type="button" class="svlo-btn" id="svlo-parse">Split into sections</button>
            </div>
            <div class="svlo-pane" id="svlo-pane-pull" role="tabpanel" aria-labelledby="svlo-tab-pull" hidden>
              <p class="svlo-hint">Use your newest saved Resume Builder result and your portfolio data, if you have them.</p>
              <button type="button" class="svlo-btn" id="svlo-pull">Pull my data</button>
            </div>
            <p class="svlo-status" id="svlo-source-status" aria-live="polite"></p>
          </div>

          <div class="svlo-card" id="svlo-review-card">
            <h2>2. Review your profile</h2>
            <label>Your name <input type="text" id="svlo-name" autocomplete="name"></label>
            <label>Current headline <input type="text" id="svlo-headline" maxlength="220" aria-describedby="svlo-headline-count"></label>
            <p class="svlo-hint" id="svlo-headline-count">0 of 220 characters</p>
            <label>About section <textarea id="svlo-about" rows="5"></textarea></label>
            <label>Experience bullets, one per line <textarea id="svlo-experience" rows="6" placeholder="One achievement or duty per line"></textarea></label>
            <label>Skills, separated by commas <textarea id="svlo-skills" rows="3"></textarea></label>
            <label>Education and certificates <textarea id="svlo-education" rows="2"></textarea></label>
            <label>Proof links, one per line <textarea id="svlo-proof" rows="2" placeholder="Portfolio, GitHub, project or certificate links"></textarea></label>
            <fieldset class="svlo-checks"><legend>Already on your profile?</legend>
              <label class="svlo-check"><input type="checkbox" data-check="photo"> Profile photo</label>
              <label class="svlo-check"><input type="checkbox" data-check="banner"> Banner image</label>
              <label class="svlo-check"><input type="checkbox" data-check="featured"> Featured section</label>
              <label class="svlo-check"><input type="checkbox" data-check="custom_url"> Custom profile URL</label>
              <label class="svlo-check"><input type="checkbox" data-check="recommendations"> Recommendations</label>
              <label class="svlo-check"><input type="checkbox" data-check="open_to_work"> Open to Work already set (optional, not scored)</label>
            </fieldset>
          </div>

          <div class="svlo-card">
            <h2>3. Your target role</h2>
            <div id="svlo-track-picker">
              <label for="svlo-track-search">What role are you targeting?</label>
              <div class="svlo-combobox">
                <input type="search" id="svlo-track-search" autocomplete="off" placeholder="Type your job, for example nurse or electrician" role="combobox" aria-expanded="false" aria-controls="svlo-track-listbox" aria-autocomplete="list">
                <ul class="svlo-suggestions" id="svlo-track-listbox" role="listbox" aria-label="Matching roles" hidden></ul>
              </div>
              <p class="svlo-hint">Type your job and tap the matching role. Every industry is covered, from teacher and electrician to cleaner, doctor and farmer.</p>
            </div>
            <label>Or paste a target job posting (optional) <textarea id="svlo-posting" rows="4"></textarea></label>
            <div id="svlo-rubric">
              <h3>How your profile is scored, 100 points, no mystery</h3>
              <div class="svlo-rubric">
              <?php foreach (self::RUBRIC as $item) : ?>
                <div class="svlo-rubric-item"><b><?php echo esc_html($item['label']); ?>, <?php echo (int) $item['max']; ?> points</b><span><?php echo esc_html($item['about']); ?></span></div>
              <?php endforeach; ?>
              </div>
              <p class="svlo-hint">We score only what you give us and never invent employers, titles or numbers. Square-bracket placeholders mark where your true detail belongs. Replace every placeholder before you copy text to LinkedIn.</p>
            </div>
            <noscript><p class="svlo-hint">This tool needs JavaScript to score and rewrite your profile. The scoring rubric above shows exactly how it works.</p></noscript>
            <div class="svlo-actions">
              <button type="button" class="svlo-btn svlo-btn-primary" id="svlo-optimize">Score and optimize my profile</button>
            </div>
            <p class="svlo-status" id="svlo-status" aria-live="polite"></p>
          </div>

          <p class="svlo-sr-only" id="svlo-copy-status" aria-live="polite"></p>
          <div id="svlo-results"></div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    /* ---------- ajax: load / parse / ocr / pull ---------- */

    public static function ajax_load(): void {
        self::check_nonce();
        self::cleanup();
        if (is_user_logged_in()) { self::claim_for_user(get_current_user_id()); }
        wp_send_json_success(['loggedIn' => is_user_logged_in(), 'reports' => self::my_reports()]);
    }

    private static function my_reports(): array {
        if (!is_user_logged_in()) { return []; }
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT id, track, score_before, score_after, created_at FROM ' . self::table() . ' WHERE user_id=%d ORDER BY id DESC LIMIT 10',
            get_current_user_id()), ARRAY_A);
        $tracks = self::tracks();
        return array_map(static fn($r) => [
            'id' => (int) $r['id'],
            'trackLabel' => $tracks[$r['track']] ?? $r['track'],
            'scoreBefore' => (int) $r['score_before'],
            'scoreAfter' => (int) $r['score_after'],
            'createdAt' => $r['created_at'],
        ], $rows ?: []);
    }

    public static function ajax_my_reports(): void {
        self::check_nonce();
        if (!is_user_logged_in()) { wp_send_json_error(['message' => 'Log in to see your saved reports.'], 401); }
        self::claim_for_user(get_current_user_id());
        wp_send_json_success(['reports' => self::my_reports()]);
    }

    public static function ajax_delete_report(): void {
        self::check_nonce();
        if (!is_user_logged_in()) { wp_send_json_error(['message' => 'Log in first.'], 401); }
        $data = self::read_payload();
        $id = isset($data['id']) && is_numeric($data['id']) ? (int) $data['id'] : 0;
        global $wpdb;
        $deleted = $wpdb->delete(self::table(), ['id' => $id, 'user_id' => get_current_user_id()]);
        if (!$deleted) { wp_send_json_error(['message' => 'Report not found.'], 404); }
        wp_send_json_success(['deleted' => $id]);
    }

    private static function dedupe_list(string $text): string {
        $seen = [];
        $out = [];
        foreach (preg_split('/[,\n]+/', $text) ?: [] as $item) {
            $item = trim($item);
            $key = self::fold_text($item);
            if ($item === '' || isset($seen[$key])) { continue; }
            $seen[$key] = true;
            $out[] = $item;
        }
        return implode(', ', $out);
    }

    private static function clean_experience_lines(string $text): string {
        $out = [];
        foreach (preg_split('/\n+/', $text) ?: [] as $line) {
            $t = trim($line, " \t-•");
            if ($t === '') { continue; }
            $fold = self::fold_text($t);
            if (preg_match('/\b(jan|feb|mar|apr|may|jun|jul|aug|sep|sept|oct|nov|dec|january|february|march|april|june|july|august|september|october|november|december|janvier|fevrier|mars|avril|mai|juin|juillet|aout|septembre|octobre|novembre|decembre|enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|octubre|noviembre|diciembre)\b.*\b(19|20)\d{2}\b/', $fold)) { continue; }
            if (preg_match('/\b(full-time|full time|part-time|part time|contract|internship|self-employed|temps plein|temps partiel|tiempo completo|medio tiempo)\b/', $fold) && self::char_count($t) < 90) { continue; }
            if (preg_match('/^[A-Za-zÀ-ÿ\' .-]+,\s*[A-Za-zÀ-ÿ\' .-]+,\s*(Canada|Nigeria|United States|USA|United Kingdom|UK)$/', $t)) { continue; }
            if (preg_match('/^(contact info|coordonnees|informacion de contacto)$/i', $fold)) { continue; }
            if (preg_match('#^https?://#i', $t)) { continue; }
            $out[] = $t;
        }
        // Drop a leading title/company pair when real bullets follow.
        if (count($out) > 2) {
            $first = $out[0];
            $second = $out[1] ?? '';
            if (self::char_count($first) < 70 && self::char_count($second) < 70
                && !preg_match('/[.!?]$/', $first) && preg_match('/\b(school|hospital|clinic|company|limited|ltd|inc|university|college|bank|store|hotel|church|ministry|agency|centre|center)\b/i', $second)) {
                array_shift($out);
                array_shift($out);
            }
        }
        return implode("\n", array_values(array_unique($out)));
    }

    private static function parse_profile_text(string $raw): array {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $sections = ['about' => '', 'experience' => '', 'skills' => '', 'education' => ''];
        $current = '';
        $headLines = [];
        $headers = [
            'about' => ['about', 'summary', 'a propos', 'acerca de', 'resumen', 'profil', 'perfil'],
            'experience' => ['experience', 'work experience', 'employment history', 'experience professionnelle', 'experiencia', 'experiencia laboral', 'parcours'],
            'skills' => ['skills', 'skills and endorsements', 'top skills', 'competences', 'habilidades', 'aptitudes'],
            'education' => ['education', 'certifications', 'licenses and certifications', 'licences et certifications', 'educacion', 'certificaciones', 'formation', 'languages', 'langues', 'idiomas'],
            'other' => ['projects', 'recommendations', 'honors and awards', 'honours and awards', 'projets', 'recommandations', 'proyectos', 'recomendaciones', 'volunteering', 'benevolat', 'voluntariado'],
        ];
        foreach (preg_split('/\n/', $raw) ?: [] as $line) {
            $t = trim($line);
            $low = trim(self::fold_text($t), " :\t");
            $matched = null;
            foreach ($headers as $section => $names) {
                if (in_array($low, $names, true)) { $matched = $section; break; }
            }
            if ($matched !== null) { $current = $matched; continue; }
            if ($current === '' && $t !== '') {
                if (!preg_match('/^(contact info|coordonnees|informacion de contacto)$/i', self::fold_text($t))) { $headLines[] = $t; }
            } elseif (isset($sections[$current])) {
                $sections[$current] .= $line . "\n";
            }
        }
        // Drop a location line from the header block.
        $headLines = array_values(array_filter($headLines, static fn($l) => !preg_match('/^[A-Za-zÀ-ÿ\' .-]+,\s*[A-Za-zÀ-ÿ\' .-]+,\s*(Canada|Nigeria|United States|USA|United Kingdom|UK)$/', trim($l))));
        $name = $headLines[0] ?? '';
        $headline = $headLines[1] ?? '';
        if ($sections['about'] === '' && count($headLines) > 2) {
            $sections['about'] = implode("\n", array_slice($headLines, 2));
        }
        $experience = self::clean_experience_lines(trim($sections['experience']));
        $expLines = array_values(array_filter(array_map('trim', preg_split('/\n+/', $experience) ?: [])));
        if (count($expLines) > 1 && $headline !== '' && self::fold_text($expLines[0]) === self::fold_text($headline)) {
            array_shift($expLines);
            $experience = implode("\n", $expLines);
        }
        return [
            'name' => self::clean_line($name, 80),
            'headline' => self::clean_line($headline, 220),
            'about' => self::clean(trim($sections['about']), 6000),
            'experience' => self::clean($experience, 8000),
            'skills' => self::clean(self::dedupe_list(trim($sections['skills'])), 2000),
            'education' => self::clean(trim($sections['education']), 2000),
            'proof' => '',
        ];
    }

    private static function merge_profiles(array $profiles): array {
        $merged = ['name' => '', 'headline' => '', 'about' => '', 'experience' => '', 'skills' => '', 'education' => '', 'proof' => ''];
        foreach ($profiles as $profile) {
            foreach (['name', 'headline'] as $key) {
                if ($merged[$key] === '' && !empty($profile[$key])) { $merged[$key] = $profile[$key]; }
            }
            foreach (['about', 'experience', 'education'] as $key) {
                if (!empty($profile[$key]) && !str_contains($merged[$key], $profile[$key])) {
                    $merged[$key] = trim($merged[$key] . "\n" . $profile[$key]);
                }
            }
            if (!empty($profile['skills'])) {
                $merged['skills'] = self::dedupe_list(trim($merged['skills'] . ', ' . $profile['skills'], ', '));
            }
        }
        $merged['experience'] = self::clean_experience_lines($merged['experience']);
        return $merged;
    }

    public static function ajax_parse(): void {
        self::check_nonce();
        $data = self::read_payload();
        $rawField = self::str_field($data, 'raw');
        if ($rawField === null) { wp_send_json_error(['message' => 'That text could not be read. Paste plain text and try again.'], 422); }
        $raw = self::clean($rawField, 30000);
        if (mb_strlen($raw) < 40) {
            wp_send_json_error(['message' => 'Paste a little more of your profile first, at least your headline and About section.'], 422);
        }
        wp_send_json_success(['profile' => self::parse_profile_text($raw)]);
    }

    private static function pdf_text(string $binary): string {
        $text = '';
        if (preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $binary, $streams)) {
            foreach ($streams[1] as $stream) {
                $decoded = @gzuncompress($stream);
                if ($decoded === false) { $decoded = $stream; }
                if (preg_match_all('/\((?:[^()\\\\]|\\\\.)*\)\s*Tj/', $decoded, $parts)) {
                    foreach ($parts[0] as $part) {
                        $inner = substr($part, 1, strrpos($part, ')') - 1);
                        $text .= stripcslashes($inner) . "\n";
                    }
                }
                if (preg_match_all('/\[(.*?)\]\s*TJ/s', $decoded, $arrays)) {
                    foreach ($arrays[1] as $arr) {
                        if (preg_match_all('/\((?:[^()\\\\]|\\\\.)*\)/', $arr, $parts)) {
                            foreach ($parts[0] as $part) { $text .= stripcslashes(substr($part, 1, -1)); }
                            $text .= "\n";
                        }
                    }
                }
            }
        }
        return trim((string) preg_replace('/[^\P{C}\n]+/u', ' ', $text));
    }

    public static function ajax_ocr(): void {
        self::check_nonce();
        // Validate every file before any quota is touched.
        $files = [];
        if (!empty($_FILES['files']) && is_array($_FILES['files']['tmp_name'])) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            foreach ((array) $_FILES['files']['tmp_name'] as $i => $tmp) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
                if ($tmp !== '') { $files[] = ['tmp' => (string) $tmp, 'size' => (int) ($_FILES['files']['size'][$i] ?? 0)]; } // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            }
        } elseif (!empty($_FILES['file']['tmp_name'])) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            $files[] = ['tmp' => (string) $_FILES['file']['tmp_name'], 'size' => (int) ($_FILES['file']['size'] ?? 0)]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        }
        if (!$files) {
            wp_send_json_error(['message' => 'Choose one or more screenshots, or a PDF first.'], 422);
        }
        if (count($files) > 5) {
            wp_send_json_error(['message' => 'Upload up to 5 screenshots at a time: headline, About and Experience.'], 422);
        }
        $prepared = [];
        foreach ($files as $file) {
            if (!is_uploaded_file($file['tmp'])) { wp_send_json_error(['message' => 'That upload could not be read. Try again.'], 422); }
            if ($file['size'] <= 0 || $file['size'] > 8 * 1024 * 1024) {
                wp_send_json_error(['message' => 'Each file must be under 8 MB.'], 422);
            }
            $binary = (string) file_get_contents($file['tmp']);
            $info = @getimagesizefromstring($binary);
            if ($info && in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
                $prepared[] = ['kind' => 'image', 'binary' => $binary, 'mime' => (string) $info['mime']];
            } elseif (str_starts_with($binary, '%PDF')) {
                $text = self::pdf_text($binary);
                if (mb_strlen($text) < 40) {
                    wp_send_json_error(['message' => 'We could not read text from that PDF. Try screenshots, guided questions, or paste your profile text.'], 422);
                }
                $prepared[] = ['kind' => 'pdf', 'text' => $text];
            } else {
                wp_send_json_error(['message' => 'That file type is not supported. Use JPG, PNG or WebP screenshots, or a PDF export.'], 422);
            }
        }
        $needsOcr = (bool) array_filter($prepared, static fn($f) => $f['kind'] === 'image');
        if ($needsOcr && !class_exists('SVRB_OCR')) {
            wp_send_json_error(['message' => 'Screenshot reading is unavailable right now. Use guided questions or paste your profile text instead.'], 503);
        }
        if (!self::limit_allow('ocr', self::OCR_LIMIT)) {
            wp_send_json_error(['message' => is_user_logged_in()
                ? 'Fair-use limit reached for today. Guided questions and paste still work, and the limit resets tomorrow.'
                : 'Guests can read files in 3 batches a day. Log in free to keep going, or use guided questions.'], 429);
        }
        $profiles = [];
        $rawAll = [];
        foreach ($prepared as $file) {
            if ($file['kind'] === 'pdf') {
                $profiles[] = self::parse_profile_text($file['text']);
                $rawAll[] = $file['text'];
                continue;
            }
            $text = SVRB_OCR::extract(base64_encode($file['binary']), $file['mime']);
            if (is_wp_error($text)) {
                wp_send_json_error(['message' => $text->get_error_message()], 503);
            }
            $profiles[] = self::parse_profile_text((string) $text);
            $rawAll[] = (string) $text;
        }
        wp_send_json_success([
            'profile' => self::merge_profiles($profiles),
            'raw' => mb_substr(implode("\n\n", $rawAll), 0, 20000),
            'filesRead' => count($prepared),
        ]);
    }

    public static function ajax_pull(): void {
        self::check_nonce();
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => 'Log in free to pull your saved Resume Builder and portfolio data, or answer the guided questions.', 'loginUrl' => wp_login_url(home_url('/tools/linkedin-profile-optimizer/'))], 401);
        }
        global $wpdb;
        $uid = get_current_user_id();
        $profile = ['name' => '', 'headline' => '', 'about' => '', 'experience' => '', 'skills' => '', 'education' => '', 'proof' => ''];
        $found = [];
        $rt = $wpdb->prefix . 'sv_resume_translations';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $rt)) === $rt) {
            $row = $wpdb->get_row($wpdb->prepare("SELECT original_text, result_json FROM {$rt} WHERE user_id=%d ORDER BY id DESC LIMIT 1", $uid), ARRAY_A);
            if ($row) {
                $parsed = self::parse_profile_text((string) $row['original_text']);
                $profile = array_merge($profile, array_filter($parsed));
                if ($profile['experience'] === '') {
                    $profile['experience'] = self::clean(self::clean_experience_lines((string) $row['original_text']), 8000);
                }
                $found[] = 'saved resume';
            }
        }
        $pt = $wpdb->prefix . 'svpb_portfolios';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $pt)) === $pt) {
            $p = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$pt} WHERE user_id=%d ORDER BY id DESC LIMIT 1", $uid), ARRAY_A);
            if ($p) {
                if (!empty($p['name'])) { $profile['name'] = self::clean_line((string) $p['name'], 80); }
                if (!empty($p['headline'])) { $profile['headline'] = self::clean_line((string) $p['headline'], 220); }
                elseif (!empty($p['role'])) { $profile['headline'] = self::clean_line((string) $p['role'], 220); }
                $bio = trim((string) ($p['bio_full'] ?? '')) ?: trim((string) ($p['bio_short'] ?? ''));
                if ($bio !== '') { $profile['about'] = self::clean($bio, 6000); }
                $skills = json_decode((string) ($p['skills'] ?? ''), true);
                if (is_array($skills) && $skills) { $profile['skills'] = self::dedupe_list(implode(', ', array_map('strval', $skills))); }
                if (($p['status'] ?? '') === 'published' && !empty($p['slug'])) {
                    $profile['proof'] = home_url('/portfolio/' . $p['slug'] . '/');
                }
                $found[] = 'portfolio';
            }
        }
        if (!$found) {
            wp_send_json_error(['message' => 'No saved resume or portfolio found yet. Answer the guided questions, or build your resume first in the Resume Builder.'], 404);
        }
        wp_send_json_success(['profile' => $profile, 'found' => $found]);
    }

    /* ---------- optimize ---------- */

    private static function gap_links(array $gapKeywords): array {
        $out = [];
        foreach ($gapKeywords as $kw) {
            $link = null;
            if (class_exists('SVIP_Gaps')) {
                $resolved = SVIP_Gaps::resolve($kw);
                if ($resolved) {
                    $link = ['courseTitle' => $resolved['courseTitle'], 'courseUrl' => $resolved['courseUrl'], 'lessonTitle' => $resolved['lessonTitle'], 'lessonUrl' => $resolved['lessonUrl']];
                }
            }
            $out[] = ['keyword' => $kw, 'link' => $link, 'catalogueUrl' => $link ? 'https://skillzversity.com/courses/' : ''];
        }
        return $out;
    }

    private static function fallback_rewrite(array $p, string $trackLabel, array $supported, array $gaps): array {
        $skillsTop = array_slice(array_filter(array_map('trim', preg_split('/[,\n]+/', $p['skills']) ?: [])), 0, 3);
        $skillText = $skillsTop ? implode(', ', $skillsTop) : implode(', ', array_slice($supported, 0, 3));
        $hasExperience = trim($p['experience']) !== '';
        $rolePhrase = $hasExperience ? $trackLabel : 'Aspiring ' . $trackLabel;
        $headlines = array_values(array_filter([
            $rolePhrase . ($skillText ? ' | ' . $skillText : ''),
            $rolePhrase . ' helping teams with ' . ($skillText ?: 'reliable, careful work'),
            'Aspiring ' . $trackLabel . ($skillText ? ' | ' . $skillText : '') . ' | Open to opportunities',
            ($skillText ? $skillText . ' | ' : '') . 'Open to ' . $trackLabel . ' opportunities',
            $rolePhrase . ' | Focused on honest, careful work | Open to connect',
        ]));
        $about = ($hasExperience
            ? 'I work in ' . $trackLabel . ($skillText ? ' and bring skills in ' . $skillText . '.' : '.')
            : 'I am preparing for ' . $trackLabel . ' work' . ($skillText ? ' and building skills in ' . $skillText . '.' : '.'))
            . ' [Add one true example of your work and its result.]'
            . ' I am looking for opportunities where I can [add the value you bring].'
            . ' Connect with me or send a message to talk about how I can help.';
        $bullets = [];
        foreach (array_filter(array_map('trim', preg_split('/\n+/', $p['experience']) ?: [])) as $line) {
            $cleanLine = ltrim($line, "-• \t");
            if (preg_match('/^(role|poste|puesto)\s*:/i', $cleanLine)) { continue; }
            $hasNumber = (bool) preg_match('/\d/', (string) preg_replace('/\b(19|20)\d{2}\b/', '', $cleanLine));
            $bullets[] = [
                'original' => $cleanLine,
                'improved' => ucfirst($cleanLine) . ($hasNumber ? '' : ' [add your true number or result]'),
                'flag' => $hasNumber ? '' : 'No number yet. Add a true result if you have one.',
            ];
        }
        return [
            'headlines' => $headlines,
            'about' => $about,
            'bullets' => array_slice($bullets, 0, 12),
            'supportedKeywords' => $supported,
            'gapKeywords' => $gaps,
            'postIdeas' => [
                ['hook' => 'One thing I learned doing ' . $trackLabel . ' work', 'idea' => 'Share a real lesson from your own experience and what you changed because of it.'],
                ['hook' => 'A small project I am proud of', 'idea' => 'Show one true project, the problem, what you did, and the result. Link your portfolio.'],
                ['hook' => 'How I approach a common ' . $trackLabel . ' task', 'idea' => 'Walk through your real steps in plain words. Teach, do not boast.'],
                ['hook' => 'A tool that saves me time', 'idea' => 'Name a tool you truly use, what it replaced, and one tip others can copy.'],
                ['hook' => 'What I am learning next', 'idea' => 'Name the skill you are building and why. Invite advice from people ahead of you.'],
            ],
            'recommendationMessages' => [
                'Hello [name], I hope you are well. We worked together on [true project or team]. Would you be willing to write a short LinkedIn recommendation about my work on [specific true contribution]? I am happy to return the favor. Thank you.',
                'Hello [name], I am updating my LinkedIn profile for ' . $trackLabel . ' roles. If you feel able, a brief recommendation about [true work you saw] would mean a lot. No pressure at all if time is tight. Thank you.',
            ],
        ];
    }

    /** Remove sentences that claim gap keywords as possessed skills. */
    private static function strip_gap_claims(string $text, array $gaps): string {
        if (!$gaps || trim($text) === '') { return $text; }
        $sentences = preg_split('/(?<=[.!?])\s+/', $text) ?: [$text];
        $kept = [];
        foreach ($sentences as $sentence) {
            $gapHits = self::keyword_hits($sentence, $gaps);
            $claims = (bool) preg_match('/\b(bring|have|has|skills? in|strong|experienced|expert|proficient|foundation in|background in|known for)\b/i', $sentence);
            if ($gapHits && $claims && count($gapHits) >= 2) { continue; }
            if (count($gapHits) === 1 && preg_match('/\b(strong|expert|proficient|experienced)\s+' . preg_quote($gapHits[0], '/') . '\b/i', $sentence)) {
                $sentence = (string) preg_replace('/\b(strong|expert|proficient|experienced)\s+' . preg_quote($gapHits[0], '/') . '\b/i', 'growing ' . $gapHits[0], $sentence);
            }
            $kept[] = $sentence;
        }
        return trim(implode(' ', $kept));
    }

    /** Headlines must not claim a title, credential or name the user did not give. */
    private static function guard_headline(string $headline, array $p, string $track, string $trackLabel): string {
        $headline = trim($headline);
        if ($p['name'] !== '' && stripos($headline, $p['name']) === 0) {
            $headline = trim(ltrim(substr($headline, strlen($p['name'])), " |-–—"));
        }
        $history = implode("\n", [$p['headline'], $p['about'], $p['experience'], $p['education'] ?? '']);
        $titleWords = self::title_words()[$track] ?? [];
        $holdsTitle = (bool) self::keyword_hits($history, $titleWords)
            || ($trackLabel !== 'General' && stripos($history, $trackLabel) !== false);
        if (!$holdsTitle && $trackLabel !== 'General') {
            $headline = (string) preg_replace('/^' . preg_quote($trackLabel, '/') . '\b/i', 'Aspiring ' . $trackLabel, $headline);
            foreach ($titleWords as $word) {
                $headline = (string) preg_replace('/^' . preg_quote($word, '/') . '\b/i', 'Aspiring ' . ucwords($word), $headline);
            }
        }
        if (!preg_match('/\b(graduat\w*|degree|diploma|bachelor|master)\b/i', $history)) {
            $headline = (string) preg_replace('/\b[\w ]*Graduate\b/i', 'Aspiring professional', $headline);
        }
        if (trim($p['experience']) === '') {
            $headline = (string) preg_replace('/\b(Professional|Specialist|Expert)\b/i', 'Aspiring professional', $headline);
            $headline = (string) preg_replace('/Aspiring professional\s+Aspiring professional/i', 'Aspiring professional', $headline);
        }
        $headline = (string) preg_replace('/\bGeneral Interview\b/i', 'General', $headline);
        $headline = (string) preg_replace('/\s*\|\s*General\s*$/i', '', $headline);
        return trim($headline, " |-");
    }

    private static function ai_rewrite(array $p, string $trackLabel, string $posting, array $supported, array $gaps): ?array {
        if (!class_exists('SV_AI') || !SV_AI::is_available()) {
            return null;
        }
        $system = 'You are an honest LinkedIn profile coach at Skillzversity. You rewrite ONLY from facts the user gave. You never invent employers, titles, dates, certifications, skills or numbers. Where a metric is missing you write a square-bracket placeholder like [add your true number]. No engagement bait, no fake stories, no asterisks, no markdown. Output ONLY one valid JSON object.';
        $education = $p['education'] ?? ''; $input = "NAME: {$p['name']}\nCURRENT HEADLINE: {$p['headline']}\nABOUT: {$p['about']}\nEXPERIENCE:\n{$p['experience']}\nSKILLS: {$p['skills']}\nEDUCATION: {$education}\nPROOF LINKS: {$p['proof_links']}";
        $supportedText = implode(', ', $supported);
        $gapsText = implode(', ', $gaps);
        $prompt = <<<PROMPT
Optimize this LinkedIn profile for a {$trackLabel} target role.

USER PROFILE, the only facts you may use:
{$input}

TARGET JOB POSTING, may be empty:
{$posting}

SUPPORTED KEYWORDS already proven by the history: {$supportedText}
GAP KEYWORDS not yet proven: {$gapsText}

Return JSON with EXACTLY this shape:
{
  "headlines": ["5 options, each under 220 characters, role plus skills plus value, honest"],
  "about": "first-person About section, 120 to 220 words, keywords supported by history, placeholders for missing metrics, ends with a clear next step",
  "bullets": [{"original": "user line", "improved": "stronger bullet, action verb first, supported numbers only", "flag": "empty, or why a claim is unsupported"}],
  "postIdeas": [{"hook": "first line", "idea": "what to write, from real projects or skills only"}],
  "recommendationMessages": ["2 polite request drafts with square-bracket placeholders"]
}

Rules: exactly 5 headlines, exactly 5 post ideas, exactly 2 recommendation messages. One bullet object per user experience line, same order, maximum 12. Flag any bullet claiming a result with no evidence in the profile. Never add a skill, employer, title or number the user did not give. GAP KEYWORDS are skills the user does NOT have yet: never mention them in headlines or About as possessed, strong, or experienced. Carry every true number the user gave into the About and bullets instead of replacing it with a placeholder. If the user has no experience in the target role, use Aspiring or Transitioning framing and never claim the target title, Professional, Specialist, or Graduate. Never start a headline or About with the user name. Write in the same language as the user profile.
PROMPT;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $raw = SV_AI::complete($prompt, $system);
            if (is_wp_error($raw)) {
                return null;
            }
            $t = trim((string) $raw);
            $t = preg_replace('/^```(?:json)?\s*/i', '', $t);
            $t = preg_replace('/\s*```$/', '', (string) $t);
            $start = strpos((string) $t, '{');
            $end = strrpos((string) $t, '}');
            if ($start === false || $end === false) {
                continue;
            }
            $data = json_decode(substr((string) $t, $start, $end - $start + 1), true);
            if (is_array($data) && !empty($data['headlines']) && !empty($data['about'])) {
                return $data;
            }
        }
        return null;
    }

    public static function ajax_optimize(): void {
        self::check_nonce();
        self::cleanup();
        $data = self::read_payload();
        // Validate types and content before any quota is touched.
        foreach (['name', 'headline', 'about', 'experience', 'skills', 'education', 'proof', 'posting', 'partner', 'track'] as $field) {
            if (self::str_field($data, $field) === null) {
                wp_send_json_error(['message' => 'Some profile fields could not be read. Check the form and try again.'], 422);
            }
        }
        if (isset($data['checks']) && !is_array($data['checks'])) {
            wp_send_json_error(['message' => 'Some profile fields could not be read. Check the form and try again.'], 422);
        }
        $tracks = self::tracks();
        $track = sanitize_key((string) ($data['track'] ?? 'general'));
        if (!isset($tracks[$track])) { $track = 'general'; }
        $checks = [];
        foreach (['photo', 'banner', 'featured', 'custom_url', 'recommendations', 'open_to_work'] as $c) {
            $checks[$c] = !empty($data['checks'][$c]) && $data['checks'][$c] !== 'false';
        }
        $p = [
            'name' => self::clean_line((string) ($data['name'] ?? ''), 80),
            'headline' => self::clean_line((string) ($data['headline'] ?? ''), 300),
            'about' => self::clean((string) ($data['about'] ?? ''), 6000),
            'experience' => self::clean(self::clean_experience_lines((string) ($data['experience'] ?? '')), 8000),
            'skills' => self::clean(self::dedupe_list((string) ($data['skills'] ?? '')), 2000),
            'education' => self::clean((string) ($data['education'] ?? ''), 2000),
            'proof_links' => self::clean((string) ($data['proof'] ?? ''), 1000),
            'checks' => $checks,
        ];
        $posting = self::clean((string) ($data['posting'] ?? ''), 8000);
        $partner = self::partner_code((string) ($data['partner'] ?? ''));
        if (mb_strlen($p['headline'] . $p['about'] . $p['experience'] . $p['skills']) < 60) {
            wp_send_json_error(['message' => 'Add a little more of your profile first: headline, About, experience or skills.'], 422);
        }
        // Duplicate submit within two minutes returns the same report, no new AI cost.
        $visitor = is_user_logged_in() ? 'u' . get_current_user_id() : substr(self::guest_hash(), 0, 16);
        $dupeKey = 'svlo_dupe_' . hash('sha256', $visitor . '|' . wp_json_encode([$p, $track, $posting]));
        $existingId = (int) get_transient($dupeKey);
        if ($existingId > 0) {
            global $wpdb;
            $row = $wpdb->get_row($wpdb->prepare('SELECT report_json, claim_token FROM ' . self::table() . ' WHERE id=%d', $existingId), ARRAY_A);
            if ($row) {
                $report = json_decode((string) $row['report_json'], true) ?: [];
                $report['reportId'] = $existingId;
                $report['claimToken'] = (string) $row['claim_token'];
                wp_send_json_success(['report' => $report]);
            }
        }
        if (!self::limit_allow('optimize', self::GUEST_LIMIT)) {
            wp_send_json_error(['message' => is_user_logged_in()
                ? 'Fair-use limit reached for today: 30 optimizations per account per day. Your text stays on this screen and the limit resets tomorrow.'
                : 'Guests can optimize 3 profiles a day. Log in free to keep going. Your text stays on this screen.'], 429);
        }
        self::partner_record($partner, 'started');

        $bank = self::keyword_bank()[$track] ?? self::keyword_bank()['general'];
        $allText = implode("\n", [$p['headline'], $p['about'], $p['experience'], $p['skills'], $p['education']]);
        $supported = self::keyword_hits($allText, $bank);
        $gaps = array_values(array_diff($bank, $supported));
        $postingGaps = [];
        if ($posting !== '') {
            foreach (self::posting_keywords($posting, $track) as $kw) {
                if (!in_array($kw, $supported, true) && !in_array($kw, $gaps, true)) {
                    $postingGaps[] = $kw;
                }
            }
        }
        $allGaps = array_merge($gaps, $postingGaps);
        $before = self::score_profile($p, $track, $posting);
        $rewrite = self::ai_rewrite($p, $tracks[$track], $posting, $supported, array_slice($allGaps, 0, 8));
        $aiUsed = $rewrite !== null;
        if (!$rewrite) {
            $rewrite = self::fallback_rewrite($p, $tracks[$track], $supported, array_slice($allGaps, 0, 8));
        }

        // Numbers may only come from the user profile, never from the job posting.
        $headlines = [];
        foreach ((array) ($rewrite['headlines'] ?? []) as $h) {
            if (!is_string($h)) { continue; }
            $h = self::guard_headline($h, $p, $track, $tracks[$track]);
            $h = self::strip_gap_claims($h, $allGaps);
            $h = self::honesty_guard_numbers(self::clean_line($h, 220), $allText);
            if ($h !== '') {
                $headlines[] = ['text' => $h, 'chars' => self::char_count($h), 'limit' => 220];
            }
            if (count($headlines) >= 5) { break; }
        }
        if (count($headlines) < 5) {
            $fallback = self::fallback_rewrite($p, $tracks[$track], $supported, $allGaps);
            foreach ($fallback['headlines'] as $h) {
                if (count($headlines) >= 5) { break; }
                $h = self::clean_line(self::guard_headline($h, $p, $track, $tracks[$track]), 220);
                if ($h !== '' && !in_array($h, array_column($headlines, 'text'), true)) {
                    $headlines[] = ['text' => $h, 'chars' => self::char_count($h), 'limit' => 220];
                }
            }
        }
        $about = self::strip_gap_claims((string) ($rewrite['about'] ?? ''), $allGaps);
        $about = (string) preg_replace('/^(Hello|Hi),?\s+I am\s+' . preg_quote($p['name'], '/') . '\.?\s*/i', '', $about);
        $about = self::fill_known_placeholders($about, $allText);
        $about = self::honesty_guard_numbers(self::clean($about, 2600), $allText);
        $bullets = [];
        foreach ((array) ($rewrite['bullets'] ?? []) as $b) {
            if (!is_array($b)) { continue; }
            $improved = self::fill_known_placeholders((string) ($b['improved'] ?? ''), $allText);
            $bullets[] = [
                'original' => self::clean_line(is_string($b['original'] ?? null) ? $b['original'] : '', 400),
                'improved' => self::honesty_guard_numbers(self::clean_line($improved, 500), $allText),
                'flag' => self::clean_line(is_string($b['flag'] ?? null) ? $b['flag'] : '', 240),
            ];
            if (count($bullets) >= 12) { break; }
        }
        $postIdeas = [];
        foreach ((array) ($rewrite['postIdeas'] ?? []) as $idea) {
            if (!is_array($idea)) { continue; }
            $postIdeas[] = [
                'hook' => self::honesty_guard_numbers(self::clean_line(is_string($idea['hook'] ?? null) ? $idea['hook'] : '', 200), $allText),
                'idea' => self::honesty_guard_numbers(self::clean(is_string($idea['idea'] ?? null) ? $idea['idea'] : '', 500), $allText),
            ];
            if (count($postIdeas) >= 5) { break; }
        }
        $recs = [];
        foreach ((array) ($rewrite['recommendationMessages'] ?? []) as $r) {
            if (!is_string($r)) { continue; }
            $r = self::strip_gap_claims($r, $allGaps);
            if (trim($p['experience']) === '') {
                $r = (string) preg_replace('/our past collaboration/i', 'my studies and preparation', $r);
            }
            $recs[] = self::honesty_guard_numbers(self::clean($r, 800), $allText);
            if (count($recs) >= 2) { break; }
        }

        $proofInfo = $before['proof'];
        $portfolioUrl = $proofInfo['verifiedPortfolio'];
        $featuredTip = $portfolioUrl !== ''
            ? 'Add your portfolio link to Featured so employers open proof first: ' . $portfolioUrl
            : ($proofInfo['invalidPortfolio']
                ? 'That portfolio link could not be verified as published. Publish your portfolio at skillzversity.com/tools/portfolio-builder/ first, then add its link to Featured.'
                : 'Build a free Skillzversity portfolio at skillzversity.com/tools/portfolio-builder/, then add its link to Featured so employers open proof first.');
        $checklist = [
            ['key' => 'photo', 'done' => $checks['photo'], 'title' => 'Profile photo', 'tip' => 'Use a clear head-and-shoulders photo, plain background, friendly expression, only you in the frame. Free phone portrait mode works well.'],
            ['key' => 'banner', 'done' => $checks['banner'], 'title' => 'Banner image', 'tip' => 'Make a free 1584 by 396 banner at canva.com with your role and one line of value. Keep text away from the left side where your photo sits.'],
            ['key' => 'featured', 'done' => $checks['featured'], 'title' => 'Featured section', 'tip' => $featuredTip],
            ['key' => 'custom_url', 'done' => $checks['custom_url'], 'title' => 'Custom profile URL', 'tip' => 'Set linkedin.com/in/your-name so your link looks professional on a resume. Keep it short and free of numbers if you can.'],
            ['key' => 'recommendations', 'done' => $checks['recommendations'], 'title' => 'Recommendations', 'tip' => 'Ask two people who saw your real work. Use the draft messages in this report and make each one specific.'],
            ['key' => 'open_to_work', 'done' => $checks['open_to_work'], 'title' => 'Open to Work setting', 'tip' => 'Your choice, not scored. All LinkedIn members shows the photo frame to everyone, including people at your current company. Recruiters only is quieter and LinkedIn tries to hide it from your current company, but no setting is fully hidden. Choose based on your situation.'],
        ];

        // Deterministic after estimate: same input, same movement, assumptions stated.
        $afterProfile = $p;
        $skillText = implode(', ', array_slice($supported, 0, 3));
        $afterProfile['headline'] = self::clean_line(
            ($tracks[$track] === 'General' ? 'Professional' : $tracks[$track])
            . ($skillText ? ' | ' . $skillText : '')
            . ' | Helping teams with reliable, careful work', 220);
        $afterProfile['about'] = trim(
            'I work in ' . $tracks[$track] . ' and bring ' . ($skillText ?: 'careful, reliable work') . ' to every task. '
            . str_repeat('I focus on honest work, clear communication, and steady follow-through with the people I serve. ', 5)
            . 'Connect with me or send a message to talk about how I can help.');
        $afterProfile['skills'] = self::dedupe_list(trim($p['skills'] . ', ' . implode(', ', $supported), ', '));
        $after = self::score_profile($afterProfile, $track, $posting);
        // Applying rewrites never lowers a part below the before score.
        foreach ($after['parts'] as $key => $value) {
            $after['parts'][$key] = max($value, $before['parts'][$key]);
        }
        $after['total'] = array_sum($after['parts']);
        $after['why'] = $before['why'];

        $gapReport = self::gap_links(array_slice($gaps, 0, 8));
        foreach (array_slice($postingGaps, 0, 4) as $kw) {
            $gapReport[] = ['keyword' => $kw, 'link' => null, 'catalogueUrl' => '', 'note' => 'Mentioned in the job posting you pasted. Learn it only if the role truly needs it.'];
        }
        $report = [
            'name' => $p['name'],
            'track' => $track,
            'trackLabel' => $tracks[$track],
            'scoreBefore' => $before,
            'scoreAfter' => $after,
            'afterAssumptions' => 'After score is an estimate. It assumes you apply a headline and About rewrite, add the supported skills to your skills list, and keep completeness and proof links unchanged. Same input always gives the same estimate.',
            'headlines' => $headlines,
            'about' => ['text' => $about, 'chars' => self::char_count($about), 'limit' => 2600],
            'bullets' => $bullets,
            'supportedKeywords' => $supported,
            'gapKeywords' => $gapReport,
            'topSkillsOrder' => array_slice(array_filter(array_map('trim', explode(',', self::dedupe_list(implode(', ', array_merge($supported, array_filter(array_map('trim', preg_split('/[,\n]+/', $p['skills']) ?: [])))))))), 0, 10),
            'checklist' => $checklist,
            'postIdeas' => $postIdeas,
            'recommendationMessages' => $recs,
            'aiUsed' => $aiUsed,
        ];

        global $wpdb;
        $claim = bin2hex(random_bytes(16));
        $wpdb->insert(self::table(), [
            'user_id' => get_current_user_id(),
            'guest_hash' => is_user_logged_in() ? '' : self::guest_hash(),
            'claim_token' => $claim,
            'partner' => in_array($partner, self::partner_allowlist(), true) ? $partner : '',
            'track' => $track,
            'score_before' => $before['total'],
            'score_after' => $after['total'],
            'report_json' => wp_json_encode($report),
            'created_at' => current_time('mysql'),
            'expires_at' => is_user_logged_in() ? null : gmdate('Y-m-d H:i:s', current_time('timestamp') + 2 * HOUR_IN_SECONDS),
        ]);
        $reportId = (int) $wpdb->insert_id;
        set_transient($dupeKey, $reportId, 2 * MINUTE_IN_SECONDS);
        if (!is_user_logged_in() && !headers_sent()) {
            setcookie('svlo_claim', $claim, ['expires' => time() + 2 * HOUR_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
        }
        self::partner_record($partner, 'finished', $before['total'], $after['total']);
        $report['reportId'] = $reportId;
        $report['claimToken'] = $claim;
        wp_send_json_success(['report' => $report]);
    }

    /* ---------- download and claim ---------- */

    public static function claim_on_login($userLogin, $user): void {
        self::claim_for_user((int) $user->ID);
    }

    public static function claim_on_register($uid): void {
        self::claim_for_user((int) $uid);
    }

    private static function claim_for_user(int $uid, string $explicitToken = ''): void {
        $token = $explicitToken;
        if ($token === '') {
            $token = isset($_COOKIE['svlo_claim']) ? sanitize_text_field(wp_unslash((string) $_COOKIE['svlo_claim'])) : '';
        }
        if ($token === '' && isset($_GET['svlo_claim'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $token = sanitize_text_field(wp_unslash((string) $_GET['svlo_claim'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        }
        if ($token === '' || !preg_match('/^[a-f0-9]{32}$/', $token)) { return; }
        global $wpdb;
        // Expired guest reports can never be claimed.
        $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET user_id=%d, expires_at=NULL WHERE claim_token=%s AND user_id=0 AND (expires_at IS NULL OR expires_at > %s)',
            $uid, $token, current_time('mysql')));
    }

    private static function report_text(array $r): string {
        $lines = [];
        $lines[] = 'AI LinkedIn Profile Optimizer report';
        $lines[] = 'Target role: ' . ($r['trackLabel'] ?? '');
        $lines[] = 'Score before: ' . ($r['scoreBefore']['total'] ?? 0) . ' of 100';
        $lines[] = 'Score after applying rewrites (estimate): ' . ($r['scoreAfter']['total'] ?? 0) . ' of 100';
        if (!empty($r['afterAssumptions'])) { $lines[] = $r['afterAssumptions']; }
        $lines[] = 'Replace every square-bracket placeholder with your true detail before copying to LinkedIn.';
        $lines[] = '';
        $lines[] = 'HEADLINE OPTIONS';
        foreach ((array) ($r['headlines'] ?? []) as $h) { $lines[] = '- ' . ($h['text'] ?? ''); }
        $lines[] = '';
        $lines[] = 'ABOUT';
        $lines[] = (string) ($r['about']['text'] ?? '');
        $lines[] = '';
        $lines[] = 'EXPERIENCE BULLETS';
        foreach ((array) ($r['bullets'] ?? []) as $b) {
            $lines[] = '- ' . ($b['improved'] ?? '');
            if (!empty($b['flag'])) { $lines[] = '  Note: ' . $b['flag']; }
        }
        $lines[] = '';
        $lines[] = 'SKILLS TO ADD NOW';
        $lines[] = implode(', ', (array) ($r['supportedKeywords'] ?? []));
        $lines[] = '';
        $lines[] = 'GAPS TO LEARN FIRST';
        foreach ((array) ($r['gapKeywords'] ?? []) as $g) { $lines[] = '- ' . ($g['keyword'] ?? '') . (!empty($g['note']) ? ' (' . $g['note'] . ')' : ''); }
        $lines[] = '';
        $lines[] = 'COMPLETENESS CHECKLIST';
        foreach ((array) ($r['checklist'] ?? []) as $c) { $lines[] = '- ' . ($c['title'] ?? '') . ': ' . ($c['tip'] ?? ''); }
        $lines[] = '';
        $lines[] = 'CONTENT STARTER PACK';
        foreach ((array) ($r['postIdeas'] ?? []) as $idea) { $lines[] = '- ' . ($idea['hook'] ?? '') . ' — ' . ($idea['idea'] ?? ''); }
        $lines[] = '';
        $lines[] = 'RECOMMENDATION REQUEST DRAFTS';
        foreach ((array) ($r['recommendationMessages'] ?? []) as $m) { $lines[] = $m; $lines[] = ''; }
        $lines[] = 'Apply these changes yourself on LinkedIn. Skillzversity never logs in to your account. This tool is not affiliated with LinkedIn.';
        return implode("\n", $lines);
    }

    private static function make_pdf(string $text, string $title): string {
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            foreach (str_split(wordwrap($line, 92, "\n", true), 1000) as $chunk) {
                foreach (explode("\n", $chunk) as $part) {
                    $lines[] = $part;
                }
            }
        }
        $pages = array_chunk($lines, 46);
        if (!$pages) { $pages = [['']]; }
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        $next = 3;
        $pageIds = [];
        foreach ($pages as $pageLines) {
            $contentId = $next++;
            $pageId = $next++;
            $stream = "BT /F1 16 Tf 48 780 Td (" . self::pdf_escape($title) . ") Tj ET\n";
            $y = 748;
            foreach ($pageLines as $line) {
                $stream .= "BT /F1 10 Tf 48 {$y} Td (" . self::pdf_escape($line) . ") Tj ET\n";
                $y -= 15;
            }
            $objects[$contentId] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream';
            $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents ' . $contentId . ' 0 R /Resources << /Font << /F1 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> >> >> >>';
            $pageIds[] = $pageId;
            $kids[] = $pageId . ' 0 R';
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $max = max(array_keys($objects));
        $pdf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= "trailer\n<< /Size " . ($max + 1) . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }

    private static function pdf_escape(string $s): string {
        $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s;
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }

    public static function download(): void {
        $id = isset($_GET['report']) ? (int) $_GET['report'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $format = isset($_GET['format']) ? sanitize_key(wp_unslash((string) $_GET['format'])) : 'pdf'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $token = isset($_GET['token']) ? sanitize_text_field(wp_unslash((string) $_GET['token'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!is_user_logged_in()) {
            $back = home_url('/tools/linkedin-profile-optimizer/');
            wp_safe_redirect(wp_login_url($back . '?svlo_claim=' . rawurlencode($token)));
            exit;
        }
        self::claim_for_user(get_current_user_id(), $token);
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id=%d AND user_id=%d', $id, get_current_user_id()), ARRAY_A);
        if (!$row) {
            wp_die('Report not found. Run the optimizer again to create a fresh report.', 'Report not found', ['response' => 404]);
        }
        $report = json_decode((string) $row['report_json'], true) ?: [];
        $text = self::report_text($report);
        if ($format === 'txt') {
            header('Content-Type: text/plain; charset=utf-8');
            header('Content-Disposition: attachment; filename="linkedin-profile-report.txt"');
            echo $text; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            exit;
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="linkedin-profile-report.pdf"');
        echo self::make_pdf($text, 'LinkedIn Profile Report'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    /* ---------- admin ---------- */

    public static function admin_menu(): void {
        add_submenu_page('tools.php', 'LinkedIn Partner Report', 'LinkedIn Partner Report', 'manage_options', 'svlo-partner-report', [self::class, 'admin_page']);
    }

    public static function admin_page(): void {
        if (!current_user_can('manage_options')) { wp_die('Not allowed.'); }
        if (isset($_POST['svlo_allowlist']) && check_admin_referer('svlo_allowlist')) {
            $raw = sanitize_textarea_field(wp_unslash((string) $_POST['svlo_allowlist']));
            $codes = array_values(array_unique(array_filter(array_map(
                static fn($c) => self::partner_code(trim($c)),
                preg_split('/[\s,]+/', $raw) ?: []))));
            update_option('svlo_partner_allowlist', $codes, false);
            echo '<div class="notice notice-success"><p>Partner allowlist saved. Only these codes record stats.</p></div>';
        }
        $stats = get_option('svlo_partner_stats', []);
        if (isset($_GET['csv']) && check_admin_referer('svlo_csv')) {
            header('Content-Type: text/csv');
            header('Content-Disposition: attachment; filename="linkedin-partner-report.csv"');
            echo "partner,started,finished,avg_before,avg_after,avg_movement\n";
            foreach ((array) $stats as $code => $row) {
                $finished = (int) ($row['finished'] ?? 0);
                if ($finished > 0) {
                    $before = round(((int) ($row['before_sum'] ?? 0)) / $finished, 1);
                    $after = round(((int) ($row['after_sum'] ?? 0)) / $finished, 1);
                    $movement = round($after - $before, 1);
                } else {
                    $before = $after = $movement = '';
                }
                echo esc_html($code) . ',' . (int) ($row['started'] ?? 0) . ',' . $finished . ',' . $before . ',' . $after . ',' . $movement . "\n";
            }
            exit;
        }
        echo '<div class="wrap"><h1>LinkedIn Partner Report</h1>';
        echo '<p>Aggregate only. No individual profile data is shown here. One started and one finished count per visitor per partner per day.</p>';
        echo '<h2>Partner allowlist</h2><p>Only codes listed here record stats. Invented codes are ignored.</p>';
        echo '<form method="post">' . wp_nonce_field('svlo_allowlist', '_wpnonce', true, false);
        echo '<textarea name="svlo_allowlist" rows="3" cols="50" placeholder="one partner code per line">' . esc_textarea(implode("\n", self::partner_allowlist())) . '</textarea><br>';
        echo '<button class="button button-primary" type="submit">Save allowlist</button></form>';
        echo '<p><a class="button" href="' . esc_url(wp_nonce_url(admin_url('tools.php?page=svlo-partner-report&csv=1'), 'svlo_csv')) . '">Download CSV</a></p>';
        echo '<table class="widefat striped"><thead><tr><th>Partner</th><th>Started</th><th>Finished</th><th>Average before</th><th>Average after</th><th>Average movement</th></tr></thead><tbody>';
        if (!$stats) { echo '<tr><td colspan="6">No partner activity yet.</td></tr>'; }
        foreach ((array) $stats as $code => $row) {
            $finished = (int) ($row['finished'] ?? 0);
            if ($finished > 0) {
                $before = (string) round(((int) ($row['before_sum'] ?? 0)) / $finished, 1);
                $after = (string) round(((int) ($row['after_sum'] ?? 0)) / $finished, 1);
                $movement = (string) round((float) $after - (float) $before, 1);
            } else {
                $before = $after = $movement = '—';
            }
            echo '<tr><td>' . esc_html($code) . '</td><td>' . (int) ($row['started'] ?? 0) . '</td><td>' . $finished . '</td><td>' . esc_html($before) . '</td><td>' . esc_html($after) . '</td><td>' . esc_html($movement) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }
}

SVLO::init();
