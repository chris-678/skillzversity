# Social-login password-verification exemption — 2026-12-15

Chris directed: disable password verification for users signing in with social accounts (Google/Facebook). Deployed live 2026-12-16 ~02:45 UTC.

## Root cause

- `wp-content/mu-plugins/sv-force-password-reset.php` hooks `wp_login` (priority 5): any account with user meta `sv_force_pw_reset_20261215=1` (1,205 accounts after the 2026-12-15 remediation) had all sessions destroyed, was logged out, and redirected to the lost-password page.
- `sv-social-auth` `Plugin::loginUser()` sets the auth cookie then fires `do_action('wp_login', …)` — so Google/Facebook sign-ins hit the same gate and were bounced to password reset immediately after provider authentication.
- Second gate: `SV_Settings_Enforcement::check_password_expiry_on_login` (`wp_login` priority 10) — inactive today (`password_expiry_days` unset = 0) but would have blocked social users if expiry were enabled.
- No password-verification gate exists at checkout/account: `SV_WooCommerce::guard_checkout_login` only redirects logged-out visitors to login. Email-verification and 2FA sit on the `authenticate` filter, which social login already bypasses by design.

## Patch (3 files, php -l clean)

1. `wp-content/mu-plugins/sv-force-password-reset.php` — social exemption: skip the forced reset and clear `sv_force_pw_reset_20261215` when (a) a social sign-in is in progress (`$GLOBALS['sv_social_login_in_progress']`, OAuth callback `?sv_social=…&code/state`, or the `sv_social_complete_email` POST), or (b) the account is social-only (`sv_social_registered_via` set and `sv_social_password_set != 1`). `sv_social_login` action also clears the flag (belt & braces). Password logins unchanged.
2. `wp-content/plugins/sv-social-auth/sv-social-auth.php` — `loginUser()` sets `$GLOBALS['sv_social_login_in_progress'] = $providerId` before firing `wp_login`.
3. `wp-content/plugins/skillzversity-lms/includes/settings/class-sv-settings-enforcement.php` — `check_password_expiry_on_login()` returns early for social logins (same detection).

## Verification (WP-CLI test users, cleaned up after)

- Social marker path (as `loginUser` runs it): flagged linked user → login proceeds, flag cleared. ✅
- OAuth-callback GET detection: flagged user → proceeds, flag cleared. ✅
- Social-only account, plain `wp_login`: proceeds, flag cleared. ✅
- `sv_social_login` action: clears flag. ✅
- Flagged password user: gate fires (redirect from mu-plugin, login aborted). ✅ no regression
- Linked user via password login (no social context): gate still fires. ✅
- Password-expiry gate (temporarily enabled at 30 days, then restored to unset/0): social login passes, password login blocked. ✅
- Live pages: login page renders email form + Continue with Google/Facebook; Google start route redirects to Google sign-in; fake callback returns to login with "sign-in link expired" (no password-reset gate). No PHP fatals post-deploy.

## Rollback

Backups + instructions: `/home/elajremo/recovery-social-pwfix-20261216-024550/` (originals of all 3 files + ROLLBACK.txt). Restore = copy back, `php -l`, `wp cache flush`.

## Notes for Chris

- Spot-check: sign in with Google (admin social login is enabled) — should land on the dashboard with no password prompt. Your account's reset flag clears on that social login.
- Security nuance: clearing the flag on social login means a linked account's existing WP password also stops being forced to reset afterwards. Only 4 flagged accounts are social-linked today. If you want linked accounts to still reset their password the next time they use password login, say the word and I'll keep the flag for the password path while still exempting social sessions.
- 1,205 accounts remain flagged; password users still get the forced reset exactly as before.
