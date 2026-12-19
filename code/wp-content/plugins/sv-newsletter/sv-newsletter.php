<?php
/**
 * Plugin Name: SV Newsletter
 * Description: Subscribers, double opt-in, campaigns and a batched send queue. Replaces MailPoet core. Includes a MailPoet importer.
 * Version: 1.0.0
 * Author: Skillzversity
 * Text Domain: sv-newsletter
 * Requires at least: 6.0
 * Requires PHP: 8.0
 *
 * Filters:
 *  - sv_newsletter_batch_size (int)     Queue batch size (default 50).
 *  - sv_newsletter_from_name (string)   From name.
 *  - sv_newsletter_from_email (string)  From email.
 *  - sv_newsletter_email_footer (string, object $subscriber) Footer HTML.
 *
 * Shortcode: [sv_newsletter_form title="..." button="..."]
 *
 * @package Skillzversity\Newsletter
 */
declare(strict_types=1);

namespace Skillzversity\Newsletter;

if (!defined('ABSPATH')) {
    exit;
}

const VERSION = '1.0.0';
const OPTION  = 'sv_newsletter_settings';
const CRON    = 'sv_newsletter_queue';

final class Plugin {
    public static function boot(): void {
        register_activation_hook(__FILE__, [self::class, 'activate']);
        register_deactivation_hook(__FILE__, [self::class, 'deactivate']);
        add_action('init', [self::class, 'load_textdomain']);
        add_action('init', [self::class, 'register_rewrite']);
        add_filter('query_vars', [self::class, 'query_vars']);
        add_action('template_redirect', [self::class, 'handle_token_actions']);
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('admin_menu', [self::class, 'admin_menu']);
        add_action('admin_post_sv_nl_subscriber_action', [self::class, 'handle_subscriber_action']);
        add_action('admin_post_sv_nl_add_subscriber', [self::class, 'handle_add_subscriber']);
        add_action('admin_post_sv_nl_import_csv', [self::class, 'handle_import_csv']);
        add_action('admin_post_sv_nl_export_csv', [self::class, 'handle_export_csv']);
        add_action('admin_post_sv_nl_import_mailpoet', [self::class, 'handle_import_mailpoet']);
        add_action('admin_post_sv_nl_save_campaign', [self::class, 'handle_save_campaign']);
        add_action('admin_post_sv_nl_send_test', [self::class, 'handle_send_test']);
        add_action('admin_post_sv_nl_send_campaign', [self::class, 'handle_send_campaign']);
        add_action('wp_ajax_sv_nl_subscribe', [self::class, 'ajax_subscribe']);
        add_action('wp_ajax_nopriv_sv_nl_subscribe', [self::class, 'ajax_subscribe']);
        add_action(CRON, [self::class, 'process_queue']);
        add_filter('cron_schedules', [self::class, 'cron_schedules']);
        add_shortcode('sv_newsletter_form', [self::class, 'shortcode']);
    }

    public static function load_textdomain(): void {
        load_plugin_textdomain('sv-newsletter', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }

    public static function defaults(): array {
        return [
            'from_name' => get_bloginfo('name'),
            'from_email' => get_option('admin_email'),
            'confirm_required' => 1,
        ];
    }

    public static function settings(): array {
        $s = get_option(OPTION, []);
        return wp_parse_args(is_array($s) ? $s : [], self::defaults());
    }

    public static function table(string $name): string {
        global $wpdb;
        return $wpdb->prefix . $name;
    }

    public static function activate(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $subs = self::table('sv_subscribers');
        $camps = self::table('sv_campaigns');
        $queue = self::table('sv_send_queue');
        dbDelta("CREATE TABLE {$subs} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            email VARCHAR(190) NOT NULL,
            name VARCHAR(190) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'unconfirmed',
            token VARCHAR(64) NOT NULL DEFAULT '',
            source VARCHAR(64) NOT NULL DEFAULT 'form',
            created_at DATETIME NOT NULL,
            confirmed_at DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY email (email),
            KEY status (status),
            KEY token (token)
        ) {$charset};");
        dbDelta("CREATE TABLE {$camps} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            subject VARCHAR(255) NOT NULL DEFAULT '',
            content LONGTEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            sent_at DATETIME NULL DEFAULT NULL,
            total_sent INT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY (id)
        ) {$charset};");
        dbDelta("CREATE TABLE {$queue} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            campaign_id BIGINT UNSIGNED NOT NULL,
            subscriber_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            sent_at DATETIME NULL DEFAULT NULL,
            PRIMARY KEY (id),
            KEY campaign_status (campaign_id, status),
            KEY status (status)
        ) {$charset};");
        if (!get_option(OPTION)) {
            add_option(OPTION, self::defaults());
        }
        self::register_rewrite();
        flush_rewrite_rules();
        if (!wp_next_scheduled(CRON)) {
            wp_schedule_event(time() + 300, 'sv_every_5min', CRON);
        }
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook(CRON);
        flush_rewrite_rules();
    }

    public static function cron_schedules(array $schedules): array {
        $schedules['sv_every_5min'] = ['interval' => 300, 'display' => __('Every 5 minutes (SV Newsletter)', 'sv-newsletter')];
        return $schedules;
    }

    public static function register_rewrite(): void {
        add_rewrite_rule('^sv-newsletter/(confirm|unsubscribe)/([^/]+)/?$', 'index.php?sv_nl_action=$matches[1]&sv_nl_token=$matches[2]', 'top');
    }

    public static function query_vars(array $vars): array {
        $vars[] = 'sv_nl_action';
        $vars[] = 'sv_nl_token';
        return $vars;
    }

    public static function register_settings(): void {
        register_setting('sv_newsletter_group', OPTION, [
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
        $email = sanitize_email($input['from_email'] ?? '');
        return [
            'from_name' => sanitize_text_field($input['from_name'] ?? $d['from_name']),
            'from_email' => is_email($email) ? $email : $d['from_email'],
            'confirm_required' => !empty($input['confirm_required']) ? 1 : 0,
        ];
    }

    /* ---------------- Tokens / URLs ---------------- */

    public static function make_token(): string {
        return wp_generate_password(48, false);
    }

    public static function action_url(string $action, string $token): string {
        return home_url('/sv-newsletter/' . $action . '/' . rawurlencode($token) . '/');
    }

    public static function handle_token_actions(): void {
        $action = get_query_var('sv_nl_action');
        $token = get_query_var('sv_nl_token');
        if (!$action || !$token) {
            return;
        }
        global $wpdb;
        $table = self::table('sv_subscribers');
        $sub = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE token=%s LIMIT 1", sanitize_text_field($token)));
        $title = __('Newsletter', 'sv-newsletter');
        $message = __('This link is invalid or has expired.', 'sv-newsletter');
        if ($sub) {
            if ($action === 'confirm' && $sub->status === 'unconfirmed') {
                $wpdb->update($table, ['status' => 'subscribed', 'confirmed_at' => current_time('mysql')], ['id' => $sub->id], ['%s', '%s'], ['%d']);
                $message = __('Subscription confirmed. Welcome aboard!', 'sv-newsletter');
            } elseif ($action === 'confirm' && $sub->status === 'subscribed') {
                $message = __('You are already subscribed.', 'sv-newsletter');
            } elseif ($action === 'unsubscribe' && $sub->status !== 'unsubscribed') {
                $wpdb->update($table, ['status' => 'unsubscribed'], ['id' => $sub->id], ['%s'], ['%d']);
                $message = __('You have been unsubscribed.', 'sv-newsletter');
            } elseif ($action === 'unsubscribe') {
                $message = __('You are already unsubscribed.', 'sv-newsletter');
            }
        }
        status_header(200);
        nocache_headers();
        echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . esc_html($title) . '</title></head><body style="font-family:sans-serif;max-width:560px;margin:60px auto;padding:0 16px"><h1>' . esc_html($title) . '</h1><p>' . esc_html($message) . '</p><p><a href="' . esc_url(home_url('/')) . '">' . esc_html__('Back to site', 'sv-newsletter') . '</a></p></body></html>';
        exit;
    }

    /* ---------------- Capture ---------------- */

    public static function shortcode($atts): string {
        $atts = shortcode_atts(['title' => __('Join our newsletter', 'sv-newsletter'), 'button' => __('Subscribe', 'sv-newsletter')], $atts, 'sv_newsletter_form');
        $nonce = wp_create_nonce('sv_nl_subscribe');
        ob_start();
        ?>
        <form class="sv-nl-form" novalidate>
            <h3><?php echo esc_html($atts['title']); ?></h3>
            <p><label><?php esc_html_e('Name', 'sv-newsletter'); ?><br><input type="text" name="name" autocomplete="name"></label></p>
            <p><label><?php esc_html_e('Email', 'sv-newsletter'); ?> *<br><input type="email" name="email" required autocomplete="email"></label></p>
            <input type="text" name="website" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px" aria-hidden="true">
            <input type="hidden" name="nonce" value="<?php echo esc_attr($nonce); ?>">
            <button type="submit"><?php echo esc_html($atts['button']); ?></button>
            <p class="sv-nl-msg" role="status" aria-live="polite"></p>
        </form>
        <script>
        (function(){var f=document.currentScript.previousElementSibling;if(!f||!f.classList.contains('sv-nl-form')){return;}
        f.addEventListener('submit',function(e){e.preventDefault();var msg=f.querySelector('.sv-nl-msg'),btn=f.querySelector('button');btn.disabled=true;
        var fd=new FormData(f);fd.append('action','sv_nl_subscribe');
        fetch(<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>,{method:'POST',body:fd,credentials:'same-origin'}).then(function(r){return r.json();}).then(function(j){msg.textContent=(j&&j.data&&j.data.message)||'';if(j&&j.success){f.reset();}}).catch(function(){msg.textContent=<?php echo wp_json_encode(__('Something went wrong.', 'sv-newsletter')); ?>;}).finally(function(){btn.disabled=false;});});})();
        </script>
        <?php
        return (string) ob_get_clean();
    }

    public static function ajax_subscribe(): void {
        check_ajax_referer('sv_nl_subscribe', 'nonce');
        if (!empty($_POST['website'])) {
            wp_send_json_success(['message' => __('Thank you!', 'sv-newsletter')]);
        }
        $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
        $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        if (!is_email($email)) {
            wp_send_json_error(['message' => __('Please enter a valid email address.', 'sv-newsletter')], 400);
        }
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
        $key = 'sv_nl_rl_' . md5($ip);
        $count = (int) get_transient($key);
        if ($count >= 10) {
            wp_send_json_error(['message' => __('Too many attempts. Try again later.', 'sv-newsletter')], 429);
        }
        set_transient($key, $count + 1, HOUR_IN_SECONDS);

        $result = self::subscribe($email, $name, 'form');
        wp_send_json_success(['message' => $result]);
    }

    /** Returns a user-facing message. Sends confirmation mail when needed. */
    public static function subscribe(string $email, string $name, string $source): string {
        global $wpdb;
        $table = self::table('sv_subscribers');
        $s = self::settings();
        $existing = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE email=%s LIMIT 1", $email));
        $confirm = !empty($s['confirm_required']);
        if ($existing) {
            if ($existing->status === 'subscribed') {
                return __('You are already subscribed.', 'sv-newsletter');
            }
            // Re-subscribe / resend confirmation with a fresh token.
            $token = self::make_token();
            $data = [
                'name' => $name !== '' ? $name : $existing->name,
                'status' => $confirm ? 'unconfirmed' : 'subscribed',
                'token' => $token,
                'source' => $source,
            ];
            if (!$confirm) {
                $data['confirmed_at'] = current_time('mysql');
            }
            $wpdb->update($table, $data, ['id' => $existing->id], ['%s', '%s', '%s', '%s', '%s'], ['%d']);
            if ($confirm) {
                self::send_confirmation($email, $name, $token);
                return __('Please check your inbox to confirm your subscription.', 'sv-newsletter');
            }
            return __('Subscribed. Welcome!', 'sv-newsletter');
        }
        $token = self::make_token();
        $data = [
            'email' => $email,
            'name' => $name,
            'status' => $confirm ? 'unconfirmed' : 'subscribed',
            'token' => $token,
            'source' => $source,
            'created_at' => current_time('mysql'),
        ];
        if (!$confirm) {
            $data['confirmed_at'] = current_time('mysql');
        }
        $wpdb->insert($table, $data, ['%s', '%s', '%s', '%s', '%s', '%s', '%s']);
        if ($confirm) {
            self::send_confirmation($email, $name, $token);
            return __('Please check your inbox to confirm your subscription.', 'sv-newsletter');
        }
        return __('Subscribed. Welcome!', 'sv-newsletter');
    }

    /* ---------------- Mail ---------------- */

    public static function from_headers(object $sub): array {
        $s = self::settings();
        $from_name = apply_filters('sv_newsletter_from_name', $s['from_name']);
        $from_email = apply_filters('sv_newsletter_from_email', $s['from_email']);
        $unsub = self::action_url('unsubscribe', $sub->token);
        return [
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $from_name . ' <' . $from_email . '>',
            'List-Unsubscribe: <' . $unsub . '>',
            'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
        ];
    }

    public static function send_confirmation(string $email, string $name, string $token): void {
        $sub = (object) ['email' => $email, 'name' => $name, 'token' => $token];
        $confirm_url = self::action_url('confirm', $token);
        $subject = sprintf(__('[%s] Please confirm your subscription', 'sv-newsletter'), get_bloginfo('name'));
        $unsub = self::action_url('unsubscribe', $token);
        $inner = '<p style="margin:0 0 14px;">' . esc_html__('Thanks for subscribing to the Skillzversity newsletter. One quick step and you are in — confirm your subscription so we know this inbox is really yours.', 'sv-newsletter') . '</p>'
            . '<p style="margin:0;">' . esc_html__('After confirming, expect practical career-building tips, new course alerts and Skillzversity updates. No spam, ever.', 'sv-newsletter') . '</p>';
        if (class_exists('\\Skillzversity\\Mailer\\EmailDesign')) {
            $body = \Skillzversity\Mailer\EmailDesign::shell([
                'preheader' => __('Confirm your Skillzversity newsletter subscription.', 'sv-newsletter'),
                'heading' => __('Confirm your subscription', 'sv-newsletter'),
                'body' => $inner,
                'cta_url' => $confirm_url,
                'cta_label' => __('Confirm subscription', 'sv-newsletter'),
                'details' => '<p style="font-size:12px;color:#57606E;margin:0;">' . esc_html__('Did not subscribe? Ignore this email, or', 'sv-newsletter') . ' <a href="' . esc_url($unsub) . '" style="color:#0B3DFF;">' . esc_html__('unsubscribe', 'sv-newsletter') . '</a>.</p>',
                'why' => __('You received this because you subscribed at Skillzversity.', 'sv-newsletter'),
                'recipient' => $email,
            ]);
        } else {
            $body = $inner . '<p><a href="' . esc_url($confirm_url) . '">' . esc_html__('Confirm subscription', 'sv-newsletter') . '</a></p>' . self::footer_html($sub);
        }
        wp_mail($email, $subject, $body, self::from_headers($sub));
    }

    public static function footer_html(object $sub): string {
        $unsub = self::action_url('unsubscribe', $sub->token);
        $html = '<hr><p style="font-size:12px;color:#666">' . esc_html__('You received this because you subscribed at', 'sv-newsletter') . ' ' . esc_html(get_bloginfo('name')) . '. '
            . '<a href="' . esc_url($unsub) . '">' . esc_html__('Unsubscribe', 'sv-newsletter') . '</a></p>';
        return (string) apply_filters('sv_newsletter_email_footer', $html, $sub);
    }

    public static function render_campaign_body(object $campaign, object $sub): string {
        $content = wpautop((string) $campaign->content);
        $content = str_replace(['{{name}}', '{{email}}'], [esc_html($sub->name ?: ''), esc_html($sub->email)], $content);
        $unsub = self::action_url('unsubscribe', $sub->token);
        $unsub_p = '<p style="font-size:12px;color:#57606E;margin:18px 0 0;">' . esc_html__('You received this because you subscribed at Skillzversity.', 'sv-newsletter') . ' <a href="' . esc_url($unsub) . '" style="color:#0B3DFF;">' . esc_html__('Unsubscribe', 'sv-newsletter') . '</a></p>';
        if (class_exists('\\Skillzversity\\Mailer\\EmailDesign')) {
            return \Skillzversity\Mailer\EmailDesign::shell([
                'preheader' => (string) $campaign->subject,
                'heading' => (string) $campaign->subject,
                'body' => $content,
                'details' => $unsub_p,
                'why' => __('You received this because you subscribed at Skillzversity.', 'sv-newsletter'),
                'recipient' => $sub->email,
            ]);
        }
        return $content . self::footer_html($sub);
    }

    /* ---------------- Queue ---------------- */

    public static function process_queue(): void {
        global $wpdb;
        $queue = self::table('sv_send_queue');
        $camps = self::table('sv_campaigns');
        $subs = self::table('sv_subscribers');
        $batch = max(1, (int) apply_filters('sv_newsletter_batch_size', 50));
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$queue} WHERE status='pending' ORDER BY id ASC LIMIT %d", $batch));
        if (!$rows) {
            return;
        }
        $touched = [];
        foreach ($rows as $row) {
            $campaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$camps} WHERE id=%d", $row->campaign_id));
            $sub = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$subs} WHERE id=%d", $row->subscriber_id));
            $touched[(int) $row->campaign_id] = true;
            if (!$campaign || !$sub || $sub->status !== 'subscribed') {
                $wpdb->update($queue, ['status' => 'failed', 'attempts' => (int) $row->attempts + 1], ['id' => $row->id], ['%s', '%d'], ['%d']);
                continue;
            }
            $ok = wp_mail($sub->email, $campaign->subject, self::render_campaign_body($campaign, $sub), self::from_headers($sub));
            if ($ok) {
                $wpdb->update($queue, ['status' => 'sent', 'attempts' => (int) $row->attempts + 1, 'sent_at' => current_time('mysql')], ['id' => $row->id], ['%s', '%d', '%s'], ['%d']);
            } else {
                $attempts = (int) $row->attempts + 1;
                $wpdb->update($queue, ['status' => $attempts >= 3 ? 'failed' : 'pending', 'attempts' => $attempts], ['id' => $row->id], ['%s', '%d'], ['%d']);
            }
        }
        foreach (array_keys($touched) as $cid) {
            $sent = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$queue} WHERE campaign_id=%d AND status='sent'", $cid));
            $pending = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$queue} WHERE campaign_id=%d AND status='pending'", $cid));
            $data = [
                'total_sent' => $sent,
                'status' => $pending > 0 ? 'sending' : 'sent',
            ];
            if ($pending === 0) {
                $data['sent_at'] = current_time('mysql');
            }
            $wpdb->update($camps, $data, ['id' => $cid], ['%d', '%s', '%s'], ['%d']);
        }
    }

    /* ---------------- Admin ---------------- */

    public static function admin_menu(): void {
        add_menu_page(__('Newsletter', 'sv-newsletter'), __('Newsletter', 'sv-newsletter'), 'manage_options', 'sv-newsletter', [self::class, 'render_subscribers'], 'dashicons-email-alt', 28);
        add_submenu_page('sv-newsletter', __('Subscribers', 'sv-newsletter'), __('Subscribers', 'sv-newsletter'), 'manage_options', 'sv-newsletter', [self::class, 'render_subscribers']);
        add_submenu_page('sv-newsletter', __('Campaigns', 'sv-newsletter'), __('Campaigns', 'sv-newsletter'), 'manage_options', 'sv-newsletter-campaigns', [self::class, 'render_campaigns']);
        add_submenu_page('sv-newsletter', __('Settings', 'sv-newsletter'), __('Settings', 'sv-newsletter'), 'manage_options', 'sv-newsletter-settings', [self::class, 'render_settings']);
    }

    private static function guard(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized', 'sv-newsletter'));
        }
    }

    public static function render_subscribers(): void {
        self::guard();
        global $wpdb;
        $table = self::table('sv_subscribers');
        $status = isset($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : ''; // phpcs:ignore
        $search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : ''; // phpcs:ignore
        if (!in_array($status, ['', 'subscribed', 'unconfirmed', 'unsubscribed', 'bounced'], true)) {
            $status = '';
        }
        $paged = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1; // phpcs:ignore
        $per = 30;
        $where = 'WHERE 1=1';
        $args = [];
        if ($status) {
            $where .= ' AND status=%s';
            $args[] = $status;
        }
        if ($search !== '') {
            $where .= ' AND (email LIKE %s OR name LIKE %s)';
            $like = '%' . $wpdb->esc_like($search) . '%';
            $args[] = $like;
            $args[] = $like;
        }
        $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} {$where}", $args)); // phpcs:ignore
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} {$where} ORDER BY created_at DESC LIMIT %d OFFSET %d", array_merge($args, [$per, ($paged - 1) * $per]))); // phpcs:ignore
        $mailpoet = self::mailpoet_exists();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Subscribers', 'sv-newsletter'); ?></h1>
            <?php if (isset($_GET['sv_msg'])) : ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['sv_msg']))); ?></p></div><?php endif; // phpcs:ignore ?>
            <form method="get" style="margin:12px 0">
                <input type="hidden" name="page" value="sv-newsletter">
                <input type="search" name="s" value="<?php echo esc_attr($search); ?>" placeholder="<?php esc_attr_e('Search email or name', 'sv-newsletter'); ?>">
                <select name="status"><option value=""><?php esc_html_e('All statuses', 'sv-newsletter'); ?></option>
                <?php foreach (['subscribed', 'unconfirmed', 'unsubscribed', 'bounced'] as $st) : ?><option value="<?php echo esc_attr($st); ?>" <?php selected($status, $st); ?>><?php echo esc_html($st); ?></option><?php endforeach; ?>
                </select>
                <button class="button"><?php esc_html_e('Filter', 'sv-newsletter'); ?></button>
                <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=sv_nl_export_csv'), 'sv_nl_export')); ?>"><?php esc_html_e('Export CSV', 'sv-newsletter'); ?></a>
            </form>
            <table class="widefat striped"><thead><tr><th><?php esc_html_e('Email', 'sv-newsletter'); ?></th><th><?php esc_html_e('Name', 'sv-newsletter'); ?></th><th><?php esc_html_e('Status', 'sv-newsletter'); ?></th><th><?php esc_html_e('Source', 'sv-newsletter'); ?></th><th><?php esc_html_e('Created', 'sv-newsletter'); ?></th><th><?php esc_html_e('Actions', 'sv-newsletter'); ?></th></tr></thead><tbody>
            <?php if (!$rows) : ?><tr><td colspan="6"><?php esc_html_e('No subscribers found.', 'sv-newsletter'); ?></td></tr><?php endif; ?>
            <?php foreach ($rows as $r) : ?><tr><td><?php echo esc_html($r->email); ?></td><td><?php echo esc_html($r->name); ?></td><td><?php echo esc_html($r->status); ?></td><td><?php echo esc_html($r->source); ?></td><td><?php echo esc_html($r->created_at); ?></td><td>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline"><input type="hidden" name="action" value="sv_nl_subscriber_action"><input type="hidden" name="id" value="<?php echo esc_attr((string) $r->id); ?>"><input type="hidden" name="do" value="unsubscribe"><?php wp_nonce_field('sv_nl_sub_' . $r->id); ?><button class="button button-small"><?php esc_html_e('Unsubscribe', 'sv-newsletter'); ?></button></form>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline"><input type="hidden" name="action" value="sv_nl_subscriber_action"><input type="hidden" name="id" value="<?php echo esc_attr((string) $r->id); ?>"><input type="hidden" name="do" value="delete"><?php wp_nonce_field('sv_nl_sub_' . $r->id); ?><button class="button button-small" onclick="return confirm('<?php echo esc_js(__('Delete?', 'sv-newsletter')); ?>')"><?php esc_html_e('Delete', 'sv-newsletter'); ?></button></form>
            </td></tr><?php endforeach; ?>
            </tbody></table>
            <?php $pages = (int) ceil($total / $per); if ($pages > 1) { echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(paginate_links(['base' => add_query_arg(['paged' => '%#%']), 'format' => '', 'current' => $paged, 'total' => $pages])) . '</div></div>'; } ?>
            <hr>
            <h2><?php esc_html_e('Add subscriber', 'sv-newsletter'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="sv_nl_add_subscriber"><?php wp_nonce_field('sv_nl_add'); ?>
                <input type="email" name="email" required placeholder="email@example.com"> <input type="text" name="name" placeholder="<?php esc_attr_e('Name', 'sv-newsletter'); ?>">
                <select name="status"><option value="subscribed"><?php esc_html_e('Subscribed', 'sv-newsletter'); ?></option><option value="unconfirmed"><?php esc_html_e('Unconfirmed', 'sv-newsletter'); ?></option></select>
                <button class="button"><?php esc_html_e('Add', 'sv-newsletter'); ?></button>
            </form>
            <h2><?php esc_html_e('Import CSV', 'sv-newsletter'); ?></h2>
            <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="sv_nl_import_csv"><?php wp_nonce_field('sv_nl_import_csv'); ?>
                <input type="file" name="csv" accept=".csv" required> <button class="button"><?php esc_html_e('Import', 'sv-newsletter'); ?></button>
                <p class="description"><?php esc_html_e('Columns: email,name,status (status optional). Duplicates are skipped.', 'sv-newsletter'); ?></p>
            </form>
            <h2><?php esc_html_e('Import from MailPoet', 'sv-newsletter'); ?></h2>
            <?php if ($mailpoet) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="sv_nl_import_mailpoet"><?php wp_nonce_field('sv_nl_import_mailpoet'); ?>
                    <button class="button button-primary"><?php esc_html_e('Import from MailPoet', 'sv-newsletter'); ?></button>
                    <p class="description"><?php esc_html_e('Reads mailpoet_subscribers, maps statuses, dedupes by email. Safe to run twice.', 'sv-newsletter'); ?></p>
                </form>
            <?php else : ?><p><?php esc_html_e('MailPoet table not found.', 'sv-newsletter'); ?></p><?php endif; ?>
        </div>
        <?php
    }

    public static function mailpoet_exists(): bool {
        global $wpdb;
        $t = $wpdb->prefix . 'mailpoet_subscribers';
        return (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $t)) === $t;
    }

    public static function handle_subscriber_action(): void {
        self::guard();
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        check_admin_referer('sv_nl_sub_' . $id);
        $do = isset($_POST['do']) ? sanitize_key(wp_unslash($_POST['do'])) : '';
        global $wpdb;
        if ($do === 'delete') {
            $wpdb->delete(self::table('sv_subscribers'), ['id' => $id], ['%d']);
        } elseif ($do === 'unsubscribe') {
            $wpdb->update(self::table('sv_subscribers'), ['status' => 'unsubscribed'], ['id' => $id], ['%s'], ['%d']);
        }
        wp_safe_redirect(admin_url('admin.php?page=sv-newsletter&sv_msg=' . rawurlencode(__('Done.', 'sv-newsletter'))));
        exit;
    }

    public static function handle_add_subscriber(): void {
        self::guard();
        check_admin_referer('sv_nl_add');
        $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
        $name = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        $status = isset($_POST['status']) && $_POST['status'] === 'unconfirmed' ? 'unconfirmed' : 'subscribed'; // phpcs:ignore
        if (is_email($email)) {
            self::insert_subscriber($email, $name, $status, 'manual');
        }
        wp_safe_redirect(admin_url('admin.php?page=sv-newsletter&sv_msg=' . rawurlencode(__('Subscriber added.', 'sv-newsletter'))));
        exit;
    }

    /** @return bool true if inserted, false if duplicate/invalid */
    public static function insert_subscriber(string $email, string $name, string $status, string $source): bool {
        if (!is_email($email)) {
            return false;
        }
        if (!in_array($status, ['subscribed', 'unconfirmed', 'unsubscribed', 'bounced'], true)) {
            $status = 'unconfirmed';
        }
        global $wpdb;
        $table = self::table('sv_subscribers');
        $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE email=%s", $email));
        if ($exists) {
            return false;
        }
        $data = [
            'email' => $email, 'name' => $name, 'status' => $status, 'token' => self::make_token(),
            'source' => $source, 'created_at' => current_time('mysql'),
        ];
        if ($status === 'subscribed') {
            $data['confirmed_at'] = current_time('mysql');
        }
        return (bool) $wpdb->insert($table, $data, ['%s', '%s', '%s', '%s', '%s', '%s', '%s']);
    }

    public static function handle_import_csv(): void {
        self::guard();
        check_admin_referer('sv_nl_import_csv');
        if (empty($_FILES['csv']['tmp_name']) || !is_uploaded_file($_FILES['csv']['tmp_name'])) { // phpcs:ignore
            wp_safe_redirect(admin_url('admin.php?page=sv-newsletter&sv_msg=' . rawurlencode(__('No file uploaded.', 'sv-newsletter'))));
            exit;
        }
        $fh = fopen($_FILES['csv']['tmp_name'], 'rb'); // phpcs:ignore
        $added = 0;
        $skipped = 0;
        if ($fh) {
            $header = fgetcsv($fh);
            $map = ['email' => 0, 'name' => 1, 'status' => 2];
            if ($header) {
                foreach ($header as $i => $h) {
                    $h = strtolower(trim((string) $h));
                    if (isset($map[$h])) {
                        $map[$h] = $i;
                    }
                }
                if (!is_email((string) ($header[$map['email']] ?? ''))) {
                    // header row consumed; continue
                } else {
                    // No header: treat first row as data.
                    $email = sanitize_email((string) $header[$map['email']]);
                    if (self::insert_subscriber($email, sanitize_text_field((string) ($header[$map['name']] ?? '')), sanitize_key((string) ($header[$map['status']] ?? 'subscribed')), 'csv')) { $added++; } else { $skipped++; }
                }
            }
            while (($row = fgetcsv($fh)) !== false) {
                $email = sanitize_email((string) ($row[$map['email']] ?? ''));
                if (!is_email($email)) {
                    $skipped++;
                    continue;
                }
                $ok = self::insert_subscriber($email, sanitize_text_field((string) ($row[$map['name']] ?? '')), sanitize_key((string) ($row[$map['status']] ?? 'subscribed')), 'csv');
                $ok ? $added++ : $skipped++;
            }
            fclose($fh);
        }
        wp_safe_redirect(admin_url('admin.php?page=sv-newsletter&sv_msg=' . rawurlencode(sprintf(__('CSV import: %d added, %d skipped.', 'sv-newsletter'), $added, $skipped))));
        exit;
    }

    public static function handle_export_csv(): void {
        self::guard();
        check_admin_referer('sv_nl_export');
        global $wpdb;
        $table = self::table('sv_subscribers');
        $rows = $wpdb->get_results("SELECT email,name,status,source,created_at FROM {$table} ORDER BY id ASC"); // phpcs:ignore
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="sv-subscribers-' . gmdate('Ymd') . '.csv"');
        $out = fopen('php://output', 'wb');
        fputcsv($out, ['email', 'name', 'status', 'source', 'created_at']);
        foreach ($rows as $r) {
            fputcsv($out, [$r->email, $r->name, $r->status, $r->source, $r->created_at]);
        }
        fclose($out);
        exit;
    }

    public static function handle_import_mailpoet(): void {
        self::guard();
        check_admin_referer('sv_nl_import_mailpoet');
        $msg = self::import_mailpoet();
        wp_safe_redirect(admin_url('admin.php?page=sv-newsletter&sv_msg=' . rawurlencode($msg)));
        exit;
    }

    public static function import_mailpoet(): string {
        if (!self::mailpoet_exists()) {
            return __('MailPoet table not found.', 'sv-newsletter');
        }
        global $wpdb;
        $t = $wpdb->prefix . 'mailpoet_subscribers';
        $rows = $wpdb->get_results("SELECT email, first_name, last_name, status FROM {$t}"); // phpcs:ignore
        $map = ['subscribed' => 'subscribed', 'unconfirmed' => 'unconfirmed', 'bounced' => 'bounced', 'unsubscribed' => 'unsubscribed'];
        $counts = ['added' => 0, 'skipped' => 0];
        $by_status = [];
        foreach ($rows as $r) {
            $status = $map[strtolower((string) $r->status)] ?? 'unconfirmed';
            $name = trim(((string) $r->first_name) . ' ' . ((string) $r->last_name));
            if (self::insert_subscriber(sanitize_email((string) $r->email), sanitize_text_field($name), $status, 'mailpoet')) {
                $counts['added']++;
                $by_status[$status] = ($by_status[$status] ?? 0) + 1;
            } else {
                $counts['skipped']++;
            }
        }
        $detail = [];
        foreach ($by_status as $k => $v) {
            $detail[] = $k . ': ' . $v;
        }
        return sprintf(__('MailPoet import: %d added (%s), %d skipped (duplicates/invalid).', 'sv-newsletter'), $counts['added'], implode(', ', $detail), $counts['skipped']);
    }

    public static function render_campaigns(): void {
        self::guard();
        global $wpdb;
        $camps = self::table('sv_campaigns');
        $queue = self::table('sv_send_queue');
        $edit_id = isset($_GET['edit']) ? absint($_GET['edit']) : 0; // phpcs:ignore
        $editing = $edit_id ? $wpdb->get_row($wpdb->prepare("SELECT * FROM {$camps} WHERE id=%d", $edit_id)) : null;
        $rows = $wpdb->get_results("SELECT * FROM {$camps} ORDER BY created_at DESC LIMIT 50"); // phpcs:ignore
        $subscribed = (int) $wpdb->get_var("SELECT COUNT(*) FROM " . self::table('sv_subscribers') . " WHERE status='subscribed'"); // phpcs:ignore
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Campaigns', 'sv-newsletter'); ?></h1>
            <?php if (isset($_GET['sv_msg'])) : ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['sv_msg']))); ?></p></div><?php endif; // phpcs:ignore ?>
            <p><?php echo esc_html(sprintf(__('%d subscribed recipients. Queue runs every 5 minutes, 50 per batch. Placeholders: {{name}}, {{email}}.', 'sv-newsletter'), $subscribed)); ?></p>
            <h2><?php echo $editing ? esc_html__('Edit campaign', 'sv-newsletter') : esc_html__('New campaign', 'sv-newsletter'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="sv_nl_save_campaign"><input type="hidden" name="id" value="<?php echo esc_attr((string) ($editing->id ?? 0)); ?>">
                <?php wp_nonce_field('sv_nl_save_campaign'); ?>
                <p><label><?php esc_html_e('Subject', 'sv-newsletter'); ?><br><input class="large-text" name="subject" required value="<?php echo esc_attr($editing->subject ?? ''); ?>"></label></p>
                <?php wp_editor($editing->content ?? '', 'sv_nl_content', ['textarea_name' => 'content', 'media_buttons' => true, 'textarea_rows' => 12]); ?>
                <p><?php submit_button($editing ? __('Save campaign', 'sv-newsletter') : __('Create draft', 'sv-newsletter'), 'primary', 'submit', false); ?></p>
            </form>
            <hr>
            <table class="widefat striped"><thead><tr><th><?php esc_html_e('Subject', 'sv-newsletter'); ?></th><th><?php esc_html_e('Status', 'sv-newsletter'); ?></th><th><?php esc_html_e('Progress', 'sv-newsletter'); ?></th><th><?php esc_html_e('Created', 'sv-newsletter'); ?></th><th><?php esc_html_e('Actions', 'sv-newsletter'); ?></th></tr></thead><tbody>
            <?php if (!$rows) : ?><tr><td colspan="5"><?php esc_html_e('No campaigns yet.', 'sv-newsletter'); ?></td></tr><?php endif; ?>
            <?php foreach ($rows as $c) :
                $pending = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$queue} WHERE campaign_id=%d AND status='pending'", $c->id));
                $failed = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$queue} WHERE campaign_id=%d AND status='failed'", $c->id));
                ?>
                <tr><td><?php echo esc_html($c->subject); ?></td><td><?php echo esc_html($c->status); ?></td><td><?php echo esc_html(sprintf(__('sent %d · pending %d · failed %d', 'sv-newsletter'), (int) $c->total_sent, $pending, $failed)); ?></td><td><?php echo esc_html($c->created_at); ?></td><td>
                    <a class="button button-small" href="<?php echo esc_url(admin_url('admin.php?page=sv-newsletter-campaigns&edit=' . $c->id)); ?>"><?php esc_html_e('Edit', 'sv-newsletter'); ?></a>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline"><input type="hidden" name="action" value="sv_nl_send_test"><input type="hidden" name="id" value="<?php echo esc_attr((string) $c->id); ?>"><?php wp_nonce_field('sv_nl_test_' . $c->id); ?><button class="button button-small"><?php esc_html_e('Send test to me', 'sv-newsletter'); ?></button></form>
                    <?php if ($c->status === 'draft') : ?><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline"><input type="hidden" name="action" value="sv_nl_send_campaign"><input type="hidden" name="id" value="<?php echo esc_attr((string) $c->id); ?>"><?php wp_nonce_field('sv_nl_send_' . $c->id); ?><button class="button button-primary button-small" onclick="return confirm('<?php echo esc_js(__('Queue this campaign for all subscribed recipients?', 'sv-newsletter')); ?>')"><?php esc_html_e('Send campaign', 'sv-newsletter'); ?></button></form><?php endif; ?>
                </td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </div>
        <?php
    }

    public static function handle_save_campaign(): void {
        self::guard();
        check_admin_referer('sv_nl_save_campaign');
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        $subject = isset($_POST['subject']) ? sanitize_text_field(wp_unslash($_POST['subject'])) : '';
        $content = isset($_POST['content']) ? wp_kses_post(wp_unslash($_POST['content'])) : '';
        global $wpdb;
        $table = self::table('sv_campaigns');
        if ($id) {
            $wpdb->update($table, ['subject' => $subject, 'content' => $content, 'updated_at' => current_time('mysql')], ['id' => $id], ['%s', '%s', '%s'], ['%d']);
        } else {
            $wpdb->insert($table, ['subject' => $subject, 'content' => $content, 'status' => 'draft', 'created_at' => current_time('mysql'), 'updated_at' => current_time('mysql')], ['%s', '%s', '%s', '%s', '%s']);
        }
        wp_safe_redirect(admin_url('admin.php?page=sv-newsletter-campaigns&sv_msg=' . rawurlencode(__('Campaign saved.', 'sv-newsletter'))));
        exit;
    }

    public static function handle_send_test(): void {
        self::guard();
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        check_admin_referer('sv_nl_test_' . $id);
        global $wpdb;
        $campaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM " . self::table('sv_campaigns') . " WHERE id=%d", $id));
        if ($campaign) {
            $user = wp_get_current_user();
            $sub = (object) ['email' => $user->user_email, 'name' => $user->display_name, 'token' => 'test-' . self::make_token()];
            wp_mail($user->user_email, '[TEST] ' . $campaign->subject, self::render_campaign_body($campaign, $sub), self::from_headers($sub));
        }
        wp_safe_redirect(admin_url('admin.php?page=sv-newsletter-campaigns&sv_msg=' . rawurlencode(__('Test sent to your email.', 'sv-newsletter'))));
        exit;
    }

    public static function handle_send_campaign(): void {
        self::guard();
        $id = isset($_POST['id']) ? absint($_POST['id']) : 0;
        check_admin_referer('sv_nl_send_' . $id);
        global $wpdb;
        $camps = self::table('sv_campaigns');
        $campaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$camps} WHERE id=%d AND status='draft'", $id));
        if (!$campaign) {
            wp_safe_redirect(admin_url('admin.php?page=sv-newsletter-campaigns&sv_msg=' . rawurlencode(__('Campaign not in draft state.', 'sv-newsletter'))));
            exit;
        }
        $subs = $wpdb->get_col("SELECT id FROM " . self::table('sv_subscribers') . " WHERE status='subscribed'"); // phpcs:ignore
        $queue = self::table('sv_send_queue');
        foreach ($subs as $sid) {
            $wpdb->insert($queue, ['campaign_id' => $id, 'subscriber_id' => (int) $sid, 'status' => 'pending', 'attempts' => 0, 'created_at' => current_time('mysql')], ['%d', '%d', '%s', '%d', '%s']);
        }
        $wpdb->update($camps, ['status' => 'sending', 'updated_at' => current_time('mysql')], ['id' => $id], ['%s', '%s'], ['%d']);
        if (!wp_next_scheduled(CRON)) {
            wp_schedule_event(time() + 60, 'sv_every_5min', CRON);
        }
        wp_safe_redirect(admin_url('admin.php?page=sv-newsletter-campaigns&sv_msg=' . rawurlencode(sprintf(__('Campaign queued for %d recipients.', 'sv-newsletter'), count($subs)))));
        exit;
    }

    public static function render_settings(): void {
        self::guard();
        $s = self::settings();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Newsletter Settings', 'sv-newsletter'); ?></h1>
            <form method="post" action="options.php">
                <?php settings_fields('sv_newsletter_group'); ?>
                <table class="form-table">
                    <tr><th scope="row"><label for="sv-nl-from-name"><?php esc_html_e('From name', 'sv-newsletter'); ?></label></th><td><input id="sv-nl-from-name" class="regular-text" name="<?php echo esc_attr(OPTION); ?>[from_name]" value="<?php echo esc_attr($s['from_name']); ?>"></td></tr>
                    <tr><th scope="row"><label for="sv-nl-from-email"><?php esc_html_e('From email', 'sv-newsletter'); ?></label></th><td><input id="sv-nl-from-email" type="email" class="regular-text" name="<?php echo esc_attr(OPTION); ?>[from_email]" value="<?php echo esc_attr($s['from_email']); ?>"></td></tr>
                    <tr><th scope="row"><?php esc_html_e('Double opt-in', 'sv-newsletter'); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr(OPTION); ?>[confirm_required]" value="1" <?php checked(!empty($s['confirm_required'])); ?>> <?php esc_html_e('Require email confirmation', 'sv-newsletter'); ?></label></td></tr>
                </table>
                <p><?php esc_html_e('Signup form shortcode (usable in footer widgets):', 'sv-newsletter'); ?> <code>[sv_newsletter_form]</code></p>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}

Plugin::boot();
