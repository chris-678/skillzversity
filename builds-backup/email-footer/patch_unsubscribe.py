#!/usr/bin/env python3
"""Add unsubscribe button/link to all Skillzversity email footers + working unsubscribe endpoint."""
import subprocess, sys

SSH = ['ssh', '-i', '/home/hatch/workspace/proactivity/skillzversity-access/id_ed25519', '-o', 'StrictHostKeyChecking=no', 'root@104.207.66.94']
BASE = '/home/elajremo/www.skillzversity.com/'
DESIGN = BASE + 'wp-content/plugins/sv-mailer/includes/class-sv-email-design.php'
WOOFOOT = BASE + 'wp-content/themes/skillzversity-theme/woocommerce/emails/email-footer.php'

def run(cmd, inp=None):
    r = subprocess.run(SSH + [cmd], input=inp, capture_output=True, text=True)
    if r.returncode != 0:
        print('FAILED:', cmd[:120]); print(r.stdout[-2000:]); print(r.stderr[-2000:]); sys.exit(1)
    return r.stdout

# Backup
run('mkdir -p /home/elajremo/recovery-unsubscribe-20261216 && cp ' + DESIGN + ' /home/elajremo/recovery-unsubscribe-20261216/class-sv-email-design.php.bak && cp ' + WOOFOOT + ' /home/elajremo/recovery-unsubscribe-20261216/email-footer.php.bak && echo backed-up')

src = run('cat ' + DESIGN)

# 1) Register endpoint hooks in register()
old = "        add_action('phpmailer_init', [self::class, 'apply_alt_body'], 30);\n        add_filter('wp_mail', [self::class, 'ensure_signature'], 99);"
new = old + "\n        add_action('init', [self::class, 'register_unsubscribe_endpoint']);\n        add_filter('query_vars', [self::class, 'unsubscribe_query_vars']);\n        add_action('template_redirect', [self::class, 'handle_unsubscribe']);"
assert old in src; src = src.replace(old, new, 1)

# 2) footer_html: recipient param + unsubscribe button
old = """    /** Rich professional footer shared by the shell and WooCommerce templates. */
    public static function footer_html(string $why): string
    {"""
new = """    /** Signed one-click unsubscribe URL for a recipient. */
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
    {"""
assert old in src; src = src.replace(old, new, 1)

# 3) footer_html body: add unsubscribe line before closing copyright line
old = """            . '<p style="margin:0;font-size:12px;line-height:1.6;color:#93a5c4;">' . esc_html($why) . '<br>© ' . esc_html(gmdate('Y')) . ' Skillzversity. All rights reserved.</p>';"""
new = """            . '<p style="margin:0 0 10px;font-size:12px;line-height:1.6;color:#93a5c4;">' . esc_html($why) . '</p>'
            . '<p style="margin:0 0 14px;"><a href="' . esc_url(self::unsubscribe_url($recipient)) . '" style="display:inline-block;padding:8px 18px;border:1px solid #93a5c4;border-radius:999px;color:#dbe4f5;text-decoration:none;font-size:12px;font-weight:600;">Unsubscribe</a></p>'
            . '<p style="margin:0;font-size:12px;line-height:1.6;color:#93a5c4;">© ' . esc_html(gmdate('Y')) . ' Skillzversity. All rights reserved.</p>';"""
assert old in src; src = src.replace(old, new, 1)

# 4) footer_text: recipient param + unsubscribe line
old = """    public static function footer_text(string $why): string
    {"""
new = """    public static function footer_text(string $why, string $recipient = ''): string
    {"""
assert old in src; src = src.replace(old, new, 1)
old = """        $lines[] = $why;
        $lines[] = '© ' . gmdate('Y') . ' Skillzversity. All rights reserved.';"""
new = """        $lines[] = $why;
        $lines[] = 'Unsubscribe from marketing emails: ' . self::unsubscribe_url($recipient);
        $lines[] = '© ' . gmdate('Y') . ' Skillzversity. All rights reserved.';"""
assert old in src; src = src.replace(old, new, 1)

# 5) shell(): thread recipient
old = "            . self::footer_html($why)"
new = "            . self::footer_html($why, (string) ($args['recipient'] ?? ''))"
assert old in src; src = src.replace(old, new, 1)

# 6) plain(): thread recipient
old = "        $lines[] = self::footer_text($why);"
new = "        $lines[] = self::footer_text($why, (string) ($args['recipient'] ?? ''));"
assert old in src; src = src.replace(old, new, 1)

# 7) ensure_signature: recipient + List-Unsubscribe headers + full-doc footer recipient
old = """        $why = 'You are receiving this email from Skillzversity.';"""
new = """        $why = 'You are receiving this email from Skillzversity.';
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
        $recipient = strtolower(trim($recipient));"""
assert old in src; src = src.replace(old, new, 1)
old = """            $footer = '<div style="background:' . self::NAVY . ';padding:24px 32px;font-family:-apple-system,BlinkMacSystemFont,\\'Segoe UI\\',Roboto,Helvetica,Arial,sans-serif;">' . self::footer_html($why) . '</div>';"""
new = """            $footer = '<div style="background:' . self::NAVY . ';padding:24px 32px;font-family:-apple-system,BlinkMacSystemFont,\\'Segoe UI\\',Roboto,Helvetica,Arial,sans-serif;">' . self::footer_html($why, $recipient) . '</div>';"""
assert old in src; src = src.replace(old, new, 1)
old = """        $args = [
            'preheader' => $heading,
            'heading' => $heading,
            'body' => $body,
            'body_text' => $plain,
            'why' => $why,
        ];"""
new = """        $args = [
            'preheader' => $heading,
            'heading' => $heading,
            'body' => $body,
            'body_text' => $plain,
            'why' => $why,
            'recipient' => $recipient,
        ];"""
assert old in src; src = src.replace(old, new, 1)
old = """        $headers[] = 'Content-Type: text/html; charset=UTF-8';
        $atts['headers'] = $headers;"""
new = """        $headers[] = 'Content-Type: text/html; charset=UTF-8';
        $headers[] = 'List-Unsubscribe: <' . self::unsubscribe_url($recipient) . '>, <mailto:' . self::SUPPORT_EMAIL . '?subject=Unsubscribe>';
        $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        $atts['headers'] = $headers;"""
assert old in src; src = src.replace(old, new, 1)

# 8) send(): recipient + headers
old = """        self::queue_alt(self::plain($args));
        return (bool) wp_mail($to, $subject, self::shell($args), ['Content-Type: text/html; charset=UTF-8']);"""
new = """        $args['recipient'] = strtolower(trim($to));
        self::queue_alt(self::plain($args));
        $headers = [
            'Content-Type: text/html; charset=UTF-8',
            'List-Unsubscribe: <' . self::unsubscribe_url($to) . '>, <mailto:' . self::SUPPORT_EMAIL . '?subject=Unsubscribe>',
            'List-Unsubscribe-Post: List-Unsubscribe=One-Click',
        ];
        return (bool) wp_mail($to, $subject, self::shell($args), $headers);"""
assert old in src; src = src.replace(old, new, 1)

run('cat > /tmp/design_new.php', inp=src)
run('cp /tmp/design_new.php ' + DESIGN + ' && php -l ' + DESIGN)

# 9) Woo footer: pass recipient
woo = run('cat ' + WOOFOOT)
old = "Skillzversity\\Mailer\\EmailDesign::footer_html( 'You are receiving this email because of an order or activity on your Skillzversity account.' )"
new = "Skillzversity\\Mailer\\EmailDesign::footer_html( 'You are receiving this email because of an order or activity on your Skillzversity account.', ( $email && method_exists( $email, 'get_recipient' ) ) ? (string) $email->get_recipient() : '' )"
assert old in woo; woo = woo.replace(old, new, 1)
run('cat > /tmp/woo_new.php', inp=woo)
run('cp /tmp/woo_new.php ' + WOOFOOT + ' && php -l ' + WOOFOOT)

# Flush rewrite rules
run('cd ' + BASE + ' && wp rewrite flush --allow-root 2>/dev/null; echo flushed')
print('PATCH OK')
