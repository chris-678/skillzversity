<?php
/**
 * Plugin Name: SV Community Lite
 * Description: Member directory, public profiles and an activity feed. Replaces the BuddyPress surface (activity + members + profiles).
 * Version: 1.0.0
 * Author: Skillzversity
 * Text Domain: sv-community-lite
 * Requires at least: 6.0
 * Requires PHP: 8.0
 *
 * Notes: notifications-lite is intentionally skipped — the activity feed
 * covers discovery. Profile fields live in usermeta (description=bio,
 * sv_headline, sv_socials JSON, user_url=website, sv_profile_public).
 *
 * Filters:
 *  - sv_community_activity_types (array) type slug => label.
 *  - sv_community_members_per_page (int)
 *
 * Shortcodes: [sv_members], [sv_activity], [sv_activity user_id="123"],
 *             [sv_profile_edit]
 * Profile URL: /member/{username}/
 *
 * @package Skillzversity\Community
 */
declare(strict_types=1);

namespace Skillzversity\Community;

if (!defined('ABSPATH')) {
    exit;
}

const VERSION = '1.0.0';
const OPTION  = 'sv_community_settings';
const CRON    = 'sv_community_cleanup';

final class Plugin {
    public static function boot(): void {
        register_activation_hook(__FILE__, [self::class, 'activate']);
        register_deactivation_hook(__FILE__, [self::class, 'deactivate']);
        add_action('init', [self::class, 'load_textdomain']);
        add_action('init', [self::class, 'register_rewrite']);
        add_filter('query_vars', [self::class, 'query_vars']);
        add_action('template_redirect', [self::class, 'render_profile_page']);
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('admin_menu', [self::class, 'admin_menu']);
        add_action('admin_post_sv_community_import_bp', [self::class, 'handle_import_bp']);
        add_action('admin_post_sv_community_save_profile', [self::class, 'handle_save_profile']);
        add_action('wp_ajax_sv_community_post_update', [self::class, 'ajax_post_update']);
        add_action('wp_ajax_sv_community_load_activity', [self::class, 'ajax_load_activity']);
        add_action('wp_ajax_nopriv_sv_community_load_activity', [self::class, 'ajax_load_activity']);
        add_action('user_register', [self::class, 'on_user_register']);
        // Defensive LMS hooks — harmless if the LMS never fires them.
        add_action('sv_lms_enrolled', [self::class, 'on_enrolled'], 10, 2);
        add_action('sv_lms_course_completed', [self::class, 'on_course_completed'], 10, 2);
        add_action(CRON, [self::class, 'cleanup_activity']);
        add_shortcode('sv_members', [self::class, 'shortcode_members']);
        add_shortcode('sv_activity', [self::class, 'shortcode_activity']);
        add_shortcode('sv_profile_edit', [self::class, 'shortcode_profile_edit']);
    }

    public static function load_textdomain(): void {
        load_plugin_textdomain('sv-community-lite', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }

    public static function defaults(): array {
        return ['enable_directory' => 1, 'enable_activity' => 1, 'activity_retention_days' => 365];
    }

    public static function settings(): array {
        $s = get_option(OPTION, []);
        return wp_parse_args(is_array($s) ? $s : [], self::defaults());
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'sv_activity';
    }

    public static function activate(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $t = self::table();
        dbDelta("CREATE TABLE {$t} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            type VARCHAR(64) NOT NULL DEFAULT 'update',
            content TEXT NOT NULL,
            link VARCHAR(2048) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY user_id (user_id),
            KEY created_at (created_at),
            KEY type (type)
        ) {$charset};");
        if (!get_option(OPTION)) {
            add_option(OPTION, self::defaults());
        }
        self::register_rewrite();
        flush_rewrite_rules();
        if (!wp_next_scheduled(CRON)) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', CRON);
        }
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook(CRON);
        flush_rewrite_rules();
    }

    public static function register_settings(): void {
        register_setting('sv_community_group', OPTION, [
            'type' => 'array',
            'sanitize_callback' => [self::class, 'sanitize_settings'],
            'default' => self::defaults(),
        ]);
    }

    public static function sanitize_settings($input): array {
        $d = self::defaults();
        if (!is_array($input)) {
            return $d;
        }
        return [
            'enable_directory' => !empty($input['enable_directory']) ? 1 : 0,
            'enable_activity' => !empty($input['enable_activity']) ? 1 : 0,
            'activity_retention_days' => max(0, min(3650, absint($input['activity_retention_days'] ?? $d['activity_retention_days']))),
        ];
    }

    public static function activity_types(): array {
        $types = [
            'update' => __('Update', 'sv-community-lite'),
            'joined' => __('Joined', 'sv-community-lite'),
            'enrolled' => __('Enrolled', 'sv-community-lite'),
            'course_completed' => __('Completed a course', 'sv-community-lite'),
        ];
        return apply_filters('sv_community_activity_types', $types);
    }

    public static function register_rewrite(): void {
        add_rewrite_rule('^member/([^/]+)/?$', 'index.php?sv_member=$matches[1]', 'top');
        add_action('template_redirect', [self::class, 'legacy_bp_redirect']);
    }

    /** Redirect legacy BuddyPress profile URLs (/members/{name}/) to /member/{name}/. */
    public static function legacy_bp_redirect(): void {
        $path = isset($_SERVER['REQUEST_URI']) ? (string) wp_parse_url(sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])), PHP_URL_PATH) : '';
        if (preg_match('#/members/([^/]+)/?$#', $path, $m)) {
            wp_safe_redirect(home_url('/member/' . sanitize_title($m[1]) . '/'), 301);
            exit;
        }
    }

    public static function query_vars(array $vars): array {
        $vars[] = 'sv_member';
        return $vars;
    }

    public static function profile_url(\WP_User $user): string {
        return home_url('/member/' . $user->user_nicename . '/');
    }

    public static function is_public(\WP_User $user): bool {
        if (empty($user->roles)) {
            return false;
        }
        $v = get_user_meta($user->ID, 'sv_profile_public', true);
        return $v === '' || $v === '1' || $v === 1;
    }

    /* ---------------- Activity ---------------- */

    public static function add_activity(int $user_id, string $type, string $content, string $link = '', ?string $when = null): int {
        global $wpdb;
        $ok = $wpdb->insert(self::table(), [
            'user_id' => $user_id,
            'type' => sanitize_key($type),
            'content' => wp_kses_post($content),
            'link' => esc_url_raw($link),
            'created_at' => $when ?: current_time('mysql'),
        ], ['%d', '%s', '%s', '%s', '%s']);
        return $ok ? (int) $wpdb->insert_id : 0;
    }

    public static function on_user_register(int $user_id): void {
        $user = get_userdata($user_id);
        if (!$user) {
            return;
        }
        self::add_activity($user_id, 'joined', sprintf(__('%s joined the community.', 'sv-community-lite'), $user->display_name), self::profile_url($user));
    }

    /** @param mixed $course_id */
    public static function on_enrolled($user_id, $course_id = 0): void {
        $uid = absint($user_id);
        if (!$uid) {
            return;
        }
        $title = $course_id ? get_the_title(absint($course_id)) : '';
        $link = $course_id ? (string) get_permalink(absint($course_id)) : '';
        self::add_activity($uid, 'enrolled', $title ? sprintf(__('Enrolled in %s.', 'sv-community-lite'), $title) : __('Enrolled in a course.', 'sv-community-lite'), $link);
    }

    /** @param mixed $course_id */
    public static function on_course_completed($user_id, $course_id = 0): void {
        $uid = absint($user_id);
        if (!$uid) {
            return;
        }
        $title = $course_id ? get_the_title(absint($course_id)) : '';
        $link = $course_id ? (string) get_permalink(absint($course_id)) : '';
        self::add_activity($uid, 'course_completed', $title ? sprintf(__('Completed %s. 🎓', 'sv-community-lite'), $title) : __('Completed a course. 🎓', 'sv-community-lite'), $link);
    }

    public static function cleanup_activity(): void {
        $days = (int) self::settings()['activity_retention_days'];
        if ($days <= 0) {
            return;
        }
        global $wpdb;
        $cutoff = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
        $wpdb->query($wpdb->prepare("DELETE FROM " . self::table() . " WHERE created_at < %s", $cutoff)); // phpcs:ignore
    }

    public static function get_activity(int $user_id = 0, int $limit = 20, int $offset = 0): array {
        global $wpdb;
        $t = self::table();
        if ($user_id) {
            return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t} WHERE user_id=%d ORDER BY created_at DESC LIMIT %d OFFSET %d", $user_id, $limit, $offset)) ?: [];
        }
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$t} ORDER BY created_at DESC LIMIT %d OFFSET %d", $limit, $offset)) ?: [];
    }

    public static function activity_item_html(object $row): string {
        $user = get_userdata((int) $row->user_id);
        if (!$user) {
            return '';
        }
        $types = self::activity_types();
        $label = $types[$row->type] ?? $row->type;
        $when = human_time_diff(strtotime($row->created_at), current_time('timestamp')) . ' ' . __('ago', 'sv-community-lite');
        ob_start();
        ?>
        <article class="sv-activity-item" style="display:flex;gap:10px;padding:10px 0;border-bottom:1px solid #e5e7eb">
            <a href="<?php echo esc_url(self::profile_url($user)); ?>"><?php echo get_avatar($user->ID, 40); ?></a>
            <div>
                <div><a href="<?php echo esc_url(self::profile_url($user)); ?>"><strong><?php echo esc_html($user->display_name); ?></strong></a> <small><?php echo esc_html($label); ?> · <?php echo esc_html($when); ?></small></div>
                <div><?php echo wp_kses_post($row->content); ?><?php if ($row->link) : ?> <a href="<?php echo esc_url($row->link); ?>"><?php esc_html_e('View', 'sv-community-lite'); ?></a><?php endif; ?></div>
            </div>
        </article>
        <?php
        return (string) ob_get_clean();
    }

    public static function post_form_html(): string {
        if (!is_user_logged_in()) {
            return '<p>' . sprintf(wp_kses_post(__('Please <a href="%s">log in</a> to post an update.', 'sv-community-lite')), esc_url(wp_login_url(get_permalink() ?: home_url('/')))) . '</p>';
        }
        $nonce = wp_create_nonce('sv_community_post');
        ob_start();
        ?>
        <form class="sv-activity-form">
            <textarea name="content" rows="3" maxlength="1000" placeholder="<?php esc_attr_e('Share an update…', 'sv-community-lite'); ?>" style="width:100%;box-sizing:border-box" required></textarea>
            <input type="hidden" name="nonce" value="<?php echo esc_attr($nonce); ?>">
            <p><button type="submit"><?php esc_html_e('Post update', 'sv-community-lite'); ?></button> <span class="sv-activity-msg" role="status"></span></p>
        </form>
        <script>
        (function(){var f=document.currentScript.previousElementSibling;if(!f||!f.classList.contains('sv-activity-form')){return;}
        f.addEventListener('submit',function(e){e.preventDefault();var msg=f.querySelector('.sv-activity-msg'),btn=f.querySelector('button');btn.disabled=true;
        var fd=new FormData(f);fd.append('action','sv_community_post_update');
        fetch(<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){msg.textContent=(j&&j.data&&j.data.message)||'';if(j&&j.success&&j.data.html){var list=document.querySelector('.sv-activity-list');if(list){list.insertAdjacentHTML('afterbegin',j.data.html);}f.reset();}}).catch(function(){msg.textContent='Error';}).finally(function(){btn.disabled=false;});});})();
        </script>
        <?php
        return (string) ob_get_clean();
    }

    public static function ajax_post_update(): void {
        check_ajax_referer('sv_community_post', 'nonce');
        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => __('Please log in.', 'sv-community-lite')], 401);
        }
        $s = self::settings();
        if (empty($s['enable_activity'])) {
            wp_send_json_error(['message' => __('Activity is disabled.', 'sv-community-lite')], 403);
        }
        $uid = get_current_user_id();
        $key = 'sv_comm_rl_' . $uid;
        $count = (int) get_transient($key);
        if ($count >= 10) {
            wp_send_json_error(['message' => __('Slow down — try again in a bit.', 'sv-community-lite')], 429);
        }
        set_transient($key, $count + 1, 10 * MINUTE_IN_SECONDS);
        $content = isset($_POST['content']) ? sanitize_textarea_field(wp_unslash($_POST['content'])) : '';
        if (trim($content) === '' || mb_strlen($content) > 1000) {
            wp_send_json_error(['message' => __('Write something (max 1000 characters).', 'sv-community-lite')], 400);
        }
        $id = self::add_activity($uid, 'update', nl2br(esc_html($content)));
        if (!$id) {
            wp_send_json_error(['message' => __('Could not post.', 'sv-community-lite')], 500);
        }
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::table() . " WHERE id=%d", $id));
        wp_send_json_success(['message' => __('Posted!', 'sv-community-lite'), 'html' => $row ? self::activity_item_html($row) : '']);
    }

    public static function ajax_load_activity(): void {
        check_ajax_referer('sv_community_load', 'nonce');
        // Public feed read: no capability check; private profiles are filtered below.
        $user_id = isset($_POST['user_id']) ? absint($_POST['user_id']) : 0;
        $offset = isset($_POST['offset']) ? absint($_POST['offset']) : 0;
        $rows = self::get_activity($user_id, 20, $offset);
        $html = '';
        foreach ($rows as $row) {
            $u = get_userdata((int) $row->user_id);
            if ($u && self::is_public($u)) {
                $html .= self::activity_item_html($row);
            }
        }
        wp_send_json_success(['html' => $html, 'count' => count($rows)]);
    }

    /* ---------------- Shortcodes ---------------- */

    public static function shortcode_activity($atts): string {
        $s = self::settings();
        if (empty($s['enable_activity'])) {
            return '';
        }
        $atts = shortcode_atts(['user_id' => 0, 'limit' => 20], $atts, 'sv_activity');
        $uid = absint($atts['user_id']);
        $rows = self::get_activity($uid, max(1, min(50, absint($atts['limit']))));
        ob_start();
        echo '<div class="sv-activity-wrap">';
        if (!$uid) {
            echo self::post_form_html(); // phpcs:ignore
        }
        echo '<div class="sv-activity-list">';
        $any = false;
        foreach ($rows as $row) {
            $u = get_userdata((int) $row->user_id);
            if ($u && self::is_public($u)) {
                echo self::activity_item_html($row); // phpcs:ignore
                $any = true;
            }
        }
        if (!$any) {
            echo '<p>' . esc_html__('No activity yet.', 'sv-community-lite') . '</p>';
        }
        echo '</div></div>';
        return (string) ob_get_clean();
    }

    public static function shortcode_members($atts): string {
        $s = self::settings();
        if (empty($s['enable_directory'])) {
            return '';
        }
        $atts = shortcode_atts(['per_page' => 24], $atts, 'sv_members');
        $per = (int) apply_filters('sv_community_members_per_page', absint($atts['per_page']));
        $search = isset($_GET['sv_member_search']) ? sanitize_text_field(wp_unslash($_GET['sv_member_search'])) : ''; // phpcs:ignore
        $paged = isset($_GET['sv_member_page']) ? max(1, absint($_GET['sv_member_page'])) : 1; // phpcs:ignore
        $query = new \WP_User_Query([
            'number' => $per,
            'paged' => $paged,
            'search' => $search !== '' ? '*' . $search . '*' : '',
            'search_columns' => ['user_login', 'display_name', 'user_nicename'],
            'orderby' => 'display_name',
            'order' => 'ASC',
            'meta_query' => [ // phpcs:ignore
                'relation' => 'OR',
                ['key' => 'sv_profile_public', 'compare' => 'NOT EXISTS'],
                ['key' => 'sv_profile_public', 'value' => '1'],
            ],
        ]);
        $users = $query->get_results();
        $total = (int) $query->get_total();
        ob_start();
        ?>
        <div class="sv-members-wrap">
            <form method="get" style="margin-bottom:16px">
                <input type="search" name="sv_member_search" value="<?php echo esc_attr($search); ?>" placeholder="<?php esc_attr_e('Search members', 'sv-community-lite'); ?>">
                <button type="submit"><?php esc_html_e('Search', 'sv-community-lite'); ?></button>
            </form>
            <div class="sv-members-grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:16px">
            <?php foreach ($users as $user) :
                $headline = (string) get_user_meta($user->ID, 'sv_headline', true);
                ?>
                <div class="sv-member-card" style="border:1px solid #e5e7eb;border-radius:10px;padding:16px;text-align:center">
                    <a href="<?php echo esc_url(self::profile_url($user)); ?>"><?php echo get_avatar($user->ID, 80); ?></a>
                    <h3 style="margin:8px 0 4px"><a href="<?php echo esc_url(self::profile_url($user)); ?>"><?php echo esc_html($user->display_name); ?></a></h3>
                    <?php if ($headline !== '') : ?><p style="margin:0;font-size:13px"><?php echo esc_html($headline); ?></p><?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
            <?php if (!$users) : ?><p><?php esc_html_e('No members found.', 'sv-community-lite'); ?></p><?php endif; ?>
            <?php
            $pages = (int) ceil($total / max(1, $per));
            if ($pages > 1) {
                echo '<nav style="margin-top:16px">' . wp_kses_post(paginate_links(['base' => add_query_arg(['sv_member_page' => '%#%', 'sv_member_search' => $search]), 'format' => '', 'current' => $paged, 'total' => $pages])) . '</nav>';
            }
            ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    public static function shortcode_profile_edit(): string {
        if (!is_user_logged_in()) {
            return '<p>' . sprintf(wp_kses_post(__('Please <a href="%s">log in</a> to edit your profile.', 'sv-community-lite')), esc_url(wp_login_url(get_permalink() ?: home_url('/')))) . '</p>';
        }
        $user = wp_get_current_user();
        $socials = json_decode((string) get_user_meta($user->ID, 'sv_socials', true), true);
        $socials = is_array($socials) ? $socials : [];
        $public = self::is_public($user);
        ob_start();
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="sv-profile-edit">
            <input type="hidden" name="action" value="sv_community_save_profile">
            <?php wp_nonce_field('sv_community_save_profile'); ?>
            <p><label><?php esc_html_e('Display name', 'sv-community-lite'); ?><br><input type="text" name="display_name" value="<?php echo esc_attr($user->display_name); ?>" required></label></p>
            <p><label><?php esc_html_e('Headline', 'sv-community-lite'); ?><br><input type="text" name="headline" maxlength="120" value="<?php echo esc_attr((string) get_user_meta($user->ID, 'sv_headline', true)); ?>"></label></p>
            <p><label><?php esc_html_e('Bio', 'sv-community-lite'); ?><br><textarea name="bio" rows="4"><?php echo esc_textarea((string) get_user_meta($user->ID, 'description', true)); ?></textarea></label></p>
            <p><label><?php esc_html_e('Website', 'sv-community-lite'); ?><br><input type="url" name="website" value="<?php echo esc_attr($user->user_url); ?>"></label></p>
            <p><label>X / Twitter<br><input type="url" name="social_x" value="<?php echo esc_attr($socials['x'] ?? ''); ?>"></label></p>
            <p><label>LinkedIn<br><input type="url" name="social_linkedin" value="<?php echo esc_attr($socials['linkedin'] ?? ''); ?>"></label></p>
            <p><label>YouTube<br><input type="url" name="social_youtube" value="<?php echo esc_attr($socials['youtube'] ?? ''); ?>"></label></p>
            <p><label><input type="checkbox" name="profile_public" value="1" <?php checked($public); ?>> <?php esc_html_e('Public profile (listed in directory)', 'sv-community-lite'); ?></label></p>
            <p><button type="submit"><?php esc_html_e('Save profile', 'sv-community-lite'); ?></button></p>
        </form>
        <?php
        return (string) ob_get_clean();
    }

    public static function handle_save_profile(): void {
        if (!is_user_logged_in()) {
            wp_die(esc_html__('Unauthorized', 'sv-community-lite'));
        }
        check_admin_referer('sv_community_save_profile');
        $uid = get_current_user_id();
        $display = isset($_POST['display_name']) ? sanitize_text_field(wp_unslash($_POST['display_name'])) : '';
        if ($display !== '') {
            wp_update_user(['ID' => $uid, 'display_name' => $display]);
        }
        update_user_meta($uid, 'sv_headline', isset($_POST['headline']) ? sanitize_text_field(wp_unslash($_POST['headline'])) : '');
        update_user_meta($uid, 'description', isset($_POST['bio']) ? sanitize_textarea_field(wp_unslash($_POST['bio'])) : '');
        $website = isset($_POST['website']) ? esc_url_raw(wp_unslash($_POST['website'])) : '';
        wp_update_user(['ID' => $uid, 'user_url' => $website]);
        $socials = [];
        foreach (['x' => 'social_x', 'linkedin' => 'social_linkedin', 'youtube' => 'social_youtube'] as $k => $field) {
            $v = isset($_POST[$field]) ? esc_url_raw(wp_unslash($_POST[$field])) : ''; // phpcs:ignore
            if ($v !== '') {
                $socials[$k] = $v;
            }
        }
        update_user_meta($uid, 'sv_socials', wp_json_encode($socials));
        update_user_meta($uid, 'sv_profile_public', !empty($_POST['profile_public']) ? '1' : '0'); // phpcs:ignore
        $back = wp_get_referer() ?: home_url('/');
        wp_safe_redirect(add_query_arg('sv_saved', '1', $back));
        exit;
    }

    /* ---------------- Profile page ---------------- */

    public static function enrolled_count(int $user_id): ?int {
        global $wpdb;
        $t = $wpdb->prefix . 'sv_enrollments';
        $exists = (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) === $t;
        if (!$exists) {
            return null;
        }
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE user_id=%d", $user_id)); // phpcs:ignore
    }

    public static function render_profile_page(): void {
        $nicename = get_query_var('sv_member');
        if (!$nicename) {
            return;
        }
        $user = get_user_by('slug', sanitize_title($nicename));
        if (!$user || !self::is_public($user)) {
            global $wp_query;
            $wp_query->set_404();
            status_header(404);
            nocache_headers();
            echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . esc_html__('Member not found', 'sv-community-lite') . '</title></head><body style="font-family:sans-serif;max-width:560px;margin:60px auto"><h1>' . esc_html__('Member not found', 'sv-community-lite') . '</h1><p><a href="' . esc_url(home_url('/')) . '">' . esc_html__('Back to site', 'sv-community-lite') . '</a></p></body></html>';
            exit;
        }
        $headline = (string) get_user_meta($user->ID, 'sv_headline', true);
        $bio = (string) get_user_meta($user->ID, 'description', true);
        $socials = json_decode((string) get_user_meta($user->ID, 'sv_socials', true), true);
        $socials = is_array($socials) ? $socials : [];
        $enrolled = self::enrolled_count($user->ID);
        $is_own = get_current_user_id() === $user->ID;
        status_header(200);
        nocache_headers();
        get_header();
        ?>
        <main style="max-width:800px;margin:0 auto;padding:24px 16px">
            <div style="display:flex;gap:16px;align-items:center">
                <?php echo get_avatar($user->ID, 96); ?>
                <div>
                    <h1 style="margin:0"><?php echo esc_html($user->display_name); ?></h1>
                    <?php if ($headline !== '') : ?><p style="margin:4px 0"><?php echo esc_html($headline); ?></p><?php endif; ?>
                    <?php if ($user->user_url) : ?><p><a href="<?php echo esc_url($user->user_url); ?>" rel="noopener" target="_blank"><?php echo esc_html($user->user_url); ?></a></p><?php endif; ?>
                    <?php foreach ($socials as $label => $url) : ?><a href="<?php echo esc_url($url); ?>" rel="noopener" target="_blank"><?php echo esc_html(ucfirst((string) $label)); ?></a> <?php endforeach; ?>
                </div>
            </div>
            <?php if ($bio !== '') : ?><div style="margin-top:16px"><?php echo wpautop(esc_html($bio)); ?></div><?php endif; ?>
            <?php if ($enrolled !== null) : ?><p><strong><?php echo esc_html(sprintf(__('Enrolled in %d course(s)', 'sv-community-lite'), $enrolled)); ?></strong></p><?php endif; ?>
            <?php if ($is_own) : ?><p><a href="<?php echo esc_url(admin_url('profile.php')); ?>"><?php esc_html_e('Edit profile (or use [sv_profile_edit])', 'sv-community-lite'); ?></a></p><?php endif; ?>
            <h2><?php esc_html_e('Recent activity', 'sv-community-lite'); ?></h2>
            <?php
            $rows = self::get_activity($user->ID, 20);
            if (!$rows) {
                echo '<p>' . esc_html__('No activity yet.', 'sv-community-lite') . '</p>';
            }
            foreach ($rows as $row) {
                echo self::activity_item_html($row); // phpcs:ignore
            }
            ?>
        </main>
        <?php
        get_footer();
        exit;
    }

    /* ---------------- Admin ---------------- */

    public static function admin_menu(): void {
        add_menu_page(__('Community', 'sv-community-lite'), __('Community', 'sv-community-lite'), 'manage_options', 'sv-community', [self::class, 'render_settings'], 'dashicons-groups', 29);
    }

    public static function bp_exists(): bool {
        global $wpdb;
        $t = $wpdb->prefix . 'bp_activity';
        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) === $t;
    }

    public static function render_settings(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'sv-community-lite'));
        }
        $s = self::settings();
        global $wpdb;
        $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM " . self::table()); // phpcs:ignore
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Community Lite', 'sv-community-lite'); ?></h1>
            <?php if (isset($_GET['sv_msg'])) : ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['sv_msg']))); ?></p></div><?php endif; // phpcs:ignore ?>
            <p><?php echo esc_html(sprintf(__('%d activity rows. Directory: [sv_members] · Feed: [sv_activity] · Edit profile: [sv_profile_edit] · Profiles: /member/{username}/', 'sv-community-lite'), $count)); ?></p>
            <form method="post" action="options.php">
                <?php settings_fields('sv_community_group'); ?>
                <table class="form-table">
                    <tr><th scope="row"><?php esc_html_e('Directory', 'sv-community-lite'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(OPTION); ?>[enable_directory]" value="1" <?php checked(!empty($s['enable_directory'])); ?>> <?php esc_html_e('Enable member directory', 'sv-community-lite'); ?></label></td></tr>
                    <tr><th scope="row"><?php esc_html_e('Activity feed', 'sv-community-lite'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(OPTION); ?>[enable_activity]" value="1" <?php checked(!empty($s['enable_activity'])); ?>> <?php esc_html_e('Enable activity feed and posting', 'sv-community-lite'); ?></label></td></tr>
                    <tr><th scope="row"><label for="sv-comm-ret"><?php esc_html_e('Activity retention (days)', 'sv-community-lite'); ?></label></th><td><input id="sv-comm-ret" type="number" min="0" max="3650" name="<?php echo esc_attr(OPTION); ?>[activity_retention_days]" value="<?php echo esc_attr((string) $s['activity_retention_days']); ?>"><p class="description"><?php esc_html_e('0 = keep forever. Daily cleanup cron.', 'sv-community-lite'); ?></p></td></tr>
                </table>
                <?php submit_button(); ?>
            </form>
            <hr>
            <h2><?php esc_html_e('Import BuddyPress activity', 'sv-community-lite'); ?></h2>
            <?php if (self::bp_exists()) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="sv_community_import_bp"><?php wp_nonce_field('sv_community_import_bp'); ?>
                    <button class="button button-primary"><?php esc_html_e('Import BuddyPress activity', 'sv-community-lite'); ?></button>
                    <p class="description"><?php esc_html_e('Copies bp_activity rows (dedupe by user+type+content+date). Safe to run twice.', 'sv-community-lite'); ?></p>
                </form>
            <?php else : ?><p><?php esc_html_e('BuddyPress activity table not found.', 'sv-community-lite'); ?></p><?php endif; ?>
        </div>
        <?php
    }

    public static function handle_import_bp(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'sv-community-lite'));
        }
        check_admin_referer('sv_community_import_bp');
        $msg = self::import_bp();
        wp_safe_redirect(admin_url('admin.php?page=sv-community&sv_msg=' . rawurlencode($msg)));
        exit;
    }

    public static function import_bp(): string {
        if (!self::bp_exists()) {
            return __('BuddyPress activity table not found.', 'sv-community-lite');
        }
        global $wpdb;
        $bp = $wpdb->prefix . 'bp_activity';
        $rows = $wpdb->get_results("SELECT user_id, type, content, date_recorded FROM {$bp} WHERE user_id > 0 ORDER BY date_recorded ASC"); // phpcs:ignore
        $added = 0;
        $skipped = 0;
        $t = self::table();
        foreach ($rows as $r) {
            $type = $r->type === 'activity_update' ? 'update' : sanitize_key((string) $r->type);
            $content = wp_kses_post((string) $r->content);
            if (trim(wp_strip_all_tags($content)) === '') {
                $content = esc_html(ucfirst(str_replace('_', ' ', $type)));
            }
            $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$t} WHERE user_id=%d AND type=%s AND content=%s AND created_at=%s LIMIT 1", (int) $r->user_id, $type, $content, (string) $r->date_recorded));
            if ($exists) {
                $skipped++;
                continue;
            }
            if (self::add_activity((int) $r->user_id, $type, $content, '', (string) $r->date_recorded)) {
                $added++;
            } else {
                $skipped++;
            }
        }
        return sprintf(__('BuddyPress import: %d added, %d skipped.', 'sv-community-lite'), $added, $skipped);
    }
}

Plugin::boot();
