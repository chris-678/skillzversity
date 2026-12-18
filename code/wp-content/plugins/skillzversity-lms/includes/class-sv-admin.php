<?php
/**
 * Admin: menus, list pages, settings, meta boxes + builders.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_boxes' ) );
		add_action( 'save_post_sv_course', array( __CLASS__, 'save_course' ), 10, 2 );
		add_action( 'save_post_sv_lesson', array( __CLASS__, 'save_lesson' ), 10, 2 );
		add_action( 'save_post_sv_quiz', array( __CLASS__, 'save_quiz' ), 10, 2 );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_post_sv_manual_enroll', array( __CLASS__, 'manual_enroll' ) );
		add_action( 'admin_post_sv_run_migration', array( __CLASS__, 'run_migration' ) );
		add_action( 'admin_post_sv_review_attempt', array( __CLASS__, 'review_attempt' ) );
		add_action( 'admin_head', array( __CLASS__, 'builder_matrix_css' ) );
		add_filter( 'user_can_richedit', array( __CLASS__, 'lesson_richedit' ) );
		add_filter( 'manage_sv_course_posts_columns', array( __CLASS__, 'course_columns' ) );
		add_action( 'manage_sv_course_posts_custom_column', array( __CLASS__, 'course_column_content' ), 10, 2 );
	}

	public static function enqueue( $hook ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$is_sv = $screen && ( strpos( (string) $screen->id, 'sv' ) !== false || strpos( (string) $hook, 'sv-' ) !== false );
		if ( ! $is_sv && strpos( (string) $hook, 'skillzversity' ) === false ) {
			return;
		}
		wp_enqueue_style( 'sv-lms', SV_LMS_URL . 'assets/css/sv-lms.css', array(), SV_LMS_VERSION );
		wp_enqueue_script( 'sv-lms-admin', SV_LMS_URL . 'assets/js/sv-lms.js', array(), SV_LMS_VERSION, true );
		wp_localize_script( 'sv-lms-admin', 'svLms', array(
			'restUrl'  => esc_url_raw( rest_url( 'sv-lms/v1/' ) ),
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( 'wp_rest' ),
			'ajaxNonce' => wp_create_nonce( 'sv_lms_nonce' ),
			'isAdmin'  => true,
			'i18n'     => array(
				'aiUnavailable' => __( 'AI is unavailable right now.', 'skillzversity-lms' ),
				'loading'       => __( 'Loading…', 'skillzversity-lms' ),
			),
		) );
	}

	// ---------------------------------------------------------------------
	// Menu + pages
	// ---------------------------------------------------------------------

	public static function menu() {
		add_menu_page(
			__( 'Skillzversity LMS', 'skillzversity-lms' ),
			__( 'Skillzversity LMS', 'skillzversity-lms' ),
			'sv_manage_courses',
			'skillzversity-lms',
			array( __CLASS__, 'page_dashboard' ),
			'dashicons-welcome-learn-more',
			26
		);
		add_submenu_page( 'skillzversity-lms', __( 'Dashboard', 'skillzversity-lms' ), __( 'Dashboard', 'skillzversity-lms' ), 'sv_manage_courses', 'skillzversity-lms', array( __CLASS__, 'page_dashboard' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Courses', 'skillzversity-lms' ), __( 'Courses', 'skillzversity-lms' ), 'sv_manage_courses', 'edit.php?post_type=sv_course' );
		add_submenu_page( 'skillzversity-lms', __( 'Lessons', 'skillzversity-lms' ), __( 'Lessons', 'skillzversity-lms' ), 'sv_manage_courses', 'edit.php?post_type=sv_lesson' );
		add_submenu_page( 'skillzversity-lms', __( 'Quizzes', 'skillzversity-lms' ), __( 'Quizzes', 'skillzversity-lms' ), 'sv_manage_courses', 'edit.php?post_type=sv_quiz' );
		add_submenu_page( 'skillzversity-lms', __( 'Categories', 'skillzversity-lms' ), __( 'Categories', 'skillzversity-lms' ), 'sv_manage_courses', 'edit-tags.php?taxonomy=sv_course_category&post_type=sv_course' );
		add_submenu_page( 'skillzversity-lms', __( 'Enrollments', 'skillzversity-lms' ), __( 'Enrollments', 'skillzversity-lms' ), 'sv_manage_enrollments', 'sv-enrollments', array( __CLASS__, 'page_enrollments' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Quiz Attempts', 'skillzversity-lms' ), __( 'Quiz Attempts', 'skillzversity-lms' ), 'sv_view_learning_reports', 'sv-attempts', array( __CLASS__, 'page_attempts' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Certificates', 'skillzversity-lms' ), __( 'Certificates', 'skillzversity-lms' ), 'sv_view_learning_reports', 'sv-certificates', array( __CLASS__, 'page_certificates' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Migration', 'skillzversity-lms' ), __( 'Migration', 'skillzversity-lms' ), 'sv_run_migration', 'sv-migration', array( __CLASS__, 'page_migration' ) );
		add_submenu_page( 'skillzversity-lms', __( 'AI Settings', 'skillzversity-lms' ), __( 'AI Settings', 'skillzversity-lms' ), 'sv_manage_ai', 'sv-ai-settings', array( __CLASS__, 'page_ai_settings' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Settings', 'skillzversity-lms' ), __( 'Settings', 'skillzversity-lms' ), 'manage_options', 'sv-settings', array( __CLASS__, 'page_settings' ) );
	}

	public static function page_dashboard() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$enroll_table = SV_DB::table( 'enrollments' );
		$cert_table   = SV_DB::table( 'certificates' );
		$attempt_table = SV_DB::table( 'quiz_attempts' );
		$stats = array(
			'courses'      => (int) wp_count_posts( 'sv_course' )->publish,
			'lessons'      => (int) wp_count_posts( 'sv_lesson' )->publish + (int) wp_count_posts( 'sv_lesson' )->draft,
			'quizzes'      => (int) wp_count_posts( 'sv_quiz' )->publish + (int) wp_count_posts( 'sv_quiz' )->draft,
			'enrollments'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$enroll_table}" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'completions'  => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$enroll_table} WHERE status = 'completed'" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'certificates' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$cert_table}" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'pending'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$attempt_table} WHERE status = 'pending_review'" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Skillzversity LMS', 'skillzversity-lms' ); ?></h1>
			<div class="sv-admin-stats" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin:16px 0;">
				<?php foreach ( $stats as $label => $value ) : ?>
					<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;">
						<strong style="font-size:28px;display:block;"><?php echo esc_html( number_format_i18n( $value ) ); ?></strong>
						<span><?php echo esc_html( ucfirst( $label ) ); ?></span>
					</div>
				<?php endforeach; ?>
			</div>
			<p><?php esc_html_e( 'Quick start: create a course, add topics with the Curriculum Builder, link a WooCommerce product for paid courses, then place [sv_courses] on your courses page.', 'skillzversity-lms' ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( 'post-new.php?post_type=sv_course' ) ); ?>"><?php esc_html_e( 'Add course', 'skillzversity-lms' ); ?></a>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-migration' ) ); ?>"><?php esc_html_e( 'Import from Tutor LMS', 'skillzversity-lms' ); ?></a>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-ai-settings' ) ); ?>"><?php esc_html_e( 'AI settings', 'skillzversity-lms' ); ?></a>
			</p>
			<h2><?php esc_html_e( 'Shortcodes', 'skillzversity-lms' ); ?></h2>
			<ul>
				<li><code>[sv_courses]</code> — <?php esc_html_e( 'course marketplace grid', 'skillzversity-lms' ); ?></li>
				<li><code>[sv_course id="123"]</code> — <?php esc_html_e( 'course landing', 'skillzversity-lms' ); ?></li>
				<li><code>[sv_learn course="123"]</code> — <?php esc_html_e( 'learning player', 'skillzversity-lms' ); ?></li>
				<li><code>[sv_dashboard]</code> — <?php esc_html_e( 'student dashboard', 'skillzversity-lms' ); ?></li>
				<li><code>[sv_instructor]</code> — <?php esc_html_e( 'instructor dashboard', 'skillzversity-lms' ); ?></li>
				<li><code>[sv_certificate]</code> — <?php esc_html_e( 'certificate verification', 'skillzversity-lms' ); ?></li>
			</ul>
			<p><?php echo esc_html( sprintf( __( 'AI status: %s', 'skillzversity-lms' ), SV_AI::is_available() ? __( 'connected', 'skillzversity-lms' ) : __( 'not configured (LMS works without it)', 'skillzversity-lms' ) ) ); ?></p>
		</div>
		<?php
	}

	public static function page_enrollments() {
		if ( ! current_user_can( 'sv_manage_enrollments' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$table  = SV_DB::table( 'enrollments' );
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page = 30;
		$offset = ( $paged - 1 ) * $per_page;

		if ( $search !== '' ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT e.* FROM {$table} e LEFT JOIN {$wpdb->users} u ON u.ID = e.user_id LEFT JOIN {$wpdb->posts} p ON p.ID = e.course_id WHERE u.user_email LIKE %s OR u.display_name LIKE %s OR p.post_title LIKE %s ORDER BY e.enrolled_at DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$like, $like, $like, $per_page, $offset
			) );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY enrolled_at DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$per_page, $offset
			) );
		}

		$courses = get_posts( array( 'post_type' => 'sv_course', 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Enrollments', 'skillzversity-lms' ); ?></h1>
			<?php if ( isset( $_GET['sv_msg'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['sv_msg'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?></p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Manually enroll a student', 'skillzversity-lms' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sv_manual_enroll' ); ?>
				<input type="hidden" name="action" value="sv_manual_enroll">
				<label><?php esc_html_e( 'Student email', 'skillzversity-lms' ); ?> <input type="email" name="email" required></label>
				<label><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?>
					<select name="course_id">
						<?php foreach ( $courses as $course ) : ?><option value="<?php echo esc_attr( $course->ID ); ?>"><?php echo esc_html( $course->post_title ); ?></option><?php endforeach; ?>
					</select>
				</label>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Enroll', 'skillzversity-lms' ); ?></button>
			</form>

			<form method="get" style="margin:16px 0;">
				<input type="hidden" name="page" value="sv-enrollments">
				<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search student or course…', 'skillzversity-lms' ); ?>">
				<button type="submit" class="button"><?php esc_html_e( 'Search', 'skillzversity-lms' ); ?></button>
			</form>

			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Progress', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Enrolled', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $rows as $row ) : $user = get_userdata( $row->user_id ); ?>
					<tr>
						<td><?php echo esc_html( $user ? $user->display_name . ' (' . $user->user_email . ')' : '#' . $row->user_id ); ?></td>
						<td><?php echo esc_html( get_the_title( $row->course_id ) ); ?></td>
						<td><?php echo esc_html( $row->status ); ?></td>
						<td><?php echo esc_html( SV_Progress::course_percent( $row->user_id, $row->course_id ) ); ?>%</td>
						<td><?php echo esc_html( $row->enrolled_at ); ?></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $rows ) ) : ?><tr><td colspan="5"><?php esc_html_e( 'No enrollments found.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
			<p><a href="<?php echo esc_url( add_query_arg( array( 'page' => 'sv-enrollments', 'paged' => $paged + 1, 's' => $search ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Next page →', 'skillzversity-lms' ); ?></a></p>
		</div>
		<?php
	}

	public static function manual_enroll() {
		if ( ! current_user_can( 'sv_manage_enrollments' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_manual_enroll' );
		$email     = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$user = get_user_by( 'email', $email );
		$msg = $user ? __( 'Student enrolled.', 'skillzversity-lms' ) : __( 'No user found with that email. Ask the student to register first.', 'skillzversity-lms' );
		if ( $user && $course_id ) {
			$result = SV_Enrollment::enroll( $user->ID, $course_id, 'admin' );
			if ( is_wp_error( $result ) ) {
				$msg = $result->get_error_message();
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'sv-enrollments', 'sv_msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function page_attempts() {
		if ( ! current_user_can( 'sv_view_learning_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$table = SV_DB::table( 'quiz_attempts' );
		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY created_at DESC LIMIT 100" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Quiz Attempts', 'skillzversity-lms' ); ?></h1>
			<?php if ( isset( $_GET['sv_msg'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success"><p><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['sv_msg'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?></p></div>
			<?php endif; ?>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Quiz', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Score', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Result', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Date', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Review', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $rows as $row ) : $user = get_userdata( $row->user_id ); ?>
					<tr>
						<td><?php echo esc_html( $user ? $user->display_name : '#' . $row->user_id ); ?></td>
						<td><?php echo esc_html( get_the_title( $row->quiz_id ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $row->score_percent, 1 ) ); ?>%</td>
						<td><?php echo $row->passed ? '✓ ' . esc_html__( 'Passed', 'skillzversity-lms' ) : esc_html__( 'Not passed', 'skillzversity-lms' ); ?></td>
						<td><?php echo esc_html( $row->status ); ?></td>
						<td><?php echo esc_html( $row->created_at ); ?></td>
						<td>
							<?php if ( $row->status === 'pending_review' ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:4px;align-items:center;">
									<?php wp_nonce_field( 'sv_review_attempt' ); ?>
									<input type="hidden" name="action" value="sv_review_attempt">
									<input type="hidden" name="attempt_id" value="<?php echo esc_attr( $row->id ); ?>">
									<input type="number" name="score" min="0" max="100" step="0.1" placeholder="%" style="width:70px;" required>
									<button type="submit" class="button button-small"><?php esc_html_e( 'Grade', 'skillzversity-lms' ); ?></button>
								</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $rows ) ) : ?><tr><td colspan="7"><?php esc_html_e( 'No attempts yet.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function review_attempt() {
		if ( ! current_user_can( 'sv_view_learning_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_review_attempt' );
		global $wpdb;
		$table      = SV_DB::table( 'quiz_attempts' );
		$attempt_id = isset( $_POST['attempt_id'] ) ? absint( $_POST['attempt_id'] ) : 0;
		$score      = isset( $_POST['score'] ) ? max( 0, min( 100, (float) $_POST['score'] ) ) : 0;
		$attempt = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $attempt_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$msg = __( 'Attempt updated.', 'skillzversity-lms' );
		if ( $attempt ) {
			$passed = $score >= SV_Quiz::pass_percent( $attempt->quiz_id );
			$wpdb->update( $table, array(
				'score_percent' => $score,
				'passed'        => $passed ? 1 : 0,
				'status'        => 'graded',
			), array( 'id' => $attempt_id ), array( '%f', '%d', '%s' ), array( '%d' ) );
			if ( $passed ) {
				SV_Progress::mark_complete( $attempt->user_id, $attempt->quiz_id );
			}
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'sv-attempts', 'sv_msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function page_certificates() {
		if ( ! current_user_can( 'sv_view_learning_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$table = SV_DB::table( 'certificates' );
		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY issued_at DESC LIMIT 100" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Certificates', 'skillzversity-lms' ); ?></h1>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Code', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Issued', 'skillzversity-lms' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $rows as $row ) : $user = get_userdata( $row->user_id ); ?>
					<tr>
						<td><code><?php echo esc_html( $row->cert_code ); ?></code></td>
						<td><?php echo esc_html( $user ? $user->display_name : '#' . $row->user_id ); ?></td>
						<td><?php echo esc_html( get_the_title( $row->course_id ) ); ?></td>
						<td><?php echo esc_html( $row->issued_at ); ?></td>
						<td><a href="<?php echo esc_url( SV_Certificates::url( $row->cert_code ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'View', 'skillzversity-lms' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $rows ) ) : ?><tr><td colspan="5"><?php esc_html_e( 'No certificates issued yet.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function page_migration() {
		if ( ! current_user_can( 'sv_run_migration' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$counts = SV_Migration::source_counts();
		$result = get_transient( 'sv_migration_result_' . get_current_user_id() );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Tutor LMS Migration', 'skillzversity-lms' ); ?></h1>
			<p><?php esc_html_e( 'Imports Tutor courses, topics, lessons, quizzes, enrollments and progress into Skillzversity LMS. Safe to re-run: already-imported items are skipped. Tutor data is left untouched.', 'skillzversity-lms' ); ?></p>
			<?php if ( ! $counts['tutor_found'] ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'No Tutor LMS data found on this site (post type "courses" not detected). If Tutor is installed, activate it first, then return here.', 'skillzversity-lms' ); ?></p></div>
			<?php endif; ?>
			<h2><?php esc_html_e( 'Source counts', 'skillzversity-lms' ); ?></h2>
			<table class="widefat striped" style="max-width:480px;">
				<tbody>
					<tr><td><?php esc_html_e( 'Tutor courses', 'skillzversity-lms' ); ?></td><td><?php echo esc_html( $counts['courses'] ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Tutor lessons', 'skillzversity-lms' ); ?></td><td><?php echo esc_html( $counts['lessons'] ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Tutor quizzes', 'skillzversity-lms' ); ?></td><td><?php echo esc_html( $counts['quizzes'] ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Tutor enrollments', 'skillzversity-lms' ); ?></td><td><?php echo esc_html( $counts['enrollments'] ); ?></td></tr>
					<tr><td><?php esc_html_e( 'Already migrated courses', 'skillzversity-lms' ); ?></td><td><?php echo esc_html( $counts['migrated_courses'] ); ?></td></tr>
				</tbody>
			</table>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px;">
				<?php wp_nonce_field( 'sv_run_migration' ); ?>
				<input type="hidden" name="action" value="sv_run_migration">
				<label><input type="checkbox" name="dry_run" value="1"> <?php esc_html_e( 'Dry run (report only, write nothing)', 'skillzversity-lms' ); ?></label>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Run migration', 'skillzversity-lms' ); ?></button></p>
			</form>
			<?php if ( is_array( $result ) ) : ?>
				<h2><?php esc_html_e( 'Last run', 'skillzversity-lms' ); ?></h2>
				<p><?php echo esc_html( sprintf(
					__( 'Courses: %1$d · Lessons: %2$d · Quizzes: %3$d · Enrollments: %4$d · Progress: %5$d · Skipped: %6$d', 'skillzversity-lms' ),
					$result['counts']['courses'], $result['counts']['lessons'], $result['counts']['quizzes'], $result['counts']['enrollments'], $result['counts']['progress'], $result['counts']['skipped']
				) ); ?></p>
				<pre style="background:#fff;border:1px solid #dcdcde;padding:12px;max-height:320px;overflow:auto;"><?php echo esc_html( implode( "\n", array_merge( $result['log'], $result['errors'] ) ) ); ?></pre>
			<?php endif; ?>
			<p><?php esc_html_e( 'CLI alternative:', 'skillzversity-lms' ); ?> <code>wp sv migrate-tutor --dry-run</code></p>
		</div>
		<?php
	}

	public static function run_migration() {
		if ( ! current_user_can( 'sv_run_migration' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_run_migration' );
		$dry_run = ! empty( $_POST['dry_run'] );
		$result = SV_Migration::run( $dry_run );
		set_transient( 'sv_migration_result_' . get_current_user_id(), $result, HOUR_IN_SECONDS );
		wp_safe_redirect( admin_url( 'admin.php?page=sv-migration' ) );
		exit;
	}

	// ---------------------------------------------------------------------
	// Settings
	// ---------------------------------------------------------------------

	public static function register_settings() {
		register_setting( 'sv_ai_settings', 'sv_ai_provider', array( 'sanitize_callback' => array( __CLASS__, 'sanitize_provider' ) ) );
		register_setting( 'sv_ai_settings', 'sv_ai_api_key', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'sv_ai_settings', 'sv_ai_model', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		foreach ( array( 'sv_ai_enable_tutor', 'sv_ai_enable_summary', 'sv_ai_enable_quiz', 'sv_ai_enable_outline', 'sv_ai_enable_grading' ) as $opt ) {
			register_setting( 'sv_ai_settings', $opt, array( 'sanitize_callback' => 'absint' ) );
		}
		register_setting( 'sv_general_settings', 'sv_currency_note', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'sv_general_settings', 'sv_certificate_brand', array( 'sanitize_callback' => 'sanitize_text_field' ) );
	}

	public static function sanitize_provider( $value ) {
		return in_array( $value, array( 'gemini', 'openai', 'claude', 'none' ), true ) ? $value : 'gemini';
	}

	public static function page_ai_settings() {
		if ( ! current_user_can( 'sv_manage_ai' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$s = SV_AI::settings();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'AI Settings', 'skillzversity-lms' ); ?></h1>
			<p><?php esc_html_e( 'Default provider is Google Gemini (free tier). Get a free key at Google AI Studio, paste it here, and AI features switch on. Without a key, the LMS works normally and AI panels show a friendly unavailable message.', 'skillzversity-lms' ); ?></p>
			<form method="post" action="options.php">
				<?php settings_fields( 'sv_ai_settings' ); ?>
				<table class="form-table">
					<tr><th><?php esc_html_e( 'Provider', 'skillzversity-lms' ); ?></th><td>
						<select name="sv_ai_provider">
							<?php foreach ( array( 'gemini' => 'Google Gemini (free tier)', 'openai' => 'OpenAI', 'claude' => 'Anthropic Claude', 'none' => 'None (AI off)' ) as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $s['provider'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</td></tr>
					<tr><th><?php esc_html_e( 'API key', 'skillzversity-lms' ); ?></th><td>
						<input type="password" name="sv_ai_api_key" value="<?php echo esc_attr( $s['api_key'] ); ?>" class="regular-text" autocomplete="off">
						<p class="description"><?php esc_html_e( 'Stored in WordPress options. Never shown on the frontend.', 'skillzversity-lms' ); ?></p>
					</td></tr>
					<tr><th><?php esc_html_e( 'Model (optional)', 'skillzversity-lms' ); ?></th><td>
						<input type="text" name="sv_ai_model" value="<?php echo esc_attr( $s['model'] ); ?>" class="regular-text" placeholder="gemini-3.5-flash-lite">
						<p class="description"><?php esc_html_e( 'Leave empty for the provider default (Gemini: gemini-3.5-flash-lite).', 'skillzversity-lms' ); ?></p>
					</td></tr>
					<?php
					$toggles = array(
						'sv_ai_enable_tutor'   => __( 'AI tutor (lesson Q&A)', 'skillzversity-lms' ),
						'sv_ai_enable_summary' => __( 'Lesson summaries + explain simply', 'skillzversity-lms' ),
						'sv_ai_enable_quiz'    => __( 'AI quiz generation (instructors)', 'skillzversity-lms' ),
						'sv_ai_enable_outline' => __( 'AI course outlines (instructors)', 'skillzversity-lms' ),
						'sv_ai_enable_grading' => __( 'AI short-answer grading', 'skillzversity-lms' ),
					);
					foreach ( $toggles as $opt => $label ) :
						?>
						<tr><th><?php echo esc_html( $label ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( $opt ); ?>" value="1" <?php checked( (bool) get_option( $opt, 1 ) ); ?>> <?php esc_html_e( 'Enabled', 'skillzversity-lms' ); ?></label></td></tr>
					<?php endforeach; ?>
				</table>
				<?php submit_button(); ?>
			</form>
			<p><?php echo esc_html( sprintf( __( 'Current status: %s', 'skillzversity-lms' ), SV_AI::is_available() ? __( 'AI connected', 'skillzversity-lms' ) : __( 'AI not configured', 'skillzversity-lms' ) ) ); ?></p>
		</div>
		<?php
	}

	public static function page_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Skillzversity LMS Settings', 'skillzversity-lms' ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( 'sv_general_settings' ); ?>
				<table class="form-table">
					<tr><th><?php esc_html_e( 'Certificate brand name', 'skillzversity-lms' ); ?></th><td><input type="text" name="sv_certificate_brand" value="<?php echo esc_attr( get_option( 'sv_certificate_brand', 'Skillzversity' ) ); ?>" class="regular-text"></td></tr>
					<tr><th><?php esc_html_e( 'Payments note', 'skillzversity-lms' ); ?></th><td><p><?php esc_html_e( 'Paid courses use WooCommerce + your active gateway (e.g. Paystack). Link each paid course to a product in the course editor or on the product page; buyers enroll automatically when the order is paid. Enable account creation at checkout so buyers get a student account.', 'skillzversity-lms' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( 'Virtual pages', 'skillzversity-lms' ); ?></th><td><p><code>/learn/{course-slug}/</code> · <code>/certificate/{code}/</code></p><p class="description"><?php esc_html_e( 'If these 404 after install, visit Settings → Permalinks and click Save once.', 'skillzversity-lms' ); ?></p></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	// ---------------------------------------------------------------------
	// Meta boxes
	// ---------------------------------------------------------------------

	/**
	 * Course-builder visibility matrix (Advanced settings): admins use the
	 * 'admin' column; instructors (sv_manage_courses, non-admin) use the
	 * 'instructor' column. Unknown fields default to visible.
	 */
	public static function builder_visible( $field_key, $user = null ) {
		if ( ! class_exists( 'SV_Settings' ) ) {
			return true;
		}
		$user = $user ? ( is_object( $user ) ? $user : get_userdata( (int) $user ) ) : wp_get_current_user();
		if ( ! $user || ! $user->ID ) {
			return true;
		}
		$matrix = SV_Settings::get( 'builder_matrix', array() );
		if ( ! is_array( $matrix ) || ! isset( $matrix[ $field_key ] ) || ! is_array( $matrix[ $field_key ] ) ) {
			return true;
		}
		$column = user_can( $user, 'manage_options' ) ? 'admin' : 'instructor';
		return ! empty( $matrix[ $field_key ][ $column ] );
	}

	/** Hide core builder fields (title/excerpt/thumbnail/category) the matrix disables. */
	public static function builder_matrix_css() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'sv_course' !== $screen->post_type || ! in_array( $screen->base, array( 'post', 'post-new' ), true ) ) {
			return;
		}
		$hide = array();
		if ( ! self::builder_visible( 'title' ) ) {
			$hide[] = '#titlediv';
		}
		if ( ! self::builder_visible( 'excerpt' ) ) {
			$hide[] = '#postexcerpt';
		}
		if ( ! self::builder_visible( 'thumbnail' ) ) {
			$hide[] = '#postimagediv';
		}
		if ( ! self::builder_visible( 'category' ) ) {
			$hide[] = '#sv_course_categorydiv';
		}
		if ( ! $hide ) {
			return;
		}
		echo '<style id="sv-builder-matrix-css">' . esc_html( implode( ',', $hide ) ) . '{display:none!important}</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static selectors.
	}

	/** Lesson rich editor toggle (lesson_wp_editor setting). */
	public static function lesson_richedit( $default ) {
		if ( class_exists( 'SV_Settings' ) && ! SV_Settings::bool( 'lesson_wp_editor', true ) ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			$post_type = $screen ? $screen->post_type : '';
			if ( '' === $post_type && isset( $_GET['post'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$post_type = get_post_type( absint( $_GET['post'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
			if ( 'sv_lesson' === $post_type ) {
				return false;
			}
		}
		return $default;
	}

	public static function meta_boxes() {
		add_meta_box( 'sv_course_settings', __( 'Course Settings', 'skillzversity-lms' ), array( __CLASS__, 'course_settings_box' ), 'sv_course', 'normal', 'high' );
		add_meta_box( 'sv_curriculum', __( 'Curriculum Builder', 'skillzversity-lms' ), array( __CLASS__, 'curriculum_box' ), 'sv_course', 'normal', 'high' );
		add_meta_box( 'sv_lesson_settings', __( 'Lesson Settings', 'skillzversity-lms' ), array( __CLASS__, 'lesson_settings_box' ), 'sv_lesson', 'normal', 'high' );
		add_meta_box( 'sv_quiz_settings', __( 'Quiz Builder', 'skillzversity-lms' ), array( __CLASS__, 'quiz_settings_box' ), 'sv_quiz', 'normal', 'high' );
	}

	public static function course_settings_box( $post ) {
		wp_nonce_field( 'sv_save_course', 'sv_course_nonce' );
		$price_type  = get_post_meta( $post->ID, '_sv_price_type', true ) ?: 'free';
		$product_id  = (int) get_post_meta( $post->ID, '_sv_product_id', true );
		$level       = get_post_meta( $post->ID, '_sv_level', true ) ?: 'beginner';
		$instructor  = (int) get_post_meta( $post->ID, '_sv_instructor_id', true ) ?: $post->post_author;
		$short       = get_post_meta( $post->ID, '_sv_short_desc', true );
		$what        = get_post_meta( $post->ID, '_sv_what_you_learn', true );
		$reqs        = get_post_meta( $post->ID, '_sv_requirements', true );

		$products = array();
		if ( function_exists( 'wc_get_products' ) ) {
			$products = get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		}
		$instructors = get_users( array( 'capability' => 'sv_manage_courses' ) );
		?>
		<table class="form-table">
			<?php if ( self::builder_visible( 'price' ) ) : ?>
			<tr><th><?php esc_html_e( 'Price type', 'skillzversity-lms' ); ?></th><td>
				<select name="sv_price_type"><option value="free" <?php selected( $price_type, 'free' ); ?>><?php esc_html_e( 'Free', 'skillzversity-lms' ); ?></option><option value="paid" <?php selected( $price_type, 'paid' ); ?>><?php esc_html_e( 'Paid (WooCommerce)', 'skillzversity-lms' ); ?></option></select>
			</td></tr>
			<tr><th><?php esc_html_e( 'WooCommerce product', 'skillzversity-lms' ); ?></th><td>
				<select name="sv_product_id"><option value="0"><?php esc_html_e( '— None —', 'skillzversity-lms' ); ?></option>
				<?php foreach ( $products as $product ) : ?><option value="<?php echo esc_attr( $product->ID ); ?>" <?php selected( $product_id, $product->ID ); ?>><?php echo esc_html( $product->post_title ); ?></option><?php endforeach; ?>
				</select>
				<p class="description"><?php esc_html_e( 'For paid courses. Buyers enroll automatically when the order is paid.', 'skillzversity-lms' ); ?></p>
			</td></tr>
			<?php endif; ?>
			<?php if ( self::builder_visible( 'level' ) ) : ?>
			<tr><th><?php esc_html_e( 'Level', 'skillzversity-lms' ); ?></th><td>
				<select name="sv_level"><?php foreach ( array( 'beginner', 'intermediate', 'advanced', 'all' ) as $l ) : ?><option value="<?php echo esc_attr( $l ); ?>" <?php selected( $level, $l ); ?>><?php echo esc_html( ucfirst( $l ) ); ?></option><?php endforeach; ?></select>
			</td></tr>
			<?php endif; ?>
			<?php if ( self::builder_visible( 'instructor' ) ) : ?>
			<tr><th><?php esc_html_e( 'Instructor', 'skillzversity-lms' ); ?></th><td>
				<select name="sv_instructor_id"><?php foreach ( $instructors as $user ) : ?><option value="<?php echo esc_attr( $user->ID ); ?>" <?php selected( $instructor, $user->ID ); ?>><?php echo esc_html( $user->display_name ); ?></option><?php endforeach; ?></select>
			</td></tr>
			<?php endif; ?>
			<?php if ( self::builder_visible( 'short_desc' ) ) : ?>
			<tr><th><?php esc_html_e( 'Short description', 'skillzversity-lms' ); ?></th><td><textarea name="sv_short_desc" rows="2" class="widefat"><?php echo esc_textarea( $short ); ?></textarea></td></tr>
			<?php endif; ?>
			<?php if ( self::builder_visible( 'what_you_learn' ) ) : ?>
			<tr><th><?php esc_html_e( "What you'll learn (one per line)", 'skillzversity-lms' ); ?></th><td><textarea name="sv_what_you_learn" rows="4" class="widefat"><?php echo esc_textarea( $what ); ?></textarea></td></tr>
			<?php endif; ?>
			<?php if ( self::builder_visible( 'requirements' ) ) : ?>
			<tr><th><?php esc_html_e( 'Requirements (one per line)', 'skillzversity-lms' ); ?></th><td><textarea name="sv_requirements" rows="3" class="widefat"><?php echo esc_textarea( $reqs ); ?></textarea></td></tr>
			<?php endif; ?>
		</table>
		<?php
	}

	public static function curriculum_box( $post ) {
		if ( ! self::builder_visible( 'curriculum' ) ) {
			echo '<p class="description">' . esc_html__( 'The curriculum builder is hidden for your role by the site settings.', 'skillzversity-lms' ) . '</p>';
			return;
		}
		$curriculum = SV_CPT::get_curriculum( $post->ID );
		$lessons = get_posts( array( 'post_type' => 'sv_lesson', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		$quizzes = get_posts( array( 'post_type' => 'sv_quiz', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		$lesson_options = array();
		foreach ( $lessons as $l ) { $lesson_options[] = array( 'id' => $l->ID, 'title' => $l->post_title ); }
		$quiz_options = array();
		foreach ( $quizzes as $q ) { $quiz_options[] = array( 'id' => $q->ID, 'title' => $q->post_title ); }
		?>
		<div id="sv-curriculum-builder" data-curriculum="<?php echo esc_attr( wp_json_encode( $curriculum ) ); ?>" data-lessons="<?php echo esc_attr( wp_json_encode( $lesson_options ) ); ?>" data-quizzes="<?php echo esc_attr( wp_json_encode( $quiz_options ) ); ?>">
			<p class="description"><?php esc_html_e( 'Add topics, then add existing lessons/quizzes or type a new title to create one inline. Save the course to apply.', 'skillzversity-lms' ); ?></p>
			<div data-sv-topics></div>
			<button type="button" class="button" data-sv-add-topic><?php esc_html_e( '+ Add topic', 'skillzversity-lms' ); ?></button>
			<input type="hidden" name="sv_curriculum_json" data-sv-curriculum-json value="<?php echo esc_attr( wp_json_encode( $curriculum ) ); ?>">
		</div>
		<?php
	}

	public static function lesson_settings_box( $post ) {
		wp_nonce_field( 'sv_save_lesson', 'sv_lesson_nonce' );
		$type     = get_post_meta( $post->ID, '_sv_lesson_type', true ) ?: 'video';
		$video    = get_post_meta( $post->ID, '_sv_video_url', true );
		$attachment_url = get_post_meta( $post->ID, '_sv_attachment_url', true );
		$attachment_label = get_post_meta( $post->ID, '_sv_attachment_label', true );
		$duration = (int) get_post_meta( $post->ID, '_sv_duration', true );
		$course_id = (int) get_post_meta( $post->ID, '_sv_course_id', true );
		$courses = get_posts( array( 'post_type' => 'sv_course', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		?>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><td>
				<select name="sv_course_id"><option value="0"><?php esc_html_e( '— Select course —', 'skillzversity-lms' ); ?></option>
				<?php foreach ( $courses as $c ) : ?><option value="<?php echo esc_attr( $c->ID ); ?>" <?php selected( $course_id, $c->ID ); ?>><?php echo esc_html( $c->post_title ); ?></option><?php endforeach; ?></select>
			</td></tr>
			<?php if ( self::builder_visible( 'lesson_type' ) ) : ?>
			<tr><th><?php esc_html_e( 'Lesson type', 'skillzversity-lms' ); ?></th><td>
				<select name="sv_lesson_type"><option value="video" <?php selected( $type, 'video' ); ?>><?php esc_html_e( 'Video', 'skillzversity-lms' ); ?></option><option value="text" <?php selected( $type, 'text' ); ?>><?php esc_html_e( 'Text only', 'skillzversity-lms' ); ?></option><option value="embed" <?php selected( $type, 'embed' ); ?>><?php esc_html_e( 'Embedded (iframe URL)', 'skillzversity-lms' ); ?></option><option value="shortcode" <?php selected( $type, 'shortcode' ); ?>><?php esc_html_e( 'Shortcode', 'skillzversity-lms' ); ?></option></select>
			</td></tr>
			<?php endif; ?>
			<?php if ( self::builder_visible( 'lesson_video' ) ) : ?>
			<tr><th><?php esc_html_e( 'Video URL', 'skillzversity-lms' ); ?></th><td><input type="text" name="sv_video_url" value="<?php echo esc_attr( $video ); ?>" class="widefat" placeholder="https://www.youtube.com/watch?v=…"><p class="description"><?php esc_html_e( 'YouTube, Vimeo or direct .mp4 link. For Shortcode type, paste the shortcode here.', 'skillzversity-lms' ); ?></p></td></tr>
			<?php endif; ?>
			<?php if ( self::builder_visible( 'lesson_attach' ) ) : ?>
			<tr><th><?php esc_html_e( 'Attachment URL', 'skillzversity-lms' ); ?></th><td><input type="url" name="sv_attachment_url" value="<?php echo esc_attr( $attachment_url ); ?>" class="widefat" placeholder="https://…/worksheet.pdf"><p class="description"><?php esc_html_e( 'Optional downloadable file shown under the lesson.', 'skillzversity-lms' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'Attachment label', 'skillzversity-lms' ); ?></th><td><input type="text" name="sv_attachment_label" value="<?php echo esc_attr( $attachment_label ); ?>" class="widefat" placeholder="<?php esc_attr_e( 'Lesson attachment', 'skillzversity-lms' ); ?>"></td></tr>
			<?php endif; ?>
			<tr><th><?php esc_html_e( 'Duration (minutes)', 'skillzversity-lms' ); ?></th><td><input type="number" name="sv_duration" value="<?php echo esc_attr( $duration ); ?>" min="0"></td></tr>
		</table>
		<?php
	}

	public static function quiz_settings_box( $post ) {
		wp_nonce_field( 'sv_save_quiz', 'sv_quiz_nonce' );
		if ( ! self::builder_visible( 'quiz_builder' ) ) {
			echo '<p class="description">' . esc_html__( 'The quiz builder is hidden for your role by the site settings.', 'skillzversity-lms' ) . '</p>';
			return;
		}
		$pass      = (int) get_post_meta( $post->ID, '_sv_pass_percent', true ) ?: 70;
		$time_limit = (int) get_post_meta( $post->ID, '_sv_time_limit', true );
		$attempt_limit = (int) get_post_meta( $post->ID, '_sv_attempt_limit', true );
		$course_id = (int) get_post_meta( $post->ID, '_sv_course_id', true );
		$questions = SV_CPT::get_questions( $post->ID );
		$courses = get_posts( array( 'post_type' => 'sv_course', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		?>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><td>
				<select name="sv_course_id"><option value="0"><?php esc_html_e( '— Select course —', 'skillzversity-lms' ); ?></option>
				<?php foreach ( $courses as $c ) : ?><option value="<?php echo esc_attr( $c->ID ); ?>" <?php selected( $course_id, $c->ID ); ?>><?php echo esc_html( $c->post_title ); ?></option><?php endforeach; ?></select>
			</td></tr>
			<tr><th><?php esc_html_e( 'Pass percent', 'skillzversity-lms' ); ?></th><td><input type="number" name="sv_pass_percent" value="<?php echo esc_attr( $pass ); ?>" min="1" max="100"></td></tr>
			<tr><th><?php esc_html_e( 'Time limit (minutes)', 'skillzversity-lms' ); ?></th><td><input type="number" name="sv_time_limit" value="<?php echo esc_attr( $time_limit ); ?>" min="0"><p class="description"><?php esc_html_e( '0 = no time limit. When time expires, the quiz settings decide auto-submit or abandon.', 'skillzversity-lms' ); ?></p></td></tr>
			<tr><th><?php esc_html_e( 'Attempt limit', 'skillzversity-lms' ); ?></th><td><input type="number" name="sv_attempt_limit" value="<?php echo esc_attr( $attempt_limit ); ?>" min="0"><p class="description"><?php esc_html_e( '0 = use the global quiz attempt limit from Settings.', 'skillzversity-lms' ); ?></p></td></tr>
		</table>
		<div id="sv-quiz-builder" data-questions="<?php echo esc_attr( wp_json_encode( $questions ) ); ?>">
			<h3><?php esc_html_e( 'Questions', 'skillzversity-lms' ); ?></h3>
			<div data-sv-questions></div>
			<button type="button" class="button" data-sv-add-question><?php esc_html_e( '+ Add question', 'skillzversity-lms' ); ?></button>
			<?php if ( SV_AI::is_available() ) : ?>
				<button type="button" class="button" data-sv-ai-quiz><?php esc_html_e( '🤖 Generate with AI (from course lesson)', 'skillzversity-lms' ); ?></button>
				<span class="description" data-sv-ai-quiz-msg></span>
			<?php endif; ?>
			<input type="hidden" name="sv_questions_json" data-sv-questions-json value="<?php echo esc_attr( wp_json_encode( $questions ) ); ?>">
		</div>
		<?php
	}

	// ---------------------------------------------------------------------
	// Saves
	// ---------------------------------------------------------------------

	private static function can_save( $post_id, $nonce_field, $nonce_action ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return false;
		}
		if ( ! isset( $_POST[ $nonce_field ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ $nonce_field ] ) ), $nonce_action ) ) {
			return false;
		}
		return current_user_can( 'edit_post', $post_id );
	}

	public static function save_course( $post_id, $post ) {
		if ( ! self::can_save( $post_id, 'sv_course_nonce', 'sv_save_course' ) ) {
			return;
		}
		// Builder matrix: hidden fields are not saved (existing values stand).
		$product_id = (int) get_post_meta( $post_id, '_sv_product_id', true );
		if ( self::builder_visible( 'price' ) && isset( $_POST['sv_price_type'] ) ) {
			$price_type = $_POST['sv_price_type'] === 'paid' ? 'paid' : 'free'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared strictly.
			$product_id = isset( $_POST['sv_product_id'] ) ? absint( $_POST['sv_product_id'] ) : 0;
			update_post_meta( $post_id, '_sv_price_type', $price_type );
			update_post_meta( $post_id, '_sv_product_id', $product_id );
		}
		if ( self::builder_visible( 'level' ) && isset( $_POST['sv_level'] ) ) {
			update_post_meta( $post_id, '_sv_level', sanitize_key( wp_unslash( $_POST['sv_level'] ) ) );
		}
		if ( self::builder_visible( 'instructor' ) && isset( $_POST['sv_instructor_id'] ) ) {
			update_post_meta( $post_id, '_sv_instructor_id', absint( $_POST['sv_instructor_id'] ) );
		}
		if ( self::builder_visible( 'short_desc' ) && isset( $_POST['sv_short_desc'] ) ) {
			update_post_meta( $post_id, '_sv_short_desc', sanitize_textarea_field( wp_unslash( $_POST['sv_short_desc'] ) ) );
		}
		if ( self::builder_visible( 'what_you_learn' ) && isset( $_POST['sv_what_you_learn'] ) ) {
			update_post_meta( $post_id, '_sv_what_you_learn', sanitize_textarea_field( wp_unslash( $_POST['sv_what_you_learn'] ) ) );
		}
		if ( self::builder_visible( 'requirements' ) && isset( $_POST['sv_requirements'] ) ) {
			update_post_meta( $post_id, '_sv_requirements', sanitize_textarea_field( wp_unslash( $_POST['sv_requirements'] ) ) );
		}
		if ( $product_id ) {
			update_post_meta( $product_id, '_sv_course_id', $post_id );
		}

		// Curriculum (may contain inline new items with id 0 + new_title).
		if ( self::builder_visible( 'curriculum' ) && isset( $_POST['sv_curriculum_json'] ) ) {
			$decoded = json_decode( wp_unslash( $_POST['sv_curriculum_json'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( is_array( $decoded ) ) {
				foreach ( $decoded as $ti => $topic ) {
					foreach ( (array) ( $topic['items'] ?? array() ) as $ii => $item ) {
						$id = absint( $item['id'] ?? 0 );
						if ( ! $id && ! empty( $item['new_title'] ) ) {
							$type = ( $item['type'] ?? 'lesson' ) === 'quiz' ? 'sv_quiz' : 'sv_lesson';
							$new_id = wp_insert_post( array(
								'post_type'   => $type,
								'post_status' => 'draft',
								'post_title'  => sanitize_text_field( $item['new_title'] ),
								'post_author' => get_current_user_id(),
							) );
							if ( $new_id && ! is_wp_error( $new_id ) ) {
								$decoded[ $ti ]['items'][ $ii ]['id'] = $new_id;
								if ( $type === 'sv_quiz' ) {
									update_post_meta( $new_id, '_sv_pass_percent', 70 );
									update_post_meta( $new_id, '_sv_questions', wp_json_encode( array() ) );
								} else {
									update_post_meta( $new_id, '_sv_lesson_type', 'text' );
								}
							}
						}
					}
				}
				SV_CPT::save_curriculum( $post_id, $decoded );
			}
		}
	}

	public static function save_lesson( $post_id, $post ) {
		if ( ! self::can_save( $post_id, 'sv_lesson_nonce', 'sv_save_lesson' ) ) {
			return;
		}
		update_post_meta( $post_id, '_sv_course_id', isset( $_POST['sv_course_id'] ) ? absint( $_POST['sv_course_id'] ) : 0 );
		if ( self::builder_visible( 'lesson_type' ) && isset( $_POST['sv_lesson_type'] ) ) {
			$lesson_type = sanitize_key( wp_unslash( $_POST['sv_lesson_type'] ) );
			update_post_meta( $post_id, '_sv_lesson_type', in_array( $lesson_type, array( 'video', 'text', 'embed', 'shortcode' ), true ) ? $lesson_type : 'video' );
		}
		if ( self::builder_visible( 'lesson_video' ) && isset( $_POST['sv_video_url'] ) ) {
			$video_value = sanitize_text_field( wp_unslash( $_POST['sv_video_url'] ) );
			// Shortcode lessons store bracketed text; everything else is a URL.
			update_post_meta( $post_id, '_sv_video_url', false !== strpos( $video_value, '[' ) ? $video_value : esc_url_raw( $video_value ) );
		}
		if ( self::builder_visible( 'lesson_attach' ) && isset( $_POST['sv_attachment_url'] ) ) {
			update_post_meta( $post_id, '_sv_attachment_url', esc_url_raw( wp_unslash( $_POST['sv_attachment_url'] ) ) );
			update_post_meta( $post_id, '_sv_attachment_label', isset( $_POST['sv_attachment_label'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_attachment_label'] ) ) : '' );
		}
		update_post_meta( $post_id, '_sv_duration', isset( $_POST['sv_duration'] ) ? absint( $_POST['sv_duration'] ) : 0 );
		// Content changed: drop cached AI summaries.
		delete_post_meta( $post_id, '_sv_ai_summary' );
		delete_post_meta( $post_id, '_sv_ai_explain' );
	}

	public static function save_quiz( $post_id, $post ) {
		if ( ! self::can_save( $post_id, 'sv_quiz_nonce', 'sv_save_quiz' ) ) {
			return;
		}
		if ( ! self::builder_visible( 'quiz_builder' ) ) {
			return;
		}
		update_post_meta( $post_id, '_sv_course_id', isset( $_POST['sv_course_id'] ) ? absint( $_POST['sv_course_id'] ) : 0 );
		$pass = isset( $_POST['sv_pass_percent'] ) ? absint( $_POST['sv_pass_percent'] ) : 70;
		update_post_meta( $post_id, '_sv_pass_percent', max( 1, min( 100, $pass ) ) );
		update_post_meta( $post_id, '_sv_time_limit', isset( $_POST['sv_time_limit'] ) ? absint( $_POST['sv_time_limit'] ) : 0 );
		update_post_meta( $post_id, '_sv_attempt_limit', isset( $_POST['sv_attempt_limit'] ) ? absint( $_POST['sv_attempt_limit'] ) : 0 );
		if ( isset( $_POST['sv_questions_json'] ) ) {
			$decoded = json_decode( wp_unslash( $_POST['sv_questions_json'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$clean = SV_CPT::sanitize_questions( is_array( $decoded ) ? $decoded : array() );
			update_post_meta( $post_id, '_sv_questions', wp_json_encode( $clean ) );
		}
	}

	public static function course_columns( $columns ) {
		$columns['sv_students'] = __( 'Students', 'skillzversity-lms' );
		$columns['sv_price']    = __( 'Price type', 'skillzversity-lms' );
		return $columns;
	}

	public static function course_column_content( $column, $post_id ) {
		if ( $column === 'sv_students' ) {
			echo esc_html( SV_Enrollment::student_count( $post_id ) );
		}
		if ( $column === 'sv_price' ) {
			echo esc_html( ucfirst( SV_Enrollment::price_type( $post_id ) ) );
		}
	}
}
