<?php
/**
 * Skillzversity LMS — unified settings store.
 *
 * One versioned option (sv_lms_settings) holds every LMS setting, driven
 * by a field registry (tabs -> sections -> fields). The admin screen in
 * SV_Settings_Render presents it Tutor-style; enforcement lives in
 * SV_Settings_Enforcement / SV_Settings_Commerce / SV_Settings_Cert.
 *
 * Legacy options (sv_ai_*, sv_p2_*, sv_social_settings, sv_mailer_settings,
 * sv_addons, sv_certificate_brand) are migrated in on first run and kept
 * in sync on save so older code paths keep working.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Settings {

	const OPTION   = 'sv_lms_settings';
	const VERSION  = 1;
	const PAGE     = 'sv-settings';
	const CAP      = 'manage_options';
	const NONCE    = 'sv_settings_nonce';

	/** @var array|null Runtime cache. */
	private static $cache = null;

	// ---------------------------------------------------------------------
	// Boot
	// ---------------------------------------------------------------------

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'wp_ajax_sv_settings_save', array( __CLASS__, 'ajax_save' ) );
		add_action( 'wp_ajax_sv_settings_reset', array( __CLASS__, 'ajax_reset' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_migrate' ) );
		add_action( 'admin_menu', array( __CLASS__, 'redirect_legacy_pages' ), 1 );
		add_action( 'wp_head', array( __CLASS__, 'frontend_vars' ), 20 );
		add_action( 'wp_head', array( __CLASS__, 'frontend_theme_default' ), 1 );
		add_filter( 'sv_settings_sanitize_custom', array( __CLASS__, 'sanitize_custom' ), 5, 3 );
	}

	/** Sanitize structured custom fields (features, matrix, scale, notif). */
	public static function sanitize_custom( $out, $raw, $old ) {
		// Visual radios + preset behave like selects.
		foreach ( array( 'course_layout', 'course_sidebar', 'color_preset' ) as $key ) {
			$field   = self::fields()[ $key ] ?? array();
			$choices = array_keys( $field['choices'] ?? array() );
			if ( 'color_preset' === $key ) {
				$choices = array_keys( SV_Settings_Render::color_presets_data() );
			}
			$v = isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? sanitize_key( $raw[ $key ] ) : '';
			$out[ $key ] = in_array( $v, $choices, true ) ? $v : ( $field['default'] ?? '' );
		}
		// Page features: ordered known keys with visibility.
		if ( isset( $raw['page_features'] ) && is_array( $raw['page_features'] ) ) {
			$labels = self::page_feature_labels();
			$rows   = array();
			$seen   = array();
			foreach ( $raw['page_features'] as $row ) {
				$k = isset( $row['key'] ) ? sanitize_key( $row['key'] ) : '';
				if ( isset( $labels[ $k ] ) && ! isset( $seen[ $k ] ) ) {
					$rows[]    = array( 'key' => $k, 'visible' => ! empty( $row['visible'] ) ? 1 : 0 );
					$seen[ $k ] = 1;
				}
			}
			foreach ( array_keys( $labels ) as $k ) {
				if ( ! isset( $seen[ $k ] ) ) {
					$rows[] = array( 'key' => $k, 'visible' => 1 );
				}
			}
			$out['page_features'] = $rows;
		}
		// Builder matrix.
		if ( isset( $raw['builder_matrix'] ) && is_array( $raw['builder_matrix'] ) ) {
			$matrix = self::default_builder_matrix();
			foreach ( self::builder_fields() as $group ) {
				foreach ( array_keys( $group['fields'] ) as $fkey ) {
					$row = $raw['builder_matrix'][ $fkey ] ?? array();
					$matrix[ $fkey ] = array(
						'admin'      => ! empty( $row['admin'] ) ? 1 : 0,
						'instructor' => ! empty( $row['instructor'] ) ? 1 : 0,
					);
				}
			}
			$out['builder_matrix'] = $matrix;
		}
		// Grade scale.
		if ( isset( $raw['grade_scale'] ) && is_array( $raw['grade_scale'] ) ) {
			$scale = array();
			foreach ( $raw['grade_scale'] as $row ) {
				$grade = isset( $row['grade'] ) ? sanitize_text_field( $row['grade'] ) : '';
				if ( '' === $grade ) {
					continue;
				}
				$min = isset( $row['min'] ) ? max( 0, min( 100, (float) $row['min'] ) ) : 0;
				$max = isset( $row['max'] ) ? max( 0, min( 100, (float) $row['max'] ) ) : 100;
				if ( $max < $min ) {
					$tmp = $min; $min = $max; $max = $tmp;
				}
				$scale[] = array( 'grade' => substr( $grade, 0, 3 ), 'min' => $min, 'max' => $max );
			}
			$out['grade_scale'] = $scale ? $scale : self::default_grade_scale();
		}
		// Notification matrix (onsite only; push not stored as enabled).
		if ( isset( $raw['notif_matrix'] ) && is_array( $raw['notif_matrix'] ) ) {
			$matrix = self::default_notif_matrix();
			foreach ( self::notif_events() as $group ) {
				foreach ( array_keys( $group['events'] ) as $ekey ) {
					$row = $raw['notif_matrix'][ $ekey ] ?? array();
					$matrix[ $ekey ] = array( 'onsite' => ! empty( $row['onsite'] ) ? 1 : 0, 'push' => 0 );
				}
			}
			$out['notif_matrix'] = $matrix;
		}
		return $out;
	}

	public static function menu() {
		// Replace the scattered settings submenus with the unified screen.
		remove_submenu_page( 'skillzversity-lms', 'sv-settings' );
		remove_submenu_page( 'skillzversity-lms', 'sv-ai-settings' );
		remove_submenu_page( 'skillzversity-lms', 'sv-p2-settings' );
		add_submenu_page(
			'skillzversity-lms',
			__( 'Settings', 'skillzversity-lms' ),
			__( 'Settings', 'skillzversity-lms' ),
			self::CAP,
			self::PAGE,
			array( 'SV_Settings_Render', 'page' )
		);
	}

	public static function enqueue( $hook ) {
		if ( 'skillzversity-lms_page_' . self::PAGE !== $hook ) {
			return;
		}
		wp_enqueue_style( 'sv-settings', SV_LMS_URL . 'assets/css/sv-settings.css', array(), SV_LMS_VERSION . '.' . filemtime( SV_LMS_DIR . 'assets/css/sv-settings.css' ) );
		wp_enqueue_script( 'sv-settings', SV_LMS_URL . 'assets/js/sv-settings.js', array(), SV_LMS_VERSION . '.' . filemtime( SV_LMS_DIR . 'assets/js/sv-settings.js' ), true );
		wp_enqueue_media();
		wp_localize_script( 'sv-settings', 'SVSettings', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'i18n'    => array(
				'saving'      => __( 'Saving…', 'skillzversity-lms' ),
				'saved'       => __( 'Settings saved.', 'skillzversity-lms' ),
				'saveFailed'  => __( 'Save failed. Please try again.', 'skillzversity-lms' ),
				'resetting'   => __( 'Resetting…', 'skillzversity-lms' ),
				'resetDone'   => __( 'Tab reset to defaults.', 'skillzversity-lms' ),
				'resetConfirm'=> __( 'Reset this tab to its default values? Unsaved changes on other tabs are kept.', 'skillzversity-lms' ),
				'unsaved'     => __( 'You have unsaved settings changes.', 'skillzversity-lms' ),
				'noResults'   => __( 'No settings match your search.', 'skillzversity-lms' ),
				'copied'      => __( 'Copied', 'skillzversity-lms' ),
			),
		) );
	}

	/** Old settings URLs land on the unified screen at the right tab. */
	public static function redirect_legacy_pages() {
		if ( ! isset( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$page = sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$map  = array(
			'sv-ai-settings' => 'advanced',
			'sv-p2-settings' => 'general',
		);
		if ( isset( $map[ $page ] ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&tab=' . $map[ $page ] ) );
			exit;
		}
		// Social Login settings (sv-social-auth registers its own page slug).
		if ( 'sv-social-auth' === $page ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE . '&tab=authentication' ) );
			exit;
		}
	}

	// ---------------------------------------------------------------------
	// Storage
	// ---------------------------------------------------------------------

	public static function defaults() {
		$out = array( '_version' => self::VERSION );
		foreach ( self::fields() as $key => $field ) {
			$out[ $key ] = $field['default'] ?? null;
		}
		return $out;
	}

	public static function all() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}
		$saved = get_option( self::OPTION, null );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		self::$cache = array_merge( self::defaults(), $saved );
		return self::$cache;
	}

	public static function get( $key, $default = null ) {
		$all = self::all();
		if ( array_key_exists( $key, $all ) ) {
			return $all[ $key ];
		}
		return $default;
	}

	public static function bool( $key, $default = false ) {
		return (bool) self::get( $key, $default );
	}

	public static function num( $key, $default = 0 ) {
		return (float) self::get( $key, $default );
	}

	/** Persist a sanitized settings array + legacy sync + side effects. */
	/**
	 * Persist only values that differ from schema defaults, keeping the
	 * autoloaded option tiny (speed gate: <5KB autoload growth).
	 * all() merges defaults + stored diff, so reads are unaffected.
	 */
	private static function persist_diff( array $settings ) {
		$defaults = self::defaults();
		$diff     = array( '_version' => self::VERSION );
		foreach ( $settings as $key => $value ) {
			if ( '_version' === $key ) {
				continue;
			}
			$default = $defaults[ $key ] ?? null;
			$same    = is_array( $value ) || is_array( $default )
				? wp_json_encode( $value ) === wp_json_encode( $default )
				: (string) $value === (string) $default;
			if ( ! $same ) {
				$diff[ $key ] = $value;
			}
		}
		update_option( self::OPTION, $diff );
	}

	public static function store( array $settings, array $old ) {
		self::persist_diff( $settings );
		self::$cache = array_merge( self::defaults(), $settings );
		self::sync_legacy( $settings );
		/**
		 * Fired after settings are saved. Commerce/design/etc. hook here
		 * for Woo syncs, rewrite flushes and similar side effects.
		 */
		do_action( 'sv_settings_after_save', self::$cache, $old );
		// Permalink bases changed -> flush rewrites once.
		foreach ( array( 'course_base', 'lesson_base', 'quiz_base' ) as $k ) {
			if ( ( $old[ $k ] ?? '' ) !== ( self::$cache[ $k ] ?? '' ) ) {
				flush_rewrite_rules( false );
				break;
			}
		}
	}

	// ---------------------------------------------------------------------
	// Migration from legacy options
	// ---------------------------------------------------------------------

	public static function maybe_migrate() {
		if ( get_option( self::OPTION, null ) !== null ) {
			return;
		}
		$s = self::defaults();

		// AI (sv_ai_*).
		$s['ai_provider']       = (string) get_option( 'sv_ai_provider', 'gemini' );
		$s['ai_api_key']        = (string) get_option( 'sv_ai_api_key', '' );
		$s['ai_model']          = (string) get_option( 'sv_ai_model', '' );
		$s['ai_enable_tutor']   = (int) get_option( 'sv_ai_enable_tutor', 1 );
		$s['ai_enable_summary'] = (int) get_option( 'sv_ai_enable_summary', 1 );
		$s['ai_enable_quiz']    = (int) get_option( 'sv_ai_enable_quiz', 1 );
		$s['ai_enable_outline'] = (int) get_option( 'sv_ai_enable_outline', 1 );
		$s['ai_enable_grading'] = (int) get_option( 'sv_ai_enable_grading', 1 );
		$s['ai_enable']         = ( $s['ai_enable_tutor'] || $s['ai_enable_summary'] || $s['ai_enable_quiz'] || $s['ai_enable_outline'] || $s['ai_enable_grading'] ) ? 1 : 0;

		// Certificates.
		$s['cert_brand_name']       = (string) get_option( 'sv_certificate_brand', 'Skillzversity' );
		$s['cert_signature_name']   = (string) get_option( 'sv_p2_cert_signatory_name', '' );
		$s['cert_signature_title']  = (string) get_option( 'sv_p2_cert_signatory_title', '' );
		$s['cert_show_logo']        = (int) get_option( 'sv_p2_cert_show_logo', 1 );

		// Phase 2 commerce/payouts.
		$instructor_pct = (float) get_option( 'sv_p2_commission_default', 50 );
		$s['instructor_commission'] = $instructor_pct;
		$s['admin_commission']      = max( 0, 100 - $instructor_pct );
		$s['withdraw_minimum']      = (float) get_option( 'sv_p2_min_withdrawal', 50 );
		$s['currency_position']     = (string) get_option( 'sv_p2_currency_position', get_option( 'woocommerce_currency_pos', 'left' ) );

		// Email toggles (sv_p2_notify_*).
		$notify_map = array(
			'enrollment'       => 'email_student_enrolled',
			'completion'       => 'email_student_completed',
			'announcement'     => 'email_student_announcement',
			'assignment_graded'=> 'email_student_assignment_graded',
			'qa_answered'      => 'email_student_qa_answered',
			'withdraw'         => 'email_instructor_withdraw',
		);
		foreach ( $notify_map as $old_key => $new_key ) {
			$s[ $new_key ] = (int) get_option( 'sv_p2_notify_' . $old_key, 1 );
		}

		// Feature masters (sv_addons).
		$addons = get_option( 'sv_addons', array() );
		if ( is_array( $addons ) ) {
			if ( isset( $addons['qa'] ) ) {
				$s['enable_qa'] = $addons['qa'] ? 1 : 0;
			}
			if ( isset( $addons['reviews'] ) ) {
				$s['enable_reviews'] = $addons['reviews'] ? 1 : 0;
			}
			if ( isset( $addons['announcements'] ) ) {
				$s['enable_announcements'] = $addons['announcements'] ? 1 : 0;
			}
		}

		// Social login (sv_social_settings) — secrets preserved verbatim.
		$social = get_option( 'sv_social_settings', array() );
		if ( is_array( $social ) ) {
			$s['social_google_enabled']   = ! empty( $social['google_enabled'] ) ? 1 : 0;
			$s['social_google_client_id'] = (string) ( $social['google_client_id'] ?? '' );
			$s['social_google_secret']    = (string) ( $social['google_client_secret'] ?? '' );
			$s['social_facebook_enabled'] = ! empty( $social['facebook_enabled'] ) ? 1 : 0;
			$s['social_facebook_app_id']  = (string) ( $social['facebook_app_id'] ?? '' );
			$s['social_facebook_secret']  = (string) ( $social['facebook_app_secret'] ?? '' );
			$s['social_allow_admin']      = ! empty( $social['allow_admin'] ) ? 1 : 0;
			$s['social_show_login']       = isset( $social['show_on_login'] ) ? ( $social['show_on_login'] ? 1 : 0 ) : 1;
			$s['social_show_register']    = isset( $social['show_on_register'] ) ? ( $social['show_on_register'] ? 1 : 0 ) : 1;
			$s['social_show_frontend']    = isset( $social['show_on_frontend'] ) ? ( $social['show_on_frontend'] ? 1 : 0 ) : 1;
			$s['social_use_avatar']       = isset( $social['use_social_avatar'] ) ? ( $social['use_social_avatar'] ? 1 : 0 ) : 1;
			$s['social_welcome_email']    = isset( $social['send_welcome_email'] ) ? ( $social['send_welcome_email'] ? 1 : 0 ) : 1;
			if ( ! empty( $social['after_login_redirect'] ) ) {
				$s['redirect_after_login'] = (string) $social['after_login_redirect'];
			}
		}

		// Mailer from identity.
		$mailer = get_option( 'sv_mailer_settings', array() );
		if ( is_array( $mailer ) ) {
			if ( ! empty( $mailer['from_name'] ) ) {
				$s['email_from_name'] = (string) $mailer['from_name'];
			}
			if ( ! empty( $mailer['from_email'] ) ) {
				$s['email_from_email'] = (string) $mailer['from_email'];
			}
		}

		// Woo currency/checkout current values.
		$s['currency']            = (string) get_option( 'woocommerce_currency', 'USD' );
		$s['thousand_separator']  = (string) get_option( 'woocommerce_price_thousand_sep', ',' );
		$s['decimal_separator']   = (string) get_option( 'woocommerce_price_decimal_sep', '.' );
		$s['num_decimals']        = (int) get_option( 'woocommerce_price_num_decimals', 2 );
		$s['tax_inclusive']       = 'yes' === get_option( 'woocommerce_prices_include_tax', 'no' ) ? 1 : 0;
		$s['tax_enabled']         = 'yes' === get_option( 'woocommerce_calc_taxes', 'no' ) ? 1 : 0;
		$s['guest_checkout']      = 'yes' === get_option( 'woocommerce_enable_guest_checkout', 'yes' ) ? 1 : 0;
		$s['order_notes']         = 'yes' === get_option( 'woocommerce_enable_order_comments', 'yes' ) ? 1 : 0;
		$s['coupon_enable']       = 'yes' === get_option( 'woocommerce_enable_coupons', 'yes' ) ? 1 : 0;
		$s['checkout_page']       = (int) get_option( 'woocommerce_checkout_page_id', 0 );

		// Registration state. On a fresh install (the LMS has not
		// applied its default yet) student registration defaults ON
		// — the schema default — instead of inheriting WordPress's
		// closed-by-default users_can_register=0 (IU-4). Once the
		// default has been applied (or settings saved), the live
		// users_can_register value is the admin's decision and wins.
		if ( get_option( 'sv_lms_registration_default_applied' ) ) {
			$s['student_registration'] = (int) get_option( 'users_can_register', 0 );
		} else {
			$s['student_registration'] = 1;
			update_option( 'users_can_register', 1 );
			update_option( 'sv_lms_registration_default_applied', 1, false );
		}

		// Page defaults by slug when present. Registration prefers
		// the current 'register' slug, falling back to the legacy
		// Tutor-era 'student-registration' slug (IU-3).
		$slug_defaults = array(
			'dashboard_page'        => array( 'dashboard' ),
			'terms_page'            => array( 'terms-and-conditions' ),
			'privacy_page'          => array( 'privacy-policy-2', 'privacy-policy' ),
			'login_page'            => array( 'login' ),
			'registration_page'     => array( 'register', 'student-registration' ),
			'pricing_page'          => array( 'membership-pricing' ),
			'cert_verification_page'=> array( 'tutor-certificate' ),
		);
		foreach ( $slug_defaults as $key => $slugs ) {
			foreach ( $slugs as $slug ) {
				$page = get_page_by_path( $slug );
				if ( $page ) {
					$s[ $key ] = (int) $page->ID;
					break;
				}
			}
		}

		self::persist_diff( $s );
		self::$cache = null;
	}

	/** Write through to legacy options so older readers keep working. */
	private static function sync_legacy( array $s ) {
		// AI.
		update_option( 'sv_ai_provider', $s['ai_provider'] ?? 'gemini' );
		update_option( 'sv_ai_api_key', $s['ai_api_key'] ?? '' );
		update_option( 'sv_ai_model', $s['ai_model'] ?? '' );
		foreach ( array( 'tutor', 'summary', 'quiz', 'outline', 'grading' ) as $f ) {
			update_option( 'sv_ai_enable_' . $f, ! empty( $s['ai_enable'] ) && ! empty( $s[ 'ai_enable_' . $f ] ) ? 1 : 0 );
		}
		// Certificates.
		update_option( 'sv_certificate_brand', $s['cert_brand_name'] ?? 'Skillzversity' );
		update_option( 'sv_p2_cert_signatory_name', $s['cert_signature_name'] ?? '' );
		update_option( 'sv_p2_cert_signatory_title', $s['cert_signature_title'] ?? '' );
		update_option( 'sv_p2_cert_show_logo', ! empty( $s['cert_show_logo'] ) ? 1 : 0 );
		// Commerce.
		update_option( 'sv_p2_commission_default', (float) ( $s['instructor_commission'] ?? 50 ) );
		update_option( 'sv_p2_min_withdrawal', (float) ( $s['withdraw_minimum'] ?? 50 ) );
		update_option( 'sv_p2_currency_position', $s['currency_position'] ?? 'left' );
		// Email toggles.
		$notify_map = array(
			'enrollment'       => 'email_student_enrolled',
			'completion'       => 'email_student_completed',
			'announcement'     => 'email_student_announcement',
			'assignment_graded'=> 'email_student_assignment_graded',
			'qa_answered'      => 'email_student_qa_answered',
			'withdraw'         => 'email_instructor_withdraw',
		);
		foreach ( $notify_map as $old_key => $new_key ) {
			update_option( 'sv_p2_notify_' . $old_key, ! empty( $s[ $new_key ] ) ? 1 : 0 );
		}
		// Feature masters.
		$addons = get_option( 'sv_addons', array() );
		if ( ! is_array( $addons ) ) {
			$addons = array();
		}
		$addons['qa']            = ! empty( $s['enable_qa'] ) ? 1 : 0;
		$addons['reviews']       = ! empty( $s['enable_reviews'] ) ? 1 : 0;
		$addons['announcements'] = ! empty( $s['enable_announcements'] ) ? 1 : 0;
		update_option( 'sv_addons', $addons );
		// Social (preserve untouched keys).
		$social = get_option( 'sv_social_settings', array() );
		if ( ! is_array( $social ) ) {
			$social = array();
		}
		$social['google_enabled']       = ! empty( $s['social_google_enabled'] ) ? 1 : 0;
		$social['google_client_id']     = (string) ( $s['social_google_client_id'] ?? '' );
		$social['google_client_secret'] = (string) ( $s['social_google_secret'] ?? '' );
		$social['facebook_enabled']     = ! empty( $s['social_facebook_enabled'] ) ? 1 : 0;
		$social['facebook_app_id']      = (string) ( $s['social_facebook_app_id'] ?? '' );
		$social['facebook_app_secret']  = (string) ( $s['social_facebook_secret'] ?? '' );
		$social['allow_admin']          = ! empty( $s['social_allow_admin'] ) ? 1 : 0;
		$social['show_on_login']        = ! empty( $s['social_show_login'] ) ? 1 : 0;
		$social['show_on_register']     = ! empty( $s['social_show_register'] ) ? 1 : 0;
		$social['show_on_frontend']     = ! empty( $s['social_show_frontend'] ) ? 1 : 0;
		$social['use_social_avatar']    = ! empty( $s['social_use_avatar'] ) ? 1 : 0;
		$social['send_welcome_email']   = ! empty( $s['social_welcome_email'] ) ? 1 : 0;
		if ( ! empty( $s['redirect_after_login'] ) ) {
			$social['after_login_redirect'] = (string) $s['redirect_after_login'];
		}
		update_option( 'sv_social_settings', $social );
		// Mailer identity.
		$mailer = get_option( 'sv_mailer_settings', array() );
		if ( is_array( $mailer ) ) {
			if ( ! empty( $s['email_from_name'] ) ) {
				$mailer['from_name'] = (string) $s['email_from_name'];
			}
			if ( ! empty( $s['email_from_email'] ) && is_email( $s['email_from_email'] ) ) {
				$mailer['from_email'] = (string) $s['email_from_email'];
			}
			update_option( 'sv_mailer_settings', $mailer );
		}
		// Registration. Saving settings is an explicit admin
		// decision: record it so install/upgrade defaults never
		// override a deliberately closed (or opened) registration.
		update_option( 'users_can_register', ! empty( $s['student_registration'] ) ? 1 : 0 );
		update_option( 'sv_lms_registration_default_applied', 1, false );
	}

	// ---------------------------------------------------------------------
	// Save / reset (AJAX)
	// ---------------------------------------------------------------------

	public static function ajax_save() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'skillzversity-lms' ) ), 403 );
		}
		$raw = isset( $_POST['settings'] ) && is_array( $_POST['settings'] ) ? wp_unslash( $_POST['settings'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$old = self::all();
		$new = self::sanitize( $raw, $old );
		self::store( $new, $old );
		wp_send_json_success( array( 'message' => __( 'Settings saved.', 'skillzversity-lms' ) ) );
	}

	public static function ajax_reset() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Access denied.', 'skillzversity-lms' ) ), 403 );
		}
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : '';
		$tabs = self::tabs();
		if ( ! isset( $tabs[ $tab ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown tab.', 'skillzversity-lms' ) ), 400 );
		}
		$old      = self::all();
		$defaults = self::defaults();
		$new      = $old;
		$values   = array();
		foreach ( self::fields() as $key => $field ) {
			if ( ( $field['tab'] ?? '' ) === $tab ) {
				// Secrets are never wiped by a reset.
				if ( 'secret' === ( $field['type'] ?? '' ) ) {
					continue;
				}
				$new[ $key ]    = $defaults[ $key ];
				$values[ $key ] = $defaults[ $key ];
			}
		}
		self::store( $new, $old );
		wp_send_json_success( array(
			'message' => __( 'Tab reset to defaults.', 'skillzversity-lms' ),
			'values'  => $values,
		) );
	}

	/** Sanitize submitted values against the registry. */
	public static function sanitize( array $raw, array $old ) {
		$out = $old;
		foreach ( self::fields() as $key => $field ) {
			$type = $field['type'] ?? 'text';
			if ( 'custom' === $type ) {
				continue; // handled by custom sanitizers below
			}
			$present = array_key_exists( $key, $raw );
			if ( ! $present ) {
				continue; // partial saves never reset unposted keys
			}
			$value   = $raw[ $key ];
			switch ( $type ) {
				case 'toggle':
					$out[ $key ] = ! empty( $value ) && '0' !== (string) $value ? 1 : 0;
					break;
				case 'number':
					$n = is_numeric( $value ) ? (float) $value : (float) ( $field['default'] ?? 0 );
					if ( isset( $field['min'] ) ) {
						$n = max( (float) $field['min'], $n );
					}
					if ( isset( $field['max'] ) ) {
						$n = min( (float) $field['max'], $n );
					}
					$out[ $key ] = ( isset( $field['step'] ) && (float) $field['step'] < 1 ) ? $n : (int) round( $n );
					break;
				case 'select':
				case 'radio':
					$choices = array_keys( $field['choices'] ?? array() );
					$v = is_string( $value ) ? sanitize_key( $value ) : '';
					$out[ $key ] = in_array( $v, $choices, true ) ? $v : ( $field['default'] ?? '' );
					break;
				case 'page_select':
					$out[ $key ] = absint( $value );
					break;
				case 'checkboxes':
					$choices = array_keys( $field['choices'] ?? array() );
					$vals    = is_array( $value ) ? array_map( 'sanitize_key', $value ) : array();
					$out[ $key ] = array_values( array_intersect( $vals, $choices ) );
					break;
				case 'color':
					$c = is_string( $value ) ? sanitize_hex_color( $value ) : '';
					$out[ $key ] = $c ? $c : ( $field['default'] ?? '' );
					break;
				case 'email':
					$e = is_string( $value ) ? sanitize_email( $value ) : '';
					$out[ $key ] = is_email( $e ) ? $e : ( $old[ $key ] ?? '' );
					break;
				case 'url':
					$out[ $key ] = is_string( $value ) ? esc_url_raw( $value ) : '';
					break;
				case 'textarea':
					$out[ $key ] = is_string( $value ) ? sanitize_textarea_field( $value ) : '';
					break;
				case 'html':
					$out[ $key ] = is_string( $value ) ? wp_kses_post( $value ) : '';
					break;
				case 'secret':
					// Blank = keep the saved secret.
					$v = is_string( $value ) ? trim( $value ) : '';
					$out[ $key ] = '' !== $v ? sanitize_text_field( $v ) : (string) ( $old[ $key ] ?? '' );
					break;
				case 'slug':
					$v = is_string( $value ) ? sanitize_title( $value ) : '';
					$out[ $key ] = '' !== $v ? $v : ( $field['default'] ?? '' );
					break;
				case 'media':
					$out[ $key ] = absint( $value );
					break;
				default:
					$v = is_string( $value ) ? sanitize_text_field( $value ) : ( $field['default'] ?? '' );
					// Social credential IDs pair with secrets: blank = keep,
					// so a partial save can never wipe a working login.
					if ( in_array( $key, array( 'social_google_client_id', 'social_facebook_app_id' ), true ) && '' === $v && ! empty( $old[ $key ] ) ) {
						$v = (string) $old[ $key ];
					}
					$out[ $key ] = $v;
			}
		}
		// Linked commissions always total 100.
		if ( isset( $out['instructor_commission'] ) ) {
			$out['instructor_commission'] = max( 0, min( 100, (float) $out['instructor_commission'] ) );
			$out['admin_commission']      = 100 - $out['instructor_commission'];
		}
		// Custom/data fields sanitized by dedicated handlers.
		$out = apply_filters( 'sv_settings_sanitize_custom', $out, $raw, $old );
		return $out;
	}

	// ---------------------------------------------------------------------
	// Frontend design vars
	// ---------------------------------------------------------------------

	public static function frontend_vars() {
		if ( is_admin() ) {
			return;
		}
		$defaults = self::defaults();
		$map      = array(
			'color_primary'       => array( '--sv-blue', '--blue' ),
			'color_primary_hover' => array( '--blue-deep' ),
			'color_primary_light' => array( '--blue-soft' ),
			'color_text'          => array( '--sv-text', '--ink' ),
			'color_muted'         => array( '--sv-muted', '--muted' ),
			'color_background'    => array( '--sv-bg', '--bg' ),
			'color_border'        => array( '--sv-border', '--line' ),
			'color_success'       => array( '--green' ),
			'color_warning'       => array( '--gold' ),
			'color_danger'        => array( '--red' ),
			'color_secondary'     => array( '--sv-orange', '--orange' ),
			'color_dark'          => array( '--sv-navy', '--navy' ),
		);
		$css = '';
		foreach ( $map as $key => $vars ) {
			$val = (string) self::get( $key, '' );
			if ( '' !== $val && strtolower( $val ) !== strtolower( (string) ( $defaults[ $key ] ?? '' ) ) ) {
				foreach ( $vars as $var ) {
					$css .= $var . ':' . $val . ';';
				}
			}
		}
		$radius = (int) self::get( 'border_radius', 12 );
		if ( $radius !== (int) ( $defaults['border_radius'] ?? 12 ) ) {
			$css .= '--sv-radius:' . $radius . 'px;--radius:' . $radius . 'px;';
		}
		$font_size = (int) self::get( 'base_font_size', 16 );
		$font      = (string) self::get( 'font_family', 'system' );
		$extra     = '';
		if ( $font_size !== (int) ( $defaults['base_font_size'] ?? 16 ) ) {
			$extra .= 'body{font-size:' . $font_size . 'px}';
		}
		if ( 'system' !== $font ) {
			$stacks = self::font_stacks();
			if ( isset( $stacks[ $font ] ) ) {
				$extra .= 'body{font-family:' . $stacks[ $font ] . '}';
			}
		}
		if ( '' === $css && '' === $extra ) {
			return;
		}
		echo '<style id="sv-design-vars">' . ( '' !== $css ? ':root{' . $css . '}' : '' ) . $extra . '</style>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- values are sanitized hex/ints.
	}

	public static function frontend_theme_default() {
		if ( is_admin() ) {
			return;
		}
		$default = self::bool( 'dark_mode_default' ) ? 'dark' : 'light';
		echo '<script>window.SV_THEME_DEFAULT=' . wp_json_encode( $default ) . ';</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	public static function font_stacks() {
		return array(
			'system'   => "-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif",
			'serif'    => "Georgia,'Times New Roman',serif",
			'rounded'  => "'Segoe UI',system-ui,-apple-system,sans-serif",
			'mono'     => "ui-monospace,SFMono-Regular,Menlo,Consolas,monospace",
			'humanist' => "'Trebuchet MS','Segoe UI',Verdana,sans-serif",
		);
	}

	// ---------------------------------------------------------------------
	// Registry
	// ---------------------------------------------------------------------

	public static function tabs() {
		return array(
			'general'        => array( 'label' => __( 'General', 'skillzversity-lms' ), 'icon' => 'sliders' ),
			'course'         => array( 'label' => __( 'Course', 'skillzversity-lms' ), 'icon' => 'book' ),
			'monetization'   => array( 'label' => __( 'Monetization', 'skillzversity-lms' ), 'icon' => 'card' ),
			'subscriptions'  => array( 'label' => __( 'Subscriptions', 'skillzversity-lms' ), 'parent' => 'monetization' ),
			'payment'        => array( 'label' => __( 'Payment Methods', 'skillzversity-lms' ), 'parent' => 'monetization' ),
			'taxes'          => array( 'label' => __( 'Taxes', 'skillzversity-lms' ), 'parent' => 'monetization' ),
			'checkout'       => array( 'label' => __( 'Checkout', 'skillzversity-lms' ), 'parent' => 'monetization' ),
			'design'         => array( 'label' => __( 'Design', 'skillzversity-lms' ), 'icon' => 'palette' ),
			'advanced'       => array( 'label' => __( 'Advanced', 'skillzversity-lms' ), 'icon' => 'wrench' ),
			'gradebook'      => array( 'label' => __( 'Gradebook', 'skillzversity-lms' ), 'icon' => 'grid' ),
			'email'          => array( 'label' => __( 'Email', 'skillzversity-lms' ), 'icon' => 'mail' ),
			'notifications'  => array( 'label' => __( 'Notifications', 'skillzversity-lms' ), 'icon' => 'bell' ),
			'authentication' => array( 'label' => __( 'Authentication', 'skillzversity-lms' ), 'icon' => 'lock' ),
			'certificate'    => array( 'label' => __( 'Certificate', 'skillzversity-lms' ), 'icon' => 'award' ),
			'license'        => array( 'label' => __( 'License', 'skillzversity-lms' ), 'icon' => 'key' ),
		);
	}

	/** Sections per tab: tab => [ section_key => label ]. */
	public static function sections() {
		return array(
			'general' => array(
				'general'    => __( 'General', 'skillzversity-lms' ),
				'others'     => __( 'Others', 'skillzversity-lms' ),
				'instructor' => __( 'Instructor', 'skillzversity-lms' ),
			),
			'course' => array(
				'course'     => __( 'Course', 'skillzversity-lms' ),
				'lesson'     => __( 'Lesson', 'skillzversity-lms' ),
				'quiz'       => __( 'Quiz', 'skillzversity-lms' ),
				'assignment' => __( 'Assignment', 'skillzversity-lms' ),
				'video'      => __( 'Video', 'skillzversity-lms' ),
			),
			'monetization' => array(
				'options'  => __( 'Options', 'skillzversity-lms' ),
				'currency' => __( 'Currency', 'skillzversity-lms' ),
				'revenue'  => __( 'Revenue Sharing', 'skillzversity-lms' ),
				'fees'     => __( 'Fees', 'skillzversity-lms' ),
				'withdraw' => __( 'Withdraw', 'skillzversity-lms' ),
				'invoice'  => __( 'Invoice', 'skillzversity-lms' ),
			),
			'subscriptions' => array(
				'plans'   => __( 'Membership Plans', 'skillzversity-lms' ),
				'options' => __( 'Options', 'skillzversity-lms' ),
			),
			'payment' => array(
				'gateways' => __( 'Payment Gateways', 'skillzversity-lms' ),
			),
			'taxes' => array(
				'rates' => __( 'Tax Rates', 'skillzversity-lms' ),
			),
			'checkout' => array(
				'pages'   => __( 'Checkout Page', 'skillzversity-lms' ),
				'options' => __( 'Checkout Options', 'skillzversity-lms' ),
			),
			'design' => array(
				'course_page' => __( 'Course Page', 'skillzversity-lms' ),
				'colors'      => __( 'Colors', 'skillzversity-lms' ),
				'additional'  => __( 'Additional Settings', 'skillzversity-lms' ),
			),
			'advanced' => array(
				'builder'    => __( 'Course Builder Fields Visibility Control', 'skillzversity-lms' ),
				'course'     => __( 'Course', 'skillzversity-lms' ),
				'permalink'  => __( 'Base Permalink', 'skillzversity-lms' ),
				'options'    => __( 'Options', 'skillzversity-lms' ),
				'security'   => __( 'Content Security', 'skillzversity-lms' ),
				'ai'         => __( 'AI Studio', 'skillzversity-lms' ),
			),
			'gradebook' => array(
				'settings' => __( 'Gradebook Settings', 'skillzversity-lms' ),
				'scale'    => __( 'Grade Scale', 'skillzversity-lms' ),
			),
			'email' => array(
				'default'     => __( 'Default Configuration', 'skillzversity-lms' ),
				'manual'      => __( 'Manual Email', 'skillzversity-lms' ),
				'students'    => __( 'Email to Students', 'skillzversity-lms' ),
				'instructors' => __( 'Email to Instructors', 'skillzversity-lms' ),
				'admin'       => __( 'Email to Admin', 'skillzversity-lms' ),
				'cron'        => __( 'Email Cron Settings', 'skillzversity-lms' ),
			),
			'notifications' => array(
				'matrix' => __( 'Notification Settings', 'skillzversity-lms' ),
			),
			'authentication' => array(
				'login'    => __( 'Login & Registration', 'skillzversity-lms' ),
				'social'   => __( 'Social Login', 'skillzversity-lms' ),
				'password' => __( 'Password Settings', 'skillzversity-lms' ),
				'twofa'    => __( 'Two-Factor Authentication', 'skillzversity-lms' ),
			),
			'certificate' => array(
				'templates' => __( 'All Certificates', 'skillzversity-lms' ),
				'settings'  => __( 'Certificate Settings', 'skillzversity-lms' ),
			),
			'license' => array(
				'license' => __( 'License', 'skillzversity-lms' ),
			),
		);
	}

	/** The field registry. Keys are flat; tab/section place each field. */
	public static function fields() {
		static $fields = null;
		if ( null !== $fields ) {
			return $fields;
		}
		$t = 'skillzversity-lms';
		$fields = array(
			// ---------------- General ----------------
			'dashboard_page' => array( 'tab' => 'general', 'section' => 'general', 'type' => 'page_select', 'label' => __( 'Dashboard Page', $t ), 'desc' => __( 'Page students land on after login and where “My Dashboard” links point.', $t ), 'default' => 0 ),
			'terms_page' => array( 'tab' => 'general', 'section' => 'general', 'type' => 'page_select', 'label' => __( 'Terms and Conditions Page', $t ), 'desc' => __( 'Linked from registration and checkout consent text.', $t ), 'default' => 0 ),
			'privacy_page' => array( 'tab' => 'general', 'section' => 'general', 'type' => 'page_select', 'label' => __( 'Privacy Policy', $t ), 'desc' => __( 'Used by social login consent screens and footer links.', $t ), 'default' => 0 ),
			'marketplace_enabled' => array( 'tab' => 'general', 'section' => 'others', 'type' => 'toggle', 'label' => __( 'Enable Marketplace', $t ), 'desc' => __( 'Allow instructors to create and sell their own courses. When off, instructor applications and course creation are hidden.', $t ), 'default' => 1 ),
			'pagination_per_page' => array( 'tab' => 'general', 'section' => 'others', 'type' => 'number', 'label' => __( 'Pagination', $t ), 'desc' => __( 'Items per page on the student dashboard course list.', $t ), 'default' => 12, 'min' => 1, 'max' => 100 ),
			'instructor_publish_course' => array( 'tab' => 'general', 'section' => 'instructor', 'type' => 'toggle', 'label' => __( 'Publish Course', $t ), 'desc' => __( 'Allow instructors to publish courses from the frontend builder.', $t ), 'default' => 1 ),
			'instructor_publish_review' => array( 'tab' => 'general', 'section' => 'instructor', 'type' => 'toggle', 'label' => __( 'Publish Course Review', $t ), 'desc' => __( 'Instructor courses go to “Pending review” until an admin approves them.', $t ), 'default' => 0 ),
			'instructor_redirect_dashboard' => array( 'tab' => 'general', 'section' => 'instructor', 'type' => 'toggle', 'label' => __( 'Redirect Instructor to Instructor Dashboard After Course Publish', $t ), 'desc' => __( 'Send instructors to their dashboard right after publishing.', $t ), 'default' => 1 ),
			'become_instructor_text' => array( 'tab' => 'general', 'section' => 'instructor', 'type' => 'text', 'label' => __( 'Become Instructor Button', $t ), 'desc' => __( 'Text on the button that invites students to apply as instructors.', $t ), 'default' => 'Become an Instructor' ),
			'instructor_registration_form' => array( 'tab' => 'general', 'section' => 'instructor', 'type' => 'select', 'label' => __( 'Instructor Registration Form', $t ), 'desc' => __( 'Which form the Become Instructor button opens.', $t ), 'default' => 'builtin', 'choices' => array( 'builtin' => __( 'Built-in application form', $t ), 'page' => __( 'Custom page', $t ) ) ),
			'instructor_registration_page' => array( 'tab' => 'general', 'section' => 'instructor', 'type' => 'page_select', 'label' => __( 'Instructor Registration Page', $t ), 'desc' => __( 'Used when the registration form is set to “Custom page”.', $t ), 'default' => 0 ),
			'featured_instructors' => array( 'tab' => 'general', 'section' => 'instructor', 'type' => 'toggle', 'label' => __( 'Featured Instructors List', $t ), 'desc' => __( 'Show the featured instructors section on the homepage and instructor directory.', $t ), 'default' => 1 ),

			// ---------------- Course ----------------
			'course_visibility' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Course Visibility', $t ), 'desc' => __( 'List courses publicly in the catalogue. When off, only enrolled students and staff see courses.', $t ), 'default' => 1 ),
			'course_content_access' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Course Content Access', $t ), 'desc' => __( 'Let any logged-in user open course lessons without enrolling (progress starts on enrollment).', $t ), 'default' => 0 ),
			'content_summary' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Content Summary', $t ), 'desc' => __( 'Show the “What you will learn” summary on course pages.', $t ), 'default' => 1 ),
			'spotlight_mode' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Spotlight Mode', $t ), 'desc' => __( 'Open lessons in a focused spotlight player with a dimmed background and distraction-free layout.', $t ), 'default' => 0 ),
			'auto_complete' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Auto Complete Course on All Lesson Completion', $t ), 'desc' => __( 'Mark the course complete (and issue the certificate) automatically at 100%. When off, students press “Complete course”.', $t ), 'default' => 1 ),
			'completion_process' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'radio', 'label' => __( 'Course Completion Process', $t ), 'desc' => __( 'How students move through course content.', $t ), 'default' => 'flexible', 'choices' => array( 'flexible' => array( 'label' => __( 'Flexible', $t ), 'desc' => __( 'Students can open any lesson in any order.', $t ) ), 'strict' => array( 'label' => __( 'Strict', $t ), 'desc' => __( 'Lessons unlock one by one — each item must be completed before the next opens.', $t ) ) ) ),
			'course_retake' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Course Retake', $t ), 'desc' => __( 'Let students reset their progress and retake a course from the dashboard.', $t ), 'default' => 0 ),
			'publish_review_admin' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Publish Course Review on Admin’s Approval', $t ), 'desc' => __( 'Instructor-published courses need admin approval before going live (same gate as General → Publish Course Review).', $t ), 'default' => 0 ),
			'redirect_my_courses' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Redirect Instructor to “My Courses” Once Publish Is Clicked', $t ), 'desc' => __( 'After publishing, take instructors to their course list.', $t ), 'default' => 0 ),
			'attachment_open_mode' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'radio', 'label' => __( 'Attachment Open Mode', $t ), 'desc' => __( 'How lesson attachment files open for students.', $t ), 'default' => 'download', 'choices' => array( 'download' => array( 'label' => __( 'Download', $t ), 'desc' => __( 'Files download to the student’s device.', $t ) ), 'view' => array( 'label' => __( 'View in new tab', $t ), 'desc' => __( 'Files open in a new browser tab.', $t ) ) ) ),
			'enrollment_expiration' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Enrollment Expiration', $t ), 'desc' => __( 'Expire enrollments after a fixed number of days (subscription enrollments keep their own expiry).', $t ), 'default' => 0 ),
			'enrollment_expiration_days' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'number', 'label' => __( 'Enrollment Expiration Days', $t ), 'desc' => __( 'Days of access granted per enrollment when expiration is on.', $t ), 'default' => 365, 'min' => 1, 'max' => 3650, 'suffix' => __( 'days', $t ) ),
			'course_gifting' => array( 'tab' => 'course', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Enable Course Gifting', $t ), 'desc' => __( 'Let buyers gift a course to someone else by email at checkout.', $t ), 'default' => 0 ),
			'lesson_wp_editor' => array( 'tab' => 'course', 'section' => 'lesson', 'type' => 'toggle', 'label' => __( 'WP Editor for Lesson', $t ), 'desc' => __( 'Use the rich text editor when editing lesson content. When off, lessons use a plain text editor.', $t ), 'default' => 1 ),
			'video_completion_control' => array( 'tab' => 'course', 'section' => 'lesson', 'type' => 'toggle', 'label' => __( 'Video Lesson Completion Control', $t ), 'desc' => __( 'Require students to watch a minimum percentage of a video before the lesson can be marked complete.', $t ), 'default' => 0 ),
			'video_required_percent' => array( 'tab' => 'course', 'section' => 'lesson', 'type' => 'number', 'label' => __( 'Set Required Percentage', $t ), 'desc' => __( 'Minimum watched percentage for video lessons.', $t ), 'default' => 80, 'min' => 1, 'max' => 100, 'suffix' => '%' ),
			'auto_load_next' => array( 'tab' => 'course', 'section' => 'lesson', 'type' => 'toggle', 'label' => __( 'Automatically Load Next Course Content', $t ), 'desc' => __( 'Move to the next lesson automatically after marking one complete.', $t ), 'default' => 0 ),
			'lesson_comments' => array( 'tab' => 'course', 'section' => 'lesson', 'type' => 'toggle', 'label' => __( 'Enable Lesson Comment', $t ), 'desc' => __( 'Show a comments section under each lesson in the player.', $t ), 'default' => 0 ),
			'quiz_time_expires' => array( 'tab' => 'course', 'section' => 'quiz', 'type' => 'radio', 'label' => __( 'When Time Expires', $t ), 'desc' => __( 'What happens when a timed quiz runs out of time.', $t ), 'default' => 'submit', 'choices' => array( 'submit' => array( 'label' => __( 'Auto Submit', $t ), 'desc' => __( 'Submit the answers given so far and grade them.', $t ) ), 'abandon' => array( 'label' => __( 'Auto Abandon', $t ), 'desc' => __( 'Discard the attempt without grading.', $t ) ) ) ),
			'quiz_answer_display_time' => array( 'tab' => 'course', 'section' => 'quiz', 'type' => 'number', 'label' => __( 'Correct Answer Display Time', $t ), 'desc' => __( 'Seconds answer feedback stays visible after submitting (0 keeps it visible).', $t ), 'default' => 0, 'min' => 0, 'max' => 600, 'suffix' => __( 'seconds', $t ) ),
			'quiz_attempt_limit' => array( 'tab' => 'course', 'section' => 'quiz', 'type' => 'number', 'label' => __( 'Default Quiz Attempt Limit', $t ), 'desc' => __( 'Maximum attempts per quiz (0 = unlimited). Individual quizzes can override this.', $t ), 'default' => 0, 'min' => 0, 'max' => 100 ),
			'quiz_previous_button' => array( 'tab' => 'course', 'section' => 'quiz', 'type' => 'toggle', 'label' => __( 'Show Quiz Previous Button', $t ), 'desc' => __( 'Step through questions one at a time with Previous/Next navigation. When off, all questions show on one page.', $t ), 'default' => 1 ),
			'quiz_final_grade' => array( 'tab' => 'course', 'section' => 'quiz', 'type' => 'radio', 'label' => __( 'Final Grade Calculation', $t ), 'desc' => __( 'Which attempt counts as the final quiz grade in the gradebook.', $t ), 'default' => 'highest', 'choices' => self::grade_calc_choices() ),
			'quiz_hide_details' => array( 'tab' => 'course', 'section' => 'quiz', 'type' => 'toggle', 'label' => __( 'Hide Quiz Details From Students', $t ), 'desc' => __( 'Hide the pass mark and best-score line above quizzes.', $t ), 'default' => 0 ),
			'assignment_final_grade' => array( 'tab' => 'course', 'section' => 'assignment', 'type' => 'radio', 'label' => __( 'Final Grade Calculation', $t ), 'desc' => __( 'Which submission counts as the final assignment grade in the gradebook.', $t ), 'default' => 'highest', 'choices' => self::grade_calc_choices() ),
			'video_sources' => array( 'tab' => 'course', 'section' => 'video', 'type' => 'checkboxes', 'label' => __( 'Preferred Video Source', $t ), 'desc' => __( 'Video sources instructors may use in lessons. Disallowed sources show a link instead of an embedded player.', $t ), 'default' => array( 'html5', 'external', 'youtube', 'vimeo', 'embed', 'shortcode' ), 'choices' => array( 'html5' => 'HTML5 (MP4/WebM)', 'external' => __( 'External URL', $t ), 'youtube' => 'YouTube', 'vimeo' => 'Vimeo', 'embed' => __( 'Embedded', $t ), 'shortcode' => __( 'Shortcode', $t ) ) ),
			'player_youtube' => array( 'tab' => 'course', 'section' => 'video', 'type' => 'toggle', 'label' => __( 'Use Skillzversity Player for YouTube', $t ), 'desc' => __( 'Embed YouTube videos in the lesson player. When off, students get a “Watch on YouTube” button.', $t ), 'default' => 1 ),
			'player_vimeo' => array( 'tab' => 'course', 'section' => 'video', 'type' => 'toggle', 'label' => __( 'Use Skillzversity Player for Vimeo', $t ), 'desc' => __( 'Embed Vimeo videos in the lesson player. When off, students get a “Watch on Vimeo” button.', $t ), 'default' => 1 ),

			// ---------------- Monetization ----------------
			'monetization_engine' => array( 'tab' => 'monetization', 'section' => 'options', 'type' => 'select', 'label' => __( 'Select Monetization Engine', $t ), 'desc' => __( 'Skillzversity sells courses through WooCommerce (Paystack, WooPayments/Stripe).', $t ), 'default' => 'woocommerce', 'choices' => array( 'woocommerce' => 'WooCommerce' ) ),
			'paywall' => array( 'tab' => 'monetization', 'section' => 'options', 'type' => 'toggle', 'label' => __( 'Enable Paywall', $t ), 'desc' => __( 'Hide prices from guests — visitors must log in to see prices and buy.', $t ), 'default' => 0 ),
			'display_price' => array( 'tab' => 'monetization', 'section' => 'options', 'type' => 'toggle', 'label' => __( 'Display Course Price', $t ), 'desc' => __( 'Show course prices on catalogue cards and course pages.', $t ), 'default' => 1 ),
			'currency' => array( 'tab' => 'monetization', 'section' => 'currency', 'type' => 'select', 'label' => __( 'Select Currency', $t ), 'desc' => __( 'Store currency (synced to WooCommerce).', $t ), 'default' => 'USD', 'choices' => self::currency_choices() ),
			'currency_position' => array( 'tab' => 'monetization', 'section' => 'currency', 'type' => 'select', 'label' => __( 'Currency Position', $t ), 'desc' => __( 'Where the currency symbol appears.', $t ), 'default' => 'left', 'choices' => array( 'left' => __( 'Left ($100.00)', $t ), 'left_space' => __( 'Left with space ($ 100.00)', $t ), 'right' => __( 'Right (100.00$)', $t ), 'right_space' => __( 'Right with space (100.00 $)', $t ) ) ),
			'thousand_separator' => array( 'tab' => 'monetization', 'section' => 'currency', 'type' => 'text', 'label' => __( 'Thousand Separator', $t ), 'desc' => __( 'Character separating thousands in prices.', $t ), 'default' => ',' ),
			'decimal_separator' => array( 'tab' => 'monetization', 'section' => 'currency', 'type' => 'text', 'label' => __( 'Decimal Separator', $t ), 'desc' => __( 'Character separating decimals in prices.', $t ), 'default' => '.' ),
			'num_decimals' => array( 'tab' => 'monetization', 'section' => 'currency', 'type' => 'number', 'label' => __( 'Number of Decimals', $t ), 'desc' => __( 'Decimal places shown in prices.', $t ), 'default' => 2, 'min' => 0, 'max' => 4 ),
			'admin_commission' => array( 'tab' => 'monetization', 'section' => 'revenue', 'type' => 'number', 'label' => __( 'Admin Commission', $t ), 'desc' => __( 'Share of each sale kept by the platform. Admin + instructor always total 100%.', $t ), 'default' => 50, 'min' => 0, 'max' => 100, 'suffix' => '%', 'step' => 0.5, 'linked' => 'instructor_commission' ),
			'instructor_commission' => array( 'tab' => 'monetization', 'section' => 'revenue', 'type' => 'number', 'label' => __( 'Instructor Commission', $t ), 'desc' => __( 'Default share paid to instructors (per-instructor overrides still apply).', $t ), 'default' => 50, 'min' => 0, 'max' => 100, 'suffix' => '%', 'step' => 0.5, 'linked' => 'admin_commission' ),
			'fees_deduct' => array( 'tab' => 'monetization', 'section' => 'fees', 'type' => 'toggle', 'label' => __( 'Deduct Fees', $t ), 'desc' => __( 'Deduct a platform fee from instructor earnings on each sale.', $t ), 'default' => 0 ),
			'fees_type' => array( 'tab' => 'monetization', 'section' => 'fees', 'type' => 'select', 'label' => __( 'Fees Type', $t ), 'desc' => __( 'How the fee is calculated.', $t ), 'default' => 'percent', 'choices' => array( 'percent' => __( 'Percentage', $t ), 'fixed' => __( 'Fixed amount', $t ) ) ),
			'fees_amount' => array( 'tab' => 'monetization', 'section' => 'fees', 'type' => 'number', 'label' => __( 'Fees Amount', $t ), 'desc' => __( 'Fee percentage or fixed amount deducted per sale.', $t ), 'default' => 0, 'min' => 0, 'step' => 0.01 ),
			'withdraw_minimum' => array( 'tab' => 'monetization', 'section' => 'withdraw', 'type' => 'number', 'label' => __( 'Minimum Withdraw Amount', $t ), 'desc' => __( 'Smallest balance an instructor can request to withdraw.', $t ), 'default' => 50, 'min' => 0, 'step' => 0.01 ),
			'withdraw_methods' => array( 'tab' => 'monetization', 'section' => 'withdraw', 'type' => 'checkboxes', 'label' => __( 'Withdraw Method', $t ), 'desc' => __( 'Payout methods instructors can choose when requesting a withdrawal.', $t ), 'default' => array( 'bank' ), 'choices' => array( 'bank' => __( 'Bank Transfer', $t ), 'paypal' => 'PayPal', 'echeck' => 'eCheck' ) ),
			'invoice_enable' => array( 'tab' => 'monetization', 'section' => 'invoice', 'type' => 'toggle', 'label' => __( 'Enable Invoice', $t ), 'desc' => __( 'Add an invoice block (number, company details) to order emails and the student order view.', $t ), 'default' => 0 ),
			'invoice_prefix' => array( 'tab' => 'monetization', 'section' => 'invoice', 'type' => 'text', 'label' => __( 'Invoice Prefix', $t ), 'desc' => __( 'Prefix for invoice numbers (e.g. SV-INV-).', $t ), 'default' => 'SV-INV-' ),
			'invoice_company' => array( 'tab' => 'monetization', 'section' => 'invoice', 'type' => 'text', 'label' => __( 'Company Name', $t ), 'desc' => __( 'Company name printed on invoices.', $t ), 'default' => 'Skillzversity' ),
			'invoice_address' => array( 'tab' => 'monetization', 'section' => 'invoice', 'type' => 'textarea', 'label' => __( 'Company Address', $t ), 'desc' => __( 'Company address printed on invoices.', $t ), 'default' => '' ),

			// ---------------- Subscriptions ----------------
			'plans_list' => array( 'tab' => 'subscriptions', 'section' => 'plans', 'type' => 'custom', 'custom' => 'plans', 'label' => __( 'Membership Plans', $t ), 'desc' => '', 'default' => null ),
			'pricing_page' => array( 'tab' => 'subscriptions', 'section' => 'options', 'type' => 'page_select', 'label' => __( 'Pricing Page', $t ), 'desc' => __( 'Page showing membership plans (linked from membership prompts).', $t ), 'default' => 0 ),
			'subs_cancel_anytime' => array( 'tab' => 'subscriptions', 'section' => 'options', 'type' => 'toggle', 'label' => __( 'Allow Students to Cancel Anytime', $t ), 'desc' => __( 'Students can cancel their own subscription from the dashboard.', $t ), 'default' => 1 ),
			'subs_early_renewal' => array( 'tab' => 'subscriptions', 'section' => 'options', 'type' => 'toggle', 'label' => __( 'Allow Early Renewal', $t ), 'desc' => __( 'Students can renew before expiry; the new period stacks on the remaining time.', $t ), 'default' => 1 ),
			'subs_membership_only' => array( 'tab' => 'subscriptions', 'section' => 'options', 'type' => 'toggle', 'label' => __( 'Membership-Only Mode', $t ), 'desc' => __( 'Paid courses are accessible only through membership plans — direct course purchase is disabled.', $t ), 'default' => 0 ),
			'subs_skip_payment_free' => array( 'tab' => 'subscriptions', 'section' => 'options', 'type' => 'toggle', 'label' => __( 'Skip Payment for Free Plans', $t ), 'desc' => __( 'Free plans activate instantly without going through checkout.', $t ), 'default' => 1 ),

			// ---------------- Payment / Taxes / Checkout ----------------
			'gateways' => array( 'tab' => 'payment', 'section' => 'gateways', 'type' => 'custom', 'custom' => 'gateways', 'label' => __( 'Payment Gateways', $t ), 'desc' => '', 'default' => null ),
			'taxrates' => array( 'tab' => 'taxes', 'section' => 'rates', 'type' => 'custom', 'custom' => 'taxrates', 'label' => __( 'Tax Rates', $t ), 'desc' => '', 'default' => null ),
			'tax_enabled' => array( 'tab' => 'taxes', 'section' => 'rates', 'type' => 'toggle', 'label' => __( 'Enable Taxes', $t ), 'desc' => __( 'Calculate taxes at checkout using the rates below (WooCommerce tax engine).', $t ), 'default' => 0 ),
			'tax_inclusive' => array( 'tab' => 'taxes', 'section' => 'rates', 'type' => 'toggle', 'label' => __( 'Prices Include Tax', $t ), 'desc' => __( 'Course prices already include tax (tax-inclusive pricing).', $t ), 'default' => 0 ),
			'checkout_page' => array( 'tab' => 'checkout', 'section' => 'pages', 'type' => 'page_select', 'label' => __( 'Checkout Page', $t ), 'desc' => __( 'WooCommerce checkout page.', $t ), 'default' => 0 ),
			'success_page' => array( 'tab' => 'checkout', 'section' => 'pages', 'type' => 'page_select', 'label' => __( 'Success Page', $t ), 'desc' => __( 'Page shown after a successful order (leave empty for the WooCommerce thank-you page).', $t ), 'default' => 0 ),
			'failure_page' => array( 'tab' => 'checkout', 'section' => 'pages', 'type' => 'page_select', 'label' => __( 'Failure Page', $t ), 'desc' => __( 'Page shown when a payment fails or is cancelled (leave empty for WooCommerce defaults).', $t ), 'default' => 0 ),
			'guest_checkout' => array( 'tab' => 'checkout', 'section' => 'options', 'type' => 'toggle', 'label' => __( 'Enable Guest Checkout', $t ), 'desc' => __( 'Allow checkout without an account (course access still needs an account, created automatically).', $t ), 'default' => 1 ),
			'require_phone' => array( 'tab' => 'checkout', 'section' => 'options', 'type' => 'toggle', 'label' => __( 'Require Phone Number', $t ), 'desc' => __( 'Make the phone field required at checkout.', $t ), 'default' => 0 ),
			'order_notes' => array( 'tab' => 'checkout', 'section' => 'options', 'type' => 'toggle', 'label' => __( 'Show Order Notes', $t ), 'desc' => __( 'Show the optional order-notes field at checkout.', $t ), 'default' => 1 ),
			'coupon_enable' => array( 'tab' => 'checkout', 'section' => 'options', 'type' => 'toggle', 'label' => __( 'Enable Coupon', $t ), 'desc' => __( 'Allow coupon codes at checkout.', $t ), 'default' => 1 ),

			// ---------------- Design ----------------
			'course_layout' => array( 'tab' => 'design', 'section' => 'course_page', 'type' => 'custom', 'custom' => 'visual_radio', 'label' => __( 'Course Layout', $t ), 'desc' => __( 'Overall look of the single course page.', $t ), 'default' => 'classic', 'choices' => array( 'classic' => __( 'Classic', $t ), 'modern' => __( 'Modern', $t ), 'minimal' => __( 'Minimal', $t ) ) ),
			'course_sidebar' => array( 'tab' => 'design', 'section' => 'course_page', 'type' => 'custom', 'custom' => 'visual_radio', 'label' => __( 'Course Sidebar', $t ), 'desc' => __( 'Position of the enroll/summary sidebar on course pages.', $t ), 'default' => 'right', 'choices' => array( 'right' => __( 'Right Sidebar', $t ), 'left' => __( 'Left Sidebar', $t ), 'none' => __( 'No Sidebar', $t ) ) ),
			'page_features' => array( 'tab' => 'design', 'section' => 'course_page', 'type' => 'custom', 'custom' => 'page_features', 'label' => __( 'Page Features', $t ), 'desc' => __( 'Drag to reorder course page sections; use the eye to show or hide each one.', $t ), 'default' => self::default_page_features() ),
			'show_thumbnail' => array( 'tab' => 'design', 'section' => 'course_page', 'type' => 'toggle', 'label' => __( 'Show Course Thumbnail', $t ), 'desc' => __( 'Show the course image in the course page hero and price card.', $t ), 'default' => 1 ),
			'show_instructor_info' => array( 'tab' => 'design', 'section' => 'course_page', 'type' => 'toggle', 'label' => __( 'Show Instructor Info', $t ), 'desc' => __( 'Show instructor details on course pages and cards.', $t ), 'default' => 1 ),
			'color_preset' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'custom', 'custom' => 'color_presets', 'label' => __( 'Color Presets', $t ), 'desc' => __( 'Pick a palette to fill the colors below, then fine-tune.', $t ), 'default' => 'skillzversity' ),
			'color_primary' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'color', 'label' => __( 'Primary', $t ), 'desc' => __( 'Buttons, links and highlights.', $t ), 'default' => '#0B3DFF' ),
			'color_primary_hover' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'color', 'label' => __( 'Primary Hover', $t ), 'desc' => __( 'Primary color on hover.', $t ), 'default' => '#0829B8' ),
			'color_text' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'color', 'label' => __( 'Text', $t ), 'desc' => __( 'Main body text color.', $t ), 'default' => '#101828' ),
			'color_muted' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'color', 'label' => __( 'Muted Text', $t ), 'desc' => __( 'Secondary text color.', $t ), 'default' => '#57606E' ),
			'color_background' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'color', 'label' => __( 'Background', $t ), 'desc' => __( 'Page background.', $t ), 'default' => '#FBFAF6' ),
			'color_border' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'color', 'label' => __( 'Border', $t ), 'desc' => __( 'Hairlines and card borders.', $t ), 'default' => '#E8E3D8' ),
			'color_success' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'color', 'label' => __( 'Success', $t ), 'desc' => __( 'Success states and completed marks.', $t ), 'default' => '#0B7A55' ),
			'color_warning' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'color', 'label' => __( 'Warning', $t ), 'desc' => __( 'Warnings and ratings.', $t ), 'default' => '#C27100' ),
			'color_danger' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'color', 'label' => __( 'Danger', $t ), 'desc' => __( 'Errors and destructive actions.', $t ), 'default' => '#D92D20' ),
			'color_primary_light' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'color', 'label' => __( 'Primary Light', $t ), 'desc' => __( 'Soft primary backgrounds (chips, highlights).', $t ), 'default' => '#E8EDFF', 'more' => 1 ),
			'color_secondary' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'color', 'label' => __( 'Secondary', $t ), 'desc' => __( 'Accent color (calls to action).', $t ), 'default' => '#FF7A00', 'more' => 1 ),
			'color_dark' => array( 'tab' => 'design', 'section' => 'colors', 'type' => 'color', 'label' => __( 'Dark', $t ), 'desc' => __( 'Dark surfaces (footer, hero panels).', $t ), 'default' => '#0A1F44', 'more' => 1 ),
			'dark_mode_default' => array( 'tab' => 'design', 'section' => 'additional', 'type' => 'toggle', 'label' => __( 'Enable Dark Mode by Default', $t ), 'desc' => __( 'New visitors see the dark theme first (their own toggle choice still wins).', $t ), 'default' => 0 ),
			'font_family' => array( 'tab' => 'design', 'section' => 'additional', 'type' => 'select', 'label' => __( 'Font Family', $t ), 'desc' => __( 'Body font stack (system fonts — no webfont downloads, keeps pages fast).', $t ), 'default' => 'system', 'choices' => array( 'system' => __( 'System Sans (default)', $t ), 'serif' => __( 'Serif', $t ), 'rounded' => __( 'Rounded Sans', $t ), 'humanist' => __( 'Humanist Sans', $t ), 'mono' => __( 'Monospace', $t ) ) ),
			'base_font_size' => array( 'tab' => 'design', 'section' => 'additional', 'type' => 'number', 'label' => __( 'Base Font Size', $t ), 'desc' => __( 'Base body font size.', $t ), 'default' => 16, 'min' => 12, 'max' => 22, 'suffix' => 'px' ),
			'border_radius' => array( 'tab' => 'design', 'section' => 'additional', 'type' => 'number', 'label' => __( 'Border Radius', $t ), 'desc' => __( 'Corner rounding for cards and buttons.', $t ), 'default' => 12, 'min' => 0, 'max' => 32, 'suffix' => 'px' ),

			// ---------------- Advanced ----------------
			'builder_matrix' => array( 'tab' => 'advanced', 'section' => 'builder', 'type' => 'custom', 'custom' => 'builder_matrix', 'label' => __( 'Builder Fields', $t ), 'desc' => __( 'Choose which course-builder fields admins and instructors can see and edit.', $t ), 'default' => self::default_builder_matrix() ),
			'enable_reviews' => array( 'tab' => 'advanced', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Enable Course Reviews', $t ), 'desc' => __( 'Students can rate and review completed courses.', $t ), 'default' => 1 ),
			'enable_qa' => array( 'tab' => 'advanced', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Enable Q&A', $t ), 'desc' => __( 'Per-lesson questions and answers in the player.', $t ), 'default' => 1 ),
			'enable_announcements' => array( 'tab' => 'advanced', 'section' => 'course', 'type' => 'toggle', 'label' => __( 'Enable Announcements', $t ), 'desc' => __( 'Instructors can post course announcements to enrolled students.', $t ), 'default' => 1 ),
			'course_base' => array( 'tab' => 'advanced', 'section' => 'permalink', 'type' => 'slug', 'label' => __( 'Course Base', $t ), 'desc' => __( 'URL base for courses.', $t ), 'default' => 'courses', 'prefix_url' => 1 ),
			'lesson_base' => array( 'tab' => 'advanced', 'section' => 'permalink', 'type' => 'slug', 'label' => __( 'Lesson Base', $t ), 'desc' => __( 'URL base for the lesson player.', $t ), 'default' => 'learn', 'prefix_url' => 1 ),
			'quiz_base' => array( 'tab' => 'advanced', 'section' => 'permalink', 'type' => 'slug', 'label' => __( 'Quiz Base', $t ), 'desc' => __( 'URL base for standalone quiz pages.', $t ), 'default' => 'quiz', 'prefix_url' => 1 ),
			'enable_course_search' => array( 'tab' => 'advanced', 'section' => 'options', 'type' => 'toggle', 'label' => __( 'Enable Course Search', $t ), 'desc' => __( 'Show the search box on the course catalogue.', $t ), 'default' => 1 ),
			'enable_course_filter' => array( 'tab' => 'advanced', 'section' => 'options', 'type' => 'toggle', 'label' => __( 'Enable Course Filter', $t ), 'desc' => __( 'Show category/level/price filters on the course catalogue.', $t ), 'default' => 1 ),
			'courses_per_page' => array( 'tab' => 'advanced', 'section' => 'options', 'type' => 'number', 'label' => __( 'Courses Per Page', $t ), 'desc' => __( 'Courses shown per catalogue page.', $t ), 'default' => 12, 'min' => 1, 'max' => 100 ),
			'content_protection' => array( 'tab' => 'advanced', 'section' => 'security', 'type' => 'toggle', 'label' => __( 'Enable Content Protection', $t ), 'desc' => __( 'Master switch for the player protections below.', $t ), 'default' => 0 ),
			'disable_right_click' => array( 'tab' => 'advanced', 'section' => 'security', 'type' => 'toggle', 'label' => __( 'Disable Right Click', $t ), 'desc' => __( 'Block right-click and text selection inside the lesson player.', $t ), 'default' => 0 ),
			'watermark_videos' => array( 'tab' => 'advanced', 'section' => 'security', 'type' => 'toggle', 'label' => __( 'Watermark Videos', $t ), 'desc' => __( 'Overlay the student’s email on lesson videos to discourage sharing.', $t ), 'default' => 0 ),
			'ai_enable' => array( 'tab' => 'advanced', 'section' => 'ai', 'type' => 'toggle', 'label' => __( 'Enable AI Studio', $t ), 'desc' => __( 'Turn the AI tutor, summaries, quiz generator and grading on or off site-wide.', $t ), 'default' => 1 ),
			'ai_provider' => array( 'tab' => 'advanced', 'section' => 'ai', 'type' => 'select', 'label' => __( 'AI Provider', $t ), 'desc' => __( 'Gemini’s free tier needs no card — get a key at aistudio.google.com.', $t ), 'default' => 'gemini', 'choices' => array( 'gemini' => 'Google Gemini (free tier)', 'openai' => 'OpenAI', 'anthropic' => 'Anthropic Claude' ) ),
			'ai_api_key' => array( 'tab' => 'advanced', 'section' => 'ai', 'type' => 'secret', 'label' => __( 'API Key', $t ), 'desc' => __( 'Stored securely; leave blank to keep the saved key.', $t ), 'default' => '' ),
			'ai_model' => array( 'tab' => 'advanced', 'section' => 'ai', 'type' => 'text', 'label' => __( 'Model', $t ), 'desc' => __( 'Model name (leave empty for the provider default, e.g. gemini-3.5-flash-lite).', $t ), 'default' => '' ),
			'ai_enable_tutor' => array( 'tab' => 'advanced', 'section' => 'ai', 'type' => 'toggle', 'label' => __( 'AI Help Chat', $t ), 'desc' => __( '“Get AI help with this lesson” panel in lessons.', $t ), 'default' => 1 ),
			'ai_enable_summary' => array( 'tab' => 'advanced', 'section' => 'ai', 'type' => 'toggle', 'label' => __( 'Lesson Summaries', $t ), 'desc' => __( '“Summarize” and “Explain simply” lesson tools.', $t ), 'default' => 1 ),
			'ai_enable_quiz' => array( 'tab' => 'advanced', 'section' => 'ai', 'type' => 'toggle', 'label' => __( 'Quiz Generator', $t ), 'desc' => __( 'Generate quiz questions from lesson content.', $t ), 'default' => 1 ),
			'ai_enable_outline' => array( 'tab' => 'advanced', 'section' => 'ai', 'type' => 'toggle', 'label' => __( 'Course Outline Builder', $t ), 'desc' => __( 'Draft course outlines with AI in the builder.', $t ), 'default' => 1 ),
			'ai_enable_grading' => array( 'tab' => 'advanced', 'section' => 'ai', 'type' => 'toggle', 'label' => __( 'Short-Answer Grading', $t ), 'desc' => __( 'AI-grades short answers (falls back to manual review without a key).', $t ), 'default' => 1 ),

			// ---------------- Gradebook ----------------
			'gradebook_enable' => array( 'tab' => 'gradebook', 'section' => 'settings', 'type' => 'toggle', 'label' => __( 'Enable Gradebook', $t ), 'desc' => __( 'Track quiz and assignment grades per course.', $t ), 'default' => 1 ),
			'gradebook_show_students' => array( 'tab' => 'gradebook', 'section' => 'settings', 'type' => 'toggle', 'label' => __( 'Show Grade to Students', $t ), 'desc' => __( 'Students see their grades and letter grade on the dashboard.', $t ), 'default' => 1 ),
			'gradebook_passing_percent' => array( 'tab' => 'gradebook', 'section' => 'settings', 'type' => 'number', 'label' => __( 'Passing Percentage', $t ), 'desc' => __( 'Overall percentage needed to pass a course gradebook.', $t ), 'default' => 70, 'min' => 1, 'max' => 100, 'suffix' => '%' ),
			'grade_scale' => array( 'tab' => 'gradebook', 'section' => 'scale', 'type' => 'custom', 'custom' => 'grade_scale', 'label' => __( 'Grade Scale', $t ), 'desc' => __( 'Letter-grade bands used across gradebooks and student grade views.', $t ), 'default' => self::default_grade_scale() ),

			// ---------------- Email ----------------
			'email_from_name' => array( 'tab' => 'email', 'section' => 'default', 'type' => 'text', 'label' => __( 'From Name', $t ), 'desc' => __( 'Sender name on all LMS emails.', $t ), 'default' => 'Skillzversity' ),
			'email_from_email' => array( 'tab' => 'email', 'section' => 'default', 'type' => 'email', 'label' => __( 'From Email', $t ), 'desc' => __( 'Sender address on all LMS emails (sent via your Brevo mailer).', $t ), 'default' => '' ),
			'email_header' => array( 'tab' => 'email', 'section' => 'default', 'type' => 'html', 'label' => __( 'Email Header', $t ), 'desc' => __( 'Optional HTML shown at the top of every LMS email, under the logo.', $t ), 'default' => '' ),
			'email_footer' => array( 'tab' => 'email', 'section' => 'default', 'type' => 'html', 'label' => __( 'Email Footer', $t ), 'desc' => __( 'Optional HTML shown at the bottom of every LMS email.', $t ), 'default' => '' ),
			'email_compose' => array( 'tab' => 'email', 'section' => 'manual', 'type' => 'custom', 'custom' => 'email_compose', 'label' => __( 'Compose Email', $t ), 'desc' => '', 'default' => null ),
			'email_student_enrolled' => array( 'tab' => 'email', 'section' => 'students', 'type' => 'toggle', 'label' => __( 'Course Enrolled', $t ), 'desc' => __( 'Confirm enrollment with a link to start learning.', $t ), 'default' => 1 ),
			'email_student_completed' => array( 'tab' => 'email', 'section' => 'students', 'type' => 'toggle', 'label' => __( 'Course Completed', $t ), 'desc' => __( 'Celebrate course completion.', $t ), 'default' => 1 ),
			'email_student_quiz_submitted' => array( 'tab' => 'email', 'section' => 'students', 'type' => 'toggle', 'label' => __( 'Quiz Submitted', $t ), 'desc' => __( 'Send quiz results after submission.', $t ), 'default' => 0 ),
			'email_student_assignment_submitted' => array( 'tab' => 'email', 'section' => 'students', 'type' => 'toggle', 'label' => __( 'Assignment Submitted', $t ), 'desc' => __( 'Confirm an assignment submission was received.', $t ), 'default' => 0 ),
			'email_student_assignment_graded' => array( 'tab' => 'email', 'section' => 'students', 'type' => 'toggle', 'label' => __( 'Assignment Graded', $t ), 'desc' => __( 'Notify when an assignment is graded.', $t ), 'default' => 1 ),
			'email_student_qa_answered' => array( 'tab' => 'email', 'section' => 'students', 'type' => 'toggle', 'label' => __( 'Q&A Answered', $t ), 'desc' => __( 'Notify when a lesson question gets an answer.', $t ), 'default' => 1 ),
			'email_student_certificate' => array( 'tab' => 'email', 'section' => 'students', 'type' => 'toggle', 'label' => __( 'Certificate Earned', $t ), 'desc' => __( 'Send the certificate link when one is issued.', $t ), 'default' => 1 ),
			'email_student_order_completed' => array( 'tab' => 'email', 'section' => 'students', 'type' => 'toggle', 'label' => __( 'Order Completed', $t ), 'desc' => __( 'Confirm a paid order and the courses it unlocked.', $t ), 'default' => 1 ),
			'email_student_subscription_renewed' => array( 'tab' => 'email', 'section' => 'students', 'type' => 'toggle', 'label' => __( 'Subscription Renewed', $t ), 'desc' => __( 'Confirm membership activation and renewals.', $t ), 'default' => 1 ),
			'email_student_announcement' => array( 'tab' => 'email', 'section' => 'students', 'type' => 'toggle', 'label' => __( 'Course Announcement', $t ), 'desc' => __( 'Email course announcements to enrolled students.', $t ), 'default' => 1 ),
			'email_instructor_new_enrolment' => array( 'tab' => 'email', 'section' => 'instructors', 'type' => 'toggle', 'label' => __( 'New Enrolment', $t ), 'desc' => __( 'Tell the instructor when a student enrolls in their course.', $t ), 'default' => 1 ),
			'email_instructor_course_approved' => array( 'tab' => 'email', 'section' => 'instructors', 'type' => 'toggle', 'label' => __( 'Course Approved', $t ), 'desc' => __( 'Tell the instructor their course was approved.', $t ), 'default' => 1 ),
			'email_instructor_course_rejected' => array( 'tab' => 'email', 'section' => 'instructors', 'type' => 'toggle', 'label' => __( 'Course Rejected', $t ), 'desc' => __( 'Tell the instructor their course needs changes.', $t ), 'default' => 1 ),
			'email_instructor_withdraw' => array( 'tab' => 'email', 'section' => 'instructors', 'type' => 'toggle', 'label' => __( 'Withdraw Requested', $t ), 'desc' => __( 'Confirm withdrawal requests and status changes.', $t ), 'default' => 1 ),
			'email_instructor_new_review' => array( 'tab' => 'email', 'section' => 'instructors', 'type' => 'toggle', 'label' => __( 'New Review', $t ), 'desc' => __( 'Tell the instructor about a new course review.', $t ), 'default' => 1 ),
			'email_admin_new_instructor' => array( 'tab' => 'email', 'section' => 'admin', 'type' => 'toggle', 'label' => __( 'New Instructor Registration', $t ), 'desc' => __( 'Alert admins when someone applies to teach.', $t ), 'default' => 1 ),
			'email_admin_new_course' => array( 'tab' => 'email', 'section' => 'admin', 'type' => 'toggle', 'label' => __( 'New Course Submitted', $t ), 'desc' => __( 'Alert admins when a course is submitted for review.', $t ), 'default' => 1 ),
			'email_admin_new_order' => array( 'tab' => 'email', 'section' => 'admin', 'type' => 'toggle', 'label' => __( 'New Order', $t ), 'desc' => __( 'Alert admins about new course orders.', $t ), 'default' => 1 ),
			'email_admin_withdraw' => array( 'tab' => 'email', 'section' => 'admin', 'type' => 'toggle', 'label' => __( 'Withdraw Request', $t ), 'desc' => __( 'Alert admins when an instructor requests a withdrawal.', $t ), 'default' => 1 ),
			'email_cron_enable' => array( 'tab' => 'email', 'section' => 'cron', 'type' => 'toggle', 'label' => __( 'Enable Email Cron', $t ), 'desc' => __( 'Send bulk email (announcements, manual mail) in background batches.', $t ), 'default' => 1 ),
			'email_cron_interval' => array( 'tab' => 'email', 'section' => 'cron', 'type' => 'select', 'label' => __( 'Cron Interval', $t ), 'desc' => __( 'How often queued batches are processed.', $t ), 'default' => '60', 'choices' => array( '30' => __( 'Every 30 seconds', $t ), '60' => __( 'Every minute', $t ), '300' => __( 'Every 5 minutes', $t ), '900' => __( 'Every 15 minutes', $t ), '3600' => __( 'Every hour', $t ) ) ),
			'emails_per_batch' => array( 'tab' => 'email', 'section' => 'cron', 'type' => 'number', 'label' => __( 'Emails Per Batch', $t ), 'desc' => __( 'Messages sent per cron batch.', $t ), 'default' => 25, 'min' => 1, 'max' => 500 ),

			// ---------------- Notifications ----------------
			'notif_matrix' => array( 'tab' => 'notifications', 'section' => 'matrix', 'type' => 'custom', 'custom' => 'notif_matrix', 'label' => __( 'Events', $t ), 'desc' => __( 'On-site notifications appear in the bell on the dashboard and player. Push notifications are coming soon.', $t ), 'default' => self::default_notif_matrix() ),

			// ---------------- Authentication ----------------
			'student_registration' => array( 'tab' => 'authentication', 'section' => 'login', 'type' => 'toggle', 'label' => __( 'Enable Student Registration', $t ), 'desc' => __( 'Allow visitors to create student accounts.', $t ), 'default' => 1 ),
			'require_email_verification' => array( 'tab' => 'authentication', 'section' => 'login', 'type' => 'toggle', 'label' => __( 'Require Email Verification', $t ), 'desc' => __( 'New accounts must click a verification link sent to their email before they can sign in. Social sign-ups with a provider-verified email count as verified.', $t ), 'default' => 1 ),
			'verification_expiry_hours' => array( 'tab' => 'authentication', 'section' => 'login', 'type' => 'number', 'label' => __( 'Verification Link Expiry', $t ), 'desc' => __( 'How long a verification link stays valid.', $t ), 'default' => 48, 'min' => 1, 'max' => 720, 'suffix' => __( 'hours', $t ) ),
			'verification_purge_days' => array( 'tab' => 'authentication', 'section' => 'login', 'type' => 'number', 'label' => __( 'Delete Unverified Accounts After', $t ), 'desc' => __( 'Daily cleanup removes email-registration accounts that never verified and have no enrollments or orders (0 = never delete).', $t ), 'default' => 7, 'min' => 0, 'max' => 365, 'suffix' => __( 'days', $t ) ),
			'instructor_registration' => array( 'tab' => 'authentication', 'section' => 'login', 'type' => 'toggle', 'label' => __( 'Enable Instructor Registration', $t ), 'desc' => __( 'Allow instructor applications (also needs Marketplace on).', $t ), 'default' => 1 ),
			'auto_approve_instructors' => array( 'tab' => 'authentication', 'section' => 'login', 'type' => 'toggle', 'label' => __( 'Auto Approve Instructors', $t ), 'desc' => __( 'Approve instructor applications instantly instead of manual review.', $t ), 'default' => 0 ),
			'login_page' => array( 'tab' => 'authentication', 'section' => 'login', 'type' => 'page_select', 'label' => __( 'Login Page', $t ), 'desc' => __( 'Page with the login form (login links point here).', $t ), 'default' => 0 ),
			'registration_page' => array( 'tab' => 'authentication', 'section' => 'login', 'type' => 'page_select', 'label' => __( 'Registration Page', $t ), 'desc' => __( 'Page with the registration form.', $t ), 'default' => 0 ),
			'redirect_after_login' => array( 'tab' => 'authentication', 'section' => 'login', 'type' => 'text', 'label' => __( 'Redirect After Login', $t ), 'desc' => __( 'Path students land on after login (e.g. /dashboard/).', $t ), 'default' => '/dashboard/' ),
			'social_google_enabled' => array( 'tab' => 'authentication', 'section' => 'social', 'type' => 'toggle', 'label' => __( 'Enable Google Login', $t ), 'desc' => __( 'Show “Continue with Google” on login and registration.', $t ), 'default' => 1 ),
			'social_google_client_id' => array( 'tab' => 'authentication', 'section' => 'social', 'type' => 'text', 'label' => __( 'Google Client ID', $t ), 'desc' => __( 'OAuth client ID from Google Cloud (redirect URI shown in the Social Login guide).', $t ), 'default' => '' ),
			'social_google_secret' => array( 'tab' => 'authentication', 'section' => 'social', 'type' => 'secret', 'label' => __( 'Google Client Secret', $t ), 'desc' => __( 'Leave blank to keep the saved secret.', $t ), 'default' => '' ),
			'social_facebook_enabled' => array( 'tab' => 'authentication', 'section' => 'social', 'type' => 'toggle', 'label' => __( 'Enable Facebook Login', $t ), 'desc' => __( 'Show “Continue with Facebook” on login and registration.', $t ), 'default' => 1 ),
			'social_facebook_app_id' => array( 'tab' => 'authentication', 'section' => 'social', 'type' => 'text', 'label' => __( 'Facebook App ID', $t ), 'desc' => __( 'App ID from Meta for Developers.', $t ), 'default' => '' ),
			'social_facebook_secret' => array( 'tab' => 'authentication', 'section' => 'social', 'type' => 'secret', 'label' => __( 'Facebook App Secret', $t ), 'desc' => __( 'Leave blank to keep the saved secret.', $t ), 'default' => '' ),
			'social_allow_admin' => array( 'tab' => 'authentication', 'section' => 'social', 'type' => 'toggle', 'label' => __( 'Allow Admin Social Sign-In', $t ), 'desc' => __( 'Let administrator accounts sign in with Google/Facebook (keep 2-Step Verification strong on those accounts).', $t ), 'default' => 0 ),
			'social_show_login' => array( 'tab' => 'authentication', 'section' => 'social', 'type' => 'toggle', 'label' => __( 'Show on Login Page', $t ), 'desc' => __( 'Show social buttons on the branded login screen.', $t ), 'default' => 1 ),
			'social_show_register' => array( 'tab' => 'authentication', 'section' => 'social', 'type' => 'toggle', 'label' => __( 'Show on Registration Page', $t ), 'desc' => __( 'Show social buttons on registration.', $t ), 'default' => 1 ),
			'social_show_frontend' => array( 'tab' => 'authentication', 'section' => 'social', 'type' => 'toggle', 'label' => __( 'Show on Frontend Login', $t ), 'desc' => __( 'Show social buttons on the frontend /login/ page.', $t ), 'default' => 1 ),
			'social_use_avatar' => array( 'tab' => 'authentication', 'section' => 'social', 'type' => 'toggle', 'label' => __( 'Import Social Avatar', $t ), 'desc' => __( 'Use the Google/Facebook profile photo for new accounts.', $t ), 'default' => 1 ),
			'social_welcome_email' => array( 'tab' => 'authentication', 'section' => 'social', 'type' => 'toggle', 'label' => __( 'Welcome Email for Social Sign-Ups', $t ), 'desc' => __( 'Email new social accounts a set-password link.', $t ), 'default' => 1 ),
			'password_min_length' => array( 'tab' => 'authentication', 'section' => 'password', 'type' => 'number', 'label' => __( 'Minimum Password Length', $t ), 'desc' => __( 'Enforced on registration and password reset.', $t ), 'default' => 8, 'min' => 6, 'max' => 64, 'suffix' => __( 'characters', $t ) ),
			'password_strong' => array( 'tab' => 'authentication', 'section' => 'password', 'type' => 'toggle', 'label' => __( 'Require Strong Password', $t ), 'desc' => __( 'Require a mix of upper/lowercase, numbers and symbols.', $t ), 'default' => 0 ),
			'password_expiry_days' => array( 'tab' => 'authentication', 'section' => 'password', 'type' => 'number', 'label' => __( 'Password Expiry', $t ), 'desc' => __( 'Force a password change after this many days (0 = never).', $t ), 'default' => 0, 'min' => 0, 'max' => 3650, 'suffix' => __( 'days', $t ) ),
			'twofa_enable' => array( 'tab' => 'authentication', 'section' => 'twofa', 'type' => 'toggle', 'label' => __( 'Enable 2FA', $t ), 'desc' => __( 'Require a one-time code after password login (administrators and instructors).', $t ), 'default' => 0 ),
			'twofa_method' => array( 'tab' => 'authentication', 'section' => 'twofa', 'type' => 'select', 'label' => __( '2FA Method', $t ), 'desc' => __( 'How the one-time code is delivered.', $t ), 'default' => 'email', 'choices' => array( 'email' => __( 'Email code', $t ), 'authenticator' => __( 'Authenticator app (coming soon)', $t ) ) ),

			// ---------------- Certificate ----------------
			'cert_gallery' => array( 'tab' => 'certificate', 'section' => 'templates', 'type' => 'custom', 'custom' => 'cert_gallery', 'label' => __( 'Certificate Templates', $t ), 'desc' => '', 'default' => null ),
			'cert_enable' => array( 'tab' => 'certificate', 'section' => 'settings', 'type' => 'toggle', 'label' => __( 'Enable Certificates', $t ), 'desc' => __( 'Issue certificates on course completion.', $t ), 'default' => 1 ),
			'cert_verification' => array( 'tab' => 'certificate', 'section' => 'settings', 'type' => 'toggle', 'label' => __( 'Certificate Verification', $t ), 'desc' => __( 'Anyone with a certificate code can verify it publicly.', $t ), 'default' => 1 ),
			'cert_verification_page' => array( 'tab' => 'certificate', 'section' => 'settings', 'type' => 'page_select', 'label' => __( 'Verification Page', $t ), 'desc' => __( 'Page hosting the public certificate verifier (leave empty for the built-in /certificate/ pages).', $t ), 'default' => 0 ),
			'cert_qr' => array( 'tab' => 'certificate', 'section' => 'settings', 'type' => 'toggle', 'label' => __( 'Show QR Code', $t ), 'desc' => __( 'Print a QR code linking to the verification page on certificates.', $t ), 'default' => 1 ),
			'cert_template' => array( 'tab' => 'certificate', 'section' => 'settings', 'type' => 'select', 'label' => __( 'Default Certificate Template', $t ), 'desc' => __( 'Design used for new certificates and PDFs.', $t ), 'default' => 'classic', 'choices' => array( 'classic' => __( 'Classic', $t ), 'modern' => __( 'Modern', $t ), 'minimal' => __( 'Minimal', $t ), 'elegant' => __( 'Elegant', $t ) ) ),
			'cert_brand_name' => array( 'tab' => 'certificate', 'section' => 'settings', 'type' => 'text', 'label' => __( 'Brand Name', $t ), 'desc' => __( 'Name printed on certificates and emails.', $t ), 'default' => 'Skillzversity' ),
			'cert_signature' => array( 'tab' => 'certificate', 'section' => 'settings', 'type' => 'media', 'label' => __( 'Signature', $t ), 'desc' => __( 'Signature image printed on certificates.', $t ), 'default' => 0 ),
			'cert_signature_name' => array( 'tab' => 'certificate', 'section' => 'settings', 'type' => 'text', 'label' => __( 'Signature Name', $t ), 'desc' => __( 'Name under the signature line.', $t ), 'default' => '' ),
			'cert_signature_title' => array( 'tab' => 'certificate', 'section' => 'settings', 'type' => 'text', 'label' => __( 'Signature Title', $t ), 'desc' => __( 'Title under the signature name.', $t ), 'default' => '' ),
			'cert_show_logo' => array( 'tab' => 'certificate', 'section' => 'settings', 'type' => 'toggle', 'label' => __( 'Show Logo on Certificate', $t ), 'desc' => __( 'Print the Skillzversity logo lockup on certificates and PDFs.', $t ), 'default' => 1 ),

			// ---------------- License ----------------
			'license_card' => array( 'tab' => 'license', 'section' => 'license', 'type' => 'custom', 'custom' => 'license_card', 'label' => __( 'License', $t ), 'desc' => '', 'default' => null ),
		);
		return $fields;
	}

	public static function grade_calc_choices() {
		$t = 'skillzversity-lms';
		return array(
			'highest' => array( 'label' => __( 'Highest Grade', $t ), 'desc' => __( 'The best attempt counts.', $t ) ),
			'average' => array( 'label' => __( 'Average Grade', $t ), 'desc' => __( 'The average of all attempts counts.', $t ) ),
			'first'   => array( 'label' => __( 'First Attempt', $t ), 'desc' => __( 'Only the first attempt counts.', $t ) ),
			'last'    => array( 'label' => __( 'Last Attempt', $t ), 'desc' => __( 'Only the most recent attempt counts.', $t ) ),
		);
	}

	public static function currency_choices() {
		if ( function_exists( 'get_woocommerce_currencies' ) ) {
			$out = array();
			foreach ( get_woocommerce_currencies() as $code => $name ) {
				$out[ $code ] = $code . ' — ' . html_entity_decode( $name, ENT_QUOTES, 'UTF-8' );
			}
			return $out;
		}
		return array( 'USD' => 'USD — US Dollar', 'CAD' => 'CAD — Canadian Dollar', 'NGN' => 'NGN — Nigerian Naira', 'GBP' => 'GBP — Pound Sterling', 'EUR' => 'EUR — Euro' );
	}

	public static function default_page_features() {
		return array(
			array( 'key' => 'outcomes', 'visible' => 1 ),
			array( 'key' => 'curriculum', 'visible' => 1 ),
			array( 'key' => 'about', 'visible' => 1 ),
			array( 'key' => 'requirements', 'visible' => 1 ),
			array( 'key' => 'instructor', 'visible' => 1 ),
			array( 'key' => 'reviews', 'visible' => 1 ),
			array( 'key' => 'related', 'visible' => 1 ),
		);
	}

	public static function page_feature_labels() {
		$t = 'skillzversity-lms';
		return array(
			'outcomes'     => __( 'What You Will Learn', $t ),
			'curriculum'   => __( 'Course Curriculum', $t ),
			'about'        => __( 'About This Course', $t ),
			'requirements' => __( 'Requirements', $t ),
			'instructor'   => __( 'Meet Your Instructor', $t ),
			'reviews'      => __( 'Student Reviews', $t ),
			'related'      => __( 'You May Also Like', $t ),
		);
	}

	/** Course-builder fields controlled by the visibility matrix. */
	public static function builder_fields() {
		$t = 'skillzversity-lms';
		return array(
			'basics' => array(
				'label'  => __( 'Basics', $t ),
				'fields' => array(
					'title'       => __( 'Course Title', $t ),
					'short_desc'  => __( 'Short Description', $t ),
					'price'       => __( 'Price & Product', $t ),
					'level'       => __( 'Level', $t ),
					'category'    => __( 'Categories', $t ),
					'instructor'  => __( 'Instructor', $t ),
					'thumbnail'   => __( 'Featured Image', $t ),
				),
			),
			'curriculum' => array(
				'label'  => __( 'Curriculum', $t ),
				'fields' => array(
					'curriculum'    => __( 'Curriculum Builder', $t ),
					'lesson_video'  => __( 'Lesson Video URL', $t ),
					'lesson_type'   => __( 'Lesson Type', $t ),
					'lesson_attach' => __( 'Lesson Attachment', $t ),
					'quiz_builder'  => __( 'Quiz Builder', $t ),
				),
			),
			'additional' => array(
				'label'  => __( 'Additional', $t ),
				'fields' => array(
					'what_you_learn' => __( 'What You Will Learn', $t ),
					'requirements'   => __( 'Requirements', $t ),
					'excerpt'        => __( 'Excerpt', $t ),
				),
			),
		);
	}

	public static function default_builder_matrix() {
		$out = array();
		foreach ( self::builder_fields() as $group ) {
			foreach ( array_keys( $group['fields'] ) as $key ) {
				$out[ $key ] = array( 'admin' => 1, 'instructor' => 1 );
			}
		}
		// Instructors cannot reassign the instructor or the linked product by default.
		$out['instructor']['instructor'] = 0;
		$out['price']['instructor']      = 1;
		return $out;
	}

	public static function default_grade_scale() {
		return array(
			array( 'grade' => 'A', 'min' => 90, 'max' => 100 ),
			array( 'grade' => 'B', 'min' => 80, 'max' => 89 ),
			array( 'grade' => 'C', 'min' => 70, 'max' => 79 ),
			array( 'grade' => 'D', 'min' => 60, 'max' => 69 ),
			array( 'grade' => 'F', 'min' => 0, 'max' => 59 ),
		);
	}

	/** Letter grade for a percent using the configured scale. */
	public static function letter_grade( $percent ) {
		$scale = self::get( 'grade_scale', self::default_grade_scale() );
		if ( is_array( $scale ) ) {
			foreach ( $scale as $row ) {
				if ( $percent >= (float) $row['min'] && $percent <= (float) $row['max'] ) {
					return (string) $row['grade'];
				}
			}
			// Fractional gap (e.g. 89.5 with B 80-89 / A 90-100): fall back to
			// the highest band whose minimum the percent meets.
			$best = '';
			$best_min = -1.0;
			foreach ( $scale as $row ) {
				if ( $percent >= (float) $row['min'] && (float) $row['min'] > $best_min ) {
					$best_min = (float) $row['min'];
					$best = (string) $row['grade'];
				}
			}
			return $best;
		}
		return '';
	}

	public static function notif_events() {
		$t = 'skillzversity-lms';
		return array(
			'student' => array(
				'label'  => __( 'Student', $t ),
				'events' => array(
					'enrolled'           => __( 'Course Enrolled', $t ),
					'completed'          => __( 'Course Completed', $t ),
					'quiz_graded'        => __( 'Quiz Graded', $t ),
					'assignment_graded'  => __( 'Assignment Graded', $t ),
					'certificate_earned' => __( 'Certificate Earned', $t ),
					'announcement'       => __( 'Announcement Posted', $t ),
					'removed_from_course'=> __( 'Removed From Course', $t ),
				),
			),
			'instructor' => array(
				'label'  => __( 'Instructor', $t ),
				'events' => array(
					'new_enrolment' => __( 'New Enrolment', $t ),
					'new_review'    => __( 'New Review', $t ),
				),
			),
			'admin' => array(
				'label'  => __( 'Admin', $t ),
				'events' => array(
					'new_instructor' => __( 'New Instructor Registration', $t ),
				),
			),
		);
	}

	public static function default_notif_matrix() {
		$out = array();
		foreach ( self::notif_events() as $group ) {
			foreach ( array_keys( $group['events'] ) as $key ) {
				$out[ $key ] = array( 'onsite' => 1, 'push' => 0 );
			}
		}
		return $out;
	}

	public static function notif_enabled( $event ) {
		$matrix = self::get( 'notif_matrix', array() );
		return is_array( $matrix ) && ! empty( $matrix[ $event ]['onsite'] );
	}
}
