<?php
// Skillzversity private App Store auth. Admin session only (Google sign-in
// via existing WP social auth lands here as the same admin session).
require_once dirname(__DIR__) . "/wp-load.php";
header("X-Robots-Tag: noindex, nofollow");
function sv_store_catalog(): array {
    $p = "/home/elajremo/store/catalog.json";
    $j = is_readable($p) ? json_decode((string) file_get_contents($p), true) : null;
    return is_array($j) ? $j : ["apps" => []];
}
function sv_store_require_admin(bool $json = false): void {
    if (is_user_logged_in() && current_user_can("manage_options")) return;
    if ($json) {
        http_response_code(403);
        header("Content-Type: application/json");
        echo json_encode(["error" => "login_required"]);
        exit;
    }
    wp_redirect(wp_login_url("https://skillzversity.com/store/"));
    exit;
}
