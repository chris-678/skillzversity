<?php
/**
 * Analytics Pro server-side events (ad-blocker proof).
 *
 * Hook map (verified in skillzversity-lms source, 2026-12-19):
 *  - enrollment        <- sv_user_enrolled (user_id, course_id, source)
 *  - lesson_completed  <- sv_item_completed (user_id, item_id, course_id)
 *  - quiz_attempted    <- sv_quiz_submitted (user_id, quiz_id, attempt_id, passed)
 *                         + sv_quiz_graded for score
 *  - certificate_issued<- sv_certificate_issued (user_id, course_id, code)
 *  - course_completed  <- sv_course_completed (user_id, course_id)
 *  - purchase          <- woocommerce_order_status_processing/completed (deduped by order meta)
 *  - refund            <- woocommerce_order_refunded
 *  - user_registered   <- user_register (LMS registration creates the WP user, so this fires once)
 *  - user_login        <- wp_login
 *
 * @package Skillzversity\Analytics
 */

namespace Skillzversity\Analytics\Pro;

defined( 'ABSPATH' ) || exit;

final class Server_Events {

	public static function init(): void {
		add_action( 'sv_user_enrolled', array( self::class, 'enrolled' ), 10, 3 );
		add_action( 'sv_item_completed', array( self::class, 'item_completed' ), 10, 3 );
		add_action( 'sv_quiz_submitted', array( self::class, 'quiz_submitted' ), 10, 4 );
		add_action( 'sv_certificate_issued', array( self::class, 'certificate' ), 10, 3 );
		add_action( 'sv_course_completed', array( self::class, 'course_completed' ), 10, 2 );
		add_action( 'woocommerce_order_status_processing', array( self::class, 'order_paid' ), 10, 1 );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'order_paid' ), 10, 1 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'order_refunded' ), 10, 2 );
		add_action( 'user_register', array( self::class, 'registered' ), 10, 1 );
		add_action( 'wp_login', array( self::class, 'login' ), 10, 2 );
	}

	private static function record( string $type, int $user_id, array $props = array() ): void {
		if ( ! \Skillzversity\Analytics\settings( 'fp_enabled' ) ) {
			return;
		}
		// Owner, staff and internal QA activity is never recorded
		// (sv-exclusion.php). Students are recorded normally.
		if ( class_exists( 'SV_Exclusion' ) ) {
			if ( null !== \SV_Exclusion::current_kind() ) {
				return;
			}
			if ( $user_id && null !== \SV_Exclusion::user_kind( get_userdata( $user_id ) ) ) {
				return;
			}
		}
		$props['source'] = 'server';
		Schema::insert_event(
			array(
				'session_id' => '',
				'visitor_id' => '',
				'user_id'    => $user_id ?: null,
				'event_type' => $type,
				'props'      => $props,
			)
		);
	}

	public static function enrolled( $user_id, $course_id, $source = '' ): void {
		self::record( 'enrollment', (int) $user_id, array(
			'course_id'   => (int) $course_id,
			'course_name' => get_the_title( (int) $course_id ),
			'via'         => sanitize_text_field( (string) $source ),
		) );
	}

	public static function item_completed( $user_id, $item_id, $course_id ): void {
		self::record( 'lesson_completed', (int) $user_id, array(
			'course_id' => (int) $course_id,
			'item_id'   => (int) $item_id,
		) );
	}

	public static function quiz_submitted( $user_id, $quiz_id, $attempt_id, $passed ): void {
		$course_id = 0;
		global $wpdb;
		$table = $wpdb->prefix . 'sv_quiz_attempts';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT course_id, score_percent FROM {$table} WHERE id = %d", (int) $attempt_id ) );
		if ( $row ) {
			$course_id = (int) $row->course_id;
		}
		self::record( 'quiz_attempted', (int) $user_id, array(
			'quiz_id'    => (int) $quiz_id,
			'attempt_id' => (int) $attempt_id,
			'course_id'  => $course_id,
			'passed'     => $passed ? 1 : 0,
			'score'      => $row ? (float) $row->score_percent : null,
		) );
	}

	public static function certificate( $user_id, $course_id, $code ): void {
		self::record( 'certificate_issued', (int) $user_id, array(
			'course_id'   => (int) $course_id,
			'course_name' => get_the_title( (int) $course_id ),
		) );
	}

	public static function course_completed( $user_id, $course_id ): void {
		self::record( 'course_completed', (int) $user_id, array(
			'course_id'   => (int) $course_id,
			'course_name' => get_the_title( (int) $course_id ),
		) );
	}

	public static function order_paid( $order_id ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( '1' === (string) $order->get_meta( '_sv_fp_purchase_recorded' ) ) {
			return;
		}
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$product_id = (int) $item->get_product_id();
			$items[]    = array(
				'product_id' => $product_id,
				'course_id'  => (int) get_post_meta( $product_id, '_sv_course_id', true ),
				'name'       => $item->get_name(),
				'qty'        => max( 1, (int) $item->get_quantity() ),
				'total'      => (float) $item->get_total(),
			);
		}
		self::record( 'purchase', (int) $order->get_customer_id(), array(
			'order_id' => (int) $order_id,
			'total'    => (float) $order->get_total(),
			'currency' => $order->get_currency(),
			'gateway'  => $order->get_payment_method(),
			'items'    => $items,
		) );
		$order->update_meta_data( '_sv_fp_purchase_recorded', '1' );
		$order->save();
	}

	public static function order_refunded( $order_id, $refund_id ): void {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$amount = 0.0;
		$refund = wc_get_order( $refund_id );
		if ( $refund ) {
			$amount = abs( (float) $refund->get_total() );
		}
		self::record( 'refund', (int) $order->get_customer_id(), array(
			'order_id' => (int) $order_id,
			'amount'   => $amount,
			'currency' => $order->get_currency(),
			'gateway'  => $order->get_payment_method(),
		) );
	}

	public static function registered( $user_id ): void {
		self::record( 'user_registered', (int) $user_id );
	}

	public static function login( $user_login, $user ): void {
		if ( $user instanceof \WP_User ) {
			self::record( 'user_login', (int) $user->ID );
		}
	}
}
