<?php
/**
 * Skillzversity LMS replica — segment 7: Students.
 *
 * Tutor-style students list: avatar/name, email with verified badge,
 * registration date, courses taken, Clear Sessions / Details actions.
 * Bulk: Delete Permanently (removes the user + all LMS data rows).
 *
 * Student definition: a user with at least one enrollment row, OR a
 * subscriber-role user who is not an administrator (matches the Phase 2
 * students screen's enrollment-exists query, widened per the replica
 * brief). Instructors only see students enrolled in their own courses.
 *
 * Email-verified rule (green badge): the user has a confirmed email when
 * any of these holds —
 *   1. user meta `sv_social_email_verified` or `_sv_email_verified` is truthy;
 *   2. a social account is linked (`sv_social_google_id` / `sv_social_facebook_id`);
 *   3. WordPress holds no pending activation key (`user_activation_key`
 *      empty) and no pending Tutor verification (`tutor_require_email_verification`
 *      empty) — i.e. the account completed registration/confirmation.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Students {

	const CAP      = 'sv_manage_enrollments';
	const PER_PAGE = 20;

	public static function register() {
		add_action( 'wp_ajax_svr_student_clear_sessions', array( __CLASS__, 'ajax_clear_sessions' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_bulk' ) );
		// Instructors (sv_manage_courses) manage enrolments for their own
		// courses in Tutor; the sv_instructor role lacks
		// sv_manage_enrollments, so grant it dynamically to course
		// managers. Every handler still enforces per-course scoping.
		add_filter( 'user_has_cap', array( __CLASS__, 'grant_enrollment_cap' ), 10, 3 );
	}

	public static function grant_enrollment_cap( $allcaps, $caps, $args ) {
		if ( ! empty( $allcaps['sv_manage_courses'] ) && empty( $allcaps['sv_manage_enrollments'] ) ) {
			$allcaps['sv_manage_enrollments'] = true;
		}
		return $allcaps;
	}

	// ---------------------------------------------------------------------
	// Query
	// ---------------------------------------------------------------------

	/**
	 * Build the students query for the current filters.
	 *
	 * @return array{rows:object[], total:int}
	 */
	public static function query_students( $args ) {
		global $wpdb;
		$enr    = SV_DB::table( 'enrollments' );
		$search = (string) ( $args['search'] ?? '' );
		$course = (int) ( $args['course_id'] ?? 0 );
		$from   = (string) ( $args['date_from'] ?? '' );
		$to     = (string) ( $args['date_to'] ?? '' );
		$paged  = max( 1, (int) ( $args['paged'] ?? 1 ) );

		$visible = SV_Replica_Core::visible_course_ids();
		$where   = array();
		$params  = array();

		// Base student definition.
		$cap_key = $wpdb->prefix . 'capabilities';
		if ( $visible === null ) {
			$where[] = "(EXISTS (SELECT 1 FROM {$enr} e0 WHERE e0.user_id = u.ID)
				OR EXISTS (SELECT 1 FROM {$wpdb->usermeta} um0 WHERE um0.user_id = u.ID AND um0.meta_key = %s AND um0.meta_value LIKE %s))";
			$params[] = $cap_key;
			$params[] = '%"subscriber"%';
		} else {
			if ( ! $visible ) {
				return array( 'rows' => array(), 'total' => 0 );
			}
			$in      = implode( ',', array_map( 'intval', $visible ) );
			$where[] = "EXISTS (SELECT 1 FROM {$enr} e0 WHERE e0.user_id = u.ID AND e0.course_id IN ({$in}))";
		}
		// Never list administrators as students.
		$where[]  = "NOT EXISTS (SELECT 1 FROM {$wpdb->usermeta} uma WHERE uma.user_id = u.ID AND uma.meta_key = %s AND uma.meta_value LIKE %s)";
		$params[] = $cap_key;
		$params[] = '%"administrator"%';

		if ( $course ) {
			$where[]  = "EXISTS (SELECT 1 FROM {$enr} ec WHERE ec.user_id = u.ID AND ec.course_id = %d)";
			$params[] = $course;
		}
		if ( $from !== '' ) {
			$where[]  = 'u.user_registered >= %s';
			$params[] = $from . ' 00:00:00';
		}
		if ( $to !== '' ) {
			$where[]  = 'u.user_registered <= %s';
			$params[] = $to . ' 23:59:59';
		}
		if ( $search !== '' ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(u.display_name LIKE %s OR u.user_email LIKE %s OR u.user_login LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$order_map = array(
			'name'    => 'u.display_name',
			'email'   => 'u.user_email',
			'date'    => 'u.user_registered',
			'courses' => 'course_taken',
		);
		$orderby = $order_map[ $args['orderby'] ?? 'date' ] ?? 'u.user_registered';
		$order   = ( ( $args['order'] ?? 'desc' ) === 'asc' ) ? 'ASC' : 'DESC';

		$where_sql = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} u WHERE {$where_sql}", $params ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT u.ID, u.display_name, u.user_email, u.user_login, u.user_registered, u.user_activation_key,
				(SELECT COUNT(*) FROM {$enr} e WHERE e.user_id = u.ID) AS course_taken
			 FROM {$wpdb->users} u WHERE {$where_sql}
			 ORDER BY {$orderby} {$order}, u.ID DESC LIMIT %d OFFSET %d",
			array_merge( $params, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) )
		) );
		// phpcs:enable
		return array( 'rows' => (array) $rows, 'total' => $total );
	}

	/** Batched verified flags for a page of user IDs. @return array<int,bool> */
	public static function verified_map( $user_ids, $rows_by_id ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', (array) $user_ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$keys = array( 'sv_social_email_verified', '_sv_email_verified', 'sv_social_google_id', 'sv_social_facebook_id', 'tutor_require_email_verification' );
		$in_ids  = implode( ',', $ids );
		$in_keys = "'" . implode( "','", array_map( 'esc_sql', $keys ) ) . "'";
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$meta = $wpdb->get_results( "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id IN ({$in_ids}) AND meta_key IN ({$in_keys})" );
		$by_user = array();
		foreach ( (array) $meta as $m ) {
			$by_user[ (int) $m->user_id ][ $m->meta_key ] = $m->meta_value;
		}
		$out = array();
		foreach ( $ids as $id ) {
			$m = $by_user[ $id ] ?? array();
			$verified = false;
			if ( ! empty( $m['sv_social_email_verified'] ) || ! empty( $m['_sv_email_verified'] ) ) {
				$verified = true;
			} elseif ( ! empty( $m['sv_social_google_id'] ) || ! empty( $m['sv_social_facebook_id'] ) ) {
				$verified = true;
			} else {
				$row = $rows_by_id[ $id ] ?? null;
				$activation = $row ? (string) $row->user_activation_key : '';
				if ( $activation === '' && empty( $m['tutor_require_email_verification'] ) ) {
					$verified = true;
				}
			}
			$out[ $id ] = $verified;
		}
		return $out;
	}

	/** Is $user_id a manageable student for the current user? */
	public static function can_manage_student( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! $user_id || user_can( $user_id, 'manage_options' ) ) {
			return false;
		}
		$target = get_userdata( $user_id );
		if ( $target && in_array( 'sv_co_admin', (array) $target->roles, true ) ) {
			return false;
		}
		$visible = SV_Replica_Core::visible_course_ids();
		if ( $visible === null ) {
			return true;
		}
		if ( ! $visible ) {
			return false;
		}
		global $wpdb;
		$enr = SV_DB::table( 'enrollments' );
		$in  = implode( ',', array_map( 'intval', $visible ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$enr} WHERE user_id = %d AND course_id IN ({$in}) LIMIT 1", $user_id ) );
	}

	// ---------------------------------------------------------------------
	// Page
	// ---------------------------------------------------------------------

	public static function page_students() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$search  = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '';
		$course  = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0;
		$from    = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '';
		$to      = isset( $_GET['date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) : '';
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'date';
		$order   = isset( $_GET['order'] ) && sanitize_key( wp_unslash( $_GET['order'] ) ) === 'asc' ? 'asc' : 'desc';
		// phpcs:enable

		$result = self::query_students( array(
			'search'    => $search,
			'course_id' => $course,
			'date_from' => $from,
			'date_to'   => $to,
			'paged'     => $paged,
			'orderby'   => $orderby,
			'order'     => $order,
		) );

		$rows_by_id = array();
		foreach ( $result['rows'] as $row ) {
			$rows_by_id[ (int) $row->ID ] = $row;
		}
		$verified = self::verified_map( array_keys( $rows_by_id ), $rows_by_id );

		SV_Replica_Core::page_open( __( 'Students', 'skillzversity-lms' ) );
		self::notice();

		$has_filters = $course || $from !== '' || $to !== '';
		ob_start();
		SV_Replica_Core::counted_select( 'course_id', $course, self::course_options(), __( 'Course', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'date_from', $from, __( 'Registered from', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'date_to', $to, __( 'Registered to', 'skillzversity-lms' ) );
		$filters_html = ob_get_clean();

		echo '<form method="get" class="svr-list-form">';
		echo '<input type="hidden" name="page" value="sv-students">';
		wp_nonce_field( 'sv_replica_bulk' );
		SV_Replica_Core::toolbar( array(
			'bulk'               => array( 'delete' => __( 'Delete Permanently', 'skillzversity-lms' ) ),
			'search'             => $search,
			'search_placeholder' => __( 'Search name or email…', 'skillzversity-lms' ),
			'filters_html'       => $filters_html,
			'has_filters'        => $has_filters,
		) );

		if ( empty( $result['rows'] ) ) {
			SV_Replica_Core::empty_state( $search !== '' ? __( 'No Students Found. Try using different keywords.', 'skillzversity-lms' ) : __( 'No Data Found.', 'skillzversity-lms' ) );
		} else {
			SV_Replica_Core::table_open( array(
				'name'    => array( __( 'Students', 'skillzversity-lms' ), true ),
				'email'   => array( __( 'Email', 'skillzversity-lms' ), true ),
				'date'    => array( __( 'Registration Date', 'skillzversity-lms' ), true ),
				'courses' => array( __( 'Course Taken', 'skillzversity-lms' ), true ),
				'actions' => array( __( 'Actions', 'skillzversity-lms' ), false ),
			), $orderby, $order );
			foreach ( $result['rows'] as $row ) {
				$uid = (int) $row->ID;
				echo '<tr>';
				echo '<td class="sv-rp__col-check"><input type="checkbox" name="svr_ids[]" value="' . esc_attr( $uid ) . '" aria-label="' . esc_attr__( 'Select student', 'skillzversity-lms' ) . '"></td>';
				echo '<td><span class="sv-rp__person">' . SV_Replica_Core::avatar( $uid, 34 ) . '<span class="sv-rp__person-name">' . esc_html( $row->display_name ) . '</span></span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td>' . esc_html( $row->user_email );
				if ( ! empty( $verified[ $uid ] ) ) {
					echo ' <span class="sv-rp__verified dashicons dashicons-yes-alt" title="' . esc_attr__( 'Email Verified', 'skillzversity-lms' ) . '" aria-label="' . esc_attr__( 'Email Verified', 'skillzversity-lms' ) . '"></span>';
				}
				echo '</td>';
				echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->user_registered ) ) . '</td>';
				echo '<td>' . esc_html( number_format_i18n( (int) $row->course_taken ) ) . '</td>';
				$details_url = admin_url( 'admin.php?page=sv-reports&tab=students&student_id=' . $uid );
				echo '<td><span class="svr-row-actions">'
					. '<button type="button" class="sv-rp__link svr-linkbtn" data-svr-action="svr_student_clear_sessions" data-id="' . esc_attr( $uid ) . '" data-confirm="' . esc_attr__( 'Clear all login sessions for this student? They will be signed out everywhere.', 'skillzversity-lms' ) . '">' . esc_html__( 'Clear Sessions', 'skillzversity-lms' ) . '</button>'
					. '<span class="svr-sep" aria-hidden="true">|</span>'
					. '<a class="sv-rp__link" href="' . esc_url( $details_url ) . '">' . esc_html__( 'Details', 'skillzversity-lms' ) . '</a>'
					. '</span></td>';
				echo '</tr>';
			}
			SV_Replica_Core::table_close();
			SV_Replica_Core::pagination( $result['total'], self::PER_PAGE, $paged );
		}
		echo '</form>';
		SV_Replica_Core::page_close();
	}

	private static function notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['svr_msg'] ) ) {
			echo '<div class="sv-rp__notice sv-rp__notice--success">' . esc_html( sanitize_text_field( wp_unslash( $_GET['svr_msg'] ) ) ) . '</div>';
		}
		if ( isset( $_GET['svr_err'] ) ) {
			echo '<div class="sv-rp__notice sv-rp__notice--error">' . esc_html( sanitize_text_field( wp_unslash( $_GET['svr_err'] ) ) ) . '</div>';
		}
		// phpcs:enable
	}

	/** Course filter options respecting instructor scoping. */
	public static function course_options() {
		$visible = SV_Replica_Core::visible_course_ids();
		$args    = array(
			'post_type'      => 'sv_course',
			'post_status'    => array( 'publish', 'draft', 'private', 'pending' ),
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		);
		if ( $visible !== null ) {
			$args['post__in'] = $visible ? $visible : array( 0 );
		}
		$options = array( '' => array( __( 'All Courses', 'skillzversity-lms' ), null ) );
		foreach ( get_posts( $args ) as $course ) {
			$options[ (string) $course->ID ] = array( $course->post_title, null );
		}
		return $options;
	}

	// ---------------------------------------------------------------------
	// Actions
	// ---------------------------------------------------------------------

	public static function ajax_clear_sessions() {
		SV_Replica_Core::check_ajax( self::CAP );
		$user_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			SV_Replica_Core::json_err( __( 'Student not found.', 'skillzversity-lms' ), 404 );
		}
		if ( ! self::can_manage_student( $user_id ) ) {
			SV_Replica_Core::json_err( __( 'You cannot manage this student.', 'skillzversity-lms' ), 403 );
		}
		$tokens = WP_Session_Tokens::get_instance( $user_id );
		$tokens->destroy_all();
		SV_Replica_Core::json_ok( array(), __( 'All sessions cleared. The student has been signed out everywhere.', 'skillzversity-lms' ) );
	}

	public static function handle_bulk() {
		if ( ! is_admin() || wp_doing_ajax() ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $page !== 'sv-students' || empty( $_GET['svr_bulk_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_replica_bulk' );
		$action = sanitize_key( wp_unslash( $_GET['svr_bulk_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$ids    = isset( $_GET['svr_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_GET['svr_ids'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$ids    = array_values( array_filter( $ids ) );

		$msg = '';
		$err = '';
		if ( $action === 'delete' && $ids ) {
			$deleted = 0;
			$skipped = 0;
			foreach ( $ids as $uid ) {
				if ( self::delete_student( $uid ) ) {
					$deleted++;
				} else {
					$skipped++;
				}
			}
			$msg = sprintf(
				/* translators: %d: number of students deleted */
				_n( '%d student deleted permanently.', '%d students deleted permanently.', $deleted, 'skillzversity-lms' ),
				$deleted
			);
			if ( $skipped ) {
				$err = sprintf(
					/* translators: %d: number skipped */
					_n( '%d student was skipped (administrators and out-of-scope students cannot be deleted).', '%d students were skipped (administrators and out-of-scope students cannot be deleted).', $skipped, 'skillzversity-lms' ),
					$skipped
				);
			}
		}

		$back = array( 'page' => 'sv-students' );
		foreach ( array( 'search', 'course_id', 'date_from', 'date_to', 'paged', 'orderby', 'order' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && $_GET[ $key ] !== '' ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$back[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		if ( $msg ) {
			$back['svr_msg'] = $msg;
		}
		if ( $err ) {
			$back['svr_err'] = $err;
		}
		wp_safe_redirect( add_query_arg( $back, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Delete a student and every LMS data row they own. Administrators and
	 * the current user are never deleted.
	 */
	public static function delete_student( $user_id ) {
		$user_id = (int) $user_id;
		if ( ! $user_id || $user_id === get_current_user_id() ) {
			return false;
		}
		$user = get_userdata( $user_id );
		if ( ! $user || user_can( $user_id, 'manage_options' ) ) {
			return false;
		}
		if ( ! self::can_manage_student( $user_id ) ) {
			return false;
		}
		global $wpdb;

		// Assignment files on disk.
		$subs = SV_DB::table( 'assignment_submissions' );
		$files = $wpdb->get_col( $wpdb->prepare( "SELECT file_path FROM {$subs} WHERE user_id = %d AND file_path <> ''", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$uploads = wp_upload_dir();
		foreach ( (array) $files as $rel ) {
			$full = $uploads['basedir'] . $rel;
			if ( strpos( (string) $rel, '/sv-assignments/' ) === 0 && file_exists( $full ) ) {
				wp_delete_file( $full );
			}
		}

		// Q&A: remove threads the student started (with their replies), then
		// any remaining posts they authored.
		$qa = SV_DB::table( 'qa' );
		$thread_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$qa} WHERE user_id = %d AND parent_id = 0", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $thread_ids as $tid ) {
			$wpdb->delete( $qa, array( 'parent_id' => (int) $tid ), array( '%d' ) );
		}

		foreach ( array( 'enrollments', 'progress', 'quiz_attempts', 'assignment_submissions', 'qa', 'reviews', 'certificates', 'subscriptions', 'waitlist' ) as $table_name ) {
			$table = SV_DB::table( $table_name );
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
				$wpdb->delete( $table, array( 'user_id' => $user_id ), array( '%d' ) );
			}
		}
		if ( class_exists( 'SV_Notifications_Center' ) ) {
			$wpdb->delete( SV_Notifications_Center::table(), array( 'user_id' => $user_id ), array( '%d' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/user.php';
		$deleted = wp_delete_user( $user_id, get_current_user_id() );
		return (bool) $deleted;
	}
}
