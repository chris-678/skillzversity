<?php
/**
 * Social login provider contract.
 *
 * Implement this interface to add a provider (Apple, X, ...). Register the
 * instance through the `sv_social_providers` filter in the main plugin.
 *
 * @package Skillzversity\SocialAuth
 */

declare(strict_types=1);

namespace Skillzversity\SocialAuth;

defined('ABSPATH') || exit;

interface ProviderInterface
{
    /** Machine key, e.g. "google". Used in URLs and user meta keys. */
    public function id(): string;

    /** Human label, e.g. "Google". */
    public function label(): string;

    /** Whether the saved settings contain usable credentials. */
    public function isConfigured(array $settings): bool;

    /**
     * Build the provider authorization URL.
     *
     * @param array  $settings      Plugin settings.
     * @param string $redirectUri   Exact callback URI registered with the provider.
     * @param string $state         CSRF state token.
     * @param string $codeChallenge PKCE S256 challenge.
     * @param string $nonce         OIDC nonce (may be ignored by non-OIDC providers).
     */
    public function authorizeUrl(array $settings, string $redirectUri, string $state, string $codeChallenge, string $nonce): string;

    /**
     * Exchange the authorization code and return a normalized profile.
     *
     * @return array{provider_id:string,email:string,email_verified:bool,name:string,first_name:string,last_name:string,avatar_url:string}|\WP_Error
     */
    public function fetchProfile(array $settings, string $code, string $codeVerifier, string $redirectUri, string $nonce);

    /** Inline SVG icon markup for the button (no external requests). */
    public function iconSvg(): string;

    /** Extra CSS class for the button, e.g. "sv-social-google". */
    public function buttonClass(): string;
}
