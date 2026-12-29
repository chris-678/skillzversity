<?php
/**
 * Phase 2 (Workstream C): Branded email notifications.
 *
 * Sends through wp_mail() so the sv-mailer plugin routes/logs delivery.
 * Every notification honours its toggle (Settings — Phase 2). Bulk sends
 * (announcements) are queued and processed by cron in batches of 25.
 *
 * Hooks consumed:
 *  - sv_user_enrolled($user_id, $course_id, $source)        [Phase 1]
 *  - sv_course_completed($user_id, $course_id)              [Phase 1]
 *  - sv_p2_withdraw_status_changed($id, $status, $user_id)  [Workstream C]
 *  - sv_p2_instructor_application_reviewed / _approved      [Workstream C]
 *  - assignment graded / Q&A answered / announcement hooks  [other workstreams;
 *    several candidate names are hooked defensively]
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Notifications {

	private static $registered = false;
	const QUEUE_OPTION = 'sv_p2_mail_queue';
	const BATCH_SIZE   = 25;

	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_action( 'sv_user_enrolled', array( __CLASS__, 'on_enrolled' ), 10, 3 );
		add_action( 'sv_course_completed', array( __CLASS__, 'on_completed' ), 10, 2 );
		add_action( 'sv_p2_withdraw_status_changed', array( __CLASS__, 'on_withdraw_changed' ), 10, 3 );
		add_action( 'sv_p2_instructor_application_reviewed', array( __CLASS__, 'on_application_reviewed' ), 10, 3 );
		add_action( 'sv_p2_instructor_application_submitted', array( __CLASS__, 'on_application_submitted' ), 10, 2 );

		// Assignment graded — candidate hook names from the assignments workstream.
		foreach ( array( 'sv_p2_assignment_graded', 'sv_assignment_graded', 'sv_p2_submission_graded' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_assignment_graded' ), 10, 4 );
		}
		// Q&A: Workstream B fires sv_p2_qa_posted($id, $user_id, $lesson_id,
		// $parent_id) for both questions and replies; a reply (parent_id > 0)
		// is the "answered" event. Candidate answered-hooks kept as fallback.
		add_action( 'sv_p2_qa_posted', array( __CLASS__, 'on_qa_posted' ), 10, 4 );
		foreach ( array( 'sv_p2_qa_answered', 'sv_qa_answered', 'sv_p2_question_answered' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_qa_answered' ), 10, 4 );
		}
		// Announcements — candidate hook names from the announcements workstream.
		foreach ( array( 'sv_p2_announcement_published', 'sv_announcement_published', 'sv_p2_announcement_created' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_announcement' ), 10, 3 );
		}

		add_action( 'sv_p2_process_mail_queue', array( __CLASS__, 'process_queue' ) );
	}

	// ---------------------------------------------------------------------
	// Sending core
	// ---------------------------------------------------------------------

	public static function enabled( $key ) {
		return (bool) get_option( 'sv_p2_notify_' . $key, 1 );
	}

	/** Logo URL for emails: theme lockup when present, else ''. */
	public static function logo_url() {
		$path = get_stylesheet_directory() . '/assets/img/logo-lockup-dark.png';
		if ( file_exists( $path ) ) {
			return get_stylesheet_directory_uri() . '/assets/img/logo-lockup-dark.png';
		}
		$icon = get_site_icon_url( 256 );
		return $icon ? $icon : '';
	}

	/** Branded HTML wrapper. $body_html is trusted internal markup. */
	public static function template( $heading, $body_html, $cta_url = '', $cta_label = '' ) {
		$brand = get_option( 'sv_certificate_brand', 'Skillzversity' );
		$logo  = self::logo_url();
		$head  = $logo
			? '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $brand ) . '" width="220" style="display:block;height:auto;max-width:220px">'
			: '<span style="font-size:24px;font-weight:700;color:#123a5f">' . esc_html( $brand ) . '</span>';
		$cta = '';
		if ( $cta_url && $cta_label ) {
			$cta = '<p style="margin:24px 0"><a href="' . esc_url( $cta_url ) . '" style="background:#123a5f;color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:6px;display:inline-block;font-weight:600">' . esc_html( $cta_label ) . '</a></p>';
		}
		return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f4f6f8;font-family:Arial,Helvetica,sans-serif">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:28px 12px">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #e2e8f0">'
			. '<tr><td style="padding:22px 28px;border-bottom:3px solid #f59e0b">' . $head . '</td></tr>'
			. '<tr><td style="padding:26px 28px;color:#1e293b;font-size:15px;line-height:1.6">'
			. '<h1 style="font-size:20px;margin:0 0 14px;color:#123a5f">' . esc_html( $heading ) . '</h1>'
			. $body_html . $cta
			. '</td></tr>'
			. '<tr><td style="padding:16px 28px;background:#f8fafc;color:#64748b;font-size:12px">'
			. esc_html( sprintf( __( 'You received this email from %s because of activity on your account.', 'skillzversity-lms' ), $brand ) )
			. ' <a href="' . esc_url( home_url( '/' ) ) . '" style="color:#123a5f">' . esc_html( home_url( '/' ) ) . '</a>'
			. '</td></tr></table></td></tr></table></body></html>';
	}

	/**
	 * Send one notification. $toggle is the settings key suffix
	 * (enrollment, completion, announcement, assignment_graded,
	 * qa_answered, withdraw) or '' for always-send operational mail.
	 */
	public static function send( $to, $subject, $heading, $body_html, $cta_url = '', $cta_label = '', $toggle = '' ) {
		if ( '' !== $toggle && ! self::enabled( $toggle ) ) {
			return false;
		}
		if ( is_numeric( $to ) ) {
			$user = get_userdata( (int) $to );
			if ( ! $user ) {
				return false;
			}
			$to = $user->user_email;
		}
		if ( ! is_email( $to ) ) {
			return false;
		}
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		return wp_mail( $to, $subject, self::template( $heading, $body_html, $cta_url, $cta_label ), $headers );
	}

	// ---------------------------------------------------------------------
	// Bulk queue (cron batches of 25)
	// ---------------------------------------------------------------------

	/** Queue a bulk send. Recipients: user IDs or emails. */
	public static function queue_bulk( $recipients, $subject, $heading, $body_html, $cta_url = '', $cta_label = '', $toggle = 'announcement' ) {
		$recipients = array_values( array_unique( array_filter( (array) $recipients ) ) );
		if ( empty( $recipients ) ) {
			return 0;
		}
		$queue   = get_option( self::QUEUE_OPTION, array() );
		$queue   = is_array( $queue ) ? $queue : array();
		$queue[] = array(
			'recipients' => $recipients,
			'subject'    => $subject,
			'heading'    => $heading,
			'body'       => $body_html,
			'cta_url'    => $cta_url,
			'cta_label'  => $cta_label,
			'toggle'     => $toggle,
		);
		update_option( self::QUEUE_OPTION, $queue, false );
		if ( ! wp_next_scheduled( 'sv_p2_process_mail_queue' ) ) {
			wp_schedule_single_event( time() + 10, 'sv_p2_process_mail_queue' );
		}
		return count( $recipients );
	}

	public static function process_queue() {
		$queue = get_option( self::QUEUE_OPTION, array() );
		if ( ! is_array( $queue ) || empty( $queue ) ) {
			return;
		}
		$job   = $queue[0];
		$batch = array_splice( $job['recipients'], 0, self::BATCH_SIZE );
		foreach ( $batch as $recipient ) {
			self::send( $recipient, $job['subject'], $job['heading'], $job['body'], $job['cta_url'], $job['cta_label'], $job['toggle'] );
		}
		if ( empty( $job['recipients'] ) ) {
			array_shift( $queue );
		} else {
			$queue[0] = $job;
		}
		update_option( self::QUEUE_OPTION, $queue, false );
		if ( ! empty( $queue ) ) {
			wp_schedule_single_event( time() + 30, 'sv_p2_process_mail_queue' );
		}
	}

	// ---------------------------------------------------------------------
	// Event handlers
	// ---------------------------------------------------------------------

	public static function on_enrolled( $user_id, $course_id, $source = '' ) {
		$user   = get_userdata( $user_id );
		$course = get_post( $course_id );
		if ( ! $user || ! $course ) {
			return;
		}
		$body = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( 'You are now enrolled in "%s". Your lessons are ready whenever you are — pick up right where the course begins.', 'skillzversity-lms' ), $course->post_title ) ) . '</p>';
		self::send(
			$user->user_email,
			sprintf( __( 'You are enrolled: %s', 'skillzversity-lms' ), $course->post_title ),
			__( 'Enrollment confirmed', 'skillzversity-lms' ),
			$body,
			SV_LMS::learn_url( $course_id ),
			__( 'Start learning', 'skillzversity-lms' ),
			'enrollment'
		);
	}

	public static function on_completed( $user_id, $course_id ) {
		$user   = get_userdata( $user_id );
		$course = get_post( $course_id );
		if ( ! $user || ! $course ) {
			return;
		}
		$cert     = SV_Certificates::get_for_user_course( $user_id, $course_id );
		$cert_url = $cert ? SV_Certificates::url( $cert->cert_code ) : home_url( '/dashboard/' );
		$body     = '<p>' . esc_html( sprintf( __( 'Congratulations %s!', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( 'You have completed "%s". Your certificate is ready to view, verify and download as a PDF.', 'skillzversity-lms' ), $course->post_title ) ) . '</p>';
		self::send(
			$user->user_email,
			sprintf( __( 'Course completed: %s', 'skillzversity-lms' ), $course->post_title ),
			__( 'You did it — course complete', 'skillzversity-lms' ),
			$body,
			$cert_url,
			__( 'View my certificate', 'skillzversity-lms' ),
			'completion'
		);
	}

	public static function on_withdraw_changed( $withdrawal_id, $status, $instructor_id ) {
		$user = get_userdata( $instructor_id );
		if ( ! $user ) {
			return;
		}
		global $wpdb;
		$table      = SV_DB::table( 'withdrawals' );
		$withdrawal = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $withdrawal_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$amount     = $withdrawal ? (float) $withdrawal->amount : 0;
		$money      = class_exists( 'SV_P2_Instructors' ) ? SV_P2_Instructors::money( $amount ) : number_format_i18n( $amount, 2 );
		$money      = html_entity_decode( wp_strip_all_tags( $money ), ENT_QUOTES, 'UTF-8' ); // Subjects/bodies are plain-text contexts for the symbol.
		$messages   = array(
			'pending'  => __( 'We received your withdrawal request and it is awaiting review.', 'skillzversity-lms' ),
			'approved' => __( 'Your withdrawal has been approved and is being processed.', 'skillzversity-lms' ),
			'paid'     => __( 'Your withdrawal has been paid.', 'skillzversity-lms' ),
			'rejected' => __( 'Your withdrawal request could not be approved. The amount remains in your balance.', 'skillzversity-lms' ),
		);
		$body = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
			. '<p>' . esc_html( $messages[ $status ] ?? __( 'Your withdrawal status changed.', 'skillzversity-lms' ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( 'Amount: %s · Status: %s', 'skillzversity-lms' ), $money, ucfirst( $status ) ) ) . '</p>';
		if ( $withdrawal && $withdrawal->reference ) {
			$body .= '<p>' . esc_html( sprintf( __( 'Payout reference: %s', 'skillzversity-lms' ), $withdrawal->reference ) ) . '</p>';
		}
		self::send(
			$user->user_email,
			sprintf( __( 'Withdrawal %s: %s', 'skillzversity-lms' ), $status, $money ),
			__( 'Withdrawal update', 'skillzversity-lms' ),
			$body,
			home_url( '/dashboard/' ),
			__( 'View earnings', 'skillzversity-lms' ),
			'withdraw'
		);
		// New requests also alert the admin inbox.
		if ( 'pending' === $status ) {
			self::send(
				get_option( 'admin_email' ),
				sprintf( __( 'New withdrawal request: %s from %s', 'skillzversity-lms' ), $money, $user->display_name ),
				__( 'Withdrawal request to review', 'skillzversity-lms' ),
				'<p>' . esc_html( sprintf( __( '%1$s requested a withdrawal of %2$s. Review it under Skillzversity LMS → Earnings & Withdrawals.', 'skillzversity-lms' ), $user->display_name, $money ) ) . '</p>',
				admin_url( 'admin.php?page=sv-p2-earnings' ),
				__( 'Review withdrawal', 'skillzversity-lms' ),
				'withdraw'
			);
		}
	}

	public static function on_application_submitted( $user_id, $application_id ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		self::send(
			get_option( 'admin_email' ),
			sprintf( __( 'New instructor application: %s', 'skillzversity-lms' ), $user->display_name ),
			__( 'Instructor application to review', 'skillzversity-lms' ),
			'<p>' . esc_html( sprintf( __( '%s applied to become an instructor. Review the application under Skillzversity LMS → Instructor Applications.', 'skillzversity-lms' ), $user->display_name ) ) . '</p>',
			admin_url( 'admin.php?page=sv-p2-applications' ),
			__( 'Review application', 'skillzversity-lms' )
		);
	}

	public static function on_application_reviewed( $user_id, $application_id, $decision ) {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		if ( 'approved' === $decision ) {
			$body = '<p>' . esc_html( sprintf( __( 'Welcome aboard, %s!', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
				. '<p>' . esc_html__( 'Your instructor application was approved. You can now create courses, complete your instructor profile and track your earnings.', 'skillzversity-lms' ) . '</p>';
			self::send( $user->user_email, __( 'Your instructor application was approved', 'skillzversity-lms' ), __( 'You are now a Skillzversity instructor', 'skillzversity-lms' ), $body, home_url( '/dashboard/' ), __( 'Open instructor dashboard', 'skillzversity-lms' ) );
		} else {
			$body = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
				. '<p>' . esc_html__( 'Thank you for applying to teach on Skillzversity. After review we are not able to approve your application at this time. You are welcome to apply again with an updated sample lesson.', 'skillzversity-lms' ) . '</p>';
			self::send( $user->user_email, __( 'Update on your instructor application', 'skillzversity-lms' ), __( 'Instructor application update', 'skillzversity-lms' ), $body );
		}
	}

	/**
	 * Assignment graded. Workstream B fires
	 * sv_p2_assignment_graded($submission_id, $grader_id, $passed) against
	 * sv_assignment_submissions (lesson-based assignments), so a numeric
	 * first argument is resolved as a submission ID first. Array payloads
	 * and ($user_id, $assignment_id, $score, $course_id) remain supported.
	 */
	public static function on_assignment_graded( $a = null, $b = null, $c = null, $d = null ) {
		$user_id = 0;
		$course_id = 0;
		$score = null;
		$title = '';
		if ( is_array( $a ) ) {
			$user_id   = (int) ( $a['user_id'] ?? $a['student_id'] ?? 0 );
			$course_id = (int) ( $a['course_id'] ?? 0 );
			$score     = $a['score'] ?? $a['grade'] ?? null;
			$title     = (string) ( $a['assignment_title'] ?? $a['title'] ?? '' );
		} elseif ( is_numeric( $a ) ) {
			global $wpdb;
			foreach ( array( 'assignment_submissions', 'p2_assignment_submissions', 'p2_submissions' ) as $short ) {
				$table = SV_DB::table( $short );
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					continue;
				}
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $a ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $row && isset( $row->user_id ) ) {
					$user_id   = (int) $row->user_id;
					$score     = $row->score_percent ?? $row->score ?? $row->grade ?? null;
					$course_id = (int) ( $row->course_id ?? 0 );
					if ( ! empty( $row->lesson_id ) ) {
						$title = get_the_title( (int) $row->lesson_id );
						if ( ! $course_id ) {
							$course_id = SV_CPT::item_course_id( (int) $row->lesson_id );
						}
					}
					break;
				}
			}
			if ( ! $user_id && is_numeric( $b ) ) {
				// Fallback signature: ($user_id, $assignment_id, $score, $course_id).
				$user_id   = (int) $a;
				$score     = $c;
				$course_id = (int) $d;
			}
		}
		$user = $user_id ? get_userdata( $user_id ) : null;
		if ( ! $user ) {
			return;
		}
		$course = $course_id ? get_post( $course_id ) : null;
		$body   = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( 'Your assignment%s has been graded.%s', 'skillzversity-lms' ), $title ? ' "' . $title . '"' : '', null !== $score && '' !== $score ? ' ' . sprintf( __( 'Score: %s', 'skillzversity-lms' ), $score ) : '' ) ) . '</p>';
		self::send(
			$user->user_email,
			__( 'Your assignment has been graded', 'skillzversity-lms' ),
			__( 'Assignment graded', 'skillzversity-lms' ),
			$body,
			$course_id ? SV_LMS::learn_url( $course_id ) : home_url( '/dashboard/' ),
			__( 'View feedback', 'skillzversity-lms' ),
			'assignment_graded'
		);
	}

	/**
	 * Q&A reply posted (Workstream B: sv_p2_qa_posted). When the new post
	 * is a reply (parent_id > 0), notify the question's author — unless
	 * they wrote the reply themselves.
	 */
	public static function on_qa_posted( $id, $user_id, $lesson_id, $parent_id ) {
		if ( ! $parent_id ) {
			return; // A new question, not an answer.
		}
		global $wpdb;
		$table = SV_DB::table( 'qa' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return;
		}
		$question = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $parent_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $question || (int) $question->user_id === (int) $user_id ) {
			return;
		}
		$asker = get_userdata( (int) $question->user_id );
		if ( ! $asker ) {
			return;
		}
		$course_id = (int) ( $question->course_id ?? 0 );
		if ( ! $course_id && $lesson_id ) {
			$course_id = SV_CPT::item_course_id( (int) $lesson_id );
		}
		$excerpt = mb_strimwidth( wp_strip_all_tags( (string) ( $question->body ?? '' ) ), 0, 120, '…' );
		$body    = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $asker->display_name ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( 'Your question%s has a new answer.', 'skillzversity-lms' ), $excerpt ? ' "' . $excerpt . '"' : '' ) ) . '</p>';
		self::send(
			$asker->user_email,
			__( 'Your question was answered', 'skillzversity-lms' ),
			__( 'Q&A update', 'skillzversity-lms' ),
			$body,
			$course_id ? SV_LMS::learn_url( $course_id ) : home_url( '/dashboard/' ),
			__( 'Read the answer', 'skillzversity-lms' ),
			'qa_answered'
		);
	}

	/**
	 * Q&A answered (fallback signatures). Accepts
	 * ($question_id, $answer_id, $course_id), ($user_id, $course_id),
	 * or an array payload.
	 */
	public static function on_qa_answered( $a = null, $b = null, $c = null, $d = null ) {
		$user_id   = 0;
		$course_id = 0;
		$question  = '';
		if ( is_array( $a ) ) {
			$user_id   = (int) ( $a['user_id'] ?? $a['asker_id'] ?? $a['question_author'] ?? 0 );
			$course_id = (int) ( $a['course_id'] ?? 0 );
			$question  = (string) ( $a['question_title'] ?? $a['title'] ?? '' );
		} elseif ( is_numeric( $a ) ) {
			// Treat $a as a question ID and look up its author.
			global $wpdb;
			foreach ( array( 'p2_questions', 'qa_questions', 'p2_qa_questions', 'questions' ) as $short ) {
				$table = SV_DB::table( $short );
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					continue;
				}
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $a ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( $row ) {
					$user_id   = (int) ( $row->user_id ?? $row->author_id ?? $row->asker_id ?? 0 );
					$course_id = (int) ( $row->course_id ?? $c ?? 0 );
					$question  = (string) ( $row->title ?? $row->question ?? '' );
					break;
				}
			}
			if ( ! $user_id && is_numeric( $b ) && get_userdata( (int) $b ) ) {
				$user_id = (int) $b;
			}
			if ( ! $course_id && is_numeric( $c ) ) {
				$course_id = (int) $c;
			}
		}
		$user = $user_id ? get_userdata( $user_id ) : null;
		if ( ! $user ) {
			return;
		}
		$body = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( 'Your question%s has a new answer.', 'skillzversity-lms' ), $question ? ' "' . mb_strimwidth( $question, 0, 120, '…' ) . '"' : '' ) ) . '</p>';
		self::send(
			$user->user_email,
			__( 'Your question was answered', 'skillzversity-lms' ),
			__( 'Q&A update', 'skillzversity-lms' ),
			$body,
			$course_id ? SV_LMS::learn_url( $course_id ) : home_url( '/dashboard/' ),
			__( 'Read the answer', 'skillzversity-lms' ),
			'qa_answered'
		);
	}

	/**
	 * Announcement published: queue an email to the course's students
	 * (or all students when no course is given). Accepts
	 * ($announcement_id, $course_id) or an array payload with
	 * title/body/course_id.
	 */
	public static function on_announcement( $a = null, $b = null, $c = null ) {
		if ( class_exists( 'SV_P2_Tools' ) && ! SV_P2_Tools::addon_enabled( 'announcements' ) ) {
			return;
		}
		// Workstream B's announcements module owns announcement email
		// (per-announcement "email students" choice, cron batches of 25).
		// When it is present, sending here too would double-email students,
		// so this handler is only the fallback for when B is absent.
		if ( class_exists( 'SV_P2_Announcements' ) ) {
			return;
		}
		$course_id = 0;
		$title     = __( 'Course announcement', 'skillzversity-lms' );
		$text      = '';
		if ( is_array( $a ) ) {
			$course_id = (int) ( $a['course_id'] ?? 0 );
			$title     = (string) ( $a['title'] ?? $title );
			$text      = (string) ( $a['body'] ?? $a['content'] ?? '' );
		} elseif ( is_numeric( $a ) ) {
			$course_id = (int) $b;
			$post      = get_post( (int) $a );
			if ( $post ) {
				$title = $post->post_title;
				$text  = $post->post_content;
				if ( ! $course_id ) {
					$course_id = (int) get_post_meta( $post->ID, '_sv_course_id', true );
				}
			} else {
				global $wpdb;
				foreach ( array( 'p2_announcements', 'announcements' ) as $short ) {
					$table = SV_DB::table( $short );
					if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
						continue;
					}
					$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $a ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					if ( $row ) {
						$title     = (string) ( $row->title ?? $title );
						$text      = (string) ( $row->body ?? $row->content ?? '' );
						$course_id = (int) ( $row->course_id ?? $course_id );
						break;
					}
				}
			}
		}
		global $wpdb;
		$enrollments = SV_DB::table( 'enrollments' );
		if ( $course_id ) {
			$recipients = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$enrollments} WHERE course_id = %d", $course_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$recipients = $wpdb->get_col( "SELECT DISTINCT user_id FROM {$enrollments}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$course = $course_id ? get_post( $course_id ) : null;
		$body   = '<p>' . esc_html( $course ? sprintf( __( 'A new announcement was posted in "%s":', 'skillzversity-lms' ), $course->post_title ) : __( 'A new announcement was posted:', 'skillzversity-lms' ) ) . '</p>'
			. '<div style="background:#f8fafc;border-left:3px solid #f59e0b;padding:12px 16px;margin:14px 0"><strong>' . esc_html( $title ) . '</strong>'
			. ( $text ? '<div style="margin-top:6px">' . wp_kses_post( wpautop( $text ) ) . '</div>' : '' ) . '</div>';
		self::queue_bulk(
			array_map( 'intval', (array) $recipients ),
			sprintf( __( 'Announcement: %s', 'skillzversity-lms' ), $title ),
			__( 'Course announcement', 'skillzversity-lms' ),
			$body,
			$course_id ? SV_LMS::learn_url( $course_id ) : home_url( '/dashboard/' ),
			__( 'Open course', 'skillzversity-lms' ),
			'announcement'
		);
	}
}
