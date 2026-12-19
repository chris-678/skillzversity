<?php
/**
 * Front-end email registration: a first-class "create account" path
 * beside social sign-in.
 *
 * Social sign-up (sv-social-auth) stays exactly as it was; this module
 * gives visitors who prefer email a basic form (name, email, password)
 * that creates a student account, sends the branded welcome email and
 * lands the new learner on the dashboard, logged in.
 *
 * Security posture mirrors the rest of the stack: nonce + honeypot +
 * signed time-trap + per-IP rate limit on the form, the Settings
 * password policy enforced server-side, sv-guard lockouts untouched,
 * and the Settings "Enable Student Registration" toggle remains the
 * single switch that opens or closes this path (closed state renders
 * a graceful notice, never a dead form).
 *
 * @package Skillzversity_LMS
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Registration {

	const NONCE_ACTION   = 'sv_register';
	const RATE_LIMIT     = 10;              // Attempts per window, per IP.
	const RATE_WINDOW    = 15 * MINUTE_IN_SECONDS;
	const ERROR_TTL      = 5 * MINUTE_IN_SECONDS;
	const MIN_FILL_TIME  = 3;               // Seconds; faster = bot.

	private static $registered = false;

	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_shortcode( 'sv_register_form', array( __CLASS__, 'shortcode' ) );
		add_action( 'admin_post_nopriv_sv_register', array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_sv_register', array( __CLASS__, 'handle' ) );
		add_action( 'login_init', array( __CLASS__, 'maybe_redirect_core_register' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_assets' ) );
		// "Create an account" links keep the return destination (e.g. a
		// course purchase) through registration + verification.
		add_filter( 'register_url', array( __CLASS__, 'preserve_redirect_in_register_url' ) );
	}

	/** Append the current redirect_to to registration URLs. */
	public static function preserve_redirect_in_register_url( $url ) {
		$redirect_to = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		$redirect_to = $redirect_to ? wp_validate_redirect( $redirect_to, '' ) : '';
		return $redirect_to ? add_query_arg( 'redirect_to', $redirect_to, $url ) : $url;
	}

	// ---------------------------------------------------------------------
	// State helpers
	// ---------------------------------------------------------------------

	/** Is email registration open? Settings toggle is the source of truth. */
	public static function is_open() {
		if ( class_exists( 'SV_Settings' ) ) {
			return SV_Settings::bool( 'student_registration', true );
		}
		return (bool) get_option( 'users_can_register', 0 );
	}

	/** Permalink of the configured registration page (fallback /register/). */
	public static function page_url() {
		if ( class_exists( 'SV_Settings' ) ) {
			$page_id = (int) SV_Settings::get( 'registration_page', 0 );
			if ( $page_id ) {
				$link = get_permalink( $page_id );
				if ( $link ) {
					return $link;
				}
			}
		}
		$page = get_page_by_path( 'register' );
		return $page ? get_permalink( $page ) : home_url( '/register/' );
	}

	/** Where a brand-new learner lands. */
	public static function dashboard_url() {
		if ( class_exists( 'SV_Settings' ) ) {
			$setting = trim( (string) SV_Settings::get( 'redirect_after_login', '' ) );
			if ( '' !== $setting ) {
				return 0 === strpos( $setting, 'http' ) ? esc_url_raw( $setting ) : home_url( '/' . ltrim( $setting, '/' ) );
			}
			$page_id = (int) SV_Settings::get( 'dashboard_page', 0 );
			if ( $page_id ) {
				$link = get_permalink( $page_id );
				if ( $link ) {
					return $link;
				}
			}
		}
		return home_url( '/dashboard/' );
	}

	/** Instructor application destination (existing flow). */
	public static function teach_url() {
		$url = apply_filters( 'sv_become_instructor_url', home_url( '/teach/' ) );
		return $url ? $url : home_url( '/teach/' );
	}

	/** Instructor applications open? (Marketplace + instructor toggle.) */
	public static function teach_open() {
		if ( class_exists( 'SV_Settings_Enforcement' ) && method_exists( 'SV_Settings_Enforcement', 'applications_open' ) ) {
			return SV_Settings_Enforcement::applications_open();
		}
		return false;
	}

	// ---------------------------------------------------------------------
	// Assets (register page only — speed gate)
	// ---------------------------------------------------------------------

	public static function maybe_assets() {
		if ( is_admin() ) {
			return;
		}
		$needed = false;
		if ( class_exists( 'SV_Settings' ) ) {
			$page_id = (int) SV_Settings::get( 'registration_page', 0 );
			if ( $page_id && is_page( $page_id ) ) {
				$needed = true;
			}
		}
		if ( ! $needed ) {
			$obj = get_queried_object();
			if ( $obj instanceof WP_Post && has_shortcode( (string) $obj->post_content, 'sv_register_form' ) ) {
				$needed = true;
			}
		}
		if ( ! $needed ) {
			return;
		}
		$css = SV_LMS_DIR . 'assets/css/sv-register.css';
		$js  = SV_LMS_DIR . 'assets/js/sv-register.js';
		wp_enqueue_style( 'sv-register', SV_LMS_URL . 'assets/css/sv-register.css', array(), file_exists( $css ) ? (string) filemtime( $css ) : SV_LMS_VERSION );
		wp_enqueue_script( 'sv-register', SV_LMS_URL . 'assets/js/sv-register.js', array(), file_exists( $js ) ? (string) filemtime( $js ) : SV_LMS_VERSION, true );
	}

	// ---------------------------------------------------------------------
	// Core wp-login.php?action=register -> branded /register/ page
	// ---------------------------------------------------------------------

	public static function maybe_redirect_core_register() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( 'register' !== $action ) {
			return;
		}
		$target = self::page_url();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- passthrough, validated below.
		$redirect_to = isset( $_REQUEST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_REQUEST['redirect_to'] ) ) : '';
		if ( $redirect_to ) {
			$target = add_query_arg( 'redirect_to', $redirect_to, $target );
		}
		wp_safe_redirect( $target );
		exit;
	}

	// ---------------------------------------------------------------------
	// Shortcode: [sv_register_form]
	// ---------------------------------------------------------------------

	public static function shortcode( $atts = array() ) {
		// Email-verification state screens (check inbox / resend / …).
		if ( class_exists( 'SV_Email_Verification' ) ) {
			$state_html = SV_Email_Verification::render_state();
			if ( '' !== $state_html ) {
				return $state_html;
			}
		}

		// Signed-in visitors get the same friendly state as /login/.
		if ( is_user_logged_in() ) {
			$user = wp_get_current_user();
			ob_start();
			?>
			<h1><?php esc_html_e( 'You are signed in', 'skillzversity-lms' ); ?></h1>
			<p class="auth-sub">
				<?php
				printf(
					/* translators: %s: user display name. */
					esc_html__( 'Welcome, %s. Your courses are ready when you are.', 'skillzversity-lms' ),
					esc_html( $user->display_name )
				);
				?>
			</p>
			<p style="display:grid;gap:.6rem">
				<a class="btn btn-accent btn-lg btn-block" href="<?php echo esc_url( self::dashboard_url() ); ?>"><?php esc_html_e( 'Go to my dashboard', 'skillzversity-lms' ); ?></a>
				<a class="btn btn-ghost btn-block" href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Log out', 'skillzversity-lms' ); ?></a>
			</p>
			<?php
			return ob_get_clean();
		}

		// Closed state: graceful notice, no dead form.
		if ( ! self::is_open() ) {
			ob_start();
			?>
			<h1><?php esc_html_e( 'Create your free account', 'skillzversity-lms' ); ?></h1>
			<p class="auth-sub"><?php esc_html_e( 'Student registration is currently closed. If you already have an account, log in below.', 'skillzversity-lms' ); ?></p>
			<p style="display:grid;gap:.6rem">
				<a class="btn btn-accent btn-lg btn-block" href="<?php echo esc_url( wp_login_url( self::dashboard_url() ) ); ?>"><?php esc_html_e( 'Log in', 'skillzversity-lms' ); ?></a>
				<a class="btn btn-ghost btn-block" href="<?php echo esc_url( home_url( '/courses/' ) ); ?>"><?php esc_html_e( 'Browse courses', 'skillzversity-lms' ); ?></a>
			</p>
			<?php
			return ob_get_clean();
		}

		// Errors + preserved input from a failed submit (one-shot transient).
		$errors = array();
		$old    = array( 'first_name' => '', 'last_name' => '', 'email' => '', 'intent' => 'learn' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- opaque token lookup only.
		// J1-6 (QA 2026-12-18): sanitize_key() lowercases, which broke
		// mixed-case tokens and silently dropped the stored errors.
		$token = isset( $_GET['sv_reg'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['sv_reg'] ) ) ) : '';
		if ( $token ) {
			$saved = get_transient( 'sv_reg_err_' . $token );
			if ( is_array( $saved ) ) {
				delete_transient( 'sv_reg_err_' . $token );
				$errors = isset( $saved['errors'] ) && is_array( $saved['errors'] ) ? $saved['errors'] : array();
				$old    = array_merge( $old, isset( $saved['old'] ) && is_array( $saved['old'] ) ? $saved['old'] : array() );
			}
		}
		// Preselect "Teach" when arriving from an Apply-to-teach link.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only preselect.
		if ( isset( $_GET['intent'] ) && 'teach' === sanitize_key( wp_unslash( $_GET['intent'] ) ) && self::teach_open() ) {
			$old['intent'] = 'teach';
		}

		$min_len = class_exists( 'SV_Settings' ) ? max( 1, (int) SV_Settings::get( 'password_min_length', 8 ) ) : 8;
		$ts      = time();
		$ts_sig  = hash_hmac( 'sha256', (string) $ts, wp_salt() );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- passthrough, validated on submit.
		$redirect_to = isset( $_GET['redirect_to'] ) ? esc_url_raw( wp_unslash( $_GET['redirect_to'] ) ) : '';

		$terms_page   = get_page_by_path( 'terms-and-conditions' );
		$privacy_page = get_page_by_path( 'privacy-policy-2' );
		if ( ! $privacy_page ) {
			$privacy_page = get_page_by_path( 'privacy-policy' );
		}

		ob_start();
		?>
		<h1><?php esc_html_e( 'Create your free account', 'skillzversity-lms' ); ?></h1>
		<p class="auth-sub"><?php esc_html_e( 'Join Skillzversity and start learning in minutes — with your email, no social account needed.', 'skillzversity-lms' ); ?></p>

		<?php if ( ! empty( $errors['general'] ) ) : ?>
			<p class="sv-alert error" role="alert"><?php echo esc_html( $errors['general'] ); ?></p>
		<?php endif; ?>
		<?php if ( ! empty( $errors['email_taken'] ) ) : ?>
			<p class="sv-alert error" role="alert">
				<?php esc_html_e( 'An account with this email already exists.', 'skillzversity-lms' ); ?>
				<a href="<?php echo esc_url( wp_login_url( self::dashboard_url() ) ); ?>"><?php esc_html_e( 'Log in', 'skillzversity-lms' ); ?></a>
				<?php esc_html_e( 'or', 'skillzversity-lms' ); ?>
				<a href="<?php echo esc_url( wp_lostpassword_url() ); ?>"><?php esc_html_e( 'reset your password', 'skillzversity-lms' ); ?></a>.
			</p>
		<?php endif; ?>

		<form class="sv-register-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" novalidate>
			<input type="hidden" name="action" value="sv_register">
			<?php wp_nonce_field( self::NONCE_ACTION ); ?>
			<input type="hidden" name="sv_reg_ts" value="<?php echo esc_attr( $ts . '.' . $ts_sig ); ?>">
			<?php if ( $redirect_to ) : ?>
				<input type="hidden" name="redirect_to" value="<?php echo esc_attr( $redirect_to ); ?>">
			<?php endif; ?>
			<div class="sv-reg-hp" aria-hidden="true">
				<label><?php esc_html_e( 'Leave this field empty', 'skillzversity-lms' ); ?>
					<input type="text" name="sv_reg_hp" tabindex="-1" autocomplete="off" value="">
				</label>
			</div>

			<div class="sv-reg-names">
				<p class="sv-reg-field">
					<label for="sv-reg-first"><?php esc_html_e( 'First name', 'skillzversity-lms' ); ?></label>
					<input type="text" id="sv-reg-first" name="first_name" autocomplete="given-name" required maxlength="60" value="<?php echo esc_attr( $old['first_name'] ); ?>"<?php echo ! empty( $errors['first_name'] ) ? ' aria-invalid="true" aria-describedby="sv-reg-first-err"' : ''; ?>>
					<?php if ( ! empty( $errors['first_name'] ) ) : ?><span class="sv-reg-error" id="sv-reg-first-err"><?php echo esc_html( $errors['first_name'] ); ?></span><?php endif; ?>
				</p>
				<p class="sv-reg-field">
					<label for="sv-reg-last"><?php esc_html_e( 'Last name', 'skillzversity-lms' ); ?></label>
					<input type="text" id="sv-reg-last" name="last_name" autocomplete="family-name" maxlength="60" value="<?php echo esc_attr( $old['last_name'] ); ?>">
				</p>
			</div>

			<p class="sv-reg-field">
				<label for="sv-reg-email"><?php esc_html_e( 'Email address', 'skillzversity-lms' ); ?></label>
				<input type="email" id="sv-reg-email" name="email" autocomplete="email" required maxlength="100" value="<?php echo esc_attr( $old['email'] ); ?>"<?php echo ( ! empty( $errors['email'] ) || ! empty( $errors['email_taken'] ) ) ? ' aria-invalid="true" aria-describedby="sv-reg-email-err"' : ''; ?>>
				<?php if ( ! empty( $errors['email'] ) ) : ?><span class="sv-reg-error" id="sv-reg-email-err"><?php echo esc_html( $errors['email'] ); ?></span><?php endif; ?>
			</p>

			<p class="sv-reg-field">
				<label for="sv-reg-pass"><?php esc_html_e( 'Password', 'skillzversity-lms' ); ?></label>
				<span class="sv-reg-passwrap">
					<input type="password" id="sv-reg-pass" name="password" autocomplete="new-password" required minlength="<?php echo esc_attr( $min_len ); ?>"<?php echo ! empty( $errors['password'] ) ? ' aria-invalid="true" aria-describedby="sv-reg-pass-err"' : ' aria-describedby="sv-reg-pass-hint"'; ?>>
					<button type="button" class="sv-reg-toggle" data-sv-toggle-pass="sv-reg-pass" aria-label="<?php esc_attr_e( 'Show password', 'skillzversity-lms' ); ?>" aria-pressed="false">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
					</button>
				</span>
				<?php if ( ! empty( $errors['password'] ) ) : ?>
					<span class="sv-reg-error" id="sv-reg-pass-err"><?php echo esc_html( $errors['password'] ); ?></span>
				<?php else : ?>
					<span class="sv-reg-hint" id="sv-reg-pass-hint">
						<?php
						printf(
							/* translators: %d: minimum password length. */
							esc_html__( 'At least %d characters. A short phrase you can remember works well.', 'skillzversity-lms' ),
							(int) $min_len
						);
						?>
					</span>
				<?php endif; ?>
			</p>

			<p class="sv-reg-field">
				<label for="sv-reg-pass2"><?php esc_html_e( 'Confirm password', 'skillzversity-lms' ); ?></label>
				<span class="sv-reg-passwrap">
					<input type="password" id="sv-reg-pass2" name="password_confirm" autocomplete="new-password" required<?php echo ! empty( $errors['password_confirm'] ) ? ' aria-invalid="true" aria-describedby="sv-reg-pass2-err"' : ''; ?>>
					<button type="button" class="sv-reg-toggle" data-sv-toggle-pass="sv-reg-pass2" aria-label="<?php esc_attr_e( 'Show password', 'skillzversity-lms' ); ?>" aria-pressed="false">
						<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
					</button>
				</span>
				<?php if ( ! empty( $errors['password_confirm'] ) ) : ?><span class="sv-reg-error" id="sv-reg-pass2-err"><?php echo esc_html( $errors['password_confirm'] ); ?></span><?php endif; ?>
			</p>

			<?php if ( self::teach_open() ) : ?>
				<fieldset class="sv-reg-intent">
					<legend><?php esc_html_e( 'I want to…', 'skillzversity-lms' ); ?></legend>
					<div class="sv-reg-pills" role="radiogroup" aria-label="<?php esc_attr_e( 'I want to', 'skillzversity-lms' ); ?>">
						<label class="sv-reg-pill">
							<input type="radio" name="intent" value="learn" <?php checked( $old['intent'], 'learn' ); ?>>
							<span><?php esc_html_e( 'Learn', 'skillzversity-lms' ); ?></span>
						</label>
						<label class="sv-reg-pill">
							<input type="radio" name="intent" value="teach" <?php checked( $old['intent'], 'teach' ); ?>>
							<span><?php esc_html_e( 'Teach', 'skillzversity-lms' ); ?></span>
						</label>
					</div>
					<p class="sv-reg-hint"><?php esc_html_e( 'Choosing Teach takes you to the instructor application right after sign-up.', 'skillzversity-lms' ); ?></p>
				</fieldset>
			<?php endif; ?>

			<p class="sv-reg-submit">
				<button type="submit" class="btn btn-accent btn-lg btn-block"><?php esc_html_e( 'Create my account', 'skillzversity-lms' ); ?></button>
			</p>

			<?php if ( $terms_page || $privacy_page ) : ?>
				<p class="sv-reg-terms">
					<?php esc_html_e( 'By creating an account you agree to our', 'skillzversity-lms' ); ?>
					<?php if ( $terms_page ) : ?><a href="<?php echo esc_url( get_permalink( $terms_page ) ); ?>"><?php esc_html_e( 'Terms', 'skillzversity-lms' ); ?></a><?php endif; ?>
					<?php if ( $terms_page && $privacy_page ) : ?><?php esc_html_e( 'and', 'skillzversity-lms' ); ?><?php endif; ?>
					<?php if ( $privacy_page ) : ?><a href="<?php echo esc_url( get_permalink( $privacy_page ) ); ?>"><?php esc_html_e( 'Privacy Policy', 'skillzversity-lms' ); ?></a><?php endif; ?>.
				</p>
			<?php endif; ?>
		</form>

		<?php if ( shortcode_exists( 'sv_social_buttons' ) ) : ?>
			<div class="sv-reg-social">
				<?php echo do_shortcode( '[sv_social_buttons context="register"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode output is escaped internally. ?>
			</div>
		<?php endif; ?>

		<div class="auth-links sv-reg-loginlink">
			<span>
				<?php esc_html_e( 'Already have an account?', 'skillzversity-lms' ); ?>
				<a href="<?php echo esc_url( wp_login_url( self::dashboard_url() ) ); ?>"><strong><?php esc_html_e( 'Log in', 'skillzversity-lms' ); ?></strong></a>
			</span>
		</div>
		<?php
		return ob_get_clean();
	}

	// ---------------------------------------------------------------------
	// Submit handler
	// ---------------------------------------------------------------------

	public static function handle() {
		$back = self::page_url();

		if ( is_user_logged_in() ) {
			wp_safe_redirect( self::dashboard_url() );
			exit;
		}

		// Rate limit first (counts every attempt, including junk).
		if ( ! self::rate_limit_ok() ) {
			self::fail( $back, array( 'general' => __( 'Too many sign-up attempts from this connection. Please wait a few minutes and try again.', 'skillzversity-lms' ) ), array() );
		}

		// Nonce.
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::NONCE_ACTION ) ) {
			self::fail( $back, array( 'general' => __( 'That form expired. Please try again.', 'skillzversity-lms' ) ), array() );
		}

		// Honeypot + signed time-trap (bots get a bland retry message).
		$hp = isset( $_POST['sv_reg_hp'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_reg_hp'] ) ) : '';
		if ( '' !== $hp || ! self::time_trap_ok() ) {
			self::fail( $back, array( 'general' => __( 'Something looked automated about that attempt. Please take a moment and try again.', 'skillzversity-lms' ) ), array() );
		}

		// Registration must still be open.
		if ( ! self::is_open() ) {
			self::fail( $back, array( 'general' => __( 'Student registration is currently closed.', 'skillzversity-lms' ) ), array() );
		}

		$first   = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
		$last    = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '';
		$email   = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$pass    = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- passwords are hashed, never stored raw; policy-checked below.
		$pass2   = isset( $_POST['password_confirm'] ) ? (string) wp_unslash( $_POST['password_confirm'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$intent  = isset( $_POST['intent'] ) ? sanitize_key( wp_unslash( $_POST['intent'] ) ) : 'learn';
		if ( 'teach' !== $intent || ! self::teach_open() ) {
			$intent = 'learn';
		}
		$old = array( 'first_name' => $first, 'last_name' => $last, 'email' => $email, 'intent' => $intent );

		$errors = array();
		if ( '' === $first ) {
			$errors['first_name'] = __( 'Please tell us your first name.', 'skillzversity-lms' );
		}
		if ( ! is_email( $email ) ) {
			$errors['email'] = __( 'Please enter a valid email address.', 'skillzversity-lms' );
		} elseif ( self::is_disposable_email( $email ) ) {
			$errors['email'] = __( 'Please use a permanent email address — temporary or disposable inboxes cannot receive your course access details.', 'skillzversity-lms' );
		} elseif ( self::looks_like_bot_name( $first, $last ) ) {
			$errors['first_name'] = __( 'Please enter your real name so your certificate is issued correctly.', 'skillzversity-lms' );
		} elseif ( email_exists( $email ) ) {
			$errors['email_taken'] = '1';
		}
		if ( '' === $pass ) {
			$errors['password'] = __( 'Please choose a password.', 'skillzversity-lms' );
		} elseif ( class_exists( 'SV_Settings_Enforcement' ) && method_exists( 'SV_Settings_Enforcement', 'validate_password_policy' ) ) {
			$policy = SV_Settings_Enforcement::validate_password_policy( $pass );
			if ( is_wp_error( $policy ) ) {
				$errors['password'] = $policy->get_error_message();
			}
		}
		if ( '' !== $pass && $pass !== $pass2 ) {
			$errors['password_confirm'] = __( 'Those passwords do not match. Please retype them.', 'skillzversity-lms' );
		}
		if ( $errors ) {
			self::fail( $back, $errors, $old );
		}

		$username = self::unique_username( $email, $first, $last );

		// Let core + plugins (registration gate, password policy, security
		// plugins) have their say, exactly as on the core register form.
		// The policy hook reads $_POST['user_pass']; map our field for it.
		$_POST['user_pass'] = $pass; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$reg_errors = apply_filters( 'registration_errors', new WP_Error(), $username, $email );
		unset( $_POST['user_pass'] );
		if ( is_wp_error( $reg_errors ) && $reg_errors->has_errors() ) {
			$mapped = array();
			foreach ( $reg_errors->get_error_codes() as $code ) {
				$msg = wp_strip_all_tags( $reg_errors->get_error_message( $code ) );
				if ( 'existing_user_email' === $code ) {
					$mapped['email_taken'] = '1';
				} elseif ( 'sv_password_short' === $code || false !== strpos( $code, 'password' ) ) {
					$mapped['password'] = $msg;
				} elseif ( 'sv_registration_closed' === $code ) {
					$mapped['general'] = __( 'Student registration is currently closed.', 'skillzversity-lms' );
				} else {
					$mapped['general'] = $msg;
				}
			}
			self::fail( $back, $mapped, $old );
		}

		$role = (string) get_option( 'default_role', 'subscriber' );
		if ( ! get_role( $role ) ) {
			$role = 'subscriber';
		}
		$display = trim( $first . ' ' . $last );
		$user_id = wp_insert_user(
			array(
				'user_login'   => $username,
				'user_email'   => $email,
				'user_pass'    => $pass,
				'display_name' => '' !== $display ? $display : $username,
				'first_name'   => $first,
				'last_name'    => $last,
				'role'         => $role,
			)
		);
		if ( is_wp_error( $user_id ) ) {
			$code = $user_id->get_error_code();
			if ( 'existing_user_email' === $code ) {
				self::fail( $back, array( 'email_taken' => '1' ), $old );
			}
			self::fail( $back, array( 'general' => __( 'We could not create your account just now. Please try again in a moment.', 'skillzversity-lms' ) ), $old );
		}

		update_user_meta( $user_id, 'sv_registered_via', 'email' );
		if ( 'teach' === $intent ) {
			update_user_meta( $user_id, 'sv_signup_intent', 'teach' );
		}
		do_action( 'sv_registered', (int) $user_id, $intent );

		// Email verification gate: the account stays unverified and
		// the learner lands on "Check your inbox" — no auto-login,
		// no welcome email until the link is clicked. (The
		// user_register hook already sent the verification email.)
		if ( class_exists( 'SV_Email_Verification' ) && SV_Email_Verification::required() ) {
			if ( '' === (string) get_user_meta( (int) $user_id, SV_Email_Verification::META_TOKEN_HASH, true ) ) {
				SV_Email_Verification::start_verification( (int) $user_id );
			}
			// Preserve the post-verification destination (e.g. back to a
			// course purchase) across the inbox round-trip.
			$pending_redirect = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ) : '';
			$pending_redirect = $pending_redirect ? wp_validate_redirect( $pending_redirect, '' ) : '';
			if ( $pending_redirect ) {
				update_user_meta( (int) $user_id, 'sv_pending_redirect', $pending_redirect );
			}
			// Admin heads-up now; the learner's welcome waits for verification.
			wp_new_user_notification( (int) $user_id, null, 'admin' );
			wp_safe_redirect( SV_Email_Verification::check_inbox_url( (int) $user_id ) );
			exit;
		}

		self::send_welcome( (int) $user_id, $first, $intent );

		// Log the new learner straight in (same precedent as social sign-up).
		$user = get_user_by( 'id', $user_id );
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, true );
		if ( $user ) {
			do_action( 'wp_login', $user->user_login, $user );
		}

		if ( 'teach' === $intent ) {
			$target = add_query_arg(
				'sv_p2_notice',
				__( 'Welcome to Skillzversity! Complete your instructor application below.', 'skillzversity-lms' ),
				self::teach_url()
			);
			wp_safe_redirect( $target );
			exit;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$redirect_to = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ) : '';
		$target      = $redirect_to ? wp_validate_redirect( $redirect_to, self::dashboard_url() ) : self::dashboard_url();
		wp_safe_redirect( $target );
		exit;
	}

	/** Redirect back to the form with one-shot inline errors. */
	private static function fail( $back, $errors, $old ) {
		$token = strtolower( wp_generate_password( 12, false ) );
		set_transient( 'sv_reg_err_' . $token, array( 'errors' => $errors, 'old' => $old ), self::ERROR_TTL );
		wp_safe_redirect( add_query_arg( 'sv_reg', $token, $back ) );
		exit;
	}

	/** Branded welcome email (+ core admin notice, as core registration does). */
	public static function send_welcome( $user_id, $first, $intent, $include_admin = true ) {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user ) {
			return;
		}
		$name = '' !== $first ? $first : $user->display_name;
		if ( class_exists( 'SV_P2_Notifications' ) && method_exists( 'SV_P2_Notifications', 'send' ) ) {
			if ( 'teach' === $intent ) {
				$body = '<p style="margin:0 0 14px;">' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $name ) ) . '</p>'
					. '<p style="margin:0 0 14px;">' . esc_html__( 'Your Skillzversity account is ready. The next step is your instructor application — tell us what you teach and share a sample lesson, and our team will review it.', 'skillzversity-lms' ) . '</p>' . '<p style="margin:0;">' . esc_html__( 'We review every application carefully and will email you as soon as there is a decision.', 'skillzversity-lms' ) . '</p>';
				SV_P2_Notifications::send( $user_id, __( 'Welcome to Skillzversity — your route starts here', 'skillzversity-lms' ), __( 'Welcome to Skillzversity', 'skillzversity-lms' ), $body, self::teach_url(), __( 'Complete your instructor application', 'skillzversity-lms' ) );
			} else {
				$body = '<p style="margin:0 0 14px;">' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $name ) ) . '</p>'
					. '<p style="margin:0 0 14px;">' . esc_html__( 'Your Skillzversity account is ready. Your route starts here: real instructors will show you how to put AI and data to work, lesson by lesson.', 'skillzversity-lms' ) . '</p>' . '<p style="margin:0;">' . esc_html__( 'Start with a course, build real projects, and move step by step toward the career you want.', 'skillzversity-lms' ) . '</p>';
				SV_P2_Notifications::send( $user_id, __( 'Welcome to Skillzversity — your route starts here', 'skillzversity-lms' ), __( 'Welcome to Skillzversity', 'skillzversity-lms' ), $body, self::dashboard_url(), __( 'Go to my dashboard', 'skillzversity-lms' ) );
			}
		} else {
			wp_new_user_notification( $user_id, null, 'user' );
		}
		// Admin heads-up, matching core registration behaviour.
		if ( $include_admin ) {
			wp_new_user_notification( $user_id, null, 'admin' );
		}
	}

	// ---------------------------------------------------------------------
	// Anti-abuse helpers
	// ---------------------------------------------------------------------

	/**
	 * Disposable / fake email domains seen in bot sign-ups (incl. the
	 * June 2026 u.com wave). Exact-domain match plus common temp-mail hosts.
	 */
	private static function is_disposable_email( $email ) {
		$domain = strtolower( (string) substr( strrchr( (string) $email, '@' ), 1 ) );
		if ( '' === $domain ) {
			return false;
		}
		$blocked = array(
			'u.com', 'vtext.com', 'mailinator.com', 'yopmail.com', 'guerrillamail.com',
			'10minutemail.com', 'tempmail.com', 'temp-mail.org', 'throwawaymail.com',
			'getnada.com', 'maildrop.cc', 'dispostable.com', 'trashmail.com',
			'fakeinbox.com', 'sharklasers.com', 'mailnesia.com', 'mohmal.com',
			'emailondeck.com', 'burnermail.io', 'inboxkitten.com', 'mytemp.email',
			'gxmail.top', 'timlaris.online', 'warunkpedia.com', 'cti-coord.net',
			's-rminform.com', 'wailo.cloudns.asia',
		);
		if ( in_array( $domain, $blocked, true ) ) {
			return true;
		}
		foreach ( array( 'tempmail', 'guerrillamail', 'mailinator', 'throwaway', 'fakeinbox', 'dispostable' ) as $needle ) {
			if ( false !== strpos( $domain, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Bot display names are long random mixed-case strings with almost no
	 * vowels (e.g. "XfRYBINvdfdkNKYbw"). Real names never look like that.
	 */
	private static function looks_like_bot_name( $first, $last ) {
		foreach ( array( (string) $first, (string) $last ) as $part ) {
			$clean = preg_replace( '/[^A-Za-z]/', '', $part );
			if ( strlen( $clean ) >= 9 ) {
				$vowels = preg_match_all( '/[aeiouAEIOU]/', $clean );
				if ( $vowels <= 2 && preg_match( '/[A-Z]/', $clean ) && preg_match( '/[a-z]/', $clean ) ) {
					return true;
				}
			}
			if ( preg_match( '/(https?:|www\.|\.com|bitcoin|crypto|casino)/i', $part ) ) {
				return true;
			}
		}
		return false;
	}

	private static function rate_limit_ok() {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = 'sv_reg_rl_' . md5( $ip );
		$hits = (int) get_transient( $key );
		if ( $hits >= self::RATE_LIMIT ) {
			return false;
		}
		set_transient( $key, $hits + 1, self::RATE_WINDOW );
		return true;
	}

	private static function time_trap_ok() {
		$raw = isset( $_POST['sv_reg_ts'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_reg_ts'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified before this check in handle().
		$parts = explode( '.', $raw, 2 );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return false;
		}
		$ts  = (int) $parts[0];
		$sig = hash_hmac( 'sha256', (string) $ts, wp_salt() );
		if ( ! hash_equals( $sig, $parts[1] ) ) {
			return false;
		}
		$age = time() - $ts;
		return $age >= self::MIN_FILL_TIME && $age <= DAY_IN_SECONDS;
	}

	private static function unique_username( $email, $first, $last ) {
		$base = sanitize_user( (string) strstr( $email, '@', true ), true );
		if ( '' === $base ) {
			$base = sanitize_user( strtolower( trim( $first . '.' . $last, '.' ) ), true );
		}
		if ( '' === $base ) {
			$base = 'student';
		}
		$username = $base;
		$suffix   = 1;
		while ( username_exists( $username ) ) {
			$suffix++;
			$username = $base . $suffix;
		}
		return $username;
	}
}
