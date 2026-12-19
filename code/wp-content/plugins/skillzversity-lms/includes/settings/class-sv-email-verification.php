<?php
/**
 * Email verification for new sign-ups.
 *
 * Chris's rule: nobody joins Skillzversity with a fake email. When
 * "Require email verification" is on (Settings → Authentication,
 * default ON):
 *
 *  - Email registrations are created UNVERIFIED. A branded email with
 *    a secure, single-use link (random token, stored hashed, 48h
 *    expiry by default) is sent; the flow ends on a "Check your
 *    inbox" screen — no auto-login.
 *  - Login is blocked until the link is clicked, with a friendly
 *    message + resend link. Clicking activates the account, logs the
 *    learner in, sends the welcome email and lands on the dashboard.
 *  - Social sign-ups whose provider verified the email (Google
 *    email_verified claim; Facebook provider email) count as
 *    verified. The social "one last step" typed-email completion
 *    goes through email verification like a normal registration.
 *  - Pre-existing accounts are grandfathered verified (one-time
 *    migration); administrators are always exempt.
 *  - Unverified email-registration accounts older than the purge
 *    window (default 7 days) with no enrollments/orders are deleted
 *    by a daily cron.
 *
 * Turning the setting off restores immediate auto-login behaviour.
 *
 * @package Skillzversity_LMS
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Email_Verification {

	const META_VERIFIED   = 'sv_email_verified';
	const META_VERIFIED_AT = 'sv_email_verified_at';
	const META_TOKEN_HASH = 'sv_verify_token_hash';
	const META_EXPIRES    = 'sv_verify_expires';
	const META_SENT_AT    = 'sv_verify_sent_at';
	const META_RESEND_DAY = 'sv_verify_resend_day';
	const META_RESEND_N   = 'sv_verify_resend_count';

	const RESEND_COOLDOWN = 60;   // Seconds between resends, per account.
	const RESEND_DAILY    = 5;    // Resends per account per day.
	const IP_HOURLY       = 10;   // Resend attempts per IP per hour.
	const CRON_HOOK       = 'sv_purge_unverified_accounts';
	const GRANDFATHER_OPT = 'sv_email_verify_grandfathered';

	private static $registered = false;

	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_action( 'init', array( __CLASS__, 'maybe_grandfather' ), 5 );
		add_action( 'init', array( __CLASS__, 'maybe_schedule_cron' ), 6 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'purge_unverified' ) );

		// New accounts start unverified (social/admin paths adjust below).
		add_action( 'user_register', array( __CLASS__, 'on_user_register' ), 20 );

		// Social outcomes: provider-verified email counts as verified;
		// typed-email completion must verify by email.
		add_action( 'sv_social_registered', array( __CLASS__, 'on_social_registered' ), 10, 2 );
		add_action( 'sv_social_login', array( __CLASS__, 'on_social_login' ), 10, 3 );
		add_action( 'sv_social_linked', array( __CLASS__, 'on_social_linked' ), 10, 2 );

		// Block password login until verified (after core auth at 20,
		// before 2FA at 30 so unverified users never get a 2FA code).
		add_filter( 'authenticate', array( __CLASS__, 'block_unverified_login' ), 25, 3 );

		// Verification link + resend endpoint.
		add_action( 'template_redirect', array( __CLASS__, 'handle_verify_link' ), 1 );
		add_action( 'admin_post_nopriv_sv_resend_verify', array( __CLASS__, 'handle_resend' ) );
		add_action( 'admin_post_sv_resend_verify', array( __CLASS__, 'handle_resend' ) );

		// Any other route that produces a session for an unverified
		// account (social typed-email completion, Woo checkout, …)
		// is caught here: sign out + send to the check-inbox screen.
		add_action( 'init', array( __CLASS__, 'gate_unverified_session' ), 30 );

		// Profile email changes re-verify (core profile.php already
		// confirms via its own link; that completion counts).
		add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 20, 2 );

		// Welcome banner after a successful verification click.
		add_action( 'wp_footer', array( __CLASS__, 'maybe_welcome_banner' ) );
	}

	// ---------------------------------------------------------------------
	// Settings + state helpers
	// ---------------------------------------------------------------------

	public static function required() {
		return class_exists( 'SV_Settings' ) ? SV_Settings::bool( 'require_email_verification', true ) : true;
	}

	public static function expiry_hours() {
		$h = class_exists( 'SV_Settings' ) ? (int) SV_Settings::num( 'verification_expiry_hours', 48 ) : 48;
		return max( 1, $h );
	}

	public static function purge_days() {
		return class_exists( 'SV_Settings' ) ? (int) SV_Settings::num( 'verification_purge_days', 7 ) : 7;
	}

	/** Verified? Admins always; missing meta = grandfathered. */
	public static function is_verified( $user ) {
		if ( ! $user || ! isset( $user->ID ) || is_wp_error( $user ) ) {
			return true;
		}
		if ( user_can( $user, 'manage_options' ) ) {
			return true;
		}
		$meta = get_user_meta( (int) $user->ID, self::META_VERIFIED, true );
		if ( '' === $meta || null === $meta ) {
			return true; // Pre-feature account (grandfather migration also sets this).
		}
		return (bool) $meta;
	}

	public static function mark_verified( $user_id, $source = 'email' ) {
		$user_id = (int) $user_id;
		update_user_meta( $user_id, self::META_VERIFIED, 1 );
		update_user_meta( $user_id, self::META_VERIFIED_AT, time() );
		update_user_meta( $user_id, 'sv_email_verified_via', $source );
		self::clear_token( $user_id );
	}

	public static function mark_unverified( $user_id ) {
		update_user_meta( (int) $user_id, self::META_VERIFIED, 0 );
	}

	private static function clear_token( $user_id ) {
		delete_user_meta( (int) $user_id, self::META_TOKEN_HASH );
		delete_user_meta( (int) $user_id, self::META_EXPIRES );
	}

	// ---------------------------------------------------------------------
	// Grandfather migration (one-time)
	// ---------------------------------------------------------------------

	public static function maybe_grandfather() {
		if ( get_option( self::GRANDFATHER_OPT ) ) {
			return;
		}
		// Mark every existing account verified so nobody is locked out.
		$ids = get_users( array( 'fields' => 'ID', 'number' => -1 ) );
		foreach ( $ids as $id ) {
			if ( '' === get_user_meta( (int) $id, self::META_VERIFIED, true ) ) {
				update_user_meta( (int) $id, self::META_VERIFIED, 1 );
				update_user_meta( (int) $id, self::META_VERIFIED_AT, time() );
				update_user_meta( (int) $id, 'sv_email_verified_via', 'grandfathered' );
			}
		}
		update_option( self::GRANDFATHER_OPT, time() );
	}

	// ---------------------------------------------------------------------
	// Token lifecycle
	// ---------------------------------------------------------------------

	/** Generate a fresh token (invalidates any previous one). Returns raw token. */
	public static function generate_token( $user_id ) {
		$raw = bin2hex( random_bytes( 32 ) );
		update_user_meta( (int) $user_id, self::META_TOKEN_HASH, hash( 'sha256', $raw ) );
		update_user_meta( (int) $user_id, self::META_EXPIRES, time() + self::expiry_hours() * HOUR_IN_SECONDS );
		return $raw;
	}

	public static function verify_url( $user_id, $raw_token ) {
		return add_query_arg(
			array(
				'sv_verify_email' => 1,
				'uid'             => (int) $user_id,
				'token'           => $raw_token,
			),
			home_url( '/' )
		);
	}

	/** Start (or restart) verification: fresh token + branded email. */
	public static function start_verification( $user_id, $count_as_resend = false ) {
		$user = get_user_by( 'id', (int) $user_id );
		if ( ! $user ) {
			return false;
		}
		self::mark_unverified( $user_id );
		$raw = self::generate_token( $user_id );
		update_user_meta( (int) $user_id, self::META_SENT_AT, time() );
		if ( $count_as_resend ) {
			self::bump_resend_count( $user_id );
		}
		self::send_verification_email( $user, $raw );
		return true;
	}

	private static function bump_resend_count( $user_id ) {
		$today = gmdate( 'Y-m-d' );
		$day   = (string) get_user_meta( (int) $user_id, self::META_RESEND_DAY, true );
		$n     = ( $day === $today ) ? (int) get_user_meta( (int) $user_id, self::META_RESEND_N, true ) : 0;
		update_user_meta( (int) $user_id, self::META_RESEND_DAY, $today );
		update_user_meta( (int) $user_id, self::META_RESEND_N, $n + 1 );
	}

	private static function resends_today( $user_id ) {
		$day = (string) get_user_meta( (int) $user_id, self::META_RESEND_DAY, true );
		return ( $day === gmdate( 'Y-m-d' ) ) ? (int) get_user_meta( (int) $user_id, self::META_RESEND_N, true ) : 0;
	}

	private static function send_verification_email( $user, $raw_token ) {
		$url   = self::verify_url( $user->ID, $raw_token );
		$hours = self::expiry_hours();
		$name  = $user->first_name ? $user->first_name : $user->display_name;
		$body  = '<p style="margin:0 0 14px;">' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $name ) ) . '</p>'
			. '<p style="margin:0 0 14px;">' . esc_html__( 'Welcome to Skillzversity. Please confirm this is your email address so we can activate your account — it takes a second.', 'skillzversity-lms' ) . '</p>'
			. '<p style="margin:0;">' . esc_html( sprintf( __( 'This link expires in %d hours. If you did not create a Skillzversity account, you can safely ignore this email.', 'skillzversity-lms' ), $hours ) ) . '</p>';
		if ( class_exists( 'SV_P2_Notifications' ) && method_exists( 'SV_P2_Notifications', 'send' ) ) {
			SV_P2_Notifications::send( (int) $user->ID, __( 'Confirm your Skillzversity email address', 'skillzversity-lms' ), __( 'Confirm your email address', 'skillzversity-lms' ), $body, $url, __( 'Verify my email', 'skillzversity-lms' ) );
		} else {
			wp_mail(
				$user->user_email,
				__( 'Confirm your Skillzversity email address', 'skillzversity-lms' ),
				wp_strip_all_tags( $body ) . "\n\n" . $url
			);
		}
	}

	// ---------------------------------------------------------------------
	// Account creation hooks
	// ---------------------------------------------------------------------

	/**
	 * Every new account starts unverified when verification is on,
	 * except admin-created accounts (an admin vouches for those).
	 * The verification email is sent immediately except during a
	 * social callback, where the social hooks decide (provider-
	 * verified emails must not get a redundant verification mail).
	 */
	public static function on_user_register( $user_id ) {
		if ( ! self::required() ) {
			self::mark_verified( $user_id, 'verification_off' );
			return;
		}
		if ( is_admin() && current_user_can( 'manage_options' ) ) {
			self::mark_verified( $user_id, 'admin_created' );
			return;
		}
		self::mark_unverified( $user_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing flag only.
		$is_social_callback = isset( $_GET['sv_social'] ) || isset( $_POST['sv_social_complete'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $is_social_callback ) {
			$raw = self::generate_token( $user_id );
			update_user_meta( (int) $user_id, self::META_SENT_AT, time() );
			$user = get_user_by( 'id', (int) $user_id );
			if ( $user ) {
				self::send_verification_email( $user, $raw );
			}
		}
	}

	public static function on_social_registered( $user, $provider_id ) {
		if ( ! $user || ! isset( $user->ID ) ) {
			return;
		}
		if ( ! self::required() ) {
			self::mark_verified( $user->ID, 'verification_off' );
			return;
		}
		$provider_verified = (bool) get_user_meta( (int) $user->ID, 'sv_social_email_verified', true );
		if ( $provider_verified ) {
			self::mark_verified( $user->ID, 'social_' . sanitize_key( (string) $provider_id ) );
		} else {
			// Typed-email completion: prove ownership by email.
			self::start_verification( $user->ID );
		}
	}

	public static function on_social_login( $user, $provider_id, $is_new ) {
		if ( ! $user || ! isset( $user->ID ) || $is_new ) {
			return;
		}
		// A provider-verified social sign-in proves email ownership.
		if ( ! self::is_verified( $user ) && (bool) get_user_meta( (int) $user->ID, 'sv_social_email_verified', true ) ) {
			self::mark_verified( $user->ID, 'social_' . sanitize_key( (string) $provider_id ) );
		}
	}

	public static function on_social_linked( $user, $provider_id ) {
		if ( ! $user || ! isset( $user->ID ) ) {
			return;
		}
		// Linking by verified-email match (or from Settings while
		// logged in) proves ownership of the account email.
		if ( ! self::is_verified( $user ) ) {
			self::mark_verified( $user->ID, 'social_link_' . sanitize_key( (string) $provider_id ) );
		}
	}

	// ---------------------------------------------------------------------
	// Login block + session gate
	// ---------------------------------------------------------------------

	public static function block_unverified_login( $user, $username, $password ) {
		if ( ! self::required() || ! $user || is_wp_error( $user ) || ! isset( $user->ID ) ) {
			return $user;
		}
		if ( self::is_verified( $user ) ) {
			return $user;
		}
		$resend = add_query_arg(
			array( 'sv_verify' => 'resend', 'email' => $user->user_email ),
			SV_Registration::page_url()
		);
		return new WP_Error(
			'sv_email_unverified',
			sprintf(
				/* translators: 1: email address, 2: resend URL */
				__( 'Please verify your email first — we sent a link to %1$s. <a href="%2$s">Resend verification email</a>', 'skillzversity-lms' ),
				esc_html( $user->user_email ),
				esc_url( $resend )
			)
		);
	}

	/**
	 * Catch sessions created outside password login (social typed-
	 * email completion, checkout auto-login): sign the unverified
	 * user out and land them on the check-inbox screen.
	 */
	public static function gate_unverified_session() {
		if ( ! self::required() || ! is_user_logged_in() ) {
			return;
		}
		// Exemptions: verify link, admin-post handlers (resend,
		// register, logout), AJAX, REST, cron, CLI.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing flags only.
		if ( isset( $_GET['sv_verify_email'] ) ) {
			return;
		}
		if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return;
		}
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) : '';
		if ( false !== strpos( $script, 'admin-post.php' ) || false !== strpos( $script, 'wp-login.php' ) ) {
			return;
		}
		$user = wp_get_current_user();
		if ( self::is_verified( $user ) ) {
			return;
		}
		// End every session for this account, then show check-inbox.
		$tokens = WP_Session_Tokens::get_instance( (int) $user->ID );
		if ( $tokens ) {
			$tokens->destroy_all();
		}
		wp_logout();
		wp_safe_redirect( self::check_inbox_url( (int) $user->ID ) );
		exit;
	}

	/** Check-inbox URL carrying a one-purpose transient token. */
	public static function check_inbox_url( $user_id ) {
		$token = strtolower( wp_generate_password( 16, false ) );
		set_transient( 'sv_verify_check_' . $token, (int) $user_id, self::expiry_hours() * HOUR_IN_SECONDS );
		$user = get_user_by( 'id', (int) $user_id );
		return add_query_arg(
			array( 'sv_verify' => 'check', 'sv_vt' => $token, 'email' => $user ? $user->user_email : '' ),
			SV_Registration::page_url()
		);
	}

	// ---------------------------------------------------------------------
	// Verification link click
	// ---------------------------------------------------------------------

	public static function handle_verify_link() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- token in URL is the credential.
		if ( ! isset( $_GET['sv_verify_email'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$uid   = isset( $_GET['uid'] ) ? absint( $_GET['uid'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
		$reg   = SV_Registration::page_url();

		$user = $uid ? get_user_by( 'id', $uid ) : false;
		if ( ! $user || '' === $token ) {
			wp_safe_redirect( add_query_arg( 'sv_verify', 'invalid', $reg ) );
			exit;
		}
		if ( self::is_verified( $user ) ) {
			wp_safe_redirect( add_query_arg( 'sv_verify', 'already', $reg ) );
			exit;
		}
		$hash    = (string) get_user_meta( $uid, self::META_TOKEN_HASH, true );
		$expires = (int) get_user_meta( $uid, self::META_EXPIRES, true );
		if ( '' === $hash || ! hash_equals( $hash, hash( 'sha256', $token ) ) ) {
			wp_safe_redirect( add_query_arg( array( 'sv_verify' => 'invalid', 'email' => $user->user_email ), $reg ) );
			exit;
		}
		if ( $expires && time() > $expires ) {
			wp_safe_redirect( add_query_arg( array( 'sv_verify' => 'expired', 'email' => $user->user_email ), $reg ) );
			exit;
		}

		// Success: activate, welcome, sign in.
		self::mark_verified( $uid, 'email_link' );
		do_action( 'sv_email_verified', $uid );

		$intent = (string) get_user_meta( $uid, 'sv_signup_intent', true );
		if ( class_exists( 'SV_Registration' ) && method_exists( 'SV_Registration', 'send_welcome' ) ) {
			SV_Registration::send_welcome( $uid, (string) $user->first_name, 'teach' === $intent ? 'teach' : 'learn', false );
		}

		wp_set_current_user( $uid );
		wp_set_auth_cookie( $uid, true );
		do_action( 'wp_login', $user->user_login, $user );
		set_transient( 'sv_verified_notice_' . $uid, 1, 120 );

		if ( 'teach' === $intent ) {
			wp_safe_redirect( add_query_arg( 'sv_p2_notice', __( 'Email verified — welcome! Complete your instructor application below.', 'skillzversity-lms' ), SV_Registration::teach_url() ) );
			exit;
		}
		// Honour a destination preserved at registration (e.g. returning
		// to a course purchase); Teach intent above takes precedence.
		$pending = (string) get_user_meta( $uid, 'sv_pending_redirect', true );
		if ( $pending ) {
			delete_user_meta( $uid, 'sv_pending_redirect' );
			wp_safe_redirect( wp_validate_redirect( $pending, SV_Registration::dashboard_url() ) );
			exit;
		}
		wp_safe_redirect( SV_Registration::dashboard_url() );
		exit;
	}

	// ---------------------------------------------------------------------
	// Resend endpoint
	// ---------------------------------------------------------------------

	public static function handle_resend() {
		$reg = SV_Registration::page_url();
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'sv_resend_verify' ) ) {
			wp_safe_redirect( add_query_arg( 'sv_verify', 'resend', $reg ) );
			exit;
		}
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$back  = add_query_arg( array( 'sv_verify' => 'resend', 'email' => $email ), $reg );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$check_token = isset( $_POST['sv_vt'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_POST['sv_vt'] ) ) ) : '';
		if ( $check_token ) {
			$back = add_query_arg( array( 'sv_verify' => 'check', 'sv_vt' => $check_token ), $reg );
		}

		// Per-IP hourly cap (counts every attempt).
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = 'sv_verify_ip_' . md5( $ip );
		$hits = (int) get_transient( $key );
		if ( $hits >= self::IP_HOURLY ) {
			wp_safe_redirect( add_query_arg( 'sv_verify_notice', 'ip_limit', $back ) );
			exit;
		}
		set_transient( $key, $hits + 1, HOUR_IN_SECONDS );

		$user = $email ? get_user_by( 'email', $email ) : false;
		if ( ! $user || self::is_verified( $user ) || user_can( $user, 'manage_options' ) ) {
			// Generic answer: never reveal whether an account exists.
			wp_safe_redirect( add_query_arg( 'sv_verify_notice', 'sent', $back ) );
			exit;
		}

		$sent_at = (int) get_user_meta( (int) $user->ID, self::META_SENT_AT, true );
		$wait    = self::RESEND_COOLDOWN - ( time() - $sent_at );
		if ( $sent_at && $wait > 0 ) {
			wp_safe_redirect( add_query_arg( array( 'sv_verify_notice' => 'wait', 'sv_wait' => $wait ), $back ) );
			exit;
		}
		if ( self::resends_today( (int) $user->ID ) >= self::RESEND_DAILY ) {
			wp_safe_redirect( add_query_arg( 'sv_verify_notice', 'daily_limit', $back ) );
			exit;
		}

		self::start_verification( (int) $user->ID, true );
		wp_safe_redirect( add_query_arg( 'sv_verify_notice', 'sent', $back ) );
		exit;
	}

	// ---------------------------------------------------------------------
	// Profile email change
	// ---------------------------------------------------------------------

	public static function on_profile_update( $user_id, $old_user_data ) {
		if ( ! self::required() || ! $old_user_data ) {
			return;
		}
		$user = get_user_by( 'id', (int) $user_id );
		if ( ! $user || $user->user_email === $old_user_data->user_email ) {
			return;
		}
		if ( user_can( $user, 'manage_options' ) ) {
			return;
		}
		// Core profile.php email-change confirmation already proved
		// ownership of the new address — count it as verified.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- core handles its own hash check.
		if ( isset( $_GET['newuseremail'] ) ) {
			self::mark_verified( $user_id, 'core_email_change' );
			return;
		}
		// Any other route (Woo account page, custom forms): the new
		// address must be verified before the account is usable.
		self::start_verification( (int) $user_id );
	}

	// ---------------------------------------------------------------------
	// Purge cron
	// ---------------------------------------------------------------------

	public static function maybe_schedule_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Delete stale unverified email-registration accounts.
	 * Safety: never delete accounts with enrollments, orders, or
	 * capabilities beyond a plain student.
	 *
	 * @param bool $dry_run Count only.
	 * @return int Number deleted (or that would be deleted).
	 */
	public static function purge_unverified( $dry_run = false ) {
		$days = self::purge_days();
		if ( $days <= 0 ) {
			return 0;
		}
		global $wpdb;
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$users  = get_users(
			array(
				'fields'     => 'all',
				'number'     => 200,
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- daily cron, bounded.
					'relation' => 'AND',
					array( 'key' => self::META_VERIFIED, 'value' => '0' ),
					array( 'key' => 'sv_registered_via', 'value' => 'email' ),
				),
				'date_query' => array( array( 'before' => $cutoff ) ),
			)
		);
		$deleted = 0;
		$enroll_table = $wpdb->prefix . 'sv_enrollments';
		foreach ( $users as $user ) {
			$uid = (int) $user->ID;
			if ( user_can( $user, 'edit_posts' ) || user_can( $user, 'manage_options' ) ) {
				continue;
			}
			// Safety: enrollments?
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- bounded cron safety check.
			$enrolled = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$enroll_table} WHERE user_id = %d", $uid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from prefix.
			if ( $enrolled > 0 ) {
				continue;
			}
			// Safety: Woo orders (HPOS or legacy)?
			$has_orders = false;
			if ( function_exists( 'wc_get_orders' ) ) {
				$orders = wc_get_orders( array( 'customer_id' => $uid, 'limit' => 1, 'return' => 'ids' ) );
				$has_orders = ! empty( $orders );
			}
			if ( $has_orders ) {
				continue;
			}
			if ( ! $dry_run ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				wp_delete_user( $uid );
			}
			$deleted++;
		}
		if ( ! $dry_run && $deleted > 0 ) {
			error_log( sprintf( '[SV] Purged %d unverified account(s) older than %d days.', $deleted, $days ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
		return $deleted;
	}

	// ---------------------------------------------------------------------
	// Screens (rendered inside the [sv_register_form] card)
	// ---------------------------------------------------------------------

	/** Render a verification state screen, or '' if none requested. */
	public static function render_state() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display states only.
		$state = isset( $_GET['sv_verify'] ) ? sanitize_key( wp_unslash( $_GET['sv_verify'] ) ) : '';
		if ( '' === $state ) {
			return '';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = isset( $_GET['sv_verify_notice'] ) ? sanitize_key( wp_unslash( $_GET['sv_verify_notice'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$wait = isset( $_GET['sv_wait'] ) ? absint( $_GET['sv_wait'] ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$email = isset( $_GET['email'] ) ? sanitize_email( wp_unslash( $_GET['email'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$check_token = isset( $_GET['sv_vt'] ) ? preg_replace( '/[^A-Za-z0-9]/', '', sanitize_text_field( wp_unslash( $_GET['sv_vt'] ) ) ) : '';

		$notice_html = '';
		if ( 'sent' === $notice ) {
			$notice_html = '<p class="sv-alert success" role="status">' . esc_html__( 'Verification email sent. Please check your inbox (and spam folder).', 'skillzversity-lms' ) . '</p>';
		} elseif ( 'wait' === $notice ) {
			$notice_html = '<p class="sv-alert error" role="alert">' . esc_html( sprintf( __( 'Please wait %d seconds before requesting another verification email.', 'skillzversity-lms' ), max( 1, $wait ) ) ) . '</p>';
		} elseif ( 'daily_limit' === $notice ) {
			$notice_html = '<p class="sv-alert error" role="alert">' . esc_html__( 'You have reached today’s resend limit. Please try again tomorrow, or contact support if you need help.', 'skillzversity-lms' ) . '</p>';
		} elseif ( 'ip_limit' === $notice ) {
			$notice_html = '<p class="sv-alert error" role="alert">' . esc_html__( 'Too many resend requests from this connection. Please wait a while and try again.', 'skillzversity-lms' ) . '</p>';
		}

		$resend_form = static function ( $email_value, $token_value ) {
			ob_start();
			?>
			<form class="sv-register-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sv_resend_verify">
				<?php wp_nonce_field( 'sv_resend_verify' ); ?>
				<?php if ( $token_value ) : ?><input type="hidden" name="sv_vt" value="<?php echo esc_attr( $token_value ); ?>"><?php endif; ?>
				<p class="sv-reg-field">
					<label for="sv-verify-email"><?php esc_html_e( 'Email address', 'skillzversity-lms' ); ?></label>
					<input type="email" id="sv-verify-email" name="email" autocomplete="email" required maxlength="100" value="<?php echo esc_attr( $email_value ); ?>">
				</p>
				<p class="sv-reg-submit">
					<button type="submit" class="btn btn-accent btn-lg btn-block"><?php esc_html_e( 'Resend verification email', 'skillzversity-lms' ); ?></button>
				</p>
			</form>
			<?php
			return ob_get_clean();
		};

		ob_start();
		if ( 'check' === $state ) {
			$uid = $check_token ? (int) get_transient( 'sv_verify_check_' . $check_token ) : 0;
			$user = $uid ? get_user_by( 'id', $uid ) : false;
			$shown_email = $user ? $user->user_email : $email;
			?>
			<h1><?php esc_html_e( 'Check your inbox', 'skillzversity-lms' ); ?></h1>
			<p class="auth-sub">
				<?php
				if ( '' !== $shown_email ) {
					printf(
						/* translators: %s: email address */
						esc_html__( 'We sent a verification link to %s. Click it to activate your account.', 'skillzversity-lms' ),
						'<strong>' . esc_html( $shown_email ) . '</strong>'
					);
				} else {
					esc_html_e( 'We sent a verification link to your email address. Click it to activate your account.', 'skillzversity-lms' );
				}
				?>
			</p>
			<?php echo $notice_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html above. ?>
			<p class="auth-sub"><?php esc_html_e( 'No email yet? Check your spam folder, or resend below. Typed the wrong email? Create a new account with the correct address.', 'skillzversity-lms' ); ?></p>
			<?php echo $resend_form( $shown_email, $check_token ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped internally. ?>
			<div class="auth-links sv-reg-loginlink">
				<span><?php esc_html_e( 'Already verified?', 'skillzversity-lms' ); ?> <a href="<?php echo esc_url( wp_login_url( SV_Registration::dashboard_url() ) ); ?>"><strong><?php esc_html_e( 'Log in', 'skillzversity-lms' ); ?></strong></a></span>
			</div>
			<?php
		} elseif ( 'expired' === $state ) {
			?>
			<h1><?php esc_html_e( 'That link has expired', 'skillzversity-lms' ); ?></h1>
			<p class="auth-sub"><?php esc_html_e( 'Verification links expire for your security. Request a fresh one below.', 'skillzversity-lms' ); ?></p>
			<?php echo $notice_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php echo $resend_form( $email, '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php
		} elseif ( 'invalid' === $state ) {
			?>
			<h1><?php esc_html_e( 'That link is not valid', 'skillzversity-lms' ); ?></h1>
			<p class="auth-sub"><?php esc_html_e( 'This verification link is invalid or has already been used. Request a fresh one below.', 'skillzversity-lms' ); ?></p>
			<?php echo $notice_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php echo $resend_form( $email, '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php
		} elseif ( 'already' === $state ) {
			?>
			<h1><?php esc_html_e( 'Already verified', 'skillzversity-lms' ); ?></h1>
			<p class="auth-sub"><?php esc_html_e( 'Your email is already verified — your account is active.', 'skillzversity-lms' ); ?></p>
			<p style="display:grid;gap:.6rem">
				<a class="btn btn-accent btn-lg btn-block" href="<?php echo esc_url( wp_login_url( SV_Registration::dashboard_url() ) ); ?>"><?php esc_html_e( 'Log in', 'skillzversity-lms' ); ?></a>
			</p>
			<?php
		} elseif ( 'resend' === $state ) {
			?>
			<h1><?php esc_html_e( 'Resend verification email', 'skillzversity-lms' ); ?></h1>
			<p class="auth-sub"><?php esc_html_e( 'Enter the email you signed up with and we will send a fresh verification link.', 'skillzversity-lms' ); ?></p>
			<?php echo $notice_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php echo $resend_form( $email, '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<div class="auth-links sv-reg-loginlink">
				<span><?php esc_html_e( 'Already verified?', 'skillzversity-lms' ); ?> <a href="<?php echo esc_url( wp_login_url( SV_Registration::dashboard_url() ) ); ?>"><strong><?php esc_html_e( 'Log in', 'skillzversity-lms' ); ?></strong></a></span>
			</div>
			<?php
		} else {
			return '';
		}
		return ob_get_clean();
	}

	// ---------------------------------------------------------------------
	// Welcome banner (post-verification landing)
	// ---------------------------------------------------------------------

	public static function maybe_welcome_banner() {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$uid = get_current_user_id();
		if ( ! get_transient( 'sv_verified_notice_' . $uid ) ) {
			return;
		}
		delete_transient( 'sv_verified_notice_' . $uid );
		$user = wp_get_current_user();
		?>
		<div class="sv-verified-banner" role="status" style="position:fixed;left:50%;transform:translateX(-50%);bottom:1rem;z-index:9999;max-width:min(92vw,34rem);background:#0B3DFF;color:#fff;border-radius:1rem;padding:1rem 1.25rem;box-shadow:0 12px 32px rgba(0,0,0,.25);display:flex;gap:.75rem;align-items:flex-start;font-size:.95rem">
			<div>
				<strong><?php esc_html_e( 'Email verified — welcome!', 'skillzversity-lms' ); ?></strong>
				<div><?php echo esc_html( sprintf( __( 'Your account is active, %s. Start learning whenever you are ready.', 'skillzversity-lms' ), $user->first_name ? $user->first_name : $user->display_name ) ); ?></div>
			</div>
			<button type="button" aria-label="<?php esc_attr_e( 'Dismiss', 'skillzversity-lms' ); ?>" style="background:none;border:0;color:#fff;font-size:1.25rem;line-height:1;cursor:pointer" onclick="this.parentElement.remove()">&times;</button>
		</div>
		<?php
	}
}
