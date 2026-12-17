<?php
/**
 * SV security sweep 2026-12-15: force password reset for flagged accounts.
 * Flag: user meta sv_force_pw_reset_20261215 = 1. Cleared on password reset/change.
 *
 * Social-login exemption (Chris, 2026-12-15): users who sign in with
 * Google/Facebook authenticate through their provider, so they are never
 * put through password verification/reset. On social login the pending
 * flag is cleared. Email/password logins are unchanged.
 */
if (!defined("ABSPATH")) return;

if (!function_exists("sv_is_social_login_request")) {
    /**
     * True while sv-social-auth is completing a provider sign-in:
     * the OAuth callback request, the typed-email completion POST, or
     * any request where loginUser() set the in-progress marker.
     */
    function sv_is_social_login_request() {
        if (!empty($GLOBALS["sv_social_login_in_progress"])) return true;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing flags; OAuth state is validated by sv-social-auth.
        if (isset($_GET["sv_social"]) && (isset($_GET["code"]) || isset($_GET["state"]))) return true;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- routing flag only; sv-social-auth verifies its nonce + pending token.
        return isset($_POST["action"]) && "sv_social_complete_email" === (string) $_POST["action"];
    }
}

if (!function_exists("sv_user_is_social_only")) {
    /** Account created via a provider that never set a usable WP password. */
    function sv_user_is_social_only($user_id) {
        $user_id = (int) $user_id;
        if (!$user_id) return false;
        if ("" === (string) get_user_meta($user_id, "sv_social_registered_via", true)) return false;
        return 1 !== (int) get_user_meta($user_id, "sv_social_password_set", true);
    }
}

if (!function_exists("sv_social_login_exempts_password_reset")) {
    function sv_social_login_exempts_password_reset($user_id) {
        return sv_is_social_login_request() || sv_user_is_social_only($user_id);
    }
}

add_action("wp_login", function ($user_login, $user) {
    if (!$user || !isset($user->ID)) return;
    if (!get_user_meta((int)$user->ID, "sv_force_pw_reset_20261215", true)) return;
    if (sv_social_login_exempts_password_reset((int)$user->ID)) {
        delete_user_meta((int)$user->ID, "sv_force_pw_reset_20261215");
        return;
    }
    WP_Session_Tokens::get_instance((int)$user->ID)->destroy_all();
    wp_logout();
    wp_safe_redirect(add_query_arg("sv_notice", "password_expired", wp_lostpassword_url()));
    exit;
}, 5, 2);

// Belt & braces: a completed social login clears the flag even if a
// future social path reaches wp_login without the callback markers.
add_action("sv_social_login", function ($user) {
    if ($user && isset($user->ID)) delete_user_meta((int)$user->ID, "sv_force_pw_reset_20261215");
}, 10, 1);

add_action("after_password_reset", function ($user) {
    if ($user && isset($user->ID)) delete_user_meta((int)$user->ID, "sv_force_pw_reset_20261215");
}, 10, 1);
add_action("profile_update", function ($user_id) {
    if (isset($_POST["pass1"]) && "" !== (string)$_POST["pass1"]) delete_user_meta((int)$user_id, "sv_force_pw_reset_20261215");
}, 10, 1);
