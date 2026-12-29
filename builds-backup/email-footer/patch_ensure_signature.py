import pathlib
p = pathlib.Path('/home/elajremo/www.skillzversity.com/wp-content/plugins/sv-mailer/includes/class-sv-email-design.php')
s = p.read_text()
anchor = "        add_action('phpmailer_init', [self::class, 'apply_alt_body'], 30);"
assert anchor in s
s = s.replace(anchor, anchor + "\n        add_filter('wp_mail', [self::class, 'ensure_signature'], 99);", 1)
method = '''
    /**
     * Guarantee the signature card on every outgoing Skillzversity email.
     * Any wp_mail message that does not already carry the branded footer
     * (detected via the hosted icon path) is wrapped in the design shell,
     * or has the footer injected when it is a full HTML document.
     */
    public static function ensure_signature($atts)
    {
        if (!is_array($atts) || empty($atts['message'])) {
            return $atts;
        }
        $message = (string) $atts['message'];
        if (strpos($message, 'uploads/email-icons') !== false) {
            return $atts; // already carries the signature card
        }
        $subject = (string) ($atts['subject'] ?? 'Skillzversity');
        $heading = trim(preg_replace('/^\\[[^\\]]+\\]\\s*/', '', $subject));
        if ($heading === '') {
            $heading = 'Skillzversity';
        }
        $why = 'You are receiving this email from Skillzversity.';
        $is_full_doc = stripos($message, '<html') !== false || stripos($message, '<!DOCTYPE') !== false;
        if ($is_full_doc) {
            $footer = '<div style="background:' . self::NAVY . ';padding:24px 32px;font-family:-apple-system,BlinkMacSystemFont,\\'Segoe UI\\',Roboto,Helvetica,Arial,sans-serif;">' . self::footer_html($why) . '</div>';
            $pos = stripos($message, '</body>');
            $atts['message'] = $pos === false ? $message . $footer : substr($message, 0, $pos) . $footer . substr($message, $pos);
            return $atts;
        }
        $is_html = stripos($message, '<p') !== false || stripos($message, '<div') !== false || stripos($message, '<a ') !== false || stripos($message, '<br') !== false;
        if ($is_html) {
            $body = $message;
            $plain = trim(html_entity_decode(wp_strip_all_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], "\\n", $message)), ENT_QUOTES, 'UTF-8'));
        } else {
            $plain = trim($message);
            $paras = preg_split("/\\n\\s*\\n/", $plain);
            $body = '';
            foreach ($paras as $para) {
                $para = trim($para);
                if ($para !== '') {
                    $body .= '<p style="margin:0 0 14px;">' . nl2br(esc_html($para)) . '</p>';
                }
            }
            // Make bare URLs clickable in the HTML version.
            $body = preg_replace('#(?<!href=")(https?://[^\\s<]+)#', '<a href="$1" style="color:' . self::BLUE . ';">$1</a>', $body);
        }
        $args = [
            'preheader' => $heading,
            'heading' => $heading,
            'body' => $body,
            'body_text' => $plain,
            'why' => $why,
        ];
        self::queue_alt(self::plain($args));
        $headers = $atts['headers'] ?? [];
        if (is_string($headers)) {
            $headers = array_filter(array_map('trim', explode("\\n", $headers)));
        }
        $headers = array_values(array_filter((array) $headers, static fn($h) => stripos((string) $h, 'Content-Type:') !== 0));
        $headers[] = 'Content-Type: text/html; charset=UTF-8';
        $atts['headers'] = $headers;
        $atts['message'] = self::shell($args);
        return $atts;
    }
'''
marker = "    /**\n     * Send a branded multipart email."
assert marker in s
s = s.replace(marker, method + "\n" + marker, 1)
p.write_text(s)
print('patched ensure_signature')
