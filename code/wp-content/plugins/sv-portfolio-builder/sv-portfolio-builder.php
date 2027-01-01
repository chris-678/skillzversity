<?php
/**
 * Plugin Name: Skillzversity Professional Portfolio Website Builder
 * Description: Career Tool that generates a professional portfolio website for every learner: templates, project showcases, GitHub import, dashboard embeds, verified certificates, biography, employer contact inbox, and visitor analytics.
 * Version: 2.5.4
 * Author: Skillzversity
 */
declare(strict_types=1);
if (!defined('ABSPATH')) { exit; }

final class SVPB {
    const VERSION = '2.5.4';
    const GUEST_AI_PER_DAY = 3;
    const GUEST_PROJECTS = 10;
    const STUDENT_PROJECTS = 30;
    const UPLOAD_MAX = 5242880;

    public static function init(): void {
        register_activation_hook(__FILE__, [self::class, 'install']);
        add_action('init', [self::class, 'maybe_install'], 5);
        add_action('init', [self::class, 'rewrites'], 6);
        add_filter('query_vars', [self::class, 'query_vars']);
        add_shortcode('sv_portfolio_builder', [self::class, 'shortcode']);
        add_action('template_redirect', [self::class, 'route'], 5);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
        add_action('admin_menu', [self::class, 'admin_menu']);
        add_action('svpb_cleanup', [self::class, 'cleanup']);
        add_filter('sv_seo_sitemap_extra_urls', [self::class, 'sitemap_urls']);
        add_action('template_redirect', [self::class, 'builder_seo'], 4);
        if (!wp_next_scheduled('svpb_cleanup')) {
            wp_schedule_event(time() + 3600, 'hourly', 'svpb_cleanup');
        }
        $actions = ['load','save','upload','ai_case','publish','unpublish','delete','contact','click','report','bullets','generate','github','bio','analytics','messages','message_read','claim_choice'];
        foreach ($actions as $a) {
            add_action('wp_ajax_svpb_' . $a, [self::class, 'ajax_' . $a]);
            add_action('wp_ajax_nopriv_svpb_' . $a, [self::class, 'ajax_' . $a]);
        }
    }

    private static function tables(): array {
        global $wpdb;
        return [
            'portfolios' => $wpdb->prefix . 'svpb_portfolios',
            'projects' => $wpdb->prefix . 'svpb_projects',
            'reports' => $wpdb->prefix . 'svpb_reports',
            'messages' => $wpdb->prefix . 'svpb_messages',
            'events' => $wpdb->prefix . 'svpb_events',
        ];
    }


    /* IRIS LOCKED PORTFOLIO STANDARD v1 (Chris, 2026-12-31): Mom's sleek
       timeless portfolio is the standard for every portfolio build until Iris
       proves something better with evidence, before/after, gate pass and Chris
       approval for a standard change. Defaults: Skillzversity brand theme,
       classic serif headings, split hero, orange accent; branded logo home,
       Professional portfolio, premium navbar, larger professional portrait,
       full-bleed hero, no duplicate or student labels, professional footer,
       persistent Brand/Light/Dark visitor switcher. Industry tailoring happens
       inside this standard, never instead of it. */
    /* Industry-tailored design (Chris, 2026-12-30): Mom's PSW/care portfolio is
       the bookmarked care reference. Structure, labels, examples, trust badges
       and hero guidance adapt to the person's industry inside the Skillzversity
       navy/blue/orange theme. */
    private static function industries(): array {
        return [
            'care' => ['label'=>'Care, PSW and childcare','keywords'=>'psw personal support worker childcare child care nanny babysitter caregiver care worker home care eldercare infant toddler',
                'order'=>['about','skills','projects','certificates','contact'],
                'labels'=>['about'=>'About my care','skills'=>'Care skills and training','projects'=>'Care experience','certificates'=>'Verified certificates'],
                'badges'=>'Lead with years of experience, CPR, first aid and current studies, exactly as Mom reference portfolio does.',
                'hero'=>'One warm hero image of you caring, plus your portrait. One children picture is enough; keep cards text-led, no gallery overload.',
                'accent'=>'orange'],
            'data' => ['label'=>'Data and technology','keywords'=>'data analyst excel sql power bi python developer software engineer it support cybersecurity machine learning tableau dashboard',
                'order'=>['projects','skills','about','certificates','contact'],
                'labels'=>['about'=>'About','skills'=>'Tools and skills','projects'=>'Projects and dashboards','certificates'=>'Verified certificates'],
                'badges'=>'Lead with your strongest tools and one true result number.',
                'hero'=>'A clean dashboard or project screenshot as the hero image; portrait beside your name.',
                'accent'=>'blue'],
            'marketing' => ['label'=>'Marketing and sales','keywords'=>'marketing sales social media seo ads advertising brand growth retail customer service copywriting',
                'order'=>['projects','about','skills','certificates','contact'],
                'labels'=>['about'=>'About','skills'=>'Marketing skills','projects'=>'Campaigns and results','certificates'=>'Verified certificates'],
                'badges'=>'Lead with channels you run and a true result, such as growth or sales.',
                'hero'=>'A campaign visual or a confident portrait; show proof early.',
                'accent'=>'orange'],
            'business' => ['label'=>'Business and admin','keywords'=>'admin office assistant virtual assistant receptionist finance accounting bookkeeping human resources project manager operations business analyst',
                'order'=>['about','projects','skills','certificates','contact'],
                'labels'=>['about'=>'About','skills'=>'Office and business skills','projects'=>'Work highlights','certificates'=>'Verified certificates'],
                'badges'=>'Lead with reliability proof: systems you run, volume you handle, tools you know.',
                'hero'=>'A professional portrait; hero image optional and tidy, not busy.',
                'accent'=>'blue'],
            'creative' => ['label'=>'Creative and design','keywords'=>'graphic designer design creative photographer videographer writer content artist illustrator ui ux figma canva',
                'order'=>['projects','about','skills','certificates','contact'],
                'labels'=>['about'=>'About the artist','skills'=>'Creative skills','projects'=>'Selected work','certificates'=>'Verified certificates'],
                'badges'=>'Lead with your craft and style; let the work speak first.',
                'hero'=>'Your strongest piece as the large hero image; galleries welcome here.',
                'accent'=>'orange'],
            'trades' => ['label'=>'Trades and services','keywords'=>'electrician plumber carpenter mechanic welder technician construction cleaner driver warehouse logistics security hospitality cook chef',
                'order'=>['projects','skills','about','certificates','contact'],
                'labels'=>['about'=>'About','skills'=>'Trade skills','projects'=>'Jobs done','certificates'=>'Licences and verified certificates'],
                'badges'=>'Lead with trade, years on the job, licence or safety training you truly hold.',
                'hero'=>'One clear photo of finished work or you on the job, safely presented.',
                'accent'=>'orange'],
            'education' => ['label'=>'Education','keywords'=>'teacher teaching tutor education school instructor lecturer classroom',
                'order'=>['about','projects','skills','certificates','contact'],
                'labels'=>['about'=>'About my teaching','skills'=>'Teaching skills','projects'=>'Teaching highlights','certificates'=>'Verified certificates'],
                'badges'=>'Lead with subjects, levels and a true student result.',
                'hero'=>'A warm classroom-safe image or portrait; protect student privacy.',
                'accent'=>'blue'],
            'healthcare' => ['label'=>'Healthcare','keywords'=>'nurse nursing healthcare health medical clinic pharmacy dental physiotherapy patient',
                'order'=>['about','skills','certificates','projects','contact'],
                'labels'=>['about'=>'About my practice','skills'=>'Clinical skills','projects'=>'Experience highlights','certificates'=>'Verified certificates'],
                'badges'=>'Lead with role, setting and training you truly hold; never claim a licence you do not have.',
                'hero'=>'A calm professional portrait; no patient images without consent.',
                'accent'=>'blue'],
            'general' => ['label'=>'General professional','keywords'=>'',
                'order'=>['about','skills','projects','certificates','contact'],
                'labels'=>['about'=>'About','skills'=>'Skills','projects'=>'Projects','certificates'=>'Verified certificates'],
                'badges'=>'Lead with your four strongest true skills.',
                'hero'=>'A clear portrait, plus one hero image of your best work if you have it.',
                'accent'=>'orange'],
        ];
    }
    private static function suggest_industry(string $role, string $headline = '', array $skills = []): string {
        $hay = ' ' . strtolower($role . ' ' . $headline . ' ' . implode(' ', $skills)) . ' ';
        $best = 'general'; $best_score = 0;
        foreach (self::industries() as $key => $cfg) {
            if ($key === 'general') { continue; }
            $score = 0;
            foreach (explode(' ', $cfg['keywords']) as $kw) {
                if ($kw !== '' && strpos($hay, $kw) !== false) { $score += strlen($kw) > 4 ? 2 : 1; }
            }
            if ($score > $best_score) { $best_score = $score; $best = $key; }
        }
        return $best;
    }
    private static function resolve_industry(array $p): string {
        $stored = (string) ($p['industry'] ?? '');
        if (isset(self::industries()[$stored])) { return $stored; }
        $skills = json_decode((string) ($p['skills'] ?? ''), true) ?: [];
        return self::suggest_industry((string) ($p['role'] ?? ''), (string) ($p['headline'] ?? ''), (array) $skills);
    }

    public static function maybe_install(): void {
        if (get_option('svpb_version') !== self::VERSION) { self::install(); }
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = self::tables();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$t['portfolios']} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            guest_hash CHAR(64) NOT NULL DEFAULT '',
            slug VARCHAR(80) NOT NULL DEFAULT '',
            name VARCHAR(120) NOT NULL DEFAULT '',
            role VARCHAR(120) NOT NULL DEFAULT '',
            headline VARCHAR(220) NOT NULL DEFAULT '',
            location VARCHAR(120) NOT NULL DEFAULT '',
            photo_url VARCHAR(500) NOT NULL DEFAULT '',
            hero_image_url VARCHAR(500) NOT NULL DEFAULT '',
            industry VARCHAR(30) NOT NULL DEFAULT '',
            skills LONGTEXT NULL,
            theme VARCHAR(30) NOT NULL DEFAULT 'navy',
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            hide_contact TINYINT(1) NOT NULL DEFAULT 0,
            contact_mode VARCHAR(20) NOT NULL DEFAULT 'relay',
            contact_email VARCHAR(190) NOT NULL DEFAULT '',
            noindex TINYINT(1) NOT NULL DEFAULT 0,
            partner VARCHAR(40) NOT NULL DEFAULT '',
            showcase_consent TINYINT(1) NOT NULL DEFAULT 0,
            is_sample TINYINT(1) NOT NULL DEFAULT 0,
            bio_headline VARCHAR(220) NOT NULL DEFAULT '',
            bio_short TEXT NULL,
            bio_full TEXT NULL,
            accent VARCHAR(20) NOT NULL DEFAULT 'orange',
            font_choice VARCHAR(20) NOT NULL DEFAULT 'classic',
            layout_choice VARCHAR(20) NOT NULL DEFAULT 'split',
            github_username VARCHAR(60) NOT NULL DEFAULT '',
            auto_reply TINYINT(1) NOT NULL DEFAULT 0,
            views BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            expires_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY slug (slug),
            KEY user_id (user_id),
            KEY guest_hash (guest_hash),
            KEY partner_status (partner, status)
        ) {$charset};");
        dbDelta("CREATE TABLE {$t['projects']} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            portfolio_id BIGINT UNSIGNED NOT NULL,
            title VARCHAR(180) NOT NULL DEFAULT '',
            link VARCHAR(500) NOT NULL DEFAULT '',
            image_url VARCHAR(500) NOT NULL DEFAULT '',
            skills LONGTEXT NULL,
            date_label VARCHAR(60) NOT NULL DEFAULT '',
            problem TEXT NULL,
            did TEXT NULL,
            result TEXT NULL,
            case_study TEXT NULL,
            source VARCHAR(30) NOT NULL DEFAULT 'manual',
            course_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            gallery LONGTEXT NULL,
            video_url VARCHAR(500) NOT NULL DEFAULT '',
            embed_url VARCHAR(800) NOT NULL DEFAULT '',
            metrics VARCHAR(300) NOT NULL DEFAULT '',
            repo_language VARCHAR(60) NOT NULL DEFAULT '',
            repo_stars INT NOT NULL DEFAULT 0,
            clicks BIGINT UNSIGNED NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY portfolio_id (portfolio_id)
        ) {$charset};");
        dbDelta("CREATE TABLE {$t['reports']} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            portfolio_id BIGINT UNSIGNED NOT NULL,
            reason VARCHAR(500) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY portfolio_id (portfolio_id)
        ) {$charset};");
        dbDelta("CREATE TABLE {$t['messages']} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            portfolio_id BIGINT UNSIGNED NOT NULL,
            from_name VARCHAR(120) NOT NULL DEFAULT '',
            company VARCHAR(160) NOT NULL DEFAULT '',
            from_email VARCHAR(190) NOT NULL DEFAULT '',
            message TEXT NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY portfolio_id (portfolio_id),
            KEY unread (portfolio_id, is_read)
        ) {$charset};");
        dbDelta("CREATE TABLE {$t['events']} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            portfolio_id BIGINT UNSIGNED NOT NULL,
            event_type VARCHAR(30) NOT NULL DEFAULT 'view',
            project_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            referrer_domain VARCHAR(160) NOT NULL DEFAULT '',
            country VARCHAR(8) NOT NULL DEFAULT '',
            event_day DATE NOT NULL,
            total BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY agg (portfolio_id, event_type, project_id, referrer_domain, country, event_day),
            KEY portfolio_day (portfolio_id, event_day)
        ) {$charset};");
        update_option('svpb_version', self::VERSION);
        self::rewrites();
        flush_rewrite_rules(false);
        self::seed_sample();
    }

    public static function rewrites(): void {
        add_rewrite_rule('^portfolio/([a-z0-9-]+)/pdf/?$', 'index.php?svpb_slug=$matches[1]&svpb_pdf=1', 'top');
        add_rewrite_rule('^portfolio/([a-z0-9-]+)/?$', 'index.php?svpb_slug=$matches[1]', 'top');
        add_rewrite_rule('^p/([a-z0-9-]+)/pdf/?$', 'index.php?svpb_old_slug=$matches[1]&svpb_pdf=1', 'top');
        add_rewrite_rule('^p/([a-z0-9-]+)/?$', 'index.php?svpb_old_slug=$matches[1]', 'top');
        add_rewrite_rule('^partner-showcase/([a-z0-9-]+)/?$', 'index.php?svpb_showcase=$matches[1]', 'top');
    }

    public static function query_vars(array $vars): array {
        $vars[] = 'svpb_slug'; $vars[] = 'svpb_old_slug'; $vars[] = 'svpb_pdf'; $vars[] = 'svpb_showcase';
        return $vars;
    }

    private static function seed_sample(): void {
        global $wpdb;
        $t = self::tables();
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t['portfolios']} WHERE slug=%s", 'sample-portfolio'));
        if ($exists) {
            // QA fix A-12: remove unfinished placeholder text from the live sample.
            $wpdb->query($wpdb->prepare("UPDATE {$t['projects']} SET result=%s, case_study=%s WHERE portfolio_id=%d AND title=%s",
                'The manager could spot the top products in minutes instead of reading the full sales file.',
                "The team could not see which products sold best each month.\n\nI cleaned the sales file, built pivot tables, and made a simple dashboard with charts.\n\nThe manager could spot the top products in minutes instead of reading the full sales file.",
                (int) $exists, 'Sales dashboard in Excel'));
            $wpdb->update($t['portfolios'], ['name' => 'Sample Professional', 'theme' => 'navy', 'accent' => 'orange', 'font_choice' => 'classic', 'layout_choice' => 'split', 'bio_short' => 'Sample biography. A real portfolio shows the professional background here, in their own words, for any profession: teaching, healthcare, sales, admin, creative work, trades, or data.'], ['id' => (int) $exists]);
            return;
        }
        $now = current_time('mysql');
        $wpdb->insert($t['portfolios'], [
            'user_id' => 0, 'guest_hash' => '', 'slug' => 'sample-portfolio',
            'name' => 'Sample Professional', 'role' => 'Data Analyst',
            'headline' => 'Sample portfolio. This page shows how a Skillzversity portfolio looks.',
            'location' => 'Toronto, Canada', 'photo_url' => '',
            'skills' => wp_json_encode(['Excel','SQL','Power BI']),
            'theme' => 'navy', 'accent' => 'orange', 'font_choice' => 'classic', 'layout_choice' => 'split', 'status' => 'published', 'hide_contact' => 1,
            'contact_mode' => 'relay', 'contact_email' => '', 'noindex' => 1,
            'partner' => '', 'showcase_consent' => 0, 'is_sample' => 1,
            'views' => 0, 'created_at' => $now, 'updated_at' => $now, 'expires_at' => null,
        ]);
        $pid = (int) $wpdb->insert_id;
        $projects = [
            ['Sales dashboard in Excel','Excel, pivot tables','The team could not see which products sold best each month.','I cleaned the sales file, built pivot tables, and made a simple dashboard with charts.','The manager could spot the top products in minutes instead of reading the full sales file.'],
            ['Customer questions in SQL','SQL, MySQL','Support kept asking the same customer questions by hand.','I wrote SQL queries to group tickets by topic and month.','The team got one clear list each week instead of manual counts.'],
        ];
        foreach ($projects as $i => $p) {
            $wpdb->insert($t['projects'], [
                'portfolio_id' => $pid, 'title' => $p[0], 'link' => '', 'image_url' => '',
                'skills' => wp_json_encode(array_map('trim', explode(',', $p[1]))),
                'date_label' => 'Sample project', 'problem' => $p[2], 'did' => $p[3], 'result' => $p[4],
                'case_study' => $p[2] . "\n\n" . $p[3] . "\n\n" . $p[4],
                'source' => 'sample', 'course_id' => 0, 'clicks' => 0, 'sort_order' => $i,
            ]);
        }
    }

    public static function cleanup(): void {
        global $wpdb;
        $t = self::tables();
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$t['portfolios']} WHERE user_id=0 AND is_sample=0 AND expires_at IS NOT NULL AND expires_at < %s",
            current_time('mysql')
        ));
        foreach ((array) $ids as $id) {
            self::purge_cache_for_portfolio((int) $id);
            $wpdb->delete($t['projects'], ['portfolio_id' => (int) $id]);
            $wpdb->delete($t['reports'], ['portfolio_id' => (int) $id]);
            $wpdb->delete($t['messages'], ['portfolio_id' => (int) $id]);
            $wpdb->delete($t['events'], ['portfolio_id' => (int) $id]);
            $wpdb->delete($t['portfolios'], ['id' => (int) $id]);
        }
        // QA fix B-2: delete orphaned portfolio uploads older than 2 hours
        // that no portfolio references any more.
        $orphans = get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'posts_per_page' => 50,
            'meta_query' => [['key' => '_svpb_orphan_expires', 'value' => time(), 'compare' => '<', 'type' => 'NUMERIC']], 'fields' => 'ids']);
        foreach ((array) $orphans as $aid) {
            $url = (string) wp_get_attachment_url((int) $aid);
            $base = basename($url);
            $refs = 0;
            if ($base !== '') {
                $like = '%' . $wpdb->esc_like($base) . '%';
                $refs = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t['portfolios']} WHERE photo_url LIKE %s", $like))
                    + (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t['projects']} WHERE image_url LIKE %s OR gallery LIKE %s", $like, $like));
            }
            if ($refs === 0) { wp_delete_attachment((int) $aid, true); }
            else { delete_post_meta((int) $aid, '_svpb_orphan_expires'); }
        }
    }

    /* QA fix C-1/B-1: remove any legacy page-cache files for a portfolio
       and its showcase. New requests are excluded from the cache entirely
       in advanced-cache.php; this clears files written before the fix. */
    private static function purge_cache_for_portfolio(int $pid): void {
        global $wpdb;
        $t = self::tables();
        $row = $wpdb->get_row($wpdb->prepare("SELECT slug, partner FROM {$t['portfolios']} WHERE id=%d", $pid), ARRAY_A);
        if (!$row) { return; }
        $paths = ['/portfolio/' . $row['slug'] . '/', '/portfolio/' . $row['slug'], '/p/' . $row['slug'] . '/'];
        if (!empty($row['partner'])) { $paths[] = '/partner-showcase/' . $row['partner'] . '/'; }
        self::purge_cache_paths($paths);
    }
    private static function purge_cache_paths(array $paths): void {
        $host = preg_replace('/[^a-z0-9.\-]/i', '', (string) wp_parse_url(home_url(), PHP_URL_HOST));
        $dir = WP_CONTENT_DIR . '/cache/sv-page/' . $host;
        foreach ($paths as $path) {
            foreach (['USD','NGN','CAD','EUR','GBP'] as $cur) {
                foreach (['cnn','c00','c01','c10','c11','cn0','cn1','c0n','c1n'] as $bucket) {
                    $f = $dir . '/' . md5($path . '|' . $cur . '|' . $bucket) . '.html';
                    if (is_file($f)) { @unlink($f); }
                }
            }
        }
        delete_transient('sv_seo_sitemap_xml');
    }

    /* ---------- helpers ---------- */
    private static function clean(string $s, int $max = 2000): string {
        $s = str_replace('*', '', $s);
        $s = sanitize_textarea_field($s);
        return mb_substr(trim($s), 0, $max);
    }
    private static function clean_line(string $s, int $max = 220): string {
        return mb_substr(trim(str_replace('*', '', sanitize_text_field($s))), 0, $max);
    }
    private static function partner_code(string $s): string {
        $s = strtolower(sanitize_key($s));
        return mb_substr($s, 0, 40);
    }
    private static function guest_token(): string {
        if (!empty($_COOKIE['svpb_guest'])) {
            $tok = sanitize_text_field(wp_unslash((string) $_COOKIE['svpb_guest']));
            if (preg_match('/^[a-f0-9]{32,64}$/', $tok)) { return $tok; }
        }
        $tok = bin2hex(random_bytes(24));
        if (!headers_sent()) {
            setcookie('svpb_guest', $tok, [
                'expires' => time() + 2 * HOUR_IN_SECONDS, 'path' => '/',
                'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax',
            ]);
        }
        $_COOKIE['svpb_guest'] = $tok;
        return $tok;
    }
    private static function guest_hash(): string {
        return hash('sha256', self::guest_token() . wp_salt());
    }
    private static function ip_hash(): string {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '';
        return hash('sha256', $ip . gmdate('Y-m-d') . wp_salt());
    }
    private static function is_bot(): bool {
        $ua = isset($_SERVER['HTTP_USER_AGENT']) ? strtolower((string) $_SERVER['HTTP_USER_AGENT']) : '';
        if ($ua === '') { return true; }
        foreach (['bot','crawl','spider','slurp','headless','curl','wget','python','scrapy','facebookexternalhit','twitterbot','linkedinbot','whatsapp','telegrambot','pingdom','uptimerobot','semrush','ahrefs','mj12','dotbot','petalbot','bytespider','gptbot','claudebot','ccbot','claude-user','chatgpt-user','perplexity','oai-searchbot','meta-externalagent','amazonbot','applebot','cohere-ai','ai2bot','diffbot','imagesiftbot','omgili','youbot'] as $b) {
            if (strpos($ua, $b) !== false) { return true; }
        }
        return false;
    }
    private static function excluded_view(?array $portfolio = null): bool {
        if (!empty($_SERVER['HTTP_X_SV_INTERNAL_CHECK'])) { return true; }
        if (isset($_GET['sv_internal'])) { return true; } // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!empty($_COOKIE['sv_no_count'])) { return true; }
        if (self::is_bot()) { return true; }
        $uid = get_current_user_id();
        if ($uid && $portfolio && (int) $portfolio['user_id'] === $uid) { return true; }
        if ($uid && current_user_can('edit_posts')) { return true; }
        return false;
    }
    private static function reserved_slug(string $slug): bool {
        $reserved = ['admin','login','register','dashboard','tools','career-tools','courses','sample','sample-portfolio','skillzversity','support','help','api','wp-admin','p','portfolio','partner-showcase','privacy-policy','terms','about','contact','blog','articles','shop','cart','checkout','my-account','certificate','verify','official','staff','team','chris','izuchukwu'];
        if (in_array($slug, $reserved, true) || strlen($slug) < 3) { return true; }
        // QA fix B-5: impersonation variants of the brand and owner names.
        foreach (['skillzversity', 'izuchukwu', 'ogbuju', 'chris-ogbuju', 'official', 'skillz'] as $token) {
            if (strpos($slug, $token) !== false) { return true; }
        }
        foreach (['admin-', 'staff-', 'team-', 'support-', 'verify-', 'certificate-'] as $prefix) {
            if (strpos($slug, $prefix) === 0) { return true; }
        }
        return false;
    }
    /* QA fix C-2: partner codes only work when an admin allowlisted them. */
    private static function partner_allowlist(): array {
        $list = get_option('svpb_partner_allowlist', []);
        return is_array($list) ? array_values(array_filter(array_map([self::class, 'partner_code'], $list))) : [];
    }
    private static function partner_allowed(string $code): bool {
        return $code !== '' && in_array($code, self::partner_allowlist(), true);
    }
    private static function unique_slug(string $base, int $self_id = 0): string {
        global $wpdb;
        $t = self::tables();
        $base = sanitize_title($base);
        if ($base === '' || self::reserved_slug($base)) { $base = 'my-portfolio'; }
        $slug = $base; $n = 2;
        while (true) {
            $found = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t['portfolios']} WHERE slug=%s", $slug));
            if (!$found || (int) $found === $self_id) { return $slug; }
            $slug = $base . '-' . $n; $n++;
        }
    }
    private static function get_by_slug(string $slug): ?array {
        global $wpdb;
        $t = self::tables();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['portfolios']} WHERE slug=%s", sanitize_title($slug)), ARRAY_A);
        return $row ?: null;
    }
    private static function projects_of(int $pid): array {
        global $wpdb;
        $t = self::tables();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t['projects']} WHERE portfolio_id=%d ORDER BY sort_order ASC, id ASC", $pid), ARRAY_A);
        return $rows ?: [];
    }
    private static function own_portfolio(): ?array {
        global $wpdb;
        $t = self::tables();
        $uid = get_current_user_id();
        if ($uid) {
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['portfolios']} WHERE user_id=%d ORDER BY id ASC LIMIT 1", $uid), ARRAY_A);
            if ($row) { return $row; }
            // Claim guest draft into account.
            $guest = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['portfolios']} WHERE user_id=0 AND guest_hash=%s AND is_sample=0 ORDER BY id ASC LIMIT 1", self::guest_hash()), ARRAY_A);
            if ($guest) {
                $wpdb->update($t['portfolios'], ['user_id' => $uid, 'expires_at' => null], ['id' => (int) $guest['id']]);
                $guest['user_id'] = $uid; $guest['expires_at'] = null;
                return $guest;
            }
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['portfolios']} WHERE user_id=0 AND guest_hash=%s AND is_sample=0 ORDER BY id ASC LIMIT 1", self::guest_hash()), ARRAY_A);
        return $row ?: null;
    }
    private static function portfolio_payload(array $p): array {
        $projects = [];
        foreach (self::projects_of((int) $p['id']) as $pr) {
            $projects[] = [
                'id' => (int) $pr['id'], 'title' => $pr['title'], 'link' => $pr['link'],
                'imageUrl' => $pr['image_url'], 'skills' => json_decode((string) $pr['skills'], true) ?: [],
                'dateLabel' => $pr['date_label'], 'problem' => $pr['problem'], 'did' => $pr['did'],
                'result' => $pr['result'], 'caseStudy' => $pr['case_study'],
                'source' => $pr['source'], 'courseId' => (int) $pr['course_id'], 'clicks' => (int) $pr['clicks'],
                'gallery' => json_decode((string) ($pr['gallery'] ?? ''), true) ?: [],
                'videoUrl' => $pr['video_url'] ?? '', 'embedUrl' => $pr['embed_url'] ?? '',
                'metrics' => $pr['metrics'] ?? '', 'repoLanguage' => $pr['repo_language'] ?? '',
                'repoStars' => (int) ($pr['repo_stars'] ?? 0),
            ];
        }
        return [
            'id' => (int) $p['id'], 'slug' => $p['slug'], 'name' => $p['name'], 'role' => $p['role'],
            'headline' => $p['headline'], 'location' => $p['location'], 'photoUrl' => $p['photo_url'], 'heroImageUrl' => $p['hero_image_url'] ?? '',
            'skills' => json_decode((string) $p['skills'], true) ?: [], 'theme' => $p['theme'], 'industry' => self::resolve_industry($p),
            'status' => $p['status'], 'hideContact' => (bool) $p['hide_contact'],
            'contactMode' => $p['contact_mode'], 'contactEmail' => $p['contact_email'],
            'noindex' => (bool) $p['noindex'], 'partner' => $p['partner'],
            'showcaseConsent' => (bool) $p['showcase_consent'], 'views' => (int) $p['views'],
            'bioHeadline' => $p['bio_headline'] ?? '', 'bioShort' => $p['bio_short'] ?? '', 'bioFull' => $p['bio_full'] ?? '',
            'accent' => $p['accent'] ?? 'orange', 'fontChoice' => $p['font_choice'] ?? 'classic',
            'layoutChoice' => $p['layout_choice'] ?? 'split', 'githubUsername' => $p['github_username'] ?? '',
            'autoReply' => (bool) ($p['auto_reply'] ?? 0),
            'publicUrl' => home_url('/portfolio/' . $p['slug'] . '/'), 'projects' => $projects,
        ];
    }
    private static function certificates_for(int $uid): array {
        $out = [];
        if ($uid && class_exists('SV_Certificates')) {
            foreach ((array) SV_Certificates::list_for_user($uid) as $cert) {
                $course_id = (int) ($cert->course_id ?? 0);
                $title = $course_id ? get_the_title($course_id) : '';
                if ($title) {
                    $out[] = [
                        'course' => $title, 'courseId' => $course_id,
                        'code' => (string) ($cert->cert_code ?? ''),
                        'url' => !empty($cert->cert_code) ? SV_Certificates::verification_url((string) $cert->cert_code) : '',
                        'issued' => (string) ($cert->issued_at ?? ''),
                    ];
                }
            }
        }
        return $out;
    }
    private static function course_projects_for(int $uid): array {
        $out = [];
        if (!$uid) { return $out; }
        $certs = self::certificates_for($uid);
        foreach ($certs as $c) {
            $out[] = ['courseId' => $c['courseId'], 'title' => $c['course'] . ' course project', 'verified' => true];
        }
        if (class_exists('SV_Progress')) {
            $courses = get_posts(['post_type' => 'sv_course', 'post_status' => 'publish', 'posts_per_page' => 50, 'fields' => 'ids']);
            foreach ($courses as $cid) {
                if (SV_Progress::is_fully_complete($uid, (int) $cid)) {
                    $found = false;
                    foreach ($out as $o) { if ($o['courseId'] === (int) $cid) { $found = true; } }
                    if (!$found) {
                        $out[] = ['courseId' => (int) $cid, 'title' => get_the_title((int) $cid) . ' course project', 'verified' => true];
                    }
                }
            }
        }
        return $out;
    }
    /* QA fix C-7: aggregates are always recomputed from live rows, so
       partner switches, guest expiry, takedown and delete cannot drift. */
    private static function partner_stats(): array {
        global $wpdb;
        $t = self::tables();
        $rows = $wpdb->get_results(
            "SELECT p.partner AS code, COUNT(DISTINCT p.id) AS started,
                    SUM(CASE WHEN p.status='published' THEN 1 ELSE 0 END) AS published,
                    COUNT(pr.id) AS projects
             FROM {$t['portfolios']} p LEFT JOIN {$t['projects']} pr ON pr.portfolio_id = p.id
             WHERE p.partner <> '' AND p.is_sample = 0 GROUP BY p.partner", ARRAY_A);
        $out = [];
        foreach ((array) $rows as $r) {
            if (!self::partner_allowed((string) $r['code'])) { continue; }
            $out[$r['code']] = ['started' => (int) $r['started'], 'published' => (int) $r['published'], 'projects' => (int) $r['projects']];
        }
        return $out;
    }
    private static function partner_record(string $code, string $event, int $delta = 1): void {
        // Kept for call-site compatibility; stats are recomputed on read.
        unset($code, $event, $delta);
    }
    private static function check_nonce(): void {
        if (!check_ajax_referer('svpb_nonce', 'nonce', false)) {
            wp_send_json_error(['message' => 'Please refresh the page and try again.'], 403);
        }
    }
    private static function rate_limit(string $bucket, int $max): bool {
        if (!self::rate_peek($bucket, $max)) { return false; }
        self::rate_hit($bucket);
        return true;
    }
    private static function rate_peek(string $bucket, int $max): bool {
        return (int) get_transient('svpb_rl_' . $bucket . '_' . self::ip_hash()) < $max;
    }
    private static function rate_hit(string $bucket): void {
        $key = 'svpb_rl_' . $bucket . '_' . self::ip_hash();
        set_transient($key, (int) get_transient($key) + 1, DAY_IN_SECONDS);
    }

    /* ---------- enqueue + builder page ---------- */
    /* QA fix D-8: short builder title/description, single brand suffix. */
    public static function builder_seo(): void {
        if (!is_page('portfolio-builder')) { return; }
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
        add_filter('sv_seo_title', static function () { return 'Professional Portfolio Website Builder | Skillzversity'; });
        add_filter('document_title_parts', static function ($parts) { $parts['title'] = 'Professional Portfolio Website Builder'; $parts['site'] = 'Skillzversity'; unset($parts['tagline']); return $parts; });
        add_filter('sv_seo_description', static function () { return 'Build a professional portfolio website for any profession. Projects, verified certificates, employer contact form, and one clean link to share. Free to build and preview.'; });
    }
    /* QA fix D-6: published, indexable portfolios enter the sitemap. */
    public static function sitemap_urls(array $urls): array {
        global $wpdb;
        $t = self::tables();
        $rows = $wpdb->get_results("SELECT slug, updated_at FROM {$t['portfolios']} WHERE status='published' AND noindex=0 AND is_sample=0 ORDER BY updated_at DESC LIMIT 2000", ARRAY_A);
        foreach ((array) $rows as $r) {
            $urls[] = ['loc' => home_url('/portfolio/' . $r['slug'] . '/'), 'lastmod' => gmdate('c', strtotime((string) $r['updated_at'])), 'priority' => '0.6'];
        }
        return $urls;
    }

    public static function enqueue(): void {
        $is_builder = is_page('portfolio-builder');
        if (get_query_var('svpb_slug') || get_query_var('svpb_showcase')) {
            // QA fix D-11/D-5/A-2: public portfolios are standalone employer
            // pages; drop the shop stack and theme chrome assets.
            add_action('wp_enqueue_scripts', static function () {
                global $wp_styles, $wp_scripts;
                foreach (array_keys($wp_styles->registered ?? []) as $h) {
                    if (preg_match('/woo|wc-|divisero|elementor|tutor|theme|global-styles|classic-theme/', (string) $h)) { wp_dequeue_style($h); }
                }
                foreach (array_keys($wp_scripts->registered ?? []) as $h) {
                    if (preg_match('/woo|wc-|divisero|elementor|tutor|theme|jquery/', (string) $h)) { wp_dequeue_script($h); }
                }
            }, 999);
        }
        $is_resume = is_page('resume-builder');
        if (!$is_builder && !$is_resume && !get_query_var('svpb_slug') && !get_query_var('svpb_showcase')) { return; }
        $base = plugin_dir_url(__FILE__);
        wp_enqueue_style('svpb', $base . 'assets/svpb.css', [], self::VERSION);
        if ($is_builder || $is_resume) {
            wp_enqueue_script('svpb', $base . 'assets/svpb.js', [], self::VERSION, true);
            $own = self::own_portfolio();
            wp_localize_script('svpb', 'SVPB', [
                'ajax' => admin_url('admin-ajax.php'),
                'nonce' => wp_create_nonce('svpb_nonce'),
                'loggedIn' => is_user_logged_in(),
                'loginUrl' => wp_login_url(home_url('/tools/portfolio-builder/')),
                'registerUrl' => home_url('/register/?redirect_to=' . rawurlencode(home_url('/tools/portfolio-builder/'))),
                'partner' => isset($_GET['partner']) ? self::partner_code(sanitize_text_field(wp_unslash((string) $_GET['partner']))) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                'sampleUrl' => home_url('/portfolio/sample-portfolio/'),
                'resumeUrl' => home_url('/tools/resume-builder/'),
                'trackerUrl' => home_url('/tools/job-tracker/'),
                'publicUrl' => ($own && $own['status'] === 'published') ? home_url('/portfolio/' . $own['slug'] . '/') : '',
                'isResumePage' => $is_resume,
            ]);
        }
    }

    public static function shortcode(): string {
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
        ob_start();
        ?>
        <div class="svpb" id="svpb-app">
          <div class="svpb-hero">
            <p class="svpb-kicker">Skillzversity Career Tools</p>
            <h2 class="svpb-builder-title">Build your professional portfolio website</h2>
            <p class="svpb-lead">For every profession: teaching, healthcare, sales, admin, creative work, trades, hospitality, finance, or data. Generate your portfolio website in one tap, choose a template, showcase your work, and publish one clean link for employers.</p>
            <p class="svpb-note">Free to build and preview. Nothing is public until you tap Publish. <a href="<?php echo esc_url(home_url('/portfolio/sample-portfolio/')); ?>" target="_blank" rel="noopener">See a labelled sample portfolio</a>.</p>
            <button type="button" class="svpb-textbtn" id="svpb-larger" aria-pressed="false">Larger text</button>
          </div>
          <div class="svpb-grid">
            <section class="svpb-card" aria-label="Build your portfolio">
              <nav class="svpb-steps" aria-label="Portfolio steps">
                <a href="#svpb-step-profile">1. Profile</a>
                <a href="#svpb-projects-heading">2. Projects</a>
                <a href="#svpb-step-look">3. Appearance &amp; privacy</a>
                <a href="#svpb-preview-heading">Preview</a>
              </nav>
              <div class="svpb-savebar">
                <p class="svpb-status" id="svpb-status" role="status" aria-live="polite">Not saved yet in this visit.</p>
                <button type="button" class="svpb-btn" id="svpb-save">Save draft</button>
                <button type="button" class="svpb-btn svpb-btn-primary" id="svpb-publish">Publish portfolio</button>
              </div>
              <h2 id="svpb-step-profile">1. Profile</h2>
              <label>Full name <input id="svpb-name" type="text" maxlength="120" autocomplete="name" placeholder="Your name"></label>
              <label>Target role
                <input id="svpb-role" type="text" list="svpb-roles" placeholder="Type your job, for example teacher, nurse, sales rep, data analyst">
                <datalist id="svpb-roles"></datalist>
              </label>
              <label>Industry <span class="svpb-hint">Your portfolio design and structure adapt to your industry, in the Skillzversity navy, blue and orange theme</span>
                <select id="svpb-industry">
                  <option value="auto">Auto-suggest from my role</option>
                  <option value="care">Care, PSW and childcare</option>
                  <option value="data">Data and technology</option>
                  <option value="marketing">Marketing and sales</option>
                  <option value="business">Business and admin</option>
                  <option value="creative">Creative and design</option>
                  <option value="trades">Trades and services</option>
                  <option value="education">Education</option>
                  <option value="healthcare">Healthcare</option>
                  <option value="general">General professional</option>
                </select>
              </label>
              <div class="svpb-industry-guide" id="svpb-industry-guide" role="status" aria-live="polite"></div>
              <label>One line about you <input id="svpb-headline" type="text" maxlength="220" placeholder="What you do and who you help"></label>
              <label>City and country <input id="svpb-location" type="text" maxlength="120" placeholder="Toronto, Canada"></label>
              <label>Your link name <span class="svpb-hint">skillzversity.com/portfolio/ then your name in small letters with hyphens, for example adaeze-okafor</span><input id="svpb-slug" type="text" maxlength="80" placeholder="your-name"></label>
              <label>Photo, optional <input id="svpb-photo-file" type="file" accept="image/jpeg,image/png,image/webp"></label>
              <input id="svpb-photo-url" type="hidden">
              <label>Large hero image, optional <span class="svpb-hint">Shown big at the top of your portfolio, beside your name</span><input id="svpb-hero-file" type="file" accept="image/jpeg,image/png,image/webp"></label>
              <input id="svpb-hero-url" type="hidden">
              <label>Skills, separated by commas
                <input id="svpb-skills" type="text" list="svpb-skill-list" placeholder="Your skills, for example lesson planning, patient care, sales, Excel">
                <datalist id="svpb-skill-list"></datalist>
              </label>
              <p class="svpb-hint">Add the skills that best represent your work. Course certificates are shown only when Skillzversity verifies them.</p>
              <div id="svpb-course-projects"></div>
              <div class="svpb-pro-box">
                <h3>One-tap start</h3>
                <p class="svpb-hint" id="svpb-generate-hint">One tap builds your site from your profile, verified courses, saved resume skills, and projects already on file. Edit everything after.</p>
                <button type="button" class="svpb-btn svpb-btn-primary" id="svpb-generate">Generate my portfolio website</button>
              </div>
              <div class="svpb-pro-box">
                <h3>Professional biography</h3>
                <label>Your background in your words <textarea id="svpb-bio-background" rows="3" placeholder="Where you studied, work you have done, what you are proud of"></textarea></label>
                <label>What you want next <input id="svpb-bio-goal" type="text" placeholder="The job you want next, for example a teaching role, a sales role"></label>
                <button type="button" class="svpb-btn svpb-btn-ghost" id="svpb-bio-generate">Write my biography</button>
                <label>Bio headline <input id="svpb-bio-headline" type="text" maxlength="220"></label>
                <label>Short bio <textarea id="svpb-bio-short" rows="3"></textarea></label>
                <label>Full bio <textarea id="svpb-bio-full" rows="6"></textarea></label>
              </div>
              <div class="svpb-pro-box">
                <h3>GitHub integration</h3>
                <label>GitHub username, only if you use GitHub <input id="svpb-github-username" type="text" maxlength="60" placeholder="your-github-name"></label>
                <button type="button" class="svpb-btn svpb-btn-ghost" id="svpb-github-import">Import my public repositories</button>
                <div id="svpb-github-results"></div>
              </div>
              <h2 id="svpb-projects-heading">2. Your projects</h2>
              <div id="svpb-projects"></div>
              <button type="button" class="svpb-btn svpb-btn-ghost" id="svpb-add-project">Add another project</button>
              <h2 id="svpb-step-look">3. Appearance &amp; privacy</h2>
              <label>Default portfolio theme
                <select id="svpb-theme">
                  <option value="navy" selected>Skillzversity brand (navy, blue and orange)</option>
                  <option value="system">System (visitor device)</option>
                  <option value="light">Light</option>
                  <option value="dark">Dark</option>
                </select>
                <span class="svpb-hint">Visitors can switch between Brand, Light and Dark on your published portfolio. Their choice is remembered on their device.</span>
              </label>
              <label>Accent colour
                <select id="svpb-accent">
                  <option value="orange">Skillzversity orange</option>
                  <option value="blue">Blue</option>
                  <option value="teal">Teal</option>
                  <option value="purple">Purple</option>
                  <option value="green">Green</option>
                  <option value="red">Red</option>
                </select>
              </label>
              <label>Font style
                <select id="svpb-font">
                  <option value="classic" selected>Classic serif headings</option>
                  <option value="modern">Modern sans</option>
                  <option value="rounded">Friendly rounded</option>
                </select>
              </label>
              <label>Layout
                <select id="svpb-layout">
                  <option value="split" selected>Split hero</option>
                  <option value="classic">Classic sections</option>
                  <option value="grid">Project grid</option>
                </select>
              </label>
              <label class="svpb-check"><input type="checkbox" id="svpb-hide-contact"> Hide the contact form and contact section</label>
              <div id="svpb-contact-fields">
              <label class="svpb-check"><input type="checkbox" id="svpb-auto-reply"> Show employers a thank-you message after they write</label>
              <label>Contact method
                <select id="svpb-contact-mode">
                  <option value="relay">Contact form, my email stays hidden</option>
                  <option value="mailto">Show my email link</option>
                </select>
              </label>
              <label>Contact email <input id="svpb-contact-email" type="email" maxlength="190" autocomplete="email" placeholder="you@example.com"></label>
              </div>
              <label class="svpb-check"><input type="checkbox" id="svpb-noindex"> Hide my portfolio from search engines</label>
              <div id="svpb-partner-box" hidden>
                <label>Partner code <span class="svpb-hint">Only approved partner codes work. Clear this box to remove partner reporting.</span><input id="svpb-partner" type="text" maxlength="40" placeholder="Partner code"></label>
                <label class="svpb-check"><input type="checkbox" id="svpb-showcase"> Allow my published portfolio on this partner showcase page</label>
              </div>
              <div class="svpb-actions">
                <button type="button" class="svpb-btn svpb-btn-ghost" id="svpb-unpublish">Unpublish</button>
              </div>
              <div class="svpb-danger-zone">
                <p class="svpb-hint">Deleting removes your portfolio and its data. This cannot be undone.</p>
                <button type="button" class="svpb-btn svpb-btn-danger" id="svpb-delete">Delete portfolio</button>
              </div>
              <div id="svpb-analytics" class="svpb-pro-box"></div>
              <div id="svpb-inbox" class="svpb-pro-box"></div>
              <div id="svpb-stats" class="svpb-stats"></div>
              <div id="svpb-share" class="svpb-share"></div>
            </section>
            <section class="svpb-card svpb-preview-wrap" aria-label="Portfolio preview">
              <h2 id="svpb-preview-heading">Preview</h2>
              <p class="svpb-hint">This is how employers will see your published portfolio.</p>
              <div id="svpb-preview"></div>
            </section>
          </div>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /* ---------- AJAX ---------- */
    public static function ajax_load(): void {
        self::check_nonce();
        $own = self::own_portfolio();
        $uid = get_current_user_id();
        $guest_pending = false;
        if ($uid && $own && (int) $own['user_id'] === $uid) {
            global $wpdb;
            $t = self::tables();
            $guest_pending = (bool) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t['portfolios']} WHERE user_id=0 AND guest_hash=%s AND is_sample=0 LIMIT 1", self::guest_hash()));
        }
        wp_send_json_success([
            'guestDraftPending' => $guest_pending,
            'portfolio' => $own ? self::portfolio_payload($own) : null,
            'certificates' => self::certificates_for($uid),
            'courseProjects' => self::course_projects_for($uid),
            'loggedIn' => (bool) $uid,
            'guestAiPerDay' => self::GUEST_AI_PER_DAY,
        ]);
    }

    private static function read_payload(): array {
        $raw = isset($_POST['data']) ? wp_unslash((string) $_POST['data']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }

    private static function save_from_payload(array $data, bool $publish = false) {
        global $wpdb;
        $t = self::tables();
        $uid = get_current_user_id();
        if ($publish && !$uid) {
            return new WP_Error('login', 'Create a free account or log in to publish. Your draft is saved on this device flow and will be claimed into your account.');
        }
        $name = self::clean_line((string) ($data['name'] ?? ''), 120);
        if ($name === '') { return new WP_Error('name', 'Please add your name first.'); }
        $projects_in = isset($data['projects']) && is_array($data['projects']) ? $data['projects'] : [];
        $max_projects = $uid ? self::STUDENT_PROJECTS : self::GUEST_PROJECTS;
        if (count($projects_in) > $max_projects) {
            return new WP_Error('limit', 'This portfolio can hold up to ' . $max_projects . ' projects.');
        }
        $own = self::own_portfolio();
        $now = current_time('mysql');
        $slug_base = self::clean_line((string) ($data['slug'] ?? ''), 80);
        if ($slug_base === '') { $slug_base = $name; }
        $requested_slug = sanitize_title($slug_base);
        $slug = self::unique_slug($slug_base, $own ? (int) $own['id'] : 0);
        $slug_changed = ($requested_slug !== '' && $requested_slug !== $slug);
        $skills = [];
        foreach ((array) ($data['skills'] ?? []) as $s) {
            $s = self::clean_line((string) $s, 60);
            if ($s !== '') { $skills[] = $s; }
        }
        $theme = in_array(($data['theme'] ?? ''), ['system','navy','light','dark'], true) ? $data['theme'] : 'navy';
        $industry_in = (string) ($data['industry'] ?? 'auto');
        $industry = isset(self::industries()[$industry_in]) ? $industry_in : self::suggest_industry((string) ($data['role'] ?? ''), (string) ($data['headline'] ?? ''), $skills);
        $contact_mode = in_array(($data['contactMode'] ?? ''), ['relay','mailto'], true) ? $data['contactMode'] : 'relay';
        $contact_email = sanitize_email((string) ($data['contactEmail'] ?? ''));
        if ($contact_email === '' && $uid) {
            $user = get_userdata($uid);
            $contact_email = $user ? $user->user_email : '';
        }
        $partner = self::partner_code((string) ($data['partner'] ?? ''));
        if (!empty($data['partnerSet'])) {
            // Student saw and edited the partner field; empty means remove.
            if ($partner !== '' && !self::partner_allowed($partner)) { $partner = ''; }
        } elseif ($partner === '' && $own) {
            $partner = (string) $own['partner'];
        }
        if ($partner !== '' && !self::partner_allowed($partner)) { $partner = ''; }
        $showcase_consent = ($partner !== '' && !empty($data['showcaseConsent'])) ? 1 : 0;
        $row = [
            'user_id' => $uid,
            'guest_hash' => $uid ? '' : self::guest_hash(),
            'slug' => $slug,
            'name' => $name,
            'role' => self::clean_line((string) ($data['role'] ?? ''), 120),
            'headline' => self::clean_line((string) ($data['headline'] ?? ''), 220),
            'location' => self::clean_line((string) ($data['location'] ?? ''), 120),
            'photo_url' => esc_url_raw((string) ($data['photoUrl'] ?? '')),
            'hero_image_url' => esc_url_raw((string) ($data['heroImageUrl'] ?? '')),
            'skills' => wp_json_encode(array_slice(array_values(array_unique($skills)), 0, 24)),
            'theme' => $theme, 'industry' => $industry,
            'status' => $publish ? 'published' : ($own ? $own['status'] : 'draft'),
            'hide_contact' => !empty($data['hideContact']) ? 1 : 0,
            'contact_mode' => $contact_mode,
            'contact_email' => $contact_email,
            'noindex' => !empty($data['noindex']) ? 1 : 0,
            'partner' => $partner,
            'showcase_consent' => $showcase_consent,
            'bio_headline' => self::clean_line((string) ($data['bioHeadline'] ?? ''), 220),
            'bio_short' => self::clean((string) ($data['bioShort'] ?? ''), 1200),
            'bio_full' => self::clean((string) ($data['bioFull'] ?? ''), 4000),
            'accent' => in_array(($data['accent'] ?? ''), ['orange','blue','teal','purple','green','red'], true) ? $data['accent'] : 'orange',
            'font_choice' => in_array(($data['fontChoice'] ?? ''), ['modern','classic','rounded'], true) ? $data['fontChoice'] : 'classic',
            'layout_choice' => in_array(($data['layoutChoice'] ?? ''), ['classic','split','grid'], true) ? $data['layoutChoice'] : 'split',
            'github_username' => self::clean_line((string) ($data['githubUsername'] ?? ''), 60),
            'auto_reply' => !empty($data['autoReply']) ? 1 : 0,
            'updated_at' => $now,
            'expires_at' => $uid ? null : date('Y-m-d H:i:s', current_time('timestamp') + 2 * HOUR_IN_SECONDS),
        ];
        $was_published = $own && $own['status'] === 'published';
        $old_project_count = $own ? count(self::projects_of((int) $own['id'])) : 0;
        if ($own) {
            $wpdb->update($t['portfolios'], $row, ['id' => (int) $own['id']]);
            $pid = (int) $own['id'];
        } else {
            $row['created_at'] = $now; $row['views'] = 0; $row['is_sample'] = 0;
            $wpdb->insert($t['portfolios'], $row);
            $pid = (int) $wpdb->insert_id;
        }
        if (!$pid) { return new WP_Error('save', 'Saving did not finish. Please try again.'); }
        $existing_projects = [];
        foreach (self::projects_of($pid) as $ep) { $existing_projects[(int) $ep['id']] = $ep; }
        $verified_course_ids = [];
        foreach (self::course_projects_for($uid) as $cp) { $verified_course_ids[] = (int) $cp['courseId']; }
        $kept_ids = [];
        $saved_projects = 0;
        foreach ($projects_in as $i => $pr) {
            if (!is_array($pr)) { continue; }
            $title = self::clean_line((string) ($pr['title'] ?? ''), 180);
            if ($title === '') { continue; }
            $link = esc_url_raw((string) ($pr['link'] ?? ''));
            if ($link !== '' && !preg_match('#^https?://#i', $link)) { $link = ''; }
            $pskills = [];
            foreach ((array) ($pr['skills'] ?? []) as $s) {
                $s = self::clean_line((string) $s, 60);
                if ($s !== '') { $pskills[] = $s; }
            }
            $source = in_array(($pr['source'] ?? ''), ['manual','course','link','upload','github'], true) ? $pr['source'] : 'manual';
            $course_id = (int) ($pr['courseId'] ?? 0);
            // QA fix C-3: course provenance only for verified completions.
            if ($source === 'course' && !in_array($course_id, $verified_course_ids, true)) { $source = 'manual'; $course_id = 0; }
            $date_label = self::clean_line((string) ($pr['dateLabel'] ?? ''), 60);
            if ($source !== 'course' && preg_match('/verified/i', $date_label)) { $date_label = ''; }
            // QA fix C-3: GitHub stars/language only when the repo checks out.
            $repo_language = ''; $repo_stars = 0;
            if ($source === 'github') {
                $verified_repo = self::verify_github_repo($link);
                if ($verified_repo) { $repo_language = $verified_repo['language']; $repo_stars = $verified_repo['stars']; }
                else { $source = 'link'; }
            }
            $existing_id = (int) ($pr['id'] ?? 0);
            $project_row = [
                'title' => $title, 'link' => $link,
                'image_url' => esc_url_raw((string) ($pr['imageUrl'] ?? '')),
                'skills' => wp_json_encode(array_slice(array_values(array_unique($pskills)), 0, 16)),
                'date_label' => $date_label,
                'problem' => self::clean((string) ($pr['problem'] ?? ''), 1500),
                'did' => self::clean((string) ($pr['did'] ?? ''), 2000),
                'result' => self::clean((string) ($pr['result'] ?? ''), 1500),
                'case_study' => self::clean((string) ($pr['caseStudy'] ?? ''), 4000),
                'source' => $source, 'course_id' => $course_id,
                'gallery' => wp_json_encode(array_slice(array_values(array_filter(array_map('esc_url_raw', (array) ($pr['gallery'] ?? [])))), 0, 8)),
                'video_url' => self::valid_video_url((string) ($pr['videoUrl'] ?? '')),
                'embed_url' => self::valid_embed_url((string) ($pr['embedUrl'] ?? '')),
                'metrics' => self::clean_line((string) ($pr['metrics'] ?? ''), 300),
                'repo_language' => $repo_language,
                'repo_stars' => $repo_stars,
                'sort_order' => $i,
            ];
            // QA fix C-6: clicks are server-owned; project ids stay stable.
            if ($existing_id && isset($existing_projects[$existing_id])) {
                $wpdb->update($t['projects'], $project_row, ['id' => $existing_id, 'portfolio_id' => $pid]);
                $kept_ids[] = $existing_id;
            } else {
                $project_row['portfolio_id'] = $pid;
                $project_row['clicks'] = 0;
                $wpdb->insert($t['projects'], $project_row);
                $kept_ids[] = (int) $wpdb->insert_id;
            }
            $saved_projects++;
        }
        foreach (array_keys($existing_projects) as $old_id) {
            if (!in_array($old_id, $kept_ids, true)) { $wpdb->delete($t['projects'], ['id' => $old_id, 'portfolio_id' => $pid]); }
        }
        unset($old_project_count, $was_published);
        self::purge_cache_for_portfolio($pid);
        $fresh = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['portfolios']} WHERE id=%d", $pid), ARRAY_A);
        $payload = self::portfolio_payload($fresh);
        $payload['slugChanged'] = $slug_changed;
        $payload['requestedSlug'] = $requested_slug;
        return $payload;
    }

    /* QA fix C-3: confirm a GitHub repo exists and read its real
       language/stars. Cached for a day so saves stay fast. */
    private static function verify_github_repo(string $link): ?array {
        if (!preg_match('#^https://github\.com/([A-Za-z0-9-]+)/([A-Za-z0-9_.-]+)/?$#', $link, $m)) { return null; }
        $full = $m[1] . '/' . preg_replace('/\.git$/', '', $m[2]);
        $key = 'svpb_gh_' . md5(strtolower($full));
        $cached = get_transient($key);
        if (is_array($cached)) { return $cached['ok'] ? $cached : null; }
        $response = wp_remote_get('https://api.github.com/repos/' . $full, [
            'timeout' => 10,
            'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'Skillzversity-Portfolio-Builder'],
        ]);
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            set_transient($key, ['ok' => false], HOUR_IN_SECONDS);
            return null;
        }
        $repo = json_decode((string) wp_remote_retrieve_body($response), true);
        $out = ['ok' => true, 'language' => self::clean_line((string) ($repo['language'] ?? ''), 60), 'stars' => (int) ($repo['stargazers_count'] ?? 0)];
        set_transient($key, $out, DAY_IN_SECONDS);
        return $out;
    }

    public static function ajax_save(): void {
        self::check_nonce();
        $result = self::save_from_payload(self::read_payload(), false);
        if (is_wp_error($result)) { wp_send_json_error(['message' => $result->get_error_message()], 400); }
        $msg = 'Draft saved.';
        if (!empty($result['slugChanged'])) { $msg .= ' Your link name was taken or reserved, so your link is ' . $result['publicUrl']; }
        wp_send_json_success(['portfolio' => $result, 'message' => $msg]);
    }

    public static function ajax_publish(): void {
        self::check_nonce();
        if (!is_user_logged_in()) {
            // Save guest draft first so it can be claimed after login.
            $saved = self::save_from_payload(self::read_payload(), false);
            wp_send_json_error([
                'message' => 'Create a free account or log in to publish. Your draft is saved and will move into your account.',
                'loginUrl' => wp_login_url(home_url('/tools/portfolio-builder/')),
                'portfolio' => is_wp_error($saved) ? null : $saved,
            ], 401);
        }
        $result = self::save_from_payload(self::read_payload(), true);
        if (is_wp_error($result)) { wp_send_json_error(['message' => $result->get_error_message()], 400); }
        $msg = 'Your portfolio is published at ' . $result['publicUrl'];
        if (!empty($result['slugChanged'])) { $msg .= ' The link name you typed was taken or reserved, so this is your real link.'; }
        wp_send_json_success(['portfolio' => $result, 'message' => $msg]);
    }

    public static function ajax_unpublish(): void {
        self::check_nonce();
        global $wpdb;
        $own = self::own_portfolio();
        if (!$own) { wp_send_json_error(['message' => 'No portfolio found.'], 404); }
        $wpdb->update(self::tables()['portfolios'], ['status' => 'draft', 'updated_at' => current_time('mysql')], ['id' => (int) $own['id']]);
        self::purge_cache_for_portfolio((int) $own['id']);
        $own['status'] = 'draft';
        wp_send_json_success(['portfolio' => self::portfolio_payload($own), 'message' => 'Your portfolio is now private.']);
    }

    public static function ajax_delete(): void {
        self::check_nonce();
        global $wpdb;
        $t = self::tables();
        $own = self::own_portfolio();
        if (!$own) { wp_send_json_error(['message' => 'No portfolio found.'], 404); }
        self::purge_cache_for_portfolio((int) $own['id']);
        $wpdb->delete($t['projects'], ['portfolio_id' => (int) $own['id']]);
        $wpdb->delete($t['reports'], ['portfolio_id' => (int) $own['id']]);
        $wpdb->delete($t['messages'], ['portfolio_id' => (int) $own['id']]);
        $wpdb->delete($t['events'], ['portfolio_id' => (int) $own['id']]);
        $wpdb->delete($t['portfolios'], ['id' => (int) $own['id']]);
        wp_send_json_success(['message' => 'Your portfolio and its data were deleted.']);
    }

    public static function ajax_upload(): void {
        self::check_nonce();
        $upload_max = is_user_logged_in() ? 60 : 10;
        if (!self::rate_limit('upload', $upload_max)) {
            wp_send_json_error(['message' => 'Image upload limit reached for today. Log in free or try again tomorrow.'], 429);
        }
        if (empty($_FILES['file']) || !is_array($_FILES['file'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            wp_send_json_error(['message' => 'Please choose an image first.'], 400);
        }
        $file = $_FILES['file']; // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if ((int) ($file['size'] ?? 0) > self::UPLOAD_MAX) {
            wp_send_json_error(['message' => 'That image is over 5 MB. Please choose a smaller image.'], 400);
        }
        $check = wp_check_filetype_and_ext((string) $file['tmp_name'], (string) $file['name'], [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp',
        ]);
        if (empty($check['ext']) || empty($check['type'])) {
            wp_send_json_error(['message' => 'Only JPG, PNG, or WebP images are allowed.'], 400);
        }
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        $overrides = ['test_form' => false, 'mimes' => ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp']];
        $moved = wp_handle_upload($file, $overrides);
        if (!empty($moved['error'])) {
            wp_send_json_error(['message' => 'Upload did not finish. Please try another image.'], 400);
        }
        $attachment_id = wp_insert_attachment([
            'post_mime_type' => $moved['type'],
            'post_title' => sanitize_file_name(pathinfo((string) $file['name'], PATHINFO_FILENAME)),
            'post_status' => 'inherit',
        ], $moved['file']);
        if ($attachment_id) {
            // QA fix B-4: always re-encode so EXIF/GPS metadata is stripped.
            $editor = wp_get_image_editor($moved['file']);
            if (!is_wp_error($editor)) {
                $size = $editor->get_size();
                if (!empty($size['width']) && $size['width'] > 1600) { $editor->resize(1600, null); }
                $editor->save($moved['file']);
            }
            $meta = wp_generate_attachment_metadata($attachment_id, $moved['file']);
            wp_update_attachment_metadata($attachment_id, $meta);
            update_post_meta($attachment_id, '_svpb_orphan_expires', time() + 2 * HOUR_IN_SECONDS);
        }
        wp_send_json_success(['url' => $moved['url'], 'attachmentId' => (int) $attachment_id]);
    }

    public static function ajax_ai_case(): void {
        self::check_nonce();
        $uid = get_current_user_id();
        $data = self::read_payload();
        $title = self::clean_line((string) ($data['title'] ?? ''), 180);
        $problem = self::clean((string) ($data['problem'] ?? ''), 1500);
        $did = self::clean((string) ($data['did'] ?? ''), 2000);
        $result = self::clean((string) ($data['result'] ?? ''), 1500);
        $skills = implode(', ', array_map(static function ($s) { return self::clean_line((string) $s, 60); }, (array) ($data['skills'] ?? [])));
        if ($title === '' || ($problem === '' && $did === '')) {
            wp_send_json_error(['message' => 'Add a project title and answer at least the problem or what you did.'], 400);
        }
        if (!$uid && !self::rate_peek('ai', self::GUEST_AI_PER_DAY)) {
            wp_send_json_error(['message' => 'Guests can write 3 case studies a day. Log in free to keep going.'], 429);
        }
        $fallback = trim($problem . "\n\n" . $did . "\n\n" . ($result !== '' ? $result : '[Add your true result here]'));
        $case = $fallback;
        $used_ai = false;
        if (class_exists('SV_AI') && SV_AI::is_available()) {
            $system = 'You are a careful career assistant at Skillzversity. You polish a student project case study using ONLY facts the student gave. You never invent results, employers, tools, dates, or numbers. Where a number or detail is missing, you write a square-bracket placeholder like [add your true number]. Plain language, no asterisks, no markdown headings.';
            $prompt = "Project title: {$title}\nSkills the student listed: {$skills}\nProblem: {$problem}\nWhat I did: {$did}\nResult: " . ($result !== '' ? $result : '(not given yet)') . "\n\nWrite a polished case study in 3 short paragraphs: the problem, what was done, and the result. Use first person. Keep every fact true to the answers above. If the result is missing or has no number, end with a square-bracket placeholder the student must replace with their true detail.";
            $raw = SV_AI::complete($prompt, $system);
            if (!is_wp_error($raw) && trim((string) $raw) !== '') {
                $candidate = self::clean((string) $raw, 4000);
                // Honesty guard: numbers in the output must appear in the input.
                $input_numbers = [];
                if (preg_match_all('/\d+(?:[.,]\d+)?%?/', $title . ' ' . $skills . ' ' . $problem . ' ' . $did . ' ' . $result, $m)) { $input_numbers = $m[0]; }
                if (preg_match_all('/\d+(?:[.,]\d+)?%?/', $candidate, $m2)) {
                    foreach ($m2[0] as $num) {
                        if (!in_array($num, $input_numbers, true)) {
                            $candidate = str_replace($num, '[add your true number]', $candidate);
                        }
                    }
                }
                $case = $candidate;
                $used_ai = true;
            }
        }
        if (!$uid) { self::rate_hit('ai'); }
        wp_send_json_success(['caseStudy' => $case, 'usedAi' => $used_ai]);
    }

    /* QA fix C-13: guest draft waiting while account already has one. */
    public static function ajax_claim_choice(): void {
        self::check_nonce();
        $uid = get_current_user_id();
        if (!$uid) { wp_send_json_error(['message' => 'Log in first.'], 401); }
        global $wpdb;
        $t = self::tables();
        $data = self::read_payload();
        $guest = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['portfolios']} WHERE user_id=0 AND guest_hash=%s AND is_sample=0 ORDER BY id ASC LIMIT 1", self::guest_hash()), ARRAY_A);
        if (!$guest) { wp_send_json_error(['message' => 'No guest draft is waiting.'], 404); }
        if (($data['choice'] ?? '') === 'discard') {
            $wpdb->delete($t['projects'], ['portfolio_id' => (int) $guest['id']]);
            $wpdb->delete($t['portfolios'], ['id' => (int) $guest['id']]);
            wp_send_json_success(['message' => 'Guest draft discarded. Your saved portfolio is unchanged.']);
        }
        $own = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['portfolios']} WHERE user_id=%d ORDER BY id ASC LIMIT 1", $uid), ARRAY_A);
        if ($own) {
            self::purge_cache_for_portfolio((int) $own['id']);
            $wpdb->delete($t['projects'], ['portfolio_id' => (int) $own['id']]);
            $wpdb->delete($t['messages'], ['portfolio_id' => (int) $own['id']]);
            $wpdb->delete($t['events'], ['portfolio_id' => (int) $own['id']]);
            $wpdb->delete($t['reports'], ['portfolio_id' => (int) $own['id']]);
            $wpdb->delete($t['portfolios'], ['id' => (int) $own['id']]);
        }
        $wpdb->update($t['portfolios'], ['user_id' => $uid, 'expires_at' => null], ['id' => (int) $guest['id']]);
        $fresh = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$t['portfolios']} WHERE id=%d", (int) $guest['id']), ARRAY_A);
        wp_send_json_success(['portfolio' => self::portfolio_payload($fresh), 'message' => 'Guest draft moved into your account.']);
    }

    public static function ajax_bullets(): void {
        self::check_nonce();
        $own = self::own_portfolio();
        if (!$own) { wp_send_json_error(['message' => 'Save your portfolio first.'], 404); }
        if ($own['status'] !== 'published') { wp_send_json_error(['message' => 'Publish your portfolio first, then resume bullets will use your live link.'], 400); }
        $bullets = [];
        foreach (self::projects_of((int) $own['id']) as $pr) {
            $text = trim((string) ($pr['case_study'] ?: $pr['did']));
            $first = trim((string) preg_split('/(?<=[.!?])\s+/', $text)[0]);
            $skills = json_decode((string) $pr['skills'], true) ?: [];
            $bullets[] = $pr['title'] . ($skills ? ' using ' . implode(', ', $skills) : '') . ($first ? ': ' . $first : '');
        }
        wp_send_json_success([
            'bullets' => $bullets,
            'portfolioUrl' => home_url('/portfolio/' . $own['slug'] . '/'),
            'resumeUrl' => home_url('/tools/resume-builder/?from=portfolio-builder'),
        ]);
    }

    public static function ajax_contact(): void {
        self::check_nonce();
        if (!empty($_POST['website'])) { wp_send_json_success(['message' => 'Message sent.']); } // honeypot
        if (!self::rate_limit('contact', 5)) {
            wp_send_json_error(['message' => 'Too many messages today. Please try again tomorrow.'], 429);
        }
        $slug = sanitize_title((string) ($_POST['slug'] ?? ''));
        $p = self::get_by_slug($slug);
        if (!$p || $p['status'] !== 'published' || $p['hide_contact'] || $p['contact_mode'] !== 'relay' || empty($p['contact_email'])) {
            wp_send_json_error(['message' => 'Contact is not available for this portfolio.'], 404);
        }
        $from_name = self::clean_line((string) ($_POST['fromName'] ?? ''), 100);
        $company = self::clean_line((string) ($_POST['company'] ?? ''), 160);
        $from_email = sanitize_email((string) ($_POST['fromEmail'] ?? ''));
        $message = self::clean((string) ($_POST['message'] ?? ''), 2000);
        if ($from_name === '' || !is_email($from_email) || $message === '') {
            wp_send_json_error(['message' => 'Please add your name, a valid email, and a message.'], 400);
        }
        $subject = 'Message from your Skillzversity portfolio';
        $body = "Hello " . $p['name'] . ",\n\n" . $from_name . ($company !== '' ? " from " . $company : "") . " (" . $from_email . ") sent this message from your portfolio page:\n\n" . $message . "\n\nYour portfolio: " . home_url('/portfolio/' . $p['slug'] . '/') . "\n\nSkillzversity Career Tools";
        global $wpdb;
        // QA fix A-1: identical resubmits inside 10 minutes are one message.
        $dupe_key = 'svpb_contact_' . md5((int) $p['id'] . '|' . strtolower($from_email) . '|' . $message);
        if (get_transient($dupe_key)) {
            wp_send_json_success(['message' => 'Message sent. ' . $p['name'] . ' has it in their inbox.']);
        }
        set_transient($dupe_key, 1, 10 * MINUTE_IN_SECONDS);
        $wpdb->insert(self::tables()['messages'], [
            'portfolio_id' => (int) $p['id'], 'from_name' => $from_name, 'company' => $company,
            'from_email' => $from_email, 'message' => $message, 'is_read' => 0, 'created_at' => current_time('mysql'),
        ]);
        self::record_event($p, 'contact');
        // Inbox is the system of record; email is a notification only.
        // QA fix B-3: never email an unverified visitor address.
        wp_mail($p['contact_email'], $subject, $body, ['Reply-To: ' . $from_name . ' <' . $from_email . '>']);
        $thanks = !empty($p['auto_reply']) ? ' Thank you for writing.' : '';
        wp_send_json_success(['message' => 'Message sent. ' . $p['name'] . ' has it in their inbox.' . $thanks]);
    }

    public static function ajax_click(): void {
        self::check_nonce();
        global $wpdb;
        $slug = sanitize_title((string) ($_POST['slug'] ?? ''));
        $project_id = (int) ($_POST['projectId'] ?? 0);
        $p = self::get_by_slug($slug);
        if ($p && $p['status'] === 'published' && !self::excluded_view($p)) {
            $belongs = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . self::tables()['projects'] . " WHERE id=%d AND portfolio_id=%d", $project_id, (int) $p['id']));
            if ($belongs) {
                $key = 'svpb_click_' . $project_id . '_' . self::ip_hash();
                if (!get_transient($key)) {
                    set_transient($key, 1, 30 * MINUTE_IN_SECONDS);
                    $wpdb->query($wpdb->prepare("UPDATE " . self::tables()['projects'] . " SET clicks = clicks + 1 WHERE id=%d AND portfolio_id=%d", $project_id, (int) $p['id']));
                    self::record_event($p, 'project_click', $project_id);
                }
            }
        }
        wp_send_json_success(['ok' => true]);
    }

    public static function ajax_report(): void {
        self::check_nonce();
        if (!self::rate_limit('report', 5)) {
            wp_send_json_error(['message' => 'Too many reports today.'], 429);
        }
        global $wpdb;
        $slug = sanitize_title((string) ($_POST['slug'] ?? ''));
        $p = self::get_by_slug($slug);
        if (!$p) { wp_send_json_error(['message' => 'Portfolio not found.'], 404); }
        $wpdb->insert(self::tables()['reports'], [
            'portfolio_id' => (int) $p['id'],
            'reason' => self::clean_line((string) ($_POST['reason'] ?? 'Reported by a visitor'), 500),
            'created_at' => current_time('mysql'),
        ]);
        wp_mail(get_option('admin_email'), 'Portfolio report: ' . $p['slug'],
            "A visitor reported this portfolio:\n" . home_url('/portfolio/' . $p['slug'] . '/') . "\n\nReview it in WordPress admin under Tools, Portfolio Reports.");
        wp_send_json_success(['message' => 'Thank you. Our team will review this page.']);
    }


    /* ---------- pro upgrade helpers ---------- */
    public static function portfolio_url(string $slug): string { return home_url('/portfolio/' . $slug . '/'); }
    private static function valid_embed_url(string $url): string {
        $url = trim($url);
        if ($url === '') { return ''; }
        // Accept a pasted iframe snippet by extracting its src.
        if (preg_match('/src=["\']([^"\']+)["\']/i', $url, $m)) { $url = html_entity_decode($m[1]); }
        $parts = wp_parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https') { return ''; }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        $allowed = [
            'app.powerbi.com' => ['/view', '/reportEmbed', '/groups/'],
            'public.tableau.com' => ['/views/'],
            'lookerstudio.google.com' => ['/embed/reporting/'],
        ];
        if (!isset($allowed[$host])) { return ''; }
        foreach ($allowed[$host] as $prefix) {
            if (strpos($path, $prefix) === 0) { return esc_url_raw($url); }
        }
        return '';
    }
    private static function valid_video_url(string $url): string {
        $url = trim($url);
        if ($url === '') { return ''; }
        if (preg_match('/src=["\']([^"\']+)["\']/i', $url, $m)) { $url = html_entity_decode($m[1]); }
        $parts = wp_parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https') { return ''; }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        if (in_array($host, ['www.youtube.com','youtube.com','www.youtube-nocookie.com'], true)) {
            if (preg_match('#^/embed/([A-Za-z0-9_-]{6,20})#', $path, $m)) { return 'https://www.youtube-nocookie.com/embed/' . $m[1]; }
            if ($path === '/watch') {
                parse_str((string) ($parts['query'] ?? ''), $q);
                $id = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($q['v'] ?? ''));
                if (strlen($id) >= 6) { return 'https://www.youtube-nocookie.com/embed/' . $id; }
            }
            return '';
        }
        if ($host === 'youtu.be' && preg_match('#^/([A-Za-z0-9_-]{6,20})#', $path, $m)) {
            return 'https://www.youtube-nocookie.com/embed/' . $m[1];
        }
        if (in_array($host, ['player.vimeo.com','vimeo.com','www.vimeo.com'], true)) {
            if (preg_match('#(\d{6,12})#', $path, $m)) { return 'https://player.vimeo.com/video/' . $m[1]; }
            return '';
        }
        return '';
    }
    private static function honesty_guard_numbers(string $candidate, string $input): string {
        $input_numbers = [];
        if (preg_match_all('/\d+(?:[.,]\d+)?%?/', $input, $m)) { $input_numbers = $m[0]; }
        if (preg_match_all('/\d+(?:[.,]\d+)?%?/', $candidate, $m2)) {
            foreach ($m2[0] as $num) {
                if (!in_array($num, $input_numbers, true)) {
                    $candidate = str_replace($num, '[add your true number]', $candidate);
                }
            }
        }
        return $candidate;
    }
    private static function record_event(array $p, string $type, int $project_id = 0): void {
        if (self::excluded_view($p)) { return; }
        global $wpdb;
        $t = self::tables();
        $ref = '';
        if (!empty($_SERVER['HTTP_REFERER'])) {
            $host = wp_parse_url((string) $_SERVER['HTTP_REFERER'], PHP_URL_HOST);
            $ref = $host ? mb_substr(strtolower((string) $host), 0, 160) : '';
            if ($ref === wp_parse_url(home_url(), PHP_URL_HOST)) { $ref = ''; }
        }
        $country = '';
        if (!empty($_SERVER['HTTP_CF_IPCOUNTRY'])) {
            $country = mb_substr(strtoupper(sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_CF_IPCOUNTRY']))), 0, 8);
            if (in_array($country, ['XX','T1'], true)) { $country = ''; }
        }
        $day = gmdate('Y-m-d');
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$t['events']} (portfolio_id, event_type, project_id, referrer_domain, country, event_day, total) VALUES (%d,%s,%d,%s,%s,%s,1) ON DUPLICATE KEY UPDATE total = total + 1",
            (int) $p['id'], $type, $project_id, $ref, $country, $day
        ));
    }

    public static function ajax_generate(): void {
        self::check_nonce();
        $uid = get_current_user_id();
        $own = self::own_portfolio();
        $user = $uid ? get_userdata($uid) : null;
        $name = $own['name'] ?? ($user ? $user->display_name : '');
        $skills = $own ? (json_decode((string) $own['skills'], true) ?: []) : [];
        // Skills from latest saved resume, matched against a known list only.
        if ($uid) {
            global $wpdb;
            $rt = $wpdb->prefix . 'sv_resume_translations';
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $rt));
            if ($exists) {
                $row = $wpdb->get_row($wpdb->prepare("SELECT original_text, result_json FROM {$rt} WHERE user_id=%d ORDER BY id DESC LIMIT 1", $uid), ARRAY_A);
                if ($row) {
                    // QA fix C-5: skip negated sentences, match whole words.
                    $text = (string) $row['original_text'];
                    $sentences = preg_split('/(?<=[.!?;\n])\s+/', $text) ?: [];
                    $kept = [];
                    foreach ($sentences as $sentence) {
                        if (preg_match('/\b(no|not|never|without|none|don.t|doesn.t|haven.t|hasn.t|isn.t|aren.t|lack|lacking)\b/i', $sentence)) { continue; }
                        $kept[] = $sentence;
                    }
                    $hay = strtolower(implode(' ', $kept));
                    foreach (['Excel','SQL','Power BI','Python','Tableau','Google Analytics','SEO','JavaScript','HTML','CSS','WordPress','Canva','Figma','Project Management','Data Entry','Microsoft Office','Customer Service','Bookkeeping','Sales','Reporting','Pivot Tables','Data Visualization','Social Media','Communication','Lesson Planning','Classroom Management','Patient Care','Caregiving','Cash Handling','Inventory','Scheduling','Record Keeping','Public Speaking','Writing','Design','Photography','Video Editing','Food Safety','Warehouse Operations','Driving','Cleaning','Childcare','Tutoring','Translation','Reception','Security','Team Leadership'] as $skill) {
                        if (preg_match('/(?<![a-z])' . preg_quote(strtolower($skill), '/') . '(?![a-z])/', $hay) && !in_array($skill, $skills, true)) { $skills[] = $skill; }
                    }
                }
            }
        }
        $projects = [];
        if ($own) {
            foreach (self::projects_of((int) $own['id']) as $pr) {
                $projects[] = [
                    'title' => $pr['title'], 'link' => $pr['link'], 'imageUrl' => $pr['image_url'],
                    'skills' => json_decode((string) $pr['skills'], true) ?: [], 'dateLabel' => $pr['date_label'],
                    'problem' => $pr['problem'], 'did' => $pr['did'], 'result' => $pr['result'],
                    'caseStudy' => $pr['case_study'], 'source' => $pr['source'], 'courseId' => (int) $pr['course_id'],
                    'clicks' => (int) $pr['clicks'], 'gallery' => json_decode((string) ($pr['gallery'] ?? ''), true) ?: [],
                    'videoUrl' => $pr['video_url'] ?? '', 'embedUrl' => $pr['embed_url'] ?? '', 'metrics' => $pr['metrics'] ?? '',
                    'repoLanguage' => $pr['repo_language'] ?? '', 'repoStars' => (int) ($pr['repo_stars'] ?? 0),
                ];
            }
        }
        foreach (self::course_projects_for($uid) as $cp) {
            $found = false;
            foreach ($projects as $pr) { if ((int) $pr['courseId'] === (int) $cp['courseId']) { $found = true; } }
            if (!$found) {
                $projects[] = ['title' => $cp['title'], 'link' => '', 'imageUrl' => '', 'skills' => [], 'dateLabel' => 'Skillzversity course project',
                    'problem' => '', 'did' => '', 'result' => '', 'caseStudy' => '', 'source' => 'course', 'courseId' => (int) $cp['courseId'],
                    'clicks' => 0, 'gallery' => [], 'videoUrl' => '', 'embedUrl' => '', 'metrics' => '', 'repoLanguage' => '', 'repoStars' => 0];
            }
        }
        $certs = self::certificates_for($uid);
        $role = $own['role'] ?? '';
        $headline = $own['headline'] ?? '';
        if ($headline === '' && $skills) { $headline = implode(', ', array_slice($skills, 0, 4)) . ' projects and proof of work.'; }
        wp_send_json_success([
            'generated' => [
                'name' => $name, 'role' => $role, 'headline' => $headline,
                'location' => $own['location'] ?? '', 'skills' => array_slice($skills, 0, 24),
                'projects' => $projects, 'certificates' => $certs,
                'bioHeadline' => $own['bio_headline'] ?? '', 'bioShort' => $own['bio_short'] ?? '', 'bioFull' => $own['bio_full'] ?? '',
            ],
            'message' => ($name === '' && !$projects && !$skills)
                ? 'We found nothing on file yet. Type your name and add a project to start. Nothing was overwritten.'
                : 'Your portfolio website draft is generated. Edit every section, then publish when ready.',
        ]);
    }

    public static function ajax_github(): void {
        self::check_nonce();
        if (!self::rate_limit('github', 20)) { wp_send_json_error(['message' => 'Too many GitHub imports today. Please try again tomorrow.'], 429); }
        $data = self::read_payload();
        $username = trim((string) ($data['username'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,37}[A-Za-z0-9])?$/', $username)) {
            wp_send_json_error(['message' => 'Please enter a valid GitHub username.'], 400);
        }
        $response = wp_remote_get('https://api.github.com/users/' . rawurlencode($username) . '/repos?per_page=30&sort=updated&type=owner', [
            'timeout' => 15,
            'headers' => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'Skillzversity-Portfolio-Builder'],
        ]);
        if (is_wp_error($response)) { wp_send_json_error(['message' => 'GitHub did not answer. Please try again in a few minutes.'], 502); }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code === 404) { wp_send_json_error(['message' => 'That GitHub username was not found.'], 404); }
        if ($code === 403 || $code === 429) { wp_send_json_error(['message' => 'GitHub rate limit reached for now. Please try again later. Public repositories need no token.'], 429); }
        if ($code !== 200) { wp_send_json_error(['message' => 'GitHub import did not finish. Please try again.'], 502); }
        $repos = json_decode((string) wp_remote_retrieve_body($response), true);
        $out = [];
        foreach ((array) $repos as $repo) {
            if (!empty($repo['fork'])) { continue; }
            $out[] = [
                'name' => self::clean_line((string) ($repo['name'] ?? ''), 120),
                'description' => self::clean_line((string) ($repo['description'] ?? ''), 300),
                'language' => self::clean_line((string) ($repo['language'] ?? ''), 60),
                'stars' => (int) ($repo['stargazers_count'] ?? 0),
                'url' => esc_url_raw((string) ($repo['html_url'] ?? '')),
                'updated' => self::clean_line((string) ($repo['updated_at'] ?? ''), 30),
            ];
        }
        wp_send_json_success(['username' => $username, 'repos' => $out, 'message' => count($out) . ' public repositories found. Choose the ones to showcase.']);
    }

    public static function ajax_bio(): void {
        self::check_nonce();
        $uid = get_current_user_id();
        $data = self::read_payload();
        $name = self::clean_line((string) ($data['name'] ?? ''), 120);
        $role = self::clean_line((string) ($data['role'] ?? ''), 120);
        $background = self::clean((string) ($data['background'] ?? ''), 2000);
        $goal = self::clean_line((string) ($data['goal'] ?? ''), 300);
        $skills = implode(', ', array_map(static function ($x) { return self::clean_line((string) $x, 60); }, (array) ($data['skills'] ?? [])));
        if ($name === '' || $background === '') {
            wp_send_json_error(['message' => 'Add your name and your background in your own words first.'], 400);
        }
        if (!$uid && !self::rate_peek('bio', self::GUEST_AI_PER_DAY)) {
            wp_send_json_error(['message' => 'Guests can write 3 biographies a day. Log in free to keep going.'], 429);
        }
        $input = $name . ' ' . $role . ' ' . $background . ' ' . $goal . ' ' . $skills;
        $headline = trim(($role ? $role : 'Professional') . ($skills ? ' | ' . implode(', ', array_slice(explode(', ', $skills), 0, 3)) : ''));
        $short = trim($name . ' ' . $background);
        if ($goal !== '') { $short .= ' Next goal: ' . $goal . '.'; }
        $full = $short;
        $used_ai = false;
        if (class_exists('SV_AI') && SV_AI::is_available()) {
            $system = 'You write a professional biography for a Skillzversity learner using ONLY facts they gave. Never invent employers, titles, dates, degrees, locations, or numbers. The goal is what they want next; it is never proof of where they live or what they already do. Say aspiring or targeting for goals. Plain language, no asterisks, no markdown. Return exactly three sections labelled HEADLINE, SHORT, FULL.';
            $prompt = "Name: {$name}\nTarget role: {$role}\nSkills listed: {$skills}\nBackground in their words: {$background}\nGoal: {$goal}\n\nWrite HEADLINE one line, SHORT two or three sentences, FULL two short paragraphs. Third person for short and full.";
            $raw = SV_AI::complete($prompt, $system);
            if (!is_wp_error($raw) && trim((string) $raw) !== '') {
                $text = self::clean((string) $raw, 5000);
                if (preg_match('/HEADLINE\s*:?\s*(.+?)\s*SHORT\s*:?\s*(.+?)\s*FULL\s*:?\s*(.+)$/is', $text, $m)) {
                    $headline = self::clean_line(self::honesty_guard_numbers(trim($m[1]), $input), 220);
                    $short = self::honesty_guard_numbers(self::clean(trim($m[2]), 1200), $input);
                    $full = self::honesty_guard_numbers(self::clean(trim($m[3]), 4000), $input);
                    $used_ai = true;
                }
            }
        }
        if (!$uid) { self::rate_hit('bio'); }
        wp_send_json_success(['bioHeadline' => $headline, 'bioShort' => $short, 'bioFull' => $full, 'usedAi' => $used_ai]);
    }

    public static function ajax_analytics(): void {
        self::check_nonce();
        $own = self::own_portfolio();
        if (!$own || $own['status'] !== 'published') { wp_send_json_success(['analytics' => null]); }
        global $wpdb;
        $t = self::tables();
        $pid = (int) $own['id'];
        $days = [];
        for ($i = 13; $i >= 0; $i--) { $days[gmdate('Y-m-d', time() - $i * DAY_IN_SECONDS)] = 0; }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT event_day, SUM(total) AS total FROM {$t['events']} WHERE portfolio_id=%d AND event_type='view' AND event_day >= %s GROUP BY event_day",
            $pid, gmdate('Y-m-d', time() - 13 * DAY_IN_SECONDS)
        ), ARRAY_A);
        foreach ((array) $rows as $r) { if (isset($days[$r['event_day']])) { $days[$r['event_day']] = (int) $r['total']; } }
        $refs = $wpdb->get_results($wpdb->prepare(
            "SELECT referrer_domain, SUM(total) AS total FROM {$t['events']} WHERE portfolio_id=%d AND event_type='view' AND referrer_domain <> '' GROUP BY referrer_domain ORDER BY total DESC LIMIT 8", $pid
        ), ARRAY_A);
        $countries = $wpdb->get_results($wpdb->prepare(
            "SELECT country, SUM(total) AS total FROM {$t['events']} WHERE portfolio_id=%d AND event_type='view' AND country <> '' GROUP BY country ORDER BY total DESC LIMIT 8", $pid
        ), ARRAY_A);
        $contacts = (int) $wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(total),0) FROM {$t['events']} WHERE portfolio_id=%d AND event_type='contact'", $pid));
        $clicks = 0;
        foreach (self::projects_of($pid) as $pr) { $clicks += (int) $pr['clicks']; }
        wp_send_json_success(['analytics' => [
            'views' => (int) $own['views'], 'projectClicks' => $clicks, 'contactSubmissions' => $contacts,
            'days' => $days, 'referrers' => $refs ?: [], 'countries' => $countries ?: [],
        ]]);
    }

    public static function ajax_messages(): void {
        self::check_nonce();
        if (!is_user_logged_in()) { wp_send_json_error(['message' => 'Log in to see your employer inbox.'], 401); }
        $own = self::own_portfolio();
        if (!$own) { wp_send_json_success(['messages' => []]); }
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, from_name, company, from_email, message, is_read, created_at FROM " . self::tables()['messages'] . " WHERE portfolio_id=%d ORDER BY created_at DESC LIMIT 50",
            (int) $own['id']
        ), ARRAY_A);
        wp_send_json_success(['messages' => $rows ?: []]);
    }

    public static function ajax_message_read(): void {
        self::check_nonce();
        if (!is_user_logged_in()) { wp_send_json_error(['message' => 'Log in first.'], 401); }
        $own = self::own_portfolio();
        if (!$own) { wp_send_json_error(['message' => 'No portfolio found.'], 404); }
        global $wpdb;
        $data = self::read_payload();
        $wpdb->update(self::tables()['messages'], ['is_read' => 1], ['id' => (int) ($data['id'] ?? 0), 'portfolio_id' => (int) $own['id']]);
        wp_send_json_success(['ok' => true]);
    }

    /* ---------- public pages ---------- */
    public static function route(): void {
        $old_slug = get_query_var('svpb_old_slug');
        if ($old_slug) {
            $target = home_url('/portfolio/' . sanitize_title((string) $old_slug) . '/' . (get_query_var('svpb_pdf') ? 'pdf/' : ''));
            wp_safe_redirect($target, 301);
            exit;
        }
        $showcase = get_query_var('svpb_showcase');
        if ($showcase) { self::render_showcase(self::partner_code((string) $showcase)); return; }
        $slug = get_query_var('svpb_slug');
        if (!$slug) { return; }
        $request_path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        if (!get_query_var('svpb_pdf') && substr($request_path, -1) !== '/') {
            wp_safe_redirect(home_url('/portfolio/' . sanitize_title((string) $slug) . '/'), 301);
            exit;
        }
        $p = self::get_by_slug((string) $slug);
        if (!$p || $p['status'] !== 'published') {
            global $wp_query;
            $wp_query->set_404();
            status_header(404);
            nocache_headers();
            add_filter('sv_seo_robots', static function ($robots) { $robots = is_array($robots) ? $robots : []; $robots['noindex'] = true; $robots['nofollow'] = true; return $robots; });
            self::standalone_head('Portfolio not found | Skillzversity');
            echo '<main class="svpb-public"><div class="svpb-wrap"><h1>Portfolio not found</h1><p>This portfolio is private or does not exist.</p><p><a href="' . esc_url(home_url('/tools/portfolio-builder/')) . '">Build your own portfolio free</a></p></div></main>';
            self::standalone_foot();
            exit;
        }
        if (get_query_var('svpb_pdf')) { self::render_pdf($p); return; }
        self::count_view($p);
        self::seo_filters($p);
        self::render_public($p);
        exit;
    }

    /* QA fix A-2: employer-facing standalone page, no shop chrome. */
    private static function standalone_head(string $title, array $nav_links = [], string $default_theme = 'brand'): void {
        if (!defined('DONOTCACHEPAGE')) { define('DONOTCACHEPAGE', true); }
        nocache_headers();
        $default_theme = in_array($default_theme, ['system','brand','light','dark'], true) ? $default_theme : 'brand';
        echo '<!DOCTYPE html><html ' . get_language_attributes() . ' data-svpb-theme-default="' . esc_attr($default_theme) . '"><head><meta charset="' . esc_attr(get_bloginfo('charset')) . '">';
        echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
        // IRIS theme feature: resolve before styles paint, so no flash.
        echo '<style>html[data-svpb-theme="light"]{background:#f7f9fc}html[data-svpb-theme="dark"]{background:#050e22}html[data-svpb-theme="brand"]{background:#eef2f8}</style>';
        echo '<script>(function(){var d=document.documentElement.getAttribute("data-svpb-theme-default")||"brand",s=null;try{s=window.localStorage.getItem("svpb-portfolio-theme")}catch(e){}var t=(s==="light"||s==="dark"||s==="brand")?s:(d==="system"?((window.matchMedia&&window.matchMedia("(prefers-color-scheme: dark)").matches)?"dark":"light"):d);document.documentElement.setAttribute("data-svpb-theme",t);document.documentElement.style.colorScheme=(t==="dark"?"dark":"light");})();</script>';
        wp_head();
        echo '</head><body class="svpb-standalone">';
        echo '<header class="svpb-topbar"><div class="svpb-topbar-inner"><a class="svpb-brand" href="https://skillzversity.com/" aria-label="Skillzversity home"><img class="svpb-brand-logo svpb-logo-on-dark" src="' . esc_url(home_url('/wp-content/themes/skillzversity-theme/assets/img/logo-lockup-dark.webp')) . '" alt="Skillzversity" width="220" height="80" fetchpriority="high" decoding="async"><img class="svpb-brand-logo svpb-logo-on-light" src="' . esc_url(home_url('/wp-content/themes/skillzversity-theme/assets/img/logo-lockup-light.webp')) . '" alt="" aria-hidden="true" width="220" height="80" decoding="async"><span class="svpb-brand-note">Professional portfolio</span></a>';
        if ($nav_links) {
            echo '<nav class="svpb-p-nav" aria-label="Portfolio sections">';
            foreach ($nav_links as $link) {
                echo '<a href="' . esc_url($link[0]) . '">' . esc_html($link[1]) . '</a>';
            }
            echo '</nav>';
        }
        echo '<label class="svpb-theme-switch"><span>Theme</span><select data-svpb-theme-select aria-label="Portfolio theme"><option value="brand">Brand</option><option value="light">Light</option><option value="dark">Dark</option></select></label>';
        echo '</div></header>';
    }
    private static function theme_footer_switcher(): string {
        return '<div class="svpb-footer-theme"><span id="svpb-theme-label">Theme</span><div class="svpb-theme-segmented" role="group" aria-labelledby="svpb-theme-label"><button type="button" data-svpb-theme-choice="brand" aria-pressed="false">Brand</button><button type="button" data-svpb-theme-choice="light" aria-pressed="false">Light</button><button type="button" data-svpb-theme-choice="dark" aria-pressed="false">Dark</button></div></div>';
    }
    private static function standalone_foot(): void {
        echo '<script>(function(){var root=document.documentElement;function stored(){try{return window.localStorage.getItem("svpb-portfolio-theme")}catch(e){return null}}function apply(t,save){if(["brand","light","dark"].indexOf(t)<0)t="brand";root.setAttribute("data-svpb-theme",t);root.style.colorScheme=(t==="dark"?"dark":"light");var main=document.querySelector(".svpb-public");if(main){main.classList.remove("svpb-theme-navy","svpb-theme-light","svpb-theme-dark","svpb-theme-system");main.classList.add("svpb-theme-"+(t==="brand"?"navy":t));}document.querySelectorAll("[data-svpb-theme-select]").forEach(function(el){el.value=t});document.querySelectorAll("[data-svpb-theme-choice]").forEach(function(el){el.setAttribute("aria-pressed",el.getAttribute("data-svpb-theme-choice")===t?"true":"false")});if(save){try{window.localStorage.setItem("svpb-portfolio-theme",t)}catch(e){}}}apply(root.getAttribute("data-svpb-theme")||"brand",false);document.querySelectorAll("[data-svpb-theme-select]").forEach(function(el){el.addEventListener("change",function(){apply(el.value,true)})});document.querySelectorAll("[data-svpb-theme-choice]").forEach(function(el){el.addEventListener("click",function(){apply(el.getAttribute("data-svpb-theme-choice"),true)})});if(root.getAttribute("data-svpb-theme-default")==="system"&&window.matchMedia){var mq=window.matchMedia("(prefers-color-scheme: dark)");var onChange=function(e){if(!stored())apply(e.matches?"dark":"light",false)};if(mq.addEventListener)mq.addEventListener("change",onChange);else if(mq.addListener)mq.addListener(onChange);}})();</script>';
        wp_footer();
        echo '</body></html>';
    }

    private static function count_view(array $p): void {
        if (self::excluded_view($p)) { return; }
        $key = 'svpb_view_' . (int) $p['id'] . '_' . self::ip_hash();
        if (get_transient($key)) { return; }
        set_transient($key, 1, 30 * MINUTE_IN_SECONDS);
        global $wpdb;
        $wpdb->query($wpdb->prepare("UPDATE " . self::tables()['portfolios'] . " SET views = views + 1 WHERE id=%d", (int) $p['id']));
        self::record_event($p, 'view');
    }


    /* Share card: 1200x630 preview image per portfolio so chat/social apps
       show the person, not the generic site image. Filename carries a hash of
       name/role/headline/skills/theme/photo, so edits regenerate fresh. */
    private static function share_card_url(array $p): string {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) { return ''; }
        $name = trim((string) ($p['name'] ?? ''));
        if ($name === '') { return ''; }
        $skills = json_decode((string) ($p['skills'] ?? ''), true) ?: [];
        $skills = array_values(array_filter(array_map('strval', (array) $skills)));
        $photo_url = (string) ($p['photo_url'] ?? '');
        $photo_path = '';
        if ($photo_url !== '') {
            $up = wp_upload_dir();
            if (strpos($photo_url, $up['baseurl']) === 0) {
                $candidate = $up['basedir'] . substr($photo_url, strlen($up['baseurl']));
                if (is_file($candidate)) { $photo_path = $candidate; }
            }
        }
        $seed = implode('|', ['v5-sleek-powered-by', $name, (string) ($p['role'] ?? ''), (string) ($p['headline'] ?? ''),
            implode(',', array_slice($skills, 0, 4)), (string) ($p['location'] ?? ''),
            (string) ($p['theme'] ?? ''), (string) ($p['accent'] ?? ''), $photo_url,
            $photo_path !== '' ? (string) filemtime($photo_path) : '']);
        $hash = substr(hash('sha256', $seed), 0, 12);
        $up = wp_upload_dir();
        $dir = $up['basedir'] . '/svpb-share';
        $file = $dir . '/' . sanitize_file_name((string) $p['slug']) . '-' . $hash . '.jpg';
        $url = $up['baseurl'] . '/svpb-share/' . basename($file);
        if (is_file($file)) { return $url; }
        if (!wp_mkdir_p($dir)) { return ''; }

        $themes = [
            'navy' => ['#0b1f4b', '#16407f', '#ffffff', '#dbeafe'],
            'system' => ['#0b1f4b', '#16407f', '#ffffff', '#dbeafe'],
            'sunset' => ['#431407', '#9a3412', '#ffffff', '#ffedd5'],
            'emerald' => ['#064e3b', '#0f766e', '#ffffff', '#ccfbf1'],
            'dark' => ['#111827', '#374151', '#ffffff', '#e5e7eb'],
            'light' => ['#f8fafc', '#e0e7ff', '#0f172a', '#334155'],
            'minimal' => ['#ffffff', '#f1f5f9', '#0f172a', '#475569'],
        ];
        $accents = ['orange' => '#f97316', 'blue' => '#2563eb', 'teal' => '#0d9488',
            'purple' => '#7c3aed', 'green' => '#16a34a', 'red' => '#dc2626'];
        $theme = $themes[$p['theme'] ?? 'navy'] ?? $themes['navy'];
        $accent_hex = $accents[$p['accent'] ?? 'orange'] ?? $accents['orange'];
        $hex = static function ($im, string $h) {
            return imagecolorallocate($im, hexdec(substr($h, 1, 2)), hexdec(substr($h, 3, 2)), hexdec(substr($h, 5, 2)));
        };
        $W = 1200; $H = 630;
        $im = imagecreatetruecolor($W, $H);
        $c1 = [hexdec(substr($theme[0],1,2)), hexdec(substr($theme[0],3,2)), hexdec(substr($theme[0],5,2))];
        $c2 = [hexdec(substr($theme[1],1,2)), hexdec(substr($theme[1],3,2)), hexdec(substr($theme[1],5,2))];
        for ($y = 0; $y < $H; $y++) {
            $t = $y / $H;
            $col = imagecolorallocate($im,
                (int) round($c1[0] + ($c2[0] - $c1[0]) * $t),
                (int) round($c1[1] + ($c2[1] - $c1[1]) * $t),
                (int) round($c1[2] + ($c2[2] - $c1[2]) * $t));
            imageline($im, 0, $y, $W, $y, $col);
        }
        $white = $hex($im, $theme[2]);
        $soft = $hex($im, $theme[3]);
        $accent = $hex($im, $accent_hex);
        imagefilledrectangle($im, 0, 0, 14, $H, $accent);
        $bold = '/usr/share/fonts/dejavu-sans-fonts/DejaVuSans-Bold.ttf';
        $regular = '/usr/share/fonts/dejavu-sans-fonts/DejaVuSans.ttf';
        if (!is_file($bold) || !is_file($regular)) { imagedestroy($im); return ''; }
        $wrap = static function (string $text, string $font, int $size, int $max_w, int $max_lines) {
            $words = preg_split('/\s+/', trim($text)) ?: [];
            $lines = []; $line = '';
            foreach ($words as $w) {
                $try = $line === '' ? $w : $line . ' ' . $w;
                $box = imagettfbbox($size, 0, $font, $try);
                if (($box[2] - $box[0]) > $max_w && $line !== '') {
                    $lines[] = $line; $line = $w;
                    if (count($lines) >= $max_lines) { break; }
                } else { $line = $try; }
            }
            if ($line !== '' && count($lines) < $max_lines) { $lines[] = $line; }
            return $lines;
        };
        $x = 70; $text_w = 655; $y = 112;
        $name_size = 56; $name_lines = $wrap($name, $bold, $name_size, $text_w, 3);
        while (count($name_lines) > 2 && $name_size > 38) {
            $name_size -= 6; $name_lines = $wrap($name, $bold, $name_size, $text_w, 3);
        }
        foreach ($name_lines as $line) {
            imagettftext($im, $name_size, 0, $x, $y, $white, $bold, $line); $y += $name_size + 14;
        }
        $y += 6;
        foreach ($wrap((string) ($p['role'] ?? ''), $bold, 33, $text_w, 2) as $line) {
            imagettftext($im, 33, 0, $x, $y, $accent, $bold, $line); $y += 44;
        }
        // Skill badges (first four), two per row.
        $badges = array_slice($skills, 0, 4);
        $mix = $theme[2] === '#ffffff' ? [255, 255, 255] : [15, 23, 42];
        $chip_bg = imagecolorallocate($im,
            (int) round($c2[0] * 0.72 + $mix[0] * 0.28),
            (int) round($c2[1] * 0.72 + $mix[1] * 0.28),
            (int) round($c2[2] * 0.72 + $mix[2] * 0.28));
        $bx = $x; $by = $y + 14;
        foreach ($badges as $i => $badge) {
            $box = imagettfbbox(24, 0, $bold, $badge);
            $bw = ($box[2] - $box[0]) + 44; $bh = 50;
            if ($bx + $bw > $x + $text_w && $bx > $x) { $bx = $x; $by += $bh + 16; }
            imagefilledrectangle($im, $bx + 25, $by, $bx + $bw - 25, $by + $bh, $chip_bg);
            imagefilledellipse($im, $bx + 25, $by + 25, 50, 50, $chip_bg);
            imagefilledellipse($im, $bx + $bw - 25, $by + 25, 50, 50, $chip_bg);
            imagettftext($im, 24, 0, $bx + 22, $by + 34, $white, $bold, $badge);
            $bx += $bw + 16;
        }
        if ($badges) { $y = $by + 50 + 34; }
        $loc = trim((string) ($p['location'] ?? ''));
        if ($loc !== '' && $y < 540) {
            imagettftext($im, 26, 0, $x, $y, $soft, $regular, $loc);
        }
        imagettftext($im, 24, 0, $x, 582, $soft, $bold, 'Powered by Skillzversity');
        $brand = imagettfbbox(24, 0, $bold, 'Powered by Skillzversity');
        $path = 'skillzversity.com/portfolio/' . (string) $p['slug'];
        imagettftext($im, 21, 0, $x + ($brand[2] - $brand[0]) + 22, 582, $soft, $regular, $path);

        // Photo circle on the right, or initials when no photo.
        $d = 420; $cx = 960; $cy = 300;
        $drawn = false;
        if ($photo_path !== '') {
            $src = @imagecreatefromstring((string) file_get_contents($photo_path));
            if ($src) {
                $sw = imagesx($src); $sh = imagesy($src); $side = min($sw, $sh);
                $sq = imagecreatetruecolor($d, $d);
                imagecopyresampled($sq, $src, 0, 0, (int) (($sw - $side) / 2), (int) (($sh - $side) / 2), $d, $d, $side, $side);
                $mask = imagecreatetruecolor($d, $d);
                imagealphablending($mask, false); imagesavealpha($mask, true);
                $trans = imagecolorallocatealpha($mask, 0, 0, 0, 127);
                imagefilledrectangle($mask, 0, 0, $d, $d, $trans);
                $r = $d / 2;
                for ($py = 0; $py < $d; $py++) {
                    for ($px = 0; $px < $d; $px++) {
                        if ((($px - $r) ** 2 + ($py - $r) ** 2) <= $r * $r) {
                            imagesetpixel($mask, $px, $py, imagecolorat($sq, $px, $py));
                        }
                    }
                }
                imagealphablending($im, true);
                imagecopy($im, $mask, $cx - (int) $r, $cy - (int) $r, 0, 0, $d, $d);
                imagedestroy($src); imagedestroy($sq); imagedestroy($mask);
                $drawn = true;
            }
        }
        if (!$drawn) {
            imagefilledellipse($im, $cx, $cy, $d, $d, $accent);
            $parts = preg_split('/\s+/', $name) ?: [];
            $initials = strtoupper(substr($parts[0] ?? '', 0, 1) . substr($parts[count($parts) - 1] ?? '', 0, 1));
            $box = imagettfbbox(120, 0, $bold, $initials);
            imagettftext($im, 120, 0, $cx - (int) (($box[2] - $box[0]) / 2), $cy + 44, $hex($im, '#ffffff'), $bold, $initials);
        }
        for ($i = 0; $i < 7; $i++) {
            imageellipse($im, $cx, $cy, $d + $i, $d + $i, $accent);
        }
        $ok = imagejpeg($im, $file, 88);
        imagedestroy($im);
        if (!$ok || !is_file($file)) { return ''; }
        foreach (glob($dir . '/' . sanitize_file_name((string) $p['slug']) . '-*.jpg') ?: [] as $old) {
            if ($old !== $file) { @unlink($old); }
        }
        return $url;
    }

    private static function seo_filters(array $p): void {
        global $wpdb;
        $t = self::tables();
        $dupes = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t['portfolios']} WHERE name=%s AND role=%s AND status='published' AND id<>%d", $p['name'], $p['role'], (int) $p['id']));
        $title = $p['name'] . ($p['role'] ? ' - ' . $p['role'] : '') . ' Portfolio' . ($dupes > 0 ? ' (' . $p['slug'] . ')' : '') . ' | Skillzversity';
        $desc = $p['headline'] ?: ('Projects and proof of work by ' . $p['name'] . ' on Skillzversity.');
        $url = home_url('/portfolio/' . $p['slug'] . '/');
        add_filter('sv_seo_title', static function () use ($title) { return $title; });
        add_filter('document_title_parts', static function ($parts) use ($title) { $parts['title'] = $title; return $parts; });
        add_filter('sv_seo_description', static function () use ($desc) { return $desc; });
        add_filter('sv_seo_canonical', static function () use ($url) { return $url; });
        // Share preview: generated 1200x630 card with the person's photo,
        // name and role, so chat/social apps show them, not generic branding.
        $share_img = self::share_card_url($p);
        $share_alt = $p['name'] . ($p['role'] ? ' - ' . $p['role'] : '') . ' portfolio';
        $is_card = $share_img !== '';
        if ($share_img === '') {
            $share_img = (string) ($p['photo_url'] ?? '');
            if ($share_img === '') {
                foreach (self::projects_of((int) $p['id']) as $pr) {
                    if (!empty($pr['image_url'])) { $share_img = (string) $pr['image_url']; break; }
                    $gal = json_decode((string) ($pr['gallery'] ?? ''), true) ?: [];
                    if (!empty($gal[0])) { $share_img = (string) $gal[0]; break; }
                }
            }
        }
        if ($share_img !== '') {
            add_filter('sv_seo_og_image', static function () use ($share_img) { return $share_img; });
            add_filter('sv_seo_og_image_alt', static function () use ($share_alt) { return $share_alt; });
        }
        add_action('wp_head', static function () use ($p, $url, $share_img, $is_card) {
            if ($is_card) {
                echo '<meta property="og:image:width" content="1200">' . "\n";
                echo '<meta property="og:image:height" content="630">' . "\n";
                echo '<meta property="og:image:type" content="image/jpeg">' . "\n";
            } elseif ($share_img !== '') {
                $att_id = attachment_url_to_postid($share_img);
                if ($att_id) {
                    $meta = wp_get_attachment_metadata($att_id);
                    if (!empty($meta['width'])) { echo '<meta property="og:image:width" content="' . (int) $meta['width'] . '">' . "\n"; }
                    if (!empty($meta['height'])) { echo '<meta property="og:image:height" content="' . (int) $meta['height'] . '">' . "\n"; }
                    $mime = get_post_mime_type($att_id);
                    if ($mime) { echo '<meta property="og:image:type" content="' . esc_attr($mime) . '">' . "\n"; }
                }
            }
            $person = ['@context' => 'https://schema.org', '@type' => 'ProfilePage', 'url' => $url,
                'mainEntity' => ['@type' => 'Person', 'name' => $p['name'], 'url' => $url]];
            if ($p['role']) { $person['mainEntity']['jobTitle'] = $p['role']; }
            if ($share_img !== '') { $person['mainEntity']['image'] = $share_img; }
            if ($p['location']) { $person['mainEntity']['address'] = $p['location']; }
            echo '<script type="application/ld+json">' . wp_json_encode($person) . '</script>' . "\n";
        }, 5);
        if (!empty($p['noindex']) || !empty($p['is_sample'])) {
            add_filter('sv_seo_robots', static function ($robots) {
                $robots = is_array($robots) ? $robots : [];
                $robots['noindex'] = true; $robots['nofollow'] = true;
                unset($robots['index'], $robots['follow']);
                return $robots;
            });
        }
    }

    private static function render_public(array $p): void {
        $projects = self::projects_of((int) $p['id']);
        $skills = json_decode((string) $p['skills'], true) ?: [];
        $certs = self::certificates_for((int) $p['user_id']);
        $url = home_url('/portfolio/' . $p['slug'] . '/');
        $theme = in_array($p['theme'], ['system','navy','light','dark'], true) ? $p['theme'] : 'navy';
        $default_theme = $theme === 'navy' ? 'brand' : $theme;
        $accent = in_array(($p['accent'] ?? ''), ['orange','blue','teal','purple','green','red'], true) ? $p['accent'] : 'orange';
        $font = in_array(($p['font_choice'] ?? ''), ['modern','classic','rounded'], true) ? $p['font_choice'] : 'classic';
        $layout = in_array(($p['layout_choice'] ?? ''), ['classic','split','grid'], true) ? $p['layout_choice'] : 'split';
        $industry = self::resolve_industry($p);
        $ind = self::industries()[$industry];
        $labels = $ind['labels'];
        $care_images_shown = 0;
        $nav_links = [['#home', 'Home']];
        if (!empty($p['bio_full']) || !empty($p['bio_short'])) { $nav_links[] = ['#about', $labels['about']]; }
        $nav_links[] = ['#projects', $labels['projects']];
        if ($certs) { $nav_links[] = ['#certificates', 'Certificates']; }
        $nav_links[] = ['#contact', (!$p['hide_contact'] && empty($p['is_sample'])) ? 'Contact' : 'Share'];
        self::standalone_head($p['name'] . ' Portfolio | Skillzversity', $nav_links, $default_theme);
        ?>
        <main class="svpb-public svpb-industry-<?php echo esc_attr($industry); ?> svpb-theme-<?php echo esc_attr($theme); ?> svpb-accent-<?php echo esc_attr($accent); ?> svpb-font-<?php echo esc_attr($font); ?> svpb-layout-<?php echo esc_attr($layout); ?>">
          <div class="svpb-wrap">
            <?php if (!empty($p['is_sample'])) : ?>
              <p class="svpb-sample-banner">Sample portfolio. This is an example page, not a real person.</p>
            <?php endif; ?>
            <?php
              // IRIS hierarchy: one role line, one value line, location once.
              // Drop headline segments already said by role/location/badges.
              $hero_headline = trim((string) ($p['headline'] ?? ''));
              if ($hero_headline !== '') {
                  $norm = static function ($t) { return trim(preg_replace('/[^a-z0-9+]+/', ' ', strtolower((string) $t))); };
                  $said = [];
                  foreach (preg_split('/[|·•]/', (string) ($p['role'] ?? '')) as $seg) { $said[] = $norm($seg); }
                  $said[] = $norm($p['location'] ?? '');
                  foreach (array_slice($skills, 0, 4) as $sk) { $said[] = $norm($sk); }
                  $kept = [];
                  foreach (preg_split('/[|·•]/', $hero_headline) as $seg) {
                      $seg = trim((string) $seg); if ($seg === '') { continue; }
                      $n = $norm($seg); $dup = false;
                      foreach ($said as $one) {
                          if ($one !== '' && ($n === $one || strpos($n, $one) !== false || strpos($one, $n) !== false)) { $dup = true; break; }
                      }
                      // Credential/years segments duplicate trust badges.
                      if (!$dup && preg_match('/\b(cpr|first aid|years?|psw student|based in)\b/i', $seg) && $skills) { $dup = true; }
                      if (!$dup) { $kept[] = $seg; }
                  }
                  $hero_headline = implode(' · ', $kept);
                  // A bio value line already carries the story; keep headline only if distinct.
                  if (!empty($p['bio_headline']) && $hero_headline !== '') {
                      $bio_n = $norm($p['bio_headline']); $head_n = $norm($hero_headline);
                      $words = array_filter(explode(' ', $head_n), static function ($w) { return strlen($w) > 3; });
                      $hit = 0; foreach ($words as $w) { if (strpos($bio_n, $w) !== false) { $hit++; } }
                      if ($words && ($hit / count($words)) >= 0.5) { $hero_headline = ''; }
                  }
              }
              $hero_location = trim((string) ($p['location'] ?? ''));
              if ($hero_location !== '' && !empty($p['bio_headline']) && stripos((string) $p['bio_headline'], $hero_location) !== false) { $hero_location = ''; }
            ?>
            <header class="svpb-p-hero" id="home">
              <?php if (!empty($p['photo_url'])) : ?>
                <?php $photo_att = attachment_url_to_postid($p['photo_url']); $photo_src = $photo_att ? wp_get_attachment_image_src($photo_att, 'medium') : null; ?>
                <img class="svpb-p-photo" src="<?php echo esc_url($photo_src ? $photo_src[0] : $p['photo_url']); ?>" width="104" height="104" alt="Photo of <?php echo esc_attr($p['name']); ?>">
              <?php else : ?>
                <div class="svpb-p-initial" aria-hidden="true"><?php echo esc_html(mb_strtoupper(mb_substr($p['name'], 0, 1))); ?></div>
              <?php endif; ?>
              <div>
                <h1><?php echo esc_html($p['name']); ?></h1>
                <?php if ($p['role']) : ?><p class="svpb-p-role"><?php echo esc_html($p['role']); ?></p><?php endif; ?>
                <?php if ($hero_headline !== '') : ?><p class="svpb-p-headline"><?php echo esc_html($hero_headline); ?></p><?php endif; ?>
                <?php if (!empty($p['bio_headline'])) : ?><p class="svpb-p-bio-headline"><?php echo esc_html($p['bio_headline']); ?></p><?php endif; ?>
                <?php if ($hero_location !== '') : ?><p class="svpb-p-location"><?php echo esc_html($hero_location); ?></p><?php endif; ?>
                <?php if ($skills) : ?><div class="svpb-chips svpb-trust-badges" aria-label="Trust badges"><?php foreach (array_slice($skills, 0, 4) as $s) : ?><span><?php echo esc_html($s); ?></span><?php endforeach; ?></div><?php endif; ?>
              </div>
              <?php if (!empty($p['hero_image_url'])) : ?>
                <?php $hero_att = attachment_url_to_postid($p['hero_image_url']); $hero_alt = $hero_att ? (string) get_post_meta($hero_att, '_wp_attachment_image_alt', true) : ''; ?>
                <img class="svpb-p-hero-img" src="<?php echo esc_url($p['hero_image_url']); ?>" <?php if ($hero_att) : ?>srcset="<?php echo esc_attr((string) wp_get_attachment_image_srcset($hero_att, 'large')); ?>" sizes="(max-width: 700px) 100vw, 520px"<?php endif; ?> width="1200" height="675" alt="<?php echo esc_attr($hero_alt !== '' ? $hero_alt : $p['name']); ?>" fetchpriority="high">
              <?php endif; ?>
            </header>
            <?php $section_html = []; ob_start(); ?>
            <?php if (!empty($p['bio_full']) || !empty($p['bio_short'])) : ?>
              <section aria-label="<?php echo esc_attr($labels['about']); ?>" id="about">
                <h2><?php echo esc_html($labels['about']); ?></h2>
                <?php foreach (preg_split('/\n\s*\n/', trim((string) ($p['bio_full'] ?: $p['bio_short']))) as $para) : if (trim($para) !== '') : ?>
                  <p><?php echo esc_html(trim($para)); ?></p>
                <?php endif; endforeach; ?>
              </section>
            <?php endif; ?>
            <?php $section_html['about'] = ob_get_clean(); ob_start(); ?>
            <?php if ($skills) : ?>
              <section aria-label="<?php echo esc_attr($labels['skills']); ?>">
                <h2><?php echo esc_html($labels['skills']); ?></h2>
                <div class="svpb-chips"><?php foreach ($skills as $s) : ?><span><?php echo esc_html($s); ?></span><?php endforeach; ?></div>
              </section>
            <?php endif; ?>
            <?php $section_html['skills'] = ob_get_clean(); ob_start(); ?>
            <?php if ($certs) : ?>
              <section aria-label="<?php echo esc_attr($labels['certificates']); ?>" id="certificates" class="svpb-cert-showcase">
                <h2><?php echo esc_html($labels['certificates']); ?></h2>
                <ul class="svpb-certs">
                <?php foreach ($certs as $c) : ?>
                  <li><?php echo esc_html($c['course']); ?>
                    <?php if ($c['url']) : ?> - <a href="<?php echo esc_url($c['url']); ?>" target="_blank" rel="noopener">Verify certificate</a><?php endif; ?>
                  </li>
                <?php endforeach; ?>
                </ul>
              </section>
            <?php endif; ?>
            <?php $section_html['certificates'] = ob_get_clean(); ob_start(); ?>
            <section aria-label="<?php echo esc_attr($labels['projects']); ?>" id="projects">
              <h2><?php echo esc_html($labels['projects']); ?></h2>
              <?php if (!$projects) : ?><p>No projects published yet.</p><?php endif; ?>
              <?php foreach ($projects as $pr) :
                $pskills = json_decode((string) $pr['skills'], true) ?: [];
                $case = trim((string) $pr['case_study']);
                if ($case === '') { $case = trim($pr['problem'] . "\n\n" . $pr['did'] . "\n\n" . $pr['result']); }
              ?>
              <article class="svpb-p-project" id="project-<?php echo (int) $pr['id']; ?>">
                <h3><?php echo esc_html($pr['title']); ?></h3>
                <?php if ($pr['date_label']) : ?><p class="svpb-p-date"><?php echo esc_html($pr['date_label']); ?></p><?php endif; ?>
                <?php if ($pskills) : ?><div class="svpb-chips"><?php foreach ($pskills as $s) : ?><span><?php echo esc_html($s); ?></span><?php endforeach; ?></div><?php endif; ?>
                <?php if (!empty($pr['metrics'])) : ?><p class="svpb-metrics">Result highlight: <?php echo esc_html($pr['metrics']); ?></p><?php endif; ?>
                <?php if (!empty($pr['repo_language']) || !empty($pr['repo_stars'])) : ?>
                  <p class="svpb-repo-meta">GitHub project<?php echo !empty($pr['repo_language']) ? ' - ' . esc_html($pr['repo_language']) : ''; ?><?php echo !empty($pr['repo_stars']) ? ' - ' . (int) $pr['repo_stars'] . ' stars' : ''; ?></p>
                <?php endif; ?>
                <?php if (!empty($pr['image_url']) && ($industry !== 'care' || $care_images_shown < 1)) : $care_images_shown++; ?>
                  <?php $img_att = attachment_url_to_postid($pr['image_url']); ?>
                  <img src="<?php echo esc_url($pr['image_url']); ?>" <?php if ($img_att) : ?>srcset="<?php echo esc_attr((string) wp_get_attachment_image_srcset($img_att, 'large')); ?>" sizes="(max-width: 700px) 100vw, 820px"<?php endif; ?> width="820" height="460" alt="Screenshot for <?php echo esc_attr($pr['title']); ?>" loading="lazy">
                <?php endif; ?>
                <?php $gallery = json_decode((string) ($pr['gallery'] ?? ''), true) ?: []; if ($industry === 'care') { $gallery = []; } if ($gallery) : ?>
                  <div class="svpb-gallery">
                    <?php foreach (array_slice($gallery, 0, $industry === 'creative' ? 8 : 4) as $gimg) : ?>
                      <img src="<?php echo esc_url($gimg); ?>" width="400" height="180" alt="Project image for <?php echo esc_attr($pr['title']); ?>" loading="lazy">
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
                <?php if (!empty($pr['video_url'])) : ?>
                  <div class="svpb-embed-facade" data-embed="<?php echo esc_attr($pr['video_url']); ?>" data-title="Video for <?php echo esc_attr($pr['title']); ?>">
                    <button type="button" class="svpb-btn svpb-btn-primary svpb-embed-load">Load video</button>
                    <p class="svpb-hint">Loads from the video service only when you tap. It may set its own cookies.</p>
                    <p class="svpb-embed-fallback"><a href="<?php echo esc_url($pr['video_url']); ?>" target="_blank" rel="noopener noreferrer">Open video in a new tab</a></p>
                  </div>
                <?php endif; ?>
                <?php if (!empty($pr['embed_url'])) : ?>
                  <div class="svpb-embed-facade svpb-embed-dashboard" data-embed="<?php echo esc_attr($pr['embed_url']); ?>" data-title="Dashboard for <?php echo esc_attr($pr['title']); ?>">
                    <button type="button" class="svpb-btn svpb-btn-primary svpb-embed-load">Load live dashboard</button>
                    <p class="svpb-hint">Live dashboard published by the portfolio owner with no private data. Loads only when you tap and may set its own cookies.</p>
                    <p class="svpb-embed-fallback"><a href="<?php echo esc_url($pr['embed_url']); ?>" target="_blank" rel="noopener noreferrer">Open dashboard in a new tab</a></p>
                  </div>
                <?php endif; ?>
                <?php foreach (preg_split('/\n\s*\n/', $case) as $para) : if (trim($para) !== '') : ?>
                  <p><?php echo esc_html(trim($para)); ?></p>
                <?php endif; endforeach; ?>
                <?php if (!empty($pr['link'])) : ?>
                  <p><a class="svpb-p-link" data-svpb-click="<?php echo (int) $pr['id']; ?>" data-svpb-slug="<?php echo esc_attr($p['slug']); ?>" href="<?php echo esc_url($pr['link']); ?>" target="_blank" rel="noopener noreferrer">View project</a></p>
                <?php endif; ?>
              </article>
              <?php endforeach; ?>
            </section>
            <?php $section_html['projects'] = ob_get_clean(); ob_start(); ?>
            <section class="svpb-p-actions" aria-label="Share and contact" id="contact">
              <h2>Share this portfolio</h2>
              <div class="svpb-share-row">
                <a target="_blank" rel="noopener" href="https://www.linkedin.com/sharing/share-offsite/?url=<?php echo rawurlencode($url); ?>">LinkedIn</a>
                <a target="_blank" rel="noopener" href="https://wa.me/?text=<?php echo rawurlencode($p['name'] . ' portfolio: ' . $url); ?>">WhatsApp</a>
                <a target="_blank" rel="noopener" href="https://twitter.com/intent/tweet?url=<?php echo rawurlencode($url); ?>&text=<?php echo rawurlencode($p['name'] . ' portfolio'); ?>">X</a>
                <button type="button" class="svpb-copy" data-copy="<?php echo esc_attr($url); ?>">Copy link</button>
                <a href="<?php echo esc_url($url . 'pdf/'); ?>">Download PDF summary</a>
              </div>
              <?php if (!$p['hide_contact'] && empty($p['is_sample'])) : ?>
                <?php if ($p['contact_mode'] === 'mailto' && !empty($p['contact_email'])) : ?>
                  <p><a class="svpb-btn svpb-btn-primary" href="mailto:<?php echo esc_attr($p['contact_email']); ?>">Contact <?php echo esc_html($p['name']); ?></a></p>
                <?php elseif (!empty($p['contact_email'])) : ?>
                  <form class="svpb-contact" id="svpb-contact-form">
                    <h3>Contact <?php echo esc_html($p['name']); ?></h3>
                    <label>Your name <input name="fromName" required></label>
                    <label>Company, optional <input name="company"></label>
                    <label>Your email <input name="fromEmail" type="email" required></label>
                    <label>Message <textarea name="message" rows="4" required></textarea></label>
                    <input type="text" name="website" class="svpb-honeypot" tabindex="-1" autocomplete="off" aria-hidden="true">
                    <input type="hidden" name="slug" value="<?php echo esc_attr($p['slug']); ?>">
                    <button type="submit" class="svpb-btn svpb-btn-primary">Send message</button>
                    <p class="svpb-status" role="status" aria-live="polite"></p>
                  </form>
                <?php endif; ?>
              <?php endif; ?>
              <p class="svpb-report-row"><button type="button" class="svpb-textbtn" id="svpb-report" data-slug="<?php echo esc_attr($p['slug']); ?>">Report this page</button></p>
            </section>
            <?php $section_html['contact'] = ob_get_clean(); foreach ($ind['order'] as $sec) { echo $section_html[$sec] ?? ''; } ?>
            <footer class="svpb-p-footer">
              <div class="svpb-footer-main">
                <div class="svpb-footer-brand">
                  <a class="svpb-footer-logo" href="<?php echo esc_url(home_url('/')); ?>" aria-label="Skillzversity home"><img class="svpb-logo-on-dark" src="<?php echo esc_url(home_url('/wp-content/themes/skillzversity-theme/assets/img/logo-lockup-dark.png')); ?>" alt="Skillzversity" width="220" height="80" loading="lazy" decoding="async"><img class="svpb-logo-on-light" src="<?php echo esc_url(home_url('/wp-content/themes/skillzversity-theme/assets/img/logo-lockup-light.png')); ?>" alt="" aria-hidden="true" width="220" height="80" loading="lazy" decoding="async"><span>Professional portfolio</span></a>
                  <p class="svpb-footer-person"><?php echo esc_html($p['name']); ?></p>
                  <?php if ($p['role']) : ?><p class="svpb-footer-role"><?php echo esc_html($p['role']); ?></p><?php endif; ?>
                </div>
                <nav class="svpb-footer-nav" aria-label="Portfolio sections">
                  <?php foreach ($nav_links as $link) : ?><a href="<?php echo esc_url($link[0]); ?>"><?php echo esc_html($link[1]); ?></a><?php endforeach; ?>
                </nav>
                <div class="svpb-footer-cta">
                  <a class="svpb-footer-contact" href="#contact"><?php echo (!$p['hide_contact'] && empty($p['is_sample'])) ? 'Contact ' . esc_html($p['name']) : 'Share this portfolio'; ?></a>
                  <p>Built with the <a href="<?php echo esc_url(home_url('/tools/portfolio-builder/')); ?>">Skillzversity Professional Portfolio Website Builder</a>, free for every profession.</p>
                </div>
              </div>
              <?php echo self::theme_footer_switcher(); ?>
              <div class="svpb-footer-base">
                <span>Powered by <a href="<?php echo esc_url(home_url('/')); ?>">Skillzversity</a></span>
                <span>&copy; <?php echo esc_html(gmdate('Y')); ?> <?php echo esc_html($p['name']); ?></span>
                <a href="<?php echo esc_url(home_url('/privacy-policy/')); ?>">Privacy policy</a>
              </div>
            </footer>
          </div>
        </main>
        <script>
        (function(){
          var nonce = <?php echo wp_json_encode(wp_create_nonce('svpb_nonce')); ?>;
          var ajax = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
          document.querySelectorAll('.svpb-copy').forEach(function(b){b.addEventListener('click',function(){
            if(navigator.clipboard){navigator.clipboard.writeText(b.getAttribute('data-copy'));b.textContent='Copied';}
          });});
          document.querySelectorAll('[data-svpb-click]').forEach(function(a){a.addEventListener('click',function(){
            var fd=new FormData();fd.append('action','svpb_click');fd.append('nonce',nonce);
            fd.append('slug',a.getAttribute('data-svpb-slug'));fd.append('projectId',a.getAttribute('data-svpb-click'));
            if(navigator.sendBeacon){navigator.sendBeacon(ajax,fd);}
          });});
          var form=document.getElementById('svpb-contact-form');
          if(form){form.addEventListener('submit',function(e){e.preventDefault();
            var fd=new FormData(form);fd.append('action','svpb_contact');fd.append('nonce',nonce);
            var status=form.querySelector('.svpb-status');status.textContent='Sending...';
            var submitBtn=form.querySelector('button[type=submit]');if(submitBtn)submitBtn.disabled=true;
            fetch(ajax,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){
              status.textContent=(j.data&&j.data.message)||'Done.';if(j.success){form.reset();}
              if(submitBtn)submitBtn.disabled=false;
            }).catch(function(){status.textContent='Message did not send. Please try again.';if(submitBtn)submitBtn.disabled=false;});
          });}
          var report=document.getElementById('svpb-report');
          if(report){report.addEventListener('click',function(){
            var reason=window.prompt('Why are you reporting this page?');if(reason===null)return;
            var fd=new FormData();fd.append('action','svpb_report');fd.append('nonce',nonce);
            fd.append('slug',report.getAttribute('data-slug'));fd.append('reason',reason);
            fetch(ajax,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){
              report.textContent=(j.data&&j.data.message)||'Thank you.';
            });
          });}
          document.querySelectorAll('.svpb-embed-load').forEach(function(b){b.addEventListener('click',function(){
            var box=b.parentElement;var f=document.createElement('iframe');
            f.src=box.getAttribute('data-embed');f.title=box.getAttribute('data-title')||'Embedded content';
            f.setAttribute('allowfullscreen','');f.setAttribute('referrerpolicy','strict-origin-when-cross-origin');
            f.setAttribute('sandbox','allow-scripts allow-same-origin allow-presentation');
            var help=document.createElement('p');help.className='svpb-hint';help.setAttribute('role','status');
            help.textContent='Loading. If it stays blank, the service may be blocking embeds. Use the open in a new tab link below.';
            box.innerHTML='';box.classList.add('svpb-embed');box.appendChild(f);box.parentNode.insertBefore(help,box.nextSibling);
            f.addEventListener('load',function(){help.textContent='';});
          });});
          var navLinks=[].slice.call(document.querySelectorAll('.svpb-p-nav a'));
          function setActive(id){navLinks.forEach(function(a){var on=a.getAttribute('href')==='#'+id;a.classList.toggle('is-active',on);if(on){a.setAttribute('aria-current','true');}else{a.removeAttribute('aria-current');}});}
          setActive('home');
          if('IntersectionObserver' in window){var io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting)setActive(e.target.id);});},{rootMargin:'-30% 0px -60% 0px'});navLinks.forEach(function(a){var t=document.querySelector(a.getAttribute('href'));if(t)io.observe(t);});}
          document.addEventListener('DOMContentLoaded',function(){
            var banner=document.querySelector('#sv-consent-banner');
            var topbar=document.querySelector('.svpb-topbar');
            if(banner&&topbar&&banner.previousElementSibling!==topbar){topbar.insertAdjacentElement('afterend',banner);}
          });
        })();
        </script>
        <?php
        self::standalone_foot();
    }

    private static function render_showcase(string $code): void {
        global $wpdb;
        $t = self::tables();
        $allowed = self::partner_allowed($code);
        $rows = $allowed ? $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$t['portfolios']} WHERE partner=%s AND status='published' AND showcase_consent=1 AND is_sample=0 ORDER BY updated_at DESC LIMIT 60",
            $code
        ), ARRAY_A) : [];
        $showcase_url = home_url('/partner-showcase/' . $code . '/');
        add_filter('sv_seo_title', static function () use ($code) { return 'Graduate Showcase - ' . $code . ' | Skillzversity'; });
        add_filter('document_title_parts', static function ($parts) use ($code) { $parts['title'] = 'Graduate Showcase - ' . $code; return $parts; });
        add_filter('sv_seo_canonical', static function () use ($showcase_url) { return $showcase_url; });
        if (!$allowed || !$rows) {
            add_filter('sv_seo_robots', static function ($robots) { $robots = is_array($robots) ? $robots : []; $robots['noindex'] = true; $robots['nofollow'] = true; return $robots; });
        }
        self::standalone_head('Graduate Showcase | Skillzversity');
        echo '<main class="svpb-public svpb-theme-navy"><div class="svpb-wrap">';
        echo '<h1>Graduate showcase</h1><p>Published professional portfolios shared with consent.</p>';
        if (!$rows) { echo '<p>No portfolios are on this showcase yet.</p>'; }
        echo '<div class="svpb-showcase-grid">';
        foreach ((array) $rows as $p) {
            echo '<article class="svpb-p-project"><h3><a href="' . esc_url(home_url('/portfolio/' . $p['slug'] . '/')) . '">' . esc_html($p['name']) . '</a></h3>';
            if ($p['role']) { echo '<p class="svpb-p-role">' . esc_html($p['role']) . '</p>'; }
            if ($p['headline']) { echo '<p>' . esc_html($p['headline']) . '</p>'; }
            echo '</article>';
        }
        echo '</div><footer class="svpb-p-footer"><div class="svpb-footer-main"><div class="svpb-footer-brand"><a class="svpb-footer-logo" href="' . esc_url(home_url('/')) . '" aria-label="Skillzversity home"><img class="svpb-logo-on-dark" src="' . esc_url(home_url('/wp-content/themes/skillzversity-theme/assets/img/logo-lockup-dark.png')) . '" alt="Skillzversity" width="220" height="80" loading="lazy" decoding="async"><img class="svpb-logo-on-light" src="' . esc_url(home_url('/wp-content/themes/skillzversity-theme/assets/img/logo-lockup-light.png')) . '" alt="" aria-hidden="true" width="220" height="80" loading="lazy" decoding="async"><span>Professional portfolio</span></a></div><div class="svpb-footer-cta"><a class="svpb-footer-contact" href="' . esc_url(home_url('/tools/portfolio-builder/')) . '">Build your portfolio</a></div></div>' . self::theme_footer_switcher() . '<div class="svpb-footer-base"><span>Powered by <a href="' . esc_url(home_url('/')) . '">Skillzversity</a></span><span>&copy; ' . esc_html(gmdate('Y')) . ' Skillzversity</span><a href="' . esc_url(home_url('/privacy-policy/')) . '">Privacy policy</a></div></footer></div></main>';
        self::standalone_foot();
        exit;
    }

    private static function render_pdf(array $p): void {
        $projects = self::projects_of((int) $p['id']);
        $skills = json_decode((string) $p['skills'], true) ?: [];
        $certs = self::certificates_for((int) $p['user_id']);
        $lines = [];
        $wrap = static function (string $text) use (&$lines): void {
            foreach (explode("\n", wordwrap($text, 92)) as $l) { $lines[] = $l; }
        };
        if (!empty($p['is_sample'])) { $lines[] = 'Sample portfolio. This is an example, not a real person.'; $lines[] = ''; }
        $wrap($p['name']);
        if ($p['role']) { $wrap($p['role']); }
        if ($p['headline']) { $wrap($p['headline']); }
        if (!empty($p['bio_headline'])) { $wrap($p['bio_headline']); }
        if ($p['location']) { $wrap($p['location']); }
        $lines[] = home_url('/portfolio/' . $p['slug'] . '/');
        if (!$p['hide_contact'] && $p['contact_mode'] === 'mailto' && !empty($p['contact_email'])) {
            $lines[] = 'Contact: ' . $p['contact_email'];
        } elseif (!$p['hide_contact'] && !empty($p['contact_email'])) {
            $lines[] = 'Contact: use the contact form on the portfolio page.';
        }
        $lines[] = '';
        $bio = trim((string) ($p['bio_full'] ?: $p['bio_short']));
        if ($bio !== '') { $lines[] = 'About'; $wrap($bio); $lines[] = ''; }
        if ($skills) { $wrap('Skills: ' . implode(', ', $skills)); $lines[] = ''; }
        if ($certs) {
            $lines[] = 'Verified Skillzversity certificates';
            foreach ($certs as $c) {
                $wrap('- ' . $c['course'] . ($c['url'] ? ' - Verify: ' . $c['url'] : ''));
            }
            $lines[] = '';
        }
        $lines[] = 'Projects';
        foreach ($projects as $pr) {
            $wrap($pr['title']);
            if (!empty($pr['date_label'])) { $wrap($pr['date_label']); }
            if (!empty($pr['metrics'])) { $wrap('Result highlight: ' . $pr['metrics']); }
            if (!empty($pr['repo_language']) || !empty($pr['repo_stars'])) {
                $wrap('GitHub project' . (!empty($pr['repo_language']) ? ' - ' . $pr['repo_language'] : '') . (!empty($pr['repo_stars']) ? ' - ' . (int) $pr['repo_stars'] . ' stars' : ''));
            }
            $case = trim((string) $pr['case_study']);
            if ($case === '') { $case = trim($pr['problem'] . ' ' . $pr['did'] . ' ' . $pr['result']); }
            if ($case !== '') { $wrap($case); }
            if (!empty($pr['link'])) { $wrap($pr['link']); }
            $lines[] = '';
        }
        $lines[] = 'Built with the Skillzversity Professional Portfolio Website Builder.';
        $pdf = self::make_pdf($lines, $p['name'] . ' Portfolio');
        nocache_headers();
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($p['slug']) . '-portfolio.pdf"');
        header('Content-Length: ' . strlen($pdf));
        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    private static function make_pdf(array $lines, string $title): string {
        $pages = array_chunk($lines, 46);
        $objects = [];
        $objects[] = '<< /Type /Catalog /Pages 2 0 R /Lang (en) /MarkInfo << /Marked true >> >>';
        $kids = [];
        $page_ids = [];
        $next = 3;
        foreach ($pages as $i => $page_lines) {
            $page_ids[] = $next; $kids[] = $next . ' 0 R'; $next += 2;
        }
        $font_id = $next;
        $info_id = $next + 1;
        $objects[] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pages) . ' >>';
        foreach ($pages as $i => $page_lines) {
            $content_id = $page_ids[$i] + 1;
            $objects[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents ' . $content_id . ' 0 R /Resources << /Font << /F1 ' . $font_id . ' 0 R >> >> >>';
            $stream = "BT /F1 11 Tf 50 742 Td 14 TL\n";
            foreach ($page_lines as $line) {
                $text = str_replace(['\\','(',')'], ['\\\\','\\(','\\)'], (string) $line);
                $text = preg_replace('/[^\x20-\x7E]/', '', $text);
                $stream .= '(' . $text . ") Tj T*\n";
            }
            $stream .= 'ET';
            $objects[] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . "\nendstream";
        }
        $objects[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $safe_title = str_replace(['\\','(',')'], ['\\\\','\\(','\\)'], preg_replace('/[^\x20-\x7E]/', '', $title));
        $objects[] = '<< /Title (' . $safe_title . ') /Author (Skillzversity Portfolio Builder) /Creator (Skillzversity) >>';
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $obj) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $obj . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) { $pdf .= sprintf("%010d 00000 n \n", $off); }
        $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R /Info " . $info_id . " 0 R >>\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }

    /* ---------- admin ---------- */
    public static function admin_menu(): void {
        add_management_page('Portfolio Partner Report', 'Portfolio Partner Report', 'manage_options', 'svpb-partner', [self::class, 'admin_partner']);
        add_management_page('Portfolio Reports', 'Portfolio Reports', 'manage_options', 'svpb-reports', [self::class, 'admin_reports']);
    }

    public static function admin_partner(): void {
        if (!current_user_can('manage_options')) { return; }
        if (isset($_POST['svpb_allowlist']) && check_admin_referer('svpb_allowlist')) {
            $codes = array_filter(array_map([self::class, 'partner_code'], preg_split('/[\s,]+/', (string) $_POST['svpb_allowlist'])));
            update_option('svpb_partner_allowlist', array_values(array_unique($codes)), false);
            echo '<div class="notice notice-success"><p>Approved partner codes saved.</p></div>';
        }
        $stats = self::partner_stats();
        echo '<div class="wrap"><h1>Approved partner codes</h1><p>Only these codes can tag portfolios and appear on a showcase. One code per line.</p>';
        echo '<form method="post">' . wp_nonce_field('svpb_allowlist', '_wpnonce', true, false);
        echo '<textarea name="svpb_allowlist" rows="5" cols="40">' . esc_textarea(implode("\n", self::partner_allowlist())) . '</textarea><br>';
        echo '<button class="button button-primary">Save approved codes</button></form></div>';
        echo '<div class="wrap"><h1>Portfolio Partner Report</h1><p>Aggregate counts only. No individual private data.</p>';
        echo '<table class="widefat striped"><thead><tr><th>Partner</th><th>Started</th><th>Published</th><th>Projects</th><th>Showcase</th></tr></thead><tbody>';
        if (is_array($stats)) {
            foreach ($stats as $code => $row) {
                echo '<tr><td>' . esc_html((string) $code) . '</td><td>' . (int) ($row['started'] ?? 0) . '</td><td>' . (int) ($row['published'] ?? 0) . '</td><td>' . (int) ($row['projects'] ?? 0) . '</td>';
                echo '<td><a href="' . esc_url(home_url('/partner-showcase/' . $code . '/')) . '" target="_blank" rel="noopener">View showcase</a></td></tr>';
            }
        }
        echo '</tbody></table></div>';
    }

    public static function admin_reports(): void {
        if (!current_user_can('manage_options')) { return; }
        global $wpdb;
        $t = self::tables();
        if (isset($_POST['svpb_takedown']) && check_admin_referer('svpb_takedown')) {
            $pid = (int) $_POST['svpb_takedown'];
            $wpdb->update($t['portfolios'], ['status' => 'draft'], ['id' => $pid]);
            self::purge_cache_for_portfolio($pid);
            echo '<div class="notice notice-success"><p>Portfolio unpublished.</p></div>';
        }
        $rows = $wpdb->get_results(
            "SELECT r.*, p.slug, p.name, p.status FROM {$t['reports']} r JOIN {$t['portfolios']} p ON p.id=r.portfolio_id ORDER BY r.created_at DESC LIMIT 100",
            ARRAY_A
        );
        echo '<div class="wrap"><h1>Portfolio Reports</h1><p>Abuse reports and takedown. Unpublishing hides the public page at once.</p>';
        echo '<table class="widefat striped"><thead><tr><th>Date</th><th>Portfolio</th><th>Status</th><th>Reason</th><th>Action</th></tr></thead><tbody>';
        foreach ((array) $rows as $r) {
            echo '<tr><td>' . esc_html($r['created_at']) . '</td><td><a href="' . esc_url(home_url('/portfolio/' . $r['slug'] . '/')) . '" target="_blank" rel="noopener">' . esc_html($r['name'] . ' (' . $r['slug'] . ')') . '</a></td>';
            echo '<td>' . esc_html($r['status']) . '</td><td>' . esc_html($r['reason']) . '</td><td>';
            echo '<form method="post">' . wp_nonce_field('svpb_takedown', '_wpnonce', true, false);
            echo '<button class="button" name="svpb_takedown" value="' . (int) $r['portfolio_id'] . '">Unpublish</button></form></td></tr>';
        }
        echo '</tbody></table></div>';
    }
}
SVPB::init();
