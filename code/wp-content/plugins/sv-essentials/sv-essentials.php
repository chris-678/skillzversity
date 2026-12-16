<?php
/**
 * Plugin Name:       Skillzversity Essentials
 * Plugin URI:        https://skillzversity.com
 * Description:       Classic editor, admin-bar control, maintenance mode, and a safe shortcode pack. Replaces Classic Editor, Hide Admin Bar, Easy Maintenance, and ultimate-shortcode.
 * Version:           1.0.0
 * Author:            Skillzversity
 * Author URI:        https://skillzversity.com
 * Text Domain:       sv-essentials
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * License:           GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Skillzversity\Essentials;

defined('ABSPATH') || exit;

/**
 * Filters:
 *  - sv_essentials_settings (array) Final settings.
 *  - sv_essentials_maintenance_bypass (bool, WP_User|null) Extra bypass.
 *  - sv_essentials_course_query_args (array, array $atts)
 *  - sv_essentials_button_styles (array) Allowed button style slugs.
 *
 * Shortcodes:
 *  [sv_button url="" text="" style="primary|outline|secondary"]
 *  [sv_columns cols="2"] [sv_col]...[/sv_col] [/sv_columns]
 *  [sv_course_grid count="6" category=""]
 *  [sv_testimonial name="" role=""]Quote[/sv_testimonial]
 *  [sv_divider style=""]
 *  [sv_alert type="info|success|warning|danger"]Text[/sv_alert]
 */

final class Plugin
{
    public const OPTION = 'sv_essentials_settings';
    public const VERSION = '1.0.0';
    private static bool $styleEnqueued = false;

    /** @var array<string,mixed>|null */
    private static ?array $settings = null;

    public static function defaults(): array
    {
        return [
            'classic_editor' => 1,
            'hide_admin_bar' => 1,
            'maintenance' => 0,
            'maintenance_heading' => __('We will be back soon', 'sv-essentials'),
            'maintenance_message' => __('Skillzversity is briefly down for maintenance. Please check back shortly.', 'sv-essentials'),
            'maintenance_allow_seo' => 0,
            'disable_comments' => 0,
            'disable_emojis' => 1,
            'shortcodes' => 1,
        ];
    }

    public static function settings(): array
    {
        if (self::$settings !== null) {
            return self::$settings;
        }
        $saved = get_option(self::OPTION, []);
        $merged = array_merge(self::defaults(), is_array($saved) ? $saved : []);
        $merged = (array) apply_filters('sv_essentials_settings', $merged);
        self::$settings = $merged;
        return $merged;
    }

    public static function activate(): void
    {
        if (get_option(self::OPTION, null) === null) {
            add_option(self::OPTION, self::defaults());
        }
    }

    public static function init(): void
    {
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('admin_menu', [self::class, 'admin_menu']);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [self::class, 'action_links']);
        add_action('wp_enqueue_scripts', [self::class, 'register_style']);
        add_action('init', [self::class, 'register_shortcodes']);
        add_action('init', [self::class, 'apply_toggles'], 20);
        add_action('init', [self::class, 'maybe_create_contact_table']);
        add_action('admin_post_sv_contact', [self::class, 'handle_contact_submit']);
        add_action('admin_post_nopriv_sv_contact', [self::class, 'handle_contact_submit']);
        add_action('admin_post_sv_contact_delete', [self::class, 'handle_contact_delete']);
        add_action('template_redirect', [self::class, 'maybe_maintenance'], 1);
        add_filter('show_admin_bar', [self::class, 'filter_admin_bar']);
        add_filter('use_block_editor_for_post', [self::class, 'filter_block_editor_post'], 10, 2);
        add_filter('use_block_editor_for_post_type', [self::class, 'filter_block_editor_type'], 10, 2);
        add_filter('use_widgets_block_editor', [self::class, 'filter_widgets_editor']);
        add_filter('gutenberg_use_widgets_block_editor', [self::class, 'filter_widgets_editor']);
    }

    public static function register_settings(): void
    {
        register_setting('sv_essentials', self::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [self::class, 'sanitize'],
            'default' => self::defaults(),
        ]);
    }

    public static function sanitize(mixed $input): array
    {
        $in = is_array($input) ? $input : [];
        $out = self::defaults();
        foreach (['classic_editor', 'hide_admin_bar', 'maintenance', 'maintenance_allow_seo', 'disable_comments', 'disable_emojis', 'shortcodes'] as $k) {
            $out[$k] = !empty($in[$k]) ? 1 : 0;
        }
        $out['maintenance_heading'] = sanitize_text_field((string) ($in['maintenance_heading'] ?? ''));
        if ($out['maintenance_heading'] === '') {
            $out['maintenance_heading'] = __('We will be back soon', 'sv-essentials');
        }
        $out['maintenance_message'] = sanitize_textarea_field((string) ($in['maintenance_message'] ?? ''));
        self::$settings = null;
        return $out;
    }

    /* ---------------- Toggles ---------------- */

    public static function apply_toggles(): void
    {
        $s = self::settings();
        if (!empty($s['disable_emojis'])) {
            remove_action('wp_head', 'print_emoji_detection_script', 7);
            remove_action('admin_print_scripts', 'print_emoji_detection_script');
            remove_action('wp_print_styles', 'print_emoji_styles');
            remove_action('admin_print_styles', 'print_emoji_styles');
            remove_filter('the_content_feed', 'wp_staticize_emoji');
            remove_filter('comment_text_rss', 'wp_staticize_emoji');
            remove_filter('wp_mail', 'wp_staticize_emoji_for_email');
            add_filter('tiny_mce_plugins', static function (array $plugins): array {
                return array_values(array_diff($plugins, ['wpemoji']));
            });
            add_filter('emoji_svg_url', '__return_false');
        }
        if (!empty($s['disable_comments'])) {
            add_filter('comments_open', '__return_false', 20);
            add_filter('pings_open', '__return_false', 20);
            add_filter('comments_array', '__return_empty_array', 20);
            add_action('admin_menu', static function (): void {
                remove_menu_page('edit-comments.php');
            });
            add_action('wp_before_admin_bar_render', static function (): void {
                global $wp_admin_bar;
                if ($wp_admin_bar) {
                    $wp_admin_bar->remove_menu('comments');
                }
            });
            // Close existing comment support on post types.
            add_action('init', static function (): void {
                foreach (get_post_types() as $type) {
                    if (post_type_supports($type, 'comments')) {
                        remove_post_type_support($type, 'comments');
                        remove_post_type_support($type, 'trackbacks');
                    }
                }
            }, 100);
        }
    }

    public static function filter_admin_bar(bool $show): bool
    {
        $s = self::settings();
        if (empty($s['hide_admin_bar'])) {
            return $show;
        }
        return current_user_can('manage_options') ? $show : false;
    }

    public static function filter_block_editor_post(bool $use, $post): bool
    {
        $s = self::settings();
        return !empty($s['classic_editor']) ? false : $use;
    }

    public static function filter_block_editor_type(bool $use, string $postType): bool
    {
        $s = self::settings();
        return !empty($s['classic_editor']) ? false : $use;
    }

    public static function filter_widgets_editor(bool $use): bool
    {
        $s = self::settings();
        return !empty($s['classic_editor']) ? false : $use;
    }

    /* ---------------- Maintenance ---------------- */

    public static function maybe_maintenance(): void
    {
        $s = self::settings();
        if (empty($s['maintenance'])) {
            return;
        }
        if (is_admin() || wp_doing_ajax() || wp_doing_cron()) {
            return;
        }
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return;
        }
        // Always allow login routes so admins can sign in during maintenance:
        // wp-login.php, wp-admin, and the SV Guard hidden slug when present.
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash((string) $_SERVER['REQUEST_URI']) : '';
        $path = (string) wp_parse_url($uri, PHP_URL_PATH);
        if (str_contains($path, 'wp-login.php') || str_contains($path, '/wp-admin')) {
            return;
        }
        if (get_query_var('sv_guard_login')) {
            return;
        }
        if (class_exists('\\Skillzversity\\Guard\\Plugin')) {
            $slug = \Skillzversity\Guard\Plugin::slug();
            if (trim($path, '/') === $slug || str_ends_with(rtrim($path, '/'), '/' . $slug)) {
                return;
            }
        }
        if (is_user_logged_in() && current_user_can('manage_options')) {
            return;
        }
        $bypass = (bool) apply_filters(
            'sv_essentials_maintenance_bypass',
            false,
            is_user_logged_in() ? wp_get_current_user() : null
        );
        if ($bypass) {
            return;
        }
        self::render_maintenance($s);
    }

    private static function render_maintenance(array $s): void
    {
        status_header(503);
        header('Retry-After: 3600');
        header('Content-Type: text/html; charset=UTF-8');
        nocache_headers();
        $heading = (string) ($s['maintenance_heading'] ?? '');
        $message = (string) ($s['maintenance_message'] ?? '');
        $allowSeo = !empty($s['maintenance_allow_seo']);
        ?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo('charset'); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if (!$allowSeo) : ?><meta name="robots" content="noindex, nofollow"><?php endif; ?>
<title><?php echo esc_html($heading . ' — ' . get_bloginfo('name')); ?></title>
<style>
body{margin:0;background:#f8fafc}
.sv-maintenance{max-width:560px;margin:12vh auto;padding:2rem;text-align:center;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#111827}
.sv-maintenance h1{font-size:1.8rem;margin:0 0 .75rem}
.sv-maintenance p{line-height:1.6;color:#374151}
.sv-maintenance .site{font-weight:700;letter-spacing:.02em;margin-bottom:1rem}
</style>
</head>
<body>
<div class="sv-maintenance">
<div class="site"><?php echo esc_html(get_bloginfo('name')); ?></div>
<h1><?php echo esc_html($heading); ?></h1>
<p><?php echo nl2br(esc_html($message)); ?></p>
</div>
</body>
</html>
        <?php
        exit;
    }

    /* ---------------- Shortcodes ---------------- */

    public static function register_style(): void
    {
        wp_register_style(
            'sv-essentials',
            plugins_url('assets/sv-essentials.css', __FILE__),
            [],
            self::VERSION
        );
    }

    private static function enqueue_style(): void
    {
        if (!self::$styleEnqueued) {
            wp_enqueue_style('sv-essentials');
            self::$styleEnqueued = true;
        }
    }

    public static function register_shortcodes(): void
    {
        $s = self::settings();
        if (empty($s['shortcodes'])) {
            return;
        }
        add_shortcode('sv_button', [self::class, 'sc_button']);
        add_shortcode('sv_columns', [self::class, 'sc_columns']);
        add_shortcode('sv_col', [self::class, 'sc_col']);
        add_shortcode('sv_course_grid', [self::class, 'sc_course_grid']);
        add_shortcode('sv_testimonial', [self::class, 'sc_testimonial']);
        add_shortcode('sv_divider', [self::class, 'sc_divider']);
        add_shortcode('sv_alert', [self::class, 'sc_alert']);
        add_shortcode('sv_contact_form', [self::class, 'sc_contact_form']);
    }

    /** @param array|string $atts */
    public static function sc_button($atts, ?string $content = null): string
    {
        $a = shortcode_atts(['url' => '#', 'text' => '', 'style' => 'primary', 'target' => ''], $atts, 'sv_button');
        $allowed = (array) apply_filters('sv_essentials_button_styles', ['primary', 'outline', 'secondary']);
        $style = sanitize_key((string) $a['style']);
        if (!in_array($style, $allowed, true)) {
            $style = 'primary';
        }
        $text = trim((string) $a['text']);
        if ($text === '' && $content !== null && trim($content) !== '') {
            $text = trim(wp_strip_all_tags($content));
        }
        if ($text === '') {
            $text = __('Learn more', 'sv-essentials');
        }
        $url = esc_url((string) $a['url']);
        if ($url === '') {
            $url = '#';
        }
        $target = '';
        $rel = '';
        if (sanitize_key((string) $a['target']) === '_blank' || (string) $a['target'] === '_blank') {
            $target = ' target="_blank"';
            $rel = ' rel="noopener noreferrer"';
        }
        self::enqueue_style();
        return '<a class="sv-btn sv-btn-' . esc_attr($style) . '" href="' . esc_url($url) . '"' . $target . $rel . '>' . esc_html($text) . '</a>';
    }

    /** @param array|string $atts */
    public static function sc_columns($atts, ?string $content = null): string
    {
        $a = shortcode_atts(['cols' => '2'], $atts, 'sv_columns');
        $cols = max(2, min(4, (int) $a['cols']));
        self::enqueue_style();
        $inner = $content !== null ? do_shortcode($content) : '';
        return '<div class="sv-columns sv-columns-' . esc_attr((string) $cols) . '">' . $inner . '</div>';
    }

    /** @param array|string $atts */
    public static function sc_col($atts, ?string $content = null): string
    {
        self::enqueue_style();
        $inner = $content !== null ? do_shortcode($content) : '';
        return '<div class="sv-col">' . $inner . '</div>';
    }

    /** @param array|string $atts */
    public static function sc_course_grid($atts, ?string $content = null): string
    {
        if (!post_type_exists('sv_course')) {
            return '';
        }
        $a = shortcode_atts(['count' => '6', 'category' => ''], $atts, 'sv_course_grid');
        $count = max(1, min(24, (int) $a['count']));
        $args = [
            'post_type' => 'sv_course',
            'post_status' => 'publish',
            'posts_per_page' => $count,
            'ignore_sticky_posts' => true,
            'no_found_rows' => true,
        ];
        $cat = sanitize_title((string) $a['category']);
        if ($cat !== '') {
            // Support sv_course_category taxonomy if present, else core category.
            if (taxonomy_exists('sv_course_category')) {
                $args['tax_query'] = [[
                    'taxonomy' => 'sv_course_category',
                    'field' => 'slug',
                    'terms' => $cat,
                ]];
            } else {
                $args['category_name'] = $cat;
            }
        }
        $args = (array) apply_filters('sv_essentials_course_query_args', $args, $a);
        $q = new \WP_Query($args);
        if (!$q->have_posts()) {
            return '';
        }
        self::enqueue_style();
        ob_start();
        echo '<div class="sv-course-grid">';
        while ($q->have_posts()) {
            $q->the_post();
            $id = get_the_ID();
            echo '<article class="sv-course-card">';
            if (has_post_thumbnail($id)) {
                echo '<a href="' . esc_url((string) get_permalink($id)) . '">';
                echo get_the_post_thumbnail($id, 'medium_large', ['loading' => 'lazy']); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core thumbnail markup.
                echo '</a>';
            }
            echo '<div class="sv-course-card-body">';
            echo '<h3><a href="' . esc_url((string) get_permalink($id)) . '">' . esc_html(get_the_title($id)) . '</a></h3>';
            $excerpt = get_the_excerpt($id);
            if ($excerpt !== '') {
                echo '<p class="sv-course-excerpt">' . esc_html(wp_trim_words($excerpt, 24)) . '</p>';
            }
            echo '<a class="sv-btn sv-btn-primary" href="' . esc_url((string) get_permalink($id)) . '">' . esc_html__('View course', 'sv-essentials') . '</a>';
            echo '</div></article>';
        }
        echo '</div>';
        wp_reset_postdata();
        return (string) ob_get_clean();
    }

    /** @param array|string $atts */
    public static function sc_testimonial($atts, ?string $content = null): string
    {
        $a = shortcode_atts(['name' => '', 'role' => ''], $atts, 'sv_testimonial');
        $quote = $content !== null ? trim($content) : '';
        if ($quote === '') {
            return '';
        }
        self::enqueue_style();
        $name = sanitize_text_field((string) $a['name']);
        $role = sanitize_text_field((string) $a['role']);
        $out = '<blockquote class="sv-testimonial">';
        $out .= '<p class="sv-testimonial-text">' . esc_html(wp_strip_all_tags(do_shortcode($quote))) . '</p>';
        if ($name !== '' || $role !== '') {
            $out .= '<footer class="sv-testimonial-meta">';
            if ($name !== '') {
                $out .= '<strong>' . esc_html($name) . '</strong>';
            }
            if ($name !== '' && $role !== '') {
                $out .= ', ';
            }
            if ($role !== '') {
                $out .= esc_html($role);
            }
            $out .= '</footer>';
        }
        $out .= '</blockquote>';
        return $out;
    }

    /** @param array|string $atts */
    public static function sc_divider($atts, ?string $content = null): string
    {
        $a = shortcode_atts(['style' => ''], $atts, 'sv_divider');
        $extra = sanitize_key((string) $a['style']) === 'thick' ? ' sv-divider-thick' : '';
        self::enqueue_style();
        return '<hr class="sv-divider' . esc_attr($extra) . '">';
    }

    /** @param array|string $atts */
    public static function sc_alert($atts, ?string $content = null): string
    {
        $a = shortcode_atts(['type' => 'info'], $atts, 'sv_alert');
        $type = sanitize_key((string) $a['type']);
        if (!in_array($type, ['info', 'success', 'warning', 'danger'], true)) {
            $type = 'info';
        }
        $text = $content !== null ? trim($content) : '';
        if ($text === '') {
            return '';
        }
        self::enqueue_style();
        return '<div class="sv-alert sv-alert-' . esc_attr($type) . '" role="alert">' . wp_kses_post(do_shortcode($text)) . '</div>';
    }

    /* ---------------- Contact form ---------------- */

    public static function contact_table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'sv_contact_messages';
    }

    public static function maybe_create_contact_table(): void
    {
        if ((int) get_option('sv_contact_db_version', 0) >= 1) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::contact_table();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(120) NOT NULL DEFAULT '',
            email VARCHAR(190) NOT NULL DEFAULT '',
            topic VARCHAR(80) NOT NULL DEFAULT '',
            message TEXT NOT NULL,
            ip_hash CHAR(64) NOT NULL DEFAULT '',
            mail_status VARCHAR(20) NOT NULL DEFAULT 'stored',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY created_at (created_at)
        ) {$charset};";
        dbDelta($sql);
        update_option('sv_contact_db_version', 1, false);
    }

    /** @return array<string,string> */
    public static function contact_topics(): array
    {
        return [
            'course-help' => __('Course help', 'sv-essentials'),
            'enrolment-payments' => __('Enrolment & payments', 'sv-essentials'),
            'teach' => __('Teach with us', 'sv-essentials'),
            'partnerships' => __('Partnerships', 'sv-essentials'),
            'other' => __('Other', 'sv-essentials'),
        ];
    }

    private static function contact_redirect_url(): string
    {
        $page = get_page_by_path('contact');
        if ($page instanceof \WP_Post) {
            $url = get_permalink($page);
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }
        return home_url('/contact/');
    }

    /** @param array|string $atts */
    public static function sc_contact_form($atts, ?string $content = null): string
    {
        self::enqueue_style();
        $topics = self::contact_topics();
        $status = isset($_GET['sv_contact']) ? sanitize_key(wp_unslash($_GET['sv_contact'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $old = ['name' => '', 'email' => '', 'topic' => 'course-help', 'message' => ''];
        $error = '';
        if ($status === 'error' && isset($_GET['sv_t'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $token = sanitize_key(wp_unslash($_GET['sv_t'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $flash = get_transient('sv_contact_flash_' . $token);
            if (is_array($flash)) {
                $old = array_merge($old, array_intersect_key($flash, $old));
                $error = (string) ($flash['error'] ?? '');
                delete_transient('sv_contact_flash_' . $token);
            }
        }
        if (is_user_logged_in()) {
            $user = wp_get_current_user();
            if ($old['name'] === '') {
                $old['name'] = (string) $user->display_name;
            }
            if ($old['email'] === '') {
                $old['email'] = (string) $user->user_email;
            }
        }
        ob_start();
        ?>
        <div class="sv-contact-form-wrap" id="sv-contact-form">
            <?php if ($status === 'sent') : ?>
                <div class="sv-alert sv-alert-success" role="status">
                    <strong><?php esc_html_e("Thanks — we've received your message.", 'sv-essentials'); ?></strong>
                    <?php esc_html_e('We reply within 1–2 business days. For course questions, our AI assistant (bottom corner) can often help right away.', 'sv-essentials'); ?>
                </div>
            <?php endif; ?>
            <?php if ($status === 'error') : ?>
                <div class="sv-alert sv-alert-danger" role="alert">
                    <?php echo esc_html($error !== '' ? $error : __('Please check the form and try again.', 'sv-essentials')); ?>
                </div>
            <?php endif; ?>
            <form class="sv-contact-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" novalidate>
                <input type="hidden" name="action" value="sv_contact">
                <?php wp_nonce_field('sv_contact_submit', 'sv_contact_nonce'); ?>
                <div class="sv-hp" aria-hidden="true">
                    <label for="sv-hp-website"><?php esc_html_e('Leave this field empty', 'sv-essentials'); ?></label>
                    <input type="text" id="sv-hp-website" name="sv_hp_website" value="" tabindex="-1" autocomplete="off">
                </div>
                <div class="sv-contact-grid">
                    <p class="sv-field">
                        <label for="sv-contact-name"><?php esc_html_e('Your name', 'sv-essentials'); ?> <span aria-hidden="true">*</span></label>
                        <input type="text" id="sv-contact-name" name="sv_contact_name" value="<?php echo esc_attr($old['name']); ?>" required maxlength="120" autocomplete="name" placeholder="<?php esc_attr_e('e.g. Ada Lovelace', 'sv-essentials'); ?>">
                    </p>
                    <p class="sv-field">
                        <label for="sv-contact-email"><?php esc_html_e('Email address', 'sv-essentials'); ?> <span aria-hidden="true">*</span></label>
                        <input type="email" id="sv-contact-email" name="sv_contact_email" value="<?php echo esc_attr($old['email']); ?>" required maxlength="190" autocomplete="email" placeholder="<?php esc_attr_e('you@example.com', 'sv-essentials'); ?>">
                    </p>
                </div>
                <p class="sv-field">
                    <label for="sv-contact-topic"><?php esc_html_e('Topic', 'sv-essentials'); ?></label>
                    <select id="sv-contact-topic" name="sv_contact_topic">
                        <?php foreach ($topics as $slug => $label) : ?>
                            <option value="<?php echo esc_attr($slug); ?>" <?php selected($old['topic'], $slug); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <p class="sv-field">
                    <label for="sv-contact-message"><?php esc_html_e('Message', 'sv-essentials'); ?> <span aria-hidden="true">*</span></label>
                    <textarea id="sv-contact-message" name="sv_contact_message" rows="6" required minlength="10" maxlength="4000" placeholder="<?php esc_attr_e('Tell us about your course, enrolment, or career question…', 'sv-essentials'); ?>"><?php echo esc_textarea($old['message']); ?></textarea>
                </p>
                <p class="sv-contact-actions">
                    <button type="submit" class="sv-btn sv-btn-primary"><?php esc_html_e('Send message', 'sv-essentials'); ?></button>
                    <span class="sv-contact-note"><?php esc_html_e('We reply within 1–2 business days.', 'sv-essentials'); ?></span>
                </p>
            </form>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    public static function handle_contact_submit(): void
    {
        $redirect = self::contact_redirect_url();
        $fail = static function (string $error, array $old) use ($redirect): void {
            $token = wp_generate_password(16, false);
            set_transient('sv_contact_flash_' . $token, array_merge($old, ['error' => $error]), 5 * MINUTE_IN_SECONDS);
            wp_safe_redirect(add_query_arg(['sv_contact' => 'error', 'sv_t' => $token], $redirect) . '#sv-contact-form');
            exit;
        };
        $old = [
            'name' => isset($_POST['sv_contact_name']) ? sanitize_text_field(wp_unslash($_POST['sv_contact_name'])) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
            'email' => isset($_POST['sv_contact_email']) ? sanitize_email(wp_unslash($_POST['sv_contact_email'])) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
            'topic' => isset($_POST['sv_contact_topic']) ? sanitize_key(wp_unslash($_POST['sv_contact_topic'])) : 'other', // phpcs:ignore WordPress.Security.NonceVerification.Missing
            'message' => isset($_POST['sv_contact_message']) ? sanitize_textarea_field(wp_unslash($_POST['sv_contact_message'])) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing
        ];
        if (!isset($_POST['sv_contact_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['sv_contact_nonce'])), 'sv_contact_submit')) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $fail(__('Your session expired. Please try sending again.', 'sv-essentials'), $old);
        }
        // Honeypot: bots fill the hidden field; pretend success without storing.
        if (!empty($_POST['sv_hp_website'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            wp_safe_redirect(add_query_arg('sv_contact', 'sent', $redirect) . '#sv-contact-form');
            exit;
        }
        // Rate limit: 5 submissions per IP per hour.
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $ip_hash = hash('sha256', $ip . wp_salt());
        $rl_key = 'sv_contact_rl_' . substr($ip_hash, 0, 32);
        $count = (int) get_transient($rl_key);
        if ($count >= 5) {
            $fail(__('Too many messages sent. Please wait a little while, or email info@skillzversity.com directly.', 'sv-essentials'), $old);
        }
        $topics = self::contact_topics();
        if (!isset($topics[$old['topic']])) {
            $old['topic'] = 'other';
        }
        if (mb_strlen($old['name']) < 2) {
            $fail(__('Please add your name.', 'sv-essentials'), $old);
        }
        if (!is_email($old['email'])) {
            $fail(__('Please enter a valid email address so we can reply.', 'sv-essentials'), $old);
        }
        if (mb_strlen($old['message']) < 10) {
            $fail(__('Please write a little more so we can help (at least 10 characters).', 'sv-essentials'), $old);
        }
        set_transient($rl_key, $count + 1, HOUR_IN_SECONDS);
        self::maybe_create_contact_table();
        global $wpdb;
        $inserted = $wpdb->insert(self::contact_table(), [
            'name' => mb_substr($old['name'], 0, 120),
            'email' => $old['email'],
            'topic' => $old['topic'],
            'message' => mb_substr($old['message'], 0, 4000),
            'ip_hash' => $ip_hash,
            'mail_status' => 'stored',
        ], ['%s', '%s', '%s', '%s', '%s', '%s']);
        if ($inserted === false) {
            $fail(__('Something went wrong saving your message. Please email info@skillzversity.com directly.', 'sv-essentials'), $old);
        }
        $id = (int) $wpdb->insert_id;
        $topic_label = $topics[$old['topic']];
        $subject = sprintf('[Skillzversity Contact] %s — %s', $topic_label, $old['name']);
        $body = "New message from the Skillzversity contact form.\n\n"
            . "Name: {$old['name']}\n"
            . "Email: {$old['email']}\n"
            . "Topic: {$topic_label}\n"
            . "Submitted: " . wp_date('Y-m-d H:i:s') . " (site time)\n"
            . "Reference: #{$id}\n\n"
            . "Message:\n{$old['message']}\n";
        $headers = [
            'Reply-To: ' . $old['name'] . ' <' . $old['email'] . '>',
            'Content-Type: text/plain; charset=UTF-8',
        ];
        $sent = wp_mail('info@skillzversity.com', $subject, $body, $headers);
        $wpdb->update(self::contact_table(), ['mail_status' => $sent ? 'sent' : 'mail-failed'], ['id' => $id], ['%s'], ['%d']);
        wp_safe_redirect(add_query_arg('sv_contact', 'sent', $redirect) . '#sv-contact-form');
        exit;
    }

    public static function handle_contact_delete(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized.', 'sv-essentials'));
        }
        check_admin_referer('sv_contact_delete');
        $id = isset($_POST['sv_contact_id']) ? absint($_POST['sv_contact_id']) : 0;
        if ($id > 0) {
            global $wpdb;
            $wpdb->delete(self::contact_table(), ['id' => $id], ['%d']);
        }
        wp_safe_redirect(admin_url('options-general.php?page=sv-contact-messages&sv_deleted=1'));
        exit;
    }

    public static function render_contact_messages_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized.', 'sv-essentials'));
        }
        global $wpdb;
        $table = self::contact_table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
        $rows = $wpdb->get_results("SELECT id, name, email, topic, message, mail_status, created_at FROM {$table} ORDER BY id DESC LIMIT 50");
        $topics = self::contact_topics();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Contact messages', 'sv-essentials'); ?></h1>
            <p><?php esc_html_e('Latest submissions from the contact form. Each message is also emailed to info@skillzversity.com.', 'sv-essentials'); ?></p>
            <?php if (isset($_GET['sv_deleted'])) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Message deleted.', 'sv-essentials'); ?></p></div>
            <?php endif; ?>
            <?php if (!$rows) : ?>
                <p><?php esc_html_e('No contact messages yet.', 'sv-essentials'); ?></p>
            <?php else : ?>
                <table class="widefat striped">
                    <thead><tr>
                        <th><?php esc_html_e('When', 'sv-essentials'); ?></th>
                        <th><?php esc_html_e('From', 'sv-essentials'); ?></th>
                        <th><?php esc_html_e('Topic', 'sv-essentials'); ?></th>
                        <th><?php esc_html_e('Message', 'sv-essentials'); ?></th>
                        <th><?php esc_html_e('Mail', 'sv-essentials'); ?></th>
                        <th></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($rows as $row) : ?>
                        <tr>
                            <td><?php echo esc_html((string) $row->created_at); ?></td>
                            <td><?php echo esc_html((string) $row->name); ?><br><a href="mailto:<?php echo esc_attr((string) $row->email); ?>"><?php echo esc_html((string) $row->email); ?></a></td>
                            <td><?php echo esc_html($topics[$row->topic] ?? (string) $row->topic); ?></td>
                            <td><?php echo esc_html(wp_trim_words((string) $row->message, 40)); ?></td>
                            <td><?php echo esc_html((string) $row->mail_status); ?></td>
                            <td>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('<?php echo esc_js(__('Delete this message?', 'sv-essentials')); ?>');">
                                    <input type="hidden" name="action" value="sv_contact_delete">
                                    <input type="hidden" name="sv_contact_id" value="<?php echo esc_attr((string) $row->id); ?>">
                                    <?php wp_nonce_field('sv_contact_delete'); ?>
                                    <button type="submit" class="button button-small"><?php esc_html_e('Delete', 'sv-essentials'); ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    /* ---------------- Admin ---------------- */

    public static function admin_menu(): void
    {
        add_options_page(
            __('Skillzversity Essentials', 'sv-essentials'),
            __('SV Essentials', 'sv-essentials'),
            'manage_options',
            'sv-essentials',
            [self::class, 'render_page']
        );
        add_submenu_page(
            'options-general.php',
            __('Contact messages', 'sv-essentials'),
            __('Contact Messages', 'sv-essentials'),
            'manage_options',
            'sv-contact-messages',
            [self::class, 'render_contact_messages_page']
        );
    }

    public static function action_links(array $links): array
    {
        array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=sv-essentials')) . '">' . esc_html__('Settings', 'sv-essentials') . '</a>');
        return $links;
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
            wp_die(esc_html__('Unauthorized.', 'sv-essentials'));
        }
        $s = self::settings();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Skillzversity Essentials', 'sv-essentials'); ?></h1>
            <p><?php esc_html_e('Replaces Classic Editor, Hide Admin Bar, Easy Maintenance, and ultimate-shortcode.', 'sv-essentials'); ?></p>
            <?php if (!empty($s['maintenance'])) : ?>
                <div class="notice notice-warning"><p><strong><?php esc_html_e('Maintenance mode is ON.', 'sv-essentials'); ?></strong> <?php esc_html_e('Logged-out visitors see the maintenance page. You can still browse while signed in as an administrator.', 'sv-essentials'); ?></p></div>
            <?php endif; ?>
            <form method="post" action="options.php">
                <?php settings_fields('sv_essentials'); ?>
                <h2><?php esc_html_e('Editor & interface', 'sv-essentials'); ?></h2>
                <table class="form-table" role="presentation">
                    <?php
                    self::checkbox('classic_editor', __('Classic editor', 'sv-essentials'), __('Disable the block editor for posts, pages, and widgets.', 'sv-essentials'));
                    self::checkbox('hide_admin_bar', __('Hide admin bar for non-admins', 'sv-essentials'), __('Hide the front-end admin bar for everyone except administrators.', 'sv-essentials'));
                    self::checkbox('shortcodes', __('Enable shortcodes', 'sv-essentials'), __('Register the sv_* shortcode pack below.', 'sv-essentials'));
                    ?>
                </table>
                <h2><?php esc_html_e('Maintenance mode', 'sv-essentials'); ?></h2>
                <table class="form-table" role="presentation">
                    <?php
                    self::checkbox('maintenance', __('Enable maintenance mode', 'sv-essentials'), __('Show a 503 maintenance page to logged-out visitors.', 'sv-essentials'));
                    self::checkbox('maintenance_allow_seo', __('Allow search engines', 'sv-essentials'), __('Do not send noindex during maintenance (not recommended for long outages).', 'sv-essentials'));
                    ?>
                    <tr><th scope="row"><label for="sve-heading"><?php esc_html_e('Heading', 'sv-essentials'); ?></label></th><td>
                        <input type="text" id="sve-heading" class="regular-text" name="<?php echo esc_attr(self::OPTION . '[maintenance_heading]'); ?>" value="<?php echo esc_attr((string) $s['maintenance_heading']); ?>"></td></tr>
                    <tr><th scope="row"><label for="sve-message"><?php esc_html_e('Message', 'sv-essentials'); ?></label></th><td>
                        <textarea id="sve-message" rows="4" class="large-text" name="<?php echo esc_attr(self::OPTION . '[maintenance_message]'); ?>"><?php echo esc_textarea((string) $s['maintenance_message']); ?></textarea></td></tr>
                </table>
                <h2><?php esc_html_e('Speed & cleanup', 'sv-essentials'); ?></h2>
                <table class="form-table" role="presentation">
                    <?php
                    self::checkbox('disable_comments', __('Disable comments globally', 'sv-essentials'), __('Close comments/pings everywhere and hide comment UI.', 'sv-essentials'));
                    self::checkbox('disable_emojis', __('Disable emojis', 'sv-essentials'), __('Remove WordPress emoji scripts/styles (native emoji still render).', 'sv-essentials'));
                    ?>
                </table>
                <?php submit_button(); ?>
            </form>

            <h2><?php esc_html_e('Shortcode reference', 'sv-essentials'); ?></h2>
            <table class="widefat striped">
                <thead><tr><th><?php esc_html_e('Shortcode', 'sv-essentials'); ?></th><th><?php esc_html_e('Example', 'sv-essentials'); ?></th></tr></thead>
                <tbody>
                    <tr><td><code>sv_button</code></td><td><code>[sv_button url="/courses" text="Browse courses" style="primary"]</code></td></tr>
                    <tr><td><code>sv_columns / sv_col</code></td><td><code>[sv_columns cols="2"][sv_col]Left[/sv_col][sv_col]Right[/sv_col][/sv_columns]</code></td></tr>
                    <tr><td><code>sv_course_grid</code></td><td><code>[sv_course_grid count="6" category="data"]</code></td></tr>
                    <tr><td><code>sv_testimonial</code></td><td><code>[sv_testimonial name="Ada" role="Data student"]Great course.[/sv_testimonial]</code></td></tr>
                    <tr><td><code>sv_divider</code></td><td><code>[sv_divider]</code> / <code>[sv_divider style="thick"]</code></td></tr>
                    <tr><td><code>sv_alert</code></td><td><code>[sv_alert type="success"]Enrolled![/sv_alert]</code></td></tr>
                    <tr><td><code>sv_contact_form</code></td><td><code>[sv_contact_form]</code></td></tr>
                </tbody>
            </table>
        </div>
        <?php
    }
}

register_activation_hook(__FILE__, [Plugin::class, 'activate']);
Plugin::init();

/** Page-cache purge: clear anonymous page cache on content/settings changes. */
function sv_essentials_purge_page_cache(): void {
    $base = WP_CONTENT_DIR . '/cache/sv-page';
    if (!is_dir($base)) { return; }
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) { $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname()); }
}
add_action('save_post', __NAMESPACE__ . '\\sv_essentials_purge_page_cache');
add_action('deleted_post', __NAMESPACE__ . '\\sv_essentials_purge_page_cache');
add_action('update_option_sv_lms_settings', __NAMESPACE__ . '\\sv_essentials_purge_page_cache');
add_action('update_option_sv_seo_settings', __NAMESPACE__ . '\\sv_essentials_purge_page_cache');
add_action('comment_post', __NAMESPACE__ . '\\sv_essentials_purge_page_cache');
add_action('wp_set_comment_status', __NAMESPACE__ . '\\sv_essentials_purge_page_cache');
add_action('woocommerce_update_product', __NAMESPACE__ . '\\sv_essentials_purge_page_cache');
add_action('switch_theme', __NAMESPACE__ . '\\sv_essentials_purge_page_cache');
add_action('customize_save_after', __NAMESPACE__ . '\\sv_essentials_purge_page_cache');

/** WebP delivery: wrap uploads <img> in <picture> when a .webp sibling exists. */
add_action('template_redirect', function (): void {
    if (is_admin() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST)) { return; }
    ob_start(function (string $html): string {
        if (false === strpos($html, '/wp-content/uploads/')) { return $html; }
        return (string) preg_replace_callback('/<img\b([^>]*?)src="([^"]*\/wp-content\/uploads\/[^"]+?\.(?:jpe?g|png))"([^>]*)>/i', function (array $m): string {
            $src = $m[2];
            $path = ABSPATH . ltrim((string) parse_url($src, PHP_URL_PATH), '/');
            $webp = preg_replace('/\.(?:jpe?g|png)$/i', '.webp', $path);
            if (!$webp || !is_file($webp)) { return $m[0]; }
            $webp_url = preg_replace('/\.(?:jpe?g|png)$/i', '.webp', $src);
            return '<picture><source srcset="' . esc_url($webp_url) . '" type="image/webp">' . $m[0] . '</picture>';
        }, $html);
    });
}, 99);
