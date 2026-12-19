<?php
/**
 * Quiz engine: rendering, grading, attempts.
 *
 * Settings enforcement (SV_Settings):
 *  - quiz_attempt_limit (global) with per-quiz _sv_attempt_limit override.
 *  - Per-quiz _sv_time_limit (minutes) drives the player countdown;
 *    quiz_time_expires decides auto-submit vs abandon (player JS).
 *  - quiz_previous_button: stepped one-question-at-a-time player.
 *  - quiz_answer_display_time: feedback auto-hides after N seconds (JS).
 *  - quiz_hide_details: hides the pass-mark/score meta line.
 *  - quiz_final_grade: final_score() picks highest/average/first/last;
 *    best_score() delegates to it so every reader honours the setting.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Quiz {

	public static function init() {
		add_action( 'wp_ajax_sv_submit_quiz', array( __CLASS__, 'ajax_submit' ) );
	}

	private static function setting( $key, $default = null ) {
		return class_exists( 'SV_Settings' ) ? SV_Settings::get( $key, $default ) : $default;
	}

	private static function setting_bool( $key, $default = false ) {
		return class_exists( 'SV_Settings' ) ? SV_Settings::bool( $key, $default ) : (bool) $default;
	}

	public static function pass_percent( $quiz_id ) {
		$pass = (int) get_post_meta( $quiz_id, '_sv_pass_percent', true );
		return $pass > 0 ? min( 100, $pass ) : 70;
	}

	/** Per-quiz time limit in minutes (0 = untimed). */
	public static function time_limit( $quiz_id ) {
		return max( 0, (int) get_post_meta( $quiz_id, '_sv_time_limit', true ) );
	}

	/** Effective attempt limit: per-quiz override wins over the global setting. 0 = unlimited. */
	public static function attempt_limit( $quiz_id ) {
		$per_quiz = (int) get_post_meta( $quiz_id, '_sv_attempt_limit', true );
		if ( $per_quiz > 0 ) {
			return $per_quiz;
		}
		return max( 0, (int) self::setting( 'quiz_attempt_limit', 0 ) );
	}

	public static function attempts_count( $user_id, $quiz_id ) {
		global $wpdb;
		$table = SV_DB::table( 'quiz_attempts' );
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND quiz_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id,
			(int) $quiz_id
		) );
	}

	/** Attempts left, or null when unlimited. */
	public static function attempts_remaining( $user_id, $quiz_id ) {
		$limit = self::attempt_limit( $quiz_id );
		if ( $limit <= 0 ) {
			return null;
		}
		return max( 0, $limit - self::attempts_count( $user_id, $quiz_id ) );
	}

	/** Questions safe for students (answers stripped). */
	public static function public_questions( $quiz_id ) {
		$out = array();
		foreach ( SV_CPT::get_questions( $quiz_id ) as $q ) {
			$row = array(
				'id'             => $q['id'],
				'type'           => $q['type'],
				'question'       => $q['question'],
				'description'    => $q['description'] ?? '',
				'options'        => $q['options'],
				'option_images'  => $q['option_images'] ?? array(),
				'multiple'       => ! empty( $q['multiple'] ),
				'points'         => $q['points'],
				'display_points' => ! isset( $q['display_points'] ) || ! empty( $q['display_points'] ),
				'required'       => ! empty( $q['required'] ),
				'randomize'      => ! empty( $q['randomize'] ),
				'char_limit'     => (int) ( $q['char_limit'] ?? 0 ),
			);
			if ( ( $q['type'] ?? '' ) === 'matching' ) {
				// Expose lefts + shuffled rights only (never the pairing).
				$lefts  = array();
				$rights = array();
				foreach ( (array) ( $q['pairs'] ?? array() ) as $pair ) {
					$lefts[]  = $pair['left'] ?? '';
					$rights[] = $pair['right'] ?? '';
				}
				usort( $rights, function ( $a, $b ) use ( $q ) {
					return strcmp( md5( $q['id'] . '|' . $a ), md5( $q['id'] . '|' . $b ) );
				} );
				$row['match_lefts']  = $lefts;
				$row['match_rights'] = $rights;
			}
			if ( ( $q['type'] ?? '' ) === 'ordering' ) {
				$items = array_values( (array) ( $q['items'] ?? array() ) );
				$order = array_keys( $items );
				usort( $order, function ( $a, $b ) use ( $q, $items ) {
					return strcmp( md5( $q['id'] . '|' . $items[ $a ] ), md5( $q['id'] . '|' . $items[ $b ] ) );
				} );
				$row['order_items'] = array_map( function ( $i ) use ( $items ) {
					return array( 'index' => $i, 'text' => $items[ $i ] );
				}, $order );
			}
			if ( ( $q['type'] ?? '' ) === 'fillblank' ) {
				$row['blank_count'] = count( (array) ( $q['blanks'] ?? array() ) );
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Grade a submission.
	 * @param array  $answers map question_id => submitted value
	 * @param string $submission_token Client idempotency token: a retry
	 *               carrying the same token returns the original attempt
	 *               instead of consuming a second one (J2-7).
	 * @return array{score_percent:float,passed:bool,status:string,results:array,attempt_id:int}|WP_Error
	 */
	public static function submit( $user_id, $quiz_id, $answers, $submission_token = '' ) {
		$submission_token = substr( sanitize_text_field( (string) $submission_token ), 0, 64 );
		$quiz = get_post( $quiz_id );
		if ( ! $quiz || $quiz->post_type !== 'sv_quiz' ) {
			return new WP_Error( 'sv_invalid_quiz', __( 'Quiz not found.', 'skillzversity-lms' ) );
		}
		$course_id = SV_CPT::item_course_id( $quiz_id );
		if ( ! SV_Enrollment::is_enrolled( $user_id, $course_id ) && ! SV_CPT::is_course_instructor( $user_id, $course_id ) ) {
			if ( ! SV_Enrollment::can_access_item( $user_id, $quiz_id ) ) {
				return new WP_Error( 'sv_not_enrolled', __( 'You must be enrolled to take this quiz.', 'skillzversity-lms' ) );
			}
			// Course Content Access preview: submitting counts as progress,
			// so free courses auto-enrol and paid courses require enrolment.
			if ( 'free' === SV_Enrollment::price_type( $course_id ) ) {
				$enrolled = SV_Enrollment::enroll( $user_id, $course_id, 'free' );
				if ( is_wp_error( $enrolled ) ) {
					return $enrolled;
				}
			} else {
				return new WP_Error( 'sv_enroll_required', __( 'Enrol in this course to take quizzes and save your scores.', 'skillzversity-lms' ) );
			}
		}

		// Strict order applies to quizzes too.
		if ( SV_Progress::is_item_locked( $user_id, $course_id, $quiz_id ) ) {
			return new WP_Error( 'sv_item_locked', __( 'Complete the previous lesson first — this quiz unlocks after it.', 'skillzversity-lms' ) );
		}

		// Idempotent retry: this token already graded — return that
		// attempt (covers abort-after-grading retries, incl. limit-1).
		if ( '' !== $submission_token ) {
			$prior = self::attempt_by_token( $user_id, $quiz_id, $submission_token );
			if ( $prior ) {
				return self::attempt_payload( $prior, $user_id, $quiz_id );
			}
		}

		// Attempt limit (instructors/admins previewing are exempt).
		if ( ! SV_CPT::is_course_instructor( $user_id, $course_id ) ) {
			$remaining = self::attempts_remaining( $user_id, $quiz_id );
			if ( null !== $remaining && $remaining <= 0 ) {
				return new WP_Error( 'sv_attempt_limit', sprintf(
					/* translators: %d: attempt limit */
					__( 'You have used all %d attempts for this quiz.', 'skillzversity-lms' ),
					self::attempt_limit( $quiz_id )
				) );
			}
		}

		$questions  = SV_CPT::get_questions( $quiz_id );
		// Replica: max-questions subsets grade only the presented questions.
		if ( class_exists( 'SV_Replica_Quiz' ) ) {
			$subset = SV_Replica_Quiz::subset_ids( $quiz_id, $user_id );
			if ( is_array( $subset ) ) {
				$questions = array_values( array_filter( $questions, function ( $q ) use ( $subset ) {
					return in_array( $q['id'], $subset, true );
				} ) );
			}
		}
		$total      = 0;
		$earned     = 0.0;
		$results    = array();
		$pending    = false;

		foreach ( $questions as $q ) {
			$points = max( 1, (int) $q['points'] );
			$total += $points;
			$given  = $answers[ $q['id'] ] ?? null;
			$row    = array(
				'id'          => $q['id'],
				'type'        => $q['type'],
				'given'       => $given,
				'correct'     => false,
				'points'      => $points,
				'earned'      => 0,
				'explanation' => $q['explanation'],
				'feedback'    => '',
			);

			if ( class_exists( 'SV_Replica_Quiz' ) && SV_Replica_Quiz::supports( $q ) ) {
				$row = array_merge( $row, SV_Replica_Quiz::grade_question( $q, $given ) );
				if ( ! empty( $row['pending'] ) ) {
					$pending = true;
				}
			} elseif ( $q['type'] === 'mcq' ) {
				$answered = ( $given !== null && $given !== '' );
				$correct = ( $answered && absint( $given ) === (int) $q['answer'] );
				$row['correct'] = $correct;
				$row['earned']  = $correct ? $points : 0;
				$row['correct_answer'] = (int) $q['answer'];
			} elseif ( $q['type'] === 'truefalse' ) {
				$answered = ( $given !== null && $given !== '' );
				$given_bool = ( $given === true || $given === 'true' || $given === 1 || $given === '1' );
				$correct = ( $answered && $given_bool === (bool) $q['answer'] );
				$row['correct'] = $correct;
				$row['earned']  = $correct ? $points : 0;
				$row['correct_answer'] = (bool) $q['answer'];
			} else { // short
				$given_text = is_string( $given ) ? sanitize_textarea_field( $given ) : '';
				$row['given'] = $given_text;
				$graded = SV_AI::grade_short_answer( $q['question'], $q['answer'], $given_text );
				if ( is_wp_error( $graded ) ) {
					$pending = true;
					$row['feedback'] = __( 'Awaiting review.', 'skillzversity-lms' );
					$row['pending']  = true;
				} else {
					$row['earned']   = round( $points * ( $graded['score_percent'] / 100 ), 2 );
					$row['correct']  = $graded['score_percent'] >= 50;
					$row['feedback'] = $graded['feedback'];
				}
			}

			$earned   += (float) $row['earned'];
			$results[] = $row;
		}

		$score   = $total > 0 ? round( ( $earned / $total ) * 100, 2 ) : 0;
		$passed  = ! $pending && $score >= self::pass_percent( $quiz_id );
		$status  = $pending ? 'pending_review' : 'graded';

		global $wpdb;
		$table = SV_DB::table( 'quiz_attempts' );
		$attempt_data = array(
			'user_id'       => (int) $user_id,
			'quiz_id'       => (int) $quiz_id,
			'course_id'     => (int) $course_id,
			'score_percent' => $score,
			'passed'        => $passed ? 1 : 0,
			'status'        => $status,
			'answers'       => wp_json_encode( $results ),
			'created_at'    => current_time( 'mysql' ),
		);
		$attempt_formats = array( '%d', '%d', '%d', '%f', '%d', '%s', '%s', '%s' );
		if ( '' !== $submission_token && self::has_token_column() ) {
			$attempt_data['submission_token'] = $submission_token;
			$attempt_formats[] = '%s';
		}
		$wpdb->insert( $table, $attempt_data, $attempt_formats );
		$attempt_id = (int) $wpdb->insert_id;

		$progress = null;
		if ( $passed ) {
			$progress = SV_Progress::mark_complete( $user_id, $quiz_id );
		}

		do_action( 'sv_quiz_submitted', $user_id, $quiz_id, $attempt_id, $passed );
		/** Fired after a quiz attempt is graded (notifications, email, gradebook). */
		do_action( 'sv_quiz_graded', $user_id, $quiz_id, $attempt_id, $score, $passed );

		return array(
			'score_percent'      => $score,
			'passed'             => $passed,
			'status'             => $status,
			'results'            => self::learner_results( $results ),
			'attempt_id'         => $attempt_id,
			'progress'           => $progress,
			'attempts_remaining' => self::attempts_remaining( $user_id, $quiz_id ),
			'final_score'        => self::final_score( $user_id, $quiz_id ),
		);
	}

	/**
	 * Learner-safe copy of graded rows: correct answers never leave the
	 * server in a submit response (J2-5). The stored attempt keeps them
	 * for instructor review; the learner gets correct/incorrect, points,
	 * feedback and explanations only. "Reveal"-mode feedback lines that
	 * spell out the answer are stripped for the same reason.
	 */
	public static function learner_results( $results ) {
		$out = array();
		foreach ( (array) $results as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			unset( $row['correct_answer'] );
			if ( ! empty( $row['feedback'] ) && is_string( $row['feedback'] ) ) {
				$lines = array_filter( explode( "\n", $row['feedback'] ), function ( $line ) {
					return 0 !== strpos( trim( $line ), __( 'Correct answer:', 'skillzversity-lms' ) );
				} );
				$row['feedback'] = implode( "\n", $lines );
			}
			$out[] = $row;
		}
		return $out;
	}

	/** Whether quiz_attempts has the submission_token column (1.0.1+). */
	private static function has_token_column() {
		static $has = null;
		if ( null === $has ) {
			global $wpdb;
			$table = SV_DB::table( 'quiz_attempts' );
			$has = (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'submission_token' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $has;
	}

	/** Prior attempt for an idempotency token, or null. */
	private static function attempt_by_token( $user_id, $quiz_id, $token ) {
		if ( ! self::has_token_column() ) {
			return null;
		}
		global $wpdb;
		$table = SV_DB::table( 'quiz_attempts' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND quiz_id = %d AND submission_token = %s ORDER BY id ASC LIMIT 1", (int) $user_id, (int) $quiz_id, $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Rebuild a submit payload from a stored attempt (idempotent retry). */
	private static function attempt_payload( $attempt, $user_id, $quiz_id ) {
		$rows = json_decode( (string) $attempt->answers, true );
		$passed = (int) $attempt->passed === 1;
		return array(
			'score_percent'      => (float) $attempt->score_percent,
			'passed'             => $passed,
			'status'             => (string) $attempt->status,
			'results'            => self::learner_results( is_array( $rows ) ? $rows : array() ),
			'attempt_id'         => (int) $attempt->id,
			'progress'           => $passed ? SV_Progress::mark_complete( $user_id, $quiz_id ) : null,
			'attempts_remaining' => self::attempts_remaining( $user_id, $quiz_id ),
			'final_score'        => self::final_score( $user_id, $quiz_id ),
			'idempotent_replay'  => true,
		);
	}

	public static function attempts_for_user( $user_id, $quiz_id = 0 ) {
		global $wpdb;
		$table = SV_DB::table( 'quiz_attempts' );
		if ( $quiz_id ) {
			return $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$table} WHERE user_id = %d AND quiz_id = %d ORDER BY created_at DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $user_id,
				(int) $quiz_id
			) );
		}
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE user_id = %d ORDER BY created_at DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id
		) );
	}

	/**
	 * Final quiz score honouring the quiz_final_grade setting
	 * (highest / average / first / last). Null when no attempts.
	 */
	public static function final_score( $user_id, $quiz_id ) {
		global $wpdb;
		$table = SV_DB::table( 'quiz_attempts' );
		$scores = $wpdb->get_col( $wpdb->prepare(
			"SELECT score_percent FROM {$table} WHERE user_id = %d AND quiz_id = %d ORDER BY created_at ASC, id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id,
			(int) $quiz_id
		) );
		if ( empty( $scores ) ) {
			return null;
		}
		$scores = array_map( 'floatval', $scores );
		$mode = (string) self::setting( 'quiz_final_grade', 'highest' );
		switch ( $mode ) {
			case 'average':
				return round( array_sum( $scores ) / count( $scores ), 2 );
			case 'first':
				return $scores[0];
			case 'last':
				return $scores[ count( $scores ) - 1 ];
			case 'highest':
			default:
				return max( $scores );
		}
	}

	/** Back-compat: the "best" score is the configured final grade. */
	public static function best_score( $user_id, $quiz_id ) {
		return self::final_score( $user_id, $quiz_id );
	}

	public static function ajax_submit() {
		check_ajax_referer( 'sv_lms_nonce', 'nonce' );
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please log in.', 'skillzversity-lms' ) ), 401 );
		}
		$quiz_id = isset( $_POST['quiz_id'] ) ? absint( $_POST['quiz_id'] ) : 0;
		$answers = array();
		if ( isset( $_POST['answers'] ) ) {
			$raw = wp_unslash( $_POST['answers'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( is_string( $raw ) ) {
				$decoded = json_decode( $raw, true );
				$answers = is_array( $decoded ) ? $decoded : array();
			} elseif ( is_array( $raw ) ) {
				$answers = $raw;
			}
		}
		// Sanitize answer values (recursive: multi-value answers stay arrays).
		$sanitize = function ( $value ) use ( &$sanitize ) {
			if ( is_array( $value ) ) {
				return array_map( $sanitize, $value );
			}
			return is_scalar( $value ) ? sanitize_textarea_field( (string) $value ) : '';
		};
		$clean = array();
		foreach ( $answers as $qid => $value ) {
			$clean[ sanitize_key( $qid ) ] = $sanitize( $value );
		}
		$token = isset( $_POST['submission_token'] ) ? sanitize_text_field( wp_unslash( $_POST['submission_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
		$result = self::submit( get_current_user_id(), $quiz_id, $clean, $token );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ), 403 );
		}
		wp_send_json_success( $result );
	}

	/** Render the quiz form (used inside the learning player). */
	public static function render_form( $quiz_id, $user_id ) {
		$questions   = self::public_questions( $quiz_id );
		$final       = self::final_score( $user_id, $quiz_id );
		$limit       = self::attempt_limit( $quiz_id );
		$used        = self::attempts_count( $user_id, $quiz_id );
		$remaining   = self::attempts_remaining( $user_id, $quiz_id );
		$exhausted   = null !== $remaining && $remaining <= 0 && ! SV_CPT::is_course_instructor( $user_id, SV_CPT::item_course_id( $quiz_id ) );
		$time_limit  = self::time_limit( $quiz_id );
		$stepped     = self::setting_bool( 'quiz_previous_button', true );
		$hide_meta   = self::setting_bool( 'quiz_hide_details', false );
		$display_secs = max( 0, (int) self::setting( 'quiz_answer_display_time', 0 ) );
		$expire_mode = (string) self::setting( 'quiz_time_expires', 'submit' );
		ob_start();
		?>
		<div class="sv-quiz" data-sv-quiz="<?php echo esc_attr( $quiz_id ); ?>"
			data-sv-quiz-token="<?php echo esc_attr( wp_generate_password( 24, false ) ); ?>"
			data-sv-quiz-stepped="<?php echo $stepped ? '1' : '0'; ?>"
			data-sv-quiz-time-limit="<?php echo esc_attr( $time_limit * 60 ); ?>"
			data-sv-quiz-expire-mode="<?php echo esc_attr( $expire_mode ); ?>"
			data-sv-quiz-answer-display="<?php echo esc_attr( $display_secs ); ?>">
			<h3 class="sv-quiz__title"><?php echo esc_html( get_the_title( $quiz_id ) ); ?></h3>
			<?php if ( ! $hide_meta ) : ?>
			<p class="sv-quiz__meta">
				<?php
				printf(
					/* translators: 1: question count, 2: pass percent */
					esc_html__( '%1$d questions · Pass mark %2$d%%', 'skillzversity-lms' ),
					count( $questions ),
					(int) self::pass_percent( $quiz_id )
				);
				if ( $final !== null ) {
					echo ' · ' . esc_html( sprintf( __( 'Your score: %s%%', 'skillzversity-lms' ), number_format_i18n( $final, 0 ) ) );
				}
				if ( $time_limit > 0 ) {
					echo ' · ' . esc_html( sprintf( __( 'Time limit: %d min', 'skillzversity-lms' ), $time_limit ) );
				}
				?>
			</p>
			<?php endif; ?>
			<?php if ( $limit > 0 ) : ?>
				<p class="sv-quiz__attempts" data-sv-quiz-attempts>
					<?php
					if ( $exhausted ) {
						echo esc_html( sprintf( __( 'You have used all %d attempts for this quiz.', 'skillzversity-lms' ), $limit ) );
					} else {
						echo esc_html( sprintf(
							/* translators: 1: attempts used, 2: attempt limit, 3: attempts remaining */
							__( 'Attempts: %1$d of %2$d used · %3$d remaining', 'skillzversity-lms' ),
							$used,
							$limit,
							(int) $remaining
						) );
					}
					?>
				</p>
			<?php endif; ?>
			<?php if ( $exhausted ) : ?>
				<div class="sv-notice sv-notice--error" role="status"><?php esc_html_e( 'No attempts remaining. Review the lessons and ask your instructor if you need another try.', 'skillzversity-lms' ); ?></div>
			<?php else : ?>
			<?php if ( $time_limit > 0 ) : ?>
				<div class="sv-quiz__timer" data-sv-quiz-timer role="timer" aria-live="off">
					<span class="sv-quiz__timer-label"><?php esc_html_e( 'Time remaining', 'skillzversity-lms' ); ?></span>
					<span class="sv-quiz__timer-value" data-sv-quiz-timer-value><?php echo esc_html( sprintf( '%d:00', $time_limit ) ); ?></span>
				</div>
			<?php endif; ?>
			<div class="sv-quiz__expired" data-sv-quiz-expired hidden role="status"><?php esc_html_e( 'Time expired — this attempt was abandoned and was not submitted.', 'skillzversity-lms' ); ?></div>
			<noscript><style>.sv-quiz__q[hidden]{display:block!important}[data-sv-quiz-submit][hidden]{display:inline-block!important}[data-sv-quiz-nav],[data-sv-quiz-stepper]{display:none!important}</style></noscript>
			<form class="sv-quiz__form" data-sv-quiz-form>
				<?php if ( $stepped && count( $questions ) > 1 ) : ?>
					<div class="sv-quiz__stepper" data-sv-quiz-stepper>
						<span data-sv-quiz-step-label><?php echo esc_html( sprintf( __( 'Question 1 of %d', 'skillzversity-lms' ), count( $questions ) ) ); ?></span>
						<span class="sv-quiz__stepbar" aria-hidden="true"><span data-sv-quiz-stepbar style="width:<?php echo esc_attr( count( $questions ) ? round( 100 / count( $questions ) ) : 100 ); ?>%"></span></span>
					</div>
				<?php endif; ?>
				<?php foreach ( $questions as $i => $q ) : ?>
					<fieldset class="sv-quiz__q" data-question-id="<?php echo esc_attr( $q['id'] ); ?>" data-question-type="<?php echo esc_attr( $q['type'] ); ?>" data-sv-question-index="<?php echo esc_attr( $i ); ?>"<?php echo ( $stepped && $i > 0 ) ? ' hidden' : ''; ?>>
						<legend><?php echo esc_html( ( $i + 1 ) . '. ' . $q['question'] ); ?> <span class="sv-quiz__points">(<?php echo esc_html( $q['points'] ); ?> <?php esc_html_e( 'pts', 'skillzversity-lms' ); ?>)</span></legend>
						<?php if ( class_exists( 'SV_Replica_Quiz' ) && SV_Replica_Quiz::supports( $q ) ) : ?>
						<?php echo SV_Replica_Quiz::render_question( $q ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in renderer. ?>
					<?php elseif ( $q['type'] === 'mcq' ) : ?>
							<?php foreach ( $q['options'] as $oi => $option ) : ?>
								<label class="sv-quiz__option">
									<input type="radio" name="q_<?php echo esc_attr( $q['id'] ); ?>" value="<?php echo esc_attr( $oi ); ?>">
									<span><?php echo esc_html( $option ); ?></span>
								</label>
							<?php endforeach; ?>
						<?php elseif ( $q['type'] === 'truefalse' ) : ?>
							<label class="sv-quiz__option"><input type="radio" name="q_<?php echo esc_attr( $q['id'] ); ?>" value="true"> <span><?php esc_html_e( 'True', 'skillzversity-lms' ); ?></span></label>
							<label class="sv-quiz__option"><input type="radio" name="q_<?php echo esc_attr( $q['id'] ); ?>" value="false"> <span><?php esc_html_e( 'False', 'skillzversity-lms' ); ?></span></label>
						<?php else : ?>
							<textarea name="q_<?php echo esc_attr( $q['id'] ); ?>" rows="4" placeholder="<?php esc_attr_e( 'Write your answer…', 'skillzversity-lms' ); ?>"></textarea>
						<?php endif; ?>
						<div class="sv-quiz__feedback" hidden></div>
					</fieldset>
				<?php endforeach; ?>
				<?php if ( $stepped && count( $questions ) > 1 ) : ?>
					<div class="sv-quiz__nav" data-sv-quiz-nav>
						<button type="button" class="sv-btn sv-btn--ghost" data-sv-quiz-prev disabled><?php esc_html_e( '← Previous', 'skillzversity-lms' ); ?></button>
						<button type="button" class="sv-btn sv-btn--ghost" data-sv-quiz-next><?php esc_html_e( 'Next →', 'skillzversity-lms' ); ?></button>
					</div>
				<?php endif; ?>
				<button type="submit" class="sv-btn sv-btn--primary" data-sv-quiz-submit<?php echo ( $stepped && count( $questions ) > 1 ) ? ' hidden' : ''; ?>><?php esc_html_e( 'Submit quiz', 'skillzversity-lms' ); ?></button>
				<div class="sv-quiz__result" role="status" aria-live="polite"></div>
			</form>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}
}
