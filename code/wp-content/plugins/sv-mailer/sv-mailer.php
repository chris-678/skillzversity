<?php
/**
 * Plugin Name:       Skillzversity Mailer
 * Plugin URI:        https://skillzversity.com
 * Description:       SMTP mailer with email logging, test send, and FluentSMTP migration. Replaces FluentSMTP.
 * Version:           1.0.1
 * Author:            Skillzversity
 * Author URI:        https://skillzversity.com
 * Text Domain:       sv-mailer
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * License:           GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Skillzversity\Mailer;

defined('ABSPATH') || exit;

/**
 * Filters:
 *  - sv_mailer_settings (array)  Final settings before use.
 *  - sv_mailer_from_email (string)
 *  - sv_mailer_from_name (string)
 *  - sv_mailer_log_retention_days (int) Default 30.
 *  - sv_mailer_phpmailer (PHPMailer) After SMTP configuration.
 */

final class Plugin
{
    public const OPTION = 'sv_mailer_settings';
    public const VERSION = '1.0.1';
    private const CRON_HOOK = 'sv_mailer_trim_log';

    /** @var array<string,mixed>|null */
    private static ?array $settings = null;

    public static function defaults(): array
    {
        return [
            'enabled'        => 1,
            'from_name'      => (string) get_bloginfo('name'),
            'from_email'     => (string) get_option('admin_email', ''),
            'force_from'     => 1,
            'host'           => 'smtp-relay.brevo.com',
            'port'           => 587,
            'encryption'     => 'tls',
            'username'       => '',
            'password'       => '',
            'auth'           => 1,
            'log_enabled'    => 1,
            'route_mode'     => 'direct_primary',
            'bounce_email'   => '', // Envelope Sender; empty = derive bounces@mail.{site-domain}.
            'migrated_from_fluent' => 0,
        ];
    }

    public static function settings(): array
    {
        if (self::$settings !== null) {
            return self::$settings;
        }
        $saved = get_option(self::OPTION, []);
        $merged = array_merge(self::defaults(), is_array($saved) ? $saved : []);
        /** Filter final mailer settings. @param array $merged */
        $merged = (array) apply_filters('sv_mailer_settings', $merged);
        self::$settings = $merged;
        return $merged;
    }

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'sv_mail_log';
    }

    public static function activate(): void
    {
        self::create_table();
        self::maybe_migrate_fluent();
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
        if (get_option(self::OPTION, null) === null) {
            add_option(self::OPTION, self::defaults());
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }

    private static function create_table(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            to_email VARCHAR(255) NOT NULL DEFAULT '',
            subject VARCHAR(255) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'sent',
            error TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY status_created (status, created_at),
            KEY created_at (created_at)
        ) {$charset};";
        dbDelta($sql);
    }

    /**
     * Defensive FluentSMTP migration. Never outputs the password.
     * FluentSMTP option: fluentmail-settings, typically:
     *  [ 'connections' => [ key => [ 'provider_settings' => [host,port,username,password,...],
     *                                  'sender_name'=>..., 'sender_email'=>... ] ],
     *    'misc' => [...] ]
     * Older/flat shapes are also probed.
     */
    private static function maybe_migrate_fluent(): void
    {
        $current = get_option(self::OPTION, []);
        if (is_array($current) && !empty($current['migrated_from_fluent'])) {
            return;
        }
        $fluent = get_option('fluentmail-settings', null);
        if (!is_array($fluent) || $fluent === []) {
            return;
        }
        $found = self::extract_fluent($fluent);
        if ($found === []) {
            return;
        }
        $base = array_merge(self::defaults(), is_array($current) ? $current : []);
        foreach ($found as $k => $v) {
            if ($v !== '' && $v !== null) {
                $base[$k] = $v;
            }
        }
        $base['migrated_from_fluent'] = 1;
        $base['enabled'] = 1;
        update_option(self::OPTION, $base);
        self::$settings = null;
    }

    /** @return array<string,mixed> */
    private static function extract_fluent(array $fluent): array
    {
        $out = [];
        $pick = static function (array $src) use (&$out): void {
            $map = [
                'host' => ['host', 'smtp_host'],
                'port' => ['port', 'smtp_port'],
                'username' => ['username', 'smtp_username', 'user'],
                'password' => ['password', 'smtp_password', 'pass'],
                'from_name' => ['sender_name', 'from_name', 'name'],
                'from_email' => ['sender_email', 'from_email', 'email', 'from'],
                'encryption' => ['encryption', 'smtp_encryption', 'secure'],
            ];
            foreach ($map as $dest => $keys) {
                if (isset($out[$dest]) && $out[$dest] !== '') {
                    continue;
                }
                foreach ($keys as $k) {
                    if (isset($src[$k]) && $src[$k] !== '' && is_scalar($src[$k])) {
                        $out[$dest] = $dest === 'port' ? (int) $src[$k] : (string) $src[$k];
                        break;
                    }
                }
            }
            if (isset($src['auth']) && is_scalar($src['auth'])) {
                $out['auth'] = $src['auth'] ? 1 : 0;
            }
        };

        // Flat shape.
        $pick($fluent);
        if (isset($fluent['provider_settings']) && is_array($fluent['provider_settings'])) {
            $pick($fluent['provider_settings']);
        }
        // Connections shape: prefer the first connection with a host.
        if (isset($fluent['connections']) && is_array($fluent['connections'])) {
            foreach ($fluent['connections'] as $conn) {
                if (!is_array($conn)) {
                    continue;
                }
                $before = $out;
                if (isset($conn['provider_settings']) && is_array($conn['provider_settings'])) {
                    $pick($conn['provider_settings']);
                }
                $pick($conn);
                if (!empty($out['host'])) {
                    break;
                }
                $out = $before;
            }
        }
        if (isset($out['encryption'])) {
            $enc = strtolower((string) $out['encryption']);
            $out['encryption'] = in_array($enc, ['tls', 'ssl', 'starttls'], true)
                ? ($enc === 'starttls' ? 'tls' : $enc)
                : ($enc === '' || $enc === 'none' ? 'none' : 'tls');
        }
        // Only accept a migration that actually found SMTP credentials/host.
        if (empty($out['host']) && empty($out['username'])) {
            return [];
        }
        return $out;
    }

    public static function init(): void
    {
        require_once __DIR__ . '/includes/class-sv-email-design.php';
        EmailDesign::register();
        add_action('admin_init', [self::class, 'register_settings']);
        add_action('admin_menu', [self::class, 'admin_menu']);
        add_action('phpmailer_init', [self::class, 'configure_phpmailer']);
        add_filter('wp_mail_from', [self::class, 'filter_from_email']);
        add_filter('wp_mail_from_name', [self::class, 'filter_from_name']);
        add_action('wp_mail_succeeded', [self::class, 'log_success']);
        add_action('wp_mail_failed', [self::class, 'log_failure']);
        add_action(self::CRON_HOOK, [self::class, 'trim_log']);
        add_action('admin_post_sv_mailer_test', [self::class, 'handle_test_send']);
        add_action('admin_post_sv_mailer_clear_log', [self::class, 'handle_clear_log']);
        add_action('admin_notices', [self::class, 'admin_notices']);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [self::class, 'action_links']);
    }

    public static function register_settings(): void
    {
        register_setting('sv_mailer', self::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [self::class, 'sanitize'],
            'default' => self::defaults(),
        ]);
    }

    public static function sanitize(mixed $input): array
    {
        $old = self::settings();
        $in = is_array($input) ? $input : [];
        $out = self::defaults();
        $out['enabled'] = !empty($in['enabled']) ? 1 : 0;
        $out['force_from'] = !empty($in['force_from']) ? 1 : 0;
        $out['auth'] = !empty($in['auth']) ? 1 : 0;
        $out['log_enabled'] = !empty($in['log_enabled']) ? 1 : 0;
        $out['from_name'] = sanitize_text_field((string) ($in['from_name'] ?? ''));
        $email = sanitize_email((string) ($in['from_email'] ?? ''));
        $out['from_email'] = is_email($email) ? $email : (string) $old['from_email'];
        $out['host'] = sanitize_text_field((string) ($in['host'] ?? 'smtp-relay.brevo.com'));
        $out['port'] = max(1, min(65535, (int) ($in['port'] ?? 587)));
        $enc = sanitize_key((string) ($in['encryption'] ?? 'tls'));
        $out['encryption'] = in_array($enc, ['tls', 'ssl', 'none'], true) ? $enc : 'tls';
        $out['username'] = sanitize_text_field((string) ($in['username'] ?? ''));
        $pw = isset($in['password']) ? (string) $in['password'] : '';
        // Blank means keep the stored password. Never trim interior characters.
        $out['password'] = $pw !== '' ? $pw : (string) ($old['password'] ?? '');
        $route = sanitize_key((string) ($in['route_mode'] ?? 'direct_primary'));
        $out['route_mode'] = in_array($route, ['direct_primary', 'brevo_primary'], true) ? $route : 'direct_primary';
        $bounce = sanitize_email((string) ($in['bounce_email'] ?? ''));
        $out['bounce_email'] = is_email($bounce) ? $bounce : '';
        $out['migrated_from_fluent'] = !empty($old['migrated_from_fluent']) ? 1 : 0;
        self::$settings = null;
        return $out;
    }

    public static function filter_from_email(string $email): string
    {
        $s = self::settings();
        if (empty($s['enabled']) || empty($s['force_from'])) {
            return $email;
        }
        $from = sanitize_email((string) $s['from_email']);
        if (!is_email($from)) {
            return $email;
        }
        return (string) apply_filters('sv_mailer_from_email', $from);
    }

    public static function filter_from_name(string $name): string
    {
        $s = self::settings();
        if (empty($s['enabled']) || empty($s['force_from'])) {
            return $name;
        }
        $from = trim((string) $s['from_name']);
        if ($from === '') {
            return $name;
        }
        return (string) apply_filters('sv_mailer_from_name', $from);
    }

    /**
     * Envelope Sender (Return-Path) for direct delivery.
     *
     * Uses the bounce_email setting when set; otherwise derives
     * bounces@mail.{domain} from the From address domain (falling
     * back to the site host), so no production domain is baked in.
     * Filter: sv_mailer_bounce_email.
     *
     * @param array<string,mixed> $s Mailer settings.
     */
    public static function bounce_email(array $s): string
    {
        $explicit = sanitize_email((string) ($s['bounce_email'] ?? ''));
        if (is_email($explicit)) {
            return (string) apply_filters('sv_mailer_bounce_email', $explicit);
        }
        $domain = '';
        $from = sanitize_email((string) ($s['from_email'] ?? ''));
        if (is_email($from)) {
            $domain = (string) substr(strrchr($from, '@'), 1);
        }
        if ($domain === '') {
            $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
            $domain = preg_replace('/^www\./', '', $host) ?? '';
        }
        $derived = $domain !== '' ? 'bounces@mail.' . $domain : '';
        return (string) apply_filters('sv_mailer_bounce_email', is_email($derived) ? $derived : '');
    }

    /** @param \PHPMailer\PHPMailer\PHPMailer $phpmailer */
    public static function configure_phpmailer($phpmailer): void
    {
        $s = self::settings();
        if (empty($s['enabled'])) {
            return;
        }
        $host = trim((string) $s['host']);
        if ($host === '') {
            return;
        }
        if ((string) ($s['route_mode'] ?? 'direct_primary') === 'direct_primary') {
            // Primary: local Exim (direct delivery, DKIM-signed; Exim falls
            // back to Brevo on delivery failure). Brevo settings below stay
            // intact as the secondary route.
            $phpmailer->isSMTP();
            $phpmailer->Host = '127.0.0.1';
            $phpmailer->Port = 25;
            $phpmailer->SMTPAuth = false;
            $phpmailer->SMTPSecure = '';
            $phpmailer->SMTPAutoTLS = false;
            $phpmailer->Sender = self::bounce_email($s);
            $fromEmail = sanitize_email((string) $s['from_email']);
            if (is_email($fromEmail) && !empty($s['force_from'])) {
                try {
                    $phpmailer->setFrom($fromEmail, (string) $s['from_name'], false);
                } catch (\Throwable) {
                }
            }
            do_action('sv_mailer_phpmailer', $phpmailer);
            self::inject_tracking($phpmailer, 'direct');
            return;
        }
        $phpmailer->isSMTP();
        $phpmailer->Host = $host;
        $phpmailer->Port = (int) $s['port'];
        $phpmailer->SMTPAuth = !empty($s['auth']);
        $phpmailer->Username = (string) $s['username'];
        $phpmailer->Password = (string) $s['password'];
        $enc = (string) $s['encryption'];
        if ($enc === 'tls') {
            $phpmailer->SMTPSecure = 'tls';
        } elseif ($enc === 'ssl') {
            $phpmailer->SMTPSecure = 'ssl';
        } else {
            $phpmailer->SMTPSecure = '';
            $phpmailer->SMTPAutoTLS = false;
        }
        $fromEmail = sanitize_email((string) $s['from_email']);
        if (is_email($fromEmail) && !empty($s['force_from'])) {
            try {
                $phpmailer->setFrom($fromEmail, (string) $s['from_name'], false);
            } catch (\Throwable) {
                // wp_mail filters still apply; do not break sending.
            }
        }
        /** Filter the configured PHPMailer instance. */
        do_action('sv_mailer_phpmailer', $phpmailer);
        self::inject_tracking($phpmailer, 'brevo');
    }

    /**
     * Per-recipient delivery tracking (v8): register the send, inject the
     * open pixel + click tracking into the HTML body, and pin the
     * Message-ID to the track id so replies/bounces can be matched.
     * Guarded end-to-end: tracking must never break sending.
     */
    private static function inject_tracking($phpmailer, string $route): void
    {
        try {
            $lib = '/home/elajremo/svmail/lib/Tracking.php';
            if (!file_exists($lib)) {
                return;
            }
            foreach ($phpmailer->getCustomHeaders() as $h) {
                if (strcasecmp((string) ($h[0] ?? ''), 'X-SV-NoTrack') === 0) {
                    return;
                }
            }
            $recipients = [];
            foreach (array_merge($phpmailer->getToAddresses(), $phpmailer->getCcAddresses(), $phpmailer->getBccAddresses()) as $a) {
                $addr = strtolower(trim((string) ($a[0] ?? '')));
                if ($addr !== '') {
                    $recipients[] = $addr;
                }
            }
            if ($recipients === []) {
                return;
            }
            require_once $lib;
            $trackId = \Tracking::newTrackId();
            $body = (string) $phpmailer->Body;
            $isHtml = stripos($body, '<html') !== false || stripos($body, '<body') !== false || stripos($body, '<table') !== false || stripos($body, '<p') !== false;
            \Tracking::register([
                'trackId' => $trackId,
                'source' => 'website',
                'sender' => strtolower((string) $phpmailer->From),
                'subject' => (string) $phpmailer->Subject,
                'messageId' => '<' . $trackId . '@skillzversity.com>',
                'recipients' => $recipients,
                'route' => $route,
                'bodyHtml' => $isHtml ? $body : null,
            ]);
            $phpmailer->MessageID = '<' . $trackId . '@skillzversity.com>';
            if ($isHtml) {
                $phpmailer->Body = \Tracking::inject($body, $trackId);
            }
        } catch (\Throwable) {
            // Tracking must never break sending.
        }
    }


    private static function log(string $to, string $subject, string $status, string $error = ''): void
    {
        $s = self::settings();
        if (empty($s['log_enabled'])) {
            return;
        }
        global $wpdb;
        $wpdb->insert(self::table(), [
            'to_email' => substr($to, 0, 255),
            'subject' => substr($subject, 0, 255),
            'status' => $status === 'failed' ? 'failed' : 'sent',
            'error' => $error !== '' ? substr($error, 0, 2000) : null,
            'created_at' => current_time('mysql'),
        ], ['%s', '%s', '%s', '%s', '%s']);
    }

    /** @param array{to?:mixed,subject?:mixed} $mail */
    public static function log_success(array $mail): void
    {
        $to = $mail['to'] ?? '';
        $toStr = is_array($to) ? implode(', ', array_map('strval', $to)) : (string) $to;
        self::log($toStr, (string) ($mail['subject'] ?? ''), 'sent');
    }

    private static bool $fallback_tried = false;

    public static function log_failure(\WP_Error $error): void
    {
        $data = $error->get_error_data();
        $to = '';
        $subject = '';
        if (is_array($data)) {
            $t = $data['to'] ?? '';
            $to = is_array($t) ? implode(', ', array_map('strval', $t)) : (string) $t;
            $subject = (string) ($data['subject'] ?? '');
        }
        $s = self::settings();
        // Secondary route: if local (direct) submission failed, retry once
        // via Brevo so transactional mail is not lost.
        if ((string) ($s['route_mode'] ?? 'direct_primary') === 'direct_primary'
            && !self::$fallback_tried && is_array($data) && $to !== '') {
            self::$fallback_tried = true;
            if (self::resend_via_brevo($data)) {
                self::log($to, $subject, 'sent', 'fallback: brevo after direct failure: ' . $error->get_error_message());
                return;
            }
        }
        self::log($to, $subject, 'failed', $error->get_error_message());
    }

    /** @param array<string,mixed> $data wp_mail_failed mail data. */
    private static function resend_via_brevo(array $data): bool
    {
        $s = self::settings();
        if (trim((string) $s['host']) === '' || trim((string) $s['username']) === '') {
            return false;
        }
        try {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host = (string) $s['host'];
            $mail->Port = (int) $s['port'];
            $mail->SMTPAuth = !empty($s['auth']);
            $mail->Username = (string) $s['username'];
            $mail->Password = (string) $s['password'];
            $enc = (string) $s['encryption'];
            $mail->SMTPSecure = $enc === 'ssl' ? 'ssl' : ($enc === 'tls' ? 'tls' : '');
            if ($enc === 'none') {
                $mail->SMTPAutoTLS = false;
            }
            $fromEmail = sanitize_email((string) $s['from_email']);
            $mail->setFrom(is_email($fromEmail) ? $fromEmail : (string) get_option('admin_email'), (string) $s['from_name'], false);
            $tos = is_array($data['to'] ?? null) ? $data['to'] : [(string) ($data['to'] ?? '')];
            foreach ($tos as $t) {
                $t = trim((string) $t);
                if (is_email($t)) {
                    $mail->addAddress($t);
                }
            }
            if ($mail->getToAddresses() === []) {
                return false;
            }
            $headers = $data['headers'] ?? [];
            $headerLines = is_array($headers) ? $headers : preg_split('/\r\n|\r|\n/', (string) $headers);
            foreach ((array) $headerLines as $line) {
                $line = trim((string) $line);
                if ($line === '' || !str_contains($line, ':')) {
                    continue;
                }
                [$hn, $hv] = array_map('trim', explode(':', $line, 2));
                $key = strtolower($hn);
                if ($key === 'content-type') {
                    if (str_contains(strtolower($hv), 'text/html')) {
                        $mail->isHTML(true);
                    }
                    continue;
                }
                if (in_array($key, ['from', 'to', 'subject', 'mime-version'], true)) {
                    continue;
                }
                if ($key === 'cc' || $key === 'bcc') {
                    foreach (array_map('trim', explode(',', $hv)) as $addr) {
                        if (is_email($addr)) {
                            $key === 'cc' ? $mail->addCC($addr) : $mail->addBCC($addr);
                        }
                    }
                    continue;
                }
                if ($key === 'reply-to' && is_email($hv)) {
                    $mail->addReplyTo($hv);
                    continue;
                }
                $mail->addCustomHeader($hn, $hv);
            }
            $mail->Subject = (string) ($data['subject'] ?? '');
            $mail->Body = (string) ($data['message'] ?? '');
            foreach ((array) ($data['attachments'] ?? []) as $att) {
                if (is_string($att) && is_file($att)) {
                    $mail->addAttachment($att);
                }
            }
            $sent = $mail->send();
            if ($sent) {
                // Brevo fallback bypasses local Exim, so the server-side
                // Sent-copy filter never sees this message. Save the System
                // copy directly so it stays visible in Skillzversity Mail.
                try {
                    $raw = $mail->getSentMIMEMessage();
                    $fromAddr = $mail->From;
                    $mb = 'info';
                    if (is_string($fromAddr) && str_contains($fromAddr, '@')) {
                        $mb = strtolower(substr($fromAddr, 0, strpos($fromAddr, '@')));
                    }
                    $script = '/home/elajremo/svmail/bin/sentcopy.php';
                    if ($raw !== '' && is_file($script) && function_exists('proc_open')) {
                        $proc = proc_open(
                            ['/usr/local/bin/php', $script, 'svsentcopysys', '+' . $mb],
                            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'a'], 2 => ['file', '/dev/null', 'a']],
                            $pipes
                        );
                        if (is_resource($proc)) {
                            fwrite($pipes[0], $raw);
                            fclose($pipes[0]);
                            proc_close($proc);
                        }
                    }
                } catch (\Throwable) {
                    // Never let copy-saving break sending.
                }
            }
            return $sent;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function trim_log(): void
    {
        global $wpdb;
        $days = max(1, (int) apply_filters('sv_mailer_log_retention_days', 30));
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
        $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)", $days));
    }

    public static function admin_menu(): void
    {
        add_options_page(
            __('Skillzversity Mailer', 'sv-mailer'),
            __('SV Mailer', 'sv-mailer'),
            'manage_options',
            'sv-mailer',
            [self::class, 'render_page']
        );
    }

    public static function action_links(array $links): array
    {
        $url = admin_url('options-general.php?page=sv-mailer');
        array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'sv-mailer') . '</a>');
        return $links;
    }

    public static function admin_notices(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || $screen->id !== 'settings_page_sv-mailer') {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flags.
        if (isset($_GET['sv_test'])) {
            $ok = sanitize_key(wp_unslash((string) $_GET['sv_test'])) === 'ok';
            $msg = $ok
                ? __('Test email sent. Check the inbox and the log below.', 'sv-mailer')
                : __('Test email failed. Check the log below for the error.', 'sv-mailer');
            echo '<div class="notice notice-' . ($ok ? 'success' : 'error') . ' is-dismissible"><p>' . esc_html($msg) . '</p></div>';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['sv_cleared'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Email log cleared.', 'sv-mailer') . '</p></div>';
        }
        $s = self::settings();
        if (!empty($s['migrated_from_fluent'])) {
            echo '<div class="notice notice-info"><p>' . esc_html__('Settings were imported from FluentSMTP on activation. Review them, then send a test email before deactivating FluentSMTP.', 'sv-mailer') . '</p></div>';
        }
    }

    public static function handle_test_send(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized.', 'sv-mailer'));
        }
        check_admin_referer('sv_mailer_test');
        $to = isset($_POST['test_to']) ? sanitize_email(wp_unslash((string) $_POST['test_to'])) : '';
        if (!is_email($to)) {
            $to = (string) get_option('admin_email', '');
        }
        $subject = sprintf(
            /* translators: %s: site name */
            __('[%s] SV Mailer test email', 'sv-mailer'),
            get_bloginfo('name')
        );
        $body = sprintf(
            /* translators: %s: date/time */
            __("This is a test email from Skillzversity Mailer.\n\nSent: %s\nIf you received this, SMTP is working.", 'sv-mailer'),
            current_time('mysql')
        );
        $ok = wp_mail($to, $subject, $body);
        wp_safe_redirect(add_query_arg(
            ['page' => 'sv-mailer', 'sv_test' => $ok ? 'ok' : 'fail'],
            admin_url('options-general.php')
        ));
        exit;
    }

    public static function handle_clear_log(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized.', 'sv-mailer'));
        }
        check_admin_referer('sv_mailer_clear_log');
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $wpdb->query("TRUNCATE TABLE {$table}");
        wp_safe_redirect(add_query_arg(
            ['page' => 'sv-mailer', 'sv_cleared' => '1'],
            admin_url('options-general.php')
        ));
        exit;
    }

    private static function field_text(string $key, string $label, string $desc = '', string $type = 'text'): void
    {
        $s = self::settings();
        $val = $key === 'password' ? '' : (string) ($s[$key] ?? '');
        $ph = $key === 'password' && !empty($s['password'])
            ? __('Leave blank to keep current password', 'sv-mailer')
            : '';
        echo '<tr><th scope="row"><label for="svm-' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
        echo '<input type="' . esc_attr($type) . '" id="svm-' . esc_attr($key) . '" name="' . esc_attr(self::OPTION . '[' . $key . ']') . '" value="' . esc_attr($val) . '" class="regular-text" placeholder="' . esc_attr($ph) . '" autocomplete="off">';
        if ($desc !== '') {
            echo '<p class="description">' . esc_html($desc) . '</p>';
        }
        echo '</td></tr>';
    }

    private static function field_checkbox(string $key, string $label, string $desc = ''): void
    {
        $s = self::settings();
        echo '<tr><th scope="row">' . esc_html($label) . '</th><td><label>';
        echo '<input type="checkbox" name="' . esc_attr(self::OPTION . '[' . $key . ']') . '" value="1" ' . checked(!empty($s[$key]), true, false) . '> ';
        echo esc_html($desc !== '' ? $desc : $label) . '</label></td></tr>';
    }

    public static function render_page(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Unauthorized.', 'sv-mailer'));
        }
        $s = self::settings();
        global $wpdb;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- pagination only.
        $paged = isset($_GET['log_page']) ? max(1, (int) $_GET['log_page']) : 1;
        $perPage = 20;
        $offset = ($paged - 1) * $perPage;
        $table = self::table();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $perPage, $offset));
        $pages = max(1, (int) ceil($total / $perPage));
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Skillzversity Mailer', 'sv-mailer'); ?></h1>
            <p><?php esc_html_e('Primary route: direct server mail via local Exim (DKIM-signed). Secondary: Brevo SMTP fallback. Replaces FluentSMTP.', 'sv-mailer'); ?></p>
            <form method="post" action="options.php">
                <?php settings_fields('sv_mailer'); ?>
                <table class="form-table" role="presentation">
                    <?php
                    self::field_checkbox('enabled', __('Enable SMTP', 'sv-mailer'), __('Route wp_mail through the SMTP server below.', 'sv-mailer'));
                    self::field_checkbox('force_from', __('Force From', 'sv-mailer'), __('Override the From name/email on all outgoing mail.', 'sv-mailer'));
                    self::field_text('from_name', __('From name', 'sv-mailer'));
                    self::field_text('from_email', __('From email', 'sv-mailer'), '', 'email');
                    self::field_text('bounce_email', __('Bounce email (Sender)', 'sv-mailer'), __('Envelope Return-Path for direct delivery. Leave empty to derive bounces@mail.your-domain from the From address.', 'sv-mailer'), 'email');
                    ?>
                    <tr><th scope="row"><label for="svm-route-mode"><?php esc_html_e('Mail route', 'sv-mailer'); ?></label></th><td>
                        <select id="svm-route-mode" name="<?php echo esc_attr(self::OPTION . '[route_mode]'); ?>">
                            <?php foreach (['direct_primary' => __('Direct server mail (primary), Brevo fallback', 'sv-mailer'), 'brevo_primary' => __('Brevo (primary)', 'sv-mailer')] as $v => $l) : ?>
                                <option value="<?php echo esc_attr($v); ?>" <?php selected((string) ($s['route_mode'] ?? 'direct_primary'), $v); ?>><?php echo esc_html($l); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php esc_html_e('Kill-switch: switch to Brevo (primary) here to revert instantly. Server-level kill-switch: touch /etc/exim.brevo_primary.enabled', 'sv-mailer'); ?></p></td></tr>
                    <?php
                    self::field_text('host', __('SMTP host (Brevo fallback)', 'sv-mailer'));
                    self::field_text('port', __('SMTP port', 'sv-mailer'), __('587 for TLS, 465 for SSL.', 'sv-mailer'), 'number');
                    ?>
                    <tr><th scope="row"><label for="svm-encryption"><?php esc_html_e('Encryption', 'sv-mailer'); ?></label></th><td>
                        <select id="svm-encryption" name="<?php echo esc_attr(self::OPTION . '[encryption]'); ?>">
                            <?php foreach (['tls' => 'TLS', 'ssl' => 'SSL', 'none' => __('None', 'sv-mailer')] as $v => $l) : ?>
                                <option value="<?php echo esc_attr($v); ?>" <?php selected((string) $s['encryption'], $v); ?>><?php echo esc_html($l); ?></option>
                            <?php endforeach; ?>
                        </select></td></tr>
                    <?php
                    self::field_checkbox('auth', __('SMTP authentication', 'sv-mailer'), __('Authenticate with username/password.', 'sv-mailer'));
                    self::field_text('username', __('SMTP username', 'sv-mailer'));
                    self::field_text('password', __('SMTP password', 'sv-mailer'), __('Stored in the options table. Leave blank to keep the current password.', 'sv-mailer'), 'password');
                    self::field_checkbox('log_enabled', __('Email log', 'sv-mailer'), __('Log sent/failed mail (kept 30 days).', 'sv-mailer'));
                    ?>
                </table>
                <?php submit_button(); ?>
            </form>

            <h2><?php esc_html_e('Send a test email', 'sv-mailer'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="sv_mailer_test">
                <?php wp_nonce_field('sv_mailer_test'); ?>
                <label for="svm-test-to"><?php esc_html_e('Send to', 'sv-mailer'); ?></label>
                <input type="email" id="svm-test-to" name="test_to" class="regular-text" value="<?php echo esc_attr((string) get_option('admin_email', '')); ?>">
                <?php submit_button(__('Send test email', 'sv-mailer'), 'secondary', 'submit', false); ?>
            </form>

            <h2><?php esc_html_e('Email log', 'sv-mailer'); ?></h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:12px">
                <input type="hidden" name="action" value="sv_mailer_clear_log">
                <?php wp_nonce_field('sv_mailer_clear_log'); ?>
                <?php submit_button(__('Clear log', 'sv-mailer'), 'delete', 'submit', false); ?>
            </form>
            <table class="widefat striped">
                <thead><tr>
                    <th><?php esc_html_e('Date', 'sv-mailer'); ?></th>
                    <th><?php esc_html_e('To', 'sv-mailer'); ?></th>
                    <th><?php esc_html_e('Subject', 'sv-mailer'); ?></th>
                    <th><?php esc_html_e('Status', 'sv-mailer'); ?></th>
                    <th><?php esc_html_e('Error', 'sv-mailer'); ?></th>
                </tr></thead>
                <tbody>
                <?php if (!$rows) : ?>
                    <tr><td colspan="5"><?php esc_html_e('No log entries yet.', 'sv-mailer'); ?></td></tr>
                <?php else : foreach ($rows as $r) : ?>
                    <tr>
                        <td><?php echo esc_html((string) $r->created_at); ?></td>
                        <td><?php echo esc_html((string) $r->to_email); ?></td>
                        <td><?php echo esc_html((string) $r->subject); ?></td>
                        <td><?php echo esc_html((string) $r->status); ?></td>
                        <td><?php echo esc_html((string) ($r->error ?? '')); ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
            <?php if ($pages > 1) : ?>
                <p>
                <?php for ($i = 1; $i <= $pages; $i++) :
                    $url = add_query_arg(['page' => 'sv-mailer', 'log_page' => $i], admin_url('options-general.php'));
                    if ($i === $paged) {
                        echo '<strong>' . esc_html((string) $i) . '</strong> ';
                    } else {
                        echo '<a href="' . esc_url($url) . '">' . esc_html((string) $i) . '</a> ';
                    }
                endfor; ?>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }
}

register_activation_hook(__FILE__, [Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [Plugin::class, 'deactivate']);
Plugin::init();
