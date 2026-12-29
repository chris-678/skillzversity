import pathlib
p = pathlib.Path('/home/elajremo/www.skillzversity.com/wp-content/plugins/sv-newsletter/sv-newsletter.php')
lines = p.read_text().split('\n')
# lines list is 0-indexed; file lines 331-334 are idx 330-333, line 347 is idx 346
assert 'Thanks for subscribing' in lines[330], lines[330]
assert 'return $content' in lines[346], lines[346]
confirm_block = [
"        $unsub = self::action_url('unsubscribe', $token);",
"        $inner = '<p style=\"margin:0 0 14px;\">' . esc_html__('Thanks for subscribing to the Skillzversity newsletter. One quick step and you are in — confirm your subscription so we know this inbox is really yours.', 'sv-newsletter') . '</p>'",
"            . '<p style=\"margin:0;\">' . esc_html__('After confirming, expect practical career-building tips, new course alerts and Skillzversity updates. No spam, ever.', 'sv-newsletter') . '</p>';",
"        if (class_exists('\\\\Skillzversity\\\\Mailer\\\\EmailDesign')) {",
"            $body = \\Skillzversity\\Mailer\\EmailDesign::shell([",
"                'preheader' => __('Confirm your Skillzversity newsletter subscription.', 'sv-newsletter'),",
"                'heading' => __('Confirm your subscription', 'sv-newsletter'),",
"                'body' => $inner,",
"                'cta_url' => $confirm_url,",
"                'cta_label' => __('Confirm subscription', 'sv-newsletter'),",
"                'details' => '<p style=\"font-size:12px;color:#57606E;margin:0;\">' . esc_html__('Did not subscribe? Ignore this email, or', 'sv-newsletter') . ' <a href=\"' . esc_url($unsub) . '\" style=\"color:#0B3DFF;\">' . esc_html__('unsubscribe', 'sv-newsletter') . '</a>.</p>',",
"                'why' => __('You received this because you subscribed at Skillzversity.', 'sv-newsletter'),",
"            ]);",
"        } else {",
"            $body = $inner . '<p><a href=\"' . esc_url($confirm_url) . '\">' . esc_html__('Confirm subscription', 'sv-newsletter') . '</a></p>' . self::footer_html($sub);",
"        }",
]
campaign_block = [
"        $unsub = self::action_url('unsubscribe', $sub->token);",
"        $unsub_p = '<p style=\"font-size:12px;color:#57606E;margin:18px 0 0;\">' . esc_html__('You received this because you subscribed at Skillzversity.', 'sv-newsletter') . ' <a href=\"' . esc_url($unsub) . '\" style=\"color:#0B3DFF;\">' . esc_html__('Unsubscribe', 'sv-newsletter') . '</a></p>';",
"        if (class_exists('\\\\Skillzversity\\\\Mailer\\\\EmailDesign')) {",
"            return \\Skillzversity\\Mailer\\EmailDesign::shell([",
"                'preheader' => (string) $campaign->subject,",
"                'heading' => (string) $campaign->subject,",
"                'body' => $content,",
"                'details' => $unsub_p,",
"                'why' => __('You received this because you subscribed at Skillzversity.', 'sv-newsletter'),",
"            ]);",
"        }",
"        return $content . self::footer_html($sub);",
]
lines[346:347] = campaign_block
lines[330:334] = confirm_block
p.write_text('\n'.join(lines))
print('patched ok')
