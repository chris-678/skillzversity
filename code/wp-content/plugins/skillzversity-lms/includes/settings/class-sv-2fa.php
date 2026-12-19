<?php
/**
 * Skillzversity LMS — two-factor authentication (email codes).
 *
 * When twofa_enable is on, users with manage_options or instructor caps
 * must enter a 6-digit email code after their password. Codes are stored
 * hashed (10-minute expiry, 5 attempts). A verified device is trusted
 * for 12 hours via a signed cookie + user meta.
 *
 * Flow: the `authenticate` filter (priority 30, after core password
 * auth) sends the code, sets a signed pending cookie + transient, and
 * returns WP_Error('sv_2fa_required') with a link to the verify screen
 * at wp-login.php?action=sv_2fa. The verify screen checks the code,
 * then sets the auth cookie and redirects.
 *
 * The 'authenticator' method currently falls back to email codes (the
 * settings UI labels it "coming soon"); an admin notice says so.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_2FA {

	const CODE_TTL     = 600;   // 10 minutes
	const MAX_ATTEMPTS = 5;
	const TRUST_TTL    = 43200; // 12 hours

	public static function register() {
		// Defer the settings read to init: SV_Settings::all() builds
		// the translated field schema, and doing that on
		// plugins_loaded triggers WP 6.7+ early-textdomain notices
		// (IU-11). Authentication runs after init, so behaviour is
		// unchanged.
		add_action( 'init', array( __CLASS__, 'register_hooks' ) );
	}

	public static function register_hooks() {
		if ( ! self::enabled() ) {
			return;
		}
		add_filter( 'authenticate', array( __CLASS__, 'authenticate' ), 30, 3 );
		add_action( 'login_form_sv_2fa', array( __CLASS__, 'verify_screen' ) );
		add_action( 'admin_notices', array( __CLASS__, 'method_notice' ) );
	}

	public static function enabled() {
		return class_exists( 'SV_Settings' ) && SV_Settings::bool( 'twofa_enable', false );
	}

	public static function method() {
		$method = class_exists( 'SV_Settings' ) ? (string) SV_Settings::get( 'twofa_method', 'email' ) : 'email';
		// Authenticator apps are not built yet: email codes are used.
		return 'authenticator' === $method ? 'email' : $method;
	}

	public static function applies_to( $user ) {
		if ( ! $user || ! isset( $user->ID ) || is_wp_error( $user ) ) {
			return false;
		}
		return user_can( $user, 'manage_options' ) || user_can( $user, 'sv_manage_courses' ) || in_array( 'sv_instructor', (array) $user->roles, true );
	}

	public static function method_notice() {
		if ( class_exists( 'SV_Settings' ) && 'authenticator' === (string) SV_Settings::get( 'twofa_method', 'email' ) && current_user_can( 'manage_options' ) ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'Two-factor authentication: authenticator-app codes are coming soon, so email codes are being used for now.', 'skillzversity-lms' ) . '</p></div>';
		}
	}

	// ---------------------------------------------------------------------
	// Code lifecycle (public for tests + reuse)
	// ---------------------------------------------------------------------

	/** Generate + store a hashed code for a user. Returns the plain code. */
	public static function generate_code( $user_id ) {
		$code = str_pad( (string) wp_rand( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		update_user_meta( (int) $user_id, 'sv_2fa_code_hash', wp_hash_password( $code ) );
		update_user_meta( (int) $user_id, 'sv_2fa_expires', time() + self::CODE_TTL );
		update_user_meta( (int) $user_id, 'sv_2fa_attempts', 0 );
		return $code;
	}

	/**
	 * Verify a submitted code: checks expiry + attempt cap, counts failed
	 * attempts, clears the code on success.
	 * @return true|WP_Error
	 */
	public static function verify_code( $user_id, $code ) {
		$user_id = (int) $user_id;
		$hash = (string) get_user_meta( $user_id, 'sv_2fa_code_hash', true );
		$expires = (int) get_user_meta( $user_id, 'sv_2fa_expires', true );
		$attempts = (int) get_user_meta( $user_id, 'sv_2fa_attempts', true );
		if ( '' === $hash || ! $expires ) {
			return new WP_Error( 'sv_2fa_no_code', __( 'No verification code is pending. Please sign in again.', 'skillzversity-lms' ) );
		}
		if ( time() > $expires ) {
			self::clear_code( $user_id );
			return new WP_Error( 'sv_2fa_expired', __( 'That code has expired. Please sign in again to get a new one.', 'skillzversity-lms' ) );
		}
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			self::clear_code( $user_id );
			return new WP_Error( 'sv_2fa_locked', __( 'Too many incorrect codes. Please sign in again to get a new one.', 'skillzversity-lms' ) );
		}
		$code = preg_replace( '/\D/', '', (string) $code );
		if ( ! wp_check_password( $code, $hash, $user_id ) ) {
			update_user_meta( $user_id, 'sv_2fa_attempts', $attempts + 1 );
			$left = self::MAX_ATTEMPTS - ( $attempts + 1 );
			return new WP_Error( 'sv_2fa_invalid', $left > 0
				? sprintf( __( 'Incorrect code. %d attempt(s) left.', 'skillzversity-lms' ), $left )
				: __( 'Incorrect code. Please sign in again to get a new one.', 'skillzversity-lms' ) );
		}
		self::clear_code( $user_id );
		return true;
	}

	public static function clear_code( $user_id ) {
		delete_user_meta( (int) $user_id, 'sv_2fa_code_hash' );
		delete_user_meta( (int) $user_id, 'sv_2fa_expires' );
		delete_user_meta( (int) $user_id, 'sv_2fa_attempts' );
	}

	public static function send_code( $user ) {
		$code = self::generate_code( $user->ID );
		wp_mail(
			$user->user_email,
			sprintf( __( 'Your %s verification code', 'skillzversity-lms' ), get_bloginfo( 'name' ) ),
			sprintf(
				/* translators: 1: display name, 2: code, 3: minutes */
				__( "Hi %1\$s,\n\nYour verification code is: %2\$s\n\nIt expires in %3\$d minutes. If you did not try to sign in, change your password right away.\n\n— Skillzversity", 'skillzversity-lms' ),
				$user->display_name,
				$code,
				(int) ( self::CODE_TTL / 60 )
			)
		);
		return $code;
	}

	// ---------------------------------------------------------------------
	// Trusted device
	// ---------------------------------------------------------------------

	private static function device_token_hash( $token ) {
		return hash_hmac( 'sha256', (string) $token, wp_salt( 'auth' ) );
	}

	public static function device_trusted( $user_id ) {
		$until = (int) get_user_meta( (int) $user_id, 'sv_2fa_until', true );
		if ( ! $until || time() > $until ) {
			return false;
		}
		$cookie = isset( $_COOKIE['sv_2fa_device'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['sv_2fa_device'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- hashed before compare.
		if ( '' === $cookie ) {
			return false;
		}
		$stored = (string) get_user_meta( (int) $user_id, 'sv_2fa_device_hash', true );
		return '' !== $stored && hash_equals( $stored, self::device_token_hash( $cookie ) );
	}

	private static function trust_device( $user_id ) {
		$token = wp_generate_password( 32, false, false );
		update_user_meta( (int) $user_id, 'sv_2fa_until', time() + self::TRUST_TTL );
		update_user_meta( (int) $user_id, 'sv_2fa_device_hash', self::device_token_hash( $token ) );
		setcookie( 'sv_2fa_device', $token, array(
			'expires'  => time() + self::TRUST_TTL,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		) );
	}

	// ---------------------------------------------------------------------
	// Pending-login handshake
	// ---------------------------------------------------------------------

	private static function start_pending( $user, $remember, $redirect_to ) {
		$token = wp_generate_password( 32, false, false );
		$key = 'sv_2fa_pending_' . hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
		set_transient( $key, array(
			'user_id'     => (int) $user->ID,
			'remember'    => (bool) $remember,
			'redirect_to' => (string) $redirect_to,
		), self::CODE_TTL );
		$cookie_value = (int) $user->ID . '.' . $token . '.' . hash_hmac( 'sha256', (int) $user->ID . '.' . $token, wp_salt( 'auth' ) );
		setcookie( 'sv_2fa_pending', $cookie_value, array(
			'expires'  => time() + self::CODE_TTL,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		) );
	}

	private static function pending_user() {
		$cookie = isset( $_COOKIE['sv_2fa_pending'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['sv_2fa_pending'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- signature verified below.
		$parts = explode( '.', $cookie );
		if ( 3 !== count( $parts ) ) {
			return null;
		}
		list( $user_id, $token, $sig ) = $parts;
		$user_id = (int) $user_id;
		if ( ! $user_id || ! hash_equals( hash_hmac( 'sha256', $user_id . '.' . $token, wp_salt( 'auth' ) ), $sig ) ) {
			return null;
		}
		$key = 'sv_2fa_pending_' . hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
		$data = get_transient( $key );
		if ( ! is_array( $data ) || (int) ( $data['user_id'] ?? 0 ) !== $user_id ) {
			return null;
		}
		$data['transient_key'] = $key;
		return $data;
	}

	private static function clear_pending( $key ) {
		delete_transient( $key );
		setcookie( 'sv_2fa_pending', '', array(
			'expires'  => time() - HOUR_IN_SECONDS,
			'path'     => COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => COOKIE_DOMAIN,
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		) );
	}

	// ---------------------------------------------------------------------
	// Authenticate interception + verify screen
	// ---------------------------------------------------------------------

	public static function authenticate( $user, $username, $password ) {
		if ( ! $user || is_wp_error( $user ) || ! self::applies_to( $user ) ) {
			return $user;
		}
		if ( self::device_trusted( $user->ID ) ) {
			return $user;
		}
		self::send_code( $user );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- core login nonce verified before authenticate.
		$remember = ! empty( $_POST['rememberme'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$redirect_to = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		self::start_pending( $user, $remember, $redirect_to );
		$verify_url = add_query_arg( 'action', 'sv_2fa', wp_login_url() );
		return new WP_Error(
			'sv_2fa_required',
			sprintf(
				/* translators: %s: verification URL */
				__( 'We emailed you a 6-digit verification code. <a href="%s">Enter it to finish signing in</a>.', 'skillzversity-lms' ),
				esc_url( $verify_url )
			)
		);
	}

	public static function verify_screen() {
		$pending = self::pending_user();
		$error = '';

		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_2fa_verify' ) ) {
				$error = __( 'Security check failed. Please sign in again.', 'skillzversity-lms' );
			} elseif ( ! $pending ) {
				$error = __( 'Your verification session expired. Please sign in again.', 'skillzversity-lms' );
			} else {
				$user_id = (int) $pending['user_id'];
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked above.
				$code = isset( $_POST['sv_2fa_code'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_2fa_code'] ) ) : '';
				$result = self::verify_code( $user_id, $code );
				if ( is_wp_error( $result ) ) {
					$error = $result->get_error_message();
					if ( in_array( $result->get_error_code(), array( 'sv_2fa_expired', 'sv_2fa_locked', 'sv_2fa_no_code' ), true ) ) {
						self::clear_pending( $pending['transient_key'] );
						$pending = null;
					}
				} else {
					$user = get_userdata( $user_id );
					self::clear_pending( $pending['transient_key'] );
					if ( ! $user ) {
						$error = __( 'Account not found. Please sign in again.', 'skillzversity-lms' );
					} elseif ( class_exists( 'SV_Settings_Enforcement' ) && SV_Settings_Enforcement::password_expired( $user_id ) ) {
						wp_safe_redirect( add_query_arg( 'sv_notice', 'password_expired', wp_lostpassword_url() ) );
						exit;
					} else {
						self::trust_device( $user_id );
						wp_set_auth_cookie( $user_id, ! empty( $pending['remember'] ) );
						/** Fires after a successful 2FA sign-in (mirrors core wp_login). */
						do_action( 'wp_login', $user->user_login, $user );
						$redirect_to = ! empty( $pending['redirect_to'] ) ? $pending['redirect_to'] : '';
						$redirect_to = apply_filters( 'login_redirect', $redirect_to, $redirect_to, $user );
						if ( ! $redirect_to ) {
							$redirect_to = user_can( $user, 'manage_options' ) ? admin_url() : home_url( '/dashboard/' );
						}
						wp_safe_redirect( $redirect_to );
						exit;
					}
				}
			}
		}

		login_header(
			__( 'Two-factor verification', 'skillzversity-lms' ),
			'<p class="message">' . esc_html__( 'Enter the 6-digit code we emailed you. It expires in 10 minutes.', 'skillzversity-lms' ) . '</p>',
			$error ? new WP_Error( 'sv_2fa', $error ) : null
		);
		if ( ! $pending ) {
			echo '<p>' . esc_html__( 'No verification is pending.', 'skillzversity-lms' ) . ' <a href="' . esc_url( wp_login_url() ) . '">' . esc_html__( 'Sign in again', 'skillzversity-lms' ) . '</a></p>';
		} else {
			$user = get_userdata( (int) $pending['user_id'] );
			?>
			<form name="sv2faform" id="sv2faform" action="<?php echo esc_url( add_query_arg( 'action', 'sv_2fa', wp_login_url() ) ); ?>" method="post">
				<?php wp_nonce_field( 'sv_2fa_verify' ); ?>
				<p>
					<label for="sv_2fa_code"><?php esc_html_e( 'Verification code', 'skillzversity-lms' ); ?><br>
					<input type="text" name="sv_2fa_code" id="sv_2fa_code" class="input" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus></label>
				</p>
				<?php if ( $user ) : ?>
					<p class="description"><?php echo esc_html( sprintf( __( 'Code sent to %s', 'skillzversity-lms' ), $user->user_email ) ); ?></p>
				<?php endif; ?>
				<p class="submit"><input type="submit" name="wp-submit" id="wp-submit" class="button button-primary button-large" value="<?php esc_attr_e( 'Verify and sign in', 'skillzversity-lms' ); ?>"></p>
			</form>
			<?php
		}
		login_footer();
		exit;
	}
}
