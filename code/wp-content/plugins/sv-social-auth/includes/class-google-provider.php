<?php
/**
 * Google provider — OAuth 2.0 authorization code flow with PKCE and
 * OpenID Connect ID-token verification (RS256 against Google's certs).
 *
 * @package Skillzversity\SocialAuth
 */

declare(strict_types=1);

namespace Skillzversity\SocialAuth;

defined('ABSPATH') || exit;

final class GoogleProvider implements ProviderInterface
{
    private const AUTH_ENDPOINT  = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const CERTS_ENDPOINT = 'https://www.googleapis.com/oauth2/v1/certs';
    private const CERTS_TRANSIENT = 'sv_social_google_certs';

    public function id(): string
    {
        return 'google';
    }

    public function label(): string
    {
        return __('Google', 'sv-social-auth');
    }

    public function isConfigured(array $settings): bool
    {
        return !empty($settings['google_client_id']) && !empty($settings['google_client_secret']);
    }

    public function authorizeUrl(array $settings, string $redirectUri, string $state, string $codeChallenge, string $nonce): string
    {
        return self::AUTH_ENDPOINT . '?' . http_build_query([
            'client_id'             => (string) $settings['google_client_id'],
            'redirect_uri'          => $redirectUri,
            'response_type'         => 'code',
            'scope'                 => 'openid email profile',
            'state'                 => $state,
            'nonce'                 => $nonce,
            'code_challenge'        => $codeChallenge,
            'code_challenge_method' => 'S256',
            'prompt'                => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function fetchProfile(array $settings, string $code, string $codeVerifier, string $redirectUri, string $nonce)
    {
        $response = wp_remote_post(self::TOKEN_ENDPOINT, [
            'timeout' => 15,
            'body'    => [
                'code'          => $code,
                'client_id'     => (string) $settings['google_client_id'],
                'client_secret' => (string) $settings['google_client_secret'],
                'redirect_uri'  => $redirectUri,
                'grant_type'    => 'authorization_code',
                'code_verifier' => $codeVerifier,
            ],
        ]);

        if (is_wp_error($response)) {
            return new \WP_Error('sv_social_token_failed', __('Could not reach Google to finish sign-in. Please try again.', 'sv-social-auth'));
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if (200 !== (int) wp_remote_retrieve_response_code($response) || empty($body['id_token']) || !is_string($body['id_token'])) {
            return new \WP_Error('sv_social_token_failed', __('Google sign-in could not be completed. Please try again.', 'sv-social-auth'));
        }

        $claims = $this->verifyIdToken($body['id_token'], (string) $settings['google_client_id'], $nonce);
        if (is_wp_error($claims)) {
            return $claims;
        }

        $emailVerified = $claims['email_verified'] ?? false;
        $emailVerified = (true === $emailVerified || 'true' === $emailVerified);

        return [
            'provider_id'    => (string) ($claims['sub'] ?? ''),
            'email'          => sanitize_email((string) ($claims['email'] ?? '')),
            'email_verified' => $emailVerified,
            'name'           => sanitize_text_field((string) ($claims['name'] ?? '')),
            'first_name'     => sanitize_text_field((string) ($claims['given_name'] ?? '')),
            'last_name'      => sanitize_text_field((string) ($claims['family_name'] ?? '')),
            'avatar_url'     => esc_url_raw((string) ($claims['picture'] ?? '')),
        ];
    }

    /**
     * Verify an RS256 ID token: signature, issuer, audience, expiry, nonce.
     *
     * @return array<string,mixed>|\WP_Error Claims on success.
     */
    private function verifyIdToken(string $jwt, string $clientId, string $nonce)
    {
        $fail = static fn() => new \WP_Error('sv_social_token_invalid', __('Google sign-in could not be verified. Please try again.', 'sv-social-auth'));

        $parts = explode('.', $jwt);
        if (3 !== count($parts)) {
            return $fail();
        }
        [$headerB64, $payloadB64, $signatureB64] = $parts;

        $header  = json_decode((string) self::base64UrlDecode($headerB64), true);
        $payload = json_decode((string) self::base64UrlDecode($payloadB64), true);
        if (!is_array($header) || !is_array($payload) || 'RS256' !== ($header['alg'] ?? '') || empty($header['kid'])) {
            return $fail();
        }

        $certs = $this->fetchCerts();
        if (is_wp_error($certs) || empty($certs[$header['kid']])) {
            return $fail();
        }

        $signature = self::base64UrlDecode($signatureB64);
        if (false === $signature) {
            return $fail();
        }

        $publicKey = openssl_pkey_get_public((string) $certs[$header['kid']]);
        if (false === $publicKey) {
            return $fail();
        }

        $verified = openssl_verify($headerB64 . '.' . $payloadB64, $signature, $publicKey, OPENSSL_ALGO_SHA256);
        if (1 !== $verified) {
            return $fail();
        }

        $iss = (string) ($payload['iss'] ?? '');
        if (!in_array($iss, ['accounts.google.com', 'https://accounts.google.com'], true)) {
            return $fail();
        }
        if ((string) ($payload['aud'] ?? '') !== $clientId) {
            return $fail();
        }
        $now = time();
        if ((int) ($payload['exp'] ?? 0) <= $now || (int) ($payload['iat'] ?? 0) > $now + 300) {
            return $fail();
        }
        if ('' !== $nonce && !hash_equals($nonce, (string) ($payload['nonce'] ?? ''))) {
            return $fail();
        }
        if (empty($payload['sub'])) {
            return $fail();
        }

        return $payload;
    }

    /** @return array<string,string>|\WP_Error kid => PEM certificate. */
    private function fetchCerts()
    {
        $cached = get_transient(self::CERTS_TRANSIENT);
        if (is_array($cached) && $cached) {
            return $cached;
        }

        $response = wp_remote_get(self::CERTS_ENDPOINT, ['timeout' => 15]);
        if (is_wp_error($response) || 200 !== (int) wp_remote_retrieve_response_code($response)) {
            return new \WP_Error('sv_social_certs_failed', __('Could not verify Google sign-in. Please try again.', 'sv-social-auth'));
        }

        $certs = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($certs) || !$certs) {
            return new \WP_Error('sv_social_certs_failed', __('Could not verify Google sign-in. Please try again.', 'sv-social-auth'));
        }

        set_transient(self::CERTS_TRANSIENT, $certs, 6 * HOUR_IN_SECONDS);
        return $certs;
    }

    private static function base64UrlDecode(string $data): string|false
    {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        return base64_decode(strtr($data, '-_', '+/'), true);
    }

    public function iconSvg(): string
    {
        // Official multicolour Google "G".
        return '<svg viewBox="0 0 48 48" aria-hidden="true" focusable="false">'
            . '<path fill="#FFC107" d="M43.611 20.083H42V20H24v8h11.303c-1.649 4.657-6.08 8-11.303 8-6.627 0-12-5.373-12-12s5.373-12 12-12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4 12.955 4 4 12.955 4 24s8.955 20 20 20 20-8.955 20-20c0-1.341-.138-2.65-.389-3.917z"/>'
            . '<path fill="#FF3D00" d="M6.306 14.691l6.571 4.819C14.655 15.108 18.961 12 24 12c3.059 0 5.842 1.154 7.961 3.039l5.657-5.657C34.046 6.053 29.268 4 24 4 16.318 4 9.656 8.337 6.306 14.691z"/>'
            . '<path fill="#4CAF50" d="M24 44c5.166 0 9.86-1.977 13.341-5.192l-6.19-5.238C29.211 35.091 26.715 36 24 36c-5.202 0-9.619-3.317-11.283-7.946l-6.522 5.013C9.505 39.556 16.227 44 24 44z"/>'
            . '<path fill="#1976D2" d="M43.611 20.083H42V20H24v8h11.303c-.792 2.237-2.231 4.166-4.087 5.571.001-.001.002-.001.003-.002l6.19 5.238C36.971 39.205 44 34 44 24c0-1.341-.138-2.65-.389-3.917z"/>'
            . '</svg>';
    }

    public function buttonClass(): string
    {
        return 'sv-social-google';
    }
}
