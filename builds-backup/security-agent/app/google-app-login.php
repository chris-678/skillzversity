<?php
// Aegis Security native app Google sign-in (Chris order 2026-12-28).
// Primary: Credential Manager ID token POST action=token, verified RS256
// against Google certs, audience = existing Skillzversity web OAuth client,
// issuer checked, email_verified required, allowlist izuchrisa@gmail.com
// mapped to a WP administrator. Issues the same WP admin session cookie.
// Fallback that works before an Android OAuth client exists in the Google
// Cloud project: action=start -> existing sv-social-auth Google web flow
// (same ID-token verification server-side) -> action=complete mints a
// one-time code bound to the app's PKCE-style challenge -> deep link back
// to the app -> action=exchange with the verifier issues the session.
// No secrets in this file; client id/secret stay in sv_social_settings.
require_once dirname(__DIR__) . "/wp-load.php";
header("X-Robots-Tag: noindex, nofollow");
header("Cache-Control: no-store");

const SV_AEGISAPP_ALLOWLIST = ["izuchrisa@gmail.com"];

function sv_aegisapp_settings(): array {
    $o = get_option("sv_social_settings", []);
    return is_array($o) ? $o : [];
}
function sv_aegisapp_json(int $code, array $body): void {
    http_response_code($code);
    header("Content-Type: application/json");
    echo json_encode($body);
    exit;
}
function sv_aegisapp_allowed_user(string $email) {
    $email = strtolower(trim($email));
    if (!in_array($email, SV_AEGISAPP_ALLOWLIST, true)) return null;
    $user = get_user_by("email", $email);
    if (!$user || !user_can($user, "manage_options")) return null;
    return $user;
}
function sv_aegisapp_issue_session($user): void {
    wp_set_current_user($user->ID);
    wp_set_auth_cookie($user->ID, true);
    do_action("wp_login", $user->user_login, $user);
}
function sv_aegisapp_b64url_decode(string $data) {
    $r = strlen($data) % 4;
    if ($r) $data .= str_repeat("=", 4 - $r);
    return base64_decode(strtr($data, "-_", "+/"), true);
}
function sv_aegisapp_verify_id_token(string $jwt, string $clientId) {
    $parts = explode(".", $jwt);
    if (count($parts) !== 3) return null;
    [$h, $p, $sig] = $parts;
    $header = json_decode((string) sv_aegisapp_b64url_decode($h), true);
    $payload = json_decode((string) sv_aegisapp_b64url_decode($p), true);
    if (!is_array($header) || !is_array($payload)) return null;
    if (($header["alg"] ?? "") !== "RS256" || empty($header["kid"])) return null;
    $certs = get_transient("sv_social_google_certs");
    if (!is_array($certs) || empty($certs[$header["kid"]])) {
        $resp = wp_remote_get("https://www.googleapis.com/oauth2/v1/certs", ["timeout" => 15]);
        if (is_wp_error($resp) || (int) wp_remote_retrieve_response_code($resp) !== 200) return null;
        $certs = json_decode((string) wp_remote_retrieve_body($resp), true);
        if (!is_array($certs) || empty($certs[$header["kid"]])) return null;
        set_transient("sv_social_google_certs", $certs, 6 * HOUR_IN_SECONDS);
    }
    $signature = sv_aegisapp_b64url_decode($sig);
    if ($signature === false) return null;
    $key = openssl_pkey_get_public((string) $certs[$header["kid"]]);
    if ($key === false) return null;
    if (openssl_verify($h . "." . $p, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) return null;
    if (!in_array((string) ($payload["iss"] ?? ""), ["accounts.google.com", "https://accounts.google.com"], true)) return null;
    if (!hash_equals($clientId, (string) ($payload["aud"] ?? ""))) return null;
    $now = time();
    if ((int) ($payload["exp"] ?? 0) <= $now || (int) ($payload["iat"] ?? 0) > $now + 300) return null;
    $verified = $payload["email_verified"] ?? false;
    if (!($verified === true || $verified === "true")) return null;
    if (empty($payload["sub"]) || empty($payload["email"])) return null;
    return $payload;
}

$action = sanitize_key((string) ($_REQUEST["action"] ?? "config"));
$settings = sv_aegisapp_settings();
$clientId = (string) ($settings["google_client_id"] ?? "");

if ($action === "config") {
    sv_aegisapp_json(200, [
        "google_configured" => $clientId !== "" && !empty($settings["google_enabled"]),
        "web_client_id" => $clientId, // public identifier, not a secret
        "allowlist_only" => true,
        "native_token_endpoint" => "/security/google-app-login.php?action=token",
        "browser_start" => "/security/google-app-login.php?action=start",
    ]);
}

if ($action === "token") {
    if ($_SERVER["REQUEST_METHOD"] !== "POST") sv_aegisapp_json(405, ["error" => "method_not_allowed"]);
    $body = json_decode((string) file_get_contents("php://input"), true);
    $jwt = is_array($body) ? (string) ($body["id_token"] ?? "") : "";
    if ($jwt === "" || $clientId === "") sv_aegisapp_json(401, ["error" => "invalid_token"]);
    $claims = sv_aegisapp_verify_id_token($jwt, $clientId);
    if (!$claims) sv_aegisapp_json(401, ["error" => "invalid_token"]);
    $user = sv_aegisapp_allowed_user((string) $claims["email"]);
    if (!$user) sv_aegisapp_json(403, ["error" => "not_allowlisted"]);
    sv_aegisapp_issue_session($user);
    sv_aegisapp_json(200, ["ok" => true, "email" => $user->user_email, "method" => "google_id_token"]);
}

if ($action === "start") {
    $state = sanitize_text_field((string) ($_GET["state"] ?? ""));
    $challenge = sanitize_text_field((string) ($_GET["challenge"] ?? ""));
    if (!preg_match('/^[A-Za-z0-9_-]{20,128}$/', $state) || !preg_match('/^[A-Za-z0-9_-]{20,128}$/', $challenge)) {
        sv_aegisapp_json(400, ["error" => "bad_state_or_challenge"]);
    }
    set_transient("sv_aegisapp_google_" . hash("sha256", $state), ["challenge" => $challenge], 600);
    $complete = home_url("/security/google-app-login.php?action=complete&state=" . rawurlencode($state));
    if (is_user_logged_in()) {
        // Already signed in in this browser: go straight to completion,
        // which re-checks the allowlist before minting any code.
        wp_safe_redirect($complete);
        exit;
    }
    if (class_exists("\\Skillzversity\\SocialAuth\\Plugin")) {
        $url = \Skillzversity\SocialAuth\Plugin::startUrl("google", "login", $complete);
    } else {
        $url = add_query_arg(["sv_social" => "google", "redirect_to" => $complete], home_url("/"));
    }
    wp_redirect($url);
    exit;
}

if ($action === "complete") {
    $state = sanitize_text_field((string) ($_GET["state"] ?? ""));
    $pending = get_transient("sv_aegisapp_google_" . hash("sha256", $state));
    if (!is_array($pending) || empty($pending["challenge"])) {
        sv_aegisapp_json(400, ["error" => "expired_or_unknown_state"]);
    }
    if (!is_user_logged_in()) sv_aegisapp_json(403, ["error" => "login_required"]);
    $current = wp_get_current_user();
    $user = sv_aegisapp_allowed_user((string) $current->user_email);
    if (!$user || (int) $user->ID !== (int) $current->ID) {
        sv_aegisapp_json(403, ["error" => "not_allowlisted"]);
    }
    delete_transient("sv_aegisapp_google_" . hash("sha256", $state));
    $code = bin2hex(random_bytes(32));
    set_transient("sv_aegisapp_code_" . hash("sha256", $code), [
        "user_id" => (int) $user->ID,
        "challenge" => (string) $pending["challenge"],
    ], 300);
    header("Location: security://auth?code=" . rawurlencode($code) . "&state=" . rawurlencode($state));
    exit;
}

if ($action === "exchange") {
    if ($_SERVER["REQUEST_METHOD"] !== "POST") sv_aegisapp_json(405, ["error" => "method_not_allowed"]);
    $body = json_decode((string) file_get_contents("php://input"), true);
    $code = is_array($body) ? (string) ($body["code"] ?? "") : "";
    $verifier = is_array($body) ? (string) ($body["verifier"] ?? "") : "";
    if ($code === "" || $verifier === "") sv_aegisapp_json(401, ["error" => "invalid_code"]);
    $key = "sv_aegisapp_code_" . hash("sha256", $code);
    $pending = get_transient($key);
    if (!is_array($pending)) sv_aegisapp_json(401, ["error" => "invalid_code"]);
    delete_transient($key); // one-time, even on verifier mismatch
    $challenge = rtrim(strtr(base64_encode(hash("sha256", $verifier, true)), "+/", "-_"), "=");
    if (!hash_equals((string) ($pending["challenge"] ?? ""), $challenge)) {
        sv_aegisapp_json(401, ["error" => "verifier_mismatch"]);
    }
    $user = get_user_by("id", (int) ($pending["user_id"] ?? 0));
    if (!$user || !sv_aegisapp_allowed_user((string) $user->user_email)) {
        sv_aegisapp_json(403, ["error" => "not_allowlisted"]);
    }
    sv_aegisapp_issue_session($user);
    sv_aegisapp_json(200, ["ok" => true, "email" => $user->user_email, "method" => "google_browser_handoff"]);
}

sv_aegisapp_json(400, ["error" => "unknown_action"]);
