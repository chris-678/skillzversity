<?php
/**
 * Phase 2 (Workstream B) — shared helpers, assets, completion guards.
 *
 * Loader wiring (coordinator): require the phase2 files, then call
 * SV_P2B_Core::register_all() once during plugin boot.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2B_Core {

	public static function register() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_player' ), 20 );
		// Completion guards run before SV_Progress / SV_Quiz handlers (priority 10).
		add_action( 'wp_ajax_sv_mark_complete', array( __CLASS__, 'guard_ajax_complete' ), 1 );
		add_action( 'wp_ajax_sv_submit_quiz', array( __CLASS__, 'guard_ajax_quiz' ), 1 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'guard_rest' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
	}

	/** Register every Phase 2B class (convenience for the coordinator's loader). */
	public static function register_all() {
		SV_P2_DB::register();
		self::register();
		SV_P2_Announcements::register();
		SV_P2_Assignments::register();
		SV_P2_Quiz_Attempts::register();
		SV_P2_QA::register();
		SV_P2_Drip::register();
		SV_P2_Reviews::register();
		SV_P2_Live::register();
		SV_P2_Player::register();
		SV_P2_Migrate_History::register();
	}

	// ---------------------------------------------------------------------
	// Permissions
	// ---------------------------------------------------------------------

	/** Admin, or the instructor of this course. */
	public static function can_manage_course( $user_id, $course_id ) {
		if ( ! $user_id || ! $course_id ) {
			return false;
		}
		if ( user_can( $user_id, 'manage_options' ) ) {
			return true;
		}
		return SV_CPT::is_course_instructor( $user_id, $course_id );
	}

	public static function is_instructor_user( $user_id ) {
		return $user_id && ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'sv_manage_courses' ) );
	}

	/** Courses the user may manage (all for admins, own for instructors). */
	public static function manageable_courses( $user_id ) {
		$args = array(
			'post_type'      => 'sv_course',
			'post_status'    => array( 'publish', 'draft' ),
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		);
		$courses = get_posts( $args );
		if ( user_can( $user_id, 'manage_options' ) ) {
			return $courses;
		}
		return array_values( array_filter( $courses, function ( $course ) use ( $user_id ) {
			return SV_CPT::is_course_instructor( $user_id, $course->ID );
		} ) );
	}

	public static function require_login() {
		return is_user_logged_in() ? true : new WP_Error( 'sv_p2_login', __( 'Please log in.', 'skillzversity-lms' ), array( 'status' => 401 ) );
	}

	public static function forbidden( $message = '' ) {
		return new WP_Error( 'sv_p2_forbidden', $message ?: __( 'You do not have permission to do that.', 'skillzversity-lms' ), array( 'status' => 403 ) );
	}

	// ---------------------------------------------------------------------
	// Assets (lazy: player + shortcode pages only, never the homepage)
	// ---------------------------------------------------------------------

	public static function register_assets() {
		$base = SV_LMS_URL . 'includes/phase2/assets/';
		wp_register_style( 'sv-p2b', $base . 'sv-p2b.css', array( 'sv-lms' ), SV_P2_DB::VERSION . '.' . filemtime( SV_LMS_DIR . 'includes/phase2/assets/sv-p2b.css' ) );
		wp_register_script( 'sv-p2b', $base . 'sv-p2b.js', array(), SV_P2_DB::VERSION, true );
		wp_localize_script( 'sv-p2b', 'svP2B', array(
			'restUrl' => esc_url_raw( rest_url( 'sv-lms/v1/' ) ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'i18n'    => array(
				'sending'     => __( 'Sending…', 'skillzversity-lms' ),
				'saved'       => __( 'Saved.', 'skillzversity-lms' ),
				'error'       => __( 'Something went wrong. Please try again.', 'skillzversity-lms' ),
				'confirmDel'  => __( 'Delete this? This cannot be undone.', 'skillzversity-lms' ),
				'locked'      => __( 'Locked', 'skillzversity-lms' ),
				'liveNow'     => __( 'Live now', 'skillzversity-lms' ),
				'join'        => __( 'Join session', 'skillzversity-lms' ),
				'askFirst'    => __( 'No questions yet. Ask the first one below.', 'skillzversity-lms' ),
			),
		) );
	}

	public static function enqueue() {
		wp_enqueue_style( 'sv-lms' );
		wp_enqueue_script( 'sv-lms' );
		wp_enqueue_style( 'sv-p2b' );
		wp_enqueue_script( 'sv-p2b' );
	}

	/** Player assets only on the /learn/ virtual page. */
	public static function maybe_enqueue_player() {
		if ( get_query_var( 'sv_learn' ) ) {
			self::enqueue();
		}
	}

	/** Admin assets only on Phase 2B screens. */
	public static function admin_assets( $hook ) {
		$ours = array( 'sv-p2-announcements', 'sv-p2-grading', 'sv-p2-qa', 'sv-p2-attempts', 'sv-p2-reviews', 'sv-p2-live' );
		$match = false;
		foreach ( $ours as $slug ) {
			if ( strpos( (string) $hook, $slug ) !== false ) {
				$match = true;
				break;
			}
		}
		if ( ! $match ) {
			return;
		}
		wp_enqueue_style( 'sv-p2b-admin', SV_LMS_URL . 'includes/phase2/assets/sv-p2b.css', array(), SV_P2_DB::VERSION . '.' . filemtime( SV_LMS_DIR . 'includes/phase2/assets/sv-p2b.css' ) );
	}

	// ---------------------------------------------------------------------
	// Progress helpers
	// ---------------------------------------------------------------------

	/** Remove a completion row and reopen a completed enrollment if needed. */
	public static function uncomplete_item( $user_id, $item_id ) {
		global $wpdb;
		$table = SV_DB::table( 'progress' );
		$wpdb->delete( $table, array( 'user_id' => (int) $user_id, 'item_id' => (int) $item_id ), array( '%d', '%d' ) );
		$course_id = SV_CPT::item_course_id( $item_id );
		if ( $course_id ) {
			$enrollment = SV_Enrollment::get_enrollment( $user_id, $course_id );
			if ( $enrollment && $enrollment->status === 'completed' && SV_Progress::course_percent( $user_id, $course_id ) < 100 ) {
				$wpdb->update(
					SV_DB::table( 'enrollments' ),
					array( 'status' => 'active', 'completed_at' => null ),
					array( 'user_id' => (int) $user_id, 'course_id' => (int) $course_id ),
					array( '%s', '%s' ),
					array( '%d', '%d' )
				);
			}
		}
		do_action( 'sv_p2_item_uncompleted', $user_id, $item_id, $course_id );
	}

	/** Replicate the player's current-item resolution. */
	public static function current_item_id( $course_id, $user_id ) {
		$item_ids = SV_CPT::course_item_ids( $course_id );
		$item_id  = isset( $_GET['item'] ) ? absint( $_GET['item'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $item_id && in_array( $item_id, $item_ids, true ) ) {
			return $item_id;
		}
		$completed = SV_Progress::completed_item_ids( $user_id, $course_id );
		foreach ( $item_ids as $candidate ) {
			if ( ! in_array( $candidate, $completed, true ) ) {
				return $candidate;
			}
		}
		return $item_ids ? $item_ids[0] : 0;
	}

	// ---------------------------------------------------------------------
	// Completion guards (drip lock + assignment pass requirement)
	// ---------------------------------------------------------------------

	/**
	 * @return true|WP_Error true when the item may be completed/submitted now.
	 */
	public static function completion_allowed( $user_id, $item_id ) {
		if ( SV_P2_Drip::is_locked( $user_id, $item_id ) ) {
			$unlock = SV_P2_Drip::unlock_at( $user_id, $item_id );
			return new WP_Error(
				'sv_p2_locked',
				sprintf(
					/* translators: %s: unlock date */
					__( 'This lesson is locked until %s.', 'skillzversity-lms' ),
					$unlock ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $unlock ) : ''
				),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	public static function assignment_gate( $user_id, $item_id ) {
		if ( ! SV_P2_Assignments::is_assignment( $item_id ) ) {
			return true;
		}
		if ( SV_P2_Assignments::has_passed( $user_id, $item_id ) ) {
			return true;
		}
		return new WP_Error( 'sv_p2_assignment_not_passed', __( 'Submit this assignment and pass it to complete the lesson.', 'skillzversity-lms' ), array( 'status' => 403 ) );
	}

	public static function guard_ajax_complete() {
		if ( ! is_user_logged_in() ) {
			return; // SV_Progress returns its own 401.
		}
		$item_id = isset( $_POST['item_id'] ) ? absint( $_POST['item_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $item_id ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( self::can_manage_course( $user_id, SV_CPT::item_course_id( $item_id ) ) ) {
			return;
		}
		$check = self::completion_allowed( $user_id, $item_id );
		if ( is_wp_error( $check ) ) {
			wp_send_json_error( array( 'message' => $check->get_error_message() ), 403 );
		}
		$check = self::assignment_gate( $user_id, $item_id );
		if ( is_wp_error( $check ) ) {
			wp_send_json_error( array( 'message' => $check->get_error_message() ), 403 );
		}
	}

	public static function guard_ajax_quiz() {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$quiz_id = isset( $_POST['quiz_id'] ) ? absint( $_POST['quiz_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $quiz_id ) {
			return;
		}
		$user_id = get_current_user_id();
		if ( self::can_manage_course( $user_id, SV_CPT::item_course_id( $quiz_id ) ) ) {
			return;
		}
		$check = self::completion_allowed( $user_id, $quiz_id );
		if ( is_wp_error( $check ) ) {
			wp_send_json_error( array( 'message' => $check->get_error_message() ), 403 );
		}
	}

	public static function guard_rest( $result, $server, $request ) {
		if ( null !== $result ) {
			return $result;
		}
		$route = $request->get_route();
		if ( '/sv-lms/v1/progress/complete' === $route ) {
			$user_id = get_current_user_id();
			$item_id = absint( $request->get_param( 'item_id' ) );
			if ( $user_id && $item_id && ! self::can_manage_course( $user_id, SV_CPT::item_course_id( $item_id ) ) ) {
				$check = self::completion_allowed( $user_id, $item_id );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
				$check = self::assignment_gate( $user_id, $item_id );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
			}
		}
		if ( '/sv-lms/v1/quiz/submit' === $route ) {
			$user_id = get_current_user_id();
			$quiz_id = absint( $request->get_param( 'quiz_id' ) );
			if ( $user_id && $quiz_id && ! self::can_manage_course( $user_id, SV_CPT::item_course_id( $quiz_id ) ) ) {
				$check = self::completion_allowed( $user_id, $quiz_id );
				if ( is_wp_error( $check ) ) {
					return $check;
				}
			}
		}
		return $result;
	}

	// ---------------------------------------------------------------------
	// Small render helpers
	// ---------------------------------------------------------------------

	public static function stars( $rating ) {
		$rating = max( 0, min( 5, (float) $rating ) );
		$full   = (int) floor( $rating );
		$out    = '<span class="sv-p2-stars" aria-label="' . esc_attr( sprintf( __( '%s out of 5 stars', 'skillzversity-lms' ), number_format_i18n( $rating, 1 ) ) ) . '">';
		for ( $i = 1; $i <= 5; $i++ ) {
			$out .= '<span aria-hidden="true" class="' . ( $i <= $full ? 'is-on' : '' ) . '">★</span>';
		}
		$out .= '</span>';
		return $out;
	}

	public static function avatar_name( $user_id ) {
		$user = get_userdata( $user_id );
		return $user ? $user->display_name : __( 'Former student', 'skillzversity-lms' );
	}

	public static function admin_notice() {
		if ( isset( $_GET['sv_p2_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['sv_p2_msg'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( isset( $_GET['sv_p2_err'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['sv_p2_err'] ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	}

	public static function redirect_admin( $page, $args = array() ) {
		wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $page ), $args ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
