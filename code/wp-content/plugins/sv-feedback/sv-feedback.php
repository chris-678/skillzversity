<?php
/**
 * Plugin Name: SV Feedback
 * Description: Lightweight floating feedback widget with admin inbox. Replaces UserFeedback Lite.
 * Version: 1.0.0
 * Author: Skillzversity
 * Text Domain: sv-feedback
 * Requires at least: 6.0
 * Requires PHP: 8.0
 *
 * Filters:
 *  - sv_feedback_categories (array)  Category slugs => labels.
 *  - sv_feedback_rate_limit (int)    Max submissions per IP per hour.
 *  - sv_feedback_notify_email (string) Recipient for new-feedback mail.
 *
 * @package Skillzversity\Feedback
 */
declare(strict_types=1);

namespace Skillzversity\Feedback;

if (!defined('ABSPATH')) {
    exit;
}

const VERSION = '1.0.0';
const OPTION  = 'sv_feedback_settings';
const NONCE   = 'sv_feedback_nonce';

final class Plugin {
    public static function boot(): void {
        register_activation_hook(__FILE__, [self::class, 'activate']);
        add_action('init', [self::class, 'load_textdomain']);
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('admin_menu', [self::class, 'admin_menu']);
        add_action('admin_post_sv_feedback_action', [self::class, 'handle_admin_action']);
        add_action('wp_ajax_sv_feedback_submit', [self::class, 'ajax_submit']);
        add_action('wp_ajax_nopriv_sv_feedback_submit', [self::class, 'ajax_submit']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueue']);
        add_action('wp_footer', [self::class, 'render_widget']);
        add_shortcode('sv_feedback_form', [self::class, 'shortcode']);
    }

    public static function load_textdomain(): void {
        load_plugin_textdomain('sv-feedback', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }

    public static function defaults(): array {
        return [
            'enabled'      => 1,
            'button_label' => __('Feedback', 'sv-feedback'),
            'categories'   => "Bug\nIdea\nPraise\nOther",
            'notify_admin' => 1,
        ];
    }

    public static function settings(): array {
        $s = get_option(OPTION, []);
        return wp_parse_args(is_array($s) ? $s : [], self::defaults());
    }

    public static function categories(): array {
        $s = self::settings();
        $lines = array_filter(array_map('trim', explode("\n", (string) $s['categories'])));
        if (!$lines) {
            $lines = ['Bug', 'Idea', 'Praise', 'Other'];
        }
        $out = [];
        foreach ($lines as $label) {
            $out[sanitize_title($label)] = $label;
        }
        /** Filter documented in plugin header. */
        return apply_filters('sv_feedback_categories', $out);
    }

    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'sv_feedback';
    }

    public static function activate(): void {
        global $wpdb;
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            rating TINYINT UNSIGNED NOT NULL DEFAULT 0,
            category VARCHAR(64) NOT NULL DEFAULT 'other',
            message TEXT NOT NULL,
            email VARCHAR(190) NOT NULL DEFAULT '',
            url VARCHAR(2048) NOT NULL DEFAULT '',
            user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'new',
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY status (status),
            KEY created_at (created_at)
        ) {$charset};";
        dbDelta($sql);
        if (!get_option(OPTION)) {
            add_option(OPTION, self::defaults());
        }
    }

    public static function register_settings(): void {
        register_setting('sv_feedback_group', OPTION, [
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
            'enabled'      => !empty($input['enabled']) ? 1 : 0,
            'button_label' => sanitize_text_field($input['button_label'] ?? $d['button_label']),
            'categories'   => sanitize_textarea_field($input['categories'] ?? $d['categories']),
            'notify_admin' => !empty($input['notify_admin']) ? 1 : 0,
        ];
    }

    public static function admin_menu(): void {
        add_menu_page(
            __('Feedback', 'sv-feedback'),
            __('Feedback', 'sv-feedback'),
            'manage_options',
            'sv-feedback',
            [self::class, 'render_inbox'],
            'dashicons-format-chat',
            26
        );
        add_submenu_page(
            'sv-feedback',
            __('Settings', 'sv-feedback'),
            __('Settings', 'sv-feedback'),
            'manage_options',
            'sv-feedback-settings',
            [self::class, 'render_settings']
        );
    }

    /* ---------------- Frontend ---------------- */

    public static function enqueue(): void {
        $s = self::settings();
        if (empty($s['enabled']) || is_admin()) {
            return;
        }
        wp_register_style('sv-feedback', false, [], VERSION);
        wp_enqueue_style('sv-feedback');
        wp_add_inline_style('sv-feedback', self::css());

        wp_register_script('sv-feedback', false, [], VERSION, true);
        wp_enqueue_script('sv-feedback');
        wp_localize_script('sv-feedback', 'SVFeedback', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce(NONCE),
            'i18n'    => [
                'sending' => __('Sending…', 'sv-feedback'),
                'thanks'  => __('Thank you — your feedback was received.', 'sv-feedback'),
                'error'   => __('Something went wrong. Please try again.', 'sv-feedback'),
                'close'   => __('Close', 'sv-feedback'),
            ],
        ]);
        wp_add_inline_script('sv-feedback', self::js());
    }

    private static function css(): string {
        return <<<'CSS'
.sv-fb-btn{position:fixed;right:18px;bottom:18px;z-index:9998;background:#111827;color:#fff;border:0;border-radius:999px;padding:10px 16px;cursor:pointer;box-shadow:0 4px 16px rgba(0,0,0,.25);font-size:14px}
.sv-fb-modal{position:fixed;inset:0;z-index:9999;display:none;align-items:center;justify-content:center;background:rgba(0,0,0,.5)}
.sv-fb-modal.open{display:flex}
.sv-fb-card{background:#fff;color:#111827;max-width:440px;width:92%;border-radius:12px;padding:20px;box-shadow:0 10px 40px rgba(0,0,0,.3)}
.sv-fb-card h2{margin:0 0 12px;font-size:18px}
.sv-fb-field{margin-bottom:12px}
.sv-fb-field label{display:block;font-size:13px;margin-bottom:4px}
.sv-fb-field input,.sv-fb-field select,.sv-fb-field textarea{width:100%;box-sizing:border-box;padding:8px;border:1px solid #d1d5db;border-radius:8px}
.sv-fb-stars{display:flex;gap:6px;flex-direction:row-reverse;justify-content:flex-end}
.sv-fb-stars input{display:none}
.sv-fb-stars label{font-size:24px;cursor:pointer;color:#d1d5db}
.sv-fb-stars input:checked~label,.sv-fb-stars label:hover,.sv-fb-stars label:hover~label{color:#f59e0b}
.sv-fb-actions{display:flex;gap:8px;justify-content:flex-end;margin-top:12px}
.sv-fb-actions button{padding:8px 14px;border-radius:8px;border:1px solid #d1d5db;cursor:pointer}
.sv-fb-submit{background:#111827;color:#fff;border-color:#111827}
.sv-fb-msg{font-size:13px;margin-top:8px}
.sv-fb-inline{max-width:520px}
.sv-fb-hp{position:absolute;left:-9999px;top:-9999px}
CSS;
    }

    private static function js(): string {
        return <<<'JS'
(function(){
  function open(){var m=document.getElementById('sv-fb-modal');if(m){m.classList.add('open');}}
  function close(){var m=document.getElementById('sv-fb-modal');if(m){m.classList.remove('open');}}
  document.addEventListener('click',function(e){
    if(e.target.closest('[data-sv-fb-open]')){e.preventDefault();open();}
    if(e.target.closest('[data-sv-fb-close]')){e.preventDefault();close();}
    if(e.target.id==='sv-fb-modal'){close();}
  });
  document.addEventListener('submit',function(e){
    var form=e.target.closest('.sv-fb-form'); if(!form){return;}
    e.preventDefault();
    var btn=form.querySelector('.sv-fb-submit'), msg=form.querySelector('.sv-fb-msg');
    if(btn){btn.disabled=true;btn.textContent=SVFeedback.i18n.sending;}
    var fd=new FormData(form);
    fd.append('action','sv_feedback_submit'); fd.append('nonce',SVFeedback.nonce); fd.append('url',window.location.href);
    fetch(SVFeedback.ajaxUrl,{method:'POST',body:fd,credentials:'same-origin'})
      .then(function(r){return r.json();})
      .then(function(j){
        if(msg){msg.textContent=j&&j.success?SVFeedback.i18n.thanks:((j&&j.data&&j.data.message)||SVFeedback.i18n.error);}
        if(j&&j.success){form.reset(); setTimeout(close,1200);}
      })
      .catch(function(){ if(msg){msg.textContent=SVFeedback.i18n.error;} })
      .finally(function(){ if(btn){btn.disabled=false;btn.textContent=btn.dataset.label||'Send';} });
  });
})();
JS;
    }

    public static function form_html(bool $inline = false): string {
        $user = wp_get_current_user();
        $email = ($user && $user->ID) ? $user->user_email : '';
        $cats = self::categories();
        ob_start();
        ?>
        <form class="sv-fb-form<?php echo $inline ? ' sv-fb-inline' : ''; ?>" novalidate>
            <div class="sv-fb-field">
                <label><?php esc_html_e('Rating', 'sv-feedback'); ?></label>
                <div class="sv-fb-stars" role="radiogroup" aria-label="<?php esc_attr_e('Rating', 'sv-feedback'); ?>">
                    <?php for ($i = 5; $i >= 1; $i--) : ?>
                        <input type="radio" id="sv-fb-r<?php echo esc_attr((string) $i); ?>-<?php echo $inline ? 'i' : 'm'; ?>" name="rating" value="<?php echo esc_attr((string) $i); ?>" <?php checked($i, 5); ?>>
                        <label for="sv-fb-r<?php echo esc_attr((string) $i); ?>-<?php echo $inline ? 'i' : 'm'; ?>" title="<?php echo esc_attr(sprintf(__('%d stars', 'sv-feedback'), $i)); ?>">★</label>
                    <?php endfor; ?>
                </div>
            </div>
            <div class="sv-fb-field">
                <label for="sv-fb-cat-<?php echo $inline ? 'i' : 'm'; ?>"><?php esc_html_e('Category', 'sv-feedback'); ?></label>
                <select id="sv-fb-cat-<?php echo $inline ? 'i' : 'm'; ?>" name="category" required>
                    <?php foreach ($cats as $slug => $label) : ?>
                        <option value="<?php echo esc_attr($slug); ?>"><?php echo esc_html($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="sv-fb-field">
                <label for="sv-fb-msg-<?php echo $inline ? 'i' : 'm'; ?>"><?php esc_html_e('Message', 'sv-feedback'); ?></label>
                <textarea id="sv-fb-msg-<?php echo $inline ? 'i' : 'm'; ?>" name="message" rows="4" required maxlength="4000"></textarea>
            </div>
            <div class="sv-fb-field">
                <label for="sv-fb-email-<?php echo $inline ? 'i' : 'm'; ?>"><?php esc_html_e('Email (optional)', 'sv-feedback'); ?></label>
                <input type="email" id="sv-fb-email-<?php echo $inline ? 'i' : 'm'; ?>" name="email" value="<?php echo esc_attr($email); ?>">
            </div>
            <div class="sv-fb-hp" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
            <div class="sv-fb-actions">
                <?php if (!$inline) : ?><button type="button" data-sv-fb-close><?php esc_html_e('Cancel', 'sv-feedback'); ?></button><?php endif; ?>
                <button type="submit" class="sv-fb-submit" data-label="<?php esc_attr_e('Send', 'sv-feedback'); ?>"><?php esc_html_e('Send', 'sv-feedback'); ?></button>
            </div>
            <p class="sv-fb-msg" role="status" aria-live="polite"></p>
        </form>
        <?php
        return (string) ob_get_clean();
    }

    public static function render_widget(): void {
        $s = self::settings();
        if (empty($s['enabled']) || is_admin()) {
            return;
        }
        ?>
        <?php if (apply_filters('sv_feedback_show_floating', true)) : ?><button type="button" class="sv-fb-btn" data-sv-fb-open><?php echo esc_html($s['button_label']); ?></button><?php endif; ?>
        <div class="sv-fb-modal" id="sv-fb-modal" role="dialog" aria-modal="true" aria-labelledby="sv-fb-title">
            <div class="sv-fb-card">
                <h2 id="sv-fb-title"><?php esc_html_e('Share your feedback', 'sv-feedback'); ?></h2>
                <?php echo self::form_html(false); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in form_html ?>
            </div>
        </div>
        <?php
    }

    public static function shortcode($atts): string {
        $s = self::settings();
        if (empty($s['enabled'])) {
            return '';
        }
        // Ensure assets exist even if shortcode renders before enqueue in some themes.
        if (!wp_style_is('sv-feedback', 'enqueued')) {
            self::enqueue();
        }
        return '<div class="sv-fb-inline-wrap"><h3>' . esc_html__('Share your feedback', 'sv-feedback') . '</h3>' . self::form_html(true) . '</div>';
    }

    public static function ajax_submit(): void {
        check_ajax_referer(NONCE, 'nonce');
        // Public form: no capability check by design; honeypot + rate limit + validation apply.

        if (!empty($_POST['website'])) { // honeypot
            wp_send_json_success(['message' => __('Thank you', 'sv-feedback')]);
        }

        $limit = (int) apply_filters('sv_feedback_rate_limit', 5);
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
        $key = 'sv_fb_rl_' . md5($ip);
        $count = (int) get_transient($key);
        if ($count >= $limit) {
            wp_send_json_error(['message' => __('Too many submissions. Please try again later.', 'sv-feedback')], 429);
        }
        set_transient($key, $count + 1, HOUR_IN_SECONDS);

        $rating = isset($_POST['rating']) ? absint($_POST['rating']) : 0;
        if ($rating < 1 || $rating > 5) {
            $rating = 5;
        }
        $cats = self::categories();
        $category = isset($_POST['category']) ? sanitize_key(wp_unslash($_POST['category'])) : 'other';
        if (!isset($cats[$category])) {
            $category = array_key_first($cats) ?: 'other';
        }
        $message = isset($_POST['message']) ? sanitize_textarea_field(wp_unslash($_POST['message'])) : '';
        if (trim($message) === '' || mb_strlen($message) > 4000) {
            wp_send_json_error(['message' => __('Please enter a message (max 4000 characters).', 'sv-feedback')], 400);
        }
        $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
        $url = isset($_POST['url']) ? esc_url_raw(wp_unslash($_POST['url'])) : '';

        global $wpdb;
        $ok = $wpdb->insert(self::table(), [
            'rating' => $rating,
            'category' => $category,
            'message' => $message,
            'email' => $email,
            'url' => $url,
            'user_id' => get_current_user_id(),
            'status' => 'new',
            'created_at' => current_time('mysql'),
        ], ['%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s']);

        if (!$ok) {
            wp_send_json_error(['message' => __('Could not save feedback.', 'sv-feedback')], 500);
        }

        $s = self::settings();
        if (!empty($s['notify_admin'])) {
            $to = apply_filters('sv_feedback_notify_email', get_option('admin_email'));
            $subject = sprintf(__('[%s] New feedback (%s)', 'sv-feedback'), get_bloginfo('name'), $cats[$category]);
            $body = sprintf(
                "Rating: %d/5\nCategory: %s\nEmail: %s\nURL: %s\n\n%s\n\n%s",
                $rating,
                $cats[$category],
                $email ?: '—',
                $url,
                $message,
                admin_url('admin.php?page=sv-feedback')
            );
            wp_mail($to, $subject, $body);
        }

        wp_send_json_success(['message' => __('Thank you', 'sv-feedback')]);
    }

    /* ---------------- Admin ---------------- */

    public static function render_inbox(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'sv-feedback'));
        }
        global $wpdb;
        $table = self::table();
        $status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : ''; // phpcs:ignore
        if (!in_array($status, ['', 'new', 'read', 'archived'], true)) {
            $status = '';
        }
        $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1; // phpcs:ignore
        $per = 20;
        $offset = ($paged - 1) * $per;
        $where = $status ? $wpdb->prepare('WHERE status=%s', $status) : '';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} {$where}");
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} {$where} ORDER BY created_at DESC LIMIT %d OFFSET %d", $per, $offset));
        // phpcs:enable
        $counts = [];
        foreach (['new', 'read', 'archived'] as $st) {
            $counts[$st] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE status=%s", $st));
        }
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Feedback Inbox', 'sv-feedback'); ?></h1>
            <?php if (isset($_GET['updated'])) : ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e('Updated.', 'sv-feedback'); ?></p></div><?php endif; ?>
            <ul class="subsubsub">
                <li><a href="<?php echo esc_url(admin_url('admin.php?page=sv-feedback')); ?>" class="<?php echo $status === '' ? 'current' : ''; ?>"><?php esc_html_e('All', 'sv-feedback'); ?> (<?php echo esc_html((string) array_sum($counts)); ?>)</a> |</li>
                <?php foreach ($counts as $st => $n) : ?>
                    <li><a href="<?php echo esc_url(add_query_arg(['page' => 'sv-feedback', 'status' => $st], admin_url('admin.php'))); ?>" class="<?php echo $status === $st ? 'current' : ''; ?>"><?php echo esc_html(ucfirst($st)); ?> (<?php echo esc_html((string) $n); ?>)</a> |</li>
                <?php endforeach; ?>
            </ul>
            <table class="widefat striped">
                <thead><tr><th><?php esc_html_e('Date', 'sv-feedback'); ?></th><th><?php esc_html_e('Rating', 'sv-feedback'); ?></th><th><?php esc_html_e('Category', 'sv-feedback'); ?></th><th><?php esc_html_e('Message', 'sv-feedback'); ?></th><th><?php esc_html_e('From', 'sv-feedback'); ?></th><th><?php esc_html_e('Status', 'sv-feedback'); ?></th><th><?php esc_html_e('Actions', 'sv-feedback'); ?></th></tr></thead>
                <tbody>
                <?php if (!$rows) : ?><tr><td colspan="7"><?php esc_html_e('No feedback yet.', 'sv-feedback'); ?></td></tr><?php endif; ?>
                <?php foreach ($rows as $r) : ?>
                    <tr>
                        <td><?php echo esc_html($r->created_at); ?></td>
                        <td><?php echo esc_html(str_repeat('★', (int) $r->rating) . str_repeat('☆', 5 - (int) $r->rating)); ?></td>
                        <td><?php echo esc_html($r->category); ?></td>
                        <td><?php echo nl2br(esc_html($r->message)); ?><?php if ($r->url) : ?><br><small><a href="<?php echo esc_url($r->url); ?>" target="_blank" rel="noopener"><?php echo esc_html($r->url); ?></a></small><?php endif; ?></td>
                        <td><?php echo esc_html($r->email ?: '—'); ?><?php if ($r->user_id) : ?><br><small>#<?php echo esc_html((string) $r->user_id); ?></small><?php endif; ?></td>
                        <td><?php echo esc_html($r->status); ?></td>
                        <td>
                            <?php foreach (['read' => __('Mark read', 'sv-feedback'), 'archived' => __('Archive', 'sv-feedback'), 'delete' => __('Delete', 'sv-feedback')] as $act => $label) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline">
                                    <input type="hidden" name="action" value="sv_feedback_action">
                                    <input type="hidden" name="id" value="<?php echo esc_attr((string) $r->id); ?>">
                                    <input type="hidden" name="do" value="<?php echo esc_attr($act); ?>">
                                    <?php wp_nonce_field('sv_feedback_action_' . $r->id); ?>
                                    <button class="button button-small" <?php echo $act === 'delete' ? 'onclick="return confirm(\'Delete?\')"' : ''; ?>><?php echo esc_html($label); ?></button>
                                </form>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php
            $pages = (int) ceil($total / $per);
            if ($pages > 1) {
                echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(paginate_links(['base' => add_query_arg(['paged' => '%#%']), 'format' => '', 'current' => $paged, 'total' => $pages])) . '</div></div>';
            }
            ?>
        </div>
        <?php
    }

    public static function handle_admin_action(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'sv-feedback'));
        }
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        check_admin_referer('sv_feedback_action_' . $id);
        $do = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : '';
        global $wpdb;
        if ($do === 'delete') {
            $wpdb->delete(self::table(), ['id' => $id], ['%d']);
        } elseif (in_array($do, ['read', 'archived', 'new'], true)) {
            $wpdb->update(self::table(), ['status' => $do], ['id' => $id], ['%s'], ['%d']);
        }
        wp_safe_redirect(admin_url('admin.php?page=sv-feedback&updated=1'));
        exit;
    }

    public static function render_settings(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'sv-feedback'));
        }
        $s = self::settings();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Feedback Settings', 'sv-feedback'); ?></h1>
            <form method="post" action="options.php">
                <?php settings_fields('sv_feedback_group'); ?>
                <table class="form-table">
                    <tr><th scope="row"><?php esc_html_e('Enabled', 'sv-feedback'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(OPTION); ?>[enabled]" value="1" <?php checked(!empty($s['enabled'])); ?>> <?php esc_html_e('Show floating feedback button', 'sv-feedback'); ?></label></td></tr>
                    <tr><th scope="row"><label for="sv-fb-label"><?php esc_html_e('Button label', 'sv-feedback'); ?></label></th><td><input id="sv-fb-label" class="regular-text" name="<?php echo esc_attr(OPTION); ?>[button_label]" value="<?php echo esc_attr($s['button_label']); ?>"></td></tr>
                    <tr><th scope="row"><label for="sv-fb-cats"><?php esc_html_e('Categories', 'sv-feedback'); ?></label></th><td><textarea id="sv-fb-cats" rows="5" class="large-text" name="<?php echo esc_attr(OPTION); ?>[categories]"><?php echo esc_textarea($s['categories']); ?></textarea><p class="description"><?php esc_html_e('One category per line.', 'sv-feedback'); ?></p></td></tr>
                    <tr><th scope="row"><?php esc_html_e('Notify admin', 'sv-feedback'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(OPTION); ?>[notify_admin]" value="1" <?php checked(!empty($s['notify_admin'])); ?>> <?php esc_html_e('Email site admin on new feedback', 'sv-feedback'); ?></label></td></tr>
                </table>
                <p><?php esc_html_e('Inline form shortcode:', 'sv-feedback'); ?> <code>[sv_feedback_form]</code></p>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}

Plugin::boot();
