<?php
/**
 * Phase 2B — Enhanced Quiz Attempts admin.
 *
 * Complements the existing simple attempts list (SV_Admin::page_attempts):
 * filter by course / quiz / student / status, open an attempt to view
 * answers, manually grade short answers per question (recomputes score,
 * pass and progress), and reset (delete) an attempt with progress recalc.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Quiz_Attempts {

	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 30 );
		add_action( 'admin_post_sv_p2_grade_attempt', array( __CLASS__, 'handle_grade' ) );
		add_action( 'admin_post_sv_p2_reset_attempt', array( __CLASS__, 'handle_reset' ) );
	}

	// ---------------------------------------------------------------------
	// Data / grading
	// ---------------------------------------------------------------------

	public static function get_attempt( $attempt_id ) {
		global $wpdb;
		$table = SV_DB::table( 'quiz_attempts' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $attempt_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function decode_answers( $attempt ) {
		$answers = json_decode( (string) $attempt->answers, true );
		if ( ! is_array( $answers ) ) {
			return array();
		}
		// Only per-question result rows are usable here; summary-only
		// payloads (e.g. from other migrations) yield no rows.
		return array_values( array_filter( $answers, function ( $row ) {
			return is_array( $row ) && isset( $row['id'], $row['type'] );
		} ) );
	}

	/**
	 * Manually grade short answers.
	 *
	 * @param array $grades map question_id => array{earned:float, feedback:string}
	 * @return array|WP_Error updated attempt summary
	 */
	public static function grade_short_answers( $grader_id, $attempt_id, $grades ) {
		global $wpdb;
		$attempt = self::get_attempt( $attempt_id );
		if ( ! $attempt ) {
			return new WP_Error( 'sv_p2_not_found', __( 'Attempt not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		if ( ! SV_P2B_Core::can_manage_course( $grader_id, $attempt->course_id ) && ! user_can( $grader_id, 'sv_view_learning_reports' ) ) {
			return SV_P2B_Core::forbidden();
		}
		if ( ! user_can( $grader_id, 'manage_options' ) && ! SV_P2B_Core::can_manage_course( $grader_id, $attempt->course_id ) ) {
			return SV_P2B_Core::forbidden( __( 'Only the course instructor can grade this attempt.', 'skillzversity-lms' ) );
		}
		$results = self::decode_answers( $attempt );
		if ( empty( $results ) ) {
			return new WP_Error( 'sv_p2_no_answer_data', __( 'This attempt has no per-question answer data to grade.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}
		$total   = 0;
		$earned  = 0.0;
		foreach ( $results as $i => $row ) {
			$points = max( 1, (int) ( $row['points'] ?? 1 ) );
			$total += $points;
			if ( ( $row['type'] ?? '' ) === 'short' && isset( $grades[ $row['id'] ] ) ) {
				$g = $grades[ $row['id'] ];
				$row_earned = max( 0, min( $points, (float) ( $g['earned'] ?? 0 ) ) );
				$results[ $i ]['earned']   = $row_earned;
				$results[ $i ]['correct']  = $row_earned >= ( $points / 2 );
				$results[ $i ]['feedback'] = sanitize_textarea_field( (string) ( $g['feedback'] ?? '' ) );
				unset( $results[ $i ]['pending'] );
			}
			$earned += (float) ( $results[ $i ]['earned'] ?? 0 );
		}
		$score  = $total > 0 ? round( ( $earned / $total ) * 100, 2 ) : 0;
		$passed = $score >= SV_Quiz::pass_percent( $attempt->quiz_id );
		$was_passed = (int) $attempt->passed === 1;

		$wpdb->update( SV_DB::table( 'quiz_attempts' ), array(
			'score_percent' => $score,
			'passed'        => $passed ? 1 : 0,
			'status'        => 'graded',
			'answers'       => wp_json_encode( $results ),
		), array( 'id' => (int) $attempt->id ), array( '%f', '%d', '%s', '%s' ), array( '%d' ) );

		if ( $passed ) {
			SV_Progress::mark_complete( (int) $attempt->user_id, (int) $attempt->quiz_id );
		} elseif ( $was_passed ) {
			// Only uncomplete when no other passed attempt remains.
			$table = SV_DB::table( 'quiz_attempts' );
			$other = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$table} WHERE user_id = %d AND quiz_id = %d AND passed = 1 AND id != %d LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $attempt->user_id, (int) $attempt->quiz_id, (int) $attempt->id
			) );
			if ( ! $other ) {
				SV_P2B_Core::uncomplete_item( (int) $attempt->user_id, (int) $attempt->quiz_id );
			}
		}
		do_action( 'sv_p2_attempt_graded', (int) $attempt->id, $grader_id, $passed );
		return array( 'attempt_id' => (int) $attempt->id, 'score_percent' => $score, 'passed' => $passed, 'status' => 'graded' );
	}

	/**
	 * Delete an attempt and recalc progress: if it was the only passed
	 * attempt, the quiz completion (and course completion if needed) is
	 * removed.
	 *
	 * @return true|WP_Error
	 */
	public static function reset_attempt( $user_id, $attempt_id ) {
		global $wpdb;
		$attempt = self::get_attempt( $attempt_id );
		if ( ! $attempt ) {
			return new WP_Error( 'sv_p2_not_found', __( 'Attempt not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		if ( ! SV_P2B_Core::can_manage_course( $user_id, $attempt->course_id ) ) {
			return SV_P2B_Core::forbidden( __( 'Only the course instructor can reset this attempt.', 'skillzversity-lms' ) );
		}
		$table = SV_DB::table( 'quiz_attempts' );
		$wpdb->delete( $table, array( 'id' => (int) $attempt->id ), array( '%d' ) );
		if ( (int) $attempt->passed === 1 ) {
			$other = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$table} WHERE user_id = %d AND quiz_id = %d AND passed = 1 LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $attempt->user_id, (int) $attempt->quiz_id
			) );
			if ( ! $other ) {
				SV_P2B_Core::uncomplete_item( (int) $attempt->user_id, (int) $attempt->quiz_id );
			}
		}
		do_action( 'sv_p2_attempt_reset', (int) $attempt->id, (int) $attempt->user_id, (int) $attempt->quiz_id, (int) $attempt->course_id );
		return true;
	}

	// ---------------------------------------------------------------------
	// Admin screens
	// ---------------------------------------------------------------------

	public static function admin_menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Quiz Attempts (detailed)', 'skillzversity-lms' ), __( 'Quiz Attempts +', 'skillzversity-lms' ), 'sv_view_learning_reports', 'sv-p2-attempts', array( __CLASS__, 'admin_page' ) );
	}

	public static function admin_page() {
		if ( ! current_user_can( 'sv_view_learning_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$attempt_id = isset( $_GET['attempt'] ) ? absint( $_GET['attempt'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $attempt_id ) {
			self::detail_page( $attempt_id );
			return;
		}
		self::list_page();
	}

	private static function list_page() {
		global $wpdb;
		$user_id   = get_current_user_id();
		$courses   = SV_P2B_Core::manageable_courses( $user_id );
		$course_id = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$quiz_id   = isset( $_GET['quiz_id'] ) ? absint( $_GET['quiz_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$student   = isset( $_GET['student'] ) ? sanitize_text_field( wp_unslash( $_GET['student'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status    = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged     = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$per_page  = 30;

		$table = SV_DB::table( 'quiz_attempts' );
		$where = array( '1=1' );
		$args  = array();
		if ( ! user_can( $user_id, 'manage_options' ) ) {
			$ids = array_map( function ( $c ) { return $c->ID; }, $courses );
			$where[] = 'a.course_id IN (' . ( $ids ? implode( ',', array_map( 'intval', $ids ) ) : '0' ) . ')';
		}
		if ( $course_id ) {
			$where[] = 'a.course_id = %d';
			$args[]  = $course_id;
		}
		if ( $quiz_id ) {
			$where[] = 'a.quiz_id = %d';
			$args[]  = $quiz_id;
		}
		if ( $status ) {
			$where[] = 'a.status = %s';
			$args[]  = $status;
		}
		if ( $student ) {
			$like = '%' . $wpdb->esc_like( $student ) . '%';
			$where[] = '(u.display_name LIKE %s OR u.user_email LIKE %s)';
			$args[]  = $like;
			$args[]  = $like;
		}
		$args[] = $per_page;
		$args[] = ( $paged - 1 ) * $per_page;
		$sql = "SELECT a.* FROM {$table} a LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id WHERE " . implode( ' AND ', $where ) . ' ORDER BY a.created_at DESC LIMIT %d OFFSET %d'; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$quizzes = get_posts( array( 'post_type' => 'sv_quiz', 'post_status' => array( 'publish', 'draft' ), 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC' ) );
		if ( $course_id ) {
			$quizzes = array_values( array_filter( $quizzes, function ( $q ) use ( $course_id ) {
				return SV_CPT::item_course_id( $q->ID ) === $course_id;
			} ) );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Quiz Attempts', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2B_Core::admin_notice(); ?>
			<form method="get" style="margin:12px 0;display:flex;gap:8px;align-items:end;flex-wrap:wrap;">
				<input type="hidden" name="page" value="sv-p2-attempts">
				<label><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?><br>
					<select name="course_id"><option value="0"><?php esc_html_e( 'All', 'skillzversity-lms' ); ?></option>
					<?php foreach ( $courses as $course ) : ?><option value="<?php echo esc_attr( $course->ID ); ?>" <?php selected( $course_id, $course->ID ); ?>><?php echo esc_html( $course->post_title ); ?></option><?php endforeach; ?>
					</select></label>
				<label><?php esc_html_e( 'Quiz', 'skillzversity-lms' ); ?><br>
					<select name="quiz_id"><option value="0"><?php esc_html_e( 'All', 'skillzversity-lms' ); ?></option>
					<?php foreach ( $quizzes as $quiz ) : ?><option value="<?php echo esc_attr( $quiz->ID ); ?>" <?php selected( $quiz_id, $quiz->ID ); ?>><?php echo esc_html( $quiz->post_title ); ?></option><?php endforeach; ?>
					</select></label>
				<label><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?><br><input type="search" name="student" value="<?php echo esc_attr( $student ); ?>" placeholder="<?php esc_attr_e( 'Name or email…', 'skillzversity-lms' ); ?>"></label>
				<label><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?><br>
					<select name="status">
						<option value="" <?php selected( $status, '' ); ?>><?php esc_html_e( 'All', 'skillzversity-lms' ); ?></option>
						<option value="pending_review" <?php selected( $status, 'pending_review' ); ?>><?php esc_html_e( 'Pending review', 'skillzversity-lms' ); ?></option>
						<option value="graded" <?php selected( $status, 'graded' ); ?>><?php esc_html_e( 'Graded', 'skillzversity-lms' ); ?></option>
					</select></label>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'skillzversity-lms' ); ?></button>
			</form>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Quiz', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Score', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Result', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Date', 'skillzversity-lms' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $rows as $row ) : ?>
					<tr>
						<td><?php echo esc_html( SV_P2B_Core::avatar_name( $row->user_id ) ); ?></td>
						<td><?php echo esc_html( get_the_title( $row->course_id ) ); ?></td>
						<td><?php echo esc_html( get_the_title( $row->quiz_id ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (float) $row->score_percent, 1 ) ); ?>%</td>
						<td><?php echo (int) $row->passed === 1 ? '✓ ' . esc_html__( 'Passed', 'skillzversity-lms' ) : esc_html__( 'Not passed', 'skillzversity-lms' ); ?></td>
						<td><?php echo esc_html( $row->status ); ?></td>
						<td><?php echo esc_html( $row->created_at ); ?></td>
						<td><a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-attempts&attempt=' . $row->id ) ); ?>"><?php esc_html_e( 'View', 'skillzversity-lms' ); ?></a></td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $rows ) ) : ?><tr><td colspan="8"><?php esc_html_e( 'No attempts match this filter.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
			<p><a href="<?php echo esc_url( add_query_arg( array( 'page' => 'sv-p2-attempts', 'paged' => $paged + 1, 'course_id' => $course_id, 'quiz_id' => $quiz_id, 'student' => $student, 'status' => $status ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Next page →', 'skillzversity-lms' ); ?></a></p>
		</div>
		<?php
	}

	private static function detail_page( $attempt_id ) {
		$attempt = self::get_attempt( $attempt_id );
		if ( ! $attempt ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Attempt not found.', 'skillzversity-lms' ) . '</h1></div>';
			return;
		}
		if ( ! SV_P2B_Core::can_manage_course( get_current_user_id(), $attempt->course_id ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$questions = array();
		foreach ( SV_CPT::get_questions( $attempt->quiz_id ) as $q ) {
			$questions[ $q['id'] ] = $q;
		}
		$results = self::decode_answers( $attempt );
		?>
		<div class="wrap">
			<h1><?php echo esc_html( sprintf( __( 'Attempt #%d', 'skillzversity-lms' ), $attempt->id ) ); ?></h1>
			<?php SV_P2B_Core::admin_notice(); ?>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-attempts' ) ); ?>">← <?php esc_html_e( 'All attempts', 'skillzversity-lms' ); ?></a></p>
			<table class="form-table" style="max-width:640px;">
				<tr><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th><td><?php echo esc_html( SV_P2B_Core::avatar_name( $attempt->user_id ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Course / Quiz', 'skillzversity-lms' ); ?></th><td><?php echo esc_html( get_the_title( $attempt->course_id ) ); ?> · <?php echo esc_html( get_the_title( $attempt->quiz_id ) ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Score', 'skillzversity-lms' ); ?></th><td><?php echo esc_html( number_format_i18n( (float) $attempt->score_percent, 1 ) ); ?>% (<?php esc_html_e( 'pass mark', 'skillzversity-lms' ); ?> <?php echo esc_html( SV_Quiz::pass_percent( $attempt->quiz_id ) ); ?>%) · <?php echo (int) $attempt->passed === 1 ? esc_html__( 'Passed', 'skillzversity-lms' ) : esc_html__( 'Not passed', 'skillzversity-lms' ); ?> · <?php echo esc_html( $attempt->status ); ?></td></tr>
				<tr><th><?php esc_html_e( 'Submitted', 'skillzversity-lms' ); ?></th><td><?php echo esc_html( $attempt->created_at ); ?></td></tr>
			</table>

			<h2><?php esc_html_e( 'Answers', 'skillzversity-lms' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sv_p2_grade_attempt' ); ?>
				<input type="hidden" name="action" value="sv_p2_grade_attempt">
				<input type="hidden" name="attempt_id" value="<?php echo esc_attr( $attempt->id ); ?>">
				<?php foreach ( $results as $row ) : ?>
					<?php $q = $questions[ $row['id'] ] ?? array( 'question' => $row['id'], 'options' => array(), 'answer' => '' ); ?>
					<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:14px;margin:10px 0;">
						<p style="margin-top:0;"><strong><?php echo esc_html( $q['question'] ); ?></strong> <span class="description">(<?php echo esc_html( $row['type'] ); ?> · <?php echo esc_html( $row['earned'] ?? 0 ); ?>/<?php echo esc_html( $row['points'] ?? 1 ); ?> <?php esc_html_e( 'pts', 'skillzversity-lms' ); ?>)</span></p>
						<?php if ( $row['type'] === 'mcq' ) : ?>
							<p><?php esc_html_e( 'Student answer:', 'skillzversity-lms' ); ?> <?php echo esc_html( $q['options'][ (int) ( $row['given'] ?? -1 ) ] ?? __( '(none)', 'skillzversity-lms' ) ); ?><br>
							<?php esc_html_e( 'Correct answer:', 'skillzversity-lms' ); ?> <?php echo esc_html( $q['options'][ (int) $q['answer'] ] ?? '' ); ?> · <?php echo ! empty( $row['correct'] ) ? '✓' : '✗'; ?></p>
						<?php elseif ( $row['type'] === 'truefalse' ) : ?>
							<p><?php esc_html_e( 'Student answer:', 'skillzversity-lms' ); ?> <?php echo esc_html( ( $row['given'] === true || $row['given'] === 'true' || $row['given'] === 1 || $row['given'] === '1' ) ? __( 'True', 'skillzversity-lms' ) : __( 'False', 'skillzversity-lms' ) ); ?><br>
							<?php esc_html_e( 'Correct answer:', 'skillzversity-lms' ); ?> <?php echo $q['answer'] ? esc_html__( 'True', 'skillzversity-lms' ) : esc_html__( 'False', 'skillzversity-lms' ); ?> · <?php echo ! empty( $row['correct'] ) ? '✓' : '✗'; ?></p>
						<?php else : ?>
							<p><?php esc_html_e( 'Student answer:', 'skillzversity-lms' ); ?></p>
							<div style="background:#f6f7f7;padding:10px;border-radius:6px;"><?php echo wp_kses_post( wpautop( (string) ( $row['given'] ?? '' ) ) ); ?></div>
							<p><span class="description"><?php esc_html_e( 'Expected answer:', 'skillzversity-lms' ); ?> <?php echo esc_html( (string) $q['answer'] ); ?></span></p>
							<?php if ( ! empty( $row['pending'] ) ) : ?><p><span class="description"><?php esc_html_e( 'Awaiting manual review (AI grading unavailable).', 'skillzversity-lms' ); ?></span></p><?php endif; ?>
							<label><?php esc_html_e( 'Points earned', 'skillzversity-lms' ); ?> <input type="number" name="grades[<?php echo esc_attr( $row['id'] ); ?>][earned]" min="0" max="<?php echo esc_attr( $row['points'] ?? 1 ); ?>" step="0.5" value="<?php echo esc_attr( $row['earned'] ?? 0 ); ?>" style="width:90px;"></label>
							<label><?php esc_html_e( 'Feedback', 'skillzversity-lms' ); ?> <input type="text" name="grades[<?php echo esc_attr( $row['id'] ); ?>][feedback]" value="<?php echo esc_attr( $row['feedback'] ?? '' ); ?>" class="regular-text"></label>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
				<?php submit_button( __( 'Save manual grades', 'skillzversity-lms' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Reset attempt', 'skillzversity-lms' ); ?></h2>
			<p><?php esc_html_e( 'Deletes this attempt. If it was the student’s only passed attempt, the quiz completion is removed and course progress is recalculated.', 'skillzversity-lms' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this attempt permanently?', 'skillzversity-lms' ) ); ?>');">
				<?php wp_nonce_field( 'sv_p2_reset_attempt' ); ?>
				<input type="hidden" name="action" value="sv_p2_reset_attempt">
				<input type="hidden" name="attempt_id" value="<?php echo esc_attr( $attempt->id ); ?>">
				<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Reset (delete) attempt', 'skillzversity-lms' ); ?></button>
			</form>
		</div>
		<?php
	}

	public static function handle_grade() {
		if ( ! current_user_can( 'sv_view_learning_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_grade_attempt' );
		$attempt_id = isset( $_POST['attempt_id'] ) ? absint( $_POST['attempt_id'] ) : 0;
		$grades = array();
		if ( isset( $_POST['grades'] ) && is_array( $_POST['grades'] ) ) {
			foreach ( wp_unslash( $_POST['grades'] ) as $qid => $g ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				$grades[ sanitize_key( $qid ) ] = array(
					'earned'   => isset( $g['earned'] ) ? (float) $g['earned'] : 0,
					'feedback' => isset( $g['feedback'] ) ? sanitize_textarea_field( (string) $g['feedback'] ) : '',
				);
			}
		}
		$result = self::grade_short_answers( get_current_user_id(), $attempt_id, $grades );
		$args = array( 'attempt' => $attempt_id );
		if ( is_wp_error( $result ) ) {
			$args['sv_p2_err'] = rawurlencode( $result->get_error_message() );
		} else {
			$args['sv_p2_msg'] = rawurlencode( sprintf( __( 'Grades saved. New score: %s%%.', 'skillzversity-lms' ), number_format_i18n( $result['score_percent'], 1 ) ) );
		}
		SV_P2B_Core::redirect_admin( 'sv-p2-attempts', $args );
	}

	public static function handle_reset() {
		if ( ! current_user_can( 'sv_view_learning_reports' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_reset_attempt' );
		$result = self::reset_attempt( get_current_user_id(), isset( $_POST['attempt_id'] ) ? absint( $_POST['attempt_id'] ) : 0 );
		if ( is_wp_error( $result ) ) {
			SV_P2B_Core::redirect_admin( 'sv-p2-attempts', array( 'sv_p2_err' => rawurlencode( $result->get_error_message() ) ) );
		}
		SV_P2B_Core::redirect_admin( 'sv-p2-attempts', array( 'sv_p2_msg' => rawurlencode( __( 'Attempt reset. Progress recalculated.', 'skillzversity-lms' ) ) ) );
	}
}
