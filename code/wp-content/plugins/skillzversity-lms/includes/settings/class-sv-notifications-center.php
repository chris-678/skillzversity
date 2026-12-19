<?php
/**
 * Skillzversity LMS — on-site notifications centre.
 *
 * Table: {prefix}sv_notifications. SV_Notifications_Center::notify()
 * respects the Notifications settings matrix (SV_Settings::notif_enabled).
 * Events are wired from LMS actions (enrolment, completion, quiz and
 * assignment grading, certificates, announcements, reviews, instructor
 * applications, unenrolment). UI: floating bell + dropdown on the
 * frontend, [sv_notifications] shortcode, dashboard section.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Notifications_Center {

	const DB_VERSION = '1.0.0';
	const OPTION     = 'sv_notif_db_version';

	public static function register() {
		add_action( 'init', array( __CLASS__, 'maybe_install' ), 5 );
		add_shortcode( 'sv_notifications', array( __CLASS__, 'shortcode' ) );
		add_filter( 'sv_dashboard_sections', array( __CLASS__, 'dashboard_section' ), 20, 2 );
		add_action( 'wp_footer', array( __CLASS__, 'render_bell' ), 20 );
		add_action( 'wp_ajax_sv_notif_list', array( __CLASS__, 'ajax_list' ) );
		add_action( 'wp_ajax_sv_notif_read', array( __CLASS__, 'ajax_read' ) );

		// Event wiring.
		add_action( 'sv_user_enrolled', array( __CLASS__, 'on_enrolled' ), 10, 3 );
		add_action( 'sv_user_unenrolled', array( __CLASS__, 'on_unenrolled' ), 10, 2 );
		// J1-11 (QA 2026-12-18): revocation via status change (refund /
		// cancel) must clear the stale "You are enrolled" notification.
		add_action( 'sv_enrollment_status_changed', array( __CLASS__, 'on_status_changed' ), 10, 4 );
		add_action( 'sv_course_completed', array( __CLASS__, 'on_completed' ), 10, 2 );
		add_action( 'sv_quiz_graded', array( __CLASS__, 'on_quiz_graded' ), 10, 5 );
		add_action( 'sv_p2_attempt_graded', array( __CLASS__, 'on_attempt_graded' ), 10, 3 );
		add_action( 'sv_p2_assignment_graded', array( __CLASS__, 'on_assignment_graded' ), 10, 3 );
		add_action( 'sv_certificate_issued', array( __CLASS__, 'on_certificate' ), 10, 3 );
		add_action( 'sv_p2_announcement_created', array( __CLASS__, 'on_announcement' ), 10, 3 );
		add_action( 'sv_p2_review_submitted', array( __CLASS__, 'on_review' ), 10, 3 );
		add_action( 'sv_p2_instructor_application_submitted', array( __CLASS__, 'on_instructor_application' ), 10, 2 );
	}

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'sv_notifications';
	}

	public static function maybe_install() {
		if ( get_option( self::OPTION ) === self::DB_VERSION ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL,
			event VARCHAR(50) NOT NULL DEFAULT '',
			title VARCHAR(255) NOT NULL DEFAULT '',
			body TEXT NULL,
			url VARCHAR(500) NOT NULL DEFAULT '',
			is_read TINYINT(1) NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY user_read (user_id, is_read),
			KEY user_created (user_id, created_at)
		) {$charset};" );
		update_option( self::OPTION, self::DB_VERSION );
	}

	// ---------------------------------------------------------------------
	// API
	// ---------------------------------------------------------------------

	/**
	 * Create a notification when the event is enabled on-site.
	 * @return int|false notification ID, or false when disabled/invalid.
	 */
	public static function notify( $user_id, $event, $title, $body = '', $url = '' ) {
		$user_id = (int) $user_id;
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			return false;
		}
		if ( class_exists( 'SV_Settings' ) && ! SV_Settings::notif_enabled( $event ) ) {
			return false;
		}
		global $wpdb;
		$ok = $wpdb->insert( self::table(), array(
			'user_id'    => $user_id,
			'event'      => sanitize_key( $event ),
			'title'      => sanitize_text_field( $title ),
			'body'       => sanitize_textarea_field( (string) $body ),
			'url'        => esc_url_raw( (string) $url ),
			'is_read'    => 0,
			'created_at' => current_time( 'mysql' ),
		), array( '%d', '%s', '%s', '%s', '%s', '%d', '%s' ) );
		if ( false !== $ok ) {
			self::forget_unread_cache( $user_id );
		}
		return false === $ok ? false : (int) $wpdb->insert_id;
	}

	/** Batched notify for many users (announcements). Returns rows created. */
	public static function notify_many( $user_ids, $event, $title, $body = '', $url = '' ) {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $user_ids ) ) ) );
		if ( ! $user_ids ) {
			return 0;
		}
		if ( class_exists( 'SV_Settings' ) && ! SV_Settings::notif_enabled( $event ) ) {
			return 0;
		}
		global $wpdb;
		$table = self::table();
		$now = current_time( 'mysql' );
		$created = 0;
		foreach ( array_chunk( $user_ids, 100 ) as $chunk ) {
			$values = array();
			$placeholders = array();
			foreach ( $chunk as $uid ) {
				$placeholders[] = '(%d,%s,%s,%s,%s,%d,%s)';
				$values[] = $uid;
				$values[] = sanitize_key( $event );
				$values[] = sanitize_text_field( $title );
				$values[] = sanitize_textarea_field( (string) $body );
				$values[] = esc_url_raw( (string) $url );
				$values[] = 0;
				$values[] = $now;
			}
			$sql = "INSERT INTO {$table} (user_id, event, title, body, url, is_read, created_at) VALUES " . implode( ',', $placeholders ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$result = $wpdb->query( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$created += false === $result ? 0 : (int) $result;
		}
		foreach ( $user_ids as $uid ) {
			self::forget_unread_cache( $uid );
		}
		return $created;
	}

	/**
	 * Unread count, cached per user for 60s so the bell adds no DB hit
	 * to ordinary page loads. Invalidated on notify / mark-read.
	 */
	public static function unread_count( $user_id ) {
		$user_id = (int) $user_id;
		$cached = get_transient( 'sv_notif_unread_' . $user_id );
		if ( false !== $cached ) {
			return (int) $cached;
		}
		global $wpdb;
		$table = self::table();
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND is_read = 0", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		set_transient( 'sv_notif_unread_' . $user_id, $count, MINUTE_IN_SECONDS );
		return $count;
	}

	private static function forget_unread_cache( $user_id ) {
		delete_transient( 'sv_notif_unread_' . (int) $user_id );
	}

	public static function list_for_user( $user_id, $limit = 10, $offset = 0 ) {
		global $wpdb;
		$table = self::table();
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE user_id = %d ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id,
			max( 1, (int) $limit ),
			max( 0, (int) $offset )
		) );
	}

	public static function mark_read( $user_id, $ids ) {
		$ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
		if ( ! $ids ) {
			return 0;
		}
		global $wpdb;
		$table = self::table();
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$args = array_merge( array( (int) $user_id ), $ids );
		$updated = (int) $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET is_read = 1 WHERE user_id = %d AND id IN ({$in})", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		self::forget_unread_cache( $user_id );
		return $updated;
	}

	public static function mark_all_read( $user_id ) {
		global $wpdb;
		$updated = (int) $wpdb->update( self::table(), array( 'is_read' => 1 ), array( 'user_id' => (int) $user_id, 'is_read' => 0 ), array( '%d' ), array( '%d', '%d' ) );
		self::forget_unread_cache( $user_id );
		return $updated;
	}

	private static function payload( $row ) {
		return array(
			'id'         => (int) $row->id,
			'event'      => $row->event,
			'title'      => $row->title,
			'body'       => (string) $row->body,
			'url'        => $row->url,
			'is_read'    => (bool) $row->is_read,
			'created_at' => $row->created_at,
			'ago'        => human_time_diff( strtotime( $row->created_at ), current_time( 'timestamp' ) ), // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		);
	}

	// ---------------------------------------------------------------------
	// Event handlers
	// ---------------------------------------------------------------------

	public static function on_enrolled( $user_id, $course_id, $source = '' ) {
		$title = get_the_title( $course_id );
		self::notify(
			$user_id,
			'enrolled',
			sprintf( __( 'You are enrolled in %s', 'skillzversity-lms' ), $title ),
			__( 'Your course is ready — start learning whenever you are.', 'skillzversity-lms' ),
			SV_LMS::learn_url( $course_id )
		);
		$instructor_id = SV_CPT::instructor_id( $course_id );
		if ( $instructor_id && (int) $instructor_id !== (int) $user_id ) {
			$student = get_userdata( $user_id );
			self::notify(
				$instructor_id,
				'new_enrolment',
				sprintf( __( 'New enrolment in %s', 'skillzversity-lms' ), $title ),
				$student ? sprintf( __( '%s just enrolled.', 'skillzversity-lms' ), $student->display_name ) : '',
				get_permalink( $course_id )
			);
		}
	}

	/** Drop "You are enrolled" notifications for one course (J1-11). */
	private static function clear_enrolled_notifications( $user_id, $course_id ) {
		global $wpdb;
		$title = sprintf( __( 'You are enrolled in %s', 'skillzversity-lms' ), get_the_title( $course_id ) );
		$wpdb->delete( self::table(), array( 'user_id' => (int) $user_id, 'event' => 'enrolled', 'title' => $title ), array( '%d', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own notifications table.
		self::forget_unread_cache( $user_id );
	}

	/** Revoked access (refund/cancel): clear enrolment notices, tell the learner. */
	public static function on_status_changed( $user_id, $course_id, $new_status, $old_status ) {
		if ( 'cancelled' !== $new_status ) {
			return;
		}
		self::clear_enrolled_notifications( $user_id, $course_id );
		self::on_unenrolled( $user_id, $course_id );
	}

	public static function on_unenrolled( $user_id, $course_id ) {
		self::clear_enrolled_notifications( $user_id, $course_id );
		self::notify(
			$user_id,
			'removed_from_course',
			sprintf( __( 'You were removed from %s', 'skillzversity-lms' ), get_the_title( $course_id ) ),
			__( 'Contact us if you believe this was a mistake.', 'skillzversity-lms' ),
			get_permalink( $course_id )
		);
	}

	public static function on_completed( $user_id, $course_id ) {
		self::notify(
			$user_id,
			'completed',
			sprintf( __( 'Course completed: %s', 'skillzversity-lms' ), get_the_title( $course_id ) ),
			__( 'Congratulations — great work finishing this course.', 'skillzversity-lms' ),
			SV_LMS::learn_url( $course_id )
		);
	}

	public static function on_quiz_graded( $user_id, $quiz_id, $attempt_id, $score, $passed ) {
		self::notify(
			$user_id,
			'quiz_graded',
			sprintf( __( 'Quiz graded: %s', 'skillzversity-lms' ), get_the_title( $quiz_id ) ),
			sprintf(
				/* translators: 1: score percent, 2: pass/fail */
				__( 'You scored %1$s%% — %2$s.', 'skillzversity-lms' ),
				number_format_i18n( (float) $score, 0 ),
				$passed ? __( 'passed', 'skillzversity-lms' ) : __( 'not passed yet', 'skillzversity-lms' )
			),
			SV_LMS::quiz_url( $quiz_id )
		);
	}

	/** Short-answer attempts graded later by an instructor (Phase 2). */
	public static function on_attempt_graded( $attempt_id, $grader_id, $passed ) {
		global $wpdb;
		$table = SV_DB::table( 'quiz_attempts' );
		$attempt = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $attempt_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $attempt ) {
			self::on_quiz_graded( (int) $attempt->user_id, (int) $attempt->quiz_id, (int) $attempt->id, (float) $attempt->score_percent, (bool) $attempt->passed );
		}
	}

	public static function on_assignment_graded( $submission_id, $grader_id, $passed ) {
		global $wpdb;
		$table = SV_DB::table( 'assignment_submissions' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $submission_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return;
		}
		self::notify(
			(int) $row->user_id,
			'assignment_graded',
			sprintf( __( 'Assignment graded: %s', 'skillzversity-lms' ), get_the_title( (int) $row->lesson_id ) ),
			sprintf(
				/* translators: 1: score, 2: pass/fail */
				__( 'You scored %1$s%% — %2$s.', 'skillzversity-lms' ),
				number_format_i18n( (float) $row->score, 0 ),
				$passed ? __( 'passed', 'skillzversity-lms' ) : __( 'not passed yet', 'skillzversity-lms' )
			),
			SV_LMS::learn_url( (int) $row->course_id )
		);
	}

	public static function on_certificate( $user_id, $course_id, $code ) {
		self::notify(
			$user_id,
			'certificate_earned',
			sprintf( __( 'Certificate earned: %s', 'skillzversity-lms' ), get_the_title( $course_id ) ),
			sprintf( __( 'Certificate code: %s', 'skillzversity-lms' ), $code ),
			SV_Certificates::url( $code )
		);
	}

	public static function on_announcement( $announcement_id, $course_id, $author_id ) {
		global $wpdb;
		$table = SV_DB::table( 'announcements' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $announcement_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$enroll_table = SV_DB::table( 'enrollments' );
		$user_ids = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$enroll_table} WHERE course_id = %d", (int) $course_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		self::notify_many(
			$user_ids,
			'announcement',
			sprintf( __( 'Announcement: %s', 'skillzversity-lms' ), $row ? $row->title : get_the_title( $course_id ) ),
			sprintf( __( 'New announcement in %s.', 'skillzversity-lms' ), get_the_title( $course_id ) ),
			SV_LMS::learn_url( $course_id )
		);
	}

	public static function on_review( $review_id, $user_id, $course_id ) {
		$instructor_id = SV_CPT::instructor_id( $course_id );
		if ( ! $instructor_id || (int) $instructor_id === (int) $user_id ) {
			return;
		}
		$student = get_userdata( $user_id );
		self::notify(
			$instructor_id,
			'new_review',
			sprintf( __( 'New review for %s', 'skillzversity-lms' ), get_the_title( $course_id ) ),
			$student ? sprintf( __( '%s left a review.', 'skillzversity-lms' ), $student->display_name ) : '',
			get_permalink( $course_id )
		);
	}

	public static function on_instructor_application( $user_id, $app_id ) {
		$applicant = get_userdata( $user_id );
		$admins = get_users( array( 'role' => 'administrator', 'fields' => 'ID' ) );
		self::notify_many(
			$admins,
			'new_instructor',
			__( 'New instructor application', 'skillzversity-lms' ),
			$applicant ? sprintf( __( '%s applied to teach on Skillzversity.', 'skillzversity-lms' ), $applicant->display_name ) : '',
			admin_url( 'admin.php?page=sv-p2-applications' )
		);
	}

	// ---------------------------------------------------------------------
	// AJAX
	// ---------------------------------------------------------------------

	public static function ajax_list() {
		check_ajax_referer( 'sv_notif_nonce', 'nonce' );
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please log in.', 'skillzversity-lms' ) ), 401 );
		}
		$user_id = get_current_user_id();
		$items = array_map( array( __CLASS__, 'payload' ), self::list_for_user( $user_id, 10 ) );
		wp_send_json_success( array( 'items' => $items, 'unread' => self::unread_count( $user_id ) ) );
	}

	public static function ajax_read() {
		check_ajax_referer( 'sv_notif_nonce', 'nonce' );
		if ( ! is_user_logged_in() ) {
			wp_send_json_error( array( 'message' => __( 'Please log in.', 'skillzversity-lms' ) ), 401 );
		}
		$user_id = get_current_user_id();
		if ( ! empty( $_POST['all'] ) ) {
			self::mark_all_read( $user_id );
		} else {
			$ids = isset( $_POST['ids'] ) ? array_map( 'intval', (array) wp_unslash( $_POST['ids'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cast to ints.
			self::mark_read( $user_id, $ids );
		}
		wp_send_json_success( array( 'unread' => self::unread_count( $user_id ) ) );
	}

	// ---------------------------------------------------------------------
	// UI
	// ---------------------------------------------------------------------

	private static function item_html( $row ) {
		$payload = self::payload( $row );
		$tag = $payload['url'] ? 'a' : 'span';
		$href = $payload['url'] ? ' href="' . esc_url( $payload['url'] ) . '"' : '';
		return '<li class="sv-notif-item' . ( $payload['is_read'] ? '' : ' is-unread' ) . '" data-sv-notif-id="' . esc_attr( $payload['id'] ) . '">'
			. '<' . $tag . $href . ' data-sv-notif-link>'
			. '<strong>' . esc_html( $payload['title'] ) . '</strong>'
			. ( $payload['body'] ? '<span class="sv-notif-body">' . esc_html( $payload['body'] ) . '</span>' : '' )
			. '<span class="sv-notif-ago">' . esc_html( sprintf( __( '%s ago', 'skillzversity-lms' ), $payload['ago'] ) ) . '</span>'
			. '</' . $tag . '></li>';
	}

	public static function shortcode( $atts ) {
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( 'Please log in to see your notifications.', 'skillzversity-lms' ) . '</p>';
		}
		$user_id = get_current_user_id();
		$items = self::list_for_user( $user_id, 50 );
		ob_start();
		?>
		<div class="sv-lms sv-notifications" data-sv-notifications>
			<div class="sv-notifications__head">
				<h2><?php esc_html_e( 'Notifications', 'skillzversity-lms' ); ?></h2>
				<button type="button" class="sv-btn sv-btn--ghost sv-btn--sm" data-sv-notif-read-all><?php esc_html_e( 'Mark all read', 'skillzversity-lms' ); ?></button>
			</div>
			<?php if ( empty( $items ) ) : ?>
				<p><?php esc_html_e( 'No notifications yet.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<ul class="sv-notif-list">
					<?php foreach ( $items as $row ) : ?>
						<?php echo self::item_html( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in item_html. ?>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	public static function dashboard_section( $html, $user_id ) {
		$items = self::list_for_user( $user_id, 5 );
		ob_start();
		?>
		<section class="sv-dashboard-notifications" data-sv-notifications>
			<h2 class="sv-dashboard__title"><?php esc_html_e( 'Notifications', 'skillzversity-lms' ); ?><?php $unread = self::unread_count( $user_id ); if ( $unread ) : ?> <span class="sv-badge"><?php echo esc_html( $unread ); ?></span><?php endif; ?></h2>
			<?php if ( empty( $items ) ) : ?>
				<p><?php esc_html_e( 'No notifications yet.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<ul class="sv-notif-list">
					<?php foreach ( $items as $row ) : ?>
						<?php echo self::item_html( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in item_html. ?>
					<?php endforeach; ?>
				</ul>
				<button type="button" class="sv-btn sv-btn--ghost sv-btn--sm" data-sv-notif-read-all><?php esc_html_e( 'Mark all read', 'skillzversity-lms' ); ?></button>
			<?php endif; ?>
		</section>
		<?php
		return $html . ob_get_clean();
	}

	/** Floating bell + dropdown (frontend, logged-in users). */
	public static function render_bell() {
		if ( is_admin() || ! is_user_logged_in() ) {
			return;
		}
		$user_id = get_current_user_id();
		$unread = self::unread_count( $user_id );
		$items = self::list_for_user( $user_id, 10 );
		$nonce = wp_create_nonce( 'sv_notif_nonce' );
		?>
		<div class="sv-notif-bell" data-sv-notif-bell>
			<button type="button" class="sv-notif-bell__btn" data-sv-notif-toggle aria-haspopup="true" aria-expanded="false" aria-label="<?php esc_attr_e( 'Notifications', 'skillzversity-lms' ); ?>">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 8-3 8h18s-3-1-3-8"/><path d="M10.3 21a2 2 0 0 0 3.4 0"/></svg>
				<span class="sv-notif-badge" data-sv-notif-badge<?php echo $unread ? '' : ' hidden'; ?>><?php echo esc_html( $unread ); ?></span>
			</button>
			<div class="sv-notif-panel" data-sv-notif-panel hidden>
				<div class="sv-notif-panel__head">
					<strong><?php esc_html_e( 'Notifications', 'skillzversity-lms' ); ?></strong>
					<button type="button" class="sv-notif-readall" data-sv-notif-read-all><?php esc_html_e( 'Mark all read', 'skillzversity-lms' ); ?></button>
				</div>
				<ul class="sv-notif-list" data-sv-notif-list>
					<?php if ( empty( $items ) ) : ?>
						<li class="sv-notif-empty"><?php esc_html_e( 'No notifications yet.', 'skillzversity-lms' ); ?></li>
					<?php else : ?>
						<?php foreach ( $items as $row ) : ?>
							<?php echo self::item_html( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in item_html. ?>
						<?php endforeach; ?>
					<?php endif; ?>
				</ul>
			</div>
		</div>
		<style>
		.sv-notif-bell{position:fixed;right:18px;bottom:18px;z-index:9990;font-family:inherit}
		.sv-notif-bell__btn{position:relative;width:52px;height:52px;border-radius:50%;border:1px solid var(--sv-border,#E8E3D8);background:var(--sv-bg,#fff);color:var(--sv-text,#101828);box-shadow:0 8px 24px rgba(10,31,68,.18);cursor:pointer;display:grid;place-items:center}
		.sv-notif-bell__btn svg{width:24px;height:24px}
		.sv-notif-badge{position:absolute;top:-4px;right:-4px;min-width:20px;height:20px;padding:0 5px;border-radius:99px;background:#D92D20;color:#fff;font-size:12px;font-weight:700;display:grid;place-items:center}
		.sv-notif-panel{position:absolute;right:0;bottom:62px;width:min(360px,calc(100vw - 36px));max-height:60vh;overflow:auto;background:var(--sv-bg,#fff);color:var(--sv-text,#101828);border:1px solid var(--sv-border,#E8E3D8);border-radius:14px;box-shadow:0 18px 48px rgba(10,31,68,.22);padding:10px}
		.sv-notif-panel__head{display:flex;justify-content:space-between;align-items:center;padding:4px 6px 8px}
		.sv-notif-readall{background:none;border:0;color:var(--sv-blue,#0B3DFF);cursor:pointer;font-weight:600}
		.sv-notif-list{list-style:none;margin:0;padding:0;display:grid;gap:6px}
		.sv-notif-item a,.sv-notif-item>span{display:grid;gap:2px;padding:9px 10px;border-radius:10px;text-decoration:none;color:inherit;border:1px solid transparent}
		.sv-notif-item.is-unread a,.sv-notif-item.is-unread>span{background:var(--sv-blue-soft,#E8EDFF);border-color:var(--sv-border,#E8E3D8)}
		.sv-notif-body{color:var(--sv-muted,#57606E);font-size:.9em}
		.sv-notif-ago{color:var(--sv-muted,#57606E);font-size:.78em}
		.sv-notif-empty{padding:10px;color:var(--sv-muted,#57606E)}
		</style>
		<script>
		(function(){
			var cfg={ajaxUrl:<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>,nonce:<?php echo wp_json_encode( $nonce ); ?>};
			function post(action,data){
				var body=new URLSearchParams();body.set('action',action);body.set('nonce',cfg.nonce);
				Object.keys(data||{}).forEach(function(k){var v=data[k];if(Array.isArray(v)){v.forEach(function(x){body.append(k+'[]',x);});}else{body.set(k,v);}});
				return fetch(cfg.ajaxUrl,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body.toString()}).then(function(r){return r.json();});
			}
			function setBadge(n){var b=document.querySelector('[data-sv-notif-badge]');if(!b)return;b.textContent=n;b.hidden=!n;}
			var bell=document.querySelector('[data-sv-notif-bell]');
			if(bell){
				var toggle=bell.querySelector('[data-sv-notif-toggle]'),panel=bell.querySelector('[data-sv-notif-panel]');
				toggle.addEventListener('click',function(){var open=panel.hidden;panel.hidden=!open;toggle.setAttribute('aria-expanded',open?'true':'false');});
				document.addEventListener('click',function(e){if(!bell.contains(e.target)){panel.hidden=true;toggle.setAttribute('aria-expanded','false');}});
			}
			document.addEventListener('click',function(e){
				var readAll=e.target.closest('[data-sv-notif-read-all]');
				if(readAll){post('sv_notif_read',{all:1}).then(function(r){if(r&&r.success){setBadge(r.data.unread);document.querySelectorAll('.sv-notif-item.is-unread').forEach(function(li){li.classList.remove('is-unread');});}});return;}
				var link=e.target.closest('[data-sv-notif-link]');
				if(link){var li=link.closest('[data-sv-notif-id]');if(li&&li.classList.contains('is-unread')){post('sv_notif_read',{ids:[li.getAttribute('data-sv-notif-id')]}).then(function(r){if(r&&r.success)setBadge(r.data.unread);});li.classList.remove('is-unread');}}
			});
		})();
		</script>
		<?php
	}
}
