<?php
/**
 * Phase 2 (Workstream C): Branded email notifications.
 *
 * Sends through wp_mail() so the sv-mailer plugin routes/logs delivery.
 * Every notification honours its toggle in the unified settings
 * (Settings → Email); legacy sv_p2_notify_* options remain as fallback
 * when SV_Settings is unavailable. Bulk sends are queued and processed
 * by cron using the Email Cron settings (batch size + interval); with
 * cron disabled, bulk sends go out immediately in-request.
 *
 * Hooks consumed:
 *  - sv_user_enrolled($user_id, $course_id, $source)        [Phase 1]
 *  - sv_course_completed($user_id, $course_id)              [Phase 1]
 *  - sv_quiz_submitted / sv_quiz_graded                     [Quiz / enforcement]
 *  - sv_p2_assignment_submitted / _graded                   [Assignments]
 *  - sv_certificate_issued($user_id, $course_id, $code)     [Certificates]
 *  - sv_p2_qa_posted / answered hooks                       [Q&A]
 *  - sv_p2_announcement_created                             [Announcements]
 *  - sv_p2_review_submitted($id, $user_id, $course_id)      [Reviews]
 *  - sv_p2_withdraw_status_changed($id, $status, $user_id)  [Instructors]
 *  - sv_p2_instructor_application_submitted / _reviewed     [Instructors]
 *  - sv_course_approved / _rejected / _submitted_for_review [Enforcement]
 *  - sv_subscription_granted($user_id, $plan_id, $sub_id, $order_id)
 *  - woocommerce_order_status_completed / _processing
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
		add_action( 'sv_quiz_submitted', array( __CLASS__, 'on_quiz_graded' ), 10, 4 );
		add_action( 'sv_quiz_graded', array( __CLASS__, 'on_quiz_graded' ), 10, 5 );
		add_action( 'sv_p2_assignment_submitted', array( __CLASS__, 'on_assignment_submitted' ), 10, 3 );
		add_action( 'sv_certificate_issued', array( __CLASS__, 'on_certificate_issued' ), 10, 3 );
		add_action( 'sv_p2_withdraw_status_changed', array( __CLASS__, 'on_withdraw_changed' ), 10, 3 );
		add_action( 'sv_p2_instructor_application_reviewed', array( __CLASS__, 'on_application_reviewed' ), 10, 3 );
		add_action( 'sv_p2_instructor_application_submitted', array( __CLASS__, 'on_application_submitted' ), 10, 2 );
		add_action( 'sv_course_approved', array( __CLASS__, 'on_course_approved' ), 10, 2 );
		add_action( 'sv_course_rejected', array( __CLASS__, 'on_course_rejected' ), 10, 2 );
		add_action( 'sv_course_submitted_for_review', array( __CLASS__, 'on_course_submitted' ), 10, 2 );
		add_action( 'sv_p2_review_submitted', array( __CLASS__, 'on_review_submitted' ), 10, 3 );
		add_action( 'sv_subscription_granted', array( __CLASS__, 'on_subscription_granted' ), 10, 4 );
		add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'on_order_completed' ), 10, 1 );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_order_completed' ), 10, 1 );

		// Assignment graded — candidate hook names from the assignments workstream.
		foreach ( array( 'sv_p2_assignment_graded', 'sv_assignment_graded', 'sv_p2_submission_graded' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_assignment_graded' ), 10, 4 );
		}
		// Q&A: sv_p2_qa_posted($id, $user_id, $lesson_id, $parent_id);
		// a reply (parent_id > 0) is the "answered" event.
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
	// Settings
	// ---------------------------------------------------------------------

	/**
	 * Event key → unified settings key. send() toggle arguments may be
	 * a short event key ('enrollment'), a full settings key
	 * ('email_student_enrolled'), or '' for always-send operational mail.
	 */
	public static function toggle_map() {
		return array(
			// Legacy Phase 2 keys.
			'enrollment'            => 'email_student_enrolled',
			'completion'            => 'email_student_completed',
			'announcement'          => 'email_student_announcement',
			'assignment_graded'     => 'email_student_assignment_graded',
			'qa_answered'           => 'email_student_qa_answered',
			'withdraw'              => 'email_instructor_withdraw',
			// Students.
			'quiz_submitted'        => 'email_student_quiz_submitted',
			'assignment_submitted'  => 'email_student_assignment_submitted',
			'certificate'           => 'email_student_certificate',
			'certificate_earned'    => 'email_student_certificate',
			'order_completed'       => 'email_student_order_completed',
			'subscription_renewed'  => 'email_student_subscription_renewed',
			// Instructors.
			'instructor_new_enrolment' => 'email_instructor_new_enrolment',
			'new_enrolment'         => 'email_instructor_new_enrolment',
			'course_approved'       => 'email_instructor_course_approved',
			'course_rejected'       => 'email_instructor_course_rejected',
			'instructor_withdraw'   => 'email_instructor_withdraw',
			'new_review'            => 'email_instructor_new_review',
			// Admin.
			'admin_new_instructor'  => 'email_admin_new_instructor',
			'admin_new_course'      => 'email_admin_new_course',
			'admin_new_order'       => 'email_admin_new_order',
			'admin_withdraw'        => 'email_admin_withdraw',
		);
	}

	public static function enabled( $key ) {
		if ( '' === $key || null === $key ) {
			return true;
		}
		$map = self::toggle_map();
		$settings_key = $map[ $key ] ?? ( 0 === strpos( (string) $key, 'email_' ) ? (string) $key : '' );
		if ( class_exists( 'SV_Settings' ) && '' !== $settings_key ) {
			return SV_Settings::bool( $settings_key, true );
		}
		// Fallback: legacy per-event options (Phase 2 settings screen).
		return (bool) get_option( 'sv_p2_notify_' . $key, 1 );
	}

	public static function brand() {
		if ( class_exists( 'SV_Settings' ) ) {
			$brand = trim( (string) SV_Settings::get( 'cert_brand_name', '' ) );
			if ( '' !== $brand ) {
				return $brand;
			}
		}
		return (string) get_option( 'sv_certificate_brand', 'Skillzversity' );
	}

	public static function cron_enabled() {
		return class_exists( 'SV_Settings' ) ? SV_Settings::bool( 'email_cron_enable', true ) : true;
	}

	public static function batch_size() {
		if ( class_exists( 'SV_Settings' ) ) {
			$size = (int) SV_Settings::get( 'emails_per_batch', self::BATCH_SIZE );
			return max( 1, min( 500, $size ) );
		}
		return self::BATCH_SIZE;
	}

	public static function cron_interval() {
		if ( class_exists( 'SV_Settings' ) ) {
			$interval = (int) SV_Settings::get( 'email_cron_interval', 60 );
			return max( 10, $interval );
		}
		return 60;
	}

	public static function dashboard_url() {
		if ( class_exists( 'SV_Settings' ) ) {
			$page = (int) SV_Settings::get( 'dashboard_page', 0 );
			if ( $page ) {
				$url = get_permalink( $page );
				if ( $url ) {
					return $url;
				}
			}
		}
		return home_url( '/dashboard/' );
	}

	/** Course instructor user ID (_sv_instructor_id meta, else author). */
	public static function instructor_id_for_course( $course_id ) {
		if ( class_exists( 'SV_CPT' ) ) {
			return SV_CPT::instructor_id( (int) $course_id );
		}
		$id = (int) get_post_meta( $course_id, '_sv_instructor_id', true );
		if ( ! $id ) {
			$id = (int) get_post_field( 'post_author', $course_id );
		}
		return $id;
	}

	// ---------------------------------------------------------------------
	// Sending core
	// ---------------------------------------------------------------------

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
	public static function template( $heading, $body_html, $cta_url = '', $cta_label = '', $recipient = '' ) {
		if ( class_exists( 'Skillzversity\\Mailer\\EmailDesign' ) ) {
			return \Skillzversity\Mailer\EmailDesign::shell( array(
				'preheader' => $heading,
				'heading'   => $heading,
				'body'      => $body_html,
				'cta_url'   => $cta_url,
				'cta_label' => $cta_label,
				'recipient' => strtolower( trim( (string) $recipient ) ),
			) );
		}
		// Fallback (sv-mailer inactive): minimal wrapper.
		$brand = self::brand();
		$cta   = '';
		if ( $cta_url && $cta_label ) {
			$cta = '<p style="margin:24px 0"><a href="' . esc_url( $cta_url ) . '" style="background:#0B3DFF;color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:6px;display:inline-block;font-weight:600">' . esc_html( $cta_label ) . '</a></p>';
		}
		return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#FBFAF6;font-family:Arial,Helvetica,sans-serif">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:28px 12px">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #E8E3D8">'
			. '<tr><td style="padding:26px 28px;color:#101828;font-size:15px;line-height:1.6">'
			. '<h1 style="font-size:20px;margin:0 0 14px;color:#0A1F44">' . esc_html( $heading ) . '</h1>'
			. $body_html . $cta
			. '</td></tr></table></td></tr></table></body></html>';
	}

	/** Plain-text counterpart for a notification body. */
	public static function plain_text( $heading, $body_html, $cta_url = '', $cta_label = '', $recipient = '' ) {
		$text = preg_replace( '#</p>\s*<p[^>]*>#i', "\n\n", (string) $body_html );
		$text = preg_replace( '#<br\s*/?>#i', "\n", $text );
		$text = trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES, 'UTF-8' ) );
		if ( class_exists( 'Skillzversity\\Mailer\\EmailDesign' ) ) {
			return \Skillzversity\Mailer\EmailDesign::plain( array(
				'heading'   => $heading,
				'body_text' => $text,
				'cta_url'   => $cta_url,
				'cta_label' => $cta_label,
				'recipient' => strtolower( trim( (string) $recipient ) ),
			) );
		}
		return $heading . "\n\n" . $text . ( $cta_url ? "\n\n" . $cta_label . ': ' . $cta_url : '' ) . "\n";
	}

	/**
	 * Send one notification. $toggle is an event key (see toggle_map())
	 * or '' for always-send operational mail.
	 */
	public static function send( $to, $subject, $heading, $body_html, $cta_url = '', $cta_label = '', $toggle = '', $marketing = false ) {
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
		// Marketing mail honours the unsubscribe opt-out (A-4);
		// transactional mail (enrolment, completion, certificate,
		// order, quiz, verification) is never blocked by it.
		if ( ( $marketing || 'announcement' === $toggle ) && self::is_marketing_opted_out( $to ) ) {
			return false;
		}
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( class_exists( 'Skillzversity\\Mailer\\EmailDesign' ) ) {
			$headers[] = 'List-Unsubscribe: <' . \Skillzversity\Mailer\EmailDesign::unsubscribe_url( $to ) . '>, <mailto:' . \Skillzversity\Mailer\EmailDesign::SUPPORT_EMAIL . '?subject=Unsubscribe>';
			$headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
			\Skillzversity\Mailer\EmailDesign::queue_alt( self::plain_text( $heading, $body_html, $cta_url, $cta_label, $to ) );
		}
		return wp_mail( $to, $subject, self::template( $heading, $body_html, $cta_url, $cta_label, $to ), $headers );
	}

	/**
	 * Whether a recipient has opted out of marketing email: the
	 * sv_marketing_optout user flag written by the unsubscribe
	 * endpoint, or an unsubscribed newsletter subscriber row.
	 * Accepts a user ID or an email address.
	 */
	public static function is_marketing_opted_out( $user_id_or_email ) {
		$email = '';
		$user  = null;
		if ( is_numeric( $user_id_or_email ) ) {
			$user = get_userdata( (int) $user_id_or_email );
			if ( $user ) {
				$email = $user->user_email;
			}
		} else {
			$email = strtolower( trim( (string) $user_id_or_email ) );
			$user  = $email ? get_user_by( 'email', $email ) : null;
		}
		if ( $user && get_user_meta( (int) $user->ID, 'sv_marketing_optout', true ) ) {
			return true;
		}
		if ( '' !== $email ) {
			global $wpdb;
			$table = $wpdb->prefix . 'sv_subscribers';
			static $has_table = null;
			if ( null === $has_table ) {
				$has_table = ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			if ( $has_table ) {
				$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE email = %s LIMIT 1", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				if ( 'unsubscribed' === $status ) {
					return true;
				}
			}
		}
		return false;
	}

	// ---------------------------------------------------------------------
	// Bulk queue (cron batches per Email Cron settings)
	// ---------------------------------------------------------------------

	/**
	 * Queue a bulk send. Recipients: user IDs or emails.
	 * With email cron disabled, sends immediately in-request (in
	 * batches of emails_per_batch) instead of scheduling.
	 *
	 * @return int recipients accepted (queued or sent).
	 */
	public static function queue_bulk( $recipients, $subject, $heading, $body_html, $cta_url = '', $cta_label = '', $toggle = 'announcement', $marketing = null ) {
		$recipients = array_values( array_unique( array_filter( (array) $recipients ) ) );
		if ( empty( $recipients ) ) {
			return 0;
		}
		if ( '' !== $toggle && ! self::enabled( $toggle ) ) {
			return 0;
		}
		// Announcements are marketing by definition; other bulk
		// callers state it explicitly. Opted-out recipients are
		// dropped before queueing (send() re-checks at delivery).
		$is_marketing = null === $marketing ? ( 'announcement' === $toggle ) : (bool) $marketing;
		if ( $is_marketing ) {
			$recipients = array_values( array_filter( $recipients, static function ( $recipient ) {
				return ! self::is_marketing_opted_out( $recipient );
			} ) );
			if ( empty( $recipients ) ) {
				return 0;
			}
		}
		if ( ! self::cron_enabled() ) {
			$sent = 0;
			foreach ( array_chunk( $recipients, self::batch_size() ) as $chunk ) {
				foreach ( $chunk as $recipient ) {
					if ( self::send( $recipient, $subject, $heading, $body_html, $cta_url, $cta_label, $toggle, $is_marketing ) ) {
						$sent++;
					}
				}
			}
			return $sent;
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
			'marketing'  => $is_marketing,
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
		$batch = array_splice( $job['recipients'], 0, self::batch_size() );
		$job_marketing = isset( $job['marketing'] ) ? (bool) $job['marketing'] : ( 'announcement' === ( $job['toggle'] ?? '' ) );
		foreach ( $batch as $recipient ) {
			self::send( $recipient, $job['subject'], $job['heading'], $job['body'], $job['cta_url'], $job['cta_label'], $job['toggle'], $job_marketing );
		}
		if ( empty( $job['recipients'] ) ) {
			array_shift( $queue );
		} else {
			$queue[0] = $job;
		}
		update_option( self::QUEUE_OPTION, $queue, false );
		if ( ! empty( $queue ) ) {
			wp_schedule_single_event( time() + self::cron_interval(), 'sv_p2_process_mail_queue' );
		}
	}

	// ---------------------------------------------------------------------
	// Event handlers — students
	// ---------------------------------------------------------------------

	/** Enrollment sources that must never trigger student email (migration/import/bulk). */
	private static function silent_sources() {
		return array( 'tutor-migration', 'tutor-bundle-migration', 'migration', 'import', 'bulk', 'seed', 'backfill' );
	}

	private static function is_silent_source( $source ) {
		return in_array( sanitize_key( (string) $source ), self::silent_sources(), true );
	}

	/**
	 * Silent when the firing source is a migration/import source, or the
	 * enrollment itself was created by one (completion/certificate hooks
	 * carry no source, so the enrollment row is the record).
	 */
	private static function is_silent_enrollment( $user_id, $course_id, $source = '' ) {
		if ( self::is_silent_source( $source ) ) {
			return true;
		}
		if ( class_exists( 'SV_Enrollment' ) ) {
			$enrollment = SV_Enrollment::get_enrollment( $user_id, $course_id );
			if ( $enrollment && isset( $enrollment->source ) ) {
				return self::is_silent_source( $enrollment->source );
			}
		}
		return false;
	}

	/**
	 * Claim a once-only send: returns a lock name when this caller may
	 * send, false when the mail already went out (or is in flight).
	 * The sent-flag is written by finish_once() only after a successful
	 * send, so a failed send never consumes the once.
	 */
	private static function claim_once( $user_id, $sent_key ) {
		if ( get_user_meta( (int) $user_id, $sent_key, true ) ) {
			return false;
		}
		$lock = 'sv_once_' . md5( (int) $user_id . ':' . $sent_key );
		if ( get_transient( $lock ) ) {
			return false;
		}
		set_transient( $lock, 1, MINUTE_IN_SECONDS );
		return $lock;
	}

	/** Record a claimed once-send: flag after success (or toggle-off suppression), always release the lock. */
	private static function finish_once( $user_id, $sent_key, $lock, $sent, $toggle ) {
		if ( $sent || ! self::enabled( $toggle ) ) {
			update_user_meta( (int) $user_id, $sent_key, current_time( 'mysql' ) );
		}
		delete_transient( $lock );
	}

	public static function on_enrolled( $user_id, $course_id, $source = '' ) {
		// Anti-spam guard (2026-12-16): migration/import enrollments are not
		// new signups — never email students for them.
		if ( self::is_silent_enrollment( $user_id, $course_id, $source ) ) {
			return;
		}
		// Buyer rule (QA-05): a paid (WooCommerce) enrolment is covered
		// by the WooCommerce order-complete email, so no separate
		// enrolment email is sent. The once-flag is consumed so later
		// hook fires stay silent; the instructor is still notified.
		// Gift enrolments keep their email (the recipient bought nothing).
		if ( self::is_paid_source( $user_id, $course_id, $source ) ) {
			$paid_key = 'sv_enroll_email_sent_' . (int) $course_id;
			if ( ! get_user_meta( (int) $user_id, $paid_key, true ) ) {
				update_user_meta( (int) $user_id, $paid_key, current_time( 'mysql' ) );
				$paid_user   = get_userdata( $user_id );
				$paid_course = get_post( $course_id );
				if ( $paid_user && $paid_course ) {
					self::notify_instructor_new_enrolment( $paid_user, $paid_course );
				}
			}
			return;
		}
		// Anti-spam guard: one enrollment email per student per course, ever.
		// Re-enrolls, status refreshes and repeat hook fires stay silent.
		$sent_key = 'sv_enroll_email_sent_' . (int) $course_id;
		$lock = self::claim_once( $user_id, $sent_key );
		if ( ! $lock ) {
			return;
		}
		$user   = get_userdata( $user_id );
		$course = get_post( $course_id );
		if ( ! $user || ! $course ) {
			delete_transient( $lock );
			return;
		}
		$first = $user->first_name ? $user->first_name : $user->display_name;
		$body  = '<p style="margin:0 0 14px;">' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $first ) ) . '</p>'
			. '<p style="margin:0 0 14px;">' . esc_html( sprintf( __( 'You are enrolled in %s. Your lessons are ready whenever you are — your route continues from lesson one.', 'skillzversity-lms' ), $course->post_title ) ) . '</p>'
			. '<p style="margin:0;">' . esc_html__( 'A good way to begin: watch the first lesson, then set aside 30 minutes a day. Small, steady progress is how careers are built.', 'skillzversity-lms' ) . '</p>';
		if ( class_exists( 'Skillzversity\\Mailer\\EmailDesign' ) ) {
			$body .= \Skillzversity\Mailer\EmailDesign::details_table( array(
				__( 'Course', 'skillzversity-lms' ) => esc_html( $course->post_title ),
				__( 'Access', 'skillzversity-lms' ) => esc_html__( 'Lifetime access, on any device', 'skillzversity-lms' ),
				__( 'Certificate', 'skillzversity-lms' ) => esc_html__( 'Verifiable certificate on completion', 'skillzversity-lms' ),
			) );
		}
		$sent = self::send(
			$user->user_email,
			sprintf( __( 'Enrolment confirmed: %s', 'skillzversity-lms' ), $course->post_title ),
			__( 'Enrolment confirmed', 'skillzversity-lms' ),
			$body,
			SV_LMS::learn_url( $course_id ),
			__( 'Start lesson one', 'skillzversity-lms' ),
			'enrollment'
		);
		self::finish_once( $user_id, $sent_key, $lock, $sent, 'enrollment' );
		if ( ! $sent && self::enabled( 'enrollment' ) ) {
			return; // Send failed: once not consumed; instructor mail waits for the retry.
		}

		self::notify_instructor_new_enrolment( $user, $course );
	}

	/**
	 * Paid enrolment: the firing source, else the enrollment row, is a
	 * paid source. J1-4 (QA 2026-12-18): status_change firings (admin
	 * reactivation, replica status edits) carry no payment meaning of
	 * their own, so they must fall back to the enrollment row's stored
	 * source — previously any non-empty source skipped the lookup and
	 * paid learners received a duplicate enrolment email.
	 */
	private static function is_paid_source( $user_id, $course_id, $source = '' ) {
		$effective = sanitize_key( (string) $source );
		if ( ( '' === $effective || 'status_change' === $effective ) && class_exists( 'SV_Enrollment' ) ) {
			$enrollment = SV_Enrollment::get_enrollment( $user_id, $course_id );
			if ( $enrollment && isset( $enrollment->source ) ) {
				$effective = sanitize_key( (string) $enrollment->source );
			}
		}
		// Gift enrolments stay unpaid: the recipient bought nothing and
		// keeps the enrolment email (the buyer gets the order email).
		return in_array( $effective, array( 'woocommerce', 'bundle', 'subscription' ), true );
	}

	/** Instructor: new enrolment in their course. */
	private static function notify_instructor_new_enrolment( $user, $course ) {
		$instructor_id = self::instructor_id_for_course( $course->ID );
		if ( $instructor_id && $instructor_id !== (int) $user->ID ) {
			$instructor = get_userdata( $instructor_id );
			if ( $instructor ) {
				self::send(
					$instructor->user_email,
					sprintf( __( 'New enrolment: %s', 'skillzversity-lms' ), $course->post_title ),
					__( 'A student just enrolled', 'skillzversity-lms' ),
					'<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $instructor->display_name ) ) . '</p>'
						. '<p>' . esc_html( sprintf( __( '%1$s enrolled in your course "%2$s".', 'skillzversity-lms' ), $user->display_name, $course->post_title ) ) . '</p>',
					self::dashboard_url(),
					__( 'Open dashboard', 'skillzversity-lms' ),
					'instructor_new_enrolment'
				);
			}
		}
	}

	public static function on_completed( $user_id, $course_id ) {
		// Migration/import completions stay silent (QA-06), like enrollments.
		if ( self::is_silent_enrollment( $user_id, $course_id ) ) {
			return;
		}
		// Anti-spam guard (2026-12-16): one completion email per student per course, ever.
		$sent_key = 'sv_completion_email_sent_' . (int) $course_id;
		$lock = self::claim_once( $user_id, $sent_key );
		if ( ! $lock ) {
			return;
		}
		$user   = get_userdata( $user_id );
		$course = get_post( $course_id );
		if ( ! $user || ! $course ) {
			delete_transient( $lock );
			return;
		}
		$cert     = SV_Certificates::get_for_user_course( $user_id, $course_id );
		$cert_url = $cert ? SV_Certificates::url( $cert->cert_code ) : self::dashboard_url();
		$body     = '<p>' . esc_html( sprintf( __( 'Congratulations %s!', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( 'You have completed "%s". Your certificate is ready to view, verify and download as a PDF.', 'skillzversity-lms' ), $course->post_title ) ) . '</p>';
		$sent = self::send(
			$user->user_email,
			sprintf( __( 'Course completed: %s', 'skillzversity-lms' ), $course->post_title ),
			__( 'You did it — course complete', 'skillzversity-lms' ),
			$body,
			$cert_url,
			__( 'View my certificate', 'skillzversity-lms' ),
			'completion'
		);
		self::finish_once( $user_id, $sent_key, $lock, $sent, 'completion' );
	}

	/**
	 * Quiz graded/submitted. Accepts the Phase 1 signature
	 * ($user_id, $quiz_id, $attempt_id, $passed), an enforcement
	 * sv_quiz_graded payload, or an array. The attempt row is the
	 * source of truth for score/pass; a transient prevents duplicates
	 * when both hooks fire for one attempt.
	 */
	public static function on_quiz_graded( $a = null, $b = null, $c = null, $d = null, $e = null ) {
		$user_id    = 0;
		$quiz_id    = 0;
		$attempt_id = 0;
		if ( is_array( $a ) ) {
			$user_id    = (int) ( $a['user_id'] ?? $a['student_id'] ?? 0 );
			$quiz_id    = (int) ( $a['quiz_id'] ?? 0 );
			$attempt_id = (int) ( $a['attempt_id'] ?? $a['id'] ?? 0 );
		} else {
			$user_id    = (int) $a;
			$quiz_id    = (int) $b;
			$attempt_id = (int) $c;
		}
		global $wpdb;
		$table   = SV_DB::table( 'quiz_attempts' );
		$attempt = null;
		if ( $attempt_id ) {
			$attempt = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $attempt_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( ! $attempt && $user_id && ! get_userdata( $user_id ) ) {
			// First argument may itself be the attempt ID.
			$attempt = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( ! $attempt && $user_id && $quiz_id ) {
			$attempt = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND quiz_id = %d ORDER BY id DESC LIMIT 1", $user_id, $quiz_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( ! $attempt ) {
			return;
		}
		$user_id    = (int) $attempt->user_id;
		$quiz_id    = (int) $attempt->quiz_id;
		$attempt_id = (int) $attempt->id;
		$status     = (string) ( $attempt->status ?? 'graded' );

		$dedupe_key = 'sv_quiz_email_' . $attempt_id . '_' . $status;
		if ( get_transient( $dedupe_key ) ) {
			return;
		}
		set_transient( $dedupe_key, 1, DAY_IN_SECONDS );

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}
		$quiz       = get_post( $quiz_id );
		$quiz_title = $quiz ? $quiz->post_title : __( 'Quiz', 'skillzversity-lms' );
		$course_id  = (int) ( $attempt->course_id ?? 0 );
		if ( ! $course_id && class_exists( 'SV_CPT' ) ) {
			$course_id = SV_CPT::item_course_id( $quiz_id );
		}
		$course_title = $course_id ? get_the_title( $course_id ) : '';
		$score        = isset( $attempt->score_percent ) ? (float) $attempt->score_percent : null;
		$passed       = ! empty( $attempt->passed );

		if ( 'pending_review' === $status ) {
			$subject = sprintf( __( 'Quiz submitted: %s', 'skillzversity-lms' ), $quiz_title );
			$heading = __( 'Quiz submitted', 'skillzversity-lms' );
			$body    = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
				. '<p>' . esc_html( sprintf( __( 'Your answers for "%s" were received. A short answer is awaiting review — we will email your final result once grading finishes.', 'skillzversity-lms' ), $quiz_title ) ) . '</p>';
		} else {
			$result  = $passed ? __( 'Passed', 'skillzversity-lms' ) : __( 'Not passed yet', 'skillzversity-lms' );
			$subject = sprintf( __( 'Quiz results: %1$s — %2$s%% (%3$s)', 'skillzversity-lms' ), $quiz_title, null === $score ? '—' : rtrim( rtrim( number_format( $score, 1 ), '0' ), '.' ), $result );
			$heading = __( 'Your quiz result', 'skillzversity-lms' );
			$body    = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
				. '<p>' . esc_html( sprintf( __( 'You scored %1$s%% on "%2$s"%3$s — %4$s.', 'skillzversity-lms' ), null === $score ? '—' : rtrim( rtrim( number_format( $score, 1 ), '0' ), '.' ), $quiz_title, $course_title ? sprintf( __( ' in "%s"', 'skillzversity-lms' ), $course_title ) : '', $result ) ) . '</p>'
				. ( $passed
					? '<p>' . esc_html__( 'Nice work — keep going with the next lesson.', 'skillzversity-lms' ) . '</p>'
					: '<p>' . esc_html__( 'Review the lesson and try again when you are ready.', 'skillzversity-lms' ) . '</p>' );
		}
		self::send(
			$user->user_email,
			$subject,
			$heading,
			$body,
			$course_id ? SV_LMS::learn_url( $course_id ) : self::dashboard_url(),
			__( 'Open course', 'skillzversity-lms' ),
			'quiz_submitted'
		);
	}

	/** Assignment submission received (sv_p2_assignment_submitted). */
	public static function on_assignment_submitted( $submission_id, $user_id, $lesson_id ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return;
		}
		$title     = get_the_title( (int) $lesson_id );
		$course_id = class_exists( 'SV_CPT' ) ? SV_CPT::item_course_id( (int) $lesson_id ) : 0;
		$body      = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( 'Your assignment "%s" was received and is awaiting grading. You can update it until it is graded.', 'skillzversity-lms' ), $title ) ) . '</p>';
		self::send(
			$user->user_email,
			sprintf( __( 'Assignment submitted: %s', 'skillzversity-lms' ), $title ),
			__( 'Assignment received', 'skillzversity-lms' ),
			$body,
			$course_id ? SV_LMS::learn_url( $course_id ) : self::dashboard_url(),
			__( 'Open course', 'skillzversity-lms' ),
			'assignment_submitted'
		);
	}

	/** Certificate issued (sv_certificate_issued). */
	public static function on_certificate_issued( $user_id, $course_id, $code ) {
		// Migration/import certificates stay silent (QA-06), like enrollments.
		if ( self::is_silent_enrollment( $user_id, $course_id ) ) {
			return;
		}
		// Anti-spam guard (2026-12-16): one certificate email per student per course, ever.
		$sent_key = 'sv_certificate_email_sent_' . (int) $course_id;
		$lock = self::claim_once( $user_id, $sent_key );
		if ( ! $lock ) {
			return;
		}
		$user   = get_userdata( (int) $user_id );
		$course = get_post( (int) $course_id );
		if ( ! $user ) {
			delete_transient( $lock );
			return;
		}
		$link = SV_Certificates::url( $code );
		$body = '<p>' . esc_html( sprintf( __( 'Congratulations %s!', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( 'You completed "%s" and earned your certificate.', 'skillzversity-lms' ), $course ? $course->post_title : '' ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( 'Certificate code: %s', 'skillzversity-lms' ), $code ) ) . '</p>';
		$sent = self::send(
			$user->user_email,
			sprintf( __( 'Your %1$s certificate: %2$s', 'skillzversity-lms' ), self::brand(), $course ? $course->post_title : '' ),
			__( 'Certificate earned', 'skillzversity-lms' ),
			$body,
			$link,
			__( 'View my certificate', 'skillzversity-lms' ),
			'certificate_earned'
		);
		self::finish_once( $user_id, $sent_key, $lock, $sent, 'certificate_earned' );
	}

	/** WooCommerce order paid: LMS confirmation + admin alert (once per order). */
	public static function on_order_completed( $order_id ) {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$course_ids = array();
		foreach ( $order->get_items() as $item ) {
			$course_id = SV_Enrollment::course_for_product( $item->get_product_id() );
			if ( ! $course_id && $item->get_variation_id() ) {
				$course_id = SV_Enrollment::course_for_product( $item->get_variation_id() );
			}
			if ( $course_id ) {
				$course_ids[ $course_id ] = get_the_title( $course_id );
			}
		}
		if ( empty( $course_ids ) ) {
			return; // Not a course order (plan orders email via sv_subscription_granted).
		}

		$user_id = (int) $order->get_user_id();
		$user    = $user_id ? get_userdata( $user_id ) : null;
		$email   = $user ? $user->user_email : $order->get_billing_email();
		$name    = $user ? $user->display_name : trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

		// Student order email only once the order is complete, never
		// at processing (QA-05); the admin alert below may fire at
		// processing so new orders are seen promptly.
		if ( 'completed' === $order->get_status() && ! $order->get_meta( '_sv_order_email_sent' ) ) {
			$list = '<ul>';
			foreach ( $course_ids as $title ) {
				$list .= '<li>' . esc_html( $title ) . '</li>';
			}
			$list .= '</ul>';
			$body = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $name ) ) . '</p>'
				. '<p>' . esc_html( sprintf( __( 'Your order #%s is complete. These courses are now unlocked on your account:', 'skillzversity-lms' ), $order->get_order_number() ) ) . '</p>'
				. $list;
			self::send(
				$email,
				sprintf( __( 'Order #%1$s complete — your courses are ready', 'skillzversity-lms' ), $order->get_order_number() ),
				__( 'Order completed', 'skillzversity-lms' ),
				$body,
				self::dashboard_url(),
				__( 'Go to my dashboard', 'skillzversity-lms' ),
				'order_completed'
			);
			$order->update_meta_data( '_sv_order_email_sent', 1 );
			$order->save();
		}

		if ( ! $order->get_meta( '_sv_admin_order_email_sent' ) ) {
			self::send(
				get_option( 'admin_email' ),
				sprintf( __( 'New course order #%1$s (%2$s)', 'skillzversity-lms' ), $order->get_order_number(), implode( ', ', $course_ids ) ),
				__( 'New order to review', 'skillzversity-lms' ),
				'<p>' . esc_html( sprintf( __( '%1$s ordered: %2$s. Order total: %3$s.', 'skillzversity-lms' ), $name, implode( ', ', $course_ids ), html_entity_decode( wp_strip_all_tags( $order->get_formatted_order_total() ), ENT_QUOTES, 'UTF-8' ) ) ) . '</p>',
				admin_url( 'post.php?post=' . (int) $order_id . '&action=edit' ),
				__( 'View order', 'skillzversity-lms' ),
				'admin_new_order'
			);
			$order->update_meta_data( '_sv_admin_order_email_sent', 1 );
			$order->save();
		}
	}

	/** Membership granted/extended (sv_subscription_granted). */
	public static function on_subscription_granted( $user_id, $plan_id, $sub_id, $order_id = 0 ) {
		$user = get_userdata( (int) $user_id );
		if ( ! $user ) {
			return;
		}
		$plan_name = get_the_title( (int) $plan_id );
		$expires   = '';
		if ( class_exists( 'SV_P2_Subscriptions' ) ) {
			$sub = SV_P2_Subscriptions::active_subscription( (int) $user_id, (int) $plan_id );
			if ( $sub && ! empty( $sub->expires_at ) ) {
				$expires = date_i18n( get_option( 'date_format' ), strtotime( $sub->expires_at ) );
			}
		}
		$body = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( 'Your "%s" membership is active.%s', 'skillzversity-lms' ), $plan_name, $expires ? ' ' . sprintf( __( 'It runs until %s.', 'skillzversity-lms' ), $expires ) : '' ) ) . '</p>'
			. '<p>' . esc_html__( 'Your courses are ready on your dashboard — renew any time and the extra time is added to your current pass.', 'skillzversity-lms' ) . '</p>';
		self::send(
			$user->user_email,
			sprintf( __( 'Your %s membership is active', 'skillzversity-lms' ), $plan_name ),
			__( 'Membership confirmed', 'skillzversity-lms' ),
			$body,
			self::dashboard_url(),
			__( 'Open my dashboard', 'skillzversity-lms' ),
			'subscription_renewed'
		);
	}

	// ---------------------------------------------------------------------
	// Event handlers — instructors / admin
	// ---------------------------------------------------------------------

	public static function on_course_approved( $a = null, $b = null ) {
		$course_id = is_array( $a ) ? (int) ( $a['course_id'] ?? $a['id'] ?? 0 ) : (int) $a;
		$course    = $course_id ? get_post( $course_id ) : null;
		if ( ! $course ) {
			return;
		}
		$instructor = get_userdata( self::instructor_id_for_course( $course_id ) );
		if ( ! $instructor ) {
			return;
		}
		self::send(
			$instructor->user_email,
			sprintf( __( 'Course approved: %s', 'skillzversity-lms' ), $course->post_title ),
			__( 'Your course is live', 'skillzversity-lms' ),
			'<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $instructor->display_name ) ) . '</p>'
				. '<p>' . esc_html( sprintf( __( 'Good news — "%s" was approved and is now published for students.', 'skillzversity-lms' ), $course->post_title ) ) . '</p>',
			get_permalink( $course_id ),
			__( 'View course', 'skillzversity-lms' ),
			'course_approved'
		);
	}

	public static function on_course_rejected( $a = null, $b = null ) {
		$course_id = is_array( $a ) ? (int) ( $a['course_id'] ?? $a['id'] ?? 0 ) : (int) $a;
		$reason    = '';
		if ( is_string( $b ) ) {
			$reason = $b;
		} elseif ( is_array( $a ) && ! empty( $a['reason'] ) ) {
			$reason = (string) $a['reason'];
		} elseif ( is_array( $b ) && ! empty( $b['reason'] ) ) {
			$reason = (string) $b['reason'];
		}
		$course = $course_id ? get_post( $course_id ) : null;
		if ( ! $course ) {
			return;
		}
		$instructor = get_userdata( self::instructor_id_for_course( $course_id ) );
		if ( ! $instructor ) {
			return;
		}
		$body = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $instructor->display_name ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( '"%s" was reviewed and needs some changes before it can be published.', 'skillzversity-lms' ), $course->post_title ) ) . '</p>'
			. ( '' !== trim( $reason ) ? '<div style="background:#f8fafc;border-left:3px solid #f59e0b;padding:12px 16px;margin:14px 0">' . wp_kses_post( wpautop( $reason ) ) . '</div>' : '' )
			. '<p>' . esc_html__( 'Update the course and submit it again — we will take another look.', 'skillzversity-lms' ) . '</p>';
		self::send(
			$instructor->user_email,
			sprintf( __( 'Course needs changes: %s', 'skillzversity-lms' ), $course->post_title ),
			__( 'Course review update', 'skillzversity-lms' ),
			$body,
			self::dashboard_url(),
			__( 'Open instructor dashboard', 'skillzversity-lms' ),
			'course_rejected'
		);
	}

	public static function on_course_submitted( $a = null, $b = null ) {
		$course_id = is_array( $a ) ? (int) ( $a['course_id'] ?? $a['id'] ?? 0 ) : (int) $a;
		$course    = $course_id ? get_post( $course_id ) : null;
		if ( ! $course ) {
			return;
		}
		$instructor = get_userdata( self::instructor_id_for_course( $course_id ) );
		self::send(
			get_option( 'admin_email' ),
			sprintf( __( 'New course submitted for review: %s', 'skillzversity-lms' ), $course->post_title ),
			__( 'Course awaiting review', 'skillzversity-lms' ),
			'<p>' . esc_html( sprintf( __( '%1$s submitted "%2$s" for review. Approve or request changes from the course editor.', 'skillzversity-lms' ), $instructor ? $instructor->display_name : __( 'An instructor', 'skillzversity-lms' ), $course->post_title ) ) . '</p>',
			admin_url( 'post.php?post=' . $course_id . '&action=edit' ),
			__( 'Review course', 'skillzversity-lms' ),
			'admin_new_course'
		);
	}

	/** New course review (sv_p2_review_submitted). */
	public static function on_review_submitted( $review_id, $user_id, $course_id ) {
		$instructor_id = self::instructor_id_for_course( (int) $course_id );
		if ( ! $instructor_id || $instructor_id === (int) $user_id ) {
			return;
		}
		$instructor = get_userdata( $instructor_id );
		$reviewer   = get_userdata( (int) $user_id );
		$course     = get_post( (int) $course_id );
		if ( ! $instructor || ! $course ) {
			return;
		}
		global $wpdb;
		$table  = SV_DB::table( 'reviews' );
		$review = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $review_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rating = $review ? (int) $review->rating : 0;
		$stars  = $rating ? str_repeat( '★', $rating ) . str_repeat( '☆', max( 0, 5 - $rating ) ) : '';
		$body   = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $instructor->display_name ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( '%1$s left a %2$s review on "%3$s".', 'skillzversity-lms' ), $reviewer ? $reviewer->display_name : __( 'A student', 'skillzversity-lms' ), $stars ? $stars . ' (' . $rating . '/5)' : __( 'new', 'skillzversity-lms' ), $course->post_title ) ) . '</p>';
		if ( $review && '' !== trim( (string) $review->title ) ) {
			$body .= '<p><strong>' . esc_html( $review->title ) . '</strong></p>';
		}
		if ( $review && '' !== trim( (string) $review->body ) ) {
			$body .= '<div style="background:#f8fafc;border-left:3px solid #f59e0b;padding:12px 16px;margin:14px 0">' . esc_html( mb_strimwidth( (string) $review->body, 0, 400, '…' ) ) . '</div>';
		}
		if ( $review && 'pending' === $review->status ) {
			$body .= '<p>' . esc_html__( 'The review is awaiting moderation before it appears publicly.', 'skillzversity-lms' ) . '</p>';
		}
		self::send(
			$instructor->user_email,
			sprintf( __( 'New review on %s', 'skillzversity-lms' ), $course->post_title ),
			__( 'You have a new course review', 'skillzversity-lms' ),
			$body,
			get_permalink( (int) $course_id ),
			__( 'View course', 'skillzversity-lms' ),
			'new_review'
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
		$money      = html_entity_decode( wp_strip_all_tags( $money ), ENT_QUOTES, 'UTF-8' );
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
			self::dashboard_url(),
			__( 'View earnings', 'skillzversity-lms' ),
			'instructor_withdraw'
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
				'admin_withdraw'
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
			__( 'Review application', 'skillzversity-lms' ),
			'admin_new_instructor'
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
			self::send( $user->user_email, __( 'Your instructor application was approved', 'skillzversity-lms' ), __( 'You are now a Skillzversity instructor', 'skillzversity-lms' ), $body, self::dashboard_url(), __( 'Open instructor dashboard', 'skillzversity-lms' ) );
		} else {
			$body = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
				. '<p>' . esc_html__( 'Thank you for applying to teach on Skillzversity. After review we are not able to approve your application at this time. You are welcome to apply again with an updated sample lesson.', 'skillzversity-lms' ) . '</p>';
			self::send( $user->user_email, __( 'Update on your instructor application', 'skillzversity-lms' ), __( 'Instructor application update', 'skillzversity-lms' ), $body );
		}
	}

	// ---------------------------------------------------------------------
	// Event handlers — assignments / Q&A / announcements
	// ---------------------------------------------------------------------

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
		$body   = '<p>' . esc_html( sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $user->display_name ) ) . '</p>'
			. '<p>' . esc_html( sprintf( __( 'Your assignment%s has been graded.%s', 'skillzversity-lms' ), $title ? ' "' . $title . '"' : '', null !== $score && '' !== $score ? ' ' . sprintf( __( 'Score: %s', 'skillzversity-lms' ), $score ) : '' ) ) . '</p>';
		self::send(
			$user->user_email,
			__( 'Your assignment has been graded', 'skillzversity-lms' ),
			__( 'Assignment graded', 'skillzversity-lms' ),
			$body,
			$course_id ? SV_LMS::learn_url( $course_id ) : self::dashboard_url(),
			__( 'View feedback', 'skillzversity-lms' ),
			'assignment_graded'
		);
	}

	/**
	 * Q&A reply posted (sv_p2_qa_posted). When the new post is a reply
	 * (parent_id > 0), notify the question's author — unless they wrote
	 * the reply themselves.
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
			$course_id ? SV_LMS::learn_url( $course_id ) : self::dashboard_url(),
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
			$course_id ? SV_LMS::learn_url( $course_id ) : self::dashboard_url(),
			__( 'Read the answer', 'skillzversity-lms' ),
			'qa_answered'
		);
	}

	/**
	 * Announcement published. When the announcements module created the
	 * announcement with "email students" on, this handler takes over
	 * delivery (branded template + Email Cron settings + the
	 * email_student_announcement toggle) and cancels the module's own
	 * plain-text batch. Otherwise it falls back to queueing from the
	 * hook payload.
	 */
	public static function on_announcement( $a = null, $b = null, $c = null ) {
		$addon_on = ! class_exists( 'SV_P2_Tools' ) || SV_P2_Tools::addon_enabled( 'announcements' );

		// Takeover path: real announcement row from SV_P2_Announcements.
		if ( class_exists( 'SV_P2_Announcements' ) && is_numeric( $a ) ) {
			global $wpdb;
			$table = SV_DB::table( 'announcements' );
			$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $a ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $row ) {
				if ( empty( $row->email_students ) ) {
					return; // Author chose not to email students.
				}
				// Cancel the module's own batch either way: delivery is
				// governed here by the addon state, the settings
				// toggle and the Email Cron options.
				wp_clear_scheduled_hook( 'sv_p2_announcement_email', array( (int) $row->id ) );
				if ( ! $addon_on || ! self::enabled( 'announcement' ) ) {
					return;
				}
				$course_id  = (int) $row->course_id;
				$enroll     = SV_DB::table( 'enrollments' );
				$recipients = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$enroll} WHERE course_id = %d", $course_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$course     = $course_id ? get_post( $course_id ) : null;
				$body       = '<p>' . esc_html( $course ? sprintf( __( 'A new announcement was posted in "%s":', 'skillzversity-lms' ), $course->post_title ) : __( 'A new announcement was posted:', 'skillzversity-lms' ) ) . '</p>'
					. '<div style="background:#f8fafc;border-left:3px solid #f59e0b;padding:12px 16px;margin:14px 0"><strong>' . esc_html( $row->title ) . '</strong>'
					. '<div style="margin-top:6px">' . wp_kses_post( wpautop( (string) $row->body ) ) . '</div></div>';
				$queued = self::queue_bulk(
					array_map( 'intval', (array) $recipients ),
					sprintf( __( 'Announcement: %s', 'skillzversity-lms' ), $row->title ),
					__( 'Course announcement', 'skillzversity-lms' ),
					$body,
					$course_id ? SV_LMS::learn_url( $course_id ) : self::dashboard_url(),
					__( 'Open course', 'skillzversity-lms' ),
					'announcement'
				);
				$wpdb->update(
					$table,
					array( 'email_offset' => $queued, 'email_sent_at' => current_time( 'mysql' ) ),
					array( 'id' => (int) $row->id ),
					array( '%d', '%s' ),
					array( '%d' )
				);
				return;
			}
		}

		// Fallback path (no announcements module / array payloads).
		if ( ! $addon_on ) {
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
			$course_id ? SV_LMS::learn_url( $course_id ) : self::dashboard_url(),
			__( 'Open course', 'skillzversity-lms' ),
			'announcement'
		);
	}
}
