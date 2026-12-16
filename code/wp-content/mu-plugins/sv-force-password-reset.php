<?php
/**
 * SV security sweep 2026-12-15: force password reset for flagged accounts.
 * Flag: user meta sv_force_pw_reset_20261215 = 1. Cleared on password reset/change.
 */
if (!defined("ABSPATH")) return;
add_action("wp_login", function ($user_login, $user) {
    if (!$user || !isset($user->ID)) return;
    if (!get_user_meta((int)$user->ID, "sv_force_pw_reset_20261215", true)) return;
    WP_Session_Tokens::get_instance((int)$user->ID)->destroy_all();
    wp_logout();
    wp_safe_redirect(add_query_arg("sv_notice", "password_expired", wp_lostpassword_url()));
    exit;
}, 5, 2);
add_action("after_password_reset", function ($user) {
    if ($user && isset($user->ID)) delete_user_meta((int)$user->ID, "sv_force_pw_reset_20261215");
}, 10, 1);
add_action("profile_update", function ($user_id) {
    if (isset($_POST["pass1"]) && "" !== (string)$_POST["pass1"]) delete_user_meta((int)$user_id, "sv_force_pw_reset_20261215");
}, 10, 1);
