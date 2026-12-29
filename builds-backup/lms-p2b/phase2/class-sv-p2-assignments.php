<?php
/**
 * Phase 2B — Assignments.
 *
 * A lesson becomes an assignment when _sv_lesson_type = 'assignment'
 * (set in the "Assignment" meta box; saved after SV_Admin::save_lesson,
 * which only knows video/text).
 *
 * Lesson meta:
 *  _sv_p2_assign_instructions, _sv_p2_assign_due (datetime),
 *  _sv_p2_assign_max_mb, _sv_p2_assign_types (csv extensions),
 *  _sv_p2_assign_pass (percent), _sv_p2_assign_allow_text,
 *  _sv_p2_assign_allow_file.
 *
 * Submissions: sv_assignment_submissions (one row per student+lesson,
 * resubmittable until graded). Passing marks the lesson complete via
 * SV_Progress::mark_complete(). Manual "Mark complete" is blocked for
 * assignment lessons by SV_P2B_Core guards.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Assignments {

	public static function register() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_boxes' ) );
		add_action( 'save_post_sv_lesson', array( __CLASS__, 'save_lesson' ), 20, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 30 );
		add_action( 'admin_post_sv_p2_grade_assignment', array( __CLASS__, 'handle_grade' ) );
		add_shortcode( 'sv_p2_grading_queue', array( __CLASS__, 'grading_shortcode' ) );
	}

	// ---------------------------------------------------------------------
	// Lesson config
	// ---------------------------------------------------------------------

	public static function is_assignment( $lesson_id ) {
		return get_post_meta( $lesson_id, '_sv_lesson_type', true ) === 'assignment';
	}

	public static function config( $lesson_id ) {
		$types = (string) get_post_meta( $lesson_id, '_sv_p2_assign_types', true );
		$types = $types ? array_filter( array_map( 'sanitize_key', explode( ',', $types ) ) ) : array( 'pdf', 'doc', 'docx', 'txt', 'zip', 'png', 'jpg', 'jpeg' );
		$instructions = (string) get_post_meta( $lesson_id, '_sv_p2_assign_instructions', true );
		if ( '' === $instructions ) {
			$instructions = (string) get_post_field( 'post_content', $lesson_id );
		}
		$due = (string) get_post_meta( $lesson_id, '_sv_p2_assign_due', true );
		return array(
			'instructions' => $instructions,
			'due'          => $due,
			'due_ts'       => $due ? strtotime( $due ) : null,
			'max_mb'       => max( 1, (int) ( get_post_meta( $lesson_id, '_sv_p2_assign_max_mb', true ) ?: 10 ) ),
			'types'        => array_values( $types ),
			'pass_mark'    => max( 1, min( 100, (int) ( get_post_meta( $lesson_id, '_sv_p2_assign_pass', true ) ?: 50 ) ) ),
			'allow_text'   => get_post_meta( $lesson_id, '_sv_p2_assign_allow_text', true ) !== '0',
			'allow_file'   => get_post_meta( $lesson_id, '_sv_p2_assign_allow_file', true ) !== '0',
		);
	}

	// ---------------------------------------------------------------------
	// Submissions
	// ---------------------------------------------------------------------

	public static function get_submission( $user_id, $lesson_id ) {
		global $wpdb;
		$table = SV_DB::table( 'assignment_submissions' );
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE user_id = %d AND lesson_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id, (int) $lesson_id
		) );
	}

	public static function has_passed( $user_id, $lesson_id ) {
		$row = self::get_submission( $user_id, $lesson_id );
		return $row && $row->status === 'graded' && (int) $row->passed === 1;
	}

	public static function ungraded_count( $user_id ) {
		global $wpdb;
		$table = SV_DB::table( 'assignment_submissions' );
		if ( user_can( $user_id, 'manage_options' ) ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'submitted'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$course_ids = array_map( function ( $c ) { return $c->ID; }, SV_P2B_Core::manageable_courses( $user_id ) );
		if ( ! $course_ids ) {
			return 0;
		}
		$in = implode( ',', array_map( 'intval', $course_ids ) );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'submitted' AND course_id IN ({$in})" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Submit (or resubmit) an assignment.
	 *
	 * @param array|null $file $_FILES-style entry or null.
	 * @return array|WP_Error submission payload
	 */
	public static function submit( $user_id, $lesson_id, $body_text = '', $file = null ) {
		$lesson = get_post( $lesson_id );
		if ( ! $lesson || $lesson->post_type !== 'sv_lesson' || ! self::is_assignment( $lesson_id ) ) {
			return new WP_Error( 'sv_p2_not_assignment', __( 'This lesson is not an assignment.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}
		if ( ! SV_Enrollment::can_access_item( $user_id, $lesson_id ) ) {
			return SV_P2B_Core::forbidden( __( 'You must be enrolled to submit this assignment.', 'skillzversity-lms' ) );
		}
		$lock = SV_P2B_Core::completion_allowed( $user_id, $lesson_id );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$config   = self::config( $lesson_id );
		$existing = self::get_submission( $user_id, $lesson_id );
		if ( $existing && $existing->status === 'graded' ) {
			return new WP_Error( 'sv_p2_already_graded', __( 'This assignment has been graded and can no longer be changed.', 'skillzversity-lms' ), array( 'status' => 403 ) );
		}

		$body_text = sanitize_textarea_field( (string) $body_text );
		$has_file  = $file && ! empty( $file['tmp_name'] ) && (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) !== UPLOAD_ERR_NO_FILE;

		if ( ! $config['allow_text'] ) {
			$body_text = '';
		}
		if ( $has_file && ! $config['allow_file'] ) {
			return new WP_Error( 'sv_p2_file_not_allowed', __( 'File uploads are not allowed for this assignment.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}
		if ( '' === $body_text && ! $has_file && ! ( $existing && $existing->file_path ) ) {
			return new WP_Error( 'sv_p2_empty_submission', __( 'Write an answer or attach a file before submitting.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}

		$file_path = $existing ? $existing->file_path : '';
		$file_name = $existing ? $existing->file_name : '';
		$file_size = $existing ? (int) $existing->file_size : 0;

		if ( $has_file ) {
			$stored = self::store_file( $user_id, $lesson_id, $file, $config );
			if ( is_wp_error( $stored ) ) {
				return $stored;
			}
			if ( $file_path ) {
				self::delete_stored_file( $file_path );
			}
			$file_path = $stored['path'];
			$file_name = $stored['name'];
			$file_size = $stored['size'];
		}

		global $wpdb;
		$table     = SV_DB::table( 'assignment_submissions' );
		$course_id = SV_CPT::item_course_id( $lesson_id );
		$now       = current_time( 'mysql' );
		$data = array(
			'lesson_id'    => (int) $lesson_id,
			'course_id'    => (int) $course_id,
			'user_id'      => (int) $user_id,
			'body'         => $body_text,
			'file_path'    => $file_path,
			'file_name'    => $file_name,
			'file_size'    => $file_size,
			'status'       => 'submitted',
			'submitted_at' => $now,
			'updated_at'   => $now,
		);
		$formats = array( '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s' );
		if ( $existing ) {
			$wpdb->update( $table, $data, array( 'id' => (int) $existing->id ), $formats, array( '%d' ) );
			$id = (int) $existing->id;
		} else {
			$wpdb->insert( $table, $data, $formats );
			$id = (int) $wpdb->insert_id;
		}
		do_action( 'sv_p2_assignment_submitted', $id, $user_id, $lesson_id );
		return self::payload( self::get_submission( $user_id, $lesson_id ) );
	}

	private static function store_file( $user_id, $lesson_id, $file, $config ) {
		if ( (int) $file['error'] !== UPLOAD_ERR_OK ) {
			return new WP_Error( 'sv_p2_upload_failed', __( 'The file upload failed. Please try again.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}
		$max_bytes = $config['max_mb'] * MB_IN_BYTES;
		if ( (int) $file['size'] > $max_bytes ) {
			return new WP_Error( 'sv_p2_file_too_large', sprintf( __( 'File is too large. Maximum size is %d MB.', 'skillzversity-lms' ), $config['max_mb'] ), array( 'status' => 400 ) );
		}
		$ext = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, $config['types'], true ) ) {
			return new WP_Error( 'sv_p2_file_type', sprintf( __( 'That file type is not allowed. Allowed: %s', 'skillzversity-lms' ), implode( ', ', $config['types'] ) ), array( 'status' => 400 ) );
		}
		$check = wp_check_filetype_and_ext( $file['tmp_name'], (string) $file['name'] );
		if ( empty( $check['ext'] ) ) {
			return new WP_Error( 'sv_p2_file_type', __( 'That file type is not allowed.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}

		$course_id = SV_CPT::item_course_id( $lesson_id );
		$uploads   = wp_upload_dir();
		$subdir    = '/sv-assignments/' . (int) $course_id . '/' . (int) $lesson_id . '/' . (int) $user_id;
		$dir       = $uploads['basedir'] . $subdir;
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'sv_p2_upload_failed', __( 'Could not create the upload folder.', 'skillzversity-lms' ), array( 'status' => 500 ) );
		}
		// Protect the tree: no directory listing, no script execution.
		$root = $uploads['basedir'] . '/sv-assignments';
		if ( ! file_exists( $root . '/index.php' ) ) {
			file_put_contents( $root . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! file_exists( $root . '/.htaccess' ) ) {
			file_put_contents( $root . '/.htaccess', "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar|cgi|pl|asp|aspx|shtml)$\">\n  Require all denied\n</FilesMatch>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}

		$safe_name = sanitize_file_name( (string) $file['name'] );
		$unique    = wp_unique_filename( $dir, $safe_name );
		$dest      = $dir . '/' . $unique;
		$moved     = is_uploaded_file( $file['tmp_name'] )
			? move_uploaded_file( $file['tmp_name'], $dest ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_move_uploaded_file
			: rename( $file['tmp_name'], $dest ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rename
		if ( ! $moved ) {
			return new WP_Error( 'sv_p2_upload_failed', __( 'Could not save the uploaded file.', 'skillzversity-lms' ), array( 'status' => 500 ) );
		}
		return array(
			'path' => $subdir . '/' . $unique,
			'name' => $safe_name,
			'size' => (int) filesize( $dest ),
		);
	}

	private static function delete_stored_file( $relative_path ) {
		$uploads = wp_upload_dir();
		$full    = $uploads['basedir'] . $relative_path;
		if ( $relative_path && strpos( $relative_path, '/sv-assignments/' ) === 0 && file_exists( $full ) ) {
			unlink( $full ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink
		}
	}

	public static function file_url( $row ) {
		if ( ! $row || ! $row->file_path ) {
			return '';
		}
		$uploads = wp_upload_dir();
		return $uploads['baseurl'] . $row->file_path;
	}

	/**
	 * Grade a submission. Passing marks the lesson complete; failing after a
	 * previous pass removes the completion.
	 *
	 * @return array|WP_Error
	 */
	public static function grade( $grader_id, $submission_id, $score, $feedback = '', $passed = null ) {
		global $wpdb;
		$table = SV_DB::table( 'assignment_submissions' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $submission_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return new WP_Error( 'sv_p2_not_found', __( 'Submission not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		if ( ! SV_P2B_Core::can_manage_course( $grader_id, $row->course_id ) ) {
			return SV_P2B_Core::forbidden( __( 'Only the course instructor can grade this submission.', 'skillzversity-lms' ) );
		}
		$score  = max( 0, min( 100, (float) $score ) );
		$config = self::config( $row->lesson_id );
		if ( null === $passed ) {
			$passed = $score >= $config['pass_mark'];
		}
		$passed = (bool) $passed;
		$was_passed = $row->status === 'graded' && (int) $row->passed === 1;

		$wpdb->update( $table, array(
			'status'    => 'graded',
			'score'     => $score,
			'passed'    => $passed ? 1 : 0,
			'feedback'  => sanitize_textarea_field( (string) $feedback ),
			'graded_by' => (int) $grader_id,
			'graded_at' => current_time( 'mysql' ),
			'updated_at' => current_time( 'mysql' ),
		), array( 'id' => (int) $row->id ), array( '%s', '%f', '%d', '%s', '%d', '%s', '%s' ), array( '%d' ) );

		$progress = null;
		if ( $passed ) {
			$progress = SV_Progress::mark_complete( (int) $row->user_id, (int) $row->lesson_id );
		} elseif ( $was_passed ) {
			SV_P2B_Core::uncomplete_item( (int) $row->user_id, (int) $row->lesson_id );
		}
		do_action( 'sv_p2_assignment_graded', (int) $row->id, $grader_id, $passed );

		$fresh = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out = self::payload( $fresh );
		$out['progress'] = is_wp_error( $progress ) ? null : $progress;
		return $out;
	}

	public static function queue( $user_id, $course_id = 0, $status = 'submitted', $limit = 100 ) {
		global $wpdb;
		$table = SV_DB::table( 'assignment_submissions' );
		$where = array( '1=1' );
		$args  = array();
		if ( ! user_can( $user_id, 'manage_options' ) ) {
			$course_ids = array_map( function ( $c ) { return $c->ID; }, SV_P2B_Core::manageable_courses( $user_id ) );
			if ( ! $course_ids ) {
				return array();
			}
			$where[] = 'course_id IN (' . implode( ',', array_map( 'intval', $course_ids ) ) . ')';
		}
		if ( $course_id ) {
			$where[] = 'course_id = %d';
			$args[]  = (int) $course_id;
		}
		if ( $status ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}
		$args[] = (int) $limit;
		$sql = "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY submitted_at ASC LIMIT %d'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function payload( $row ) {
		if ( ! $row ) {
			return null;
		}
		$config = self::config( $row->lesson_id );
		return array(
			'id'           => (int) $row->id,
			'lesson_id'    => (int) $row->lesson_id,
			'lesson_title' => get_the_title( $row->lesson_id ),
			'course_id'    => (int) $row->course_id,
			'course_title' => get_the_title( $row->course_id ),
			'user_id'      => (int) $row->user_id,
			'student'      => SV_P2B_Core::avatar_name( $row->user_id ),
			'body'         => (string) $row->body,
			'file_name'    => $row->file_name,
			'file_url'     => self::file_url( $row ),
			'file_size'    => (int) $row->file_size,
			'status'       => $row->status,
			'score'        => $row->score === null ? null : (float) $row->score,
			'passed'       => $row->passed === null ? null : (bool) $row->passed,
			'feedback'     => (string) $row->feedback,
			'submitted_at' => $row->submitted_at,
			'graded_at'    => $row->graded_at,
			'late'         => $config['due_ts'] ? strtotime( $row->submitted_at ) > $config['due_ts'] : false,
			'pass_mark'    => $config['pass_mark'],
		);
	}

	// ---------------------------------------------------------------------
	// REST
	// ---------------------------------------------------------------------

	public static function register_routes() {
		register_rest_route( 'sv-lms/v1', '/assignments/submit', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_submit' ),
			'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
			'args'                => array(
				'lesson_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
				'body'      => array( 'sanitize_callback' => 'sanitize_textarea_field' ),
			),
		) );
		register_rest_route( 'sv-lms/v1', '/assignments/mine', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'rest_mine' ),
			'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
			'args'                => array( 'lesson_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ) ),
		) );
		register_rest_route( 'sv-lms/v1', '/assignments/queue', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'rest_queue' ),
			'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
			'args'                => array(
				'course_id' => array( 'sanitize_callback' => 'absint' ),
				'status'    => array( 'sanitize_callback' => 'sanitize_key' ),
			),
		) );
		register_rest_route( 'sv-lms/v1', '/assignments/grade', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_grade' ),
			'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
			'args'                => array(
				'submission_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
				'score'         => array( 'required' => true ),
				'feedback'      => array( 'sanitize_callback' => 'sanitize_textarea_field' ),
				'passed'        => array( 'sanitize_callback' => 'rest_sanitize_boolean' ),
			),
		) );
	}

	public static function rest_submit( $request ) {
		$files  = $request->get_file_params();
		$file   = isset( $files['file'] ) ? $files['file'] : null;
		$result = self::submit( get_current_user_id(), (int) $request['lesson_id'], (string) ( $request['body'] ?? '' ), $file );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'submission' => $result, 'message' => __( 'Assignment submitted.', 'skillzversity-lms' ) ) );
	}

	public static function rest_mine( $request ) {
		$lesson_id = (int) $request['lesson_id'];
		$user_id   = get_current_user_id();
		if ( ! SV_Enrollment::can_access_item( $user_id, $lesson_id ) ) {
			return SV_P2B_Core::forbidden();
		}
		$row = self::get_submission( $user_id, $lesson_id );
		return rest_ensure_response( array(
			'config'     => self::config( $lesson_id ),
			'submission' => self::payload( $row ),
			'completed'  => SV_Progress::is_item_completed( $user_id, $lesson_id ),
		) );
	}

	public static function rest_queue( $request ) {
		$user_id = get_current_user_id();
		if ( ! SV_P2B_Core::is_instructor_user( $user_id ) ) {
			return SV_P2B_Core::forbidden();
		}
		$rows = self::queue( $user_id, (int) ( $request['course_id'] ?? 0 ), sanitize_key( $request['status'] ?? 'submitted' ) );
		return rest_ensure_response( array( 'submissions' => array_map( array( __CLASS__, 'payload' ), (array) $rows ) ) );
	}

	public static function rest_grade( $request ) {
		$passed = $request->has_param( 'passed' ) ? (bool) $request['passed'] : null;
		$result = self::grade( get_current_user_id(), (int) $request['submission_id'], $request['score'], (string) ( $request['feedback'] ?? '' ), $passed );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'submission' => $result, 'message' => __( 'Grade saved.', 'skillzversity-lms' ) ) );
	}

	// ---------------------------------------------------------------------
	// Player rendering
	// ---------------------------------------------------------------------

	public static function render_panel( $lesson_id, $user_id ) {
		$config = self::config( $lesson_id );
		$row    = self::get_submission( $user_id, $lesson_id );
		$graded = $row && $row->status === 'graded';
		ob_start();
		?>
		<section class="sv-p2-assignment" data-sv-p2-assignment data-lesson="<?php echo esc_attr( $lesson_id ); ?>" aria-label="<?php esc_attr_e( 'Assignment', 'skillzversity-lms' ); ?>">
			<h3><?php esc_html_e( 'Assignment', 'skillzversity-lms' ); ?></h3>
			<?php if ( $config['due_ts'] ) : ?>
				<p class="sv-p2-assignment__due"><?php echo esc_html( sprintf( __( 'Due: %s', 'skillzversity-lms' ), date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $config['due_ts'] ) ) ); ?><?php echo time() > $config['due_ts'] ? ' · <span class="sv-p2-late">' . esc_html__( 'Past due (late submissions still accepted)', 'skillzversity-lms' ) . '</span>' : ''; ?></p>
			<?php endif; ?>
			<div class="sv-p2-assignment__instructions"><?php echo wp_kses_post( wpautop( $config['instructions'] ) ); ?></div>
			<p class="sv-muted"><?php echo esc_html( sprintf( __( 'Pass mark: %1$d%% · Max file size: %2$d MB · Allowed files: %3$s', 'skillzversity-lms' ), $config['pass_mark'], $config['max_mb'], implode( ', ', $config['types'] ) ) ); ?></p>

			<?php if ( $row ) : ?>
				<div class="sv-p2-assignment__status" data-sv-p2-assignment-status>
					<?php if ( $graded ) : ?>
						<p><strong><?php echo esc_html( sprintf( __( 'Score: %s%%', 'skillzversity-lms' ), number_format_i18n( (float) $row->score, 0 ) ) ); ?></strong>
						· <?php echo (int) $row->passed === 1 ? '✅ ' . esc_html__( 'Passed — lesson complete', 'skillzversity-lms' ) : '❌ ' . esc_html__( 'Not passed yet', 'skillzversity-lms' ); ?></p>
						<?php if ( $row->feedback ) : ?><div class="sv-p2-feedback"><strong><?php esc_html_e( 'Instructor feedback', 'skillzversity-lms' ); ?>:</strong> <?php echo wp_kses_post( wpautop( $row->feedback ) ); ?></div><?php endif; ?>
					<?php else : ?>
						<p><?php echo esc_html( sprintf( __( 'Submitted on %s — awaiting grading. You can update your submission until it is graded.', 'skillzversity-lms' ), date_i18n( get_option( 'date_format' ), strtotime( $row->submitted_at ) ) ) ); ?></p>
					<?php endif; ?>
					<?php if ( $row->file_name ) : ?>
						<p><?php esc_html_e( 'Attached file:', 'skillzversity-lms' ); ?> <a href="<?php echo esc_url( self::file_url( $row ) ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $row->file_name ); ?></a> (<?php echo esc_html( size_format( (int) $row->file_size ) ); ?>)</p>
					<?php endif; ?>
				</div>
			<?php endif; ?>

			<?php if ( ! $graded ) : ?>
				<form class="sv-p2-assignment__form" data-sv-p2-assignment-form enctype="multipart/form-data">
					<?php if ( $config['allow_text'] ) : ?>
						<label class="sv-field"><span><?php esc_html_e( 'Your answer', 'skillzversity-lms' ); ?></span>
							<textarea name="body" rows="6" placeholder="<?php esc_attr_e( 'Write your answer…', 'skillzversity-lms' ); ?>"><?php echo esc_textarea( $row ? $row->body : '' ); ?></textarea>
						</label>
					<?php endif; ?>
					<?php if ( $config['allow_file'] ) : ?>
						<label class="sv-field"><span><?php esc_html_e( 'Attach a file', 'skillzversity-lms' ); ?></span>
							<input type="file" name="file" accept="<?php echo esc_attr( '.' . implode( ',.', $config['types'] ) ); ?>">
						</label>
					<?php endif; ?>
					<button type="submit" class="sv-btn sv-btn--primary"><?php echo $row ? esc_html__( 'Update submission', 'skillzversity-lms' ) : esc_html__( 'Submit assignment', 'skillzversity-lms' ); ?></button>
					<p class="sv-p2-msg" data-sv-p2-assignment-msg role="status" aria-live="polite"></p>
				</form>
			<?php endif; ?>
		</section>
		<?php
		return ob_get_clean();
	}

	// ---------------------------------------------------------------------
	// Instructor grading (shortcode + admin)
	// ---------------------------------------------------------------------

	/** [sv_p2_grading_queue course_id=""] frontend instructor grading. */
	public static function grading_shortcode( $atts ) {
		SV_P2B_Core::enqueue();
		if ( ! is_user_logged_in() || ! SV_P2B_Core::is_instructor_user( get_current_user_id() ) ) {
			return '<p>' . esc_html__( 'Instructor access required.', 'skillzversity-lms' ) . '</p>';
		}
		$atts = shortcode_atts( array( 'course_id' => 0, 'status' => 'submitted' ), $atts, 'sv_p2_grading_queue' );
		$rows = self::queue( get_current_user_id(), (int) $atts['course_id'], sanitize_key( $atts['status'] ) );
		ob_start();
		?>
		<section class="sv-p2-grading" data-sv-p2-grading aria-label="<?php esc_attr_e( 'Assignment grading queue', 'skillzversity-lms' ); ?>">
			<h3><?php esc_html_e( 'Assignment grading queue', 'skillzversity-lms' ); ?></h3>
			<?php if ( empty( $rows ) ) : ?>
				<p><?php esc_html_e( 'Nothing waiting for grading. 🎉', 'skillzversity-lms' ); ?></p>
			<?php endif; ?>
			<?php foreach ( (array) $rows as $row ) : $p = self::payload( $row ); ?>
				<article class="sv-p2-submission" data-submission="<?php echo esc_attr( $row->id ); ?>">
					<p><strong><?php echo esc_html( $p['student'] ); ?></strong> · <?php echo esc_html( $p['course_title'] ); ?> · <?php echo esc_html( $p['lesson_title'] ); ?>
					<span class="sv-muted">· <?php echo esc_html( $row->submitted_at ); ?><?php echo $p['late'] ? ' · ' . esc_html__( 'Late', 'skillzversity-lms' ) : ''; ?></span></p>
					<?php if ( $row->body ) : ?><div class="sv-p2-submission__body"><?php echo wp_kses_post( wpautop( $row->body ) ); ?></div><?php endif; ?>
					<?php if ( $row->file_name ) : ?><p><a href="<?php echo esc_url( $p['file_url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $row->file_name ); ?></a></p><?php endif; ?>
					<form data-sv-p2-grade-form>
						<input type="hidden" name="submission_id" value="<?php echo esc_attr( $row->id ); ?>">
						<label><?php esc_html_e( 'Score %', 'skillzversity-lms' ); ?> <input type="number" name="score" min="0" max="100" step="0.5" required></label>
						<label><?php esc_html_e( 'Feedback', 'skillzversity-lms' ); ?> <input type="text" name="feedback"></label>
						<button type="submit" class="sv-btn sv-btn--primary sv-btn--sm"><?php esc_html_e( 'Save grade', 'skillzversity-lms' ); ?></button>
						<span class="sv-p2-msg" role="status" aria-live="polite"></span>
					</form>
				</article>
			<?php endforeach; ?>
		</section>
		<?php
		return ob_get_clean();
	}

	public static function admin_menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Assignment Grading', 'skillzversity-lms' ), __( 'Assignment Grading', 'skillzversity-lms' ), 'sv_manage_courses', 'sv-p2-grading', array( __CLASS__, 'admin_page' ) );
	}

	public static function admin_page() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$user_id   = get_current_user_id();
		$courses   = SV_P2B_Core::manageable_courses( $user_id );
		$course_id = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status    = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'submitted'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $status, array( 'submitted', 'graded', '' ), true ) ) {
			$status = 'submitted';
		}
		$rows = self::queue( $user_id, $course_id, $status );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Assignment Grading', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2B_Core::admin_notice(); ?>
			<form method="get" style="margin:12px 0;display:flex;gap:8px;align-items:end;">
				<input type="hidden" name="page" value="sv-p2-grading">
				<label><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?><br>
					<select name="course_id"><option value="0"><?php esc_html_e( 'All my courses', 'skillzversity-lms' ); ?></option>
					<?php foreach ( $courses as $course ) : ?><option value="<?php echo esc_attr( $course->ID ); ?>" <?php selected( $course_id, $course->ID ); ?>><?php echo esc_html( $course->post_title ); ?></option><?php endforeach; ?>
					</select></label>
				<label><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?><br>
					<select name="status">
						<option value="submitted" <?php selected( $status, 'submitted' ); ?>><?php esc_html_e( 'Awaiting grading', 'skillzversity-lms' ); ?></option>
						<option value="graded" <?php selected( $status, 'graded' ); ?>><?php esc_html_e( 'Graded', 'skillzversity-lms' ); ?></option>
						<option value="" <?php selected( $status, '' ); ?>><?php esc_html_e( 'All', 'skillzversity-lms' ); ?></option>
					</select></label>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'skillzversity-lms' ); ?></button>
			</form>

			<?php foreach ( (array) $rows as $row ) : $p = self::payload( $row ); ?>
				<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;margin:12px 0;">
					<p style="margin-top:0;"><strong><?php echo esc_html( $p['student'] ); ?></strong> · <?php echo esc_html( $p['course_title'] ); ?> · <?php echo esc_html( $p['lesson_title'] ); ?>
					<span class="description">· <?php echo esc_html( $row->submitted_at ); ?><?php echo $p['late'] ? ' · ' . esc_html__( 'Late', 'skillzversity-lms' ) : ''; ?> · <?php esc_html_e( 'Pass mark', 'skillzversity-lms' ); ?> <?php echo esc_html( $p['pass_mark'] ); ?>%</span></p>
					<?php if ( $row->body ) : ?><div style="background:#f6f7f7;padding:10px;border-radius:6px;"><?php echo wp_kses_post( wpautop( $row->body ) ); ?></div><?php endif; ?>
					<?php if ( $row->file_name ) : ?><p><?php esc_html_e( 'File:', 'skillzversity-lms' ); ?> <a href="<?php echo esc_url( $p['file_url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $row->file_name ); ?></a> (<?php echo esc_html( size_format( (int) $row->file_size ) ); ?>)</p><?php endif; ?>
					<?php if ( $row->status === 'graded' ) : ?>
						<p><strong><?php echo esc_html( sprintf( __( 'Score: %s%%', 'skillzversity-lms' ), number_format_i18n( (float) $row->score, 1 ) ) ); ?></strong> · <?php echo (int) $row->passed === 1 ? esc_html__( 'Passed', 'skillzversity-lms' ) : esc_html__( 'Not passed', 'skillzversity-lms' ); ?> · <?php echo esc_html( $row->graded_at ); ?></p>
						<?php if ( $row->feedback ) : ?><p><?php echo esc_html( $row->feedback ); ?></p><?php endif; ?>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap;">
						<?php wp_nonce_field( 'sv_p2_grade_assignment' ); ?>
						<input type="hidden" name="action" value="sv_p2_grade_assignment">
						<input type="hidden" name="submission_id" value="<?php echo esc_attr( $row->id ); ?>">
						<input type="hidden" name="course_id" value="<?php echo esc_attr( $course_id ); ?>">
						<input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>">
						<label><?php esc_html_e( 'Score %', 'skillzversity-lms' ); ?><br><input type="number" name="score" min="0" max="100" step="0.5" value="<?php echo esc_attr( $row->score === null ? '' : $row->score ); ?>" required style="width:90px;"></label>
						<label><?php esc_html_e( 'Result', 'skillzversity-lms' ); ?><br>
							<select name="passed">
								<option value="auto"><?php esc_html_e( 'Auto (from pass mark)', 'skillzversity-lms' ); ?></option>
								<option value="1"><?php esc_html_e( 'Pass', 'skillzversity-lms' ); ?></option>
								<option value="0"><?php esc_html_e( 'Fail', 'skillzversity-lms' ); ?></option>
							</select></label>
						<label style="flex:1;min-width:220px;"><?php esc_html_e( 'Feedback', 'skillzversity-lms' ); ?><br><input type="text" name="feedback" value="<?php echo esc_attr( $row->feedback ); ?>" class="widefat"></label>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Save grade', 'skillzversity-lms' ); ?></button>
					</form>
				</div>
			<?php endforeach; ?>
			<?php if ( empty( $rows ) ) : ?><p><?php esc_html_e( 'No submissions match this filter.', 'skillzversity-lms' ); ?></p><?php endif; ?>
		</div>
		<?php
	}

	public static function handle_grade() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_grade_assignment' );
		$passed_raw = isset( $_POST['passed'] ) ? sanitize_key( wp_unslash( $_POST['passed'] ) ) : 'auto';
		$passed = 'auto' === $passed_raw ? null : ( $passed_raw === '1' );
		$result = self::grade(
			get_current_user_id(),
			isset( $_POST['submission_id'] ) ? absint( $_POST['submission_id'] ) : 0,
			isset( $_POST['score'] ) ? (float) $_POST['score'] : 0,
			isset( $_POST['feedback'] ) ? sanitize_textarea_field( wp_unslash( $_POST['feedback'] ) ) : '',
			$passed
		);
		$args = array(
			'course_id' => isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0,
			'status'    => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'submitted',
		);
		if ( is_wp_error( $result ) ) {
			$args['sv_p2_err'] = rawurlencode( $result->get_error_message() );
		} else {
			$args['sv_p2_msg'] = rawurlencode( __( 'Grade saved.', 'skillzversity-lms' ) );
		}
		SV_P2B_Core::redirect_admin( 'sv-p2-grading', $args );
	}

	// ---------------------------------------------------------------------
	// Lesson meta box
	// ---------------------------------------------------------------------

	public static function meta_boxes() {
		add_meta_box( 'sv_p2_assignment', __( 'Assignment Settings', 'skillzversity-lms' ), array( __CLASS__, 'meta_box' ), 'sv_lesson', 'normal', 'default' );
	}

	public static function meta_box( $post ) {
		wp_nonce_field( 'sv_p2_save_assignment', 'sv_p2_assignment_nonce' );
		$type   = (string) get_post_meta( $post->ID, '_sv_lesson_type', true );
		$config = self::config( $post->ID );
		?>
		<table class="form-table">
			<tr><th><?php esc_html_e( 'Make this an assignment', 'skillzversity-lms' ); ?></th>
				<td><label><input type="checkbox" name="sv_p2_is_assignment" value="1" <?php checked( $type, 'assignment' ); ?>> <?php esc_html_e( 'Yes — students submit work and it is graded', 'skillzversity-lms' ); ?></label>
				<p class="description"><?php esc_html_e( 'Overrides the Lesson type above. Passing the assignment completes the lesson.', 'skillzversity-lms' ); ?></p></td></tr>
			<tr><th><label for="sv_p2_assign_instructions"><?php esc_html_e( 'Instructions', 'skillzversity-lms' ); ?></label></th>
				<td><textarea id="sv_p2_assign_instructions" name="sv_p2_assign_instructions" rows="4" class="large-text"><?php echo esc_textarea( get_post_meta( $post->ID, '_sv_p2_assign_instructions', true ) ); ?></textarea>
				<p class="description"><?php esc_html_e( 'Leave empty to use the lesson content as instructions.', 'skillzversity-lms' ); ?></p></td></tr>
			<tr><th><label for="sv_p2_assign_due"><?php esc_html_e( 'Due date (optional)', 'skillzversity-lms' ); ?></label></th>
				<td><input type="datetime-local" id="sv_p2_assign_due" name="sv_p2_assign_due" value="<?php echo esc_attr( $config['due'] ? date( 'Y-m-d\TH:i', strtotime( $config['due'] ) ) : '' ); ?>"></td></tr>
			<tr><th><?php esc_html_e( 'Submission options', 'skillzversity-lms' ); ?></th>
				<td>
					<label><input type="checkbox" name="sv_p2_assign_allow_text" value="1" <?php checked( $config['allow_text'] ); ?>> <?php esc_html_e( 'Allow text answer', 'skillzversity-lms' ); ?></label><br>
					<label><input type="checkbox" name="sv_p2_assign_allow_file" value="1" <?php checked( $config['allow_file'] ); ?>> <?php esc_html_e( 'Allow file upload', 'skillzversity-lms' ); ?></label>
				</td></tr>
			<tr><th><label for="sv_p2_assign_max_mb"><?php esc_html_e( 'Max file size (MB)', 'skillzversity-lms' ); ?></label></th>
				<td><input type="number" id="sv_p2_assign_max_mb" name="sv_p2_assign_max_mb" value="<?php echo esc_attr( $config['max_mb'] ); ?>" min="1" max="100"></td></tr>
			<tr><th><label for="sv_p2_assign_types"><?php esc_html_e( 'Allowed file types', 'skillzversity-lms' ); ?></label></th>
				<td><input type="text" id="sv_p2_assign_types" name="sv_p2_assign_types" value="<?php echo esc_attr( implode( ',', $config['types'] ) ); ?>" class="regular-text">
				<p class="description"><?php esc_html_e( 'Comma-separated extensions, e.g. pdf,docx,zip,png', 'skillzversity-lms' ); ?></p></td></tr>
			<tr><th><label for="sv_p2_assign_pass"><?php esc_html_e( 'Pass mark %', 'skillzversity-lms' ); ?></label></th>
				<td><input type="number" id="sv_p2_assign_pass" name="sv_p2_assign_pass" value="<?php echo esc_attr( $config['pass_mark'] ); ?>" min="1" max="100"></td></tr>
		</table>
		<?php
	}

	public static function save_lesson( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST['sv_p2_assignment_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sv_p2_assignment_nonce'] ) ), 'sv_p2_save_assignment' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		// Runs at priority 20, after SV_Admin::save_lesson (video/text only).
		if ( ! empty( $_POST['sv_p2_is_assignment'] ) ) {
			update_post_meta( $post_id, '_sv_lesson_type', 'assignment' );
		} elseif ( get_post_meta( $post_id, '_sv_lesson_type', true ) === 'assignment' ) {
			update_post_meta( $post_id, '_sv_lesson_type', 'text' );
		}
		update_post_meta( $post_id, '_sv_p2_assign_instructions', isset( $_POST['sv_p2_assign_instructions'] ) ? wp_kses_post( wp_unslash( $_POST['sv_p2_assign_instructions'] ) ) : '' );
		$due = isset( $_POST['sv_p2_assign_due'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_p2_assign_due'] ) ) : '';
		update_post_meta( $post_id, '_sv_p2_assign_due', $due ? date( 'Y-m-d H:i:s', strtotime( $due ) ) : '' );
		update_post_meta( $post_id, '_sv_p2_assign_max_mb', isset( $_POST['sv_p2_assign_max_mb'] ) ? max( 1, min( 100, absint( $_POST['sv_p2_assign_max_mb'] ) ) ) : 10 );
		$types = isset( $_POST['sv_p2_assign_types'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_p2_assign_types'] ) ) : '';
		$types = array_filter( array_map( 'sanitize_key', explode( ',', $types ) ) );
		update_post_meta( $post_id, '_sv_p2_assign_types', implode( ',', $types ) );
		update_post_meta( $post_id, '_sv_p2_assign_pass', isset( $_POST['sv_p2_assign_pass'] ) ? max( 1, min( 100, absint( $_POST['sv_p2_assign_pass'] ) ) ) : 50 );
		update_post_meta( $post_id, '_sv_p2_assign_allow_text', ! empty( $_POST['sv_p2_assign_allow_text'] ) ? '1' : '0' );
		update_post_meta( $post_id, '_sv_p2_assign_allow_file', ! empty( $_POST['sv_p2_assign_allow_file'] ) ? '1' : '0' );
	}
}
