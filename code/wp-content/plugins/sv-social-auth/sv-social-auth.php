<?php
/**
 * Plugin Name:       Skillzversity Social Login
 * Plugin URI:        https://skillzversity.com
 * Description:       "Continue with Google / Facebook" sign-in and sign-up for Skillzversity. OAuth 2.0 authorization-code flow with PKCE, verified provider identities, account linking, connected-accounts management. Built from scratch; no third-party code or paid services.
 * Version:           1.0.1
 * Author:            Skillzversity
 * Author URI:        https://skillzversity.com
 * Text Domain:       sv-social-auth
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * License:           GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Skillzversity\SocialAuth;

defined('ABSPATH') || exit;

require_once __DIR__ . '/includes/interface-provider.php';
require_once __DIR__ . '/includes/class-google-provider.php';
require_once __DIR__ . '/includes/class-facebook-provider.php';

/**
 * Filters:
 *  - sv_social_providers (array<string,ProviderInterface>) Provider registry.
 *  - sv_social_settings (array) Final settings.
 *  - sv_social_new_user_role (string, array $profile, string $provider) Role for new social users.
 *  - sv_social_login_redirect (string, \WP_User $user, string $provider, bool $isNew) Post-login URL.
 *  - sv_social_allow_admin (bool, \WP_User $user, string $provider) Whether an admin may use social login.
 *  - sv_social_show_buttons (bool, string $context) Whether to render buttons in a context.
 *  - sv_social_avatar_url (string, int $userId, int $size) Social avatar URL override.
 *
 * Actions:
 *  - sv_social_login (\WP_User $user, string $provider, bool $isNew)
 *  - sv_social_registered (\WP_User $user, string $provider)
 *  - sv_social_linked (\WP_User $user, string $provider)
 *  - sv_social_unlinked (\WP_User $user, string $provider)
 *  - sv_social_login_denied (string $reason, string $provider, int $userId)
 */
final class Plugin
{
    public const OPTION = 'sv_social_settings';
    public const VERSION = '1.0.1';

    private const STATE_PREFIX = 'sv_social_state_';
    private const PENDING_PREFIX = 'sv_social_pending_';
    private const STATE_COOKIE = 'sv_social_state';
    private const STATE_TTL = 600; // 10 minutes.
    private const PENDING_TTL = 900; // 15 minutes.

    /** @var array<string,mixed>|null */
    private static ?array $settings = null;

    /** @var array<string,ProviderInterface>|null */
    private static ?array $providers = null;

    /* ---------------------------------------------------------------
     * Settings
     * ------------------------------------------------------------- */

    public static function defaults(): array
    {
        return [
            'google_enabled'        => 1,
            'google_client_id'      => '',
            'google_client_secret'  => '',
            'facebook_enabled'      => 1,
            'facebook_app_id'       => '',
            'facebook_app_secret'   => '',
            'show_on_login'         => 1,
            'show_on_register'      => 1,
            'show_on_frontend'      => 1,
            'allow_admin'           => 0,
            'use_social_avatar'     => 1,
            'update_avatar_on_link' => 0,
            'new_user_role'         => '',
            'after_login_redirect'  => '/dashboard/',
            'send_welcome_email'    => 1,
        ];
    }

    public static function settings(): array
    {
        if (self::$settings !== null) {
            return self::$settings;
        }
        $saved = get_option(self::OPTION, []);
        $merged = array_merge(self::defaults(), is_array($saved) ? $saved : []);
        $merged = (array) apply_filters('sv_social_settings', $merged);
        self::$settings = $merged;
        return $merged;
    }

    /** @return array<string,ProviderInterface> */
    public static function providers(): array
    {
        if (self::$providers !== null) {
            return self::$providers;
        }
        $providers = [
            'google'   => new GoogleProvider(),
            'facebook' => new FacebookProvider(),
        ];
        $providers = (array) apply_filters('sv_social_providers', $providers);
        $clean = [];
        foreach ($providers as $id => $provider) {
            if ($provider instanceof ProviderInterface) {
                $clean[sanitize_key((string) $id)] = $provider;
            }
        }
        self::$providers = $clean;
        return $clean;
    }

    public static function provider(string $id): ?ProviderInterface
    {
        $providers = self::providers();
        return $providers[$id] ?? null;
    }

    /** Providers that are enabled AND have credentials saved. */
    public static function activeProviders(): array
    {
        $settings = self::settings();
        $active = [];
        foreach (self::providers() as $id => $provider) {
            if (empty($settings[$id . '_enabled'])) {
                continue;
            }
            if (!$provider->isConfigured($settings)) {
                continue;
            }
            $active[$id] = $provider;
        }
        return $active;
    }

    /**
     * Exact callback URI to register in the provider console.
     * Derived from home_url(), so the live swap only changes the domain.
     */
    public static function redirectUri(string $providerId): string
    {
        return add_query_arg('sv_social', $providerId, home_url('/'));
    }

    public static function startUrl(string $providerId, string $mode = 'login', string $redirectTo = ''): string
    {
        $args = ['sv_social' => $providerId];
        if ('link' === $mode) {
            $args['sv_mode'] = 'link';
        }
        if ('' !== $redirectTo) {
            $args['redirect_to'] = $redirectTo;
        }
        return add_query_arg($args, home_url('/'));
    }

    /* ---------------------------------------------------------------
     * Lifecycle
     * ------------------------------------------------------------- */

    public static function activate(): void
    {
        self::createTable();
        if (get_option(self::OPTION, null) === null) {
            add_option(self::OPTION, self::defaults(), '', false);
        }
    }

    public static function deactivate(): void
    {
        // Nothing persistent to tear down; settings and user links stay.
    }

    public static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'sv_social_log';
    }

    private static function createTable(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            provider varchar(32) NOT NULL DEFAULT '',
            event varchar(48) NOT NULL DEFAULT '',
            detail varchar(255) NOT NULL DEFAULT '',
            ip varchar(45) NOT NULL DEFAULT '',
            user_agent varchar(255) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY (id),
            KEY user_id (user_id),
            KEY created_at (created_at)
        ) {$charset};";
        dbDelta($sql);
    }

    /* ---------------------------------------------------------------
     * Hooks
     * ------------------------------------------------------------- */

    public static function init(): void
    {
        // Textdomain on init (loading earlier triggers WP 6.7+ just-in-time notices).
        add_action('init', static function (): void {
            load_plugin_textdomain('sv-social-auth', false, dirname(plugin_basename(__FILE__)) . '/languages');
        });

        add_action('init', [self::class, 'handleRequest'], 5);
        add_action('template_redirect', [self::class, 'maybeRenderCompletion'], 5);
        add_action('template_redirect', [self::class, 'maybeWelcomeBanner']);

        add_action('login_enqueue_scripts', [self::class, 'enqueueLoginAssets']);
        add_action('login_form', [self::class, 'renderButtonsLoginForm']);
        add_action('register_form', [self::class, 'renderButtonsRegisterForm']);
        add_filter('login_errors', [self::class, 'appendSocialError']);
        add_filter('login_message', [self::class, 'appendSocialMessage']);

        add_filter('login_form_top', [self::class, 'frontendButtonsTop']);
        add_action('wp_enqueue_scripts', [self::class, 'enqueueFrontendAssets']);

        add_shortcode('sv_social_buttons', [self::class, 'shortcodeButtons']);
        add_shortcode('sv_social_accounts', [self::class, 'shortcodeAccounts']);

        add_action('admin_post_sv_social_complete_email', [self::class, 'handleCompleteEmail']);
        add_action('admin_post_nopriv_sv_social_complete_email', [self::class, 'handleCompleteEmail']);
        add_action('admin_post_sv_social_unlink', [self::class, 'handleUnlink']);
        add_action('admin_post_sv_social_set_password', [self::class, 'handleSetPassword']);

        add_filter('pre_get_avatar_data', [self::class, 'filterAvatarData'], 10, 2);

        add_action('password_reset', [self::class, 'markPasswordSet']);
        add_action('profile_update', [self::class, 'maybeMarkPasswordSet'], 10, 2);
        add_action('user_register', [self::class, 'markPasswordSetOnRegister']);

        add_action('admin_init', [self::class, 'registerSettings']);
        // Priority 20: the LMS registers its top-level menu on admin_menu;
        // our submenu must be added after that parent exists.
        add_action('admin_menu', [self::class, 'adminMenu'], 20);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [self::class, 'actionLinks']);
    }

    /* ---------------------------------------------------------------
     * OAuth start / callback routing
     * ------------------------------------------------------------- */

    public static function handleRequest(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth state is the CSRF token; validated in the callback.
        if (!isset($_GET['sv_social'])) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $providerId = sanitize_key((string) wp_unslash($_GET['sv_social']));
        if ('complete' === $providerId) {
            return; // Rendered on template_redirect so the theme can wrap it.
        }

        $provider = self::provider($providerId);
        if (!$provider) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $isCallback = isset($_GET['code']) || isset($_GET['error']) || isset($_GET['state']);
        if ($isCallback) {
            self::handleCallback($provider);
        } else {
            self::handleStart($provider);
        }
    }

    private static function handleStart(ProviderInterface $provider): void
    {
        $settings = self::settings();
        $providerId = $provider->id();

        if (!self::rateLimit('start', 20, 300)) {
            self::log('rate_limited', $providerId, 0, 'start');
            self::redirectToLogin('rate_limited');
        }

        if (empty($settings[$providerId . '_enabled']) || !$provider->isConfigured($settings)) {
            self::redirectToLogin('not_configured');
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $mode = isset($_GET['sv_mode']) && 'link' === sanitize_key((string) wp_unslash($_GET['sv_mode'])) ? 'link' : 'login';

        if ('link' === $mode && !is_user_logged_in()) {
            self::redirectToLogin('login_required');
        }
        if ('login' === $mode && is_user_logged_in()) {
            wp_safe_redirect(self::afterLoginUrl(wp_get_current_user(), $providerId, false, ''));
            exit;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $redirectTo = isset($_GET['redirect_to']) ? esc_url_raw((string) wp_unslash($_GET['redirect_to'])) : '';
        $redirectTo = $redirectTo ? wp_validate_redirect($redirectTo, '') : '';

        $state = self::randomToken(32);
        $verifier = self::randomToken(48);
        $challenge = self::base64UrlEncode(hash('sha256', $verifier, true));
        $nonce = self::randomToken(24);

        set_transient(self::STATE_PREFIX . hash('sha256', $state), [
            'provider'    => $providerId,
            'verifier'    => $verifier,
            'nonce'       => $nonce,
            'mode'        => $mode,
            'user_id'     => get_current_user_id(),
            'redirect_to' => $redirectTo,
            'created'     => time(),
        ], self::STATE_TTL);

        // Bind the flow to this browser (login-CSRF defence).
        setcookie(self::STATE_COOKIE, hash('sha256', $state), [
            'expires'  => time() + self::STATE_TTL,
            'path'     => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        self::log('start', $providerId, get_current_user_id(), $mode);

        wp_redirect($provider->authorizeUrl($settings, self::redirectUri($providerId), $state, $challenge, $nonce)); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- external provider URL by design.
        exit;
    }

    private static function handleCallback(ProviderInterface $provider): void
    {
        $providerId = $provider->id();
        $settings = self::settings();

        if (!self::rateLimit('callback', 10, 300)) {
            self::log('rate_limited', $providerId, 0, 'callback');
            self::redirectToLogin('rate_limited');
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['error'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $error = sanitize_key((string) wp_unslash($_GET['error']));
            self::log('provider_error', $providerId, 0, $error);
            self::redirectToLogin('access_denied' === $error ? 'provider_denied' : 'generic');
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $state = isset($_GET['state']) ? (string) wp_unslash($_GET['state']) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $code = isset($_GET['code']) ? (string) wp_unslash($_GET['code']) : '';

        if ('' === $state || '' === $code) {
            self::log('invalid_callback', $providerId, 0, 'missing code/state');
            self::redirectToLogin('invalid_state');
        }

        $stateHash = hash('sha256', $state);
        $cookieHash = isset($_COOKIE[self::STATE_COOKIE]) ? sanitize_text_field((string) wp_unslash($_COOKIE[self::STATE_COOKIE])) : '';
        if ('' === $cookieHash || !hash_equals($stateHash, $cookieHash)) {
            self::log('invalid_callback', $providerId, 0, 'state cookie mismatch');
            self::redirectToLogin('invalid_state');
        }

        $stateData = get_transient(self::STATE_PREFIX . $stateHash);
        delete_transient(self::STATE_PREFIX . $stateHash);
        self::clearStateCookie();

        if (!is_array($stateData) || ($stateData['provider'] ?? '') !== $providerId) {
            self::log('invalid_callback', $providerId, 0, 'state not found');
            self::redirectToLogin('invalid_state');
        }

        if (empty($settings[$providerId . '_enabled']) || !$provider->isConfigured($settings)) {
            self::redirectToLogin('not_configured');
        }

        $profile = $provider->fetchProfile(
            $settings,
            $code,
            (string) ($stateData['verifier'] ?? ''),
            self::redirectUri($providerId),
            (string) ($stateData['nonce'] ?? '')
        );

        if (is_wp_error($profile)) {
            self::log('profile_failed', $providerId, 0, $profile->get_error_code());
            self::redirectToLogin('generic');
        }

        if (empty($profile['provider_id'])) {
            self::log('profile_failed', $providerId, 0, 'empty provider id');
            self::redirectToLogin('generic');
        }

        self::processProfile($provider, $profile, $stateData);
    }

    /* ---------------------------------------------------------------
     * Account resolution: link / login / register
     * ------------------------------------------------------------- */

    private static function processProfile(ProviderInterface $provider, array $profile, array $stateData): void
    {
        $providerId = $provider->id();
        $mode = (string) ($stateData['mode'] ?? 'login');
        $redirectTo = (string) ($stateData['redirect_to'] ?? '');

        if ('link' === $mode) {
            self::processLink($provider, $profile, $stateData);
            return;
        }

        // 1) Known provider identity?
        $user = self::findUserByProvider($providerId, (string) $profile['provider_id']);
        if ($user) {
            self::loginUser($user, $providerId, false, $redirectTo);
            return;
        }

        $email = (string) ($profile['email'] ?? '');

        // 2) No email from the provider (e.g. Facebook withheld it):
        //    park the profile and ask the visitor to add an email.
        if ('' === $email || !is_email($email)) {
            self::beginEmailCompletion($provider, $profile, $redirectTo);
            return;
        }

        // 3) Existing account with this email?
        $existing = get_user_by('email', $email);
        if ($existing) {
            if (self::isAdminUser($existing) && !self::adminAllowed($existing, $providerId)) {
                self::denyAdmin($existing, $providerId);
                return;
            }
            if (empty($profile['email_verified'])) {
                // Never auto-link on an unverified email: that would let
                // anyone who can register the address at a provider take
                // over the account. Ask them to log in, then connect.
                self::log('link_denied_unverified_email', $providerId, (int) $existing->ID, $email);
                do_action('sv_social_login_denied', 'unverified_email', $providerId, (int) $existing->ID);
                self::redirectToLogin('email_unverified');
                return;
            }
            self::linkProvider($existing, $providerId, $profile, false);
            self::loginUser($existing, $providerId, false, $redirectTo);
            return;
        }

        // 4) Brand-new account.
        if (!get_option('users_can_register')) {
            self::log('registration_closed', $providerId, 0, $email);
            self::redirectToLogin('registration_closed');
            return;
        }

        $user = self::createUser($providerId, $profile, $email, !empty($profile['email_verified']));
        if (is_wp_error($user)) {
            self::log('register_failed', $providerId, 0, $user->get_error_code());
            self::redirectToLogin('generic');
            return;
        }

        self::loginUser($user, $providerId, true, $redirectTo);
    }

    private static function processLink(ProviderInterface $provider, array $profile, array $stateData): void
    {
        $providerId = $provider->id();
        $userId = (int) ($stateData['user_id'] ?? 0);

        if (!is_user_logged_in() || get_current_user_id() !== $userId || $userId <= 0) {
            self::redirectToLogin('login_required');
            return;
        }

        $user = get_user_by('id', $userId);
        if (!$user) {
            self::redirectToLogin('generic');
            return;
        }

        if (self::isAdminUser($user) && !self::adminAllowed($user, $providerId)) {
            self::log('link_denied_admin', $providerId, $userId, '');
            self::redirectToSettings('admin_blocked');
            return;
        }

        $owner = self::findUserByProvider($providerId, (string) $profile['provider_id']);
        if ($owner && (int) $owner->ID !== $userId) {
            self::log('link_conflict', $providerId, $userId, 'provider id belongs to user ' . (int) $owner->ID);
            self::redirectToSettings('link_conflict');
            return;
        }

        self::linkProvider($user, $providerId, $profile, true);
        self::redirectToSettings('linked', $providerId);
    }

    private static function findUserByProvider(string $providerId, string $providerUserId): ?\WP_User
    {
        if ('' === $providerUserId) {
            return null;
        }
        $users = get_users([
            'meta_key'   => 'sv_social_' . $providerId . '_id',
            'meta_value' => $providerUserId,
            'number'     => 1,
            'fields'     => 'all',
        ]);
        return $users ? $users[0] : null;
    }

    private static function linkProvider(\WP_User $user, string $providerId, array $profile, bool $viaSettings): void
    {
        update_user_meta($user->ID, 'sv_social_' . $providerId . '_id', (string) $profile['provider_id']);
        update_user_meta($user->ID, 'sv_social_' . $providerId . '_linked_at', time());

        $settings = self::settings();
        $avatarUrl = (string) ($profile['avatar_url'] ?? '');
        if ('' !== $avatarUrl && !empty($settings['use_social_avatar'])) {
            $hasAvatar = (int) get_user_meta($user->ID, 'sv_social_avatar_id', true) > 0;
            if (!$hasAvatar && ($viaSettings ? !empty($settings['update_avatar_on_link']) : true)) {
                self::importAvatar($user, $avatarUrl);
            }
        }

        self::log('linked', $providerId, (int) $user->ID, $viaSettings ? 'settings' : 'email match');
        do_action('sv_social_linked', $user, $providerId);
    }

    /**
     * @return \WP_User|\WP_Error
     */
    private static function createUser(string $providerId, array $profile, string $email, bool $emailVerified)
    {
        $settings = self::settings();

        $role = (string) ($settings['new_user_role'] ?? '');
        if ('' === $role) {
            $role = (string) get_option('default_role', 'subscriber');
        }
        $role = (string) apply_filters('sv_social_new_user_role', $role, $profile, $providerId);
        if (!get_role($role)) {
            $role = 'subscriber';
        }

        $username = self::uniqueUsername($email, (string) ($profile['name'] ?? ''));

        $userId = wp_insert_user([
            'user_login'   => $username,
            'user_email'   => $email,
            'user_pass'    => wp_generate_password(32, true, true),
            'display_name' => (string) ($profile['name'] ?? '') ?: $username,
            'first_name'   => (string) ($profile['first_name'] ?? ''),
            'last_name'    => (string) ($profile['last_name'] ?? ''),
            'role'         => $role,
        ]);

        if (is_wp_error($userId)) {
            return $userId;
        }

        update_user_meta($userId, 'sv_social_' . $providerId . '_id', (string) $profile['provider_id']);
        update_user_meta($userId, 'sv_social_' . $providerId . '_linked_at', time());
        update_user_meta($userId, 'sv_social_registered_via', $providerId);
        update_user_meta($userId, 'sv_social_email_verified', $emailVerified ? 1 : 0);
        update_user_meta($userId, 'sv_social_password_set', 0);
        update_user_meta($userId, 'sv_social_welcome_pending', 1);

        $user = get_user_by('id', $userId);
        if (!$user) {
            return new \WP_Error('sv_social_create_failed', __('Account could not be created.', 'sv-social-auth'));
        }

        $avatarUrl = (string) ($profile['avatar_url'] ?? '');
        if ('' !== $avatarUrl && !empty($settings['use_social_avatar'])) {
            self::importAvatar($user, $avatarUrl);
        }

        if (!empty($settings['send_welcome_email'])) {
            // Sends the standard "set your password" email so social users
            // also gain a password route into the account.
            wp_new_user_notification($userId, null, 'user');
        }

        self::log('registered', $providerId, $userId, $email);
        do_action('sv_social_registered', $user, $providerId);

        return $user;
    }

    private static function uniqueUsername(string $email, string $name): string
    {
        $base = sanitize_user((string) strstr($email, '@', true), true);
        if ('' === $base) {
            $base = sanitize_user(str_replace(' ', '.', $name), true);
        }
        if ('' === $base) {
            $base = 'student';
        }
        $username = $base;
        $suffix = 1;
        while (username_exists($username)) {
            $suffix++;
            $username = $base . $suffix;
        }
        return $username;
    }

    private static function loginUser(\WP_User $user, string $providerId, bool $isNew, string $redirectTo): void
    {
        if (self::isAdminUser($user) && !self::adminAllowed($user, $providerId)) {
            self::denyAdmin($user, $providerId);
            return;
        }

        wp_set_current_user($user->ID);
        wp_set_auth_cookie($user->ID, true);
        // Provider-authenticated sign-in: password-verification gates
        // (forced reset / password expiry) must not interrupt this login.
        $GLOBALS['sv_social_login_in_progress'] = $providerId;
        // Fires sv-guard's success logger and any other wp_login listeners.
        do_action('wp_login', $user->user_login, $user);

        self::log($isNew ? 'login_new_user' : 'login_success', $providerId, (int) $user->ID, self::guardLockNote($user));
        do_action('sv_social_login', $user, $providerId, $isNew);

        wp_safe_redirect(self::afterLoginUrl($user, $providerId, $isNew, $redirectTo));
        exit;
    }

    private static function afterLoginUrl(\WP_User $user, string $providerId, bool $isNew, string $redirectTo): string
    {
        $settings = self::settings();
        $fallback = (string) ($settings['after_login_redirect'] ?? '/dashboard/');
        $url = '' !== $redirectTo ? $redirectTo : home_url($fallback);
        if ($isNew && '' === $redirectTo) {
            $url = add_query_arg('sv_welcome', '1', home_url($fallback));
        } elseif ($isNew) {
            // New social sign-ups still honour a requested destination
            // (e.g. returning to a course purchase).
            $url = add_query_arg('sv_welcome', '1', $redirectTo);
        }
        $url = (string) apply_filters('sv_social_login_redirect', $url, $user, $providerId, $isNew);
        return wp_validate_redirect($url, home_url($fallback));
    }

    private static function denyAdmin(\WP_User $user, string $providerId): void
    {
        self::log('login_denied_admin', $providerId, (int) $user->ID, '');
        do_action('sv_social_login_denied', 'admin_blocked', $providerId, (int) $user->ID);
        self::redirectToLogin('admin_blocked');
    }

    private static function isAdminUser(\WP_User $user): bool
    {
        return user_can($user, 'manage_options');
    }

    private static function adminAllowed(\WP_User $user, string $providerId): bool
    {
        $settings = self::settings();
        return (bool) apply_filters('sv_social_allow_admin', !empty($settings['allow_admin']), $user, $providerId);
    }

    /** Note in the log if sv-guard currently has this user/IP locked out. */
    private static function guardLockNote(\WP_User $user): string
    {
        if (!class_exists('Skillzversity\\Guard\\Plugin')) {
            return '';
        }
        global $wpdb;
        $table = $wpdb->prefix . 'sv_login_attempts';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- soft read of the guard table.
        $locked = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE (ip = %s OR username = %s) AND locked_until IS NOT NULL AND locked_until > %s",
            self::clientIp(),
            $user->user_login,
            current_time('mysql')
        ));
        return $locked ? 'guard lockout active (bypassed by social login)' : '';
    }

    /* ---------------------------------------------------------------
     * Email completion (provider withheld the email)
     * ------------------------------------------------------------- */

    private static function beginEmailCompletion(ProviderInterface $provider, array $profile, string $redirectTo): void
    {
        $token = self::randomToken(32);
        set_transient(self::PENDING_PREFIX . hash('sha256', $token), [
            'provider'    => $provider->id(),
            'profile'     => $profile,
            'redirect_to' => $redirectTo,
            'created'     => time(),
        ], self::PENDING_TTL);

        self::log('email_missing', $provider->id(), 0, (string) ($profile['provider_id'] ?? ''));

        wp_safe_redirect(add_query_arg([
            'sv_social' => 'complete',
            'token'     => $token,
        ], home_url('/')));
        exit;
    }

    public static function maybeRenderCompletion(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token is the credential; validated below.
        if (!isset($_GET['sv_social']) || 'complete' !== sanitize_key((string) wp_unslash($_GET['sv_social']))) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $token = isset($_GET['token']) ? (string) wp_unslash($_GET['token']) : '';
        $pending = '' !== $token ? get_transient(self::PENDING_PREFIX . hash('sha256', $token)) : false;

        self::enqueueAssets();

        get_header();
        ?>
        <section class="section" style="background:var(--grad-hero)">
            <div class="wrap">
                <div class="auth-card">
                    <?php if (function_exists('svtheme_lockup')) : ?>
                        <div style="text-align:center;margin-bottom:var(--s-3)"><?php svtheme_lockup('light', 'brand-lockup-img brand-lockup-img--auth'); ?></div>
                    <?php endif; ?>

                    <?php if (!is_array($pending)) : ?>
                        <h1><?php esc_html_e('This link has expired', 'sv-social-auth'); ?></h1>
                        <p class="auth-sub"><?php esc_html_e('Your social sign-in session timed out. Please start again — it only takes a moment.', 'sv-social-auth'); ?></p>
                        <p style="text-align:center"><a class="btn btn-accent btn-lg" href="<?php echo esc_url(wp_login_url()); ?>"><?php esc_html_e('Back to sign in', 'sv-social-auth'); ?></a></p>
                    <?php else : ?>
                        <?php
                        $provider = self::provider((string) $pending['provider']);
                        $name = (string) ($pending['profile']['name'] ?? '');
                        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                        $errorCode = isset($_GET['sv_social_error']) ? sanitize_key((string) wp_unslash($_GET['sv_social_error'])) : '';
                        ?>
                        <h1><?php esc_html_e('One last step', 'sv-social-auth'); ?></h1>
                        <p class="auth-sub">
                            <?php
                            printf(
                                /* translators: 1: first name or "there", 2: provider label e.g. Google. */
                                esc_html__('Hi %1$s — %2$s did not share an email address with us. Add the email you want on your Skillzversity account to finish signing up.', 'sv-social-auth'),
                                esc_html($name ? strtok($name, ' ') : __('there', 'sv-social-auth')),
                                esc_html($provider ? $provider->label() : __('your provider', 'sv-social-auth'))
                            );
                            ?>
                        </p>

                        <?php if ('' !== $errorCode) : ?>
                            <p class="sv-alert error" role="alert"><?php echo esc_html(self::errorMessage($errorCode)); ?></p>
                        <?php endif; ?>

                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                            <input type="hidden" name="action" value="sv_social_complete_email">
                            <input type="hidden" name="token" value="<?php echo esc_attr($token); ?>">
                            <?php wp_nonce_field('sv_social_complete_email'); ?>
                            <p>
                                <label for="sv-social-email"><?php esc_html_e('Email address', 'sv-social-auth'); ?></label>
                                <input type="email" id="sv-social-email" name="email" required autocomplete="email" placeholder="you@example.com">
                            </p>
                            <p>
                                <button type="submit" class="btn btn-accent btn-lg btn-block"><?php esc_html_e('Create my account', 'sv-social-auth'); ?></button>
                            </p>
                        </form>
                        <p style="text-align:center;color:var(--muted);font-size:var(--step--1)">
                            <?php esc_html_e('Already have a Skillzversity account with this email? Sign in with your password first, then connect your social account from Settings.', 'sv-social-auth'); ?>
                        </p>
                    <?php endif; ?>
                </div>
            </div>
        </section>
        <?php
        get_footer();
        exit;
    }

    public static function handleCompleteEmail(): void
    {
        check_admin_referer('sv_social_complete_email');

        $token = isset($_POST['token']) ? (string) wp_unslash($_POST['token']) : '';
        $email = isset($_POST['email']) ? sanitize_email((string) wp_unslash($_POST['email'])) : '';
        $pending = '' !== $token ? get_transient(self::PENDING_PREFIX . hash('sha256', $token)) : false;

        $backToForm = static function (string $code) use ($token): void {
            wp_safe_redirect(add_query_arg([
                'sv_social'       => 'complete',
                'token'           => $token,
                'sv_social_error' => $code,
            ], home_url('/')));
            exit;
        };

        if (!is_array($pending)) {
            self::redirectToLogin('invalid_state');
        }
        if (!is_email($email)) {
            $backToForm('invalid_email');
        }

        $providerId = (string) $pending['provider'];
        $profile = (array) $pending['profile'];
        $redirectTo = (string) ($pending['redirect_to'] ?? '');

        // Identity may have been linked in the meantime.
        $owner = self::findUserByProvider($providerId, (string) ($profile['provider_id'] ?? ''));
        if ($owner) {
            delete_transient(self::PENDING_PREFIX . hash('sha256', $token));
            self::loginUser($owner, $providerId, false, $redirectTo);
            return;
        }

        $existing = get_user_by('email', $email);
        if ($existing) {
            if (is_user_logged_in() && get_current_user_id() === (int) $existing->ID) {
                delete_transient(self::PENDING_PREFIX . hash('sha256', $token));
                self::linkProvider($existing, $providerId, $profile, true);
                self::redirectToSettings('linked', $providerId);
                return;
            }
            // The typed email is unverified, so never attach it to an
            // existing account automatically.
            self::log('complete_email_conflict', $providerId, (int) $existing->ID, $email);
            $backToForm('email_exists');
        }

        if (!get_option('users_can_register')) {
            $backToForm('registration_closed');
        }

        $user = self::createUser($providerId, $profile, $email, false);
        if (is_wp_error($user)) {
            $backToForm('generic');
        }

        delete_transient(self::PENDING_PREFIX . hash('sha256', $token));
        self::loginUser($user, $providerId, true, $redirectTo);
    }

    /* ---------------------------------------------------------------
     * Avatar import + display
     * ------------------------------------------------------------- */

    private static function importAvatar(\WP_User $user, string $avatarUrl): void
    {
        if (!wp_http_validate_url($avatarUrl)) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $tmp = download_url($avatarUrl, 15);
        if (is_wp_error($tmp)) {
            return;
        }

        // Basic size guard (provider avatars are small).
        if (filesize($tmp) > 2 * 1024 * 1024) {
            @unlink($tmp); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            return;
        }

        $fileArray = [
            'name'     => 'sv-social-avatar-' . $user->ID . '.jpg',
            'tmp_name' => $tmp,
        ];
        $attachmentId = media_handle_sideload($fileArray, 0, sprintf(
            /* translators: %s: user display name. */
            __('Profile photo for %s', 'sv-social-auth'),
            $user->display_name
        ));

        if (is_wp_error($attachmentId)) {
            @unlink($tmp); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            return;
        }

        update_user_meta($user->ID, 'sv_social_avatar_id', (int) $attachmentId);
        update_user_meta($user->ID, 'sv_social_avatar_url', esc_url_raw($avatarUrl));
    }

    public static function filterAvatarData(array $args, $idOrEmail): array
    {
        $settings = self::settings();
        if (empty($settings['use_social_avatar'])) {
            return $args;
        }

        $userId = 0;
        if (is_numeric($idOrEmail)) {
            $userId = (int) $idOrEmail;
        } elseif ($idOrEmail instanceof \WP_User) {
            $userId = (int) $idOrEmail->ID;
        } elseif ($idOrEmail instanceof \WP_Post) {
            $userId = (int) $idOrEmail->post_author;
        } elseif (is_string($idOrEmail) && is_email($idOrEmail)) {
            $user = get_user_by('email', $idOrEmail);
            $userId = $user ? (int) $user->ID : 0;
        }

        if ($userId <= 0) {
            return $args;
        }

        $attachmentId = (int) get_user_meta($userId, 'sv_social_avatar_id', true);
        if ($attachmentId <= 0) {
            return $args;
        }

        $size = (int) ($args['size'] ?? 96);
        $imageSize = $size > 300 ? 'medium' : 'thumbnail';
        $url = wp_get_attachment_image_url($attachmentId, $imageSize);
        if (!$url) {
            $url = wp_get_attachment_url($attachmentId);
        }
        if ($url) {
            $args['url'] = (string) apply_filters('sv_social_avatar_url', $url, $userId, $size);
            $args['found_avatar'] = true;
        }
        return $args;
    }

    /* ---------------------------------------------------------------
     * Password bookkeeping (for safe unlinking)
     * ------------------------------------------------------------- */

    public static function markPasswordSet($user): void
    {
        if ($user instanceof \WP_User) {
            update_user_meta($user->ID, 'sv_social_password_set', 1);
        }
    }

    public static function maybeMarkPasswordSet(int $userId, $oldUserData): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability + core nonce already handled by profile update.
        if (!empty($_POST['pass1'])) {
            update_user_meta($userId, 'sv_social_password_set', 1);
        }
    }

    public static function markPasswordSetOnRegister(int $userId): void
    {
        // Social-created users get sv_social_password_set=0 in createUser();
        // everyone else registered with a password (or an emailed link).
        if ('' === (string) get_user_meta($userId, 'sv_social_registered_via', true)
            && '' === (string) get_user_meta($userId, 'sv_social_password_set', true)) {
            update_user_meta($userId, 'sv_social_password_set', 1);
        }
    }

    private static function userHasPassword(\WP_User $user): bool
    {
        if ('' === (string) get_user_meta($user->ID, 'sv_social_registered_via', true)) {
            return true; // Registered the classic way.
        }
        return 1 === (int) get_user_meta($user->ID, 'sv_social_password_set', true);
    }

    /** @return string[] Provider ids currently linked to the user. */
    private static function linkedProviders(\WP_User $user): array
    {
        $linked = [];
        foreach (self::providers() as $id => $provider) {
            if ('' !== (string) get_user_meta($user->ID, 'sv_social_' . $id . '_id', true)) {
                $linked[] = $id;
            }
        }
        return $linked;
    }

    /* ---------------------------------------------------------------
     * Buttons rendering
     * ------------------------------------------------------------- */

    public static function enqueueLoginAssets(): void
    {
        self::enqueueAssets();
    }

    public static function enqueueFrontendAssets(): void
    {
        $needed = false;
        if (is_page(['login', 'settings'])) {
            $needed = true;
        }
        if (!$needed && is_singular()) {
            $post = get_post();
            if ($post && (has_shortcode($post->post_content, 'sv_social_buttons') || has_shortcode($post->post_content, 'sv_social_accounts'))) {
                $needed = true;
            }
        }
        if (!$needed && is_user_logged_in() && get_user_meta(get_current_user_id(), 'sv_social_welcome_pending', true)) {
            $needed = true;
        }
        if ($needed) {
            self::enqueueAssets();
        }
    }

    private static function enqueueAssets(): void
    {
        $path = plugin_dir_path(__FILE__) . 'assets/social-auth.css';
        $ver = file_exists($path) ? (string) filemtime($path) : self::VERSION;
        wp_enqueue_style('sv-social-auth', plugin_dir_url(__FILE__) . 'assets/social-auth.css', [], $ver);
    }

    public static function renderButtonsLoginForm(): void
    {
        if (empty(self::settings()['show_on_login'])) {
            return;
        }
        echo self::buttonsHtml('login'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with escaped parts.
    }

    public static function renderButtonsRegisterForm(): void
    {
        if (empty(self::settings()['show_on_register'])) {
            return;
        }
        echo self::buttonsHtml('register'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    public static function frontendButtonsTop(string $content): string
    {
        $html = '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only error code, mapped to fixed strings.
        $errorCode = isset($_GET['sv_social_error']) ? sanitize_key((string) wp_unslash($_GET['sv_social_error'])) : '';
        if ('' !== $errorCode) {
            $html .= '<p class="sv-alert error" role="alert">' . esc_html(self::errorMessage($errorCode)) . '</p>';
        }
        if (!empty(self::settings()['show_on_frontend'])) {
            $html .= self::buttonsHtml('frontend');
        }
        return $html . $content;
    }

    public static function shortcodeButtons($atts = []): string
    {
        self::enqueueAssets();
        $atts = is_array($atts) ? $atts : [];
        $context = isset($atts['context']) ? sanitize_key((string) $atts['context']) : 'shortcode';
        if (!in_array($context, ['shortcode', 'register', 'frontend', 'login'], true)) {
            $context = 'shortcode';
        }
        return self::buttonsHtml($context);
    }

    private static function buttonsHtml(string $context): string
    {
        if (!(bool) apply_filters('sv_social_show_buttons', true, $context)) {
            return '';
        }

        $providers = self::activeProviders();
        if (!$providers) {
            return '';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- passthrough redirect target, validated on use.
        $redirectTo = isset($_REQUEST['redirect_to']) ? esc_url_raw((string) wp_unslash($_REQUEST['redirect_to'])) : '';
        $redirectTo = $redirectTo ? wp_validate_redirect($redirectTo, '') : '';

        $html = '<div class="sv-social-wrap" data-context="' . esc_attr($context) . '">';
        // On the register page the email form comes first, so the divider
        // leads into the buttons instead of away from them.
        if ('register' === $context) {
            $html .= '<div class="sv-social-divider" aria-hidden="true"><span>' . esc_html__('or sign up with', 'sv-social-auth') . '</span></div>';
        }
        $html .= '<div class="sv-social-buttons">';
        foreach ($providers as $id => $provider) {
            $html .= sprintf(
                '<a class="sv-social-btn %s" href="%s" rel="nofollow">%s<span>%s</span></a>',
                esc_attr($provider->buttonClass()),
                esc_url(self::startUrl($id, 'login', $redirectTo)),
                $provider->iconSvg(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static inline SVG from provider class.
                esc_html(sprintf(
                    /* translators: %s: provider label, e.g. Google. */
                    'register' === $context ? __('Sign up with %s', 'sv-social-auth') : __('Continue with %s', 'sv-social-auth'),
                    $provider->label()
                ))
            );
        }
        $html .= '</div>';
        if ('register' !== $context) {
            $html .= '<div class="sv-social-divider" aria-hidden="true"><span>' . esc_html__('or continue with email', 'sv-social-auth') . '</span></div>';
        }
        $html .= '</div>';
        return $html;
    }

    /* ---------------------------------------------------------------
     * Error / notice plumbing
     * ------------------------------------------------------------- */

    private static function errorMessage(string $code): string
    {
        $messages = [
            'provider_denied'    => __('Sign-in was cancelled. You can try again, or use your email and password below.', 'sv-social-auth'),
            'invalid_state'      => __('That sign-in link expired or could not be verified. Please try again.', 'sv-social-auth'),
            'rate_limited'       => __('Too many sign-in attempts. Please wait a few minutes and try again.', 'sv-social-auth'),
            'not_configured'     => __('Social sign-in is not available right now. Please use your email and password.', 'sv-social-auth'),
            'admin_blocked'      => __('Administrator accounts must sign in with a password for security. Social sign-in is disabled for admins.', 'sv-social-auth'),
            'email_unverified'   => __('We found an account with this email, but your provider has not verified it. Please sign in with your password, then connect your social account from Settings.', 'sv-social-auth'),
            'email_exists'       => __('An account with this email already exists. Please sign in with your password, then connect your social account from Settings.', 'sv-social-auth'),
            'invalid_email'      => __('Please enter a valid email address.', 'sv-social-auth'),
            'registration_closed' => __('New registrations are currently closed. Please contact us if you need an account.', 'sv-social-auth'),
            'login_required'     => __('Please sign in first, then connect your social account from Settings.', 'sv-social-auth'),
            'generic'            => __('Social sign-in could not be completed. Please try again, or use your email and password below.', 'sv-social-auth'),
        ];
        return $messages[$code] ?? $messages['generic'];
    }

    private static function settingsNotice(string $code, string $providerId = ''): string
    {
        $provider = $providerId ? self::provider($providerId) : null;
        $label = $provider ? $provider->label() : __('Social account', 'sv-social-auth');
        $messages = [
            'linked'         => sprintf(/* translators: %s: provider label. */ __('%s connected. You can now sign in with it.', 'sv-social-auth'), $label),
            'unlinked'       => sprintf(/* translators: %s: provider label. */ __('%s disconnected.', 'sv-social-auth'), $label),
            'link_conflict'  => sprintf(/* translators: %s: provider label. */ __('That %s account is already connected to a different Skillzversity account.', 'sv-social-auth'), $label),
            'admin_blocked'  => __('Administrator accounts cannot use social sign-in. This is a security rule.', 'sv-social-auth'),
            'wrong_password' => __('That password did not match, so nothing was changed.', 'sv-social-auth'),
            'password_set'   => __('Password saved. You can now disconnect your social account safely.', 'sv-social-auth'),
            'need_password'  => __('Set a password first so you do not lose access to your account.', 'sv-social-auth'),
            'weak_password'  => __('Please choose a password of at least 10 characters, and make sure both fields match.', 'sv-social-auth'),
            'generic'        => __('Something went wrong. Please try again.', 'sv-social-auth'),
        ];
        return $messages[$code] ?? $messages['generic'];
    }

    public static function appendSocialError(string $error): string
    {
        // wp-login.php only applies login_errors when WordPress itself has
        // errors, so the social message is rendered via login_message
        // (always applied). Kept as a pass-through to avoid duplicates.
        return $error;
    }

    public static function appendSocialMessage(string $message): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only error code, mapped to fixed strings.
        $code = isset($_GET['sv_social_error']) ? sanitize_key((string) wp_unslash($_GET['sv_social_error'])) : '';
        if ('' === $code) {
            return $message;
        }
        return $message . '<div class="sv-social-login-error" role="alert"><p>' . esc_html(self::errorMessage($code)) . '</p></div>';
    }

    private static function redirectToLogin(string $errorCode): void
    {
        $url = add_query_arg('sv_social_error', $errorCode, wp_login_url());
        wp_safe_redirect($url);
        exit;
    }

    private static function settingsUrl(): string
    {
        $page = get_page_by_path('settings');
        return $page ? (string) get_permalink($page) : home_url('/settings/');
    }

    private static function redirectToSettings(string $notice, string $providerId = ''): void
    {
        $url = add_query_arg([
            'sv_social_notice'   => $notice,
            'sv_social_provider' => $providerId,
        ], self::settingsUrl());
        wp_safe_redirect($url . '#sv-connected-accounts');
        exit;
    }

    /* ---------------------------------------------------------------
     * Welcome banner
     * ------------------------------------------------------------- */

    public static function maybeWelcomeBanner(): void
    {
        if (!is_user_logged_in()) {
            return;
        }
        if (!get_user_meta(get_current_user_id(), 'sv_social_welcome_pending', true)) {
            return;
        }
        add_action('wp_footer', [self::class, 'renderWelcomeBanner']);
    }

    public static function renderWelcomeBanner(): void
    {
        $user = wp_get_current_user();
        delete_user_meta($user->ID, 'sv_social_welcome_pending');

        $firstName = $user->first_name ?: strtok((string) $user->display_name, ' ');
        $coursesUrl = get_post_type_archive_link('sv_course') ?: home_url('/courses/');
        ?>
        <div class="sv-social-welcome" role="status">
            <div class="sv-social-welcome-inner">
                <p>
                    <strong><?php echo esc_html(sprintf(/* translators: %s: first name. */ __('Welcome to Skillzversity, %s!', 'sv-social-auth'), $firstName)); ?></strong>
                    <?php esc_html_e('Your account is ready. Start with a free course and meet your AI tutor.', 'sv-social-auth'); ?>
                </p>
                <a class="sv-social-welcome-cta" href="<?php echo esc_url($coursesUrl); ?>"><?php esc_html_e('Browse free courses', 'sv-social-auth'); ?></a>
                <button type="button" class="sv-social-welcome-close" aria-label="<?php esc_attr_e('Dismiss', 'sv-social-auth'); ?>">&times;</button>
            </div>
        </div>
        <script>
        (function(){var b=document.querySelector('.sv-social-welcome');if(!b)return;var c=b.querySelector('.sv-social-welcome-close');if(c){c.addEventListener('click',function(){b.remove();});}})();
        </script>
        <?php
    }

    /* ---------------------------------------------------------------
     * Connected accounts (Settings page)
     * ------------------------------------------------------------- */

    public static function shortcodeAccounts($atts = []): string
    {
        self::enqueueAssets();

        if (!is_user_logged_in()) {
            return '<p class="sv-alert">' . esc_html__('Sign in to manage your connected accounts.', 'sv-social-auth') . '</p>';
        }

        $user = wp_get_current_user();
        $settings = self::settings();
        $linked = self::linkedProviders($user);
        $hasPassword = self::userHasPassword($user);
        $isAdmin = self::isAdminUser($user) && !self::adminAllowed($user, '');

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice code, mapped to fixed strings.
        $notice = isset($_GET['sv_social_notice']) ? sanitize_key((string) wp_unslash($_GET['sv_social_notice'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $noticeProvider = isset($_GET['sv_social_provider']) ? sanitize_key((string) wp_unslash($_GET['sv_social_provider'])) : '';

        ob_start();
        ?>
        <section class="sv-social-accounts" id="sv-connected-accounts">
            <h2><?php esc_html_e('Connected accounts', 'sv-social-auth'); ?></h2>
            <p class="sv-social-accounts-intro"><?php esc_html_e('Connect Google or Facebook to sign in with one tap. You can disconnect at any time.', 'sv-social-auth'); ?></p>

            <?php if ('' !== $notice) : ?>
                <p class="sv-alert <?php echo in_array($notice, ['linked', 'unlinked', 'password_set'], true) ? 'success' : 'error'; ?>" role="status">
                    <?php echo esc_html(self::settingsNotice($notice, $noticeProvider)); ?>
                </p>
            <?php endif; ?>

            <?php if ($isAdmin) : ?>
                <p class="sv-alert"><?php esc_html_e('Social sign-in is disabled for administrator accounts. Admins sign in with a password — this keeps the site safe even if a social account is compromised.', 'sv-social-auth'); ?></p>
            <?php endif; ?>

            <ul class="sv-social-account-list">
                <?php foreach (self::providers() as $id => $provider) : ?>
                    <?php
                    $isLinked = in_array($id, $linked, true);
                    $configured = !empty($settings[$id . '_enabled']) && $provider->isConfigured($settings);
                    $isLastMethod = $isLinked && 1 === count($linked) && !$hasPassword;
                    ?>
                    <li class="sv-social-account">
                        <span class="sv-social-account-icon <?php echo esc_attr($provider->buttonClass()); ?>"><?php echo $provider->iconSvg(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                        <span class="sv-social-account-meta">
                            <strong><?php echo esc_html($provider->label()); ?></strong>
                            <small>
                                <?php
                                if ($isLinked) {
                                    $linkedAt = (int) get_user_meta($user->ID, 'sv_social_' . $id . '_linked_at', true);
                                    echo esc_html($linkedAt
                                        ? sprintf(/* translators: %s: date. */ __('Connected since %s', 'sv-social-auth'), date_i18n(get_option('date_format'), $linkedAt))
                                        : __('Connected', 'sv-social-auth'));
                                } elseif (!$configured) {
                                    esc_html_e('Not available yet', 'sv-social-auth');
                                } else {
                                    esc_html_e('Not connected', 'sv-social-auth');
                                }
                                ?>
                            </small>
                        </span>

                        <?php if ($isLinked) : ?>
                            <form class="sv-social-unlink" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                <input type="hidden" name="action" value="sv_social_unlink">
                                <input type="hidden" name="provider" value="<?php echo esc_attr($id); ?>">
                                <?php wp_nonce_field('sv_social_unlink_' . $id); ?>
                                <?php if ($isLastMethod) : ?>
                                    <span class="sv-social-unlink-note"><?php esc_html_e('This is your only sign-in method. Set a password below first, then disconnect.', 'sv-social-auth'); ?></span>
                                <?php else : ?>
                                    <label class="sv-social-unlink-pw">
                                        <span><?php esc_html_e('Confirm with your password', 'sv-social-auth'); ?></span>
                                        <input type="password" name="current_password" required autocomplete="current-password">
                                    </label>
                                    <button type="submit" class="btn btn-ghost"><?php esc_html_e('Disconnect', 'sv-social-auth'); ?></button>
                                <?php endif; ?>
                            </form>
                        <?php elseif ($configured && !$isAdmin) : ?>
                            <a class="btn btn-ghost" href="<?php echo esc_url(self::startUrl($id, 'link')); ?>">
                                <?php echo esc_html(sprintf(/* translators: %s: provider label. */ __('Connect %s', 'sv-social-auth'), $provider->label())); ?>
                            </a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>

            <?php if (!$hasPassword) : ?>
                <div class="sv-social-set-password">
                    <h3><?php esc_html_e('Set a password', 'sv-social-auth'); ?></h3>
                    <p><?php esc_html_e('You signed up with a social account. Add a password so you can also sign in with your email — and so you can disconnect social accounts safely.', 'sv-social-auth'); ?></p>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="sv_social_set_password">
                        <?php wp_nonce_field('sv_social_set_password'); ?>
                        <p>
                            <label for="sv-social-new-pass"><?php esc_html_e('New password', 'sv-social-auth'); ?></label>
                            <input type="password" id="sv-social-new-pass" name="new_password" required minlength="10" autocomplete="new-password">
                        </p>
                        <p>
                            <label for="sv-social-new-pass-2"><?php esc_html_e('Confirm password', 'sv-social-auth'); ?></label>
                            <input type="password" id="sv-social-new-pass-2" name="new_password_confirm" required minlength="10" autocomplete="new-password">
                        </p>
                        <p><button type="submit" class="btn btn-accent"><?php esc_html_e('Save password', 'sv-social-auth'); ?></button></p>
                    </form>
                </div>
            <?php endif; ?>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    public static function handleUnlink(): void
    {
        if (!is_user_logged_in()) {
            self::redirectToLogin('login_required');
        }

        $providerId = isset($_POST['provider']) ? sanitize_key((string) wp_unslash($_POST['provider'])) : '';
        check_admin_referer('sv_social_unlink_' . $providerId);

        $user = wp_get_current_user();
        $provider = self::provider($providerId);
        if (!$provider || '' === (string) get_user_meta($user->ID, 'sv_social_' . $providerId . '_id', true)) {
            self::redirectToSettings('generic', $providerId);
        }

        $linked = self::linkedProviders($user);
        $hasPassword = self::userHasPassword($user);

        if (1 === count($linked) && !$hasPassword) {
            // Last sign-in method and no password: refuse until a password exists.
            self::redirectToSettings('need_password', $providerId);
        }

        $password = isset($_POST['current_password']) ? (string) wp_unslash($_POST['current_password']) : '';
        if (!wp_check_password($password, $user->user_pass, $user->ID)) {
            self::log('unlink_denied_password', $providerId, (int) $user->ID, '');
            self::redirectToSettings('wrong_password', $providerId);
        }

        delete_user_meta($user->ID, 'sv_social_' . $providerId . '_id');
        delete_user_meta($user->ID, 'sv_social_' . $providerId . '_linked_at');
        self::log('unlinked', $providerId, (int) $user->ID, '');
        do_action('sv_social_unlinked', $user, $providerId);

        self::redirectToSettings('unlinked', $providerId);
    }

    public static function handleSetPassword(): void
    {
        if (!is_user_logged_in()) {
            self::redirectToLogin('login_required');
        }
        check_admin_referer('sv_social_set_password');

        $user = wp_get_current_user();
        $password = isset($_POST['new_password']) ? (string) wp_unslash($_POST['new_password']) : '';
        $confirm = isset($_POST['new_password_confirm']) ? (string) wp_unslash($_POST['new_password_confirm']) : '';

        if (strlen($password) < 10 || !hash_equals($password, $confirm)) {
            self::redirectToSettings('weak_password');
        }

        wp_set_password($password, $user->ID);
        update_user_meta($user->ID, 'sv_social_password_set', 1);
        // wp_set_password logs the user out everywhere; restore this session.
        wp_set_current_user($user->ID);
        wp_set_auth_cookie($user->ID, true);

        self::log('password_set', '', (int) $user->ID, 'settings');
        self::redirectToSettings('password_set');
    }

    /* ---------------------------------------------------------------
     * Logging + rate limiting + helpers
     * ------------------------------------------------------------- */

    public static function log(string $event, string $providerId, int $userId, string $detail): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned log table.
        $wpdb->insert(self::table(), [
            'user_id'    => $userId,
            'provider'   => substr($providerId, 0, 32),
            'event'      => substr($event, 0, 48),
            'detail'     => substr($detail, 0, 255),
            'ip'         => self::clientIp(),
            'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            'created_at' => current_time('mysql'),
        ], ['%d', '%s', '%s', '%s', '%s', '%s', '%s']);

        // Opportunistic pruning (about 1 in 50 writes).
        if (1 === wp_rand(1, 50)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query($wpdb->prepare("DELETE FROM " . self::table() . " WHERE created_at < %s", gmdate('Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS)));
        }
    }

    private static function rateLimit(string $bucket, int $limit, int $windowSeconds): bool
    {
        $key = 'sv_social_rl_' . $bucket . '_' . md5(self::clientIp());
        $count = (int) get_transient($key);
        if ($count >= $limit) {
            return false;
        }
        set_transient($key, $count + 1, $windowSeconds);
        return true;
    }

    public static function clientIp(): string
    {
        if (class_exists('Skillzversity\\Guard\\Plugin')) {
            return (string) \Skillzversity\Guard\Plugin::clientIp();
        }
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    private static function randomToken(int $bytes): string
    {
        return self::base64UrlEncode(random_bytes($bytes));
    }

    private static function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function clearStateCookie(): void
    {
        setcookie(self::STATE_COOKIE, '', [
            'expires'  => time() - 3600,
            'path'     => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /* ---------------------------------------------------------------
     * Admin settings
     * ------------------------------------------------------------- */

    public static function registerSettings(): void
    {
        register_setting('sv_social_auth', self::OPTION, [
            'type'              => 'array',
            'sanitize_callback' => [self::class, 'sanitizeSettings'],
            'default'           => self::defaults(),
        ]);
    }

    public static function sanitizeSettings($input): array
    {
        $input = is_array($input) ? $input : [];
        $existing = self::settings();
        $defaults = self::defaults();
        $out = $defaults;

        foreach (['google_enabled', 'facebook_enabled', 'show_on_login', 'show_on_register', 'show_on_frontend', 'allow_admin', 'use_social_avatar', 'update_avatar_on_link', 'send_welcome_email'] as $key) {
            $out[$key] = !empty($input[$key]) ? 1 : 0;
        }

        $out['google_client_id'] = sanitize_text_field((string) ($input['google_client_id'] ?? ''));
        $out['facebook_app_id'] = sanitize_text_field((string) ($input['facebook_app_id'] ?? ''));

        foreach (['google_client_secret', 'facebook_app_secret'] as $key) {
            $submitted = trim((string) ($input[$key] ?? ''));
            if (!empty($input[$key . '_clear'])) {
                $out[$key] = '';
            } elseif ('' !== $submitted) {
                $out[$key] = $submitted;
            } else {
                // Empty field = keep the saved secret (never echoed back).
                $out[$key] = (string) ($existing[$key] ?? '');
            }
        }

        $role = sanitize_key((string) ($input['new_user_role'] ?? ''));
        $out['new_user_role'] = ('' === $role || get_role($role)) ? $role : '';

        $redirect = sanitize_text_field((string) ($input['after_login_redirect'] ?? '/dashboard/'));
        $out['after_login_redirect'] = '/' . ltrim($redirect, '/');

        self::$settings = null; // Re-read merged values next call.
        return $out;
    }

    public static function adminMenu(): void
    {
        if (class_exists('SV_Admin') || menu_page_url('skillzversity-lms', false)) {
            add_submenu_page(
                'skillzversity-lms',
                __('Social Login', 'sv-social-auth'),
                __('Social Login', 'sv-social-auth'),
                'manage_options',
                'sv-social-auth',
                [self::class, 'renderSettingsPage']
            );
        } else {
            add_options_page(
                __('Skillzversity Social Login', 'sv-social-auth'),
                __('SV Social Login', 'sv-social-auth'),
                'manage_options',
                'sv-social-auth',
                [self::class, 'renderSettingsPage']
            );
        }
    }

    public static function actionLinks(array $links): array
    {
        $url = menu_page_url('sv-social-auth', false) ?: admin_url('options-general.php?page=sv-social-auth');
        array_unshift($links, '<a href="' . esc_url($url) . '">' . esc_html__('Settings', 'sv-social-auth') . '</a>');
        return $links;
    }

    private static function checkboxField(array $settings, string $key, string $label, string $desc = ''): void
    {
        ?>
        <label>
            <input type="checkbox" name="<?php echo esc_attr(self::OPTION . '[' . $key . ']'); ?>" value="1" <?php checked(!empty($settings[$key])); ?>>
            <?php echo esc_html($label); ?>
        </label>
        <?php if ('' !== $desc) : ?>
            <p class="description"><?php echo esc_html($desc); ?></p>
        <?php endif; ?>
        <?php
    }

    private static function secretField(array $settings, string $key, string $label): void
    {
        $hasSecret = '' !== (string) ($settings[$key] ?? '');
        ?>
        <input type="password" class="regular-text" autocomplete="new-password"
               name="<?php echo esc_attr(self::OPTION . '[' . $key . ']'); ?>" value=""
               placeholder="<?php echo esc_attr($hasSecret ? __('•••••••••••• (saved — leave blank to keep)', 'sv-social-auth') : __('Paste secret', 'sv-social-auth')); ?>">
        <?php if ($hasSecret) : ?>
            <label style="margin-left:.6rem">
                <input type="checkbox" name="<?php echo esc_attr(self::OPTION . '[' . $key . '_clear]'); ?>" value="1">
                <?php esc_html_e('Remove saved secret', 'sv-social-auth'); ?>
            </label>
        <?php endif; ?>
        <?php
    }

    private static function redirectUriRow(string $providerId): void
    {
        $uri = self::redirectUri($providerId);
        $liveUri = str_replace(
            (string) wp_parse_url(home_url('/'), PHP_URL_HOST),
            'skillzversity.com',
            $uri
        );
        ?>
        <p>
            <strong><?php esc_html_e('Redirect URI (this site):', 'sv-social-auth'); ?></strong><br>
            <input type="text" readonly class="large-text code sv-social-copy-source" value="<?php echo esc_attr($uri); ?>">
            <button type="button" class="button sv-social-copy"><?php esc_html_e('Copy', 'sv-social-auth'); ?></button>
        </p>
        <?php if ($liveUri !== $uri) : ?>
            <p>
                <strong><?php esc_html_e('Redirect URI (live site, add at swap):', 'sv-social-auth'); ?></strong><br>
                <input type="text" readonly class="large-text code sv-social-copy-source" value="<?php echo esc_attr($liveUri); ?>">
                <button type="button" class="button sv-social-copy"><?php esc_html_e('Copy', 'sv-social-auth'); ?></button>
            </p>
        <?php endif; ?>
        <?php
    }

    public static function renderSettingsPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        $settings = self::settings();
        $google = self::provider('google');
        $facebook = self::provider('facebook');
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Skillzversity Social Login', 'sv-social-auth'); ?></h1>
            <p><?php esc_html_e('Let students sign up and sign in with Google or Facebook. Buttons appear automatically once a provider has credentials saved — until then visitors only see the normal email/password form.', 'sv-social-auth'); ?></p>

            <form method="post" action="options.php">
                <?php settings_fields('sv_social_auth'); ?>

                <h2><?php esc_html_e('Google', 'sv-social-auth'); ?></h2>
                <p>
                    <?php if ($google && $google->isConfigured($settings)) : ?>
                        <span style="color:#0B7A55"><strong><?php esc_html_e('● Configured — button is live', 'sv-social-auth'); ?></strong></span>
                    <?php else : ?>
                        <span style="color:#B84E00"><strong><?php esc_html_e('● Not configured — button hidden', 'sv-social-auth'); ?></strong></span>
                    <?php endif; ?>
                </p>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php esc_html_e('Enable Google', 'sv-social-auth'); ?></th>
                        <td><?php self::checkboxField($settings, 'google_enabled', __('Show “Continue with Google”', 'sv-social-auth')); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sv-google-client-id"><?php esc_html_e('Client ID', 'sv-social-auth'); ?></label></th>
                        <td><input type="text" id="sv-google-client-id" class="large-text code" name="<?php echo esc_attr(self::OPTION . '[google_client_id]'); ?>" value="<?php echo esc_attr((string) $settings['google_client_id']); ?>" placeholder="1234567890-abc….apps.googleusercontent.com"></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Client secret', 'sv-social-auth'); ?></th>
                        <td><?php self::secretField($settings, 'google_client_secret', __('Client secret', 'sv-social-auth')); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Console setup', 'sv-social-auth'); ?></th>
                        <td>
                            <?php self::redirectUriRow('google'); ?>
                            <p class="description"><?php esc_html_e('Google Cloud Console → APIs & Services → Credentials → Create OAuth client ID (Web application) → paste the redirect URI above under “Authorized redirect URIs”.', 'sv-social-auth'); ?></p>
                        </td>
                    </tr>
                </table>

                <h2><?php esc_html_e('Facebook', 'sv-social-auth'); ?></h2>
                <p>
                    <?php if ($facebook && $facebook->isConfigured($settings)) : ?>
                        <span style="color:#0B7A55"><strong><?php esc_html_e('● Configured — button is live', 'sv-social-auth'); ?></strong></span>
                    <?php else : ?>
                        <span style="color:#B84E00"><strong><?php esc_html_e('● Not configured — button hidden', 'sv-social-auth'); ?></strong></span>
                    <?php endif; ?>
                </p>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php esc_html_e('Enable Facebook', 'sv-social-auth'); ?></th>
                        <td><?php self::checkboxField($settings, 'facebook_enabled', __('Show “Continue with Facebook”', 'sv-social-auth')); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sv-facebook-app-id"><?php esc_html_e('App ID', 'sv-social-auth'); ?></label></th>
                        <td><input type="text" id="sv-facebook-app-id" class="regular-text code" name="<?php echo esc_attr(self::OPTION . '[facebook_app_id]'); ?>" value="<?php echo esc_attr((string) $settings['facebook_app_id']); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('App secret', 'sv-social-auth'); ?></th>
                        <td><?php self::secretField($settings, 'facebook_app_secret', __('App secret', 'sv-social-auth')); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Console setup', 'sv-social-auth'); ?></th>
                        <td>
                            <?php self::redirectUriRow('facebook'); ?>
                            <p class="description"><?php esc_html_e('Meta for Developers → your app → Facebook Login → Settings → paste the redirect URI above under “Valid OAuth Redirect URIs”.', 'sv-social-auth'); ?></p>
                        </td>
                    </tr>
                </table>

                <h2><?php esc_html_e('Behaviour', 'sv-social-auth'); ?></h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><?php esc_html_e('Button placement', 'sv-social-auth'); ?></th>
                        <td>
                            <?php self::checkboxField($settings, 'show_on_login', __('Login page', 'sv-social-auth')); ?><br>
                            <?php self::checkboxField($settings, 'show_on_register', __('Register page', 'sv-social-auth')); ?><br>
                            <?php self::checkboxField($settings, 'show_on_frontend', __('Front-end sign-in form (/login/)', 'sv-social-auth')); ?>
                            <p class="description"><?php esc_html_e('You can also place buttons anywhere with the [sv_social_buttons] shortcode.', 'sv-social-auth'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Security', 'sv-social-auth'); ?></th>
                        <td><?php self::checkboxField($settings, 'allow_admin', __('Allow administrators to use social sign-in', 'sv-social-auth'), __('Off (recommended): admin accounts must use a password, so a compromised Google/Facebook account can never take over the site.', 'sv-social-auth')); ?></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Profile photo', 'sv-social-auth'); ?></th>
                        <td>
                            <?php self::checkboxField($settings, 'use_social_avatar', __('Use the provider profile photo as the Skillzversity avatar', 'sv-social-auth')); ?><br>
                            <?php self::checkboxField($settings, 'update_avatar_on_link', __('Also replace the avatar when an existing user connects a provider', 'sv-social-auth')); ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sv-social-role"><?php esc_html_e('New user role', 'sv-social-auth'); ?></label></th>
                        <td>
                            <select id="sv-social-role" name="<?php echo esc_attr(self::OPTION . '[new_user_role]'); ?>">
                                <option value=""><?php echo esc_html(sprintf(/* translators: %s: default role name. */ __('Site default (%s)', 'sv-social-auth'), get_option('default_role'))); ?></option>
                                <?php foreach (wp_roles()->get_names() as $roleKey => $roleName) : ?>
                                    <option value="<?php echo esc_attr($roleKey); ?>" <?php selected($settings['new_user_role'], $roleKey); ?>><?php echo esc_html($roleName); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="sv-social-redirect"><?php esc_html_e('After sign-in, go to', 'sv-social-auth'); ?></label></th>
                        <td><input type="text" id="sv-social-redirect" class="regular-text code" name="<?php echo esc_attr(self::OPTION . '[after_login_redirect]'); ?>" value="<?php echo esc_attr((string) $settings['after_login_redirect']); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('Welcome email', 'sv-social-auth'); ?></th>
                        <td><?php self::checkboxField($settings, 'send_welcome_email', __('Email new social users a “set your password” link', 'sv-social-auth'), __('Gives them a password route into the account as a backup.', 'sv-social-auth')); ?></td>
                    </tr>
                </table>

                <?php submit_button(); ?>
            </form>

            <h2><?php esc_html_e('Recent social sign-in activity', 'sv-social-auth'); ?></h2>
            <?php self::renderLogTable(); ?>

            <script>
            (function(){
                document.querySelectorAll('.sv-social-copy').forEach(function(btn){
                    btn.addEventListener('click', function(){
                        var wrap = btn.closest('p');
                        var input = wrap ? wrap.querySelector('.sv-social-copy-source') : null;
                        if (!input) return;
                        var done = function(){ btn.textContent = '<?php echo esc_js(__('Copied!', 'sv-social-auth')); ?>'; setTimeout(function(){ btn.textContent = '<?php echo esc_js(__('Copy', 'sv-social-auth')); ?>'; }, 1600); };
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(input.value).then(done, function(){ input.select(); document.execCommand('copy'); done(); });
                        } else {
                            input.select(); document.execCommand('copy'); done();
                        }
                    });
                });
            })();
            </script>
        </div>
        <?php
    }

    private static function renderLogTable(): void
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin-owned log table.
        $rows = $wpdb->get_results("SELECT * FROM " . self::table() . " ORDER BY id DESC LIMIT 20");
        if (!$rows) {
            echo '<p>' . esc_html__('No activity yet.', 'sv-social-auth') . '</p>';
            return;
        }
        ?>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th><?php esc_html_e('Time', 'sv-social-auth'); ?></th>
                    <th><?php esc_html_e('Event', 'sv-social-auth'); ?></th>
                    <th><?php esc_html_e('Provider', 'sv-social-auth'); ?></th>
                    <th><?php esc_html_e('User', 'sv-social-auth'); ?></th>
                    <th><?php esc_html_e('IP', 'sv-social-auth'); ?></th>
                    <th><?php esc_html_e('Detail', 'sv-social-auth'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row) : ?>
                    <tr>
                        <td><?php echo esc_html((string) $row->created_at); ?></td>
                        <td><code><?php echo esc_html((string) $row->event); ?></code></td>
                        <td><?php echo esc_html((string) $row->provider); ?></td>
                        <td><?php echo $row->user_id ? esc_html((string) (get_user_by('id', (int) $row->user_id)->user_login ?? ('#' . (int) $row->user_id))) : '—'; ?></td>
                        <td><?php echo esc_html((string) $row->ip); ?></td>
                        <td><?php echo esc_html((string) $row->detail); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }
}

register_activation_hook(__FILE__, [Plugin::class, 'activate']);
register_deactivation_hook(__FILE__, [Plugin::class, 'deactivate']);
Plugin::init();
