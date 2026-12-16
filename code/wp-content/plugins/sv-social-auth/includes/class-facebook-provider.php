<?php
/**
 * Facebook provider — OAuth 2.0 authorization code flow with PKCE,
 * token verification via debug_token, profile via the Graph API.
 *
 * @package Skillzversity\SocialAuth
 */

declare(strict_types=1);

namespace Skillzversity\SocialAuth;

defined('ABSPATH') || exit;

final class FacebookProvider implements ProviderInterface
{
    private const GRAPH_VERSION = 'v21.0';

    public function id(): string
    {
        return 'facebook';
    }

    public function label(): string
    {
        return __('Facebook', 'sv-social-auth');
    }

    public function isConfigured(array $settings): bool
    {
        return !empty($settings['facebook_app_id']) && !empty($settings['facebook_app_secret']);
    }

    public function authorizeUrl(array $settings, string $redirectUri, string $state, string $codeChallenge, string $nonce): string
    {
        return 'https://www.facebook.com/' . self::GRAPH_VERSION . '/dialog/oauth?' . http_build_query([
            'client_id'             => (string) $settings['facebook_app_id'],
            'redirect_uri'          => $redirectUri,
            'state'                 => $state,
            'scope'                 => 'email,public_profile',
            'response_type'         => 'code',
            'code_challenge'        => $codeChallenge,
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function fetchProfile(array $settings, string $code, string $codeVerifier, string $redirectUri, string $nonce)
    {
        $appId     = (string) $settings['facebook_app_id'];
        $appSecret = (string) $settings['facebook_app_secret'];

        // 1) Exchange the code for an access token.
        $tokenResponse = wp_remote_get(
            'https://graph.facebook.com/' . self::GRAPH_VERSION . '/oauth/access_token?' . http_build_query([
                'client_id'     => $appId,
                'redirect_uri'  => $redirectUri,
                'client_secret' => $appSecret,
                'code'          => $code,
                'code_verifier' => $codeVerifier,
            ], '', '&', PHP_QUERY_RFC3986),
            ['timeout' => 15]
        );

        if (is_wp_error($tokenResponse)) {
            return new \WP_Error('sv_social_token_failed', __('Could not reach Facebook to finish sign-in. Please try again.', 'sv-social-auth'));
        }

        $tokenBody = json_decode((string) wp_remote_retrieve_body($tokenResponse), true);
        if (200 !== (int) wp_remote_retrieve_response_code($tokenResponse) || empty($tokenBody['access_token']) || !is_string($tokenBody['access_token'])) {
            return new \WP_Error('sv_social_token_failed', __('Facebook sign-in could not be completed. Please try again.', 'sv-social-auth'));
        }
        $accessToken = $tokenBody['access_token'];

        // 2) Verify the token really belongs to this app (debug_token).
        $debugResponse = wp_remote_get(
            'https://graph.facebook.com/' . self::GRAPH_VERSION . '/debug_token?' . http_build_query([
                'input_token'  => $accessToken,
                'access_token' => $appId . '|' . $appSecret,
            ], '', '&', PHP_QUERY_RFC3986),
            ['timeout' => 15]
        );

        if (is_wp_error($debugResponse)) {
            return new \WP_Error('sv_social_token_invalid', __('Facebook sign-in could not be verified. Please try again.', 'sv-social-auth'));
        }

        $debug = json_decode((string) wp_remote_retrieve_body($debugResponse), true);
        $data  = is_array($debug['data'] ?? null) ? $debug['data'] : [];
        if (empty($data['is_valid']) || (string) ($data['app_id'] ?? '') !== $appId || empty($data['user_id'])) {
            return new \WP_Error('sv_social_token_invalid', __('Facebook sign-in could not be verified. Please try again.', 'sv-social-auth'));
        }
        $verifiedUserId = (string) $data['user_id'];

        // 3) Fetch the profile. Email may be absent if the user declined it
        //    or has no confirmed email on Facebook — handled by the caller.
        $profileResponse = wp_remote_get(
            'https://graph.facebook.com/' . self::GRAPH_VERSION . '/me?' . http_build_query([
                'fields'       => 'id,name,email,first_name,last_name,picture.type(large)',
                'access_token' => $accessToken,
            ], '', '&', PHP_QUERY_RFC3986),
            ['timeout' => 15]
        );

        if (is_wp_error($profileResponse)) {
            return new \WP_Error('sv_social_profile_failed', __('Could not load your Facebook profile. Please try again.', 'sv-social-auth'));
        }

        $profile = json_decode((string) wp_remote_retrieve_body($profileResponse), true);
        if (200 !== (int) wp_remote_retrieve_response_code($profileResponse) || empty($profile['id']) || (string) $profile['id'] !== $verifiedUserId) {
            return new \WP_Error('sv_social_profile_failed', __('Could not load your Facebook profile. Please try again.', 'sv-social-auth'));
        }

        $email = sanitize_email((string) ($profile['email'] ?? ''));

        return [
            'provider_id'    => (string) $profile['id'],
            'email'          => $email,
            // Facebook only returns emails the user has confirmed on Facebook.
            'email_verified' => '' !== $email,
            'name'           => sanitize_text_field((string) ($profile['name'] ?? '')),
            'first_name'     => sanitize_text_field((string) ($profile['first_name'] ?? '')),
            'last_name'      => sanitize_text_field((string) ($profile['last_name'] ?? '')),
            'avatar_url'     => esc_url_raw((string) ($profile['picture']['data']['url'] ?? '')),
        ];
    }

    public function iconSvg(): string
    {
        return '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
            . '<path fill="currentColor" d="M13.6 21.5v-7.2h2.4l.4-2.9h-2.8V9.5c0-.8.2-1.4 1.4-1.4h1.5V5.5c-.3 0-1.2-.1-2.2-.1-2.2 0-3.7 1.3-3.7 3.8v2.2H8.2v2.9h2.4v7.2h3z"/>'
            . '</svg>';
    }

    public function buttonClass(): string
    {
        return 'sv-social-facebook';
    }
}
