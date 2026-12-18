<?php
/**
 * Phase 2 (Workstream A) subscriptions: fixed-duration access passes.
 *
 * Plans are sv_plan posts linked to Woo products. Buying a plan grants
 * time-boxed access (no recurring billing; repurchase extends). Access is
 * enforced through the sv_lms_course_access filter applied inside
 * SV_Enrollment::is_enrolled(), plus expires_at on subscription-sourced
 * enrollment rows.
 *
 * Loader: require this file, then call SV_P2_Subscriptions::register().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Subscriptions {

	const CRON_HOOK = 'sv_p2_subscription_daily';

	/** @var array<int,array> per-request has_access cache keyed "user:course" */
	private static $access_cache = array();

	public static function register() {
		add_action( 'init', array( __CLASS__, 'register_plan_cpt' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 11 );
		add_action( 'admin_post_sv_p2_plan_save', array( __CLASS__, 'plan_save' ) );
		add_action( 'admin_post_sv_p2_plan_delete', array( __CLASS__, 'plan_delete' ) );
		add_action( 'admin_post_sv_p2_sub_action', array( __CLASS__, 'sub_action' ) );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_order_paid' ), 20, 1 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_order_paid' ), 20, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_order_paid' ), 20, 1 );
		add_filter( 'sv_lms_course_access', array( __CLASS__, 'filter_course_access' ), 10, 3 );
		// Settings enforcement (Subscriptions tab): cancel / early renewal /
		// membership-only / free plans.
		add_action( 'admin_post_sv_p2_student_cancel_sub', array( __CLASS__, 'student_cancel_sub' ) );
		add_action( 'admin_post_sv_p2_free_plan_claim', array( __CLASS__, 'free_plan_claim' ) );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'validate_add_to_cart' ), 10, 5 );
		add_filter( 'woocommerce_get_price_html', array( __CLASS__, 'membership_price_html' ), 20, 2 );
		add_filter( 'woocommerce_payment_complete_order_status', array( __CLASS__, 'free_plan_order_status' ), 10, 3 );
		add_shortcode( 'sv_my_subscription', array( __CLASS__, 'shortcode_my_subscription' ) );
		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'account_dashboard_section' ), 20 );
		add_action( self::CRON_HOOK, array( __CLASS__, 'daily_check' ) );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public static function register_plan_cpt() {
		register_post_type( 'sv_plan', array(
			'labels'       => array(
				'name'          => __( 'Subscription Plans', 'skillzversity-lms' ),
				'singular_name' => __( 'Subscription Plan', 'skillzversity-lms' ),
			),
			'public'       => false,
			'show_ui'      => false,
			'show_in_rest' => false,
			'supports'     => array( 'title', 'editor' ),
		) );
	}

	public static function menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Subscription Plans', 'skillzversity-lms' ), __( 'Subscription Plans', 'skillzversity-lms' ), 'manage_options', 'sv-p2-plans', array( __CLASS__, 'page_plans' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Subscriptions', 'skillzversity-lms' ), __( 'Subscriptions', 'skillzversity-lms' ), 'sv_view_financial_reports', 'sv-p2-subscriptions', array( __CLASS__, 'page_subscriptions' ) );
	}

	// =====================================================================
	// Plan model
	// =====================================================================

	public static function plan_duration( $plan_id ) {
		return max( 1, (int) get_post_meta( $plan_id, '_sv_plan_duration_days', true ) );
	}

	public static function plan_price( $plan_id ) {
		return (float) get_post_meta( $plan_id, '_sv_plan_price', true );
	}

	public static function plan_all_access( $plan_id ) {
		return (bool) get_post_meta( $plan_id, '_sv_plan_all_access', true );
	}

	/** @return int[] */
	public static function plan_courses( $plan_id ) {
		return array_values( array_filter( array_map( 'absint', (array) get_post_meta( $plan_id, '_sv_plan_course_ids', true ) ) ) );
	}

	public static function plan_product_id( $plan_id ) {
		return (int) get_post_meta( $plan_id, '_sv_plan_product_id', true );
	}

	/** @return int[] course IDs this plan currently grants (all published when all-access). */
	public static function plan_granted_course_ids( $plan_id ) {
		if ( self::plan_all_access( $plan_id ) ) {
			return array_map( static function ( $c ) { return (int) $c->ID; }, SV_P2A_Core::all_courses() );
		}
		return self::plan_courses( $plan_id );
	}

	/** Create/update a plan + its Woo product. Returns plan ID|WP_Error. */
	public static function save_plan( $data ) {
		$plan_id = isset( $data['plan_id'] ) ? absint( $data['plan_id'] ) : 0;
		$name = isset( $data['name'] ) ? sanitize_text_field( $data['name'] ) : '';
		if ( $name === '' ) {
			return new WP_Error( 'sv_plan_name', __( 'Enter a plan name.', 'skillzversity-lms' ) );
		}
		$all_access = ! empty( $data['all_access'] );
		$course_ids = isset( $data['course_ids'] ) ? array_values( array_filter( array_map( 'absint', (array) $data['course_ids'] ) ) ) : array();
		if ( ! $all_access && empty( $course_ids ) ) {
			return new WP_Error( 'sv_plan_courses', __( 'Select at least one course, or enable all-access.', 'skillzversity-lms' ) );
		}
		$price = isset( $data['price'] ) ? max( 0, (float) $data['price'] ) : 0;
		$duration = isset( $data['duration_days'] ) ? max( 1, absint( $data['duration_days'] ) ) : 30;
		$post_data = array(
			'post_type'    => 'sv_plan',
			'post_status'  => 'publish',
			'post_title'   => $name,
			'post_content' => isset( $data['description'] ) ? sanitize_textarea_field( $data['description'] ) : '',
		);
		if ( $plan_id ) {
			$post_data['ID'] = $plan_id;
			$saved = wp_update_post( $post_data, true );
		} else {
			$saved = wp_insert_post( $post_data, true );
		}
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$plan_id = (int) $saved;
		update_post_meta( $plan_id, '_sv_plan_price', $price );
		update_post_meta( $plan_id, '_sv_plan_duration_days', $duration );
		update_post_meta( $plan_id, '_sv_plan_all_access', $all_access ? 1 : 0 );
		update_post_meta( $plan_id, '_sv_plan_course_ids', $course_ids );

		$product_id = isset( $data['product_id'] ) ? absint( $data['product_id'] ) : self::plan_product_id( $plan_id );
		$product_id = SV_P2A_Core::sync_product( $product_id, $name, $price, '_sv_plan_id', $plan_id );
		if ( $product_id ) {
			update_post_meta( $plan_id, '_sv_plan_product_id', $product_id );
		}
		return $plan_id;
	}

	// =====================================================================
	// Access
	// =====================================================================

	/**
	 * Does the user hold an active (unexpired) subscription covering this course?
	 * Public API for the enrollment layer and other Phase 2 workstreams.
	 */
	public static function has_access( $user_id, $course_id ) {
		$user_id = (int) $user_id;
		$course_id = (int) $course_id;
		if ( ! $user_id || ! $course_id ) {
			return false;
		}
		$key = $user_id . ':' . $course_id;
		if ( isset( self::$access_cache[ $key ] ) ) {
			return self::$access_cache[ $key ];
		}
		global $wpdb;
		$table = SV_DB::table( 'subscriptions' );
		$plan_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT plan_id FROM {$table} WHERE user_id = %d AND status = 'active' AND expires_at > %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$user_id,
			current_time( 'mysql' )
		) );
		$access = false;
		foreach ( (array) $plan_ids as $plan_id ) {
			$plan_id = (int) $plan_id;
			if ( self::plan_all_access( $plan_id ) || in_array( $course_id, self::plan_courses( $plan_id ), true ) ) {
				$access = true;
				break;
			}
		}
		self::$access_cache[ $key ] = $access;
		return $access;
	}

	/** sv_lms_course_access filter: subscription access can grant, never revoke a permanent enrollment. */
	public static function filter_course_access( $access, $user_id, $course_id ) {
		if ( $access ) {
			return true;
		}
		return self::has_access( $user_id, $course_id );
	}

	/** @return object[] */
	public static function get_user_subscriptions( $user_id ) {
		global $wpdb;
		$table = SV_DB::table( 'subscriptions' );
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE user_id = %d ORDER BY expires_at DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id
		) );
	}

	/** Active subscription row for user+plan, or null. */
	public static function active_subscription( $user_id, $plan_id ) {
		global $wpdb;
		$table = SV_DB::table( 'subscriptions' );
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE user_id = %d AND plan_id = %d AND status = 'active' ORDER BY expires_at DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id,
			(int) $plan_id
		) );
	}

	// =====================================================================
	// Granting
	// =====================================================================

	/**
	 * Grant (or extend) a subscription pass and enroll into covered courses
	 * with matching expiry. Returns the subscription row ID.
	 */
	public static function grant_subscription( $user_id, $plan_id, $order_id = 0 ) {
		global $wpdb;
		$table = SV_DB::table( 'subscriptions' );
		$duration = self::plan_duration( $plan_id );
		$now = current_time( 'mysql' );
		$existing = self::active_subscription( $user_id, $plan_id );

		if ( $existing && strtotime( $existing->expires_at ) > strtotime( $now ) ) {
			$expires = date( 'Y-m-d H:i:s', strtotime( $existing->expires_at . ' +' . $duration . ' days' ) ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
			$wpdb->update( $table, array(
				'expires_at'       => $expires,
				'order_id'         => (int) $order_id,
				'reminder_3d_sent' => 0,
				'reminder_0d_sent' => 0,
			), array( 'id' => (int) $existing->id ), array( '%s', '%d', '%d', '%d' ), array( '%d' ) );
			$sub_id = (int) $existing->id;
		} else {
			$expires = date( 'Y-m-d H:i:s', strtotime( $now . ' +' . $duration . ' days' ) ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
			$wpdb->insert( $table, array(
				'user_id'    => (int) $user_id,
				'plan_id'    => (int) $plan_id,
				'order_id'   => (int) $order_id,
				'status'     => 'active',
				'starts_at'  => $now,
				'expires_at' => $expires,
				'created_at' => $now,
			), array( '%d', '%d', '%d', '%s', '%s', '%s', '%s' ) );
			$sub_id = (int) $wpdb->insert_id;
		}

		foreach ( self::plan_granted_course_ids( $plan_id ) as $course_id ) {
			SV_P2A_Core::enroll_with_expiry( $user_id, $course_id, 'subscription', $expires );
		}
		self::$access_cache = array();
		do_action( 'sv_subscription_granted', $user_id, $plan_id, $sub_id, $order_id );
		return $sub_id;
	}

	/** Cancel a pass: mark cancelled and immediately expire its subscription-sourced enrollments. */
	public static function cancel_subscription( $sub_id ) {
		global $wpdb;
		$table = SV_DB::table( 'subscriptions' );
		$sub = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $sub_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $sub ) {
			return false;
		}
		$now = current_time( 'mysql' );
		$wpdb->update( $table, array( 'status' => 'cancelled', 'expires_at' => $now ), array( 'id' => (int) $sub_id ), array( '%s', '%s' ), array( '%d' ) );
		$enr = SV_DB::table( 'enrollments' );
		foreach ( self::plan_granted_course_ids( (int) $sub->plan_id ) as $course_id ) {
			$wpdb->update( $enr, array( 'expires_at' => $now ), array( 'user_id' => (int) $sub->user_id, 'course_id' => $course_id, 'source' => 'subscription' ), array( '%s' ), array( '%d', '%d', '%s' ) );
		}
		self::$access_cache = array();
		return true;
	}

	/** Extend a pass by N days (admin goodwill / manual renewal). */
	public static function extend_subscription( $sub_id, $days ) {
		global $wpdb;
		$table = SV_DB::table( 'subscriptions' );
		$sub = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $sub_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $sub ) {
			return false;
		}
		$base = max( strtotime( $sub->expires_at ), strtotime( current_time( 'mysql' ) ) );
		$expires = date( 'Y-m-d H:i:s', $base + ( (int) $days * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
		$wpdb->update( $table, array(
			'status'           => 'active',
			'expires_at'       => $expires,
			'reminder_3d_sent' => 0,
			'reminder_0d_sent' => 0,
		), array( 'id' => (int) $sub_id ), array( '%s', '%s', '%d', '%d' ), array( '%d' ) );
		foreach ( self::plan_granted_course_ids( (int) $sub->plan_id ) as $course_id ) {
			SV_P2A_Core::enroll_with_expiry( (int) $sub->user_id, $course_id, 'subscription', $expires );
		}
		self::$access_cache = array();
		return true;
	}

	public static function on_order_paid( $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order || ! $order->get_user_id() ) {
			return;
		}
		$changed = false;
		foreach ( $order->get_items() as $item ) {
			$plan_id = (int) get_post_meta( $item->get_product_id(), '_sv_plan_id', true );
			if ( ! $plan_id ) {
				continue;
			}
			if ( $order->get_meta( '_sv_p2_sub_done_' . $plan_id ) ) {
				continue;
			}
			self::grant_subscription( (int) $order->get_user_id(), $plan_id, (int) $order_id );
			$order->update_meta_data( '_sv_p2_sub_done_' . $plan_id, 1 );
			$changed = true;
		}
		if ( $changed ) {
			$order->save();
		}
	}

	// =====================================================================
	// Settings enforcement (Subscriptions tab)
	// =====================================================================

	private static function setting_bool( $key, $default = false ) {
		if ( class_exists( 'SV_Settings' ) ) {
			return SV_Settings::bool( $key, $default );
		}
		return (bool) $default;
	}

	/** Pricing page URL for membership prompts. */
	public static function pricing_url() {
		$page_id = class_exists( 'SV_Settings' ) ? (int) SV_Settings::get( 'pricing_page', 0 ) : 0;
		if ( $page_id ) {
			$url = get_permalink( $page_id );
			if ( $url ) {
				return $url;
			}
		}
		$page = get_page_by_path( 'membership-pricing' );
		return $page ? get_permalink( $page ) : home_url( '/' );
	}

	private static function plan_id_for_product( $product_id ) {
		$plan_id = (int) get_post_meta( $product_id, '_sv_plan_id', true );
		if ( ! $plan_id && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product && $product->get_parent_id() ) {
				$plan_id = (int) get_post_meta( $product->get_parent_id(), '_sv_plan_id', true );
			}
		}
		return $plan_id;
	}

	/** Active (unexpired) pass row for user+plan, or null. */
	private static function live_subscription( $user_id, $plan_id ) {
		$sub = self::active_subscription( $user_id, $plan_id );
		if ( $sub && strtotime( $sub->expires_at ) > strtotime( current_time( 'mysql' ) ) ) {
			return $sub;
		}
		return null;
	}

	/**
	 * Add-to-cart gates:
	 *  - early renewal off → a plan the student already holds cannot be
	 *    bought again until it expires;
	 *  - membership-only on → paid course products cannot be bought
	 *    directly (membership plans still can).
	 */
	public static function validate_add_to_cart( $passed, $product_id, $quantity, $variation_id = 0, $variations = array() ) {
		if ( ! $passed ) {
			return $passed;
		}
		$plan_id = self::plan_id_for_product( $product_id );
		if ( ! $plan_id && $variation_id ) {
			$plan_id = self::plan_id_for_product( $variation_id );
		}
		if ( $plan_id ) {
			if ( is_user_logged_in() && ! self::setting_bool( 'subs_early_renewal', true ) && self::live_subscription( get_current_user_id(), $plan_id ) ) {
				wc_add_notice( __( 'You already have an active membership. You can renew once it expires.', 'skillzversity-lms' ), 'error' );
				return false;
			}
			return $passed;
		}

		if ( self::setting_bool( 'subs_membership_only' ) && class_exists( 'SV_Enrollment' ) ) {
			$course_id = SV_Enrollment::course_for_product( $product_id );
			if ( ! $course_id && $variation_id ) {
				$course_id = SV_Enrollment::course_for_product( $variation_id );
			}
			if ( $course_id ) {
				$price = 0;
				if ( function_exists( 'wc_get_product' ) ) {
					$product = wc_get_product( $variation_id ? $variation_id : $product_id );
					$price   = $product ? (float) $product->get_price() : 0;
				}
				if ( $price > 0 ) {
					wc_add_notice( sprintf(
						/* translators: %s: pricing page URL */
						__( 'This course is available through a membership plan. <a href="%s">View membership plans</a>', 'skillzversity-lms' ),
						esc_url( self::pricing_url() )
					), 'error' );
					return false;
				}
			}
		}
		return $passed;
	}

	/** Membership-only mode: paid course prices become a membership prompt. */
	public static function membership_price_html( $price_html, $product ) {
		if ( is_admin() || ! self::setting_bool( 'subs_membership_only' ) || ! $product || ! class_exists( 'SV_Enrollment' ) ) {
			return $price_html;
		}
		$course_id = SV_Enrollment::course_for_product( $product->get_id() );
		if ( ! $course_id && $product->get_parent_id() ) {
			$course_id = SV_Enrollment::course_for_product( $product->get_parent_id() );
		}
		if ( ! $course_id || (float) $product->get_price() <= 0 ) {
			return $price_html;
		}
		return '<span class="sv-membership-price">' . esc_html__( 'Included with membership', 'skillzversity-lms' ) . '</span> '
			. '<a class="sv-membership-link" href="' . esc_url( self::pricing_url() ) . '">' . esc_html__( 'View plans', 'skillzversity-lms' ) . '</a>';
	}

	/** Zero-total orders containing a free plan complete immediately. */
	public static function free_plan_order_status( $status, $order_id, $order ) {
		if ( ! self::setting_bool( 'subs_skip_payment_free', true ) || ! $order || (float) $order->get_total() > 0 ) {
			return $status;
		}
		foreach ( $order->get_items() as $item ) {
			$plan_id = self::plan_id_for_product( $item->get_product_id() );
			if ( $plan_id && self::plan_price( $plan_id ) <= 0 ) {
				return 'completed';
			}
		}
		return $status;
	}

	private static function redirect_with_notice( $message ) {
		$referer = wp_get_referer() ? wp_get_referer() : home_url( '/' );
		wp_safe_redirect( add_query_arg( 'sv_sub_notice', rawurlencode( $message ), $referer ) );
		exit;
	}

	/** Student self-service cancel (gated by subs_cancel_anytime). */
	public static function student_cancel_sub() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Please log in first.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_student_cancel' );
		if ( ! self::setting_bool( 'subs_cancel_anytime', true ) ) {
			self::redirect_with_notice( __( 'Subscription cancellation is currently disabled. Please contact support if you need help with your membership.', 'skillzversity-lms' ) );
		}
		$sub_id = isset( $_POST['sub_id'] ) ? absint( $_POST['sub_id'] ) : 0;
		global $wpdb;
		$table = SV_DB::table( 'subscriptions' );
		$sub   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $sub_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $sub || (int) $sub->user_id !== get_current_user_id() ) {
			self::redirect_with_notice( __( 'Subscription not found.', 'skillzversity-lms' ) );
		}
		self::cancel_subscription( $sub_id );
		self::redirect_with_notice( __( 'Your subscription has been cancelled. Membership course access has ended.', 'skillzversity-lms' ) );
	}

	/** Instant free-plan activation (gated by subs_skip_payment_free). */
	public static function free_plan_claim() {
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Please log in first.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_free_plan_claim' );
		$plan_id = isset( $_POST['plan_id'] ) ? absint( $_POST['plan_id'] ) : 0;
		$plan    = $plan_id ? get_post( $plan_id ) : null;
		if ( ! $plan || 'sv_plan' !== $plan->post_type || 'publish' !== $plan->post_status ) {
			self::redirect_with_notice( __( 'That plan is not available.', 'skillzversity-lms' ) );
		}
		if ( ! self::setting_bool( 'subs_skip_payment_free', true ) || self::plan_price( $plan_id ) > 0 ) {
			self::redirect_with_notice( __( 'This plan is activated through checkout.', 'skillzversity-lms' ) );
		}
		if ( ! self::setting_bool( 'subs_early_renewal', true ) && self::live_subscription( get_current_user_id(), $plan_id ) ) {
			self::redirect_with_notice( __( 'You already have an active membership. You can renew once it expires.', 'skillzversity-lms' ) );
		}
		self::grant_subscription( get_current_user_id(), $plan_id, 0 );
		self::redirect_with_notice( __( 'Your free membership is active. Enjoy your courses!', 'skillzversity-lms' ) );
	}

	// =====================================================================
	// Cron: expiry + reminders
	// =====================================================================

	public static function daily_check() {
		self::$access_cache = array();
		global $wpdb;
		$table = SV_DB::table( 'subscriptions' );
		$now = current_time( 'mysql' );
		$today = current_time( 'Y-m-d' );
		$in_3_days = date( 'Y-m-d', strtotime( $today . ' +3 days' ) ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date

		// Mark lapsed passes expired (access already denied via expires_at checks).
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'expired' WHERE status = 'active' AND expires_at <= %s", $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		// 3-day reminders.
		$soon = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE status = 'active' AND reminder_3d_sent = 0 AND DATE(expires_at) BETWEEN %s AND %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$today,
			$in_3_days
		) );
		foreach ( (array) $soon as $sub ) {
			self::send_reminder( $sub, false );
			$wpdb->update( $table, array( 'reminder_3d_sent' => 1 ), array( 'id' => (int) $sub->id ), array( '%d' ), array( '%d' ) );
		}

		// Expiry-day reminders.
		$today_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE status = 'active' AND reminder_0d_sent = 0 AND DATE(expires_at) = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$today
		) );
		foreach ( (array) $today_rows as $sub ) {
			self::send_reminder( $sub, true );
			$wpdb->update( $table, array( 'reminder_0d_sent' => 1 ), array( 'id' => (int) $sub->id ), array( '%d' ), array( '%d' ) );
		}
	}

	private static function send_reminder( $sub, $is_expiry_day ) {
		$user = get_userdata( (int) $sub->user_id );
		if ( ! $user ) {
			return;
		}
		$plan_name = get_the_title( $sub->plan_id );
		$product_id = self::plan_product_id( (int) $sub->plan_id );
		$renew_url = $product_id && function_exists( 'wc_get_cart_url' ) ? add_query_arg( 'add-to-cart', $product_id, wc_get_cart_url() ) : home_url( '/' );
		if ( $is_expiry_day ) {
			$subject = sprintf( __( 'Your %s pass expires today', 'skillzversity-lms' ), $plan_name );
			$body = sprintf(
				__( "Hi %s,\n\nYour \"%s\" access pass expires today (%s). Your course progress is saved — renew any time to pick up where you left off.\n\nRenew here: %s\n\n— Skillzversity", 'skillzversity-lms' ),
				$user->display_name,
				$plan_name,
				SV_P2A_Core::fmt_date( $sub->expires_at ),
				$renew_url
			);
		} else {
			$subject = sprintf( __( 'Your %s pass expires in 3 days', 'skillzversity-lms' ), $plan_name );
			$body = sprintf(
				__( "Hi %s,\n\nYour \"%s\" access pass expires on %s (in about 3 days). Renew now and the extra time is added to your current pass — no gap in access.\n\nRenew here: %s\n\n— Skillzversity", 'skillzversity-lms' ),
				$user->display_name,
				$plan_name,
				SV_P2A_Core::fmt_date( $sub->expires_at ),
				$renew_url
			);
		}
		SV_P2A_Core::send_mail( $user->user_email, $subject, $body );
	}

	// =====================================================================
	// Student views
	// =====================================================================

	public static function shortcode_my_subscription() {
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( 'Please log in to view your subscription.', 'skillzversity-lms' ) . ' <a href="' . esc_url( wp_login_url( get_permalink() ) ) . '">' . esc_html__( 'Log in', 'skillzversity-lms' ) . '</a></p>';
		}
		ob_start();
		self::render_my_subscription( get_current_user_id() );
		return ob_get_clean();
	}

	public static function account_dashboard_section() {
		if ( ! is_user_logged_in() ) {
			return;
		}
		echo '<h3>' . esc_html__( 'My subscription', 'skillzversity-lms' ) . '</h3>';
		self::render_my_subscription( get_current_user_id() );
	}

	private static function render_my_subscription( $user_id ) {
		if ( isset( $_GET['sv_sub_notice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice.
			echo '<p class="sv-notice">' . esc_html( sanitize_text_field( wp_unslash( $_GET['sv_sub_notice'] ) ) ) . '</p>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		$subs = self::get_user_subscriptions( $user_id );
		$now = strtotime( current_time( 'mysql' ) );
		if ( empty( $subs ) ) {
			echo '<p>' . esc_html__( 'You do not have an active subscription pass yet.', 'skillzversity-lms' ) . '</p>';
		} else {
			echo '<table class="sv-subscription-table"><thead><tr><th>' . esc_html__( 'Plan', 'skillzversity-lms' ) . '</th><th>' . esc_html__( 'Status', 'skillzversity-lms' ) . '</th><th>' . esc_html__( 'Expires', 'skillzversity-lms' ) . '</th><th>' . esc_html__( 'Time left', 'skillzversity-lms' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $subs as $sub ) {
				$active = $sub->status === 'active' && strtotime( $sub->expires_at ) > $now;
				$days = $active ? max( 0, (int) ceil( ( strtotime( $sub->expires_at ) - $now ) / DAY_IN_SECONDS ) ) : 0;
				$product_id = self::plan_product_id( (int) $sub->plan_id );
				echo '<tr>';
				echo '<td>' . esc_html( get_the_title( $sub->plan_id ) ) . '</td>';
				echo '<td>' . esc_html( $active ? __( 'Active', 'skillzversity-lms' ) : __( 'Expired', 'skillzversity-lms' ) ) . '</td>';
				echo '<td>' . esc_html( SV_P2A_Core::fmt_date( $sub->expires_at ) ) . '</td>';
				echo '<td>' . esc_html( $active ? sprintf( _n( '%d day', '%d days', $days, 'skillzversity-lms' ), $days ) : '—' ) . '</td>';
				$actions = '';
				if ( $product_id ) {
					if ( $active && ! self::setting_bool( 'subs_early_renewal', true ) ) {
						$actions .= '<span>' . esc_html__( 'Renewal opens after expiry', 'skillzversity-lms' ) . '</span>';
					} else {
						$actions .= '<a class="button" href="' . esc_url( SV_P2A_Core::buy_url( $product_id ) ) . '">' . esc_html__( 'Renew', 'skillzversity-lms' ) . '</a>';
					}
				}
				if ( $active && self::setting_bool( 'subs_cancel_anytime', true ) ) {
					$actions .= ' <form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline" onsubmit="return confirm(\'' . esc_js( __( 'Cancel this subscription now? Membership course access ends immediately.', 'skillzversity-lms' ) ) . '\')">'
						. wp_nonce_field( 'sv_p2_student_cancel', '_wpnonce', true, false )
						. '<input type="hidden" name="action" value="sv_p2_student_cancel_sub">'
						. '<input type="hidden" name="sub_id" value="' . esc_attr( $sub->id ) . '">'
						. '<button type="submit" class="button" style="color:#b32d2e">' . esc_html__( 'Cancel', 'skillzversity-lms' ) . '</button></form>';
				}
				echo '<td>' . $actions . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts above.
				echo '</tr>';
			}
			echo '</tbody></table>';
		}
		$plans = get_posts( array( 'post_type' => 'sv_plan', 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		if ( ! empty( $plans ) ) {
			echo '<h4>' . esc_html__( 'Available passes', 'skillzversity-lms' ) . '</h4>';
			echo '<div class="sv-plans" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:16px;">';
			foreach ( $plans as $plan ) {
				$product_id = self::plan_product_id( $plan->ID );
				echo '<div class="sv-plan-card" style="border:1px solid #e2e2e2;border-radius:10px;padding:18px;">';
				echo '<h5>' . esc_html( $plan->post_title ) . '</h5>';
				echo '<p><strong>' . wp_kses_post( function_exists( 'wc_price' ) ? wc_price( function_exists( 'sv_mc_convert_base' ) ? sv_mc_convert_base( self::plan_price( $plan->ID ) ) : self::plan_price( $plan->ID ) ) : '' ) . '</strong> · ' . esc_html( sprintf( __( '%d days access', 'skillzversity-lms' ), self::plan_duration( $plan->ID ) ) ) . '</p>';
				echo '<p>' . esc_html( self::plan_all_access( $plan->ID ) ? __( 'All courses included.', 'skillzversity-lms' ) : sprintf( __( '%d courses included.', 'skillzversity-lms' ), count( self::plan_courses( $plan->ID ) ) ) ) . '</p>';
				$live = self::live_subscription( $user_id, $plan->ID );
				if ( $live && ! self::setting_bool( 'subs_early_renewal', true ) ) {
					echo '<p><button type="button" class="button" disabled>' . esc_html__( 'Active', 'skillzversity-lms' ) . '</button></p>';
				} elseif ( self::plan_price( $plan->ID ) <= 0 && self::setting_bool( 'subs_skip_payment_free', true ) ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
						. wp_nonce_field( 'sv_free_plan_claim', '_wpnonce', true, false )
						. '<input type="hidden" name="action" value="sv_p2_free_plan_claim">'
						. '<input type="hidden" name="plan_id" value="' . esc_attr( $plan->ID ) . '">'
						. '<button type="submit" class="button">' . esc_html__( 'Get free plan', 'skillzversity-lms' ) . '</button></form>';
				} elseif ( $product_id ) {
					echo '<p><a class="button" href="' . esc_url( SV_P2A_Core::buy_url( $product_id ) ) . '">' . esc_html__( 'Buy pass', 'skillzversity-lms' ) . '</a></p>';
				}
				echo '</div>';
			}
			echo '</div>';
		}
	}

	// =====================================================================
	// Admin: plans
	// =====================================================================

	public static function page_plans() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$edit_id = isset( $_GET['plan_id'] ) ? absint( $_GET['plan_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit = $edit_id ? get_post( $edit_id ) : null;
		if ( $edit && $edit->post_type !== 'sv_plan' ) {
			$edit = null;
		}
		$plans = get_posts( array( 'post_type' => 'sv_plan', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		$courses = SV_P2A_Core::all_courses();
		$edit_courses = $edit ? self::plan_courses( $edit->ID ) : array();
		global $wpdb;
		$sub_table = SV_DB::table( 'subscriptions' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Subscription Plans', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2A_Core::notice_from_query(); ?>
			<p><?php esc_html_e( 'Fixed-duration access passes (no recurring billing). Buying a plan enrolls the student in the covered courses until the pass expires; buying again extends the pass. Show passes to students with the [sv_my_subscription] shortcode — they also appear on the WooCommerce My Account dashboard.', 'skillzversity-lms' ); ?></p>
			<h2><?php echo esc_html( $edit ? __( 'Edit plan', 'skillzversity-lms' ) : __( 'Create plan', 'skillzversity-lms' ) ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sv_p2_plan_save' ); ?>
				<input type="hidden" name="action" value="sv_p2_plan_save">
				<input type="hidden" name="plan_id" value="<?php echo esc_attr( $edit ? $edit->ID : 0 ); ?>">
				<table class="form-table">
					<tr><th><label for="sv_p2_plan_name"><?php esc_html_e( 'Name', 'skillzversity-lms' ); ?></label></th>
					<td><input id="sv_p2_plan_name" type="text" name="name" class="regular-text" required value="<?php echo esc_attr( $edit ? $edit->post_title : '' ); ?>"></td></tr>
					<tr><th><label for="sv_p2_plan_price"><?php esc_html_e( 'Price', 'skillzversity-lms' ); ?></label></th>
					<td><input id="sv_p2_plan_price" type="number" step="0.01" min="0" name="price" class="small-text" value="<?php echo esc_attr( $edit ? self::plan_price( $edit->ID ) : '' ); ?>"> <?php echo esc_html( function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '' ); ?></td></tr>
					<tr><th><label for="sv_p2_plan_duration"><?php esc_html_e( 'Duration (days)', 'skillzversity-lms' ); ?></label></th>
					<td><input id="sv_p2_plan_duration" type="number" min="1" step="1" name="duration_days" class="small-text" value="<?php echo esc_attr( $edit ? self::plan_duration( $edit->ID ) : 30 ); ?>"></td></tr>
					<tr><th><label for="sv_p2_plan_desc"><?php esc_html_e( 'Description', 'skillzversity-lms' ); ?></label></th>
					<td><textarea id="sv_p2_plan_desc" name="description" class="large-text" rows="3"><?php echo esc_textarea( $edit ? $edit->post_content : '' ); ?></textarea></td></tr>
					<tr><th><?php esc_html_e( 'Course access', 'skillzversity-lms' ); ?></th>
					<td>
						<p><label><input type="checkbox" name="all_access" value="1" <?php checked( $edit ? self::plan_all_access( $edit->ID ) : false ); ?>> <?php esc_html_e( 'All-access (every published course, including future ones)', 'skillzversity-lms' ); ?></label></p>
						<div style="max-height:240px;overflow:auto;border:1px solid #dcdcde;padding:8px;max-width:560px;">
							<?php foreach ( $courses as $course ) : ?>
								<label style="display:block;"><input type="checkbox" name="course_ids[]" value="<?php echo esc_attr( $course->ID ); ?>" <?php checked( in_array( (int) $course->ID, $edit_courses, true ) ); ?>> <?php echo esc_html( $course->post_title ); ?></label>
							<?php endforeach; ?>
						</div>
						<p class="description"><?php esc_html_e( 'Or select specific courses. A WooCommerce product is created/updated automatically and kept in sync with the plan name and price.', 'skillzversity-lms' ); ?></p>
					</td></tr>
				</table>
				<p><button type="submit" class="button button-primary"><?php echo esc_html( $edit ? __( 'Update plan', 'skillzversity-lms' ) : __( 'Create plan', 'skillzversity-lms' ) ); ?></button>
				<?php if ( $edit ) : ?><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-plans' ) ); ?>"><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></a><?php endif; ?></p>
			</form>

			<h2><?php esc_html_e( 'Existing plans', 'skillzversity-lms' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Plan', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Price', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Duration', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Access', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Active passes', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Product', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Actions', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $plans as $plan ) : $pid = self::plan_product_id( $plan->ID ); $active = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sub_table} WHERE plan_id = %d AND status = 'active' AND expires_at > %s", $plan->ID, current_time( 'mysql' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared ?>
					<tr>
						<td><strong><?php echo esc_html( $plan->post_title ); ?></strong></td>
						<td><?php echo wp_kses_post( function_exists( 'wc_price' ) ? wc_price( function_exists( 'sv_mc_convert_base' ) ? sv_mc_convert_base( self::plan_price( $plan->ID ) ) : self::plan_price( $plan->ID ) ) : '' ); ?></td>
						<td><?php echo esc_html( sprintf( __( '%d days', 'skillzversity-lms' ), self::plan_duration( $plan->ID ) ) ); ?></td>
						<td><?php echo esc_html( self::plan_all_access( $plan->ID ) ? __( 'All courses', 'skillzversity-lms' ) : sprintf( __( '%d courses', 'skillzversity-lms' ), count( self::plan_courses( $plan->ID ) ) ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( $active ) ); ?></td>
						<td><?php if ( $pid ) : ?><a href="<?php echo esc_url( get_edit_post_link( $pid ) ); ?>">#<?php echo esc_html( $pid ); ?></a><?php else : ?>—<?php endif; ?></td>
						<td>
							<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'sv-p2-plans', 'plan_id' => $plan->ID ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Edit', 'skillzversity-lms' ); ?></a> ·
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this plan? Existing passes keep their expiry but cannot be renewed.', 'skillzversity-lms' ) ); ?>');">
								<?php wp_nonce_field( 'sv_p2_plan_delete' ); ?>
								<input type="hidden" name="action" value="sv_p2_plan_delete">
								<input type="hidden" name="plan_id" value="<?php echo esc_attr( $plan->ID ); ?>">
								<button type="submit" class="button-link" style="color:#b32d2e;"><?php esc_html_e( 'Delete', 'skillzversity-lms' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $plans ) ) : ?><tr><td colspan="7"><?php esc_html_e( 'No plans yet.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function plan_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_plan_save' );
		$result = self::save_plan( array(
			'plan_id'       => isset( $_POST['plan_id'] ) ? absint( $_POST['plan_id'] ) : 0,
			'name'          => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'price'         => isset( $_POST['price'] ) ? (float) wp_unslash( $_POST['price'] ) : 0,
			'duration_days' => isset( $_POST['duration_days'] ) ? absint( $_POST['duration_days'] ) : 30,
			'description'   => isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '',
			'all_access'    => isset( $_POST['all_access'] ),
			'course_ids'    => isset( $_POST['course_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['course_ids'] ) ) : array(),
		) );
		if ( is_wp_error( $result ) ) {
			SV_P2A_Core::redirect_with_msg( 'sv-p2-plans', $result->get_error_message(), 'error' );
		}
		SV_P2A_Core::redirect_with_msg( 'sv-p2-plans', __( 'Plan saved.', 'skillzversity-lms' ) );
	}

	public static function plan_delete() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_plan_delete' );
		$plan_id = isset( $_POST['plan_id'] ) ? absint( $_POST['plan_id'] ) : 0;
		if ( $plan_id && get_post_type( $plan_id ) === 'sv_plan' ) {
			$pid = self::plan_product_id( $plan_id );
			wp_delete_post( $plan_id, true );
			if ( $pid ) {
				wp_update_post( array( 'ID' => $pid, 'post_status' => 'draft' ) );
			}
		}
		SV_P2A_Core::redirect_with_msg( 'sv-p2-plans', __( 'Plan deleted. Its product was set to draft.', 'skillzversity-lms' ) );
	}

	// =====================================================================
	// Admin: subscription passes
	// =====================================================================

	public static function page_subscriptions() {
		if ( ! current_user_can( 'sv_view_financial_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$table = SV_DB::table( 'subscriptions' );
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page = 30;
		$where = '1=1';
		$params = array();
		if ( $status !== '' ) {
			$where .= ' AND s.status = %s';
			$params[] = $status;
		}
		if ( $search !== '' ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$where .= ' AND (u.user_email LIKE %s OR u.display_name LIKE %s OR p.post_title LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		$join = "FROM {$table} s LEFT JOIN {$wpdb->users} u ON u.ID = s.user_id LEFT JOIN {$wpdb->posts} p ON p.ID = s.plan_id";
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$join} WHERE {$where}", $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.*, u.display_name, u.user_email, p.post_title AS plan_title {$join} WHERE {$where} ORDER BY s.expires_at DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			array_merge( $params, array( $per_page, ( $paged - 1 ) * $per_page ) )
		) );
		$now = strtotime( current_time( 'mysql' ) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Subscriptions', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2A_Core::notice_from_query(); ?>
			<form method="get" style="margin:12px 0;">
				<input type="hidden" name="page" value="sv-p2-subscriptions">
				<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search student or plan…', 'skillzversity-lms' ); ?>">
				<select name="status">
					<option value=""><?php esc_html_e( 'All statuses', 'skillzversity-lms' ); ?></option>
					<?php foreach ( array( 'active', 'expired', 'cancelled' ) as $st ) : ?><option value="<?php echo esc_attr( $st ); ?>" <?php selected( $status, $st ); ?>><?php echo esc_html( ucfirst( $st ) ); ?></option><?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'skillzversity-lms' ); ?></button>
				<span class="description"><?php echo esc_html( sprintf( __( '%s passes', 'skillzversity-lms' ), number_format_i18n( $total ) ) ); ?></span>
			</form>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Plan', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Starts', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Expires', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Order', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Actions', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $rows as $row ) : $is_active = $row->status === 'active' && strtotime( $row->expires_at ) > $now; ?>
					<tr>
						<td><a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-students&user_id=' . (int) $row->user_id ) ); ?>"><?php echo esc_html( $row->display_name ? $row->display_name . ' (' . $row->user_email . ')' : '#' . $row->user_id ); ?></a></td>
						<td><?php echo esc_html( $row->plan_title ); ?></td>
						<td><?php echo esc_html( $is_active ? __( 'Active', 'skillzversity-lms' ) : ucfirst( $row->status ) ); ?></td>
						<td><?php echo esc_html( SV_P2A_Core::fmt_date( $row->starts_at ) ); ?></td>
						<td><?php echo esc_html( SV_P2A_Core::fmt_date( $row->expires_at ) ); ?></td>
						<td><?php if ( $row->order_id && function_exists( 'wc_get_order' ) && ( $o = wc_get_order( $row->order_id ) ) ) : ?><a href="<?php echo esc_url( $o->get_edit_order_url() ); ?>">#<?php echo esc_html( $o->get_order_number() ); ?></a><?php else : ?>—<?php endif; ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
								<?php wp_nonce_field( 'sv_p2_sub_action' ); ?>
								<input type="hidden" name="action" value="sv_p2_sub_action">
								<input type="hidden" name="sub_id" value="<?php echo esc_attr( $row->id ); ?>">
								<input type="hidden" name="op" value="extend">
								<input type="number" name="days" value="30" min="1" class="small-text" style="width:60px;">
								<button type="submit" class="button button-small"><?php esc_html_e( 'Extend days', 'skillzversity-lms' ); ?></button>
							</form>
							<?php if ( $row->status !== 'cancelled' ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Cancel this pass now? Subscription course access ends immediately (permanent enrollments are untouched).', 'skillzversity-lms' ) ); ?>');">
								<?php wp_nonce_field( 'sv_p2_sub_action' ); ?>
								<input type="hidden" name="action" value="sv_p2_sub_action">
								<input type="hidden" name="sub_id" value="<?php echo esc_attr( $row->id ); ?>">
								<input type="hidden" name="op" value="cancel">
								<button type="submit" class="button button-small" style="color:#b32d2e;"><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
							</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $rows ) ) : ?><tr><td colspan="7"><?php esc_html_e( 'No subscription passes found.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
			<?php SV_P2A_Core::pagination( 'sv-p2-subscriptions', $paged, max( 1, (int) ceil( $total / $per_page ) ), array_filter( array( 's' => $search, 'status' => $status ) ) ); ?>
		</div>
		<?php
	}

	public static function sub_action() {
		if ( ! current_user_can( 'sv_view_financial_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_sub_action' );
		$sub_id = isset( $_POST['sub_id'] ) ? absint( $_POST['sub_id'] ) : 0;
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		if ( $op === 'cancel' ) {
			self::cancel_subscription( $sub_id );
			SV_P2A_Core::redirect_with_msg( 'sv-p2-subscriptions', __( 'Pass cancelled; subscription access ended.', 'skillzversity-lms' ) );
		}
		$days = isset( $_POST['days'] ) ? max( 1, absint( $_POST['days'] ) ) : 30;
		self::extend_subscription( $sub_id, $days );
		SV_P2A_Core::redirect_with_msg( 'sv-p2-subscriptions', sprintf( __( 'Pass extended by %d days.', 'skillzversity-lms' ), $days ) );
	}
}
