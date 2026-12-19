<?php
/**
 * Lesson/quiz progress tracking and course completion.
 *
 * Settings enforcement (SV_Settings):
 *  - completion_process=strict: an item can only be completed once every
 *    earlier item in curriculum order is complete.
 *  - video_completion_control: video lessons require the configured
 *    watched percentage (tracked via sv_video_progress) before completion.
 *  - auto_complete=0: reaching 100% does not finish the course; the
 *    student presses "Complete course" (sv_complete_course).
 *  - course_retake: sv_retake_course resets progress for a fresh run.
 *  - course_content_access: logged-in previewers auto-enrol on free
 *    courses when they start tracking progress; paid courses require
 *    enrolment first.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Progress {

	public static function init() {
		add_action( 'wp_ajax_sv_mark_complete', array( __CLASS__, 'ajax_mark_complete' ) );
		add_action( 'wp_ajax_sv_complete_course', array( __CLASS__, 'ajax_complete_course' ) );
		add_action( 'wp_ajax_sv_retake_course', array( __CLASS__, 'ajax_retake_course' ) );
		add_action( 'wp_ajax_sv_video_progress', array( __CLASS__, 'ajax_video_progress' ) );
	}

	/** Settings helper that degrades gracefully if the settings core is absent. */
	private static function setting( $key, $default = null ) {
		return class_exists( 'SV_Settings' ) ? SV_Settings::get( $key, $default ) : $default;
	}

	private static function setting_bool( $key, $default = false ) {
		return class_exists( 'SV_Settings' ) ? SV_Settings::bool( $key, $default ) : (bool) $default;
	}

	public static function is_strict() {
		return 'strict' === (string) self::setting( 'completion_process', 'flexible' );
	}

	public static function is_item_completed( $user_id, $item_id ) {
		global $wpdb;
		$table = SV_DB::table( 'progress' );
		$id = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE user_id = %d AND item_id = %d AND status = 'completed'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id,
			(int) $item_id
		) );
		return (bool) $id;
	}

	/** @return int[] completed item IDs for user+course */
	public static function completed_item_ids( $user_id, $course_id ) {
		global $wpdb;
		$table = SV_DB::table( 'progress' );
		$rows = $wpdb->get_col( $wpdb->prepare(
			"SELECT item_id FROM {$table} WHERE user_id = %d AND course_id = %d AND status = 'completed'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id,
			(int) $course_id
		) );
		return array_map( 'intval', (array) $rows );
	}

	/** Course completion percent 0-100. */
	public static function course_percent( $user_id, $course_id ) {
		$total = SV_CPT::course_item_count( $course_id );
		if ( $total === 0 ) {
			return 0;
		}
		$done = count( array_intersect( self::completed_item_ids( $user_id, $course_id ), SV_CPT::course_item_ids( $course_id ) ) );
		return (int) round( ( $done / $total ) * 100 );
	}

	/**
	 * True only when every lesson and quiz in the course is complete.
	 * Completion and certificates require this exact check, never a
	 * rounded percentage.
	 */
	public static function is_fully_complete( $user_id, $course_id ) {
		$total = SV_CPT::course_item_count( $course_id );
		if ( $total === 0 ) {
			return false;
		}
		$done = count( array_intersect( self::completed_item_ids( $user_id, $course_id ), SV_CPT::course_item_ids( $course_id ) ) );
		return $done >= $total;
	}

	/** First incomplete item ID in curriculum order (0 when all complete). */
	public static function first_incomplete_item( $user_id, $course_id ) {
		$completed = self::completed_item_ids( $user_id, $course_id );
		foreach ( SV_CPT::course_item_ids( $course_id ) as $candidate ) {
			if ( ! in_array( $candidate, $completed, true ) ) {
				return (int) $candidate;
			}
		}
		return 0;
	}

	/**
	 * Strict mode: an item is locked while any earlier item is incomplete.
	 * Completed items and the first incomplete item are always open.
	 * Course instructors/admins are never locked out.
	 */
	public static function is_item_locked( $user_id, $course_id, $item_id ) {
		if ( ! self::is_strict() || ! $user_id || ! $course_id || ! $item_id ) {
			return false;
		}
		if ( SV_CPT::is_course_instructor( $user_id, $course_id ) ) {
			return false;
		}
		$ids = SV_CPT::course_item_ids( $course_id );
		$pos = array_search( (int) $item_id, $ids, true );
		if ( false === $pos || 0 === $pos ) {
			return false;
		}
		$completed = self::completed_item_ids( $user_id, $course_id );
		if ( in_array( (int) $item_id, $completed, true ) ) {
			return false;
		}
		for ( $i = 0; $i < $pos; $i++ ) {
			if ( ! in_array( $ids[ $i ], $completed, true ) ) {
				return true;
			}
		}
		return false;
	}

	/** Next item ID after $item_id in curriculum order (0 when last). */
	public static function next_item_id( $course_id, $item_id ) {
		$ids = SV_CPT::course_item_ids( $course_id );
		$pos = array_search( (int) $item_id, $ids, true );
		if ( false === $pos || $pos >= count( $ids ) - 1 ) {
			return 0;
		}
		return (int) $ids[ $pos + 1 ];
	}

	// ---------------------------------------------------------------------
	// Video watched-percent tracking
	// ---------------------------------------------------------------------

	/** Highest watched percent recorded for a lesson (0-100). */
	public static function video_percent( $user_id, $lesson_id ) {
		return max( 0, min( 100, (float) get_user_meta( (int) $user_id, 'sv_video_pct_' . (int) $lesson_id, true ) ) );
	}

	/** Store a watched percent, keeping the maximum. Returns stored value. */
	public static function record_video_percent( $user_id, $lesson_id, $percent ) {
		$percent = max( 0, min( 100, (float) $percent ) );
		$current = self::video_percent( $user_id, $lesson_id );
		if ( $percent > $current ) {
			update_user_meta( (int) $user_id, 'sv_video_pct_' . (int) $lesson_id, $percent );
			return $percent;
		}
		return $current;
	}

	/**
	 * Whether the video-completion gate applies to a lesson: control is on,
	 * the lesson has an embeddable video the player can actually track.
	 * Lessons whose source is disallowed / rendered as a watch link are not
	 * gated (the student cannot watch inside the player).
	 */
	public static function video_gate_applies( $lesson_id ) {
		if ( ! self::setting_bool( 'video_completion_control', false ) ) {
			return false;
		}
		$type = (string) get_post_meta( $lesson_id, '_sv_lesson_type', true );
		$url  = (string) get_post_meta( $lesson_id, '_sv_video_url', true );
		if ( '' === $url || 'text' === $type ) {
			return false;
		}
		$source = SV_Shortcodes::video_source_type( $lesson_id );
		$allowed = (array) self::setting( 'video_sources', array( 'html5', 'external', 'youtube', 'vimeo', 'embed', 'shortcode' ) );
		if ( ! in_array( $source, $allowed, true ) ) {
			return false;
		}
		if ( 'youtube' === $source && ! self::setting_bool( 'player_youtube', true ) ) {
			return false;
		}
		if ( 'vimeo' === $source && ! self::setting_bool( 'player_vimeo', true ) ) {
			return false;
		}
		return in_array( $source, array( 'html5', 'youtube', 'vimeo', 'external', 'embed' ), true );
	}

	public static function video_required_percent() {
		$required = (int) self::setting( 'video_required_percent', 80 );
		return max( 1, min( 100, $required ) );
	}

	// ---------------------------------------------------------------------
	// Completion
	// ---------------------------------------------------------------------

	/**
	 * Mark an item complete. Triggers course completion + certificate at
	 * 100% when auto_complete is on; otherwise flags needs_manual_completion.
	 * @return array{percent:int,course_completed:bool,certificate:?array,next_url:string,needs_manual_completion:bool}|WP_Error
	 */
	public static function mark_complete( $user_id, $item_id ) {
		$item = get_post( $item_id );
		if ( ! $item || ! in_array( $item->post_type, array( 'sv_lesson', 'sv_quiz' ), true ) ) {
			return new WP_Error( 'sv_invalid_item', __( 'Invalid lesson or quiz.', 'skillzversity-lms' ) );
		}
		$course_id = SV_CPT::item_course_id( $item_id );
		$is_instructor = $course_id && SV_CPT::is_course_instructor( $user_id, $course_id );

		if ( ! SV_Enrollment::is_enrolled( $user_id, $course_id ) && ! $is_instructor ) {
			if ( ! SV_Enrollment::can_access_item( $user_id, $item_id ) ) {
				return new WP_Error( 'sv_not_enrolled', __( 'You must be enrolled to track progress.', 'skillzversity-lms' ) );
			}
			// Course Content Access preview: free courses auto-enrol so
			// progress can be saved; paid courses require enrolment first.
			if ( 'free' === SV_Enrollment::price_type( $course_id ) ) {
				$enrolled = SV_Enrollment::enroll( $user_id, $course_id, 'free' );
				if ( is_wp_error( $enrolled ) ) {
					return $enrolled;
				}
			} else {
				return new WP_Error( 'sv_enroll_required', __( 'Enrol in this course to track your progress and earn a certificate.', 'skillzversity-lms' ) );
			}
		}

		// Strict order: earlier items must be complete first.
		if ( self::is_item_locked( $user_id, $course_id, $item_id ) ) {
			return new WP_Error( 'sv_item_locked', __( 'Complete the previous lesson first — this course unlocks one item at a time.', 'skillzversity-lms' ) );
		}

		$item_type = $item->post_type === 'sv_quiz' ? 'quiz' : 'lesson';

		// Video lessons must be watched to the required percent.
		if ( 'lesson' === $item_type && ! $is_instructor && self::video_gate_applies( $item_id ) && ! self::is_item_completed( $user_id, $item_id ) ) {
			$required = self::video_required_percent();
			$watched  = self::video_percent( $user_id, $item_id );
			if ( $watched < $required ) {
				return new WP_Error( 'sv_video_incomplete', sprintf(
					/* translators: 1: required percent, 2: watched percent */
					__( 'Watch at least %1$d%% of this video to mark it complete (you are at %2$d%%).', 'skillzversity-lms' ),
					$required,
					(int) floor( $watched )
				) );
			}
		}

		// Quizzes only complete via a passed attempt (prevents bypassing the quiz).
		if ( $item_type === 'quiz' && ! self::is_item_completed( $user_id, $item_id ) ) {
			global $wpdb;
			$attempts = SV_DB::table( 'quiz_attempts' );
			$passed = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$attempts} WHERE user_id = %d AND quiz_id = %d AND passed = 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $user_id,
				(int) $item_id
			) );
			if ( ! $passed ) {
				return new WP_Error( 'sv_quiz_not_passed', __( 'Pass the quiz to complete it.', 'skillzversity-lms' ) );
			}
		}

		if ( ! self::is_item_completed( $user_id, $item_id ) ) {
			global $wpdb;
			$table = SV_DB::table( 'progress' );
			$wpdb->insert( $table, array(
				'user_id'      => (int) $user_id,
				'course_id'    => (int) $course_id,
				'item_id'      => (int) $item_id,
				'item_type'    => $item_type,
				'status'       => 'completed',
				'completed_at' => current_time( 'mysql' ),
			), array( '%d', '%d', '%d', '%s', '%s', '%s' ) );
			do_action( 'sv_item_completed', $user_id, $item_id, $course_id );
		}

		$percent   = self::course_percent( $user_id, $course_id );
		$completed = false;
		$cert      = null;
		$needs_manual = false;

		if ( $course_id && self::is_fully_complete( $user_id, $course_id ) ) {
			$enrollment = SV_Enrollment::get_enrollment( $user_id, $course_id );
			if ( self::setting_bool( 'auto_complete', true ) ) {
				if ( $enrollment && $enrollment->status !== 'completed' ) {
					SV_Enrollment::mark_completed( $user_id, $course_id );
					$completed = true;
				} elseif ( $enrollment ) {
					$completed = true;
				}
				$issued = SV_Certificates::issue( $user_id, $course_id );
				if ( ! is_wp_error( $issued ) ) {
					$cert = array(
						'code' => $issued['code'],
						'url'  => SV_Certificates::url( $issued['code'] ),
					);
				}
			} else {
				// Manual completion: wait for the "Complete course" button.
				if ( $enrollment && 'completed' === $enrollment->status ) {
					$completed = true;
					$existing = SV_Certificates::get_for_user_course( $user_id, $course_id );
					if ( $existing ) {
						$cert = array( 'code' => $existing->cert_code, 'url' => SV_Certificates::url( $existing->cert_code ) );
					}
				} else {
					$needs_manual = true;
				}
			}
		}

		$next_id  = $course_id ? self::next_item_id( $course_id, $item_id ) : 0;
		$next_url = $next_id ? add_query_arg( 'item', $next_id, SV_LMS::learn_url( $course_id ) ) : '';

		return array(
			'percent'                 => $percent,
			'course_completed'        => $completed,
			'certificate'             => $cert,
			'next_url'                => $next_url,
			'needs_manual_completion' => $needs_manual,
		);
	}

	/**
	 * Finish a course manually (auto_complete off): requires 100% progress,
	 * marks the enrolment completed and issues the certificate.
	 * @return array{course_completed:bool,certificate:?array}|WP_Error
	 */
	public static function complete_course( $user_id, $course_id ) {
		$course = get_post( $course_id );
		if ( ! $course || 'sv_course' !== $course->post_type ) {
			return new WP_Error( 'sv_invalid_course', __( 'Course not found.', 'skillzversity-lms' ) );
		}
		$enrollment = SV_Enrollment::get_enrollment( $user_id, $course_id );
		if ( ! $enrollment && ! SV_CPT::is_course_instructor( $user_id, $course_id ) ) {
			return new WP_Error( 'sv_not_enrolled', __( 'You must be enrolled to complete this course.', 'skillzversity-lms' ) );
		}
		if ( ! self::is_fully_complete( $user_id, $course_id ) ) {
			return new WP_Error( 'sv_course_incomplete', __( 'Finish every lesson and quiz first — then you can complete the course.', 'skillzversity-lms' ) );
		}
		if ( $enrollment && 'completed' !== $enrollment->status ) {
			SV_Enrollment::mark_completed( $user_id, $course_id );
		}
		$cert = null;
		$issued = SV_Certificates::issue( $user_id, $course_id );
		if ( ! is_wp_error( $issued ) ) {
			$cert = array( 'code' => $issued['code'], 'url' => SV_Certificates::url( $issued['code'] ) );
		}
		return array( 'course_completed' => true, 'certificate' => $cert );
	}

	/**
	 * Retake a course: wipe progress + video percentages, reactivate the
	 * enrolment and delete the certificate so a fresh one is earned.
	 * @return array{retaken:bool,certificate_deleted:bool,learn_url:string}|WP_Error
	 */
	public static function retake_course( $user_id, $course_id ) {
		if ( ! self::setting_bool( 'course_retake', false ) ) {
			return new WP_Error( 'sv_retake_disabled', __( 'Course retakes are not enabled.', 'skillzversity-lms' ) );
		}
		$enrollment = SV_Enrollment::get_enrollment( $user_id, $course_id );
		if ( ! $enrollment ) {
			return new WP_Error( 'sv_not_enrolled', __( 'You must be enrolled to retake this course.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$wpdb->delete( SV_DB::table( 'progress' ), array( 'user_id' => (int) $user_id, 'course_id' => (int) $course_id ), array( '%d', '%d' ) );
		foreach ( SV_CPT::course_item_ids( $course_id ) as $item_id ) {
			delete_user_meta( (int) $user_id, 'sv_video_pct_' . (int) $item_id );
		}
		$cert_deleted = (bool) $wpdb->delete( SV_DB::table( 'certificates' ), array( 'user_id' => (int) $user_id, 'course_id' => (int) $course_id ), array( '%d', '%d' ) );
		$wpdb->update( SV_DB::table( 'enrollments' ), array( 'status' => 'active', 'completed_at' => null ), array( 'user_id' => (int) $user_id, 'course_id' => (int) $course_id ), array( '%s', '%s' ), array( '%d', '%d' ) );
		do_action( 'sv_course_retaken', $user_id, $course_id );
		return array(
			'retaken'             => true,
			'certificate_deleted' => $cert_deleted,
			'learn_url'           => SV_LMS::learn_url( $course_id ),
		);
	}

	// ---------------------------------------------------------------------
	// AJAX
	// ---------------------------------------------------------------------

	public static function ajax_mark_complete() {
		check_ajax_referer( 'sv_lms_nonce', 'nonce' );
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please log in.', 'skillzversity-lms' ) ), 401 );
		}
		$item_id = isset( $_POST['item_id'] ) ? absint( $_POST['item_id'] ) : 0;
		$result  = self::mark_complete( get_current_user_id(), $item_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ), 403 );
		}
		wp_send_json_success( $result );
	}

	public static function ajax_complete_course() {
		check_ajax_referer( 'sv_lms_nonce', 'nonce' );
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please log in.', 'skillzversity-lms' ) ), 401 );
		}
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$result = self::complete_course( get_current_user_id(), $course_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 403 );
		}
		wp_send_json_success( $result );
	}

	public static function ajax_retake_course() {
		check_ajax_referer( 'sv_lms_nonce', 'nonce' );
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please log in.', 'skillzversity-lms' ) ), 401 );
		}
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$result = self::retake_course( get_current_user_id(), $course_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 403 );
		}
		wp_send_json_success( $result );
	}

	public static function ajax_video_progress() {
		check_ajax_referer( 'sv_lms_nonce', 'nonce' );
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please log in.', 'skillzversity-lms' ) ), 401 );
		}
		$lesson_id = isset( $_POST['lesson_id'] ) ? absint( $_POST['lesson_id'] ) : 0;
		$percent   = isset( $_POST['percent'] ) ? (float) $_POST['percent'] : 0;
		$lesson = get_post( $lesson_id );
		if ( ! $lesson || 'sv_lesson' !== $lesson->post_type ) {
			wp_send_json_error( array( 'message' => __( 'Invalid lesson.', 'skillzversity-lms' ) ), 400 );
		}
		$user_id = get_current_user_id();
		// D-3 (QA 2026-12-18): only users who may open this lesson may
		// record watch progress (was: any logged-in user could pre-seed
		// 100% for any lesson, then enrol and skip the video gate).
		if ( ! SV_Enrollment::can_access_item( $user_id, $lesson_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Enroll to track progress for this lesson.', 'skillzversity-lms' ) ), 403 );
		}
		// Sanity: clamp to 0-100 (record_video_percent also stores the
		// monotonic maximum, so progress can never move backwards).
		$percent = max( 0, min( 100, $percent ) );
		// Require trackable-video context: the player only reports for
		// lessons rendered with a video source (meta-driven), so a
		// report for a text lesson is not legitimate player traffic.
		$video_url  = (string) get_post_meta( $lesson_id, '_sv_video_url', true );
		$lesson_type = (string) get_post_meta( $lesson_id, '_sv_lesson_type', true );
		if ( '' === $video_url && ! in_array( $lesson_type, array( 'embed', 'shortcode' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'This lesson has no trackable video.', 'skillzversity-lms' ) ), 400 );
		}
		$stored = self::record_video_percent( $user_id, $lesson_id, $percent );
		wp_send_json_success( array(
			'percent'  => $stored,
			'required' => self::video_required_percent(),
			'met'      => $stored >= self::video_required_percent(),
		) );
	}
}
