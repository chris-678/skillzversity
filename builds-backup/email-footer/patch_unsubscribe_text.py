#!/usr/bin/env python3
"""Unsubscribe as plain clickable text, not a button pill (Chris, 2026-12-17)."""
p = '/home/elajremo/www.skillzversity.com/wp-content/plugins/sv-mailer/includes/class-sv-email-design.php'
s = open(p).read()
old = """            . '<p style="margin:0 0 14px;"><a href="' . esc_url(self::unsubscribe_url($recipient)) . '" style="display:inline-block;padding:8px 18px;border:1px solid #93a5c4;border-radius:999px;color:#dbe4f5;text-decoration:none;font-size:12px;font-weight:600;">Unsubscribe</a></p>'"""
new = """            . '<p style="margin:0 0 14px;"><a href="' . esc_url(self::unsubscribe_url($recipient)) . '" style="color:#dbe4f5;text-decoration:underline;">Unsubscribe</a></p>'"""
assert old in s
s = s.replace(old, new, 1)
open(p, 'w').write(s)
print('patched')
