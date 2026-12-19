<?php
/**
 * WooCommerce integration: paid-course enrollment on order completion.
 * Works with any gateway (Paystack included) because it hooks order status.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_WooCommerce {

	public static function init() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_order_completed' ), 10, 1 );
		add_action( 'woocommerce_payment_complete', array( __CLASS__, 'on_order_completed' ), 10, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_order_completed' ), 10, 1 );

		// D-2 (QA 2026-12-18): a full refund or cancellation must revoke
		// the access the order granted (gateway-initiated refunds only
		// flip the Woo status; previously access survived them).
		// Earnings reversal already runs on these hooks in Phase 2 and
		// is not duplicated here.
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'on_order_revoked' ), 20, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_order_revoked' ), 20, 1 );
		add_action( 'woocommerce_order_refunded', array( __CLASS__, 'on_order_revoked' ), 20, 1 );

		// Product -> course linkage field.
		add_action( 'woocommerce_product_options_general_product_data', array( __CLASS__, 'product_field' ) );
		add_action( 'woocommerce_process_product_meta', array( __CLASS__, 'save_product_field' ) );

		// Show enrolled courses on My Account.
		add_action( 'woocommerce_account_dashboard', array( __CLASS__, 'account_courses' ) );

		// Course gifting (course_gifting setting).
		add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'gift_checkout_fields' ) );
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'gift_checkout_validate' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'gift_save_order_meta' ), 10, 2 );

		// Login-before-checkout (no guest checkout): buy/add-to-cart and
		// checkout require an account; guests go to login first and return.
		add_action( 'template_redirect', array( __CLASS__, 'guard_checkout_login' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'guard_add_to_cart_login' ), 5 );
		add_filter( 'login_message', array( __CLASS__, 'checkout_login_notice' ), 20 );
		add_filter( 'login_form_top', array( __CLASS__, 'checkout_login_notice_top' ) );

		// Paywall / price display (paywall + display_price settings).
		add_filter( 'woocommerce_get_price_html', array( __CLASS__, 'filter_price_html' ), 20, 2 );
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'paywall_add_to_cart_validation' ), 20, 3 );

		// J1-2 (QA 2026-12-18): course/bundle/plan access is one-per-buyer.
		add_filter( 'woocommerce_is_sold_individually', array( __CLASS__, 'sold_individually' ), 20, 2 );
		add_action( 'woocommerce_check_cart_items', array( __CLASS__, 'clamp_cart_quantities' ) );

		// J1-3 (QA 2026-12-18): paid course orders auto-complete.
		add_filter( 'woocommerce_payment_complete_order_status', array( __CLASS__, 'payment_complete_status' ), 20, 3 );

		// J1-1 (QA 2026-12-18): checkout double-submit idempotency.
		add_action( 'woocommerce_checkout_process', array( __CLASS__, 'checkout_idempotency_guard' ), 5 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'stamp_cart_hash' ), 20, 2 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'checkout_submit_guard_js' ) );

		// J1-5 (QA 2026-12-18): defer failed-order emails.
		add_filter( 'woocommerce_email_enabled_customer_failed_order', array( __CLASS__, 'defer_failed_email' ), 20, 3 );
		add_filter( 'woocommerce_email_enabled_failed_order', array( __CLASS__, 'defer_failed_email' ), 20, 3 );
		add_action( 'sv_deferred_failed_order_email', array( __CLASS__, 'send_deferred_failed_email' ) );

		// J1-7 (QA 2026-12-18): prune already-enrolled courses from cart.
		add_action( 'woocommerce_cart_loaded_from_session', array( __CLASS__, 'prune_enrolled_cart_items' ) );

		// J1-10 (QA 2026-12-18): course product pages -> course page.
		add_action( 'template_redirect', array( __CLASS__, 'redirect_course_product' ), 5 );
	}


	/** Login URL for a purchase-intent redirect (carries the checkout notice). */
	public static function purchase_login_url( $redirect ) {
		return add_query_arg( 'sv_notice', 'checkout', wp_login_url( $redirect ) );
	}

	/** Logged-out checkout visits go to login first (return after sign-in). */
	public static function guard_checkout_login() {
		if ( is_user_logged_in() || ! function_exists( 'is_checkout' ) ) {
			return;
		}
		if ( ! is_checkout() || ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ) ) {
			return;
		}
		// Always return to checkout after sign-in (cart is preserved across
		// login); sending buyers to the catalogue loses the purchase intent.
		$target = function_exists( 'wc_get_checkout_url' ) ? wc_get_checkout_url() : home_url( '/checkout/' );
		wp_safe_redirect( self::purchase_login_url( $target ) );
		exit;
	}

	/** Logged-out add-to-cart requests go to login first; after sign-in the
	 *  same add-to-cart URL runs, so the course lands in the cart. */
	public static function guard_add_to_cart_login() {
		if ( is_user_logged_in() || empty( $_REQUEST['add-to-cart'] ) ) {
			return;
		}
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return; // AJAX adds keep the guest cart; checkout stays guarded.
		}
		$product_id = absint( wp_unslash( $_REQUEST['add-to-cart'] ) );
		if ( ! $product_id ) {
			return;
		}
		$return = add_query_arg( 'add-to-cart', $product_id, wc_get_cart_url() );
		wp_safe_redirect( self::purchase_login_url( $return ) );
		exit;
	}

	/** Purchase notice on the wp-login.php form. */
	public static function checkout_login_notice( $message ) {
		if ( isset( $_REQUEST['sv_notice'] ) && 'checkout' === sanitize_key( wp_unslash( $_REQUEST['sv_notice'] ) ) ) {
			return '<p class="message">' . esc_html__( 'Log in or create your free account to complete your purchase.', 'skillzversity-lms' ) . '</p>' . $message;
		}
		return $message;
	}

	/** Purchase notice on the front-end /login/ form. */
	public static function checkout_login_notice_top( $content ) {
		if ( isset( $_REQUEST['sv_notice'] ) && 'checkout' === sanitize_key( wp_unslash( $_REQUEST['sv_notice'] ) ) ) {
			return '<p class="sv-alert" role="status">' . esc_html__( 'Log in or create your free account to complete your purchase.', 'skillzversity-lms' ) . '</p>' . $content;
		}
		return $content;
	}

	private static function setting_bool( $key, $default = false ) {
		return class_exists( 'SV_Settings' ) ? SV_Settings::bool( $key, $default ) : (bool) $default;
	}

	private static function paywall_blocks_guest() {
		return self::setting_bool( 'paywall', false ) && ! is_user_logged_in();
	}

	public static function on_order_completed( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		// Only enroll on paid/completed states.
		if ( ! in_array( $order->get_status(), array( 'completed', 'processing' ), true ) && ! $order->is_paid() ) {
			return;
		}
		$user_id = $order->get_user_id();
		$gift_email = (string) $order->get_meta( '_sv_gift_recipient' );
		$is_gift = '' !== $gift_email && is_email( $gift_email );
		if ( ! $user_id && ! $is_gift ) {
			return; // Guest checkout: account creation at checkout is recommended.
		}
		$enrollee_id = $user_id;
		if ( $is_gift ) {
			$enrollee_id = self::gift_recipient_user( $order, $gift_email );
			if ( ! $enrollee_id ) {
				return;
			}
		}
		foreach ( $order->get_items() as $item ) {
			$product_id = $item->get_product_id();
			$variation_id = $item->get_variation_id();
			$course_id = SV_Enrollment::course_for_product( $product_id );
			if ( ! $course_id && $variation_id ) {
				$course_id = SV_Enrollment::course_for_product( $variation_id );
			}
			if ( $course_id ) {
				// Gifted items enrol the recipient, never the buyer.
				SV_Enrollment::enroll( $enrollee_id, $course_id, $is_gift ? 'gift' : 'woocommerce' );
			}
		}
		if ( $is_gift ) {
			$order->update_meta_data( '_sv_gift_enrolled', $enrollee_id );
			$order->save();
		}
	}

	/**
	 * D-2: revoke order-granted access on full refund / cancellation.
	 * Partial refunds keep access (documented policy: the buyer still
	 * paid for the course; only a full refund ends the grant).
	 * Idempotent: revocation skips already-cancelled enrollments, so
	 * the Replica admin refund flow firing the same hooks is safe.
	 */
	public static function on_order_revoked( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$status = $order->get_status();
		$fully_refunded = (float) $order->get_total_refunded() > 0
			&& ( (float) $order->get_total() - (float) $order->get_total_refunded() ) <= 0.001;
		if ( 'cancelled' !== $status && 'refunded' !== $status && ! $fully_refunded ) {
			return; // Partial refund: access kept.
		}
		if ( class_exists( 'SV_Replica_Commerce' ) ) {
			SV_Replica_Commerce::revoke_order_access( $order );
		}
	}

	// ---------------------------------------------------------------------
	// Course gifting
	// ---------------------------------------------------------------------

	public static function gift_checkout_fields( $fields ) {
		if ( ! self::setting_bool( 'course_gifting', false ) ) {
			return $fields;
		}
		$fields['billing']['sv_is_gift'] = array(
			'type'     => 'checkbox',
			'label'    => __( 'This is a gift', 'skillzversity-lms' ),
			'required' => false,
			'priority' => 120,
		);
		$fields['billing']['sv_gift_email'] = array(
			'type'        => 'email',
			'label'       => __( 'Recipient email', 'skillzversity-lms' ),
			'placeholder' => __( 'Who should receive this course?', 'skillzversity-lms' ),
			'required'    => false,
			'priority'    => 121,
		);
		$fields['billing']['sv_gift_name'] = array(
			'type'        => 'text',
			'label'       => __( 'Recipient name', 'skillzversity-lms' ),
			'required'    => false,
			'priority'    => 122,
		);
		return $fields;
	}

	public static function gift_checkout_validate() {
		if ( ! self::setting_bool( 'course_gifting', false ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before this hook.
		if ( empty( $_POST['sv_is_gift'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$email = isset( $_POST['sv_gift_email'] ) ? sanitize_email( wp_unslash( $_POST['sv_gift_email'] ) ) : '';
		if ( ! is_email( $email ) ) {
			wc_add_notice( __( 'Please add a valid recipient email for your gift.', 'skillzversity-lms' ), 'error' );
		}
	}

	public static function gift_save_order_meta( $order, $data ) {
		if ( ! self::setting_bool( 'course_gifting', false ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce.
		if ( empty( $_POST['sv_is_gift'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$email = isset( $_POST['sv_gift_email'] ) ? sanitize_email( wp_unslash( $_POST['sv_gift_email'] ) ) : '';
		if ( ! is_email( $email ) ) {
			return;
		}
		$order->update_meta_data( '_sv_gift_recipient', $email );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$order->update_meta_data( '_sv_gift_name', isset( $_POST['sv_gift_name'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_gift_name'] ) ) : '' );
	}

	/**
	 * Resolve (or create) the gift recipient's account and send the
	 * welcome + set-password emails once.
	 */
	public static function gift_recipient_user( $order, $email ) {
		$existing = get_user_by( 'email', $email );
		if ( $existing ) {
			if ( ! $order->get_meta( '_sv_gift_welcomed' ) ) {
				wp_mail(
					$email,
					__( 'A Skillzversity course was gifted to you', 'skillzversity-lms' ),
					sprintf(
						/* translators: 1: recipient name, 2: dashboard URL */
						__( "Hi %1\$s,\n\nSomeone gifted you a Skillzversity course. It is ready in your dashboard:\n%2\$s\n\nHappy learning!\n— Skillzversity", 'skillzversity-lms' ),
						$existing->display_name,
						home_url( '/dashboard/' )
					)
				);
				$order->update_meta_data( '_sv_gift_welcomed', 1 );
			}
			return (int) $existing->ID;
		}
		$name = (string) $order->get_meta( '_sv_gift_name' );
		$base = sanitize_user( current( explode( '@', $email ) ), true );
		if ( '' === $base ) {
			$base = 'student';
		}
		$username = $base;
		$suffix = 1;
		while ( username_exists( $username ) ) {
			$suffix++;
			$username = $base . $suffix;
		}
		$user_id = wp_create_user( $username, wp_generate_password( 24, true, true ), $email );
		if ( is_wp_error( $user_id ) ) {
			return 0;
		}
		$user = new WP_User( $user_id );
		$user->set_role( get_option( 'default_role', 'subscriber' ) );
		if ( '' !== $name ) {
			wp_update_user( array( 'ID' => $user_id, 'display_name' => $name, 'first_name' => $name ) );
		}
		// Set-password email (core reset flow) + gift welcome.
		retrieve_password( $username );
		wp_mail(
			$email,
			__( 'A Skillzversity course was gifted to you', 'skillzversity-lms' ),
			sprintf(
				/* translators: 1: recipient name, 2: site name */
				__( "Hi %1\$s,\n\nSomeone gifted you a course on %2\$s. We created your account — use the separate set-password email to choose your password, then your course will be waiting in your dashboard.\n\nHappy learning!\n— Skillzversity", 'skillzversity-lms' ),
				'' !== $name ? $name : __( 'there', 'skillzversity-lms' ),
				get_bloginfo( 'name' )
			)
		);
		$order->update_meta_data( '_sv_gift_welcomed', 1 );
		return (int) $user_id;
	}

	public static function product_field() {
		$courses = get_posts( array(
			'post_type'      => 'sv_course',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		) );
		$options = array( '' => __( '— No course —', 'skillzversity-lms' ) );
		foreach ( $courses as $course ) {
			$options[ $course->ID ] = $course->post_title;
		}
		woocommerce_wp_select( array(
			'id'          => '_sv_course_id',
			'label'       => __( 'Skillzversity course', 'skillzversity-lms' ),
			'description' => __( 'Buyers are auto-enrolled in this course when the order is paid.', 'skillzversity-lms' ),
			'options'     => $options,
		) );
	}

	public static function save_product_field( $product_id ) {
		if ( ! current_user_can( 'edit_post', $product_id ) ) {
			return;
		}
		// WooCommerce verifies its own nonce for product meta saves.
		$course_id = isset( $_POST['_sv_course_id'] ) ? absint( $_POST['_sv_course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $course_id ) {
			update_post_meta( $product_id, '_sv_course_id', $course_id );
			update_post_meta( $course_id, '_sv_product_id', $product_id );
			update_post_meta( $course_id, '_sv_price_type', 'paid' );
		} else {
			delete_post_meta( $product_id, '_sv_course_id' );
		}
	}

	public static function account_courses() {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}
		$enrollments = SV_Enrollment::my_courses( $user_id );
		if ( empty( $enrollments ) ) {
			return;
		}
		echo '<h3>' . esc_html__( 'My courses', 'skillzversity-lms' ) . '</h3><ul class="sv-account-courses">';
		foreach ( $enrollments as $row ) {
			$course = get_post( $row->course_id );
			if ( ! $course ) {
				continue;
			}
			$percent = SV_Progress::course_percent( $user_id, $row->course_id );
			printf(
				'<li><a href="%s">%s</a> — %s%%</li>',
				esc_url( SV_LMS::learn_url( $row->course_id ) ),
				esc_html( $course->post_title ),
				esc_html( $percent )
			);
		}
		echo '</ul>';
	}

	/** Add-to-cart / checkout URL for a paid course. */
	public static function buy_url( $course_id ) {
		if ( self::paywall_blocks_guest() ) {
			return wp_login_url( get_permalink( $course_id ) );
		}
		if ( ! is_user_logged_in() ) {
			// No guest checkout: log in (or sign up) first, then land in
			// the cart with this course added, ready to check out.
			$product_id = SV_Enrollment::product_id( $course_id );
			$return     = $product_id ? add_query_arg( 'add-to-cart', $product_id, wc_get_cart_url() ) : get_permalink( $course_id );
			return self::purchase_login_url( $return );
		}
		$product_id = SV_Enrollment::product_id( $course_id );
		if ( ! $product_id || ! function_exists( 'wc_get_product' ) ) {
			return '';
		}
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return '';
		}
		// Prefer the cart page, but only when WooCommerce's cart page ID
		// resolves to a real published page. A stale page ID (e.g. after a
		// site clone) makes wc_get_cart_url() fall back to the homepage,
		// which strands buyers on "/" with ?add-to-cart=… instead of the cart.
		if ( function_exists( 'wc_get_cart_url' ) && function_exists( 'wc_get_page_id' ) ) {
			$cart_page_id = (int) wc_get_page_id( 'cart' );
			$cart_page    = $cart_page_id ? get_post( $cart_page_id ) : null;
			if ( $cart_page && 'publish' === $cart_page->post_status ) {
				return add_query_arg( 'add-to-cart', $product_id, wc_get_cart_url() );
			}
		}
		return $product->add_to_cart_url();
	}

	public static function price_html( $course_id ) {
		if ( ! self::setting_bool( 'display_price', true ) ) {
			return '';
		}
		if ( self::paywall_blocks_guest() && 'paid' === SV_Enrollment::price_type( $course_id ) ) {
			return '<a class="sv-paywall-price" href="' . esc_url( wp_login_url( get_permalink( $course_id ) ) ) . '">' . esc_html__( 'Log in to see price', 'skillzversity-lms' ) . '</a>';
		}
		$product_id = SV_Enrollment::product_id( $course_id );
		if ( $product_id && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$price   = $product->get_price();
				$regular = $product->get_regular_price();
				if ( '' === $price || (float) $price <= 0 ) {
					return esc_html__( 'Free', 'skillzversity-lms' );
				}
				// Clean format only: current price + struck-through regular once.
				// (WooCommerce's get_price_html() embeds screen-reader text that
				// renders as garbled duplicate prices in badges/cards.)
				$html = '<span class="sv-price-current">' . wc_price( $price ) . '</span>';
				if ( $regular && (float) $regular > (float) $price ) {
					$html .= ' <del class="sv-price-was">' . wc_price( $regular ) . '</del>';
				}
				return $html;
			}
		}
		return '';
	}

	/** Plain-text current price for badges/REST (e.g. "$145.00" or "Free"). */
	public static function price_text( $course_id ) {
		if ( ! self::setting_bool( 'display_price', true ) ) {
			return '';
		}
		if ( self::paywall_blocks_guest() && 'paid' === SV_Enrollment::price_type( $course_id ) ) {
			return __( 'Log in to see price', 'skillzversity-lms' );
		}
		$product_id = SV_Enrollment::product_id( $course_id );
		if ( $product_id && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$price = $product->get_price();
				if ( '' === $price || (float) $price <= 0 ) {
					return __( 'Free', 'skillzversity-lms' );
				}
				return html_entity_decode( wp_strip_all_tags( wc_price( $price ) ), ENT_QUOTES, 'UTF-8' );
			}
		}
		return '';
	}

	/** WooCommerce product price HTML: paywall + display_price on shop/product pages (cart/checkout keep real prices). */
	public static function filter_price_html( $html, $product ) {
		if ( is_admin() || ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() ) ) ) {
			return $html;
		}
		$course_id = $product ? SV_Enrollment::course_for_product( $product->get_id() ) : 0;
		if ( ! $course_id ) {
			return $html;
		}
		if ( ! self::setting_bool( 'display_price', true ) ) {
			return '';
		}
		if ( self::paywall_blocks_guest() ) {
			return '<a class="sv-paywall-price" href="' . esc_url( wp_login_url( get_permalink( $course_id ) ) ) . '">' . esc_html__( 'Log in to see price', 'skillzversity-lms' ) . '</a>';
		}
		return $html;
	}

	/** Paywall: guests cannot add course products to the cart. */
	public static function paywall_add_to_cart_validation( $passed, $product_id, $quantity ) {
		if ( $passed && self::paywall_blocks_guest() && SV_Enrollment::course_for_product( $product_id ) ) {
			wc_add_notice( __( 'Please log in to see prices and buy this course.', 'skillzversity-lms' ), 'error' );
			return false;
		}
		// J1-2: already-enrolled buyers cannot re-buy the same access.
		// Paused enrolments are not "enrolled" (is_enrolled is false),
		// so the pay-once reactivation purchase stays open. Gift
		// purchases stay open when gifting is enabled.
		if ( $passed && is_user_logged_in() && ! self::setting_bool( 'course_gifting', false ) ) {
			$user_id   = get_current_user_id();
			$course_id = SV_Enrollment::course_for_product( $product_id );
			if ( $course_id && SV_Enrollment::is_enrolled( $user_id, $course_id ) ) {
				wc_add_notice( sprintf(
					/* translators: 1: course title, 2: learn URL */
					__( 'You are already enrolled in %1$s — no need to buy it again. <a href="%2$s">Start learning</a>', 'skillzversity-lms' ),
					esc_html( get_the_title( $course_id ) ),
					esc_url( SV_LMS::learn_url( $course_id ) )
				), 'error' );
				return false;
			}
			$bundle_id = (int) get_post_meta( $product_id, '_sv_bundle_id', true );
			if ( $bundle_id && class_exists( 'SV_P2_Commerce' ) ) {
				$bundle_courses = SV_P2_Commerce::bundle_courses( $bundle_id );
				if ( $bundle_courses ) {
					$all_owned = true;
					foreach ( $bundle_courses as $bcid ) {
						if ( ! SV_Enrollment::is_enrolled( $user_id, (int) $bcid ) ) {
							$all_owned = false;
							break;
						}
					}
					if ( $all_owned ) {
						wc_add_notice( __( 'You are already enrolled in every course in this bundle — no need to buy it again.', 'skillzversity-lms' ), 'error' );
						return false;
					}
				}
			}
		}
		return $passed;
	}

	// ---------------------------------------------------------------------
	// J1-2: sold individually + quantity clamp
	// ---------------------------------------------------------------------

	/** Course/bundle/plan products sell one per buyer (access, not stock). */
	public static function sold_individually( $sold, $product ) {
		if ( $product && self::is_lms_product( $product->get_id() ) ) {
			return true;
		}
		return $sold;
	}

	/** Is this product (or variation) mapped to a course, bundle or plan? */
	private static function is_lms_product( $product_id ) {
		$product_id = (int) $product_id;
		if ( ! $product_id ) {
			return false;
		}
		return (bool) SV_Enrollment::course_for_product( $product_id )
			|| (int) get_post_meta( $product_id, '_sv_bundle_id', true ) > 0
			|| (int) get_post_meta( $product_id, '_sv_plan_id', true ) > 0;
	}

	/** Course IDs a product grants (single course, or every bundle course). */
	private static function product_course_ids( $product_id ) {
		$course_id = SV_Enrollment::course_for_product( $product_id );
		if ( $course_id ) {
			return array( (int) $course_id );
		}
		$bundle_id = (int) get_post_meta( $product_id, '_sv_bundle_id', true );
		if ( $bundle_id && class_exists( 'SV_P2_Commerce' ) ) {
			return array_map( 'intval', SV_P2_Commerce::bundle_courses( $bundle_id ) );
		}
		return array();
	}

	/** Belt-and-braces: clamp any course cart line back to quantity 1. */
	public static function clamp_cart_quantities() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			if ( (int) $item['quantity'] > 1 && self::is_lms_product( $item['product_id'] ) ) {
				WC()->cart->set_quantity( $key, 1, false );
			}
		}
	}

	// ---------------------------------------------------------------------
	// J1-3: paid course orders auto-complete
	// ---------------------------------------------------------------------

	/**
	 * Course access is delivered instantly, so a paid order containing
	 * only course/bundle/plan items completes at payment. Unpaid COD
	 * never reaches payment_complete, so it still completes only when
	 * an admin marks it paid/completed.
	 */
	public static function payment_complete_status( $status, $order_id, $order ) {
		if ( ! $order || ! method_exists( $order, 'get_items' ) ) {
			return $status;
		}
		$items = $order->get_items();
		if ( empty( $items ) ) {
			return $status;
		}
		foreach ( $items as $item ) {
			if ( ! self::is_lms_product( $item->get_product_id() ) && ! self::is_lms_product( $item->get_variation_id() ) ) {
				return $status; // Mixed cart: Woo's normal fulfilment rules apply.
			}
		}
		return 'completed';
	}

	// ---------------------------------------------------------------------
	// J1-1: checkout double-submit idempotency
	// ---------------------------------------------------------------------

	/** Stable hash of the current cart contents + buyer (checkout idempotency key). */
	private static function cart_hash() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return '';
		}
		$parts = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$parts[] = (int) $item['product_id'] . ':' . (int) $item['variation_id'] . ':' . (int) $item['quantity'];
		}
		sort( $parts );
		$buyer = get_current_user_id() ? (string) get_current_user_id() : ( WC()->session ? (string) WC()->session->get_customer_id() : 'guest' );
		return md5( $buyer . '|' . implode( ',', $parts ) . '|' . WC()->cart->get_total( 'edit' ) . '|' . get_woocommerce_currency() );
	}

	/**
	 * Block a second concurrent checkout for the same buyer + cart.
	 * Layer 1: an atomic option lock held for the whole checkout
	 * request (released on shutdown, 2-minute failsafe expiry).
	 * Layer 2: a recent order stamped with the same cart hash.
	 * A retry of the session's own awaiting-payment order is allowed.
	 */
	public static function checkout_idempotency_guard() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart || WC()->cart->is_empty() ) {
			return;
		}
		// Already-enrolled courses must not be charged again (covers a
		// purchase completed in another tab after this cart was built).
		if ( is_user_logged_in() && ! self::setting_bool( 'course_gifting', false ) ) {
			foreach ( WC()->cart->get_cart() as $item ) {
				foreach ( self::product_course_ids( $item['product_id'] ) as $course_id ) {
					if ( SV_Enrollment::is_enrolled( get_current_user_id(), $course_id ) ) {
						wc_add_notice( sprintf(
							/* translators: %s: course title */
							__( 'You are already enrolled in %s — it has been removed from this checkout so you are not charged twice.', 'skillzversity-lms' ),
							esc_html( get_the_title( $course_id ) )
						), 'error' );
						return;
					}
				}
			}
		}
		$hash = self::cart_hash();
		if ( '' === $hash ) {
			return;
		}
		$awaiting = WC()->session ? (int) WC()->session->get( 'order_awaiting_payment' ) : 0;
		// Layer 2: recent order with the same cart hash.
		$recent = wc_get_orders( array(
			'customer_id'  => get_current_user_id(),
			'status'       => array( 'pending', 'processing', 'on-hold', 'completed' ),
			'date_created' => '>' . ( time() - 2 * MINUTE_IN_SECONDS ),
			'limit'        => 5,
			'meta_key'     => '_sv_cart_hash', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded by customer + 2-minute window.
			'meta_value'   => $hash, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		) );
		foreach ( (array) $recent as $existing ) {
			if ( $awaiting && (int) $existing->get_id() === $awaiting ) {
				continue; // Legitimate retry of this session's own order.
			}
			wc_add_notice( __( 'This checkout is already being processed — please wait a moment and check your orders before paying again.', 'skillzversity-lms' ), 'error' );
			return;
		}
		// Layer 1: atomic lock (option names are unique in the DB).
		$lock_key = 'sv_co_lock_' . $hash;
		$held     = get_option( $lock_key );
		if ( false !== $held && ( time() - (int) $held ) < 2 * MINUTE_IN_SECONDS ) {
			wc_add_notice( __( 'This checkout is already being processed — please wait a moment and check your orders before paying again.', 'skillzversity-lms' ), 'error' );
			return;
		}
		if ( false !== $held ) {
			delete_option( $lock_key ); // Stale lock from a crashed request.
		}
		if ( ! add_option( $lock_key, time(), '', 'no' ) ) {
			$held = get_option( $lock_key );
			if ( false !== $held && ( time() - (int) $held ) < 2 * MINUTE_IN_SECONDS ) {
				wc_add_notice( __( 'This checkout is already being processed — please wait a moment and check your orders before paying again.', 'skillzversity-lms' ), 'error' );
				return;
			}
		}
		register_shutdown_function( static function () use ( $lock_key ) {
			delete_option( $lock_key );
		} );
	}

	/** Stamp the cart hash on the new order (Layer 2 lookup key). */
	public static function stamp_cart_hash( $order, $data ) {
		$hash = self::cart_hash();
		if ( '' !== $hash ) {
			$order->update_meta_data( '_sv_cart_hash', $hash );
		}
	}

	/** Disable the Place-order button after the first submit (JS layer). */
	public static function checkout_submit_guard_js() {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ) ) {
			return;
		}
		wp_register_script( 'sv-checkout-guard', '', array( 'jquery' ), SV_LMS_VERSION, true );
		wp_enqueue_script( 'sv-checkout-guard' );
		wp_add_inline_script( 'sv-checkout-guard', "(function($){var sent=false;$(document.body).on('checkout_place_order','form.checkout',function(){if(sent){return false;}sent=true;$('#place_order').prop('disabled',true).addClass('sv-processing');});$(document.body).on('checkout_error updated_checkout',function(){sent=false;$('#place_order').prop('disabled',false).removeClass('sv-processing');});})(jQuery);" );
	}

	// ---------------------------------------------------------------------
	// J1-5: defer failed-order emails until the outcome is final
	// ---------------------------------------------------------------------

	/** True when the order contains any course/bundle/plan item. */
	private static function order_has_lms_items( $order ) {
		foreach ( $order->get_items() as $item ) {
			if ( self::is_lms_product( $item->get_product_id() ) || self::is_lms_product( $item->get_variation_id() ) ) {
				return true;
			}
		}
		return false;
	}

	/** A later successful order covering any of this order's courses? */
	private static function success_covers_order( $order ) {
		$course_ids = array();
		foreach ( $order->get_items() as $item ) {
			$course_ids = array_merge( $course_ids, self::product_course_ids( $item->get_product_id() ), self::product_course_ids( $item->get_variation_id() ) );
		}
		if ( ! $course_ids ) {
			return false;
		}
		$since = $order->get_date_created() ? $order->get_date_created()->getTimestamp() - MINUTE_IN_SECONDS : time() - DAY_IN_SECONDS;
		$paid  = wc_get_orders( array(
			'customer_id'  => (int) $order->get_user_id(),
			'status'       => array( 'processing', 'completed' ),
			'date_created' => '>' . $since,
			'limit'        => 10,
		) );
		foreach ( (array) $paid as $candidate ) {
			if ( (int) $candidate->get_id() === (int) $order->get_id() ) {
				continue;
			}
			foreach ( $candidate->get_items() as $item ) {
				$covered = array_merge( self::product_course_ids( $item->get_product_id() ), self::product_course_ids( $item->get_variation_id() ) );
				if ( array_intersect( $course_ids, $covered ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Hold the failed-order emails for 10 minutes: a buyer who retries
	 * and succeeds (same order or a new one) never receives the
	 * contradictory "unsuccessful" mail.
	 */
	public static function defer_failed_email( $enabled, $order, $email ) {
		if ( ! $enabled || ! $order || ! method_exists( $order, 'get_items' ) ) {
			return $enabled;
		}
		if ( ! self::order_has_lms_items( $order ) ) {
			return $enabled; // Non-course orders keep Woo's instant mail.
		}
		if ( self::success_covers_order( $order ) ) {
			return false; // Already succeeded elsewhere: stay silent.
		}
		$order_id = (int) $order->get_id();
		if ( ! wp_next_scheduled( 'sv_deferred_failed_order_email', array( $order_id ) ) ) {
			wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, 'sv_deferred_failed_order_email', array( $order_id ) );
		}
		return false;
	}

	/** Send the deferred failed-order emails only if still failed. */
	public static function send_deferred_failed_email( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || 'failed' !== $order->get_status() ) {
			return; // Paid, cancelled or otherwise resolved: no mail.
		}
		if ( self::success_covers_order( $order ) ) {
			$order->add_order_note( __( 'Skillzversity: failed-order email suppressed — a successful payment for this course followed.', 'skillzversity-lms' ) );
			return;
		}
		remove_filter( 'woocommerce_email_enabled_customer_failed_order', array( __CLASS__, 'defer_failed_email' ), 20 );
		remove_filter( 'woocommerce_email_enabled_failed_order', array( __CLASS__, 'defer_failed_email' ), 20 );
		$emails = WC()->mailer()->get_emails();
		if ( isset( $emails['WC_Email_Customer_Failed_Order'] ) ) {
			$emails['WC_Email_Customer_Failed_Order']->trigger( $order_id, $order );
		}
		if ( isset( $emails['WC_Email_Failed_Order'] ) ) {
			$emails['WC_Email_Failed_Order']->trigger( $order_id, $order );
		}
		add_filter( 'woocommerce_email_enabled_customer_failed_order', array( __CLASS__, 'defer_failed_email' ), 20, 3 );
		add_filter( 'woocommerce_email_enabled_failed_order', array( __CLASS__, 'defer_failed_email' ), 20, 3 );
	}

	// ---------------------------------------------------------------------
	// J1-7: prune already-enrolled courses from the cart
	// ---------------------------------------------------------------------

	/**
	 * A buyer who closed the browser after paying keeps the course in
	 * their saved cart. On every cart load, drop lines the buyer is
	 * already enrolled in so no re-buy path remains.
	 */
	public static function prune_enrolled_cart_items() {
		static $done = false;
		if ( $done || ! is_user_logged_in() || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}
		if ( self::setting_bool( 'course_gifting', false ) ) {
			return; // Gift purchases legitimately buy owned courses.
		}
		$done    = true;
		$user_id = get_current_user_id();
		$removed = array();
		foreach ( WC()->cart->get_cart() as $key => $item ) {
			$course_ids = self::product_course_ids( $item['product_id'] );
			if ( ! $course_ids ) {
				continue;
			}
			$all_owned = true;
			foreach ( $course_ids as $course_id ) {
				if ( ! SV_Enrollment::is_enrolled( $user_id, $course_id ) ) {
					$all_owned = false;
					break;
				}
			}
			if ( $all_owned ) {
				WC()->cart->remove_cart_item( $key );
				foreach ( $course_ids as $course_id ) {
					$removed[] = get_the_title( $course_id );
				}
			}
		}
		if ( $removed ) {
			wc_add_notice( sprintf(
				/* translators: %s: comma-separated course titles */
				__( 'Removed from your cart: %s — you are already enrolled, so no payment is needed.', 'skillzversity-lms' ),
				esc_html( implode( ', ', array_unique( $removed ) ) )
			), 'notice' );
		}
	}

	// ---------------------------------------------------------------------
	// J1-10: course product permalinks -> course page
	// ---------------------------------------------------------------------

	/** The raw Woo product page duplicates the course page: send buyers to the course. */
	public static function redirect_course_product() {
		if ( ! function_exists( 'is_singular' ) || ! is_singular( 'product' ) ) {
			return;
		}
		$product_id = get_the_ID();
		$course_id  = SV_Enrollment::course_for_product( $product_id );
		if ( $course_id ) {
			wp_safe_redirect( get_permalink( $course_id ), 301 );
			exit;
		}
		$bundle_id = (int) get_post_meta( $product_id, '_sv_bundle_id', true );
		if ( $bundle_id && get_post( $bundle_id ) ) {
			wp_safe_redirect( get_permalink( $bundle_id ), 301 );
			exit;
		}
	}
}
