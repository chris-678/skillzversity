<?php
/**
 * Skillzversity LMS replica — segments 8–12:
 * Announcements, Assignments, Quiz Attempts, Q&A, Enrollment.
 *
 * Tutor-style screens over the Phase 2 data layer. All lists are
 * server-side paginated (20/page) with single-query + batched lookups.
 * Instructors only see/manage their own courses' data
 * (SV_Replica_Core::visible_course_ids() / can_manage_course()).
 *
 * Announcements with course_id = 0 are broadcasts to every enrolled
 * student: push notifications go to all actively enrolled users, the
 * email batch covers them, and the player sidebar + student dashboard
 * surface them via the sv_p2_learn_html_extras / sv_dashboard_sections
 * filters (Phase 2's list_for_course() only matches an exact course).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Learning {

	const CAP_COURSES = 'sv_manage_courses';
	const CAP_ENROLL  = 'sv_manage_enrollments';
	const PER_PAGE    = 20;

	public static function register() {
		// Announcements.
		add_action( 'wp_ajax_svr_announcement_save', array( __CLASS__, 'ajax_announcement_save' ) );
		add_action( 'wp_ajax_svr_announcement_delete', array( __CLASS__, 'ajax_announcement_delete' ) );
		add_action( 'svr_announcement_email', array( __CLASS__, 'announcement_email_batch' ) );
		add_filter( 'sv_p2_learn_html_extras', array( __CLASS__, 'inject_broadcast_announcements' ), 20, 4 );
		add_filter( 'sv_dashboard_sections', array( __CLASS__, 'dashboard_broadcast_section' ), 30, 2 );
		// Assignments.
		add_action( 'wp_ajax_svr_assignment_grade', array( __CLASS__, 'ajax_assignment_grade' ) );
		add_action( 'admin_post_svr_assignment_download', array( __CLASS__, 'download_assignment_file' ) );
		// Quiz attempts.
		add_action( 'wp_ajax_svr_attempt_mark', array( __CLASS__, 'ajax_attempt_mark' ) );
		add_action( 'wp_ajax_svr_attempt_feedback', array( __CLASS__, 'ajax_attempt_feedback' ) );
		// Q&A.
		add_action( 'wp_ajax_svr_qa_reply', array( __CLASS__, 'ajax_qa_reply' ) );
		add_action( 'wp_ajax_svr_qa_toggle', array( __CLASS__, 'ajax_qa_toggle' ) );
		add_action( 'wp_ajax_svr_qa_delete', array( __CLASS__, 'ajax_qa_delete' ) );
		// Enrollment.
		add_action( 'wp_ajax_svr_enrollment_status', array( __CLASS__, 'ajax_enrollment_status' ) );
		add_action( 'wp_ajax_svr_enrollment_delete', array( __CLASS__, 'ajax_enrollment_delete' ) );
		add_action( 'wp_ajax_svr_enroll_courses_search', array( __CLASS__, 'ajax_enroll_courses_search' ) );
		add_action( 'wp_ajax_svr_enroll_students_search', array( __CLASS__, 'ajax_enroll_students_search' ) );
		add_action( 'wp_ajax_svr_enroll_csv_parse', array( __CLASS__, 'ajax_enroll_csv_parse' ) );
		add_action( 'wp_ajax_svr_enroll_now', array( __CLASS__, 'ajax_enroll_now' ) );
		// Bulk actions (server-side form submits).
		add_action( 'admin_init', array( __CLASS__, 'handle_bulk' ) );
	}

	// ---------------------------------------------------------------------
	// Shared helpers
	// ---------------------------------------------------------------------

	private static function guard( $cap ) {
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
	}

	private static function get_param( $key, $default = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : $default;
	}

	private static function post_param( $key, $default = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in check_ajax().
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : $default;
	}

	private static function notice() {
		if ( isset( $_GET['svr_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="sv-rp__notice sv-rp__notice--success">' . esc_html( sanitize_text_field( wp_unslash( $_GET['svr_msg'] ) ) ) . '</div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		if ( isset( $_GET['svr_err'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			echo '<div class="sv-rp__notice sv-rp__notice--error">' . esc_html( sanitize_text_field( wp_unslash( $_GET['svr_err'] ) ) ) . '</div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
	}

	/** Visible courses as id => title (request-cached). */
	private static function course_titles() {
		static $cache = null;
		if ( $cache !== null ) {
			return $cache;
		}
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
		$cache = array();
		foreach ( get_posts( $args ) as $course ) {
			$cache[ (int) $course->ID ] = $course->post_title;
		}
		return $cache;
	}

	/** Filter-popover course select options. */
	private static function course_filter_options() {
		$options = array( '' => array( __( 'All Courses', 'skillzversity-lms' ), null ) );
		foreach ( self::course_titles() as $id => $title ) {
			$options[ (string) $id ] = array( $title, null );
		}
		return $options;
	}

	/** SQL fragment restricting a course_id column to visible courses. */
	private static function scope_sql( $column ) {
		$visible = SV_Replica_Core::visible_course_ids();
		if ( $visible === null ) {
			return '';
		}
		if ( ! $visible ) {
			return ' AND 1=0';
		}
		return " AND {$column} IN (" . implode( ',', array_map( 'intval', $visible ) ) . ')';
	}

	/** Batched post titles: id => title. */
	private static function titles_for( $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$out = array();
		foreach ( get_posts( array( 'post__in' => $ids, 'post_type' => 'any', 'post_status' => 'any', 'posts_per_page' => -1, 'no_found_rows' => true ) ) as $post ) {
			$out[ (int) $post->ID ] = $post->post_title;
		}
		return $out;
	}

	/** Batched users: id => WP_User. */
	private static function users_for( $ids ) {
		$ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
		if ( ! $ids ) {
			return array();
		}
		$out = array();
		foreach ( get_users( array( 'include' => $ids, 'number' => count( $ids ) ) ) as $user ) {
			$out[ (int) $user->ID ] = $user;
		}
		return $out;
	}

	private static function person_cell( $user_id, $users, $with_email = false ) {
		$user = $users[ (int) $user_id ] ?? null;
		$name = $user ? $user->display_name : __( '(deleted user)', 'skillzversity-lms' );
		$html = '<span class="sv-rp__person">' . SV_Replica_Core::avatar( $user ? $user : (int) $user_id, 34 ) . '<span><span class="sv-rp__person-name">' . esc_html( $name ) . '</span>';
		if ( $with_email && $user ) {
			$html .= '<span class="sv-rp__meta-line">' . esc_html( $user->user_email ) . '</span>';
		}
		return $html . '</span></span>';
	}

	private static function list_form_open( $page ) {
		echo '<form method="get" class="svr-list-form">';
		echo '<input type="hidden" name="page" value="' . esc_attr( $page ) . '">';
		wp_nonce_field( 'sv_replica_bulk' );
	}

	/** Standard filter popover: course + date range (+ extra HTML first). */
	private static function filters_html( $course, $from, $to, $extra = '' ) {
		ob_start();
		echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with core helpers.
		SV_Replica_Core::counted_select( 'course_id', $course, self::course_filter_options(), __( 'Course', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'date_from', $from, __( 'Date from', 'skillzversity-lms' ) );
		SV_Replica_Core::date_field( 'date_to', $to, __( 'Date to', 'skillzversity-lms' ) );
		return ob_get_clean();
	}

	private static function fmt_duration( $seconds ) {
		$seconds = max( 0, (int) $seconds );
		if ( ! $seconds ) {
			return '—';
		}
		$h = (int) floor( $seconds / 3600 );
		$m = (int) floor( ( $seconds % 3600 ) / 60 );
		$s = $seconds % 60;
		if ( $h > 0 ) {
			return sprintf( '%dh %dm %ds', $h, $m, $s );
		}
		return sprintf( '%dm %ds', $m, $s );
	}

	/** Redirect back to a list screen with a notice (bulk handler). */
	private static function bulk_redirect( $page, $msg, $err, $keep_keys ) {
		$back = array( 'page' => $page );
		foreach ( $keep_keys as $key ) {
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

	public static function handle_bulk() {
		if ( ! is_admin() || wp_doing_ajax() ) {
			return;
		}
		$page = self::get_param( 'page' );
		if ( ! in_array( $page, array( 'sv-announcements', 'sv-quiz-attempts', 'sv-qa', 'sv-enrollment' ), true ) || empty( $_GET['svr_bulk_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$cap = $page === 'sv-enrollment' ? self::CAP_ENROLL : self::CAP_COURSES;
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_replica_bulk' );
		$action = sanitize_key( self::get_param( 'svr_bulk_action' ) );
		$ids    = isset( $_GET['svr_ids'] ) ? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_GET['svr_ids'] ) ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$keep   = array( 'search', 'course_id', 'date_from', 'date_to', 'status', 'result', 'paged', 'orderby', 'order' );
		if ( ! $ids ) {
			self::bulk_redirect( $page, '', __( 'Select at least one item.', 'skillzversity-lms' ), $keep );
		}

		global $wpdb;
		$done = 0;
		if ( $page === 'sv-announcements' && $action === 'delete' ) {
			foreach ( $ids as $id ) {
				if ( self::delete_announcement( $id ) ) {
					$done++;
				}
			}
			/* translators: %d: count */
			self::bulk_redirect( $page, sprintf( _n( '%d announcement deleted.', '%d announcements deleted.', $done, 'skillzversity-lms' ), $done ), '', $keep );
		}
		if ( $page === 'sv-quiz-attempts' && $action === 'delete' ) {
			foreach ( $ids as $id ) {
				if ( self::delete_attempt( $id ) ) {
					$done++;
				}
			}
			/* translators: %d: count */
			self::bulk_redirect( $page, sprintf( _n( '%d attempt deleted.', '%d attempts deleted.', $done, 'skillzversity-lms' ), $done ), '', $keep );
		}
		if ( $page === 'sv-qa' ) {
			$qa = SV_DB::table( 'qa' );
			foreach ( $ids as $id ) {
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$qa} WHERE id = %d AND parent_id = 0", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( ! $row || ! SV_Replica_Core::can_manage_course( (int) $row->course_id ) ) {
					continue;
				}
				if ( $action === 'delete' ) {
					$wpdb->delete( $qa, array( 'parent_id' => $id ), array( '%d' ) );
					$wpdb->delete( $qa, array( 'id' => $id ), array( '%d' ) );
					$done++;
				} elseif ( $action === 'mark_read' ) {
					$wpdb->update( $qa, array( 'is_read' => 1 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
					$done++;
				} elseif ( $action === 'archive' ) {
					$wpdb->update( $qa, array( 'is_archived' => 1 ), array( 'id' => $id ), array( '%d' ), array( '%d' ) );
					$done++;
				}
			}
			/* translators: %d: count */
			self::bulk_redirect( $page, sprintf( __( '%d question(s) updated.', 'skillzversity-lms' ), $done ), '', $keep );
		}
		if ( $page === 'sv-enrollment' && in_array( $action, array( 'approve', 'cancel' ), true ) ) {
			$enr = SV_DB::table( 'enrollments' );
			foreach ( $ids as $id ) {
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$enr} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( ! $row || ! SV_Replica_Core::can_manage_course( (int) $row->course_id ) ) {
					continue;
				}
				$result = SV_Enrollment::set_status( (int) $row->user_id, (int) $row->course_id, $action === 'approve' ? 'active' : 'cancelled' );
				if ( ! is_wp_error( $result ) ) {
					$done++;
				}
			}
			self::bust_enrollment_counts();
			/* translators: %d: count */
			self::bulk_redirect( $page, sprintf( __( '%d enrollment(s) updated.', 'skillzversity-lms' ), $done ), '', $keep );
		}
		self::bulk_redirect( $page, '', __( 'Unknown bulk action.', 'skillzversity-lms' ), $keep );
	}

	// =====================================================================
	// 8. Announcements
	// =====================================================================

	private static function announcements_enabled() {
		return (bool) SV_Replica_Core::settings_get( 'enable_announcements', 1 );
	}

	/** Recipient user IDs for an announcement (course 0 = all enrolled). */
	private static function announcement_recipients( $course_id ) {
		global $wpdb;
		$enr = SV_DB::table( 'enrollments' );
		if ( (int) $course_id > 0 ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$enr} WHERE course_id = %d AND status IN ('active','completed')", (int) $course_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$ids = $wpdb->get_col( "SELECT DISTINCT user_id FROM {$enr} WHERE status IN ('active','completed')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return array_values( array_unique( array_map( 'absint', (array) $ids ) ) );
	}

	public static function page_announcements() {
		self::guard( self::CAP_COURSES );
		global $wpdb;
		$table   = SV_DB::table( 'announcements' );
		$search  = self::get_param( 'search' );
		$course  = absint( self::get_param( 'course_id', '0' ) );
		$from    = self::get_param( 'date_from' );
		$to      = self::get_param( 'date_to' );
		$paged   = max( 1, absint( self::get_param( 'paged', '1' ) ) );
		$orderby = self::get_param( 'orderby', 'date' );
		$order   = self::get_param( 'order' ) === 'asc' ? 'asc' : 'desc';
		$enabled = self::announcements_enabled();
		$is_admin = current_user_can( 'manage_options' );

		$where  = array( '1=1' );
		$params = array();
		$visible = SV_Replica_Core::visible_course_ids();
		if ( $visible !== null ) {
			$in = $visible ? implode( ',', array_map( 'intval', $visible ) ) : '0';
			$where[]  = "(a.course_id IN ({$in}) OR (a.course_id = 0 AND a.author_id = %d))";
			$params[] = get_current_user_id();
		}
		if ( $course ) {
			$where[]  = 'a.course_id = %d';
			$params[] = $course;
		}
		if ( $from !== '' ) {
			$where[]  = 'a.created_at >= %s';
			$params[] = $from . ' 00:00:00';
		}
		if ( $to !== '' ) {
			$where[]  = 'a.created_at <= %s';
			$params[] = $to . ' 23:59:59';
		}
		if ( $search !== '' ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(a.title LIKE %s OR a.body LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}
		$order_map = array( 'title' => 'a.title', 'date' => 'a.created_at' );
		$order_sql = ( $order_map[ $orderby ] ?? 'a.created_at' ) . ' ' . strtoupper( $order );
		$where_sql = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} a WHERE {$where_sql}", $params ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT a.* FROM {$table} a WHERE {$where_sql} ORDER BY a.pinned DESC, {$order_sql} LIMIT %d OFFSET %d",
			array_merge( $params, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) )
		) );
		// phpcs:enable
		$course_titles = self::course_titles();

		SV_Replica_Core::page_open( __( 'Announcements', 'skillzversity-lms' ) );
		self::notice();
		if ( ! $enabled ) {
			echo '<div class="sv-rp__notice sv-rp__notice--info">' . esc_html__( 'Announcements are turned off in Settings (Advanced → Enable Announcements). Existing announcements stay visible below, but new ones cannot be created.', 'skillzversity-lms' ) . '</div>';
		}

		// Header panel (Tutor).
		echo '<div class="sv-rp__card svr-ann-head"><div><h2 class="svr-ann-head__title">' . esc_html__( 'Create Announcement', 'skillzversity-lms' ) . '</h2>'
			. '<p class="sv-rp__muted">' . esc_html__( 'Notify all students of your course', 'skillzversity-lms' ) . '</p></div>';
		if ( $enabled ) {
			echo '<button type="button" class="sv-rp__btn sv-rp__btn--primary" data-svr-open-modal="svr-ann-modal" data-svr-ann-new>' . esc_html__( 'Add New Announcement', 'skillzversity-lms' ) . '</button>';
		}
		echo '</div>';

		self::list_form_open( 'sv-announcements' );
		SV_Replica_Core::toolbar( array(
			'bulk'               => array( 'delete' => __( 'Delete Permanently', 'skillzversity-lms' ) ),
			'search'             => $search,
			'search_placeholder' => __( 'Search announcements…', 'skillzversity-lms' ),
			'filters_html'       => self::filters_html( $course, $from, $to ),
			'has_filters'        => $course || $from !== '' || $to !== '',
		) );

		if ( empty( $rows ) ) {
			SV_Replica_Core::empty_state( $search !== '' ? __( 'No Announcements Found. Try using different keywords.', 'skillzversity-lms' ) : __( 'No Data Found.', 'skillzversity-lms' ) );
		} else {
			SV_Replica_Core::table_open( array(
				'title'   => array( __( 'Title', 'skillzversity-lms' ), true ),
				'course'  => array( __( 'Course', 'skillzversity-lms' ), false ),
				'date'    => array( __( 'Date', 'skillzversity-lms' ), true ),
				'details' => array( __( 'Details', 'skillzversity-lms' ), false ),
				'actions' => array( '', false ),
			), $orderby, $order );
			foreach ( $rows as $row ) {
				$id = (int) $row->id;
				echo '<tr>';
				echo '<td class="sv-rp__col-check"><input type="checkbox" name="svr_ids[]" value="' . esc_attr( $id ) . '"></td>';
				echo '<td><strong>' . esc_html( $row->title ) . '</strong>';
				if ( $row->pinned ) {
					echo ' ' . SV_Replica_Core::badge( __( 'Pinned', 'skillzversity-lms' ), 'blue' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '</td>';
				echo '<td>' . esc_html( (int) $row->course_id === 0 ? __( 'All courses', 'skillzversity-lms' ) : ( $course_titles[ (int) $row->course_id ] ?? get_the_title( (int) $row->course_id ) ) ) . '</td>';
				echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->created_at ) ) . '</td>';
				echo '<td><button type="button" class="sv-rp__expand-btn" data-svr-expand="svr-ann-detail-' . esc_attr( $id ) . '" aria-label="' . esc_attr__( 'Show details', 'skillzversity-lms' ) . '"><span class="dashicons dashicons-arrow-down-alt2"></span></button></td>';
				echo '<td>';
				$items = array();
				if ( $enabled ) {
					$items[] = array( __( 'Edit', 'skillzversity-lms' ), null, array(
						'data-svr-open-modal' => 'svr-ann-modal',
						'data-svr-ann-edit'   => (string) $id,
						'data-ann-course'     => (string) (int) $row->course_id,
						'data-ann-title'      => (string) $row->title,
						'data-ann-body'       => (string) $row->body,
						'data-ann-pinned'     => $row->pinned ? '1' : '0',
					) );
				}
				$items[] = array( __( 'Delete', 'skillzversity-lms' ), null, array(
					'data-svr-action' => 'svr_announcement_delete',
					'data-id'         => (string) $id,
					'data-confirm'    => __( 'Delete this announcement permanently?', 'skillzversity-lms' ),
					'data-reload'     => '1',
				), true );
				SV_Replica_Core::kebab( $items );
				echo '</td></tr>';
				echo '<tr class="sv-rp__hidden-row" id="svr-ann-detail-' . esc_attr( $id ) . '" hidden><td></td><td colspan="5">';
				echo '<div class="svr-ann-body">' . wp_kses_post( wpautop( $row->body ) ) . '</div>';
				echo '<p class="svr-ann-meta">' . SV_Replica_Core::badge( $row->pinned ? __( 'Pinned', 'skillzversity-lms' ) : __( 'Not pinned', 'skillzversity-lms' ), $row->pinned ? 'blue' : 'grey' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				if ( $row->email_students ) {
					$sent = ! empty( $row->email_sent_at );
					echo ' ' . SV_Replica_Core::badge( $sent ? __( 'Email sent', 'skillzversity-lms' ) : __( 'Email sending…', 'skillzversity-lms' ), $sent ? 'green' : 'amber' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				} else {
					echo ' ' . SV_Replica_Core::badge( __( 'No email', 'skillzversity-lms' ), 'grey' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '</p></td></tr>';
			}
			SV_Replica_Core::table_close();
			SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
		}
		echo '</form>';

		if ( $enabled ) {
			self::announcement_modal( $is_admin );
		}
		SV_Replica_Core::page_close();
	}

	private static function announcement_modal( $is_admin ) {
		$email_default = (bool) SV_Replica_Core::settings_get( 'email_student_announcement', 1 );
		?>
		<div class="sv-rp__modal-backdrop" id="svr-ann-modal" hidden>
			<div class="sv-rp__modal" role="dialog" aria-modal="true" aria-labelledby="svr-ann-modal-title">
				<h3 id="svr-ann-modal-title"><?php esc_html_e( 'Add New Announcement', 'skillzversity-lms' ); ?></h3>
				<input type="hidden" id="svr-ann-id" value="0">
				<div class="sv-rp__field">
					<label for="svr-ann-course"><?php esc_html_e( 'Select Course', 'skillzversity-lms' ); ?></label>
					<select id="svr-ann-course">
						<?php if ( $is_admin ) : ?>
							<option value="0"><?php esc_html_e( 'All courses', 'skillzversity-lms' ); ?></option>
						<?php endif; ?>
						<?php foreach ( self::course_titles() as $cid => $title ) : ?>
							<option value="<?php echo esc_attr( $cid ); ?>"><?php echo esc_html( $title ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="sv-rp__field">
					<label for="svr-ann-title"><?php esc_html_e( 'Title', 'skillzversity-lms' ); ?> *</label>
					<input type="text" id="svr-ann-title" maxlength="255">
				</div>
				<div class="sv-rp__field">
					<label for="svr-ann-body"><?php esc_html_e( 'Summary', 'skillzversity-lms' ); ?> *</label>
					<textarea id="svr-ann-body" rows="5"></textarea>
				</div>
				<div class="sv-rp__checks">
					<label class="sv-rp__check"><input type="checkbox" id="svr-ann-push" checked> <?php esc_html_e( 'Send push notification', 'skillzversity-lms' ); ?></label>
					<label class="sv-rp__check"><input type="checkbox" id="svr-ann-email" <?php checked( $email_default ); ?>> <?php esc_html_e( 'Email students', 'skillzversity-lms' ); ?></label>
					<label class="sv-rp__check"><input type="checkbox" id="svr-ann-pinned"> <?php esc_html_e( 'Pin announcement', 'skillzversity-lms' ); ?></label>
				</div>
				<div class="sv-rp__modal-actions">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-close-modal><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-ann-publish"><?php esc_html_e( 'Publish', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	public static function ajax_announcement_save() {
		$uid = SV_Replica_Core::check_ajax( self::CAP_COURSES );
		if ( ! self::announcements_enabled() ) {
			SV_Replica_Core::json_err( __( 'Announcements are turned off in Settings.', 'skillzversity-lms' ), 403 );
		}
		$id        = absint( self::post_param( 'id', '0' ) );
		$course_id = absint( self::post_param( 'course_id', '0' ) );
		$title     = sanitize_text_field( self::post_param( 'title' ) );
		$body      = isset( $_POST['body'] ) ? wp_kses_post( wp_unslash( $_POST['body'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$pinned    = self::post_param( 'pinned' ) === '1';
		$push      = self::post_param( 'push' ) === '1';
		$email     = self::post_param( 'email' ) === '1' && (bool) SV_Replica_Core::settings_get( 'email_student_announcement', 1 );

		if ( $title === '' || trim( wp_strip_all_tags( $body ) ) === '' ) {
			SV_Replica_Core::json_err( __( 'Title and Summary are required.', 'skillzversity-lms' ) );
		}
		if ( $course_id === 0 ) {
			if ( ! current_user_can( 'manage_options' ) ) {
				SV_Replica_Core::json_err( __( 'Only administrators can post to all courses.', 'skillzversity-lms' ), 403 );
			}
		} elseif ( ! SV_Replica_Core::can_manage_course( $course_id ) ) {
			SV_Replica_Core::json_err( __( 'You cannot post announcements for this course.', 'skillzversity-lms' ), 403 );
		}

		global $wpdb;
		$table = SV_DB::table( 'announcements' );
		if ( $id ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $row ) {
				SV_Replica_Core::json_err( __( 'Announcement not found.', 'skillzversity-lms' ), 404 );
			}
			if ( (int) $row->course_id !== 0 && ! SV_Replica_Core::can_manage_course( (int) $row->course_id ) ) {
				SV_Replica_Core::json_err( __( 'You cannot edit this announcement.', 'skillzversity-lms' ), 403 );
			}
			$data = array(
				'course_id' => $course_id,
				'title'     => $title,
				'body'      => $body,
				'pinned'    => $pinned ? 1 : 0,
			);
			if ( $email ) {
				$data['email_students'] = 1;
				$data['email_offset']   = 0;
				$data['email_sent_at']  = null;
			}
			$wpdb->update( $table, $data, array( 'id' => $id ), array( '%d', '%s', '%s', '%d', '%d', '%d', '%s' ), array( '%d' ) );
		} else {
			$wpdb->insert( $table, array(
				'course_id'      => $course_id,
				'author_id'      => $uid,
				'title'          => $title,
				'body'           => $body,
				'pinned'         => $pinned ? 1 : 0,
				'email_students' => $email ? 1 : 0,
				'email_offset'   => 0,
				'created_at'     => current_time( 'mysql' ),
			), array( '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s' ) );
			$id = (int) $wpdb->insert_id;
			if ( ! $id ) {
				SV_Replica_Core::json_err( __( 'Could not save the announcement.', 'skillzversity-lms' ), 500 );
			}
		}

		$notified = 0;
		if ( $push && class_exists( 'SV_Notifications_Center' ) ) {
			$recipients = array_values( array_diff( self::announcement_recipients( $course_id ), array( $uid ) ) );
			$notified   = count( $recipients );
			SV_Notifications_Center::notify_many(
				$recipients,
				'announcement',
				sprintf( __( 'Announcement: %s', 'skillzversity-lms' ), $title ),
				$course_id ? sprintf( __( 'New announcement in %s.', 'skillzversity-lms' ), get_the_title( $course_id ) ) : __( 'New announcement for all students.', 'skillzversity-lms' ),
				$course_id ? SV_LMS::learn_url( $course_id ) : home_url( '/' )
			);
		}
		if ( $email ) {
			wp_schedule_single_event( time() + 10, 'svr_announcement_email', array( $id ) );
		}
		delete_transient( 'svr_ann0_list' );
		SV_Replica_Core::json_ok( array( 'id' => $id, 'notified' => $notified, 'reload' => true ), __( 'Announcement published.', 'skillzversity-lms' ) );
	}

	public static function delete_announcement( $id ) {
		global $wpdb;
		$table = SV_DB::table( 'announcements' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return false;
		}
		if ( (int) $row->course_id === 0 ) {
			if ( ! current_user_can( 'manage_options' ) && (int) $row->author_id !== get_current_user_id() ) {
				return false;
			}
		} elseif ( ! SV_Replica_Core::can_manage_course( (int) $row->course_id ) ) {
			return false;
		}
		$wpdb->delete( $table, array( 'id' => (int) $id ), array( '%d' ) );
		delete_transient( 'svr_ann0_list' );
		return true;
	}

	public static function ajax_announcement_delete() {
		SV_Replica_Core::check_ajax( self::CAP_COURSES );
		$id = absint( self::post_param( 'id', '0' ) );
		if ( ! self::delete_announcement( $id ) ) {
			SV_Replica_Core::json_err( __( 'Announcement not found or not yours to delete.', 'skillzversity-lms' ), 404 );
		}
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Announcement deleted.', 'skillzversity-lms' ) );
	}

	/** Batched announcement email (25 per run), incl. course 0 broadcasts. */
	public static function announcement_email_batch( $announcement_id ) {
		global $wpdb;
		$table = SV_DB::table( 'announcements' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $announcement_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row || ! $row->email_students ) {
			return;
		}
		$recipients = self::announcement_recipients( (int) $row->course_id );
		$batch      = array_slice( $recipients, (int) $row->email_offset, 25 );
		$course_title = (int) $row->course_id ? get_the_title( (int) $row->course_id ) : get_bloginfo( 'name' );
		$subject = sprintf( '[%s] %s', $course_title, $row->title );
		$body    = wp_strip_all_tags( $row->body ) . "\n\n" . ( (int) $row->course_id
			? sprintf( __( 'Open your course: %s', 'skillzversity-lms' ), SV_LMS::learn_url( (int) $row->course_id ) )
			: sprintf( __( 'Open your dashboard: %s', 'skillzversity-lms' ), home_url( '/' ) ) );
		foreach ( $batch as $user_id ) {
			$user = get_userdata( $user_id );
			if ( $user && is_email( $user->user_email ) ) {
				wp_mail( $user->user_email, $subject, $body );
			}
		}
		$sent = count( $batch );
		$wpdb->update( $table, array( 'email_offset' => (int) $row->email_offset + $sent ), array( 'id' => (int) $row->id ), array( '%d' ), array( '%d' ) );
		if ( $sent >= 25 ) {
			wp_schedule_single_event( time() + 60, 'svr_announcement_email', array( (int) $row->id ) );
		} else {
			$wpdb->update( $table, array( 'email_sent_at' => current_time( 'mysql' ) ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
		}
	}

	/** Latest broadcast (course 0) announcements, transient-cached. */
	private static function broadcast_announcements( $limit = 3 ) {
		$cached = get_transient( 'svr_ann0_list' );
		if ( is_array( $cached ) ) {
			return array_slice( $cached, 0, $limit );
		}
		global $wpdb;
		$table = SV_DB::table( 'announcements' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE course_id = 0 ORDER BY pinned DESC, created_at DESC LIMIT 5" );
		set_transient( 'svr_ann0_list', (array) $rows, 5 * MINUTE_IN_SECONDS );
		return array_slice( (array) $rows, 0, $limit );
	}

	/** Player sidebar: surface broadcasts next to course announcements. */
	public static function inject_broadcast_announcements( $html, $course_id, $item_id, $user_id ) {
		if ( ! self::announcements_enabled() || ! $user_id ) {
			return $html;
		}
		$rows = self::broadcast_announcements( 3 );
		if ( ! $rows ) {
			return $html;
		}
		$block = '<section class="sv-p2-announcements svr-ann-broadcast" aria-label="' . esc_attr__( 'Announcements for all students', 'skillzversity-lms' ) . '"><h3>' . esc_html__( 'For all students', 'skillzversity-lms' ) . '</h3><ul class="sv-p2-announcement-list">';
		foreach ( $rows as $row ) {
			$block .= '<li class="sv-p2-announcement' . ( $row->pinned ? ' is-pinned' : '' ) . '"><p class="sv-p2-announcement__head"><strong>' . esc_html( $row->title ) . '</strong> <span class="sv-muted">· ' . esc_html( date_i18n( get_option( 'date_format' ), strtotime( $row->created_at ) ) ) . '</span></p><div class="sv-p2-announcement__body">' . wp_kses_post( wpautop( $row->body ) ) . '</div></li>';
		}
		$block .= '</ul></section>';
		if ( strpos( $html, '</aside>' ) !== false ) {
			$html = str_replace( '</aside>', $block . '</aside>', $html );
		}
		return $html;
	}

	/** Student dashboard: broadcasts for anyone with an active enrolment. */
	public static function dashboard_broadcast_section( $html, $user_id ) {
		if ( ! self::announcements_enabled() || ! $user_id ) {
			return $html;
		}
		$rows = self::broadcast_announcements( 5 );
		if ( ! $rows ) {
			return $html;
		}
		global $wpdb;
		$enr = SV_DB::table( 'enrollments' );
		$has = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$enr} WHERE user_id = %d AND status IN ('active','completed') LIMIT 1", (int) $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $has ) {
			return $html;
		}
		$out = '<section class="svr-ann-broadcast-dashboard"><h3>' . esc_html__( 'Announcements', 'skillzversity-lms' ) . '</h3><ul class="sv-p2-announcement-list">';
		foreach ( $rows as $row ) {
			$out .= '<li class="sv-p2-announcement' . ( $row->pinned ? ' is-pinned' : '' ) . '"><p class="sv-p2-announcement__head"><strong>' . esc_html( $row->title ) . '</strong> <span class="sv-muted">· ' . esc_html( date_i18n( get_option( 'date_format' ), strtotime( $row->created_at ) ) ) . '</span></p><div class="sv-p2-announcement__body">' . wp_kses_post( wpautop( $row->body ) ) . '</div></li>';
		}
		return $html . $out . '</ul></section>';
	}

	// =====================================================================
	// 9. Assignments
	// =====================================================================

	/**
	 * Assignment scoring config for a lesson. Phase 2 stores a pass-mark
	 * percent (_sv_p2_assign_pass) and scores submissions 0–100; the
	 * replica builder may add explicit total/min-pass points meta. Read
	 * both defensively: explicit points win, otherwise total = 100 and
	 * min-pass = pass percent.
	 */
	public static function assignment_config( $lesson_id ) {
		$config = class_exists( 'SV_P2_Assignments' ) ? SV_P2_Assignments::config( $lesson_id ) : array(
			'instructions' => (string) get_post_field( 'post_content', $lesson_id ),
			'due'          => '',
			'pass_mark'    => 50,
			'max_mb'       => 10,
			'types'        => array(),
		);
		$total = 0;
		foreach ( array( '_sv_assign_total_points', '_sv_p2_assign_total_points', '_sv_assignment_total_points', '_sv_p2_assign_total', '_sv_assign_total' ) as $key ) {
			$value = get_post_meta( $lesson_id, $key, true );
			if ( $value !== '' && (float) $value > 0 ) {
				$total = (float) $value;
				break;
			}
		}
		$min_pass = 0;
		foreach ( array( '_sv_assign_min_pass_points', '_sv_p2_assign_min_pass_points', '_sv_assignment_min_pass_points', '_sv_p2_assign_min_pass', '_sv_assign_min_pass' ) as $key ) {
			$value = get_post_meta( $lesson_id, $key, true );
			if ( $value !== '' && (float) $value > 0 ) {
				$min_pass = (float) $value;
				break;
			}
		}
		if ( $total <= 0 ) {
			$total = 100;
		}
		if ( $min_pass <= 0 ) {
			$min_pass = round( $total * ( (int) $config['pass_mark'] / 100 ), 2 );
		}
		$config['total_points']    = $total;
		$config['min_pass_points'] = min( $min_pass, $total );
		return $config;
	}

	private static function assignment_status( $row ) {
		if ( $row->status === 'graded' ) {
			return (int) $row->passed === 1 ? 'pass' : 'fail';
		}
		return 'pending';
	}

	public static function page_assignments() {
		self::guard( self::CAP_COURSES );
		$submission_id = absint( self::get_param( 'submission_id', '0' ) );
		if ( $submission_id ) {
			self::assignment_review( $submission_id );
			return;
		}
		global $wpdb;
		$table   = SV_DB::table( 'assignment_submissions' );
		$search  = self::get_param( 'search' );
		$course  = absint( self::get_param( 'course_id', '0' ) );
		$status  = self::get_param( 'status' );
		$from    = self::get_param( 'date_from' );
		$to      = self::get_param( 'date_to' );
		$paged   = max( 1, absint( self::get_param( 'paged', '1' ) ) );
		$orderby = self::get_param( 'orderby', 'date' );
		$order   = self::get_param( 'order' ) === 'asc' ? 'asc' : 'desc';

		$where  = array( '1=1' . self::scope_sql( 's.course_id' ) );
		$params = array();
		if ( $course ) {
			$where[]  = 's.course_id = %d';
			$params[] = $course;
		}
		if ( $status === 'pass' ) {
			$where[] = "s.status = 'graded' AND s.passed = 1";
		} elseif ( $status === 'fail' ) {
			$where[] = "s.status = 'graded' AND s.passed = 0";
		} elseif ( $status === 'pending' ) {
			$where[] = "s.status <> 'graded'";
		}
		if ( $from !== '' ) {
			$where[]  = 's.submitted_at >= %s';
			$params[] = $from . ' 00:00:00';
		}
		if ( $to !== '' ) {
			$where[]  = 's.submitted_at <= %s';
			$params[] = $to . ' 23:59:59';
		}
		$join = '';
		if ( $search !== '' ) {
			$join     = " LEFT JOIN {$wpdb->users} u ON u.ID = s.user_id LEFT JOIN {$wpdb->posts} p ON p.ID = s.lesson_id";
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(u.display_name LIKE %s OR u.user_email LIKE %s OR p.post_title LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		$order_map = array( 'date' => 's.submitted_at', 'score' => 's.score' );
		$order_sql = ( $order_map[ $orderby ] ?? 's.submitted_at' ) . ' ' . strtoupper( $order );
		$where_sql = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} s{$join} WHERE {$where_sql}", $params ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.* FROM {$table} s{$join} WHERE {$where_sql} ORDER BY {$order_sql} LIMIT %d OFFSET %d",
			array_merge( $params, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) )
		) );
		// phpcs:enable
		$users  = self::users_for( wp_list_pluck( $rows, 'user_id' ) );
		$titles = self::titles_for( array_merge( wp_list_pluck( $rows, 'lesson_id' ), wp_list_pluck( $rows, 'course_id' ) ) );

		SV_Replica_Core::page_open( __( 'Assignments', 'skillzversity-lms' ) );
		self::notice();
		ob_start();
		SV_Replica_Core::counted_select( 'status', $status, array(
			''        => array( __( 'All', 'skillzversity-lms' ), null ),
			'pass'    => array( __( 'Pass', 'skillzversity-lms' ), null ),
			'fail'    => array( __( 'Fail', 'skillzversity-lms' ), null ),
			'pending' => array( __( 'Pending', 'skillzversity-lms' ), null ),
		), __( 'Status', 'skillzversity-lms' ) );
		$status_html = ob_get_clean();

		self::list_form_open( 'sv-assignments' );
		SV_Replica_Core::toolbar( array(
			'search'             => $search,
			'search_placeholder' => __( 'Search student or assignment…', 'skillzversity-lms' ),
			'filters_html'       => self::filters_html( $course, $from, $to, $status_html ),
			'has_filters'        => $course || $status !== '' || $from !== '' || $to !== '',
		) );

		if ( empty( $rows ) ) {
			SV_Replica_Core::empty_state( $search !== '' ? __( 'No Assignments Found. Try using different keywords.', 'skillzversity-lms' ) : __( 'No Data Found.', 'skillzversity-lms' ) );
		} else {
			SV_Replica_Core::table_open( array(
				'student'    => array( __( 'Student', 'skillzversity-lms' ), false ),
				'assignment' => array( __( 'Assignment', 'skillzversity-lms' ), false ),
				'date'       => array( __( 'Submitted', 'skillzversity-lms' ), true ),
				'score'      => array( __( 'Score / Points', 'skillzversity-lms' ), true ),
				'status'     => array( __( 'Status', 'skillzversity-lms' ), false ),
				'action'     => array( __( 'Action', 'skillzversity-lms' ), false ),
			), $orderby, $order, false );
			foreach ( $rows as $row ) {
				$config = self::assignment_config( (int) $row->lesson_id );
				$state  = self::assignment_status( $row );
				echo '<tr>';
				echo '<td>' . self::person_cell( (int) $row->user_id, $users ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td><strong>' . esc_html( $titles[ (int) $row->lesson_id ] ?? get_the_title( (int) $row->lesson_id ) ) . '</strong><span class="sv-rp__meta-line">' . esc_html( $titles[ (int) $row->course_id ] ?? get_the_title( (int) $row->course_id ) ) . '</span></td>';
				echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->submitted_at ) ) . '</td>';
				if ( $row->status === 'graded' && $row->score !== null ) {
					$points = round( ( (float) $row->score / 100 ) * $config['total_points'], 2 );
					echo '<td>' . esc_html( number_format_i18n( $points, 2 ) . ' / ' . number_format_i18n( $config['total_points'], 2 ) ) . ' <span class="sv-rp__muted">(' . esc_html( number_format_i18n( (float) $row->score, 0 ) ) . '%)</span></td>';
				} else {
					echo '<td>— / ' . esc_html( number_format_i18n( $config['total_points'], 2 ) ) . '</td>';
				}
				echo '<td>' . SV_Replica_Core::status_badge( $state ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td><a class="sv-rp__link" href="' . esc_url( admin_url( 'admin.php?page=sv-assignments&submission_id=' . (int) $row->id ) ) . '">' . esc_html__( 'Review', 'skillzversity-lms' ) . '</a></td>';
				echo '</tr>';
			}
			SV_Replica_Core::table_close();
			SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
		}
		echo '</form>';
		SV_Replica_Core::page_close();
	}

	private static function assignment_review( $submission_id ) {
		global $wpdb;
		$table = SV_DB::table( 'assignment_submissions' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $submission_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		SV_Replica_Core::page_open( __( 'Review Assignment', 'skillzversity-lms' ) );
		echo '<a class="sv-rp__back" href="' . esc_url( admin_url( 'admin.php?page=sv-assignments' ) ) . '">← ' . esc_html__( 'Back to Assignments', 'skillzversity-lms' ) . '</a>';
		if ( ! $row || ! SV_Replica_Core::can_manage_course( (int) $row->course_id ) ) {
			SV_Replica_Core::empty_state( __( 'Submission not found.', 'skillzversity-lms' ) );
			SV_Replica_Core::page_close();
			return;
		}
		$config  = self::assignment_config( (int) $row->lesson_id );
		$student = get_userdata( (int) $row->user_id );
		$state   = self::assignment_status( $row );
		$points  = $row->score !== null ? round( ( (float) $row->score / 100 ) * $config['total_points'], 2 ) : '';

		echo '<div class="sv-rp__grid"><div>';
		SV_Replica_Core::card_open( get_the_title( (int) $row->lesson_id ) );
		echo '<p class="sv-rp__muted">' . esc_html( get_the_title( (int) $row->course_id ) ) . '</p>';
		echo '<dl>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Student', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( $student ? $student->display_name . ' (' . $student->user_email . ')' : '—' ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Submitted', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::date_fmt( $row->submitted_at ) ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Status', 'skillzversity-lms' ) . '</dt><dd>' . SV_Replica_Core::status_badge( $state ) . '</dd></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		if ( $row->status === 'graded' ) {
			$grader = get_userdata( (int) $row->graded_by );
			echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Graded', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::date_fmt( $row->graded_at ) . ( $grader ? ' · ' . $grader->display_name : '' ) ) . '</dd></div>';
		}
		echo '</dl>';
		echo '<h4>' . esc_html__( 'Submission', 'skillzversity-lms' ) . '</h4>';
		if ( trim( (string) $row->body ) !== '' ) {
			echo '<div class="svr-submission-body">' . wp_kses_post( wpautop( $row->body ) ) . '</div>';
		} else {
			echo '<p class="sv-rp__muted">' . esc_html__( 'No written submission.', 'skillzversity-lms' ) . '</p>';
		}
		if ( $row->file_path ) {
			$download = wp_nonce_url( admin_url( 'admin-post.php?action=svr_assignment_download&submission_id=' . (int) $row->id ), 'svr_assignment_download_' . (int) $row->id );
			echo '<p><a class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" href="' . esc_url( $download ) . '"><span class="dashicons dashicons-download"></span> ' . esc_html( $row->file_name ? $row->file_name : __( 'Download file', 'skillzversity-lms' ) ) . ' (' . esc_html( size_format( (int) $row->file_size ) ) . ')</a></p>';
		}
		SV_Replica_Core::card_close();

		SV_Replica_Core::card_open( __( 'Assignment Instructions', 'skillzversity-lms' ) );
		echo '<div class="svr-instructions">' . wp_kses_post( wpautop( $config['instructions'] ) ) . '</div>';
		echo '<dl>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Total Points', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( number_format_i18n( $config['total_points'], 2 ) ) . '</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Minimum Pass Points', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( number_format_i18n( $config['min_pass_points'], 2 ) ) . '</dd></div>';
		if ( ! empty( $config['due'] ) ) {
			echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Due', 'skillzversity-lms' ) . '</dt><dd>' . esc_html( SV_Replica_Core::date_fmt( $config['due'] ) ) . '</dd></div>';
		}
		echo '</dl>';
		SV_Replica_Core::card_close();
		echo '</div><div>';

		SV_Replica_Core::card_open( __( 'Grading', 'skillzversity-lms' ) );
		echo '<div class="sv-rp__field"><label for="svr-grade-points">' . esc_html__( 'Points earned', 'skillzversity-lms' ) . '</label>'
			. '<span class="sv-rp__number"><input type="number" id="svr-grade-points" min="0" max="' . esc_attr( $config['total_points'] ) . '" step="0.01" value="' . esc_attr( $points ) . '" data-total="' . esc_attr( $config['total_points'] ) . '" data-min-pass="' . esc_attr( $config['min_pass_points'] ) . '"><span class="sv-rp__suffix">/ ' . esc_html( number_format_i18n( $config['total_points'], 2 ) ) . '</span></span>'
			. '<span class="sv-rp__hint" id="svr-grade-derived"></span></div>';
		echo '<div class="sv-rp__field"><label for="svr-grade-result">' . esc_html__( 'Result', 'skillzversity-lms' ) . '</label>'
			. '<select id="svr-grade-result"><option value="auto">' . esc_html__( 'Auto (from points)', 'skillzversity-lms' ) . '</option><option value="pass">' . esc_html__( 'Pass', 'skillzversity-lms' ) . '</option><option value="fail">' . esc_html__( 'Fail', 'skillzversity-lms' ) . '</option></select></div>';
		echo '<div class="sv-rp__field"><label for="svr-grade-feedback">' . esc_html__( 'Feedback', 'skillzversity-lms' ) . '</label>'
			. '<textarea id="svr-grade-feedback" rows="5">' . esc_textarea( (string) $row->feedback ) . '</textarea></div>';
		echo '<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-grade-save" data-submission-id="' . esc_attr( (int) $row->id ) . '">' . esc_html__( 'Save Grade', 'skillzversity-lms' ) . '</button>';
		echo '<p class="sv-rp__hint">' . esc_html__( 'Passing marks the lesson complete for the student. You can re-grade at any time.', 'skillzversity-lms' ) . '</p>';
		SV_Replica_Core::card_close();
		echo '</div></div>';
		SV_Replica_Core::page_close();
	}

	public static function ajax_assignment_grade() {
		$uid = SV_Replica_Core::check_ajax( self::CAP_COURSES );
		$submission_id = absint( self::post_param( 'submission_id', '0' ) );
		$points        = isset( $_POST['points'] ) ? (float) wp_unslash( $_POST['points'] ) : -1; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result        = self::post_param( 'result', 'auto' );
		$feedback      = isset( $_POST['feedback'] ) ? sanitize_textarea_field( wp_unslash( $_POST['feedback'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

		global $wpdb;
		$table = SV_DB::table( 'assignment_submissions' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $submission_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			SV_Replica_Core::json_err( __( 'Submission not found.', 'skillzversity-lms' ), 404 );
		}
		if ( ! SV_Replica_Core::can_manage_course( (int) $row->course_id ) ) {
			SV_Replica_Core::json_err( __( 'You cannot grade this submission.', 'skillzversity-lms' ), 403 );
		}
		$config = self::assignment_config( (int) $row->lesson_id );
		if ( $points < 0 || $points > $config['total_points'] ) {
			SV_Replica_Core::json_err( sprintf( __( 'Points must be between 0 and %s.', 'skillzversity-lms' ), number_format_i18n( $config['total_points'], 2 ) ) );
		}
		$passed = $points >= $config['min_pass_points'];
		if ( $result === 'pass' ) {
			$passed = true;
		} elseif ( $result === 'fail' ) {
			$passed = false;
		}
		$percent = $config['total_points'] > 0 ? round( ( $points / $config['total_points'] ) * 100, 2 ) : 0;

		// Phase 2 grade() stores the percent score, updates progress on
		// pass (and un-completes on a re-grade to fail), and fires
		// sv_p2_assignment_graded → on-site notification + email per
		// settings toggles.
		$graded = SV_P2_Assignments::grade( $uid, $submission_id, $percent, $feedback, $passed );
		if ( is_wp_error( $graded ) ) {
			SV_Replica_Core::json_err( $graded->get_error_message(), 400 );
		}
		SV_Replica_Core::json_ok( array(
			'passed'        => $passed,
			'score_percent' => $percent,
			'points'        => $points,
			'reload'        => true,
		), $passed ? __( 'Graded: Pass. The lesson is now complete for the student.', 'skillzversity-lms' ) : __( 'Graded: Fail.', 'skillzversity-lms' ) );
	}

	/** Secure assignment file download (cap + nonce + scope + path check). */
	public static function download_assignment_file() {
		$submission_id = isset( $_GET['submission_id'] ) ? absint( $_GET['submission_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! current_user_can( self::CAP_COURSES ) || ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'svr_assignment_download_' . $submission_id ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ), 403 );
		}
		global $wpdb;
		$table = SV_DB::table( 'assignment_submissions' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $submission_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row || ! $row->file_path || ! SV_Replica_Core::can_manage_course( (int) $row->course_id ) ) {
			wp_die( esc_html__( 'File not found.', 'skillzversity-lms' ), 404 );
		}
		$uploads = wp_upload_dir();
		$base    = realpath( $uploads['basedir'] . '/sv-assignments' );
		$full    = realpath( $uploads['basedir'] . $row->file_path );
		if ( ! $base || ! $full || strpos( $full, $base ) !== 0 || ! is_file( $full ) ) {
			wp_die( esc_html__( 'File not found.', 'skillzversity-lms' ), 404 );
		}
		$mime = wp_check_filetype( $full )['type'] ?: 'application/octet-stream';
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $row->file_name ?: basename( $full ) ) . '"' );
		header( 'Content-Length: ' . filesize( $full ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $full ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	// =====================================================================
	// 10. Quiz Attempts
	// =====================================================================

	/** Decode per-question result rows from an attempt. */
	public static function attempt_rows( $attempt ) {
		$answers = json_decode( (string) $attempt->answers, true );
		if ( ! is_array( $answers ) ) {
			return array();
		}
		return array_values( array_filter( $answers, function ( $row ) {
			return is_array( $row ) && isset( $row['id'], $row['type'] );
		} ) );
	}

	/** Earned/total marks for an attempt (answers JSON, quiz fallback). */
	public static function attempt_marks( $attempt ) {
		$rows = self::attempt_rows( $attempt );
		if ( $rows ) {
			$earned = 0.0;
			$total  = 0.0;
			foreach ( $rows as $row ) {
				$points  = max( 1, (float) ( $row['points'] ?? 1 ) );
				$total  += $points;
				$earned += (float) ( $row['earned'] ?? 0 );
			}
			return array( $earned, $total );
		}
		$total = 0.0;
		foreach ( SV_CPT::get_questions( (int) $attempt->quiz_id ) as $q ) {
			$total += max( 1, (float) ( $q['points'] ?? 1 ) );
		}
		if ( $total <= 0 ) {
			$total = 100;
		}
		return array( round( $total * ( (float) $attempt->score_percent / 100 ), 2 ), $total );
	}

	private static function attempt_result( $attempt ) {
		if ( $attempt->status === 'pending_review' ) {
			return 'pending';
		}
		foreach ( self::attempt_rows( $attempt ) as $row ) {
			if ( ! empty( $row['pending'] ) ) {
				return 'pending';
			}
		}
		return (int) $attempt->passed === 1 ? 'pass' : 'fail';
	}

	public static function page_quiz_attempts() {
		self::guard( self::CAP_COURSES );
		$attempt_id = absint( self::get_param( 'attempt_id', '0' ) );
		if ( $attempt_id ) {
			self::attempt_review( $attempt_id );
			return;
		}
		global $wpdb;
		$table   = SV_DB::table( 'quiz_attempts' );
		$search  = self::get_param( 'search' );
		$course  = absint( self::get_param( 'course_id', '0' ) );
		$result  = self::get_param( 'result' );
		$from    = self::get_param( 'date_from' );
		$to      = self::get_param( 'date_to' );
		$paged   = max( 1, absint( self::get_param( 'paged', '1' ) ) );
		$orderby = self::get_param( 'orderby', 'date' );
		$order   = self::get_param( 'order' ) === 'asc' ? 'asc' : 'desc';

		$where  = array( '1=1' . self::scope_sql( 'a.course_id' ) );
		$params = array();
		if ( $course ) {
			$where[]  = 'a.course_id = %d';
			$params[] = $course;
		}
		if ( $result === 'pass' ) {
			$where[] = "a.status = 'graded' AND a.passed = 1";
		} elseif ( $result === 'fail' ) {
			$where[] = "a.status = 'graded' AND a.passed = 0";
		} elseif ( $result === 'pending' ) {
			$where[] = "a.status = 'pending_review'";
		}
		if ( $from !== '' ) {
			$where[]  = 'a.created_at >= %s';
			$params[] = $from . ' 00:00:00';
		}
		if ( $to !== '' ) {
			$where[]  = 'a.created_at <= %s';
			$params[] = $to . ' 23:59:59';
		}
		$join = '';
		if ( $search !== '' ) {
			$join     = " LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id LEFT JOIN {$wpdb->posts} p ON p.ID = a.quiz_id";
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(u.display_name LIKE %s OR u.user_email LIKE %s OR p.post_title LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		$order_map = array( 'date' => 'a.created_at', 'marks' => 'a.score_percent' );
		$order_sql = ( $order_map[ $orderby ] ?? 'a.created_at' ) . ' ' . strtoupper( $order );
		$where_sql = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} a{$join} WHERE {$where_sql}", $params ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT a.* FROM {$table} a{$join} WHERE {$where_sql} ORDER BY {$order_sql} LIMIT %d OFFSET %d",
			array_merge( $params, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) )
		) );
		// phpcs:enable
		$users  = self::users_for( wp_list_pluck( $rows, 'user_id' ) );
		$titles = self::titles_for( array_merge( wp_list_pluck( $rows, 'quiz_id' ), wp_list_pluck( $rows, 'course_id' ) ) );

		SV_Replica_Core::page_open( __( 'Quiz Attempts', 'skillzversity-lms' ) );
		self::notice();
		ob_start();
		SV_Replica_Core::counted_select( 'result', $result, array(
			''        => array( __( 'All', 'skillzversity-lms' ), null ),
			'pass'    => array( __( 'Pass', 'skillzversity-lms' ), null ),
			'fail'    => array( __( 'Fail', 'skillzversity-lms' ), null ),
			'pending' => array( __( 'Pending', 'skillzversity-lms' ), null ),
		), __( 'Result', 'skillzversity-lms' ) );
		$result_html = ob_get_clean();

		self::list_form_open( 'sv-quiz-attempts' );
		SV_Replica_Core::toolbar( array(
			'bulk'               => array( 'delete' => __( 'Delete Permanently', 'skillzversity-lms' ) ),
			'search'             => $search,
			'search_placeholder' => __( 'Search student or quiz…', 'skillzversity-lms' ),
			'filters_html'       => self::filters_html( $course, $from, $to, $result_html ),
			'has_filters'        => $course || $result !== '' || $from !== '' || $to !== '',
		) );

		if ( empty( $rows ) ) {
			SV_Replica_Core::empty_state( $search !== '' ? __( 'No Attempts Found. Try using different keywords.', 'skillzversity-lms' ) : __( 'No Data Found.', 'skillzversity-lms' ) );
		} else {
			SV_Replica_Core::table_open( array(
				'student' => array( __( 'Student', 'skillzversity-lms' ), false ),
				'quiz'    => array( __( 'Quiz Info', 'skillzversity-lms' ), false ),
				'date'    => array( __( 'Date', 'skillzversity-lms' ), true ),
				'marks'   => array( __( 'Marks', 'skillzversity-lms' ), true ),
				'result'  => array( __( 'Result', 'skillzversity-lms' ), false ),
				'action'  => array( __( 'Action', 'skillzversity-lms' ), false ),
			), $orderby, $order );
			foreach ( $rows as $row ) {
				list( $earned, $total_marks ) = self::attempt_marks( $row );
				echo '<tr>';
				echo '<td class="sv-rp__col-check"><input type="checkbox" name="svr_ids[]" value="' . esc_attr( (int) $row->id ) . '"></td>';
				echo '<td>' . self::person_cell( (int) $row->user_id, $users ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td><strong>' . esc_html( $titles[ (int) $row->quiz_id ] ?? get_the_title( (int) $row->quiz_id ) ) . '</strong><span class="sv-rp__meta-line">' . esc_html( $titles[ (int) $row->course_id ] ?? get_the_title( (int) $row->course_id ) ) . '</span></td>';
				echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->created_at ) ) . '</td>';
				echo '<td>' . esc_html( number_format_i18n( $earned, 2 ) . ' / ' . number_format_i18n( $total_marks, 2 ) ) . '</td>';
				echo '<td>' . SV_Replica_Core::status_badge( self::attempt_result( $row ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td><a class="sv-rp__link" href="' . esc_url( admin_url( 'admin.php?page=sv-quiz-attempts&attempt_id=' . (int) $row->id ) ) . '">' . esc_html__( 'Review', 'skillzversity-lms' ) . '</a></td>';
				echo '</tr>';
			}
			SV_Replica_Core::table_close();
			SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
		}
		echo '</form>';
		SV_Replica_Core::page_close();
	}

	/** Quiz time-limit label from defensive meta keys. */
	private static function quiz_time_limit( $quiz_id ) {
		$value = get_post_meta( $quiz_id, '_sv_time_limit_value', true );
		$unit  = get_post_meta( $quiz_id, '_sv_time_limit_unit', true );
		if ( $value !== '' && (float) $value > 0 ) {
			return sprintf( '%s %s', number_format_i18n( (float) $value ), $unit ? sanitize_text_field( $unit ) : __( 'minutes', 'skillzversity-lms' ) );
		}
		foreach ( array( '_sv_quiz_time_limit', '_sv_time_limit', '_sv_quiz_time', '_sv_time_limit_minutes' ) as $key ) {
			$v = get_post_meta( $quiz_id, $key, true );
			if ( $v !== '' && (float) $v > 0 ) {
				return sprintf( __( '%s minutes', 'skillzversity-lms' ), number_format_i18n( (float) $v ) );
			}
		}
		$seconds = get_post_meta( $quiz_id, '_sv_time_limit_seconds', true );
		if ( $seconds !== '' && (int) $seconds > 0 ) {
			return self::fmt_duration( (int) $seconds );
		}
		return __( 'No limit', 'skillzversity-lms' );
	}

	/** Human-readable option label (string or array option shapes). */
	private static function option_label( $option ) {
		if ( is_array( $option ) ) {
			$text = (string) ( $option['text'] ?? $option['label'] ?? $option['title'] ?? '' );
			if ( $text === '' && ! empty( $option['image'] ) ) {
				$text = __( '(image)', 'skillzversity-lms' );
			}
			return $text;
		}
		return (string) $option;
	}

	/**
	 * Render a given/correct answer value for any of the 8 question types
	 * (mcq, truefalse, short, essay, fillblank, matching, image, ordering).
	 * $value may be scalar, list, or map; $question carries the definition.
	 */
	public static function answer_text( $question, $value, $is_correct_side = false ) {
		$type    = (string) ( $question['type'] ?? 'mcq' );
		$options = (array) ( $question['options'] ?? array() );
		if ( $value === null || $value === '' || $value === array() ) {
			return '<span class="sv-rp__muted">' . esc_html__( '(no answer)', 'skillzversity-lms' ) . '</span>';
		}
		switch ( $type ) {
			case 'truefalse':
				$bool = ( $value === true || $value === 'true' || $value === 1 || $value === '1' );
				return esc_html( $bool ? __( 'True', 'skillzversity-lms' ) : __( 'False', 'skillzversity-lms' ) );
			case 'mcq':
			case 'image':
				$indexes = is_array( $value ) ? array_values( $value ) : array( $value );
				$labels  = array();
				foreach ( $indexes as $idx ) {
					if ( is_numeric( $idx ) && isset( $options[ (int) $idx ] ) ) {
						$label = self::option_label( $options[ (int) $idx ] );
						$labels[] = ( $label !== '' ? $label : sprintf( __( 'Option %d', 'skillzversity-lms' ), (int) $idx + 1 ) );
					} else {
						$labels[] = is_scalar( $idx ) ? (string) $idx : wp_json_encode( $idx );
					}
				}
				return esc_html( implode( ', ', $labels ) );
			case 'fillblank':
				$values = is_array( $value ) ? array_values( $value ) : array( $value );
				return esc_html( implode( ' · ', array_map( function ( $v ) { return is_scalar( $v ) ? (string) $v : wp_json_encode( $v ); }, $values ) ) );
			case 'matching':
				$pairs = (array) ( $question['pairs'] ?? $question['matching'] ?? array() );
				$lines = array();
				if ( is_array( $value ) ) {
					foreach ( $value as $left => $right ) {
						$left_label  = is_numeric( $left ) && isset( $pairs[ (int) $left ] ) ? self::pair_left( $pairs[ (int) $left ] ) : (string) $left;
						$right_label = self::matching_right_label( $question, $right );
						$lines[]     = $left_label . ' → ' . $right_label;
					}
				} else {
					$lines[] = (string) $value;
				}
				return esc_html( implode( '; ', $lines ) );
			case 'ordering':
				$items  = (array) ( $question['items'] ?? $question['options'] ?? $question['order'] ?? array() );
				$values = is_array( $value ) ? array_values( $value ) : array( $value );
				$labels = array();
				foreach ( $values as $idx ) {
					$labels[] = is_numeric( $idx ) && isset( $items[ (int) $idx ] ) ? self::option_label( $items[ (int) $idx ] ) : ( is_scalar( $idx ) ? (string) $idx : wp_json_encode( $idx ) );
				}
				return esc_html( implode( ' → ', $labels ) );
			default: // short, essay, anything else
				return esc_html( is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) );
		}
	}

	private static function pair_left( $pair ) {
		if ( is_array( $pair ) ) {
			return (string) ( $pair['left'] ?? $pair['question'] ?? $pair[0] ?? '' );
		}
		return (string) $pair;
	}

	private static function matching_right_label( $question, $right ) {
		$pairs = (array) ( $question['pairs'] ?? $question['matching'] ?? array() );
		if ( is_numeric( $right ) && isset( $pairs[ (int) $right ] ) && is_array( $pairs[ (int) $right ] ) ) {
			return (string) ( $pairs[ (int) $right ]['right'] ?? $pairs[ (int) $right ]['answer'] ?? $pairs[ (int) $right ][1] ?? $right );
		}
		return is_scalar( $right ) ? (string) $right : wp_json_encode( $right );
	}

	/** Correct-answer value for a question (definition or result row). */
	private static function correct_value( $question, $row ) {
		if ( isset( $row['correct_answer'] ) ) {
			return $row['correct_answer'];
		}
		$type = (string) ( $question['type'] ?? '' );
		if ( $type === 'matching' ) {
			$map = array();
			foreach ( (array) ( $question['pairs'] ?? $question['matching'] ?? array() ) as $i => $pair ) {
				$map[ $i ] = is_array( $pair ) ? ( $pair['right'] ?? $pair['answer'] ?? $pair[1] ?? '' ) : $pair;
			}
			return $map;
		}
		if ( $type === 'ordering' ) {
			return $question['correct_order'] ?? $question['order'] ?? $question['answer'] ?? null;
		}
		if ( $type === 'fillblank' ) {
			$blanks = $question['blanks'] ?? $question['answers'] ?? $question['answer'] ?? null;
			if ( is_array( $blanks ) ) {
				// Each blank may hold several accepted answers; show the first.
				return array_map( function ( $b ) { return is_array( $b ) ? ( $b[0] ?? '' ) : $b; }, $blanks );
			}
			return $blanks;
		}
		if ( in_array( $type, array( 'mcq', 'image' ), true ) && ! empty( $question['multiple'] ) && ! empty( $question['answers'] ) ) {
			return $question['answers'];
		}
		return $question['answer'] ?? $question['correct_answer'] ?? null;
	}

	private static function attempt_review( $attempt_id ) {
		global $wpdb;
		$table   = SV_DB::table( 'quiz_attempts' );
		$attempt = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $attempt_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		SV_Replica_Core::page_open( __( 'Quiz Attempt Review', 'skillzversity-lms' ) );
		echo '<a class="sv-rp__back" href="' . esc_url( admin_url( 'admin.php?page=sv-quiz-attempts' ) ) . '">← ' . esc_html__( 'Back to Quiz Attempts', 'skillzversity-lms' ) . '</a>';
		if ( ! $attempt || ! SV_Replica_Core::can_manage_course( (int) $attempt->course_id ) ) {
			SV_Replica_Core::empty_state( __( 'Attempt not found.', 'skillzversity-lms' ) );
			SV_Replica_Core::page_close();
			return;
		}
		$student   = get_userdata( (int) $attempt->user_id );
		$questions = SV_CPT::get_questions( (int) $attempt->quiz_id );
		$q_by_id   = array();
		foreach ( $questions as $q ) {
			$q_by_id[ (string) ( $q['id'] ?? '' ) ] = $q;
		}
		$rows = self::attempt_rows( $attempt );
		list( $earned, $total_marks ) = self::attempt_marks( $attempt );
		$correct_count   = 0;
		$incorrect_count = 0;
		foreach ( $rows as $row ) {
			if ( ! empty( $row['pending'] ) ) {
				continue;
			}
			if ( ! empty( $row['correct'] ) ) {
				$correct_count++;
			} else {
				$incorrect_count++;
			}
		}
		$earned_pct = $total_marks > 0 ? round( ( $earned / $total_marks ) * 100, 2 ) : (float) $attempt->score_percent;
		$result     = self::attempt_result( $attempt );

		echo '<h2 class="svr-review-title">' . esc_html( get_the_title( (int) $attempt->course_id ) ) . ' <span class="sv-rp__muted">/</span> ' . esc_html( get_the_title( (int) $attempt->quiz_id ) ) . '</h2>';

		SV_Replica_Core::card_open( __( 'Attempt Summary', 'skillzversity-lms' ) );
		echo '<div class="svr-summary-grid">';
		$summary = array(
			__( 'Attempt By', 'skillzversity-lms' )    => $student ? $student->display_name . ' (' . $student->user_email . ')' : '—',
			__( 'Date', 'skillzversity-lms' )          => SV_Replica_Core::date_fmt( $attempt->created_at ),
			__( 'Questions', 'skillzversity-lms' )     => number_format_i18n( count( $questions ) ? count( $questions ) : count( $rows ) ),
			__( 'Quiz Time', 'skillzversity-lms' )     => self::quiz_time_limit( (int) $attempt->quiz_id ),
			__( 'Attempt Time', 'skillzversity-lms' )  => self::fmt_duration( (int) ( $attempt->duration_seconds ?? 0 ) ),
			__( 'Total Marks', 'skillzversity-lms' )   => number_format_i18n( $total_marks, 2 ),
			__( 'Pass Marks', 'skillzversity-lms' )    => number_format_i18n( SV_Quiz::pass_percent( (int) $attempt->quiz_id ) ) . '%',
			__( 'Correct', 'skillzversity-lms' )       => number_format_i18n( $correct_count ),
			__( 'Incorrect', 'skillzversity-lms' )     => number_format_i18n( $incorrect_count ),
		);
		foreach ( $summary as $label => $value ) {
			echo '<div class="sv-rp__kv"><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Earned Marks', 'skillzversity-lms' ) . '</dt><dd><span data-svr-earned-marks>' . esc_html( number_format_i18n( $earned, 2 ) ) . '</span> (<span data-svr-earned-pct>' . esc_html( number_format_i18n( $earned_pct, 2 ) ) . '</span>%)</dd></div>';
		echo '<div class="sv-rp__kv"><dt>' . esc_html__( 'Result', 'skillzversity-lms' ) . '</dt><dd data-svr-attempt-result>' . SV_Replica_Core::status_badge( $result ) . '</dd></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</div>';
		SV_Replica_Core::card_close();

		SV_Replica_Core::card_open( __( 'Quiz Overview', 'skillzversity-lms' ) );
		if ( ! $rows ) {
			SV_Replica_Core::empty_state( __( 'This attempt has no per-question answer data (imported summary only).', 'skillzversity-lms' ) );
		} else {
			SV_Replica_Core::table_open( array(
				'no'       => array( __( 'No', 'skillzversity-lms' ), false ),
				'type'     => array( __( 'Type', 'skillzversity-lms' ), false ),
				'question' => array( __( 'Questions', 'skillzversity-lms' ), false ),
				'given'    => array( __( 'Given Answer', 'skillzversity-lms' ), false ),
				'correct'  => array( __( 'Correct Answer', 'skillzversity-lms' ), false ),
				'result'   => array( __( 'Result', 'skillzversity-lms' ), false ),
				'review'   => array( __( 'Review', 'skillzversity-lms' ), false ),
			), '', 'desc', false );
			$type_labels = array(
				'mcq' => __( 'Multiple Choice', 'skillzversity-lms' ), 'truefalse' => __( 'True/False', 'skillzversity-lms' ),
				'short' => __( 'Short Answer', 'skillzversity-lms' ), 'essay' => __( 'Essay', 'skillzversity-lms' ),
				'fillblank' => __( 'Fill in the Blanks', 'skillzversity-lms' ), 'matching' => __( 'Matching', 'skillzversity-lms' ),
				'image' => __( 'Image Answering', 'skillzversity-lms' ), 'ordering' => __( 'Ordering', 'skillzversity-lms' ),
			);
			foreach ( $rows as $i => $row ) {
				$q        = $q_by_id[ (string) $row['id'] ] ?? array( 'id' => $row['id'], 'type' => $row['type'], 'question' => '', 'options' => array() );
				$q['type'] = (string) ( $row['type'] ?? $q['type'] ?? 'mcq' );
				$pending  = ! empty( $row['pending'] );
				$is_ok    = ! empty( $row['correct'] );
				echo '<tr data-svr-qrow="' . esc_attr( (string) $row['id'] ) . '">';
				echo '<td>' . esc_html( number_format_i18n( $i + 1 ) ) . '</td>';
				echo '<td>' . esc_html( $type_labels[ $q['type'] ] ?? ucwords( str_replace( '_', ' ', $q['type'] ) ) ) . '<span class="sv-rp__meta-line">' . esc_html( number_format_i18n( (float) ( $row['earned'] ?? 0 ), 2 ) . ' / ' . number_format_i18n( (float) ( $row['points'] ?? 1 ), 2 ) ) . '</span></td>';
				echo '<td>' . esc_html( (string) ( $q['question'] ?? '' ) ) . '</td>';
				echo '<td>' . self::answer_text( $q, $row['given'] ?? null ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				// New-grader rows carry correct_answer as human-readable
				// text; legacy rows carry an index/bool to resolve.
				if ( isset( $row['correct_answer'] ) && is_string( $row['correct_answer'] ) && $row['correct_answer'] !== '' ) {
					echo '<td>' . esc_html( $row['correct_answer'] ) . '</td>';
				} else {
					echo '<td>' . self::answer_text( $q, self::correct_value( $q, $row ), true ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '<td data-svr-qresult>' . ( $pending ? SV_Replica_Core::badge( __( 'Pending', 'skillzversity-lms' ), 'amber' ) : ( $is_ok ? SV_Replica_Core::badge( __( 'Correct', 'skillzversity-lms' ), 'green' ) : SV_Replica_Core::badge( __( 'Incorrect', 'skillzversity-lms' ), 'red' ) ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td><span class="svr-mark-actions">'
					. '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-mark data-attempt-id="' . esc_attr( (int) $attempt->id ) . '" data-question-id="' . esc_attr( (string) $row['id'] ) . '" data-correct="1">' . esc_html__( 'Mark as correct', 'skillzversity-lms' ) . '</button>'
					. '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-mark data-attempt-id="' . esc_attr( (int) $attempt->id ) . '" data-question-id="' . esc_attr( (string) $row['id'] ) . '" data-correct="0">' . esc_html__( 'Mark as incorrect', 'skillzversity-lms' ) . '</button>'
					. '</span></td>';
				echo '</tr>';
			}
			SV_Replica_Core::table_close();
		}
		SV_Replica_Core::card_close();

		SV_Replica_Core::card_open( __( 'Instructor Feedback', 'skillzversity-lms' ) );
		echo '<div class="sv-rp__field"><textarea id="svr-attempt-feedback" rows="4" placeholder="' . esc_attr__( 'Write feedback for the student…', 'skillzversity-lms' ) . '">' . esc_textarea( (string) ( $attempt->feedback ?? '' ) ) . '</textarea></div>';
		echo '<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-attempt-feedback-save" data-attempt-id="' . esc_attr( (int) $attempt->id ) . '">' . esc_html__( 'Update', 'skillzversity-lms' ) . '</button>';
		SV_Replica_Core::card_close();
		SV_Replica_Core::page_close();
	}

	/** Recompute score/pass/status/progress after a mark change. */
	private static function recompute_attempt( $attempt, $rows, $grader_id ) {
		global $wpdb;
		$total   = 0.0;
		$earned  = 0.0;
		$pending = false;
		foreach ( $rows as $row ) {
			$points  = max( 1, (float) ( $row['points'] ?? 1 ) );
			$total  += $points;
			$earned += (float) ( $row['earned'] ?? 0 );
			if ( ! empty( $row['pending'] ) ) {
				$pending = true;
			}
		}
		$score   = $total > 0 ? round( ( $earned / $total ) * 100, 2 ) : 0;
		$passed  = ! $pending && $score >= SV_Quiz::pass_percent( (int) $attempt->quiz_id );
		$status  = $pending ? 'pending_review' : 'graded';
		$was_passed = (int) $attempt->passed === 1;
		$was_status = (string) $attempt->status;

		$wpdb->update( SV_DB::table( 'quiz_attempts' ), array(
			'score_percent' => $score,
			'passed'        => $passed ? 1 : 0,
			'status'        => $status,
			'answers'       => wp_json_encode( array_values( $rows ) ),
		), array( 'id' => (int) $attempt->id ), array( '%f', '%d', '%s', '%s' ), array( '%d' ) );

		if ( $passed ) {
			SV_Progress::mark_complete( (int) $attempt->user_id, (int) $attempt->quiz_id );
		} elseif ( $was_passed ) {
			$table = SV_DB::table( 'quiz_attempts' );
			$other = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_id = %d AND quiz_id = %d AND passed = 1 AND id != %d LIMIT 1", (int) $attempt->user_id, (int) $attempt->quiz_id, (int) $attempt->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $other && class_exists( 'SV_P2B_Core' ) ) {
				SV_P2B_Core::uncomplete_item( (int) $attempt->user_id, (int) $attempt->quiz_id );
			}
		}
		// Notify once the attempt becomes fully graded (or flips result).
		if ( $status === 'graded' && ( $was_status !== 'graded' || $was_passed !== $passed ) ) {
			do_action( 'sv_p2_attempt_graded', (int) $attempt->id, $grader_id, $passed );
		}
		return array(
			'earned'        => $earned,
			'total'         => $total,
			'score_percent' => $score,
			'passed'        => $passed,
			'status'        => $status,
			'result'        => $pending ? 'pending' : ( $passed ? 'pass' : 'fail' ),
		);
	}

	public static function ajax_attempt_mark() {
		$uid = SV_Replica_Core::check_ajax( self::CAP_COURSES );
		$attempt_id  = absint( self::post_param( 'attempt_id', '0' ) );
		$question_id = self::post_param( 'question_id' );
		$correct     = self::post_param( 'correct' ) === '1';

		global $wpdb;
		$table   = SV_DB::table( 'quiz_attempts' );
		$attempt = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $attempt_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $attempt ) {
			SV_Replica_Core::json_err( __( 'Attempt not found.', 'skillzversity-lms' ), 404 );
		}
		if ( ! SV_Replica_Core::can_manage_course( (int) $attempt->course_id ) ) {
			SV_Replica_Core::json_err( __( 'You cannot grade this attempt.', 'skillzversity-lms' ), 403 );
		}
		$rows  = self::attempt_rows( $attempt );
		$found = false;
		foreach ( $rows as $i => $row ) {
			if ( (string) $row['id'] === (string) $question_id ) {
				$points = max( 1, (float) ( $row['points'] ?? 1 ) );
				$rows[ $i ]['correct'] = $correct;
				$rows[ $i ]['earned']  = $correct ? $points : 0;
				unset( $rows[ $i ]['pending'] );
				$found = true;
				break;
			}
		}
		if ( ! $found ) {
			SV_Replica_Core::json_err( __( 'Question not found in this attempt.', 'skillzversity-lms' ), 404 );
		}
		$summary = self::recompute_attempt( $attempt, $rows, $uid );
		$summary['question_id'] = $question_id;
		$summary['correct']     = $correct;
		SV_Replica_Core::json_ok( $summary, __( 'Answer updated and score recomputed.', 'skillzversity-lms' ) );
	}

	public static function ajax_attempt_feedback() {
		SV_Replica_Core::check_ajax( self::CAP_COURSES );
		$attempt_id = absint( self::post_param( 'attempt_id', '0' ) );
		$feedback   = isset( $_POST['feedback'] ) ? sanitize_textarea_field( wp_unslash( $_POST['feedback'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		global $wpdb;
		$table   = SV_DB::table( 'quiz_attempts' );
		$attempt = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $attempt_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $attempt ) {
			SV_Replica_Core::json_err( __( 'Attempt not found.', 'skillzversity-lms' ), 404 );
		}
		if ( ! SV_Replica_Core::can_manage_course( (int) $attempt->course_id ) ) {
			SV_Replica_Core::json_err( __( 'You cannot review this attempt.', 'skillzversity-lms' ), 403 );
		}
		$wpdb->update( $table, array( 'feedback' => $feedback ), array( 'id' => $attempt_id ), array( '%s' ), array( '%d' ) );
		if ( $feedback !== '' && class_exists( 'SV_Notifications_Center' ) ) {
			// 'quiz_graded' is the notifications-matrix event for quiz
			// results; a bespoke event would be silently dropped.
			SV_Notifications_Center::notify(
				(int) $attempt->user_id,
				'quiz_graded',
				sprintf( __( 'Instructor feedback on %s', 'skillzversity-lms' ), get_the_title( (int) $attempt->quiz_id ) ),
				$feedback,
				SV_LMS::quiz_url( (int) $attempt->quiz_id )
			);
		}
		SV_Replica_Core::json_ok( array(), __( 'Feedback saved. The student has been notified.', 'skillzversity-lms' ) );
	}

	public static function delete_attempt( $id ) {
		global $wpdb;
		$table   = SV_DB::table( 'quiz_attempts' );
		$attempt = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $attempt || ! SV_Replica_Core::can_manage_course( (int) $attempt->course_id ) ) {
			return false;
		}
		$result = SV_P2_Quiz_Attempts::reset_attempt( get_current_user_id(), (int) $id );
		return ! is_wp_error( $result );
	}

	// =====================================================================
	// 11. Q&A
	// =====================================================================

	private static function qa_enabled() {
		return (bool) SV_Replica_Core::settings_get( 'enable_qa', 1 );
	}

	public static function page_qa() {
		self::guard( self::CAP_COURSES );
		$thread_id = absint( self::get_param( 'thread_id', '0' ) );
		if ( $thread_id ) {
			self::qa_thread( $thread_id );
			return;
		}
		global $wpdb;
		$table   = SV_DB::table( 'qa' );
		$search  = self::get_param( 'search' );
		$course  = absint( self::get_param( 'course_id', '0' ) );
		$status  = self::get_param( 'status' );
		$from    = self::get_param( 'date_from' );
		$to      = self::get_param( 'date_to' );
		$paged   = max( 1, absint( self::get_param( 'paged', '1' ) ) );
		$orderby = self::get_param( 'orderby', 'date' );
		$order   = self::get_param( 'order' ) === 'asc' ? 'asc' : 'desc';

		$where  = array( 'q.parent_id = 0' . self::scope_sql( 'q.course_id' ) );
		$params = array();
		if ( $course ) {
			$where[]  = 'q.course_id = %d';
			$params[] = $course;
		}
		if ( $status === 'read' ) {
			$where[] = 'q.is_read = 1';
		} elseif ( $status === 'unread' ) {
			$where[] = 'q.is_read = 0';
		} elseif ( $status === 'important' ) {
			$where[] = 'q.is_important = 1';
		} elseif ( $status === 'archived' ) {
			$where[] = 'q.is_archived = 1';
		}
		if ( $from !== '' ) {
			$where[]  = 'q.created_at >= %s';
			$params[] = $from . ' 00:00:00';
		}
		if ( $to !== '' ) {
			$where[]  = 'q.created_at <= %s';
			$params[] = $to . ' 23:59:59';
		}
		$join = '';
		if ( $search !== '' ) {
			$join     = " LEFT JOIN {$wpdb->users} u ON u.ID = q.user_id";
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(q.body LIKE %s OR u.display_name LIKE %s OR u.user_email LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		$order_map = array( 'date' => 'q.created_at' );
		$order_sql = ( $order_map[ $orderby ] ?? 'q.created_at' ) . ' ' . strtoupper( $order );
		$where_sql = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} q{$join} WHERE {$where_sql}", $params ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT q.* FROM {$table} q{$join} WHERE {$where_sql} ORDER BY q.is_important DESC, {$order_sql} LIMIT %d OFFSET %d",
			array_merge( $params, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) )
		) );
		// phpcs:enable
		$reply_counts = array();
		if ( $rows ) {
			$ids = implode( ',', array_map( 'intval', wp_list_pluck( $rows, 'id' ) ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $wpdb->get_results( "SELECT parent_id, COUNT(*) AS c FROM {$table} WHERE parent_id IN ({$ids}) GROUP BY parent_id" ) as $rc ) {
				$reply_counts[ (int) $rc->parent_id ] = (int) $rc->c;
			}
		}
		$users  = self::users_for( wp_list_pluck( $rows, 'user_id' ) );
		$titles = self::titles_for( array_merge( wp_list_pluck( $rows, 'lesson_id' ), wp_list_pluck( $rows, 'course_id' ) ) );

		SV_Replica_Core::page_open( __( 'Q&A', 'skillzversity-lms' ) );
		self::notice();
		if ( ! self::qa_enabled() ) {
			echo '<div class="sv-rp__notice sv-rp__notice--info">' . esc_html__( 'Q&A is turned off in Settings (Advanced → Enable Q&A). Existing questions stay visible below, but replies are disabled.', 'skillzversity-lms' ) . '</div>';
		}
		ob_start();
		SV_Replica_Core::counted_select( 'status', $status, array(
			''          => array( __( 'All', 'skillzversity-lms' ), null ),
			'read'      => array( __( 'Read', 'skillzversity-lms' ), null ),
			'unread'    => array( __( 'Unread', 'skillzversity-lms' ), null ),
			'important' => array( __( 'Important', 'skillzversity-lms' ), null ),
			'archived'  => array( __( 'Archived', 'skillzversity-lms' ), null ),
		), __( 'Status', 'skillzversity-lms' ) );
		$status_html = ob_get_clean();

		self::list_form_open( 'sv-qa' );
		SV_Replica_Core::toolbar( array(
			'bulk'               => array(
				'delete'    => __( 'Delete Permanently', 'skillzversity-lms' ),
				'mark_read' => __( 'Mark as Read', 'skillzversity-lms' ),
				'archive'   => __( 'Archive', 'skillzversity-lms' ),
			),
			'search'             => $search,
			'search_placeholder' => __( 'Search questions or students…', 'skillzversity-lms' ),
			'filters_html'       => self::filters_html( $course, $from, $to, $status_html ),
			'has_filters'        => $course || $status !== '' || $from !== '' || $to !== '',
		) );

		if ( empty( $rows ) ) {
			SV_Replica_Core::empty_state( $search !== '' ? __( 'No Questions Found. Try using different keywords.', 'skillzversity-lms' ) : __( 'No Data Found.', 'skillzversity-lms' ) );
		} else {
			SV_Replica_Core::table_open( array(
				'question' => array( __( 'Question', 'skillzversity-lms' ), false ),
				'student'  => array( __( 'Student', 'skillzversity-lms' ), false ),
				'date'     => array( __( 'Date', 'skillzversity-lms' ), true ),
				'replies'  => array( __( 'Replies', 'skillzversity-lms' ), false ),
				'state'    => array( __( 'State', 'skillzversity-lms' ), false ),
				'actions'  => array( __( 'Actions', 'skillzversity-lms' ), false ),
			), $orderby, $order );
			foreach ( $rows as $row ) {
				$id = (int) $row->id;
				echo '<tr' . ( ! $row->is_read ? ' class="svr-qa-unread"' : '' ) . '>';
				echo '<td class="sv-rp__col-check"><input type="checkbox" name="svr_ids[]" value="' . esc_attr( $id ) . '"></td>';
				echo '<td><a class="sv-rp__link" href="' . esc_url( admin_url( 'admin.php?page=sv-qa&thread_id=' . $id ) ) . '">' . esc_html( wp_trim_words( wp_strip_all_tags( (string) $row->body ), 14 ) ) . '</a>'
					. '<span class="sv-rp__meta-line">' . esc_html( ( $titles[ (int) $row->lesson_id ] ?? get_the_title( (int) $row->lesson_id ) ) . ' · ' . ( $titles[ (int) $row->course_id ] ?? get_the_title( (int) $row->course_id ) ) ) . '</span></td>';
				echo '<td>' . self::person_cell( (int) $row->user_id, $users ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->created_at ) ) . '</td>';
				echo '<td>' . esc_html( number_format_i18n( $reply_counts[ $id ] ?? 0 ) ) . '</td>';
				echo '<td><span class="svr-qa-states">';
				if ( ! $row->is_read ) {
					echo '<span class="svr-qa-dot" title="' . esc_attr__( 'Unread', 'skillzversity-lms' ) . '"></span>' . SV_Replica_Core::badge( __( 'Unread', 'skillzversity-lms' ), 'blue' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				if ( $row->is_important ) {
					echo ' <span class="svr-qa-star" title="' . esc_attr__( 'Important', 'skillzversity-lms' ) . '">★</span>';
				}
				if ( $row->is_archived ) {
					echo ' ' . SV_Replica_Core::badge( __( 'Archived', 'skillzversity-lms' ), 'grey' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				if ( $row->resolved ) {
					echo ' ' . SV_Replica_Core::badge( __( 'Resolved', 'skillzversity-lms' ), 'green' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				echo '</span></td>';
				echo '<td><span class="svr-row-actions">'
					. '<a class="sv-rp__link" href="' . esc_url( admin_url( 'admin.php?page=sv-qa&thread_id=' . $id ) ) . '">' . esc_html__( 'View', 'skillzversity-lms' ) . '</a>'
					. '</span> ';
				SV_Replica_Core::kebab( array(
					array( $row->is_important ? __( 'Remove Important', 'skillzversity-lms' ) : __( 'Mark Important', 'skillzversity-lms' ), null, array( 'data-svr-action' => 'svr_qa_toggle', 'data-id' => (string) $id, 'data-what' => 'important', 'data-reload' => '1' ) ),
					array( $row->is_archived ? __( 'Unarchive', 'skillzversity-lms' ) : __( 'Archive', 'skillzversity-lms' ), null, array( 'data-svr-action' => 'svr_qa_toggle', 'data-id' => (string) $id, 'data-what' => 'archive', 'data-reload' => '1' ) ),
					array( $row->is_read ? __( 'Mark Unread', 'skillzversity-lms' ) : __( 'Mark Read', 'skillzversity-lms' ), null, array( 'data-svr-action' => 'svr_qa_toggle', 'data-id' => (string) $id, 'data-what' => 'read', 'data-reload' => '1' ) ),
					array( $row->resolved ? __( 'Mark Unresolved', 'skillzversity-lms' ) : __( 'Mark Resolved', 'skillzversity-lms' ), null, array( 'data-svr-action' => 'svr_qa_toggle', 'data-id' => (string) $id, 'data-what' => 'resolved', 'data-reload' => '1' ) ),
					array( __( 'Delete', 'skillzversity-lms' ), null, array( 'data-svr-action' => 'svr_qa_delete', 'data-id' => (string) $id, 'data-confirm' => __( 'Delete this question and all its replies?', 'skillzversity-lms' ), 'data-reload' => '1' ), true ),
				) );
				echo '</td></tr>';
			}
			SV_Replica_Core::table_close();
			SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
		}
		echo '</form>';
		SV_Replica_Core::page_close();
	}

	private static function qa_thread( $thread_id ) {
		global $wpdb;
		$table = SV_DB::table( 'qa' );
		$thread = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND parent_id = 0", (int) $thread_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		SV_Replica_Core::page_open( __( 'Q&A Thread', 'skillzversity-lms' ) );
		echo '<a class="sv-rp__back" href="' . esc_url( admin_url( 'admin.php?page=sv-qa' ) ) . '">← ' . esc_html__( 'Back to Q&A', 'skillzversity-lms' ) . '</a>';
		if ( ! $thread || ! SV_Replica_Core::can_manage_course( (int) $thread->course_id ) ) {
			SV_Replica_Core::empty_state( __( 'Question not found.', 'skillzversity-lms' ) );
			SV_Replica_Core::page_close();
			return;
		}
		// Opening a thread marks it read.
		if ( ! $thread->is_read ) {
			$wpdb->update( $table, array( 'is_read' => 1 ), array( 'id' => (int) $thread->id ), array( '%d' ), array( '%d' ) );
			$thread->is_read = 1;
		}
		$replies = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE parent_id = %d ORDER BY created_at ASC", (int) $thread->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$users   = self::users_for( array_merge( array( (int) $thread->user_id ), wp_list_pluck( $replies, 'user_id' ) ) );

		SV_Replica_Core::card_open();
		echo '<p class="sv-rp__muted">' . esc_html( get_the_title( (int) $thread->lesson_id ) . ' · ' . get_the_title( (int) $thread->course_id ) ) . '</p>';
		echo '<div class="svr-qa-post svr-qa-post--question">';
		echo self::person_cell( (int) $thread->user_id, $users, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<span class="sv-rp__meta-line">' . esc_html( SV_Replica_Core::date_fmt( $thread->created_at ) ) . '</span>';
		echo '<div class="svr-qa-body">' . wp_kses_post( wpautop( $thread->body ) ) . '</div>';
		echo '<p class="svr-qa-states">';
		if ( $thread->is_important ) {
			echo '<span class="svr-qa-star">★</span> ';
		}
		if ( $thread->is_archived ) {
			echo SV_Replica_Core::badge( __( 'Archived', 'skillzversity-lms' ), 'grey' ) . ' '; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		}
		echo $thread->resolved ? SV_Replica_Core::badge( __( 'Resolved', 'skillzversity-lms' ), 'green' ) : SV_Replica_Core::badge( __( 'Open', 'skillzversity-lms' ), 'amber' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '</p>';
		echo '<p><button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-action="svr_qa_toggle" data-id="' . esc_attr( (int) $thread->id ) . '" data-what="resolved" data-reload="1">' . esc_html( $thread->resolved ? __( 'Mark Unresolved', 'skillzversity-lms' ) : __( 'Mark Resolved', 'skillzversity-lms' ) ) . '</button> '
			. '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-action="svr_qa_toggle" data-id="' . esc_attr( (int) $thread->id ) . '" data-what="important" data-reload="1">' . esc_html( $thread->is_important ? __( 'Remove Important', 'skillzversity-lms' ) : __( 'Mark Important', 'skillzversity-lms' ) ) . '</button> '
			. '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-action="svr_qa_toggle" data-id="' . esc_attr( (int) $thread->id ) . '" data-what="archive" data-reload="1">' . esc_html( $thread->is_archived ? __( 'Unarchive', 'skillzversity-lms' ) : __( 'Archive', 'skillzversity-lms' ) ) . '</button></p>';
		echo '</div>';

		foreach ( $replies as $reply ) {
			$is_staff = SV_Replica_Core::can_manage_course( (int) $reply->course_id, (int) $reply->user_id );
			echo '<div class="svr-qa-post' . ( $is_staff ? ' svr-qa-post--staff' : '' ) . '">';
			echo self::person_cell( (int) $reply->user_id, $users ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			if ( $is_staff ) {
				echo ' ' . SV_Replica_Core::badge( __( 'Instructor', 'skillzversity-lms' ), 'purple' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			echo '<span class="sv-rp__meta-line">' . esc_html( SV_Replica_Core::date_fmt( $reply->created_at ) ) . '</span>';
			echo '<div class="svr-qa-body">' . wp_kses_post( wpautop( $reply->body ) ) . '</div>';
			echo '<button type="button" class="sv-rp__link svr-linkbtn svr-danger-link" data-svr-action="svr_qa_delete" data-id="' . esc_attr( (int) $reply->id ) . '" data-confirm="' . esc_attr__( 'Delete this reply?', 'skillzversity-lms' ) . '" data-reload="1">' . esc_html__( 'Delete reply', 'skillzversity-lms' ) . '</button>';
			echo '</div>';
		}
		SV_Replica_Core::card_close();

		if ( self::qa_enabled() ) {
			SV_Replica_Core::card_open( __( 'Reply', 'skillzversity-lms' ) );
			echo '<div class="sv-rp__field"><textarea id="svr-qa-reply-body" rows="4" placeholder="' . esc_attr__( 'Write your answer…', 'skillzversity-lms' ) . '"></textarea></div>';
			echo '<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-qa-reply-save" data-thread-id="' . esc_attr( (int) $thread->id ) . '">' . esc_html__( 'Post Reply', 'skillzversity-lms' ) . '</button>';
			SV_Replica_Core::card_close();
		} else {
			echo '<div class="sv-rp__notice sv-rp__notice--info">' . esc_html__( 'Q&A is turned off in Settings, so replies are disabled.', 'skillzversity-lms' ) . '</div>';
		}
		SV_Replica_Core::page_close();
	}

	private static function qa_thread_row( $id ) {
		global $wpdb;
		$table = SV_DB::table( 'qa' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return null;
		}
		$top_id = (int) $row->parent_id ? (int) $row->parent_id : (int) $row->id;
		if ( $top_id === (int) $row->id ) {
			return $row;
		}
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $top_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function ajax_qa_reply() {
		$uid = SV_Replica_Core::check_ajax( self::CAP_COURSES );
		if ( ! self::qa_enabled() ) {
			SV_Replica_Core::json_err( __( 'Q&A is turned off in Settings.', 'skillzversity-lms' ), 403 );
		}
		$thread_id = absint( self::post_param( 'thread_id', '0' ) );
		$body      = isset( $_POST['body'] ) ? sanitize_textarea_field( wp_unslash( $_POST['body'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( $body === '' ) {
			SV_Replica_Core::json_err( __( 'Write your answer first.', 'skillzversity-lms' ) );
		}
		$thread = self::qa_thread_row( $thread_id );
		if ( ! $thread ) {
			SV_Replica_Core::json_err( __( 'Question not found.', 'skillzversity-lms' ), 404 );
		}
		if ( ! SV_Replica_Core::can_manage_course( (int) $thread->course_id ) ) {
			SV_Replica_Core::json_err( __( 'You cannot answer questions for this course.', 'skillzversity-lms' ), 403 );
		}
		// Phase 2 create_post flattens replies, fires sv_p2_qa_posted
		// (→ student email per settings) and skips rate limits for staff.
		$result = SV_P2_QA::create_post( $uid, (int) $thread->lesson_id, $body, (int) $thread->id );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message(), 400 );
		}
		global $wpdb;
		$wpdb->update( SV_DB::table( 'qa' ), array( 'is_read' => 1 ), array( 'id' => (int) $thread->id ), array( '%d' ), array( '%d' ) );
		if ( class_exists( 'SV_Notifications_Center' ) && (int) $thread->user_id !== $uid ) {
			SV_Notifications_Center::notify(
				(int) $thread->user_id,
				'qa_answered',
				sprintf( __( 'Your question in %s was answered', 'skillzversity-lms' ), get_the_title( (int) $thread->course_id ) ),
				wp_trim_words( $body, 20 ),
				SV_LMS::learn_url( (int) $thread->course_id )
			);
		}
		SV_Replica_Core::json_ok( array( 'id' => (int) ( $result['id'] ?? 0 ), 'reload' => true ), __( 'Reply posted. The student has been notified.', 'skillzversity-lms' ) );
	}

	public static function ajax_qa_toggle() {
		SV_Replica_Core::check_ajax( self::CAP_COURSES );
		$id   = absint( self::post_param( 'id', '0' ) );
		$what = self::post_param( 'what' );
		$thread = self::qa_thread_row( $id );
		if ( ! $thread ) {
			SV_Replica_Core::json_err( __( 'Question not found.', 'skillzversity-lms' ), 404 );
		}
		if ( ! SV_Replica_Core::can_manage_course( (int) $thread->course_id ) ) {
			SV_Replica_Core::json_err( __( 'You cannot moderate this question.', 'skillzversity-lms' ), 403 );
		}
		global $wpdb;
		$table = SV_DB::table( 'qa' );
		$map   = array(
			'important' => 'is_important',
			'archive'   => 'is_archived',
			'read'      => 'is_read',
			'resolved'  => 'resolved',
		);
		if ( ! isset( $map[ $what ] ) ) {
			SV_Replica_Core::json_err( __( 'Unknown toggle.', 'skillzversity-lms' ) );
		}
		$column = $map[ $what ];
		$value  = empty( $thread->$column ) ? 1 : 0;
		$wpdb->update( $table, array( $column => $value, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $thread->id ), array( '%d', '%s' ), array( '%d' ) );
		SV_Replica_Core::json_ok( array( 'what' => $what, 'value' => $value ), __( 'Updated.', 'skillzversity-lms' ) );
	}

	public static function ajax_qa_delete() {
		SV_Replica_Core::check_ajax( self::CAP_COURSES );
		$id = absint( self::post_param( 'id', '0' ) );
		global $wpdb;
		$table = SV_DB::table( 'qa' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			SV_Replica_Core::json_err( __( 'Post not found.', 'skillzversity-lms' ), 404 );
		}
		if ( ! SV_Replica_Core::can_manage_course( (int) $row->course_id ) ) {
			SV_Replica_Core::json_err( __( 'You cannot delete this post.', 'skillzversity-lms' ), 403 );
		}
		if ( (int) $row->parent_id === 0 ) {
			$wpdb->delete( $table, array( 'parent_id' => $id ), array( '%d' ) );
		}
		$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
		SV_Replica_Core::json_ok( array( 'reload' => true ), __( 'Deleted.', 'skillzversity-lms' ) );
	}

	// =====================================================================
	// 12. Enrollment
	// =====================================================================

	private static function bust_enrollment_counts() {
		$visible = SV_Replica_Core::visible_course_ids();
		$scope   = $visible === null ? 'all' : implode( ',', $visible );
		delete_transient( 'svr_enr_counts_' . md5( $scope ) );
		delete_transient( 'svr_enr_counts_' . md5( 'all' ) );
	}

	/** Status counts for the counted filter (transient-cached 5 min). */
	private static function enrollment_status_counts() {
		$visible = SV_Replica_Core::visible_course_ids();
		$scope   = $visible === null ? 'all' : implode( ',', $visible );
		$key     = 'svr_enr_counts_' . md5( $scope );
		$cached  = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		$where = '1=1' . self::scope_sql( 'course_id' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT status, COUNT(*) AS c FROM {$table} WHERE {$where} GROUP BY status" );
		$counts = array( 'all' => 0, 'approved' => 0, 'pending' => 0, 'cancelled' => 0 );
		foreach ( (array) $rows as $row ) {
			$counts['all'] += (int) $row->c;
			if ( in_array( $row->status, array( 'active', 'completed' ), true ) ) {
				$counts['approved'] += (int) $row->c;
			} elseif ( $row->status === 'pending' ) {
				$counts['pending'] += (int) $row->c;
			} elseif ( $row->status === 'cancelled' ) {
				$counts['cancelled'] += (int) $row->c;
			}
		}
		set_transient( $key, $counts, 5 * MINUTE_IN_SECONDS );
		return $counts;
	}

	public static function page_enrollment() {
		self::guard( self::CAP_ENROLL );
		if ( self::get_param( 'action' ) === 'enroll' ) {
			self::enroll_wizard();
			return;
		}
		global $wpdb;
		$table   = SV_DB::table( 'enrollments' );
		$search  = self::get_param( 'search' );
		$course  = absint( self::get_param( 'course_id', '0' ) );
		$status  = self::get_param( 'status' );
		$from    = self::get_param( 'date_from' );
		$to      = self::get_param( 'date_to' );
		$paged   = max( 1, absint( self::get_param( 'paged', '1' ) ) );
		$orderby = self::get_param( 'orderby', 'date' );
		$order   = self::get_param( 'order' ) === 'asc' ? 'asc' : 'desc';

		$where  = array( '1=1' . self::scope_sql( 'e.course_id' ) );
		$params = array();
		if ( $course ) {
			$where[]  = 'e.course_id = %d';
			$params[] = $course;
		}
		if ( $status === 'approved' ) {
			$where[] = "e.status IN ('active','completed')";
		} elseif ( $status === 'pending' ) {
			$where[] = "e.status = 'pending'";
		} elseif ( $status === 'cancelled' ) {
			$where[] = "e.status = 'cancelled'";
		}
		if ( $from !== '' ) {
			$where[]  = 'e.enrolled_at >= %s';
			$params[] = $from . ' 00:00:00';
		}
		if ( $to !== '' ) {
			$where[]  = 'e.enrolled_at <= %s';
			$params[] = $to . ' 23:59:59';
		}
		$join = '';
		if ( $search !== '' ) {
			$join     = " LEFT JOIN {$wpdb->users} u ON u.ID = e.user_id LEFT JOIN {$wpdb->posts} p ON p.ID = e.course_id";
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(u.display_name LIKE %s OR u.user_email LIKE %s OR p.post_title LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		$order_map = array( 'date' => 'e.enrolled_at' );
		$order_sql = ( $order_map[ $orderby ] ?? 'e.enrolled_at' ) . ' ' . strtoupper( $order );
		$where_sql = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} e{$join} WHERE {$where_sql}", $params ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.* FROM {$table} e{$join} WHERE {$where_sql} ORDER BY {$order_sql} LIMIT %d OFFSET %d",
			array_merge( $params, array( self::PER_PAGE, ( $paged - 1 ) * self::PER_PAGE ) )
		) );
		// phpcs:enable
		$users  = self::users_for( wp_list_pluck( $rows, 'user_id' ) );
		$titles = self::titles_for( wp_list_pluck( $rows, 'course_id' ) );
		$counts = self::enrollment_status_counts();

		$actions = '<a class="sv-rp__btn sv-rp__btn--primary" href="' . esc_url( admin_url( 'admin.php?page=sv-enrollment&action=enroll' ) ) . '">' . esc_html__( 'Enroll Students', 'skillzversity-lms' ) . '</a>';
		SV_Replica_Core::page_open( __( 'Enrollment', 'skillzversity-lms' ), $actions );
		self::notice();
		ob_start();
		SV_Replica_Core::counted_select( 'status', $status, array(
			''          => array( __( 'All', 'skillzversity-lms' ), $counts['all'] ),
			'approved'  => array( __( 'Approved', 'skillzversity-lms' ), $counts['approved'] ),
			'pending'   => array( __( 'Pending', 'skillzversity-lms' ), $counts['pending'] ),
			'cancelled' => array( __( 'Cancelled', 'skillzversity-lms' ), $counts['cancelled'] ),
		), __( 'Status', 'skillzversity-lms' ) );
		$status_html = ob_get_clean();

		self::list_form_open( 'sv-enrollment' );
		SV_Replica_Core::toolbar( array(
			'bulk'               => array(
				'approve' => __( 'Approve', 'skillzversity-lms' ),
				'cancel'  => __( 'Cancel', 'skillzversity-lms' ),
			),
			'search'             => $search,
			'search_placeholder' => __( 'Search student or course…', 'skillzversity-lms' ),
			'filters_html'       => self::filters_html( $course, $from, $to, $status_html ),
			'has_filters'        => $course || $status !== '' || $from !== '' || $to !== '',
		) );

		if ( empty( $rows ) ) {
			SV_Replica_Core::empty_state( $search !== '' ? __( 'No Enrollments Found. Try using different keywords.', 'skillzversity-lms' ) : __( 'No Data Found.', 'skillzversity-lms' ) );
		} else {
			SV_Replica_Core::table_open( array(
				'student' => array( __( 'Student', 'skillzversity-lms' ), false ),
				'course'  => array( __( 'Course', 'skillzversity-lms' ), false ),
				'date'    => array( __( 'Enroll Date', 'skillzversity-lms' ), true ),
				'status'  => array( __( 'Status', 'skillzversity-lms' ), false ),
				'actions' => array( __( 'Actions', 'skillzversity-lms' ), false ),
			), $orderby, $order );
			foreach ( $rows as $row ) {
				$id = (int) $row->id;
				echo '<tr>';
				echo '<td class="sv-rp__col-check"><input type="checkbox" name="svr_ids[]" value="' . esc_attr( $id ) . '"></td>';
				echo '<td>' . self::person_cell( (int) $row->user_id, $users, true ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo '<td>' . esc_html( $titles[ (int) $row->course_id ] ?? get_the_title( (int) $row->course_id ) ) . '</td>';
				echo '<td>' . esc_html( SV_Replica_Core::date_fmt( $row->enrolled_at ) ) . '</td>';
				echo '<td>';
				if ( $row->status === 'completed' ) {
					echo SV_Replica_Core::badge( __( 'Approved', 'skillzversity-lms' ), 'green' ) . ' ' . SV_Replica_Core::badge( __( 'Completed', 'skillzversity-lms' ), 'blue' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				} elseif ( $row->status === 'active' ) {
					echo SV_Replica_Core::badge( __( 'Approved', 'skillzversity-lms' ), 'green' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				} else {
					echo SV_Replica_Core::status_badge( $row->status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				if ( ! empty( $row->expires_at ) && strtotime( $row->expires_at ) <= strtotime( current_time( 'mysql' ) ) && $row->status === 'active' ) {
					echo ' ' . SV_Replica_Core::badge( __( 'Expired', 'skillzversity-lms' ), 'red' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				}
				if ( ! empty( $row->payment_status ) ) {
					echo '<span class="sv-rp__meta-line">' . esc_html( ucfirst( $row->payment_status ) ) . ( ! empty( $row->source ) ? ' · ' . esc_html( $row->source ) : '' ) . '</span>';
				}
				echo '</td>';
				echo '<td><span class="svr-row-actions">';
				if ( in_array( $row->status, array( 'pending', 'cancelled' ), true ) ) {
					echo '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-action="svr_enrollment_status" data-id="' . esc_attr( $id ) . '" data-status="active" data-reload="1" title="' . esc_attr__( 'Approve enrollment', 'skillzversity-lms' ) . '"><span class="dashicons dashicons-yes"></span>' . esc_html__( 'Approve', 'skillzversity-lms' ) . '</button>';
				}
				if ( in_array( $row->status, array( 'active', 'pending' ), true ) ) {
					echo '<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-action="svr_enrollment_status" data-id="' . esc_attr( $id ) . '" data-status="cancelled" data-confirm="' . esc_attr__( 'Cancel this enrollment? The student will lose access to the course.', 'skillzversity-lms' ) . '" data-reload="1" title="' . esc_attr__( 'Cancel enrollment', 'skillzversity-lms' ) . '"><span class="dashicons dashicons-no-alt"></span>' . esc_html__( 'Cancel', 'skillzversity-lms' ) . '</button>';
				}
				echo '</span> ';
				SV_Replica_Core::kebab( array(
					array( __( 'View student', 'skillzversity-lms' ), admin_url( 'admin.php?page=sv-reports&tab=students&student_id=' . (int) $row->user_id ) ),
					array( __( 'Unenroll', 'skillzversity-lms' ), null, array( 'data-svr-action' => 'svr_enrollment_delete', 'data-id' => (string) $id, 'data-confirm' => __( 'Unenroll this student? The enrollment record will be deleted (progress is kept).', 'skillzversity-lms' ), 'data-reload' => '1' ), true ),
				) );
				echo '</td></tr>';
			}
			SV_Replica_Core::table_close();
			SV_Replica_Core::pagination( $total, self::PER_PAGE, $paged );
		}
		echo '</form>';
		SV_Replica_Core::page_close();
	}

	public static function ajax_enrollment_status() {
		SV_Replica_Core::check_ajax( self::CAP_ENROLL );
		$id     = absint( self::post_param( 'id', '0' ) );
		$status = self::post_param( 'status' );
		if ( ! in_array( $status, array( 'active', 'pending', 'cancelled' ), true ) ) {
			SV_Replica_Core::json_err( __( 'Invalid status.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			SV_Replica_Core::json_err( __( 'Enrollment not found.', 'skillzversity-lms' ), 404 );
		}
		if ( ! SV_Replica_Core::can_manage_course( (int) $row->course_id ) ) {
			SV_Replica_Core::json_err( __( 'You cannot manage enrollments for this course.', 'skillzversity-lms' ), 403 );
		}
		$result = SV_Enrollment::set_status( (int) $row->user_id, (int) $row->course_id, $status );
		if ( is_wp_error( $result ) ) {
			SV_Replica_Core::json_err( $result->get_error_message(), 400 );
		}
		self::bust_enrollment_counts();
		$messages = array(
			'active'    => __( 'Enrollment approved. The student now has access.', 'skillzversity-lms' ),
			'pending'   => __( 'Enrollment set to pending.', 'skillzversity-lms' ),
			'cancelled' => __( 'Enrollment cancelled. Course access has been revoked.', 'skillzversity-lms' ),
		);
		SV_Replica_Core::json_ok( array( 'status' => $status ), $messages[ $status ] );
	}

	public static function ajax_enrollment_delete() {
		SV_Replica_Core::check_ajax( self::CAP_ENROLL );
		$id = absint( self::post_param( 'id', '0' ) );
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			SV_Replica_Core::json_err( __( 'Enrollment not found.', 'skillzversity-lms' ), 404 );
		}
		if ( ! SV_Replica_Core::can_manage_course( (int) $row->course_id ) ) {
			SV_Replica_Core::json_err( __( 'You cannot manage enrollments for this course.', 'skillzversity-lms' ), 403 );
		}
		SV_Enrollment::unenroll( (int) $row->user_id, (int) $row->course_id );
		self::bust_enrollment_counts();
		SV_Replica_Core::json_ok( array(), __( 'Student unenrolled.', 'skillzversity-lms' ) );
	}

	// ---------------------------------------------------------------------
	// Manual enrol wizard
	// ---------------------------------------------------------------------

	private static function enroll_wizard() {
		SV_Replica_Core::page_open( __( 'Enroll Students', 'skillzversity-lms' ) );
		echo '<a class="sv-rp__back" href="' . esc_url( admin_url( 'admin.php?page=sv-enrollment' ) ) . '">← ' . esc_html__( 'Back to Enrollment', 'skillzversity-lms' ) . '</a>';
		?>
		<div class="svr-enroll-wizard" id="svr-enroll-wizard">
			<div class="sv-rp__card" id="svr-enroll-step1">
				<p class="svr-enroll-step1-text"><?php esc_html_e( 'Select a course or a membership plan to enroll students', 'skillzversity-lms' ); ?></p>
				<button type="button" class="sv-rp__btn sv-rp__btn--primary" data-svr-open-modal="svr-course-picker"><?php esc_html_e( 'Select Course', 'skillzversity-lms' ); ?></button>
			</div>

			<div class="sv-rp__grid" id="svr-enroll-step2" hidden>
				<div>
					<?php SV_Replica_Core::card_open( __( 'Selected Course', 'skillzversity-lms' ) ); ?>
					<dl id="svr-enroll-summary"></dl>
					<div class="sv-rp__field">
						<label for="svr-enroll-payment"><?php esc_html_e( 'Payment Status', 'skillzversity-lms' ); ?></label>
						<select id="svr-enroll-payment">
							<option value="paid"><?php esc_html_e( 'Paid', 'skillzversity-lms' ); ?></option>
							<option value="unpaid"><?php esc_html_e( 'Unpaid', 'skillzversity-lms' ); ?></option>
						</select>
						<span class="sv-rp__hint"><?php esc_html_e( 'Paid enrollments are approved immediately. Unpaid enrollments stay Pending until approved.', 'skillzversity-lms' ); ?></span>
					</div>
					<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" data-svr-open-modal="svr-course-picker"><?php esc_html_e( 'Change Course', 'skillzversity-lms' ); ?></button>
					<?php SV_Replica_Core::card_close(); ?>
				</div>
				<div>
					<?php SV_Replica_Core::card_open( __( 'Students', 'skillzversity-lms' ) ); ?>
					<p>
						<button type="button" class="sv-rp__btn sv-rp__btn--primary" data-svr-open-modal="svr-student-picker"><?php esc_html_e( 'Add Students', 'skillzversity-lms' ); ?></button>
						<label class="sv-rp__btn sv-rp__btn--outline" for="svr-enroll-csv"><?php esc_html_e( 'Upload from CSV', 'skillzversity-lms' ); ?></label>
						<input type="file" id="svr-enroll-csv" accept=".csv,.txt" hidden>
					</p>
					<p class="sv-rp__hint"><?php esc_html_e( 'CSV columns: email, name (header row optional). Unknown emails get a new account with a set-password email.', 'skillzversity-lms' ); ?></p>
					<div id="svr-enroll-selected"></div>
					<?php SV_Replica_Core::card_close(); ?>
				</div>
			</div>

			<div class="svr-enroll-footer">
				<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-enroll-now" disabled><?php esc_html_e( 'Enroll Now', 'skillzversity-lms' ); ?></button>
			</div>
			<div id="svr-enroll-report"></div>
		</div>

		<div class="sv-rp__modal-backdrop" id="svr-course-picker" hidden>
			<div class="sv-rp__modal sv-rp__modal--lg" role="dialog" aria-modal="true" aria-labelledby="svr-course-picker-title">
				<h3 id="svr-course-picker-title"><?php esc_html_e( 'Select Course', 'skillzversity-lms' ); ?></h3>
				<div class="sv-rp__field"><input type="search" id="svr-course-search" placeholder="<?php esc_attr_e( 'Search courses, bundles, plans…', 'skillzversity-lms' ); ?>"></div>
				<div class="sv-rp__table-wrap"><table class="sv-rp__table"><thead><tr><th><?php esc_html_e( 'Name', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Price', 'skillzversity-lms' ); ?></th><th></th></tr></thead><tbody id="svr-course-results"></tbody></table></div>
				<div class="svr-picker-pager">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-course-prev">‹</button>
					<span id="svr-course-page-info" class="sv-rp__muted"></span>
					<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-course-next">›</button>
					<span style="flex:1"></span>
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-close-modal><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>

		<div class="sv-rp__modal-backdrop" id="svr-student-picker" hidden>
			<div class="sv-rp__modal sv-rp__modal--lg" role="dialog" aria-modal="true" aria-labelledby="svr-student-picker-title">
				<h3 id="svr-student-picker-title"><?php esc_html_e( 'Add Students', 'skillzversity-lms' ); ?></h3>
				<div class="sv-rp__field"><input type="search" id="svr-student-search" placeholder="<?php esc_attr_e( 'Search name or email…', 'skillzversity-lms' ); ?>"></div>
				<label class="sv-rp__check"><input type="checkbox" id="svr-student-select-all"> <?php esc_html_e( 'Select all on this page', 'skillzversity-lms' ); ?></label>
				<div class="sv-rp__table-wrap"><table class="sv-rp__table"><thead><tr><th></th><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th></tr></thead><tbody id="svr-student-results"></tbody></table></div>
				<div class="svr-picker-pager">
					<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-student-prev">‹</button>
					<span id="svr-student-page-info" class="sv-rp__muted"></span>
					<button type="button" class="sv-rp__btn sv-rp__btn--outline sv-rp__btn--sm" id="svr-student-next">›</button>
					<span style="flex:1"></span>
					<button type="button" class="sv-rp__btn sv-rp__btn--outline" data-svr-close-modal><?php esc_html_e( 'Cancel', 'skillzversity-lms' ); ?></button>
					<button type="button" class="sv-rp__btn sv-rp__btn--primary" id="svr-student-add"><?php esc_html_e( 'Add', 'skillzversity-lms' ); ?></button>
				</div>
			</div>
		</div>
		<?php
		SV_Replica_Core::page_close();
	}

	/**
	 * Price parts for a course/bundle/plan target: clean plain text
	 * (current + regular-when-on-sale). Built from numeric prices —
	 * never from get_price_html(), whose stripped markup leaves raw
	 * entities (&#36;, screen-reader text) in plain-text contexts.
	 */
	private static function target_price_parts( $type, $id ) {
		$free = array( 'current' => __( 'Free', 'skillzversity-lms' ), 'regular' => '' );
		if ( $type === 'bundle' ) {
			$price = (float) get_post_meta( $id, '_sv_bundle_price', true );
			$price = function_exists( 'sv_mc_convert_base' ) ? sv_mc_convert_base( $price ) : $price;
			return $price > 0 ? array( 'current' => SV_Replica_Core::money( $price ), 'regular' => '' ) : $free;
		}
		if ( $type === 'plan' ) {
			$price = class_exists( 'SV_P2_Subscriptions' ) ? SV_P2_Subscriptions::plan_price( $id ) : 0;
			$price = function_exists( 'sv_mc_convert_base' ) ? sv_mc_convert_base( $price ) : $price;
			return $price > 0 ? array( 'current' => SV_Replica_Core::money( $price ), 'regular' => '' ) : $free;
		}
		if ( SV_Enrollment::price_type( $id ) !== 'paid' ) {
			return $free;
		}
		$product_id = SV_Enrollment::product_id( $id );
		if ( $product_id && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$price = (float) $product->get_price();
				if ( $price > 0 ) {
					$regular = (float) $product->get_regular_price();
					return array(
						'current' => SV_Replica_Core::money( $price ),
						'regular' => $regular > $price ? SV_Replica_Core::money( $regular ) : '',
					);
				}
				return $free;
			}
		}
		return array( 'current' => __( 'Paid', 'skillzversity-lms' ), 'regular' => '' );
	}

	/** Price display for a course/bundle/plan target (current price text). */
	private static function target_price( $type, $id ) {
		$parts = self::target_price_parts( $type, $id );
		return $parts['current'];
	}

	private static function target_summary( $type, $id ) {
		$post = get_post( $id );
		$price_parts = self::target_price_parts( $type, $id );
		$summary = array(
			'type'     => $type,
			'id'       => (int) $id,
			'title'    => $post ? $post->post_title : '',
			'date'     => $post ? SV_Replica_Core::date_fmt( $post->post_date ) : '',
			'price'    => $price_parts['current'],
			'price_regular' => $price_parts['regular'],
			'duration' => '—',
			'students' => 0,
		);
		if ( $type === 'course' ) {
			$duration = (string) get_post_meta( $id, '_sv_duration', true );
			$summary['duration'] = $duration !== '' ? $duration : sprintf( __( '%d lessons', 'skillzversity-lms' ), SV_CPT::course_item_count( $id ) );
			$summary['students'] = SV_Enrollment::student_count( $id );
		} elseif ( $type === 'bundle' ) {
			$courses = class_exists( 'SV_P2_Commerce' ) ? SV_P2_Commerce::bundle_courses( $id ) : array();
			$summary['duration'] = sprintf( __( '%d courses', 'skillzversity-lms' ), count( $courses ) );
			$summary['students'] = 0;
			foreach ( $courses as $cid ) {
				$summary['students'] = max( $summary['students'], SV_Enrollment::student_count( $cid ) );
			}
		} elseif ( $type === 'plan' && class_exists( 'SV_P2_Subscriptions' ) ) {
			$summary['duration'] = sprintf( __( '%d days', 'skillzversity-lms' ), SV_P2_Subscriptions::plan_duration( $id ) );
			global $wpdb;
			$table = SV_DB::table( 'subscriptions' );
			$summary['students'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE plan_id = %d AND status = 'active'", (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $summary;
	}

	public static function ajax_enroll_courses_search() {
		SV_Replica_Core::check_ajax( self::CAP_ENROLL );
		$search = self::post_param( 'search' );
		$paged  = max( 1, absint( self::post_param( 'paged', '1' ) ) );
		$per    = 10;
		$visible = SV_Replica_Core::visible_course_ids();
		$is_admin = $visible === null;

		$items = array();
		$course_args = array(
			'post_type'      => 'sv_course',
			'post_status'    => array( 'publish', 'draft', 'private', 'pending' ),
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		);
		if ( $visible !== null ) {
			$course_args['post__in'] = $visible ? $visible : array( 0 );
		}
		if ( $search !== '' ) {
			$course_args['s'] = $search;
		}
		foreach ( get_posts( $course_args ) as $course ) {
			$items[] = array( 'type' => 'course', 'id' => (int) $course->ID, 'title' => $course->post_title, 'badge' => '' );
		}
		// Bundles + plans: administrators only (instructors enrol into
		// their own courses; bundle/plan membership is site-wide).
		if ( $is_admin ) {
			$bundle_args = array( 'post_type' => 'sv_bundle', 'post_status' => array( 'publish', 'draft', 'private' ), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC', 'no_found_rows' => true );
			if ( $search !== '' ) {
				$bundle_args['s'] = $search;
			}
			foreach ( get_posts( $bundle_args ) as $bundle ) {
				$courses = class_exists( 'SV_P2_Commerce' ) ? SV_P2_Commerce::bundle_courses( $bundle->ID ) : array();
				$items[] = array( 'type' => 'bundle', 'id' => (int) $bundle->ID, 'title' => $bundle->post_title, 'badge' => sprintf( __( 'Bundle · %d Courses', 'skillzversity-lms' ), count( $courses ) ) );
			}
			$plan_args = array( 'post_type' => 'sv_plan', 'post_status' => array( 'publish', 'draft', 'private' ), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC', 'no_found_rows' => true );
			if ( $search !== '' ) {
				$plan_args['s'] = $search;
			}
			foreach ( get_posts( $plan_args ) as $plan ) {
				$items[] = array( 'type' => 'plan', 'id' => (int) $plan->ID, 'title' => $plan->post_title, 'badge' => __( 'Membership Plan', 'skillzversity-lms' ) );
			}
		}
		usort( $items, function ( $a, $b ) { return strcasecmp( $a['title'], $b['title'] ); } );
		$total = count( $items );
		$pages = max( 1, (int) ceil( $total / $per ) );
		$paged = min( $paged, $pages );
		$slice = array_slice( $items, ( $paged - 1 ) * $per, $per );
		foreach ( $slice as $i => $item ) {
			$parts = self::target_price_parts( $item['type'], $item['id'] );
			$slice[ $i ]['price']         = $parts['current'];
			$slice[ $i ]['price_regular'] = $parts['regular'];
			$slice[ $i ]['summary']       = self::target_summary( $item['type'], $item['id'] );
		}
		SV_Replica_Core::json_ok( array( 'items' => array_values( $slice ), 'total' => $total, 'paged' => $paged, 'pages' => $pages ) );
	}

	public static function ajax_enroll_students_search() {
		SV_Replica_Core::check_ajax( self::CAP_ENROLL );
		$search = self::post_param( 'search' );
		$paged  = max( 1, absint( self::post_param( 'paged', '1' ) ) );
		$per    = 10;
		global $wpdb;
		$cap_key = $wpdb->prefix . 'capabilities';
		$where   = array( "NOT EXISTS (SELECT 1 FROM {$wpdb->usermeta} uma WHERE uma.user_id = u.ID AND uma.meta_key = %s AND uma.meta_value LIKE %s)" );
		$params  = array( $cap_key, '%"administrator"%' );
		if ( $search !== '' ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(u.display_name LIKE %s OR u.user_email LIKE %s OR u.user_login LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		$where_sql = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} u WHERE {$where_sql}", $params ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT u.ID, u.display_name, u.user_email FROM {$wpdb->users} u WHERE {$where_sql} ORDER BY u.display_name ASC LIMIT %d OFFSET %d",
			array_merge( $params, array( $per, ( $paged - 1 ) * $per ) )
		) );
		// phpcs:enable
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'id'     => (int) $row->ID,
				'name'   => $row->display_name,
				'email'  => $row->user_email,
				'avatar' => SV_Replica_Core::avatar( (int) $row->ID, 30 ),
			);
		}
		SV_Replica_Core::json_ok( array( 'items' => $items, 'total' => $total, 'paged' => $paged, 'pages' => max( 1, (int) ceil( $total / $per ) ) ) );
	}

	public static function ajax_enroll_csv_parse() {
		SV_Replica_Core::check_ajax( self::CAP_ENROLL );
		$csv = isset( $_POST['csv'] ) ? (string) wp_unslash( $_POST['csv'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( trim( $csv ) === '' ) {
			SV_Replica_Core::json_err( __( 'The CSV file is empty.', 'skillzversity-lms' ) );
		}
		$students = array();
		$seen     = array();
		$lines    = preg_split( '/\r\n|\r|\n/', $csv );
		foreach ( (array) $lines as $i => $line ) {
			if ( trim( $line ) === '' ) {
				continue;
			}
			$cells = str_getcsv( $line );
			$email = '';
			$name  = '';
			foreach ( $cells as $cell ) {
				$cell = trim( (string) $cell );
				if ( $email === '' && is_email( $cell ) ) {
					$email = sanitize_email( $cell );
				} elseif ( $name === '' && $cell !== '' ) {
					$name = sanitize_text_field( $cell );
				}
			}
			if ( $i === 0 && $email === '' ) {
				continue; // Header row.
			}
			if ( $email === '' ) {
				continue;
			}
			$key = strtolower( $email );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$user = get_user_by( 'email', $email );
			$students[] = array(
				'email'   => $email,
				'name'    => $user ? $user->display_name : $name,
				'user_id' => $user ? (int) $user->ID : 0,
				'exists'  => (bool) $user,
			);
			if ( count( $students ) >= 500 ) {
				break;
			}
		}
		if ( ! $students ) {
			SV_Replica_Core::json_err( __( 'No email addresses found in that CSV.', 'skillzversity-lms' ) );
		}
		SV_Replica_Core::json_ok( array( 'students' => $students ), sprintf( __( '%d student(s) parsed from CSV.', 'skillzversity-lms' ), count( $students ) ) );
	}

	/** Create a student account for an unknown CSV email. */
	private static function create_student_account( $email, $name ) {
		$base     = sanitize_user( strtolower( strstr( $email, '@', true ) ), true );
		$username = $base !== '' ? $base : 'student';
		$suffix   = 1;
		$candidate = $username;
		while ( username_exists( $candidate ) ) {
			$suffix++;
			$candidate = $username . $suffix;
		}
		$user_id = wp_insert_user( array(
			'user_login'   => $candidate,
			'user_email'   => $email,
			'user_pass'    => wp_generate_password( 24, true, true ),
			'display_name' => $name !== '' ? $name : $candidate,
			'role'         => 'subscriber',
		) );
		if ( is_wp_error( $user_id ) ) {
			return $user_id;
		}
		// Set-password email (WordPress sends a password-reset link).
		wp_new_user_notification( $user_id, null, 'user' );
		return (int) $user_id;
	}

	/**
	 * Enrol one user into one course honouring caps/waitlist and the
	 * Paid→active / Unpaid→pending rule.
	 *
	 * @return string enrolled|already|waitlisted|blocked
	 */
	private static function enrol_one( $user_id, $course_id, $payment_status, $enrolled_by, $source = 'manual' ) {
		$existing = SV_Enrollment::get_enrollment( $user_id, $course_id );
		$want_status = $payment_status === 'paid' ? 'active' : 'pending';
		if ( $existing ) {
			$status = (string) $existing->status;
			if ( in_array( $status, array( 'active', 'completed' ), true ) ) {
				return 'already';
			}
			if ( $status === 'pending' && $want_status === 'pending' ) {
				return 'already';
			}
			// pending→paid or cancelled→re-enrol: core reactivates.
			$result = SV_Enrollment::enroll( $user_id, $course_id, $source, array(
				'status'         => $want_status,
				'payment_status' => $payment_status,
				'enrolled_by'    => $enrolled_by,
			) );
			if ( is_wp_error( $result ) ) {
				return $result->get_error_code() === 'sv_waitlisted' ? 'waitlisted' : 'blocked';
			}
			$fresh = SV_Enrollment::get_enrollment( $user_id, $course_id );
			if ( $fresh && (string) $fresh->status !== $want_status && (string) $fresh->status !== 'completed' ) {
				SV_Enrollment::set_status( $user_id, $course_id, $want_status );
			}
			return 'enrolled';
		}
		// Cap/waitlist gate: run the pre-enroll filter explicitly so the
		// bundle source (a Phase 2 cap-bypass source) still respects caps.
		$pre = apply_filters( 'sv_lms_pre_enroll', null, $user_id, $course_id, 'manual' );
		if ( $pre instanceof WP_Error ) {
			return $pre->get_error_code() === 'sv_waitlisted' ? 'waitlisted' : 'blocked';
		}
		$result = SV_Enrollment::enroll( $user_id, $course_id, $source, array(
			'status'         => $want_status,
			'payment_status' => $payment_status,
			'enrolled_by'    => $enrolled_by,
		) );
		if ( is_wp_error( $result ) ) {
			return $result->get_error_code() === 'sv_waitlisted' ? 'waitlisted' : 'blocked';
		}
		return 'enrolled';
	}

	public static function ajax_enroll_now() {
		$uid = SV_Replica_Core::check_ajax( self::CAP_ENROLL );
		$type           = self::post_param( 'target_type', 'course' );
		$target_id      = absint( self::post_param( 'target_id', '0' ) );
		$payment_status = self::post_param( 'payment_status' ) === 'unpaid' ? 'unpaid' : 'paid';
		$student_ids    = isset( $_POST['student_ids'] ) ? array_values( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['student_ids'] ) ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$csv_students   = array();
		if ( isset( $_POST['csv_students'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$decoded = json_decode( (string) wp_unslash( $_POST['csv_students'] ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( is_array( $decoded ) ) {
				$csv_students = $decoded;
			}
		}

		if ( ! in_array( $type, array( 'course', 'bundle', 'plan' ), true ) || ! $target_id ) {
			SV_Replica_Core::json_err( __( 'Select a course, bundle, or plan first.', 'skillzversity-lms' ) );
		}
		// Scope: instructors enrol into their own courses only.
		if ( $type === 'course' && ! SV_Replica_Core::can_manage_course( $target_id ) ) {
			SV_Replica_Core::json_err( __( 'You cannot enrol students into this course.', 'skillzversity-lms' ), 403 );
		}
		if ( $type !== 'course' && ! current_user_can( 'manage_options' ) ) {
			SV_Replica_Core::json_err( __( 'Only administrators can enrol into bundles and membership plans.', 'skillzversity-lms' ), 403 );
		}
		$target = get_post( $target_id );
		$expected_type = $type === 'course' ? 'sv_course' : ( $type === 'bundle' ? 'sv_bundle' : 'sv_plan' );
		if ( ! $target || $target->post_type !== $expected_type ) {
			SV_Replica_Core::json_err( __( 'The selected target was not found.', 'skillzversity-lms' ), 404 );
		}

		// Resolve CSV students, creating accounts for unknown emails.
		$created = 0;
		$skipped = array();
		foreach ( $csv_students as $entry ) {
			$email = isset( $entry['email'] ) ? sanitize_email( (string) $entry['email'] ) : '';
			$name  = isset( $entry['name'] ) ? sanitize_text_field( (string) $entry['name'] ) : '';
			if ( ! is_email( $email ) ) {
				continue;
			}
			$user = get_user_by( 'email', $email );
			if ( $user ) {
				$student_ids[] = (int) $user->ID;
				continue;
			}
			$new_id = self::create_student_account( $email, $name );
			if ( is_wp_error( $new_id ) ) {
				$skipped[] = $email;
				continue;
			}
			$created++;
			$student_ids[] = $new_id;
		}
		$student_ids = array_values( array_unique( $student_ids ) );
		if ( ! $student_ids ) {
			SV_Replica_Core::json_err( __( 'Add at least one student.', 'skillzversity-lms' ) );
		}

		$report = array( 'enrolled' => 0, 'already' => 0, 'waitlisted' => 0, 'blocked' => 0, 'created' => $created, 'skipped' => $skipped );
		foreach ( $student_ids as $student_id ) {
			if ( user_can( $student_id, 'manage_options' ) ) {
				$report['blocked']++;
				continue;
			}
			if ( $type === 'course' ) {
				$outcome = self::enrol_one( $student_id, $target_id, $payment_status, $uid, 'manual' );
				$report[ $outcome ]++;
			} elseif ( $type === 'bundle' ) {
				$courses = class_exists( 'SV_P2_Commerce' ) ? SV_P2_Commerce::bundle_courses( $target_id ) : array();
				$outcomes = array();
				foreach ( $courses as $cid ) {
					$outcomes[] = self::enrol_one( $student_id, (int) $cid, $payment_status, $uid, 'bundle' );
				}
				if ( in_array( 'enrolled', $outcomes, true ) ) {
					$report['enrolled']++;
				} elseif ( in_array( 'waitlisted', $outcomes, true ) ) {
					$report['waitlisted']++;
				} elseif ( $outcomes && array_unique( $outcomes ) === array( 'already' ) ) {
					$report['already']++;
				} else {
					$report['blocked']++;
				}
			} else { // plan
				if ( $payment_status === 'paid' && class_exists( 'SV_P2_Subscriptions' ) ) {
					$already = SV_P2_Subscriptions::active_subscription( $student_id, $target_id );
					SV_P2_Subscriptions::grant_subscription( $student_id, $target_id, 0 );
					global $wpdb;
					$enr = SV_DB::table( 'enrollments' );
					foreach ( SV_P2_Subscriptions::plan_granted_course_ids( $target_id ) as $cid ) {
						$wpdb->update( $enr, array( 'payment_status' => 'paid', 'enrolled_by' => $uid ), array( 'user_id' => $student_id, 'course_id' => (int) $cid ), array( '%s', '%d' ), array( '%d', '%d' ) );
					}
					$report[ $already ? 'already' : 'enrolled' ]++;
				} else {
					// Unpaid plan: enrol into covered courses as Pending;
					// the pass is granted when an admin approves payment.
					$outcomes = array();
					foreach ( SV_P2_Subscriptions::plan_granted_course_ids( $target_id ) as $cid ) {
						$outcomes[] = self::enrol_one( $student_id, (int) $cid, 'unpaid', $uid, 'subscription' );
					}
					if ( in_array( 'enrolled', $outcomes, true ) ) {
						$report['enrolled']++;
					} elseif ( in_array( 'waitlisted', $outcomes, true ) ) {
						$report['waitlisted']++;
					} elseif ( $outcomes && array_unique( $outcomes ) === array( 'already' ) ) {
						$report['already']++;
					} else {
						$report['blocked']++;
					}
				}
			}
		}
		self::bust_enrollment_counts();
		$message = sprintf(
			/* translators: 1: enrolled, 2: already, 3: waitlisted, 4: created accounts */
			__( 'Enrolment complete: %1$d enrolled, %2$d already enrolled, %3$d waitlisted, %4$d new account(s) created.', 'skillzversity-lms' ),
			$report['enrolled'],
			$report['already'],
			$report['waitlisted'],
			$report['created']
		);
		$report['list_url'] = admin_url( 'admin.php?page=sv-enrollment' );
		SV_Replica_Core::json_ok( $report, $message );
	}
}
