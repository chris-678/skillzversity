<?php
/**
 * Phase 2 (Workstream A) people admin: Students list + detail,
 * Enrollment admin (manual, bulk CSV/paste, unenroll, waitlist).
 *
 * Loader: require this file, then call SV_P2_Students::register().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Students {

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 11 );
		add_action( 'admin_post_sv_p2_enroll', array( __CLASS__, 'handle_enroll' ) );
		add_action( 'admin_post_sv_p2_unenroll', array( __CLASS__, 'handle_unenroll' ) );
		add_action( 'admin_post_sv_p2_bulk_enroll', array( __CLASS__, 'handle_bulk_enroll' ) );
		add_action( 'admin_post_sv_p2_reset_progress', array( __CLASS__, 'handle_reset_progress' ) );
		add_action( 'admin_post_sv_p2_waitlist_promote', array( __CLASS__, 'handle_waitlist_promote' ) );
		add_action( 'admin_post_sv_p2_waitlist_remove', array( __CLASS__, 'handle_waitlist_remove' ) );
	}

	public static function menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Students', 'skillzversity-lms' ), __( 'Students', 'skillzversity-lms' ), 'sv_manage_enrollments', 'sv-p2-students', array( __CLASS__, 'page_students' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Enrollment Manager', 'skillzversity-lms' ), __( 'Enrollment Manager', 'skillzversity-lms' ), 'sv_manage_enrollments', 'sv-p2-enrollments', array( __CLASS__, 'page_enrollments' ) );
	}

	private static function guard() {
		if ( ! current_user_can( 'sv_manage_enrollments' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
	}

	// =====================================================================
	// Students list
	// =====================================================================

	/** @return array{rows:object[], total:int} */
	public static function query_students( $search, $per_page, $offset ) {
		global $wpdb;
		$enr = SV_DB::table( 'enrollments' );
		$prog = SV_DB::table( 'progress' );
		$att = SV_DB::table( 'quiz_attempts' );
		$cert = SV_DB::table( 'certificates' );
		$where = "EXISTS (SELECT 1 FROM {$enr} e0 WHERE e0.user_id = u.ID)";
		$params = array();
		if ( $search !== '' ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$where .= ' AND (u.user_email LIKE %s OR u.display_name LIKE %s OR u.user_login LIKE %s)';
			$params = array( $like, $like, $like );
		}
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->users} u WHERE {$where}", $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = "SELECT u.ID, u.display_name, u.user_email, u.user_registered,
			(SELECT COUNT(*) FROM {$enr} e WHERE e.user_id = u.ID) AS enrolled_count,
			(SELECT COUNT(*) FROM {$cert} c WHERE c.user_id = u.ID) AS cert_count,
			GREATEST(
				COALESCE((SELECT MAX(e.enrolled_at) FROM {$enr} e WHERE e.user_id = u.ID), '0000-00-00 00:00:00'),
				COALESCE((SELECT MAX(p.completed_at) FROM {$prog} p WHERE p.user_id = u.ID), '0000-00-00 00:00:00'),
				COALESCE((SELECT MAX(a.created_at) FROM {$att} a WHERE a.user_id = u.ID), '0000-00-00 00:00:00')
			) AS last_active
			FROM {$wpdb->users} u WHERE {$where} ORDER BY last_active DESC LIMIT %d OFFSET %d";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $params, array( (int) $per_page, (int) $offset ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array( 'rows' => (array) $rows, 'total' => $total );
	}

	/** Average course_percent across a student's enrollments (bounded to listed students). */
	public static function avg_progress( $user_id ) {
		$enrollments = SV_Enrollment::my_courses( $user_id );
		if ( empty( $enrollments ) ) {
			return 0;
		}
		$sum = 0;
		foreach ( $enrollments as $e ) {
			$sum += SV_Progress::course_percent( $user_id, (int) $e->course_id );
		}
		return (int) round( $sum / count( $enrollments ) );
	}

	public static function page_students() {
		self::guard();
		$user_id = isset( $_GET['user_id'] ) ? absint( $_GET['user_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $user_id ) {
			self::student_detail( $user_id );
			return;
		}
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page = 20;
		$result = self::query_students( $search, $per_page, ( $paged - 1 ) * $per_page );
		$total_pages = max( 1, (int) ceil( $result['total'] / $per_page ) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Students', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2A_Core::notice_from_query(); ?>
			<form method="get" style="margin:12px 0;">
				<input type="hidden" name="page" value="sv-p2-students">
				<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search name or email…', 'skillzversity-lms' ); ?>" style="min-width:280px;">
				<button type="submit" class="button"><?php esc_html_e( 'Search', 'skillzversity-lms' ); ?></button>
				<span class="description"><?php echo esc_html( sprintf( __( '%s students with enrollments', 'skillzversity-lms' ), number_format_i18n( $result['total'] ) ) ); ?></span>
			</form>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Enrolled courses', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Avg progress', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Certificates', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Last active', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Actions', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $result['rows'] as $row ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $row->display_name ); ?></strong><br><?php echo esc_html( $row->user_email ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) $row->enrolled_count ) ); ?></td>
						<td><?php echo esc_html( self::avg_progress( (int) $row->ID ) ); ?>%</td>
						<td><?php echo esc_html( number_format_i18n( (int) $row->cert_count ) ); ?></td>
						<td><?php echo esc_html( SV_P2A_Core::fmt_date( $row->last_active ) ); ?></td>
						<td><a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-students&user_id=' . (int) $row->ID ) ); ?>"><?php esc_html_e( 'View record', 'skillzversity-lms' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $result['rows'] ) ) : ?><tr><td colspan="6"><?php esc_html_e( 'No students found.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
			<?php SV_P2A_Core::pagination( 'sv-p2-students', $paged, $total_pages, array_filter( array( 's' => $search ) ) ); ?>
		</div>
		<?php
	}

	// =====================================================================
	// Student detail
	// =====================================================================

	private static function student_detail( $user_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Student not found', 'skillzversity-lms' ) . '</h1></div>';
			return;
		}
		global $wpdb;
		$enrollments = SV_Enrollment::my_courses( $user_id );
		$attempt_table = SV_DB::table( 'quiz_attempts' );
		$quiz = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS attempts, SUM(passed) AS passed, AVG(score_percent) AS avg_score, MAX(created_at) AS last_attempt FROM {$attempt_table} WHERE user_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$user_id
		) );
		$recent_attempts = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$attempt_table} WHERE user_id = %d ORDER BY created_at DESC LIMIT 10", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$user_id
		) );
		$certificates = SV_Certificates::list_for_user( $user_id );
		$courses = SV_P2A_Core::all_courses();
		$enrolled_ids = array_map( static function ( $e ) { return (int) $e->course_id; }, (array) $enrollments );
		?>
		<div class="wrap">
			<h1><?php echo esc_html( $user->display_name ); ?></h1>
			<?php SV_P2A_Core::notice_from_query(); ?>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-students' ) ); ?>">‹ <?php esc_html_e( 'Back to students', 'skillzversity-lms' ); ?></a></p>
			<table class="form-table">
				<tr><th><?php esc_html_e( 'Email', 'skillzversity-lms' ); ?></th><td><?php echo esc_html( $user->user_email ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Registered', 'skillzversity-lms' ); ?></th><td><?php echo esc_html( SV_P2A_Core::fmt_date( $user->user_registered ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'WordPress profile', 'skillzversity-lms' ); ?></th><td><a href="<?php echo esc_url( get_edit_user_link( $user_id ) ); ?>"><?php esc_html_e( 'Edit user', 'skillzversity-lms' ); ?></a></td></tr>
			</table>

			<h2><?php esc_html_e( 'Enrollments', 'skillzversity-lms' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Source', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Progress', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Enrolled', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Access expires', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Actions', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $enrollments as $e ) : ?>
					<tr>
						<td><a href="<?php echo esc_url( get_edit_post_link( $e->course_id ) ); ?>"><?php echo esc_html( get_the_title( $e->course_id ) ); ?></a></td>
						<td><?php echo esc_html( $e->status ); ?></td>
						<td><?php echo esc_html( isset( $e->source ) ? $e->source : 'manual' ); ?></td>
						<td><?php echo esc_html( SV_Progress::course_percent( $user_id, (int) $e->course_id ) ); ?>%</td>
						<td><?php echo esc_html( SV_P2A_Core::fmt_date( $e->enrolled_at ) ); ?></td>
						<td><?php echo esc_html( ! empty( $e->expires_at ) ? SV_P2A_Core::fmt_date( $e->expires_at ) : __( 'Never', 'skillzversity-lms' ) ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Reset this student\'s progress in this course? Lesson/quiz completions are cleared; quiz attempts are kept.', 'skillzversity-lms' ) ); ?>');">
								<?php wp_nonce_field( 'sv_p2_reset_progress' ); ?>
								<input type="hidden" name="action" value="sv_p2_reset_progress">
								<input type="hidden" name="user_id" value="<?php echo esc_attr( $user_id ); ?>">
								<input type="hidden" name="course_id" value="<?php echo esc_attr( $e->course_id ); ?>">
								<button type="submit" class="button button-small"><?php esc_html_e( 'Reset progress', 'skillzversity-lms' ); ?></button>
							</form>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Unenroll this student from this course?', 'skillzversity-lms' ) ); ?>');">
								<?php wp_nonce_field( 'sv_p2_unenroll' ); ?>
								<input type="hidden" name="action" value="sv_p2_unenroll">
								<input type="hidden" name="user_id" value="<?php echo esc_attr( $user_id ); ?>">
								<input type="hidden" name="course_id" value="<?php echo esc_attr( $e->course_id ); ?>">
								<input type="hidden" name="return_to" value="student">
								<button type="submit" class="button button-small" style="color:#b32d2e;"><?php esc_html_e( 'Unenroll', 'skillzversity-lms' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $enrollments ) ) : ?><tr><td colspan="7"><?php esc_html_e( 'No enrollments.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>

			<h3><?php esc_html_e( 'Manually enroll in a course', 'skillzversity-lms' ); ?></h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sv_p2_enroll' ); ?>
				<input type="hidden" name="action" value="sv_p2_enroll">
				<input type="hidden" name="user_id" value="<?php echo esc_attr( $user_id ); ?>">
				<input type="hidden" name="return_to" value="student">
				<select name="course_id" required>
					<option value=""><?php esc_html_e( 'Select course…', 'skillzversity-lms' ); ?></option>
					<?php foreach ( $courses as $course ) : if ( in_array( (int) $course->ID, $enrolled_ids, true ) ) { continue; } ?>
						<option value="<?php echo esc_attr( $course->ID ); ?>"><?php echo esc_html( $course->post_title ); ?></option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Enroll', 'skillzversity-lms' ); ?></button>
			</form>

			<h2><?php esc_html_e( 'Quiz attempts', 'skillzversity-lms' ); ?></h2>
			<p><?php echo esc_html( sprintf(
				__( 'Total attempts: %1$d · Passed: %2$d · Average score: %3$s%% · Last attempt: %4$s', 'skillzversity-lms' ),
				$quiz ? (int) $quiz->attempts : 0,
				$quiz ? (int) $quiz->passed : 0,
				$quiz && $quiz->avg_score !== null ? number_format_i18n( (float) $quiz->avg_score, 1 ) : '0',
				$quiz && $quiz->last_attempt ? SV_P2A_Core::fmt_date( $quiz->last_attempt ) : '—'
			) ); ?></p>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Quiz', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Score', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Result', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Date', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $recent_attempts as $a ) : ?>
					<tr><td><?php echo esc_html( get_the_title( $a->quiz_id ) ); ?></td><td><?php echo esc_html( get_the_title( $a->course_id ) ); ?></td><td><?php echo esc_html( $a->score_percent ); ?>%</td><td><?php echo esc_html( $a->passed ? __( 'Passed', 'skillzversity-lms' ) : __( 'Not passed', 'skillzversity-lms' ) ); ?></td><td><?php echo esc_html( SV_P2A_Core::fmt_datetime( $a->created_at ) ); ?></td></tr>
				<?php endforeach; ?>
				<?php if ( empty( $recent_attempts ) ) : ?><tr><td colspan="5"><?php esc_html_e( 'No quiz attempts yet.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Certificates', 'skillzversity-lms' ); ?></h2>
			<?php if ( empty( $certificates ) ) : ?>
				<p><?php esc_html_e( 'No certificates issued.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<ul>
				<?php foreach ( (array) $certificates as $cert ) : ?>
					<li><?php echo esc_html( get_the_title( $cert->course_id ) ); ?> — <code><?php echo esc_html( $cert->cert_code ); ?></code> (<?php echo esc_html( SV_P2A_Core::fmt_date( $cert->issued_at ) ); ?>) · <a href="<?php echo esc_url( SV_Certificates::url( $cert->cert_code ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View', 'skillzversity-lms' ); ?></a></li>
				<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( class_exists( 'SV_P2_Subscriptions' ) ) : $subs = SV_P2_Subscriptions::get_user_subscriptions( $user_id ); ?>
			<h2><?php esc_html_e( 'Subscriptions', 'skillzversity-lms' ); ?></h2>
			<?php if ( empty( $subs ) ) : ?>
				<p><?php esc_html_e( 'No subscription passes.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<table class="widefat striped">
					<thead><tr><th><?php esc_html_e( 'Plan', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Starts', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Expires', 'skillzversity-lms' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $subs as $sub ) : ?>
						<tr><td><?php echo esc_html( get_the_title( $sub->plan_id ) ); ?></td><td><?php echo esc_html( $sub->status ); ?></td><td><?php echo esc_html( SV_P2A_Core::fmt_date( $sub->starts_at ) ); ?></td><td><?php echo esc_html( SV_P2A_Core::fmt_date( $sub->expires_at ) ); ?></td></tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	// =====================================================================
	// Enrollment manager
	// =====================================================================

	public static function page_enrollments() {
		self::guard();
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'list'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $tab, array( 'list', 'bulk', 'waitlist' ), true ) ) {
			$tab = 'list';
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Enrollment Manager', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2A_Core::notice_from_query(); ?>
			<h2 class="nav-tab-wrapper">
				<a class="nav-tab <?php echo $tab === 'list' ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-enrollments' ) ); ?>"><?php esc_html_e( 'Enrollments', 'skillzversity-lms' ); ?></a>
				<a class="nav-tab <?php echo $tab === 'bulk' ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-enrollments&tab=bulk' ) ); ?>"><?php esc_html_e( 'Bulk enroll', 'skillzversity-lms' ); ?></a>
				<a class="nav-tab <?php echo $tab === 'waitlist' ? 'nav-tab-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-enrollments&tab=waitlist' ) ); ?>"><?php esc_html_e( 'Waitlist', 'skillzversity-lms' ); ?></a>
			</h2>
			<?php
			if ( $tab === 'bulk' ) {
				self::tab_bulk();
			} elseif ( $tab === 'waitlist' ) {
				self::tab_waitlist();
			} else {
				self::tab_list();
			}
			?>
		</div>
		<?php
	}

	private static function tab_list() {
		global $wpdb;
		$table = SV_DB::table( 'enrollments' );
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$course_filter = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$source_filter = isset( $_GET['source'] ) ? sanitize_key( wp_unslash( $_GET['source'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page = 30;

		$where = '1=1';
		$params = array();
		if ( $course_filter ) {
			$where .= ' AND e.course_id = %d';
			$params[] = $course_filter;
		}
		if ( $source_filter !== '' ) {
			$where .= ' AND e.source = %s';
			$params[] = $source_filter;
		}
		if ( $search !== '' ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$where .= ' AND (u.user_email LIKE %s OR u.display_name LIKE %s OR p.post_title LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}
		$join = "FROM {$table} e LEFT JOIN {$wpdb->users} u ON u.ID = e.user_id LEFT JOIN {$wpdb->posts} p ON p.ID = e.course_id";
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$join} WHERE {$where}", $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.*, u.display_name, u.user_email, p.post_title AS course_title {$join} WHERE {$where} ORDER BY e.enrolled_at DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			array_merge( $params, array( $per_page, ( $paged - 1 ) * $per_page ) )
		) );
		$courses = SV_P2A_Core::all_courses();
		$sources = $wpdb->get_col( "SELECT DISTINCT source FROM {$table} ORDER BY source ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<h2><?php esc_html_e( 'Manually enroll a student', 'skillzversity-lms' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'sv_p2_enroll' ); ?>
			<input type="hidden" name="action" value="sv_p2_enroll">
			<label><?php esc_html_e( 'Student email', 'skillzversity-lms' ); ?> <input type="email" name="email" required></label>
			<label><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?>
				<select name="course_id" required>
					<?php foreach ( $courses as $course ) : ?><option value="<?php echo esc_attr( $course->ID ); ?>"><?php echo esc_html( $course->post_title ); ?></option><?php endforeach; ?>
				</select>
			</label>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Enroll', 'skillzversity-lms' ); ?></button>
			<p class="description"><?php esc_html_e( 'The student must already have an account. Admin enrollments bypass course capacity caps.', 'skillzversity-lms' ); ?></p>
		</form>

		<form method="get" style="margin:16px 0;">
			<input type="hidden" name="page" value="sv-p2-enrollments">
			<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search student or course…', 'skillzversity-lms' ); ?>">
			<select name="course_id">
				<option value="0"><?php esc_html_e( 'All courses', 'skillzversity-lms' ); ?></option>
				<?php foreach ( $courses as $course ) : ?><option value="<?php echo esc_attr( $course->ID ); ?>" <?php selected( $course_filter, (int) $course->ID ); ?>><?php echo esc_html( $course->post_title ); ?></option><?php endforeach; ?>
			</select>
			<select name="source">
				<option value=""><?php esc_html_e( 'All sources', 'skillzversity-lms' ); ?></option>
				<?php foreach ( (array) $sources as $src ) : ?><option value="<?php echo esc_attr( $src ); ?>" <?php selected( $source_filter, $src ); ?>><?php echo esc_html( $src ); ?></option><?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'skillzversity-lms' ); ?></button>
			<span class="description"><?php echo esc_html( sprintf( __( '%s enrollments', 'skillzversity-lms' ), number_format_i18n( $total ) ) ); ?></span>
		</form>

		<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Source', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Progress', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Enrolled', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Access expires', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Actions', 'skillzversity-lms' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( (array) $rows as $row ) : ?>
				<tr>
					<td><a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-students&user_id=' . (int) $row->user_id ) ); ?>"><?php echo esc_html( $row->display_name ? $row->display_name . ' (' . $row->user_email . ')' : '#' . $row->user_id ); ?></a></td>
					<td><?php echo esc_html( $row->course_title ); ?></td>
					<td><?php echo esc_html( $row->status ); ?></td>
					<td><?php echo esc_html( isset( $row->source ) ? $row->source : 'manual' ); ?></td>
					<td><?php echo esc_html( SV_Progress::course_percent( (int) $row->user_id, (int) $row->course_id ) ); ?>%</td>
					<td><?php echo esc_html( SV_P2A_Core::fmt_date( $row->enrolled_at ) ); ?></td>
					<td><?php echo esc_html( ! empty( $row->expires_at ) ? SV_P2A_Core::fmt_date( $row->expires_at ) : __( 'Never', 'skillzversity-lms' ) ); ?></td>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Unenroll this student?', 'skillzversity-lms' ) ); ?>');">
							<?php wp_nonce_field( 'sv_p2_unenroll' ); ?>
							<input type="hidden" name="action" value="sv_p2_unenroll">
							<input type="hidden" name="user_id" value="<?php echo esc_attr( $row->user_id ); ?>">
							<input type="hidden" name="course_id" value="<?php echo esc_attr( $row->course_id ); ?>">
							<button type="submit" class="button button-small" style="color:#b32d2e;"><?php esc_html_e( 'Unenroll', 'skillzversity-lms' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			<?php if ( empty( $rows ) ) : ?><tr><td colspan="8"><?php esc_html_e( 'No enrollments found.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
			</tbody>
		</table>
		<?php SV_P2A_Core::pagination( 'sv-p2-enrollments', $paged, max( 1, (int) ceil( $total / $per_page ) ), array_filter( array( 's' => $search, 'course_id' => $course_filter, 'source' => $source_filter ) ) ); ?>
		<?php
	}

	private static function tab_bulk() {
		$courses = SV_P2A_Core::all_courses();
		$report = get_transient( 'sv_p2_bulk_report_' . get_current_user_id() );
		?>
		<h2><?php esc_html_e( 'Bulk enroll students', 'skillzversity-lms' ); ?></h2>
		<p><?php esc_html_e( 'Paste email addresses (one per line, or comma/semicolon separated) or upload a CSV file with an email column. Only existing user accounts are enrolled — unknown emails are reported as skipped, never auto-created.', 'skillzversity-lms' ); ?></p>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'sv_p2_bulk_enroll' ); ?>
			<input type="hidden" name="action" value="sv_p2_bulk_enroll">
			<table class="form-table">
				<tr><th><label for="sv_p2_bulk_course"><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></label></th>
				<td><select id="sv_p2_bulk_course" name="course_id" required>
					<?php foreach ( $courses as $course ) : ?><option value="<?php echo esc_attr( $course->ID ); ?>"><?php echo esc_html( $course->post_title ); ?></option><?php endforeach; ?>
				</select></td></tr>
				<tr><th><label for="sv_p2_bulk_emails"><?php esc_html_e( 'Email addresses', 'skillzversity-lms' ); ?></label></th>
				<td><textarea id="sv_p2_bulk_emails" name="emails" class="large-text" rows="8" placeholder="student1@example.com&#10;student2@example.com"></textarea></td></tr>
				<tr><th><label for="sv_p2_bulk_csv"><?php esc_html_e( '…or CSV upload', 'skillzversity-lms' ); ?></label></th>
				<td><input id="sv_p2_bulk_csv" type="file" name="csv_file" accept=".csv,.txt"><p class="description"><?php esc_html_e( 'First column is read as the email address; a header row containing "email" is detected and skipped. Max 500 rows per run.', 'skillzversity-lms' ); ?></p></td></tr>
			</table>
			<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Enroll students', 'skillzversity-lms' ); ?></button></p>
		</form>
		<?php if ( is_array( $report ) ) : ?>
			<h2><?php esc_html_e( 'Last bulk enroll report', 'skillzversity-lms' ); ?></h2>
			<p><?php echo esc_html( sprintf(
				__( 'Course: %1$s · Enrolled: %2$d · Already enrolled: %3$d · Waitlisted: %4$d · Skipped (no account): %5$d · Invalid: %6$d', 'skillzversity-lms' ),
				$report['course'],
				$report['enrolled'],
				$report['already'],
				$report['waitlisted'],
				count( $report['skipped'] ),
				count( $report['invalid'] )
			) ); ?></p>
			<?php if ( ! empty( $report['skipped'] ) ) : ?>
				<p><strong><?php esc_html_e( 'Skipped (no account found):', 'skillzversity-lms' ); ?></strong><br><?php echo esc_html( implode( ', ', $report['skipped'] ) ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $report['invalid'] ) ) : ?>
				<p><strong><?php esc_html_e( 'Invalid entries:', 'skillzversity-lms' ); ?></strong><br><?php echo esc_html( implode( ', ', $report['invalid'] ) ); ?></p>
			<?php endif; ?>
		<?php endif; ?>
		<?php
	}

	private static function tab_waitlist() {
		$course_filter = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$courses = SV_P2A_Core::all_courses();
		$rows = SV_P2A_Core::waitlist_rows( $course_filter, 'waiting', 100 );
		?>
		<h2><?php esc_html_e( 'Course waitlist', 'skillzversity-lms' ); ?></h2>
		<p><?php esc_html_e( 'Students join the waitlist automatically when they try to enroll in a full course with the waitlist enabled (set the cap and waitlist toggle in the Enrollment Capacity box on the course edit screen). Promoting enrolls the student immediately and emails them.', 'skillzversity-lms' ); ?></p>
		<form method="get" style="margin:12px 0;">
			<input type="hidden" name="page" value="sv-p2-enrollments">
			<input type="hidden" name="tab" value="waitlist">
			<select name="course_id">
				<option value="0"><?php esc_html_e( 'All courses', 'skillzversity-lms' ); ?></option>
				<?php foreach ( $courses as $course ) : ?><option value="<?php echo esc_attr( $course->ID ); ?>" <?php selected( $course_filter, (int) $course->ID ); ?>><?php echo esc_html( $course->post_title ); ?></option><?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'skillzversity-lms' ); ?></button>
		</form>
		<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Seats', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Waiting since', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Actions', 'skillzversity-lms' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( (array) $rows as $row ) : $user = get_userdata( $row->user_id ); $cap = SV_P2A_Core::enrollment_cap( $row->course_id ); ?>
				<tr>
					<td><?php echo esc_html( $user ? $user->display_name . ' (' . $user->user_email . ')' : '#' . $row->user_id ); ?></td>
					<td><?php echo esc_html( get_the_title( $row->course_id ) ); ?></td>
					<td><?php echo esc_html( SV_P2A_Core::active_enrollment_count( $row->course_id ) . ' / ' . ( $cap ? $cap : '∞' ) ); ?></td>
					<td><?php echo esc_html( SV_P2A_Core::fmt_datetime( $row->created_at ) ); ?></td>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
							<?php wp_nonce_field( 'sv_p2_waitlist_promote' ); ?>
							<input type="hidden" name="action" value="sv_p2_waitlist_promote">
							<input type="hidden" name="waitlist_id" value="<?php echo esc_attr( $row->id ); ?>">
							<button type="submit" class="button button-small button-primary"><?php esc_html_e( 'Promote & enroll', 'skillzversity-lms' ); ?></button>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Remove this student from the waitlist?', 'skillzversity-lms' ) ); ?>');">
							<?php wp_nonce_field( 'sv_p2_waitlist_remove' ); ?>
							<input type="hidden" name="action" value="sv_p2_waitlist_remove">
							<input type="hidden" name="waitlist_id" value="<?php echo esc_attr( $row->id ); ?>">
							<button type="submit" class="button button-small" style="color:#b32d2e;"><?php esc_html_e( 'Remove', 'skillzversity-lms' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			<?php if ( empty( $rows ) ) : ?><tr><td colspan="5"><?php esc_html_e( 'Nobody is waiting right now.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
			</tbody>
		</table>
		<?php
	}

	// =====================================================================
	// Handlers
	// =====================================================================

	private static function back_to_student_or_list( $user_id, $msg, $type = 'success' ) {
		if ( isset( $_POST['return_to'] ) && $_POST['return_to'] === 'student' && $user_id ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			SV_P2A_Core::redirect_with_msg( 'sv-p2-students', $msg, $type, array( 'user_id' => (int) $user_id ) );
		}
		SV_P2A_Core::redirect_with_msg( 'sv-p2-enrollments', $msg, $type );
	}

	public static function handle_enroll() {
		self::guard();
		check_admin_referer( 'sv_p2_enroll' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
		if ( ! $user_id && isset( $_POST['email'] ) ) {
			$found = get_user_by( 'email', sanitize_email( wp_unslash( $_POST['email'] ) ) );
			$user_id = $found ? (int) $found->ID : 0;
		}
		if ( ! $user_id ) {
			self::back_to_student_or_list( 0, __( 'No user found with that email. Ask the student to register first.', 'skillzversity-lms' ), 'error' );
		}
		$result = SV_Enrollment::enroll( $user_id, $course_id, 'admin' );
		if ( is_wp_error( $result ) ) {
			self::back_to_student_or_list( $user_id, $result->get_error_message(), 'error' );
		}
		self::back_to_student_or_list( $user_id, __( 'Student enrolled.', 'skillzversity-lms' ) );
	}

	public static function handle_unenroll() {
		self::guard();
		check_admin_referer( 'sv_p2_unenroll' );
		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		SV_Enrollment::unenroll( $user_id, $course_id );
		self::back_to_student_or_list( $user_id, __( 'Student unenrolled.', 'skillzversity-lms' ) );
	}

	public static function handle_reset_progress() {
		self::guard();
		check_admin_referer( 'sv_p2_reset_progress' );
		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		SV_P2A_Core::reset_progress( $user_id, $course_id );
		SV_P2A_Core::redirect_with_msg( 'sv-p2-students', __( 'Progress reset. Quiz attempts were kept.', 'skillzversity-lms' ), 'success', array( 'user_id' => $user_id ) );
	}

	public static function handle_waitlist_promote() {
		self::guard();
		check_admin_referer( 'sv_p2_waitlist_promote' );
		$result = SV_P2A_Core::promote_waitlist( isset( $_POST['waitlist_id'] ) ? absint( $_POST['waitlist_id'] ) : 0 );
		if ( is_wp_error( $result ) ) {
			SV_P2A_Core::redirect_with_msg( 'sv-p2-enrollments', $result->get_error_message(), 'error', array( 'tab' => 'waitlist' ) );
		}
		SV_P2A_Core::redirect_with_msg( 'sv-p2-enrollments', __( 'Student promoted from the waitlist and enrolled.', 'skillzversity-lms' ), 'success', array( 'tab' => 'waitlist' ) );
	}

	public static function handle_waitlist_remove() {
		self::guard();
		check_admin_referer( 'sv_p2_waitlist_remove' );
		SV_P2A_Core::remove_waitlist( isset( $_POST['waitlist_id'] ) ? absint( $_POST['waitlist_id'] ) : 0 );
		SV_P2A_Core::redirect_with_msg( 'sv-p2-enrollments', __( 'Removed from the waitlist.', 'skillzversity-lms' ), 'success', array( 'tab' => 'waitlist' ) );
	}

	/**
	 * Bulk enroll existing users by email. Shared by the form handler and tests.
	 * @return array report
	 */
	public static function bulk_enroll( $course_id, $emails ) {
		$report = array(
			'course'     => get_the_title( $course_id ),
			'enrolled'   => 0,
			'already'    => 0,
			'waitlisted' => 0,
			'skipped'    => array(),
			'invalid'    => array(),
		);
		$seen = array();
		foreach ( (array) $emails as $raw ) {
			$email = sanitize_email( trim( (string) $raw ) );
			if ( $email === '' || ! is_email( $email ) ) {
				if ( trim( (string) $raw ) !== '' ) {
					$report['invalid'][] = trim( (string) $raw );
				}
				continue;
			}
			$key = strtolower( $email );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$user = get_user_by( 'email', $email );
			if ( ! $user ) {
				$report['skipped'][] = $email;
				continue;
			}
			if ( SV_Enrollment::get_enrollment( $user->ID, $course_id ) ) {
				$report['already']++;
				continue;
			}
			$result = SV_Enrollment::enroll( $user->ID, $course_id, 'bulk' );
			if ( is_wp_error( $result ) ) {
				if ( $result->get_error_code() === 'sv_waitlisted' ) {
					$report['waitlisted']++;
				} else {
					$report['invalid'][] = $email . ' (' . $result->get_error_message() . ')';
				}
				continue;
			}
			$report['enrolled']++;
		}
		return $report;
	}

	public static function handle_bulk_enroll() {
		self::guard();
		check_admin_referer( 'sv_p2_bulk_enroll' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$emails = array();
		$text = isset( $_POST['emails'] ) ? sanitize_textarea_field( wp_unslash( $_POST['emails'] ) ) : '';
		if ( $text !== '' ) {
			$emails = preg_split( '/[\s,;]+/', $text );
		}
		if ( ! empty( $_FILES['csv_file'] ) && isset( $_FILES['csv_file']['tmp_name'] ) && is_uploaded_file( $_FILES['csv_file']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$name = isset( $_FILES['csv_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['csv_file']['name'] ) ) : '';
			$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, array( 'csv', 'txt' ), true ) ) {
				SV_P2A_Core::redirect_with_msg( 'sv-p2-enrollments', __( 'Please upload a .csv or .txt file.', 'skillzversity-lms' ), 'error', array( 'tab' => 'bulk' ) );
			}
			$handle = fopen( $_FILES['csv_file']['tmp_name'], 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( $handle ) {
				$first = true;
				$count = 0;
				while ( ( $row = fgetcsv( $handle ) ) !== false && $count < 500 ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgetcsv
					$cell = isset( $row[0] ) ? trim( (string) $row[0] ) : '';
					if ( $first && stripos( $cell, 'email' ) !== false && ! is_email( $cell ) ) {
						$first = false;
						continue;
					}
					$first = false;
					if ( $cell !== '' ) {
						$emails[] = $cell;
						$count++;
					}
				}
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}
		if ( ! $course_id || empty( $emails ) ) {
			SV_P2A_Core::redirect_with_msg( 'sv-p2-enrollments', __( 'Select a course and provide at least one email address.', 'skillzversity-lms' ), 'error', array( 'tab' => 'bulk' ) );
		}
		$report = self::bulk_enroll( $course_id, $emails );
		set_transient( 'sv_p2_bulk_report_' . get_current_user_id(), $report, HOUR_IN_SECONDS );
		SV_P2A_Core::redirect_with_msg(
			'sv-p2-enrollments',
			sprintf( __( 'Bulk enroll complete: %1$d enrolled, %2$d already enrolled, %3$d waitlisted, %4$d skipped (no account).', 'skillzversity-lms' ), $report['enrolled'], $report['already'], $report['waitlisted'], count( $report['skipped'] ) ),
			'success',
			array( 'tab' => 'bulk' )
		);
	}
}
