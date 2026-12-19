<?php
/**
 * Enrollment logic and access control.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Enrollment {

	public static function init() {
		add_action( 'wp_ajax_sv_enroll', array( __CLASS__, 'ajax_enroll' ) );
		add_action( 'admin_post_sv_enroll', array( __CLASS__, 'handle_form_enroll' ) );
	}

	public static function is_enrolled( $user_id, $course_id ) {
		if ( ! $user_id || ! $course_id ) {
			return false;
		}
		if ( SV_CPT::is_course_instructor( $user_id, $course_id ) ) {
			return true;
		}
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE user_id = %d AND course_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id,
			(int) $course_id
		) );
		// Phase 2: time-boxed enrollments (subscriptions) expire; the
		// sv_lms_course_access filter lets Phase 2 grant access another way
		// (e.g. an active all-access pass) without a live enrollment row.
		// Replica statuses: only active/completed enrolments grant access;
		// pending (awaiting approval/payment) and cancelled rows do not.
		$status_ok = $row && in_array( (string) ( $row->status ?? 'active' ), array( 'active', 'completed' ), true );
		$enrolled = $status_ok && ( empty( $row->expires_at ) || strtotime( $row->expires_at ) > strtotime( current_time( 'mysql' ) ) );
		return (bool) apply_filters( 'sv_lms_course_access', (bool) $enrolled, (int) $user_id, (int) $course_id );
	}

	public static function get_enrollment( $user_id, $course_id ) {
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE user_id = %d AND course_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id,
			(int) $course_id
		) );
	}

	/** Paused enrolment: row + progress kept, lesson access suspended (ended cohort session). */
	public static function is_paused( $user_id, $course_id ) {
		if ( ! $user_id || ! $course_id ) {
			return false;
		}
		$row = self::get_enrollment( $user_id, $course_id );
		return $row && 'paused' === (string) ( $row->status ?? '' );
	}

	/**
	 * Enroll a user. Idempotent.
	 * @return true|WP_Error
	 */
	public static function enroll( $user_id, $course_id, $source = 'manual', $extra = array() ) {
		$user_id   = (int) $user_id;
		$course_id = (int) $course_id;
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			return new WP_Error( 'sv_invalid_user', __( 'Invalid user.', 'skillzversity-lms' ) );
		}
		$course = get_post( $course_id );
		if ( ! $course || $course->post_type !== 'sv_course' ) {
			return new WP_Error( 'sv_invalid_course', __( 'Invalid course.', 'skillzversity-lms' ) );
		}
		$existing = self::get_enrollment( $user_id, $course_id );
		if ( $existing ) {
			$expired = ! empty( $existing->expires_at ) && strtotime( $existing->expires_at ) <= strtotime( current_time( 'mysql' ) );
			$status  = (string) ( $existing->status ?? 'active' );
			$want    = isset( $extra['status'] ) ? sanitize_key( $extra['status'] ) : 'active';
			if ( ! $expired && in_array( $status, array( 'active', 'completed' ), true ) ) {
				return true;
			}
			if ( ! $expired && $status === 'pending' && $want === 'pending' ) {
				return true;
			}
			// Expired/paused enrolment: reactivate with a fresh window.
			// A completer reactivates as completed — reactivation must
			// never un-complete an enrollment or wipe completed_at.
			global $wpdb;
			$was_completed = 'completed' === $status
				|| ( ! empty( $existing->completed_at ) && class_exists( 'SV_Progress' ) && SV_Progress::is_fully_complete( $user_id, $course_id ) );
			$update = $was_completed
				? array( 'status' => 'completed', 'enrolled_at' => current_time( 'mysql' ), 'completed_at' => ! empty( $existing->completed_at ) ? $existing->completed_at : current_time( 'mysql' ) )
				: array( 'status' => in_array( $want, array( 'active', 'pending' ), true ) ? $want : 'active', 'enrolled_at' => current_time( 'mysql' ), 'completed_at' => null );
			$formats_u = array( '%s', '%s', '%s' );
			if ( self::has_column( 'expires_at' ) ) {
				$update['expires_at'] = self::expiry_for_source( $source );
				$formats_u[] = '%s';
			}
			if ( self::has_column( 'source' ) ) {
				$update['source'] = $source;
				$formats_u[] = '%s';
			}
			if ( isset( $extra['payment_status'] ) && self::has_column( 'payment_status' ) ) {
				$update['payment_status'] = sanitize_key( $extra['payment_status'] );
				$formats_u[] = '%s';
			}
			if ( isset( $extra['enrolled_by'] ) && self::has_column( 'enrolled_by' ) ) {
				$update['enrolled_by'] = absint( $extra['enrolled_by'] );
				$formats_u[] = '%d';
			}
			$wpdb->update( SV_DB::table( 'enrollments' ), $update, array( 'user_id' => $user_id, 'course_id' => $course_id ), $formats_u, array( '%d', '%d' ) );
			do_action( 'sv_user_enrolled', $user_id, $course_id, $source );
			return true;
		}
		// Phase 2: capacity/waitlist gate. Return a WP_Error to block enrollment.
		$pre = apply_filters( 'sv_lms_pre_enroll', null, $user_id, $course_id, $source );
		if ( $pre instanceof WP_Error ) {
			return $pre;
		}
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		$data = array(
			'user_id'     => $user_id,
			'course_id'   => $course_id,
			'status'      => isset( $extra['status'] ) && in_array( sanitize_key( $extra['status'] ), array( 'active', 'pending' ), true ) ? sanitize_key( $extra['status'] ) : 'active',
			'enrolled_at' => current_time( 'mysql' ),
		);
		$formats = array( '%d', '%d', '%s', '%s' );
		// Phase 2 added source + expires_at columns; include when present.
		if ( self::has_column( 'source' ) ) {
			$data['source'] = $source;
			$formats[] = '%s';
		}
		if ( self::has_column( 'expires_at' ) ) {
			$data['expires_at'] = self::expiry_for_source( $source );
			$formats[] = '%s';
		}
		if ( isset( $extra['payment_status'] ) && self::has_column( 'payment_status' ) ) {
			$data['payment_status'] = sanitize_key( $extra['payment_status'] );
			$formats[] = '%s';
		}
		if ( isset( $extra['enrolled_by'] ) && self::has_column( 'enrolled_by' ) ) {
			$data['enrolled_by'] = absint( $extra['enrolled_by'] );
			$formats[] = '%d';
		}
		$ok = $wpdb->insert( $table, $data, $formats );
		if ( false === $ok ) {
			return new WP_Error( 'sv_enroll_failed', __( 'Enrollment failed.', 'skillzversity-lms' ) );
		}
		do_action( 'sv_user_enrolled', $user_id, $course_id, $source );
		return true;
	}

	/** Whether the enrolments table has a column (Phase 2 additions). */
	public static function has_column( $column ) {
		static $cache = array();
		if ( ! isset( $cache[ $column ] ) ) {
			global $wpdb;
			$table = SV_DB::table( 'enrollments' );
			$cache[ $column ] = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $table . ' LIKE %s', $column ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $cache[ $column ];
	}

	/**
	 * Expiry timestamp for a new enrolment, or null for lifetime access.
	 * Settings: enrollment_expiration + enrollment_expiration_days apply to
	 * every source except subscriptions (their own pass expiry governs).
	 */
	public static function expiry_for_source( $source ) {
		if ( 'subscription' === $source ) {
			return null;
		}
		if ( ! class_exists( 'SV_Settings' ) || ! SV_Settings::bool( 'enrollment_expiration', false ) ) {
			return null;
		}
		$days = max( 1, (int) SV_Settings::get( 'enrollment_expiration_days', 365 ) );
		return gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) + $days * DAY_IN_SECONDS );
	}

	public static function unenroll( $user_id, $course_id ) {
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		$deleted = (bool) $wpdb->delete( $table, array(
			'user_id'   => (int) $user_id,
			'course_id' => (int) $course_id,
		), array( '%d', '%d' ) );
		if ( $deleted ) {
			do_action( 'sv_user_unenrolled', (int) $user_id, (int) $course_id );
		}
		return $deleted;
	}

	/** Replica: change enrollment status (active|pending|cancelled|paused). Fires sv_enrollment_status_changed. */
	public static function set_status( $user_id, $course_id, $status ) {
		$status = sanitize_key( $status );
		if ( ! in_array( $status, array( 'active', 'pending', 'cancelled', 'paused' ), true ) ) {
			return new WP_Error( 'sv_bad_status', __( 'Invalid enrollment status.', 'skillzversity-lms' ) );
		}
		$row = self::get_enrollment( $user_id, $course_id );
		if ( ! $row ) {
			return new WP_Error( 'sv_no_enrollment', __( 'Enrollment not found.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$update = array( 'status' => $status );
		if ( $status === 'active' && ! empty( $row->completed_at ) && class_exists( 'SV_Progress' ) && SV_Progress::is_fully_complete( $user_id, $course_id ) ) {
			// Reactivating a completer restores the completed state;
			// completed_at is preserved (never un-complete on reactivate).
			$status = 'completed';
			$update['status'] = 'completed';
		} elseif ( $status === 'active' && (string) $row->status === 'cancelled' ) {
			$update['enrolled_at'] = current_time( 'mysql' );
			$update['completed_at'] = null;
		}
		$ok = $wpdb->update( SV_DB::table( 'enrollments' ), $update, array( 'user_id' => (int) $user_id, 'course_id' => (int) $course_id ), array_fill( 0, count( $update ), '%s' ), array( '%d', '%d' ) );
		if ( false === $ok ) {
			return new WP_Error( 'sv_status_failed', __( 'Could not update enrollment status.', 'skillzversity-lms' ) );
		}
		do_action( 'sv_enrollment_status_changed', (int) $user_id, (int) $course_id, $status, (string) $row->status );
		if ( $status === 'active' ) {
			do_action( 'sv_user_enrolled', (int) $user_id, (int) $course_id, 'status_change' );
		}
		return true;
	}

	public static function mark_completed( $user_id, $course_id ) {
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		$wpdb->update( $table, array(
			'status'       => 'completed',
			'completed_at' => current_time( 'mysql' ),
		), array(
			'user_id'   => (int) $user_id,
			'course_id' => (int) $course_id,
		), array( '%s', '%s' ), array( '%d', '%d' ) );
		do_action( 'sv_course_completed', $user_id, $course_id );
	}

	public static function my_courses( $user_id ) {
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE user_id = %d ORDER BY enrolled_at DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id
		) );
	}

	public static function student_count( $course_id ) {
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE course_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $course_id
		) );
	}

	public static function completion_count( $course_id ) {
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE course_id = %d AND status = 'completed'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $course_id
		) );
	}

	/**
	 * Can the user access a lesson/quiz item?
	 * With Course Content Access on, any logged-in user may VIEW items;
	 * progress still requires enrolment (enforced in SV_Progress/SV_Quiz).
	 */
	public static function can_access_item( $user_id, $item_id ) {
		if ( ! $user_id ) {
			return false;
		}
		$course_id = SV_CPT::item_course_id( $item_id );
		if ( ! $course_id ) {
			return user_can( $user_id, 'manage_options' );
		}
		if ( SV_CPT::is_course_instructor( $user_id, $course_id ) ) {
			return true;
		}
		if ( self::is_enrolled( $user_id, $course_id ) ) {
			return true;
		}
		return class_exists( 'SV_Settings' ) && SV_Settings::bool( 'course_content_access', false );
	}

	public static function price_type( $course_id ) {
		$type = get_post_meta( $course_id, '_sv_price_type', true );
		return $type === 'paid' ? 'paid' : 'free';
	}

	public static function product_id( $course_id ) {
		return (int) get_post_meta( $course_id, '_sv_product_id', true );
	}

	/** Course linked to a WooCommerce product (product meta _sv_course_id, or course _sv_product_id). */
	public static function course_for_product( $product_id ) {
		$course_id = (int) get_post_meta( $product_id, '_sv_course_id', true );
		if ( $course_id ) {
			return $course_id;
		}
		$found = get_posts( array(
			'post_type'      => 'sv_course',
			'post_status'    => 'publish',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_query'     => array( array( 'key' => '_sv_product_id', 'value' => (int) $product_id ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		) );
		return $found ? (int) $found[0] : 0;
	}

	// ---------------------------------------------------------------------
	// AJAX / form handlers (free courses)
	// ---------------------------------------------------------------------

	public static function ajax_enroll() {
		check_ajax_referer( 'sv_lms_nonce', 'nonce' );
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please log in to enroll.', 'skillzversity-lms' ) ), 401 );
		}
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$result = self::enroll_free_course( get_current_user_id(), $course_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}
		wp_send_json_success( array(
			'message'   => __( 'Enrolled successfully.', 'skillzversity-lms' ),
			'learn_url' => SV_LMS::learn_url( $course_id ),
		) );
	}

	public static function handle_form_enroll() {
		if ( ! isset( $_POST['sv_enroll_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sv_enroll_nonce'] ) ), 'sv_enroll' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( isset( $_POST['redirect'] ) ? esc_url_raw( wp_unslash( $_POST['redirect'] ) ) : home_url( '/' ) ) );
			exit;
		}
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$result = self::enroll_free_course( get_current_user_id(), $course_id );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( 'sv_error', rawurlencode( $result->get_error_message() ), get_permalink( $course_id ) ) );
			exit;
		}
		wp_safe_redirect( SV_LMS::learn_url( $course_id ) );
		exit;
	}

	/** Free-course self-enrollment guard. */
	public static function enroll_free_course( $user_id, $course_id ) {
		$course = get_post( $course_id );
		if ( ! $course || $course->post_type !== 'sv_course' || $course->post_status !== 'publish' ) {
			return new WP_Error( 'sv_invalid_course', __( 'Course not found.', 'skillzversity-lms' ) );
		}
		if ( self::price_type( $course_id ) !== 'free' && ! SV_CPT::is_course_instructor( $user_id, $course_id ) ) {
			return new WP_Error( 'sv_paid_course', __( 'This is a paid course. Please complete checkout to enroll.', 'skillzversity-lms' ) );
		}
		return self::enroll( $user_id, $course_id, 'free' );
	}
}
