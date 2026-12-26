<?php
/**
 * Skillzversity transactional email design system.
 *
 * One professional shell for every transactional email: branded header,
 * clear headline, short left-aligned body, one primary call to action,
 * tidy detail tables, support line, and a complete footer. Every HTML
 * email ships with an equally professional plain-text alternative.
 *
 * Brand palette mirrors the theme (style.css): navy #0A1F44,
 * blue #0B3DFF, orange #FF7A00, warm background #FBFAF6.
 */

declare(strict_types=1);

namespace Skillzversity\Mailer;

defined('ABSPATH') || exit;

final class EmailDesign
{
    public const NAVY = '#0A1F44';
    public const BLUE = '#0B3DFF';
    public const ORANGE = '#FF7A00';
    public const BG = '#FBFAF6';
    public const TEXT = '#101828';
    public const MUTED = '#57606E';
    public const BORDER = '#E8E3D8';
    public const SUPPORT_EMAIL = 'support@skillzversity.com';
    public const INFO_EMAIL = 'info@skillzversity.com';
    public const SALES_EMAIL = 'sales@skillzversity.com';
    public const TELEGRAM_URL = 'https://t.me/+BQioNHPw1a03ZDM0';
    public const TAGLINE = 'Learn the skills the future pays for.';

    /** Verified social/community profiles (match theme footer, checked 2026-12-15). */
    public const SOCIALS = [
        ['name' => 'Facebook',  'url' => 'https://www.facebook.com/skillzversity',          'icon' => 'facebook.png'],
        ['name' => 'Instagram', 'url' => 'https://www.instagram.com/skillzversity_/',        'icon' => 'instagram.png'],
        ['name' => 'X',         'url' => 'https://x.com/SKILLZVERS36774',                    'icon' => 'x.png'],
        ['name' => 'LinkedIn',  'url' => 'https://www.linkedin.com/company/skillzversity/',  'icon' => 'linkedin.png'],
        ['name' => 'YouTube',   'url' => 'https://www.youtube.com/@skillzversity-on',        'icon' => 'youtube.png'],
        ['name' => 'Telegram',  'url' => 'https://t.me/+BQioNHPw1a03ZDM0',                   'icon' => 'telegram.png'],
        ['name' => 'Discord',   'url' => 'https://discord.gg/GhXTtCu7x',                     'icon' => 'discord.png'],
    ];

    public static function social_icons_html(): string
    {
        // Icons hosted on the mail subdomain (direct origin, no CDN cache
        // layer) so they load reliably in the mail-app preview and in
        // recipients' mail clients alike. Text labels under each icon keep
        // the row readable when a mail app blocks images.
        $base = 'https://mail.skillzversity.com/app/icons/social/';
        $cells = '';
        foreach (self::SOCIALS as $social) {
            $cells .= '<td align="center" style="padding:0 3px;text-align:center;"><a href="' . esc_url($social['url']) . '" target="_blank" style="text-decoration:none;">'
                . '<img src="' . esc_url($base . $social['icon']) . '" width="36" height="36" alt="" style="display:block;margin:0 auto;width:36px;height:36px;border:0;border-radius:50%;">'
                . '<span style="display:block;margin-top:4px;font-size:9px;line-height:1.3;color:#dbe4f5;">' . esc_html($social['name']) . '</span>'
                . '</a></td>';
        }
        return '<table role="presentation" cellpadding="0" cellspacing="0" align="center" style="margin:0 auto;"><tr>' . $cells . '</tr></table>';
    }

    /** Signed one-click unsubscribe URL for a recipient. */
    public static function unsubscribe_url(string $email = ''): string
    {
        $email = strtolower(trim($email));
        if ($email === '' || !is_email($email)) {
            return home_url('/unsubscribe/');
        }
        $token = hash_hmac('sha256', $email, wp_salt());
        return add_query_arg(['e' => rawurlencode($email), 't' => $token], home_url('/unsubscribe/'));
    }

    public static function register_unsubscribe_endpoint(): void
    {
        add_rewrite_rule('^unsubscribe/?$', 'index.php?sv_unsubscribe=1', 'top');
    }

    public static function unsubscribe_query_vars($vars)
    {
        $vars[] = 'sv_unsubscribe';
        return $vars;
    }

    /** Apply an unsubscribe: newsletter list + marketing opt-out flag. */
    public static function apply_unsubscribe(string $email): void
    {
        global $wpdb;
        $email = strtolower(trim($email));
        $table = $wpdb->prefix . 'sv_subscribers';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) {
            $wpdb->update($table, ['status' => 'unsubscribed'], ['email' => $email], ['%s'], ['%s']);
        }
        $user = get_user_by('email', $email);
        if ($user) {
            update_user_meta((int) $user->ID, 'sv_marketing_optout', 1);
        }
    }

    public static function handle_unsubscribe(): void
    {
        if (!get_query_var('sv_unsubscribe')) {
            return;
        }
        $email = isset($_REQUEST['e']) ? sanitize_email(wp_unslash($_REQUEST['e'])) : '';
        $token = isset($_REQUEST['t']) ? sanitize_text_field(wp_unslash($_REQUEST['t'])) : '';
        $valid = $email !== '' && is_email($email) && hash_equals(hash_hmac('sha256', strtolower($email), wp_salt()), $token);
        $done = false;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if ($valid) {
                self::apply_unsubscribe($email);
                $done = true;
            } elseif ($email !== '' && is_email($email) && isset($_POST['sv_unsub_nonce']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['sv_unsub_nonce'])), 'sv_unsubscribe')) {
                self::apply_unsubscribe($email);
                $done = true;
            }
        }
        status_header(200);
        nocache_headers();
        $title = $done ? 'You have been unsubscribed' : 'Unsubscribe from Skillzversity emails';
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html($title) . ' — Skillzversity</title></head>';
        echo '<body style="margin:0;padding:40px 16px;background:#f4f6fb;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#16233c;">';
        echo '<div style="max-width:520px;margin:0 auto;background:#ffffff;border:1px solid #e3e8f2;border-radius:12px;padding:32px;">';
        echo '<p style="margin:0 0 6px;font-size:13px;font-weight:700;letter-spacing:.4px;color:#0b3dff;">SKILLZVERSITY</p>';
        if ($done) {
            echo '<h1 style="margin:0 0 12px;font-size:22px;">You have been unsubscribed</h1>';
            echo '<p style="font-size:15px;line-height:1.6;">' . esc_html($email) . ' will no longer receive Skillzversity marketing emails or newsletters. Important account emails (orders, password resets, course access) will still be sent when needed.</p>';
            echo '<p style="font-size:15px;line-height:1.6;">Changed your mind? You can resubscribe any time at <a href="' . esc_url(home_url('/')) . '" style="color:#0b3dff;">skillzversity.com</a>.</p>';
        } else {
            echo '<h1 style="margin:0 0 12px;font-size:22px;">Unsubscribe from Skillzversity emails</h1>';
            echo '<p style="font-size:15px;line-height:1.6;">Enter the email address you want to unsubscribe from Skillzversity marketing emails and newsletters. Important account emails (orders, password resets, course access) will still be sent when needed.</p>';
            echo '<form method="post" action="' . esc_url(home_url('/unsubscribe/')) . '">';
            echo '<input type="email" name="e" required value="' . esc_attr($email) . '" placeholder="you@example.com" style="width:100%;box-sizing:border-box;padding:12px;border:1px solid #c9d3e6;border-radius:8px;font-size:15px;margin:8px 0 14px;">';
            echo '<input type="hidden" name="t" value="' . esc_attr($token) . '">';
            echo wp_nonce_field('sv_unsubscribe', 'sv_unsub_nonce', true, false);
            echo '<button type="submit" style="background:#0b3dff;color:#ffffff;border:0;border-radius:8px;padding:12px 26px;font-size:15px;font-weight:600;cursor:pointer;">Unsubscribe</button>';
            echo '</form>';
        }
        echo '</div></body></html>';
        exit;
    }

    /** Rich professional footer shared by the shell and WooCommerce templates. */
    public static function footer_html(string $why, string $recipient = ''): string
    {
        $link = 'color:#dbe4f5;text-decoration:none;';
        return '<p style="margin:0 0 4px;font-size:15px;font-weight:700;color:#ffffff;">Skillzversity</p>'
            . '<p style="margin:0 0 14px;font-size:13px;line-height:1.6;color:#dbe4f5;">' . self::TAGLINE . '</p>'
            . '<p style="margin:0 0 4px;font-size:13px;line-height:1.7;color:#dbe4f5;">Online, serving learners worldwide</p>'
            . '<p style="margin:0 0 4px;font-size:13px;line-height:1.7;color:#dbe4f5;">Student support: <a href="mailto:' . self::SUPPORT_EMAIL . '" style="' . $link . '">' . self::SUPPORT_EMAIL . '</a></p>'
            . '<p style="margin:0 0 4px;font-size:13px;line-height:1.7;color:#dbe4f5;">General enquiries: <a href="mailto:' . self::INFO_EMAIL . '" style="' . $link . '">' . self::INFO_EMAIL . '</a> &nbsp;·&nbsp; Partnerships: <a href="mailto:' . self::SALES_EMAIL . '" style="' . $link . '">' . self::SALES_EMAIL . '</a></p>'
            . '<p style="margin:0 0 4px;font-size:13px;line-height:1.7;color:#dbe4f5;"><a href="' . esc_url(home_url('/')) . '" style="' . $link . '">skillzversity.com</a> &nbsp;·&nbsp; <a href="' . esc_url(home_url('/courses/')) . '" style="' . $link . '">Browse courses</a></p>'
            . '<div style="margin:16px 0 6px;">' . self::social_icons_html() . '</div>'
            . '<p style="margin:0 0 14px;font-size:12px;line-height:1.6;color:#93a5c4;text-align:center;">Follow Skillzversity and join the community</p>'
            . '<p style="margin:0 0 10px;font-size:12px;line-height:1.6;color:#93a5c4;">' . esc_html($why) . '</p>'
            . '<p style="margin:0 0 14px;"><a href="' . esc_url(self::unsubscribe_url($recipient)) . '" style="color:#dbe4f5;text-decoration:underline;">Unsubscribe</a></p>'
            . '<p style="margin:0;font-size:12px;line-height:1.6;color:#93a5c4;">© ' . esc_html(gmdate('Y')) . ' Skillzversity. All rights reserved.</p>';
    }

    /** Plain-text footer with the same contacts and links. */
    public static function footer_text(string $why, string $recipient = ''): string
    {
        $lines = [
            'Skillzversity, ' . self::TAGLINE,
            'Online, serving learners worldwide',
            'Student support: ' . self::SUPPORT_EMAIL,
            'General enquiries: ' . self::INFO_EMAIL,
            'Partnerships: ' . self::SALES_EMAIL,
            
            'Website: ' . home_url('/'),
            'Courses: ' . home_url('/courses/'),
            '',
            'Follow Skillzversity and join the community:',
        ];
        foreach (self::SOCIALS as $social) {
            $lines[] = $social['name'] . ': ' . $social['url'];
        }
        $lines[] = '';
        $lines[] = $why;
        $lines[] = 'Unsubscribe from marketing emails: ' . self::unsubscribe_url($recipient);
        $lines[] = '© ' . gmdate('Y') . ' Skillzversity. All rights reserved.';
        return implode("\n", $lines);
    }

    /** Plain-text alternative queued for the next phpmailer_init. */
    private static string $pending_alt = '';

    public static function register(): void
    {
        add_action('phpmailer_init', [self::class, 'apply_alt_body'], 30);
        add_filter('wp_mail', [self::class, 'ensure_signature'], 99);
        add_action('init', [self::class, 'register_unsubscribe_endpoint']);
        add_filter('query_vars', [self::class, 'unsubscribe_query_vars']);
        add_action('template_redirect', [self::class, 'handle_unsubscribe']);

        // Password reset (WordPress core).
        add_filter('retrieve_password_title', [self::class, 'password_reset_subject'], 10, 3);
        add_filter('retrieve_password_message', [self::class, 'password_reset_message'], 10, 4);

        // New account (WordPress core notifications).
        add_filter('wp_new_user_notification_email', [self::class, 'new_user_email'], 10, 3);
        add_filter('wp_new_user_notification_email_admin', [self::class, 'new_user_email_admin'], 10, 3);

        // WooCommerce: multipart + professional subjects/headings.
        foreach (['new_order', 'customer_processing_order', 'customer_completed_order', 'customer_refunded_order', 'customer_on_hold_order', 'customer_invoice', 'customer_note', 'customer_new_account', 'customer_reset_password'] as $id) {
            add_filter("option_woocommerce_{$id}_settings", [self::class, 'force_multipart']);
        }
        add_filter('woocommerce_email_subject_customer_processing_order', [self::class, 'subject_processing'], 10, 2);
        add_filter('woocommerce_email_subject_customer_completed_order', [self::class, 'subject_completed'], 10, 2);
        add_filter('woocommerce_email_subject_new_order', [self::class, 'subject_new_order'], 10, 2);
        add_filter('woocommerce_email_subject_customer_refunded_order', [self::class, 'subject_refunded'], 10, 2);
        add_filter('woocommerce_email_heading_customer_processing_order', static fn() => 'Your order is confirmed');
        add_filter('woocommerce_email_heading_customer_completed_order', static fn() => 'Your order is complete');
        add_filter('woocommerce_email_heading_new_order', [self::class, 'heading_new_order'], 10, 2);
        add_filter('woocommerce_email_heading_customer_refunded_order', [self::class, 'heading_refunded'], 10, 2);
        add_filter('woocommerce_email_footer_text', [self::class, 'woo_footer_text'], 10, 2);
        foreach (['customer_processing_order', 'customer_completed_order', 'customer_refunded_order', 'new_order'] as $id) {
            add_filter("woocommerce_email_additional_content_{$id}", static fn() => '');
        }
    }

    public static function force_multipart($settings)
    {
        $settings = is_array($settings) ? $settings : [];
        $settings['email_type'] = 'multipart';
        return $settings;
    }

    // -----------------------------------------------------------------
    // Brand helpers
    // -----------------------------------------------------------------

    public static function logo_url(bool $light = true): string
    {
        if ($light) {
            // Mail-host copy (direct origin, web-optimised) — same reason as
            // the social icons: reliable loads in every mail client.
            return 'https://mail.skillzversity.com/app/icons/social/logo-lockup-dark.png';
        }
        $file = 'logo-lockup-light.png';
        $path = get_stylesheet_directory() . '/assets/img/' . $file;
        if (file_exists($path)) {
            return set_url_scheme(get_stylesheet_directory_uri() . '/assets/img/' . $file, 'https');
        }
        $icon = get_site_icon_url(256);
        return $icon ? (string) $icon : '';
    }

    private static function first_name($user): string
    {
        if (!$user) {
            return '';
        }
        $first = trim((string) ($user->first_name ?? ''));
        if ($first !== '') {
            return $first;
        }
        $display = trim((string) ($user->display_name ?? ''));
        $parts = preg_split('/\s+/', $display);
        return $parts ? (string) $parts[0] : '';
    }

    // -----------------------------------------------------------------
    // Shared shell
    // -----------------------------------------------------------------

    /**
     * Render the branded HTML shell.
     *
     * @param array{preheader?:string,heading:string,body:string,cta_url?:string,cta_label?:string,details?:string,why?:string,signoff?:string} $args
     */
    public static function shell(array $args): string
    {
        $preheader = (string) ($args['preheader'] ?? '');
        $heading = (string) ($args['heading'] ?? '');
        $body = (string) ($args['body'] ?? '');
        $cta_url = (string) ($args['cta_url'] ?? '');
        $cta_label = (string) ($args['cta_label'] ?? '');
        $details = (string) ($args['details'] ?? '');
        $why = (string) ($args['why'] ?? 'You are receiving this email because of activity on your Skillzversity account.');
        $signoff = (string) ($args['signoff'] ?? 'Team Skillzversity');

        $logo = self::logo_url(true);
        $logo_html = $logo !== ''
            ? '<img src="' . esc_url($logo) . '" alt="Skillzversity" width="180" style="display:block;height:auto;width:180px;max-width:180px;border:0;">'
            : '<span style="font-size:22px;font-weight:700;color:#ffffff;letter-spacing:.2px;">Skillzversity</span>';

        $cta_html = '';
        if ($cta_url !== '' && $cta_label !== '') {
            $cta_html = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:26px 0 8px;"><tr>'
                . '<td style="border-radius:8px;background:' . self::BLUE . ';">'
                . '<a href="' . esc_url($cta_url) . '" target="_blank" style="display:inline-block;padding:13px 28px;font-size:15px;font-weight:600;color:#ffffff;text-decoration:none;border-radius:8px;">' . esc_html($cta_label) . '</a>'
                . '</td></tr></table>'
                . '<p style="margin:10px 0 0;font-size:13px;line-height:1.6;color:' . self::MUTED . ';">Button not working? Copy and paste this link into your browser:<br>'
                . '<a href="' . esc_url($cta_url) . '" style="color:' . self::BLUE . ';word-break:break-all;">' . esc_html($cta_url) . '</a></p>';
        }

        $details_html = $details !== '' ? '<div style="margin:22px 0 4px;">' . $details . '</div>' : '';

        return '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">'
            . '<html xmlns="http://www.w3.org/1999/xhtml" lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light dark"><meta name="supported-color-schemes" content="light dark"><title>' . esc_html($heading) . '</title><style>@media only screen and (max-width:640px){.sv-body{padding:18px 14px 6px !important;}.sv-head,.sv-foot{padding:16px 14px !important;}}</style></head>'
            . '<body style="margin:0;padding:0;background:' . self::BG . ';">'
            . ($preheader !== '' ? '<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">' . esc_html($preheader) . '</div>' : '')
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . self::BG . ';"><tr><td align="center" style="padding:0;">'
            . '<table role="presentation" width="680" cellpadding="0" cellspacing="0" class="sv-card" style="width:100%;max-width:680px;background:#ffffff;overflow:hidden;">'
            // Header
            . '<tr><td class="sv-head" style="background:' . self::NAVY . ';padding:20px 24px;">' . $logo_html . '</td></tr>'
            . '<tr><td style="height:3px;line-height:3px;font-size:3px;background:' . self::ORANGE . ';">&nbsp;</td></tr>'
            // Body
            . '<tr><td class="sv-body" style="padding:24px 24px 8px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;color:' . self::TEXT . ';">'
            . '<h1 style="margin:0 0 16px;font-size:22px;line-height:1.3;font-weight:700;color:' . self::NAVY . ';">' . esc_html($heading) . '</h1>'
            . '<div style="font-size:15px;line-height:1.65;">' . $body . '</div>'
            . $details_html
            . $cta_html
            . '<p style="margin:26px 0 0;font-size:15px;line-height:1.65;">Questions? Reply to this email or write to us at <a href="mailto:' . self::SUPPORT_EMAIL . '" style="color:' . self::BLUE . ';">' . self::SUPPORT_EMAIL . '</a>, we are happy to help.</p>'
            . '<p style="margin:18px 0 26px;font-size:15px;line-height:1.65;">Warm regards,<br>' . esc_html(str_replace('*', '', $signoff)) . '</p>'
            . '</td></tr>'
            // Footer
            . '<tr><td class="sv-foot" style="background:' . self::NAVY . ';padding:20px 24px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;">'
            . self::footer_html($why, (string) ($args['recipient'] ?? ''))
            . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    /** Professional plain-text counterpart of the shell. */
    public static function plain(array $args): string
    {
        $heading = (string) ($args['heading'] ?? '');
        $body_text = trim((string) ($args['body_text'] ?? ''));
        $cta_url = (string) ($args['cta_url'] ?? '');
        $cta_label = (string) ($args['cta_label'] ?? '');
        $details_text = trim((string) ($args['details_text'] ?? ''));
        $why = (string) ($args['why'] ?? 'You are receiving this email because of activity on your Skillzversity account.');
        $signoff = (string) ($args['signoff'] ?? 'Team Skillzversity');

        $lines = ['SKILLZVERSITY', self::TAGLINE, '', $heading, str_repeat('-', max(3, strlen($heading))), '', $body_text];
        if ($details_text !== '') {
            $lines[] = '';
            $lines[] = $details_text;
        }
        if ($cta_url !== '' && $cta_label !== '') {
            $lines[] = '';
            $lines[] = $cta_label . ':';
            $lines[] = $cta_url;
        }
        $lines[] = '';
        $lines[] = 'Questions? Reply to this email or write to us at ' . self::SUPPORT_EMAIL . ', we are happy to help.';
        $lines[] = '';
        $lines[] = 'Warm regards,';
        $lines[] = $signoff;
        $lines[] = '';
        $lines[] = str_repeat('-', 48);
        $lines[] = self::footer_text($why, (string) ($args['recipient'] ?? ''));
        return implode("\n", $lines) . "\n";
    }

    /** Tidy details table (label/value rows) for HTML emails. */
    public static function details_table(array $rows): string
    {
        $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid ' . self::BORDER . ';border-radius:8px;overflow:hidden;">';
        $i = 0;
        foreach ($rows as $label => $value) {
            $bg = ($i % 2 === 0) ? '#ffffff' : '#FBFAF6';
            $html .= '<tr>'
                . '<td style="padding:11px 16px;background:' . $bg . ';font-size:13px;font-weight:600;color:' . self::MUTED . ';width:38%;vertical-align:top;">' . esc_html((string) $label) . '</td>'
                . '<td style="padding:11px 16px;background:' . $bg . ';font-size:14px;color:' . self::TEXT . ';vertical-align:top;">' . $value . '</td>'
                . '</tr>';
            $i++;
        }
        return $html . '</table>';
    }

    public static function details_text(array $rows): string
    {
        $out = [];
        foreach ($rows as $label => $value) {
            $out[] = $label . ': ' . trim(wp_strip_all_tags((string) $value));
        }
        return implode("\n", $out);
    }

    /** Queue a plain-text alternative for the mail about to be sent. */
    public static function queue_alt(string $text): void
    {
        self::$pending_alt = $text;
    }

    public static function apply_alt_body($phpmailer): void
    {
        if (self::$pending_alt !== '') {
            $phpmailer->AltBody = self::$pending_alt;
            self::$pending_alt = '';
        }
    }


    /**
     * Guarantee the signature card on every outgoing Skillzversity email.
     * Any wp_mail message that does not already carry the branded footer
     * (detected via the hosted icon path) is wrapped in the design shell,
     * or has the footer injected when it is a full HTML document.
     */
    /** First recipient address from wp_mail atts (lowercased, '' when none). */
    private static function recipient_from_atts(array $atts): string
    {
        $to_raw = $atts['to'] ?? '';
        $recipient = '';
        if (is_array($to_raw)) {
            $recipient = (string) reset($to_raw);
        } elseif (is_string($to_raw)) {
            $recipient = trim(explode(',', $to_raw)[0]);
        }
        if (preg_match('/<([^>]+)>/', $recipient, $m)) {
            $recipient = $m[1];
        }
        return strtolower(trim($recipient));
    }

    public static function ensure_signature($atts)
    {
        if (!is_array($atts) || empty($atts['message'])) {
            return $atts;
        }
        $message = (string) $atts['message'];
        if (strpos($message, 'uploads/email-icons') !== false) {
            // Already carries the signature card. Still guarantee the
            // List-Unsubscribe headers and a signed footer link (A-3):
            // branded templates built without a recipient would
            // otherwise ship a tokenless unsubscribe link and no
            // one-click headers.
            $recipient = self::recipient_from_atts($atts);
            if ($recipient !== '' && is_email($recipient)) {
                $bare = home_url('/unsubscribe/');
                $atts['message'] = str_replace(
                    'href="' . $bare . '"',
                    'href="' . esc_url(self::unsubscribe_url($recipient)) . '"',
                    $message
                );
                $headers = $atts['headers'] ?? [];
                if (is_string($headers)) {
                    $headers = array_filter(array_map('trim', explode("\n", $headers)));
                }
                $headers = array_values((array) $headers);
                $has_unsub = false;
                foreach ($headers as $h) {
                    if (stripos((string) $h, 'List-Unsubscribe:') === 0) {
                        $has_unsub = true;
                        break;
                    }
                }
                if (!$has_unsub) {
                    $headers[] = 'List-Unsubscribe: <' . self::unsubscribe_url($recipient) . '>, <mailto:' . self::SUPPORT_EMAIL . '?subject=Unsubscribe>';
                    $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
                    $atts['headers'] = $headers;
                }
            }
            return $atts;
        }
        $subject = (string) ($atts['subject'] ?? 'Skillzversity');
        $heading = trim(preg_replace('/^\[[^\]]+\]\s*/', '', $subject));
        if ($heading === '') {
            $heading = 'Skillzversity';
        }
        $why = 'You are receiving this email from Skillzversity.';
        $recipient = self::recipient_from_atts($atts);
        $is_full_doc = stripos($message, '<html') !== false || stripos($message, '<!DOCTYPE') !== false;
        if ($is_full_doc) {
            $footer = '<div class="sv-foot" style="background:' . self::NAVY . ';padding:20px 24px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;">' . self::footer_html($why, $recipient) . '</div>';
            $pos = stripos($message, '</body>');
            $atts['message'] = $pos === false ? $message . $footer : substr($message, 0, $pos) . $footer . substr($message, $pos);
            return $atts;
        }
        // No literal asterisks in outgoing mail: unwrap markdown bold.
        $message = (string) preg_replace('/\*\*(.+?)\*\*/s', '$1', $message);
        $is_html = stripos($message, '<p') !== false || stripos($message, '<div') !== false || stripos($message, '<a ') !== false || stripos($message, '<br') !== false;
        if ($is_html) {
            $body = $message;
            $plain = trim(html_entity_decode(wp_strip_all_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", $message)), ENT_QUOTES, 'UTF-8'));
        } else {
            $plain = trim($message);
            $paras = preg_split("/\n\s*\n/", $plain);
            $body = '';
            foreach ($paras as $para) {
                $para = trim($para);
                if ($para !== '') {
                    $body .= '<p style="margin:0 0 14px;">' . nl2br(esc_html($para)) . '</p>';
                }
            }
            // Make bare URLs clickable in the HTML version.
            $body = preg_replace('#(?<!href=")(https?://[^\s<]+)#', '<a href="$1" style="color:' . self::BLUE . ';">$1</a>', $body);
        }
        $args = [
            'preheader' => $heading,
            'heading' => $heading,
            'body' => $body,
            'body_text' => $plain,
            'why' => $why,
            'recipient' => $recipient,
        ];
        self::queue_alt(self::plain($args));
        $headers = $atts['headers'] ?? [];
        if (is_string($headers)) {
            $headers = array_filter(array_map('trim', explode("\n", $headers)));
        }
        $headers = array_values(array_filter((array) $headers, static fn($h) => stripos((string) $h, 'Content-Type:') !== 0));
        $headers[] = 'Content-Type: text/html; charset=UTF-8';
        $headers[] = 'List-Unsubscribe: <' . self::unsubscribe_url($recipient) . '>, <mailto:' . self::SUPPORT_EMAIL . '?subject=Unsubscribe>';
        $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        $atts['headers'] = $headers;
        $atts['message'] = self::shell($args);
        return $atts;
    }

    /**
     * Send a branded multipart email.
     *
     * @param array{preheader?:string,heading:string,body:string,body_text:string,cta_url?:string,cta_label?:string,details_rows?:array,why?:string,signoff?:string} $args
     */
    public static function send(string $to, string $subject, array $args): bool
    {
        $rows = $args['details_rows'] ?? [];
        if ($rows) {
            $args['details'] = self::details_table($rows);
            $args['details_text'] = self::details_text($rows);
        }
        $args['recipient'] = strtolower(trim($to));
        self::queue_alt(self::plain($args));
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'List-Unsubscribe: <' . self::unsubscribe_url($to) . '>, <mailto:' . self::SUPPORT_EMAIL . '?subject=Unsubscribe>',
            'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
        ];
        return (bool) wp_mail($to, $subject, self::shell($args), $headers);
    }

    // -----------------------------------------------------------------
    // Password reset
    // -----------------------------------------------------------------

    public static function password_reset_subject($title, $user_login, $user_data)
    {
        return 'Reset your Skillzversity password';
    }

    public static function password_reset_message($message, $key, $user_login, $user_data)
    {
        $url = '';
        if (preg_match('#https?://[^\s<>"\']+#', (string) $message, $m)) {
            $url = html_entity_decode($m[0], ENT_QUOTES, 'UTF-8');
        }
        if ($url === '') {
            return $message;
        }
        $name = self::first_name($user_data);
        $hours = max(1, (int) round(apply_filters('password_reset_expiration', DAY_IN_SECONDS) / HOUR_IN_SECONDS));
        $greeting = $name !== '' ? 'Hi ' . $name . ',' : 'Hello,';

        $args = [
            'preheader' => 'Use the secure link in this email to choose a new password.',
            'heading' => 'Reset your password',
            'body' => '<p style="margin:0 0 14px;">' . esc_html($greeting) . '</p>'
                . '<p style="margin:0 0 14px;">We received a request to reset the password for your Skillzversity account (<strong>' . esc_html((string) $user_login) . '</strong>).</p>'
                . '<p style="margin:0 0 14px;">Choose a new password using the secure button below. For your security, this link expires in ' . $hours . ' hours and can be used once.</p>'
                . '<p style="margin:0;">If you did not request this, you can safely ignore this email — your password will not change and your account remains secure.</p>',
            'body_text' => $greeting . "\n\n"
                . 'We received a request to reset the password for your Skillzversity account (' . $user_login . ').' . "\n\n"
                . 'Choose a new password using the secure link below. For your security, this link expires in ' . $hours . ' hours and can be used once.' . "\n\n"
                . 'If you did not request this, you can safely ignore this email — your password will not change and your account remains secure.',
            'cta_url' => $url,
            'cta_label' => 'Reset my password',
            'why' => 'You are receiving this email because a password reset was requested for your Skillzversity account.',
        ];
        self::queue_alt(self::plain($args));
        add_filter('wp_mail_content_type', static fn() => 'text/html');
        return self::shell($args);
    }

    // -----------------------------------------------------------------
    // New account notifications
    // -----------------------------------------------------------------

    public static function new_user_email($email, $user, $blogname)
    {
        $url = '';
        if (preg_match('#https?://[^\s<>"\']+#', (string) ($email['message'] ?? ''), $m)) {
            $url = html_entity_decode($m[0], ENT_QUOTES, 'UTF-8');
        }
        $name = self::first_name($user);
        $greeting = $name !== '' ? 'Hi ' . $name . ',' : 'Hello,';
        $args = [
            'preheader' => 'Your Skillzversity account is ready — set your password to get started.',
            'heading' => 'Welcome to Skillzversity',
            'body' => '<p style="margin:0 0 14px;">' . esc_html($greeting) . '</p>'
                . '<p style="margin:0 0 14px;">Your Skillzversity account is ready. Your route starts here: real instructors, practical projects, and skills that move you toward the career you want.</p>'
                . '<p style="margin:0;">To get started, set your password using the button below, then sign in and explore your dashboard.</p>',
            'body_text' => $greeting . "\n\n"
                . 'Your Skillzversity account is ready. Your route starts here: real instructors, practical projects, and skills that move you toward the career you want.' . "\n\n"
                . 'To get started, set your password using the link below, then sign in and explore your dashboard.',
            'details_rows' => [
                'Username' => esc_html((string) $user->user_login),
                'Sign in' => '<a href="' . esc_url(wp_login_url()) . '" style="color:' . self::BLUE . ';">skillzversity.com sign-in</a>',
            ],
            'cta_url' => $url !== '' ? $url : wp_login_url(),
            'cta_label' => 'Set my password',
            'why' => 'You are receiving this email because a Skillzversity account was created with this email address.',
        ];
        $email['subject'] = 'Welcome to Skillzversity — your route starts here';
        self::queue_alt(self::plain($args));
        $email['headers'] = ['Content-Type: text/html; charset=UTF-8'];
        $email['message'] = self::shell($args);
        return $email;
    }

    public static function new_user_email_admin($email, $user, $blogname)
    {
        $args = [
            'preheader' => 'A new student account was created on Skillzversity.',
            'heading' => 'New student account',
            'body' => '<p style="margin:0;">A new Skillzversity account has been created. The account details are below.</p>',
            'body_text' => 'A new Skillzversity account has been created. The account details are below.',
            'details_rows' => [
                'Name' => esc_html((string) $user->display_name),
                'Username' => esc_html((string) $user->user_login),
                'Email' => esc_html((string) $user->user_email),
                'Registered' => esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime((string) $user->user_registered))),
            ],
            'cta_url' => admin_url('users.php'),
            'cta_label' => 'View users',
            'why' => 'You are receiving this email because you are an administrator of Skillzversity.',
        ];
        $email['subject'] = 'New Skillzversity account: ' . $user->display_name;
        self::queue_alt(self::plain($args));
        $email['headers'] = ['Content-Type: text/html; charset=UTF-8'];
        $email['message'] = self::shell($args);
        return $email;
    }

    // -----------------------------------------------------------------
    // WooCommerce subjects / headings
    // -----------------------------------------------------------------

    public static function subject_processing($subject, $order)
    {
        return $order ? 'Your order is confirmed — #' . $order->get_order_number() : $subject;
    }

    public static function subject_completed($subject, $order)
    {
        return $order ? 'Your order is complete — #' . $order->get_order_number() : $subject;
    }

    public static function subject_new_order($subject, $order)
    {
        return $order ? 'New order #' . $order->get_order_number() . ' — ' . html_entity_decode(wp_strip_all_tags($order->get_formatted_order_total()), ENT_QUOTES, 'UTF-8') : $subject;
    }

    public static function subject_refunded($subject, $order)
    {
        return $order ? 'Your refund for order #' . $order->get_order_number() : $subject;
    }

    public static function heading_new_order($heading, $order)
    {
        return $order ? 'New order #' . $order->get_order_number() : $heading;
    }

    public static function woo_footer_text($text, $email = null)
    {
        return self::footer_text('You are receiving this email because of an order or activity on your Skillzversity account.');
    }

    public static function heading_refunded($heading, $order)
    {
        return $order ? 'Refund issued for order #' . $order->get_order_number() : $heading;
    }
}
