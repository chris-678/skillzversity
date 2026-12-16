<?php
/**
 * Phase 2B — Live sessions (link-based: Meet / Zoom / Classroom / other).
 *
 * Table: sv_live_sessions. Join button is active from 10 minutes before
 * start until the session ends. An hourly cron emails enrolled students
 * about sessions starting within the next hour (batched, once per session).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Live {

	const PLATFORMS = array( 'meet', 'zoom', 'classroom', 'other' );
	const JOIN_EARLY_MINUTES = 10;

	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 30 );
		add_action( 'admin_post_sv_p2_live_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_sv_p2_live_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'sv_p2_live_reminders', array( __CLASS__, 'send_reminders' ) );
		add_action( 'sv_p2_live_reminder_batch', array( __CLASS__, 'send_reminder_batch' ) );
		add_shortcode( 'sv_live_sessions', array( __CLASS__, 'shortcode' ) );
		if ( ! wp_next_scheduled( 'sv_p2_live_reminders' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'sv_p2_live_reminders' );
		}
	}

	// ---------------------------------------------------------------------
	// Data
	// ---------------------------------------------------------------------

	/** @return string upcoming|live|ended */
	public static function state( $session, $now = null ) {
		$now    = $now ?: time();
		$starts = strtotime( $session->starts_at );
		$ends   = strtotime( $session->ends_at );
		if ( $now >= $starts - ( self::JOIN_EARLY_MINUTES * MINUTE_IN_SECONDS ) && $now <= $ends ) {
			return 'live';
		}
		return $now > $ends ? 'ended' : 'upcoming';
	}

	public static function platform_label( $platform ) {
		$map = array(
			'meet'      => __( 'Google Meet', 'skillzversity-lms' ),
			'zoom'      => __( 'Zoom', 'skillzversity-lms' ),
			'classroom' => __( 'Google Classroom', 'skillzversity-lms' ),
			'other'     => __( 'Online', 'skillzversity-lms' ),
		);
		return $map[ $platform ] ?? $map['other'];
	}

	/**
	 * Create or update a session.
	 *
	 * @param array $data title, description, starts_at, ends_at, platform, join_url, lesson_id
	 * @return int|WP_Error session id
	 */
	public static function save( $user_id, $course_id, $data, $session_id = 0 ) {
		if ( ! SV_P2B_Core::can_manage_course( $user_id, $course_id ) ) {
			return SV_P2B_Core::forbidden( __( 'Only the course instructor can schedule live sessions.', 'skillzversity-lms' ) );
		}
		$title    = sanitize_text_field( (string) ( $data['title'] ?? '' ) );
		$starts   = ! empty( $data['starts_at'] ) ? strtotime( (string) $data['starts_at'] ) : false;
		$ends     = ! empty( $data['ends_at'] ) ? strtotime( (string) $data['ends_at'] ) : false;
		$platform = sanitize_key( (string) ( $data['platform'] ?? 'other' ) );
		$join_url = esc_url_raw( (string) ( $data['join_url'] ?? '' ) );
		if ( '' === $title || ! $starts || ! $ends ) {
			return new WP_Error( 'sv_p2_live_invalid', __( 'Title, start and end times are required.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}
		if ( $ends <= $starts ) {
			return new WP_Error( 'sv_p2_live_invalid', __( 'The session must end after it starts.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}
		if ( ! in_array( $platform, self::PLATFORMS, true ) ) {
			$platform = 'other';
		}
		if ( $join_url && ! wp_http_validate_url( $join_url ) ) {
			return new WP_Error( 'sv_p2_live_invalid', __( 'Please enter a valid join URL.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}
		global $wpdb;
		$table = SV_DB::table( 'live_sessions' );
		$row = array(
			'course_id'   => (int) $course_id,
			'lesson_id'   => isset( $data['lesson_id'] ) ? absint( $data['lesson_id'] ) : 0,
			'host_id'     => (int) $user_id,
			'title'       => $title,
			'description' => sanitize_textarea_field( (string) ( $data['description'] ?? '' ) ),
			'starts_at'   => date( 'Y-m-d H:i:s', $starts ),
			'ends_at'     => date( 'Y-m-d H:i:s', $ends ),
			'platform'    => $platform,
			'join_url'    => $join_url,
		);
		$formats = array( '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s' );
		if ( $session_id ) {
			$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $session_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $existing || ! SV_P2B_Core::can_manage_course( $user_id, $existing->course_id ) ) {
				return SV_P2B_Core::forbidden();
			}
			// Rescheduling into the future re-arms the reminder.
			if ( $starts > time() ) {
				$row['reminder_sent'] = 0;
				$formats[] = '%d';
			}
			$wpdb->update( $table, $row, array( 'id' => (int) $session_id ), $formats, array( '%d' ) );
			return (int) $session_id;
		}
		$row['created_at'] = current_time( 'mysql' );
		$formats[] = '%s';
		$wpdb->insert( $table, $row, $formats );
		$id = (int) $wpdb->insert_id;
		do_action( 'sv_p2_live_session_created', $id, $course_id, $user_id );
		return $id;
	}

	public static function delete( $user_id, $session_id ) {
		global $wpdb;
		$table   = SV_DB::table( 'live_sessions' );
		$session = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $session_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $session ) {
			return new WP_Error( 'sv_p2_not_found', __( 'Session not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		if ( ! SV_P2B_Core::can_manage_course( $user_id, $session->course_id ) ) {
			return SV_P2B_Core::forbidden();
		}
		$wpdb->delete( $table, array( 'id' => (int) $session_id ), array( '%d' ) );
		return true;
	}

	/** Upcoming + live sessions for a course (soonest first), plus recent ended when asked. */
	public static function list_for_course( $course_id, $include_ended = false, $limit = 20 ) {
		global $wpdb;
		$table = SV_DB::table( 'live_sessions' );
		if ( $include_ended ) {
			return $wpdb->get_results( $wpdb->prepare(
				"SELECT * FROM {$table} WHERE course_id = %d ORDER BY starts_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				(int) $course_id, (int) $limit
			) );
		}
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE course_id = %d AND ends_at >= %s ORDER BY starts_at ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $course_id, current_time( 'mysql' ), (int) $limit
		) );
	}

	public static function payload( $session, $include_join_url = true ) {
		$state = self::state( $session );
		return array(
			'id'             => (int) $session->id,
			'course_id'      => (int) $session->course_id,
			'lesson_id'      => (int) $session->lesson_id,
			'title'          => $session->title,
			'description'    => (string) $session->description,
			'platform'       => $session->platform,
			'platform_label' => self::platform_label( $session->platform ),
			'host'           => SV_P2B_Core::avatar_name( $session->host_id ),
			'starts_at'      => $session->starts_at,
			'ends_at'        => $session->ends_at,
			'starts_label'   => date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $session->starts_at ) ),
			'state'          => $state,
			'can_join'       => $state === 'live' && (bool) $session->join_url,
			'join_url'       => $include_join_url ? $session->join_url : '',
		);
	}

	// ---------------------------------------------------------------------
	// Reminder emails
	// ---------------------------------------------------------------------

	public static function send_reminders() {
		global $wpdb;
		$table = SV_DB::table( 'live_sessions' );
		$now   = current_time( 'mysql' );
		$until = date( 'Y-m-d H:i:s', strtotime( $now ) + HOUR_IN_SECONDS );
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$table} WHERE reminder_sent = 0 AND starts_at > %s AND starts_at <= %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$now, $until
		) );
		foreach ( (array) $ids as $id ) {
			wp_schedule_single_event( time() + 5, 'sv_p2_live_reminder_batch', array( (int) $id, 0 ) );
		}
	}

	public static function send_reminder_batch( $session_id, $offset = 0 ) {
		global $wpdb;
		$table   = SV_DB::table( 'live_sessions' );
		$session = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $session_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $session ) {
			return;
		}
		$enroll_table = SV_DB::table( 'enrollments' );
		$user_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT user_id FROM {$enroll_table} WHERE course_id = %d ORDER BY user_id ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $session->course_id, 25, (int) $offset
		) );
		$subject = sprintf( __( 'Live session soon: %s', 'skillzversity-lms' ), $session->title );
		$body = sprintf(
			/* translators: 1: course title, 2: session title, 3: start time, 4: platform, 5: join URL */
			__( "Your live session for %1\$s starts soon.\n\n%2\$s\nStarts: %3\$s\nPlatform: %4\$s\nJoin: %5\$s", 'skillzversity-lms' ),
			get_the_title( $session->course_id ),
			$session->title,
			date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $session->starts_at ) ),
			self::platform_label( $session->platform ),
			$session->join_url
		);
		foreach ( (array) $user_ids as $user_id ) {
			$user = get_userdata( $user_id );
			if ( $user && is_email( $user->user_email ) ) {
				wp_mail( $user->user_email, $subject, $body );
			}
		}
		if ( count( (array) $user_ids ) >= 25 ) {
			wp_schedule_single_event( time() + 60, 'sv_p2_live_reminder_batch', array( (int) $session_id, (int) $offset + 25 ) );
		} else {
			$wpdb->update( $table, array( 'reminder_sent' => 1 ), array( 'id' => (int) $session_id ), array( '%d' ), array( '%d' ) );
		}
	}

	// ---------------------------------------------------------------------
	// REST
	// ---------------------------------------------------------------------

	public static function register_routes() {
		register_rest_route( 'sv-lms/v1', '/live-sessions', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_list' ),
				'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
				'args'                => array(
					'course_id'     => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'include_ended' => array( 'sanitize_callback' => 'rest_sanitize_boolean' ),
				),
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_save' ),
				'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
				'args'                => array(
					'course_id'   => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'session_id'  => array( 'sanitize_callback' => 'absint' ),
					'title'       => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
					'description' => array( 'sanitize_callback' => 'sanitize_textarea_field' ),
					'starts_at'   => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
					'ends_at'     => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
					'platform'    => array( 'sanitize_callback' => 'sanitize_key' ),
					'join_url'    => array( 'sanitize_callback' => 'esc_url_raw' ),
					'lesson_id'   => array( 'sanitize_callback' => 'absint' ),
				),
			),
		) );
		register_rest_route( 'sv-lms/v1', '/live-sessions/(?P<id>\d+)', array(
			'methods'             => 'DELETE',
			'callback'            => array( __CLASS__, 'rest_delete' ),
			'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
			'args'                => array( 'id' => array( 'sanitize_callback' => 'absint' ) ),
		) );
	}

	public static function rest_list( $request ) {
		$course_id = (int) $request['course_id'];
		if ( ! SV_Enrollment::is_enrolled( get_current_user_id(), $course_id ) ) {
			return SV_P2B_Core::forbidden( __( 'You must be enrolled in this course.', 'skillzversity-lms' ) );
		}
		$rows = self::list_for_course( $course_id, ! empty( $request['include_ended'] ) );
		return rest_ensure_response( array( 'sessions' => array_map( array( __CLASS__, 'payload' ), (array) $rows ) ) );
	}

	public static function rest_save( $request ) {
		$result = self::save( get_current_user_id(), (int) $request['course_id'], array(
			'title'       => $request['title'],
			'description' => $request['description'] ?? '',
			'starts_at'   => $request['starts_at'],
			'ends_at'     => $request['ends_at'],
			'platform'    => $request['platform'] ?? 'other',
			'join_url'    => $request['join_url'] ?? '',
			'lesson_id'   => $request['lesson_id'] ?? 0,
		), (int) ( $request['session_id'] ?? 0 ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'id' => $result, 'message' => __( 'Live session saved.', 'skillzversity-lms' ) ) );
	}

	public static function rest_delete( $request ) {
		$result = self::delete( get_current_user_id(), (int) $request['id'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	// ---------------------------------------------------------------------
	// Rendering
	// ---------------------------------------------------------------------

	public static function shortcode( $atts ) {
		SV_P2B_Core::enqueue();
		$atts      = shortcode_atts( array( 'course_id' => 0, 'limit' => 5 ), $atts, 'sv_live_sessions' );
		$course_id = (int) $atts['course_id'];
		if ( ! $course_id && is_singular( 'sv_course' ) ) {
			$course_id = get_the_ID();
		}
		if ( ! $course_id ) {
			return '';
		}
		if ( ! is_user_logged_in() || ! SV_Enrollment::is_enrolled( get_current_user_id(), $course_id ) ) {
			return '<p>' . esc_html__( 'Enroll in this course to see live sessions.', 'skillzversity-lms' ) . '</p>';
		}
		return self::render_list( $course_id, (int) $atts['limit'] );
	}

	public static function render_list( $course_id, $limit = 5 ) {
		$rows = self::list_for_course( $course_id, false, $limit );
		ob_start();
		?>
		<section class="sv-p2-live" data-sv-p2-live data-course="<?php echo esc_attr( $course_id ); ?>" aria-label="<?php esc_attr_e( 'Live sessions', 'skillzversity-lms' ); ?>">
			<h3><?php esc_html_e( 'Live sessions', 'skillzversity-lms' ); ?></h3>
			<?php if ( empty( $rows ) ) : ?>
				<p class="sv-muted"><?php esc_html_e( 'No live sessions scheduled yet.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<ul class="sv-p2-live-list">
					<?php foreach ( $rows as $session ) : $p = self::payload( $session ); ?>
						<li class="sv-p2-live-session is-<?php echo esc_attr( $p['state'] ); ?>" data-sv-p2-live-session data-starts="<?php echo esc_attr( strtotime( $session->starts_at ) ); ?>" data-ends="<?php echo esc_attr( strtotime( $session->ends_at ) ); ?>">
							<p class="sv-p2-live-session__head">
								<?php if ( $p['state'] === 'live' ) : ?><span class="sv-p2-live-badge">🔴 <?php esc_html_e( 'Live now', 'skillzversity-lms' ); ?></span><?php endif; ?>
								<strong><?php echo esc_html( $session->title ); ?></strong>
							</p>
							<p class="sv-muted"><?php echo esc_html( $p['starts_label'] ); ?> · <?php echo esc_html( $p['platform_label'] ); ?> · <?php echo esc_html( sprintf( __( 'Host: %s', 'skillzversity-lms' ), $p['host'] ) ); ?></p>
							<?php if ( $session->description ) : ?><p><?php echo esc_html( $session->description ); ?></p><?php endif; ?>
							<?php if ( $p['can_join'] ) : ?>
								<a class="sv-btn sv-btn--primary sv-btn--sm" data-sv-p2-join href="<?php echo esc_url( $session->join_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Join session', 'skillzversity-lms' ); ?></a>
							<?php elseif ( $p['state'] === 'upcoming' ) : ?>
								<span class="sv-btn sv-btn--ghost sv-btn--sm" data-sv-p2-join-pending aria-disabled="true"><?php echo esc_html( sprintf( __( 'Join opens %d min before start', 'skillzversity-lms' ), self::JOIN_EARLY_MINUTES ) ); ?></span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( SV_P2B_Core::can_manage_course( get_current_user_id(), $course_id ) ) : ?>
				<p><a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-live&course_id=' . $course_id ) ); ?>"><?php esc_html_e( 'Schedule a live session', 'skillzversity-lms' ); ?></a></p>
			<?php endif; ?>
		</section>
		<?php
		return ob_get_clean();
	}

	// ---------------------------------------------------------------------
	// Admin
	// ---------------------------------------------------------------------

	public static function admin_menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Live Sessions', 'skillzversity-lms' ), __( 'Live Sessions', 'skillzversity-lms' ), 'sv_manage_courses', 'sv-p2-live', array( __CLASS__, 'admin_page' ) );
	}

	public static function admin_page() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$user_id    = get_current_user_id();
		$courses    = SV_P2B_Core::manageable_courses( $user_id );
		$course_id  = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : ( $courses ? $courses[0]->ID : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$edit_id    = isset( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$table      = SV_DB::table( 'live_sessions' );
		$editing    = $edit_id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $edit_id ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $editing && ! SV_P2B_Core::can_manage_course( $user_id, $editing->course_id ) ) {
			$editing = null;
		}
		$rows    = $course_id ? self::list_for_course( $course_id, true, 50 ) : array();
		$lessons = $course_id ? SV_CPT::course_item_ids( $course_id ) : array();
		$val = function ( $field, $default = '' ) use ( $editing ) {
			return $editing ? $editing->$field : $default;
		};
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Live Sessions', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2B_Core::admin_notice(); ?>
			<form method="get" style="margin:12px 0;">
				<input type="hidden" name="page" value="sv-p2-live">
				<label><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?>
					<select name="course_id" onchange="this.form.submit()">
						<?php foreach ( $courses as $course ) : ?><option value="<?php echo esc_attr( $course->ID ); ?>" <?php selected( $course_id, $course->ID ); ?>><?php echo esc_html( $course->post_title ); ?></option><?php endforeach; ?>
					</select></label>
			</form>

			<h2><?php echo $editing ? esc_html__( 'Edit session', 'skillzversity-lms' ) : esc_html__( 'Schedule a session', 'skillzversity-lms' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sv_p2_live_save' ); ?>
				<input type="hidden" name="action" value="sv_p2_live_save">
				<input type="hidden" name="course_id" value="<?php echo esc_attr( $course_id ); ?>">
				<input type="hidden" name="session_id" value="<?php echo esc_attr( $editing ? $editing->id : 0 ); ?>">
				<table class="form-table">
					<tr><th><label for="sv_p2_live_title"><?php esc_html_e( 'Title', 'skillzversity-lms' ); ?></label></th>
						<td><input type="text" id="sv_p2_live_title" name="title" class="regular-text" value="<?php echo esc_attr( $val( 'title' ) ); ?>" required></td></tr>
					<tr><th><label for="sv_p2_live_desc"><?php esc_html_e( 'Description', 'skillzversity-lms' ); ?></label></th>
						<td><textarea id="sv_p2_live_desc" name="description" rows="3" class="large-text"><?php echo esc_textarea( $val( 'description' ) ); ?></textarea></td></tr>
					<tr><th><?php esc_html_e( 'Starts / Ends', 'skillzversity-lms' ); ?></th>
						<td>
							<input type="datetime-local" name="starts_at" value="<?php echo esc_attr( $editing ? date( 'Y-m-d\TH:i', strtotime( $editing->starts_at ) ) : '' ); ?>" required>
							<input type="datetime-local" name="ends_at" value="<?php echo esc_attr( $editing ? date( 'Y-m-d\TH:i', strtotime( $editing->ends_at ) ) : '' ); ?>" required>
							<p class="description"><?php esc_html_e( 'Students can join from 10 minutes before the start. A reminder email goes out about 1 hour before.', 'skillzversity-lms' ); ?></p>
						</td></tr>
					<tr><th><label for="sv_p2_live_platform"><?php esc_html_e( 'Platform', 'skillzversity-lms' ); ?></label></th>
						<td><select id="sv_p2_live_platform" name="platform">
							<?php foreach ( self::PLATFORMS as $platform ) : ?><option value="<?php echo esc_attr( $platform ); ?>" <?php selected( $val( 'platform', 'meet' ), $platform ); ?>><?php echo esc_html( self::platform_label( $platform ) ); ?></option><?php endforeach; ?>
						</select></td></tr>
					<tr><th><label for="sv_p2_live_url"><?php esc_html_e( 'Join URL', 'skillzversity-lms' ); ?></label></th>
						<td><input type="url" id="sv_p2_live_url" name="join_url" class="regular-text" value="<?php echo esc_attr( $val( 'join_url' ) ); ?>" placeholder="https://meet.google.com/…"></td></tr>
					<tr><th><label for="sv_p2_live_lesson"><?php esc_html_e( 'Linked lesson (optional)', 'skillzversity-lms' ); ?></label></th>
						<td><select id="sv_p2_live_lesson" name="lesson_id"><option value="0"><?php esc_html_e( '— Whole course —', 'skillzversity-lms' ); ?></option>
						<?php foreach ( $lessons as $lesson_id ) : ?><option value="<?php echo esc_attr( $lesson_id ); ?>" <?php selected( (int) $val( 'lesson_id', 0 ), $lesson_id ); ?>><?php echo esc_html( get_the_title( $lesson_id ) ); ?></option><?php endforeach; ?>
						</select></td></tr>
				</table>
				<?php submit_button( $editing ? __( 'Update session', 'skillzversity-lms' ) : __( 'Schedule session', 'skillzversity-lms' ) ); ?>
				<?php if ( $editing ) : ?><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-live&course_id=' . $course_id ) ); ?>"><?php esc_html_e( 'Cancel editing', 'skillzversity-lms' ); ?></a><?php endif; ?>
			</form>

			<h2><?php esc_html_e( 'Sessions', 'skillzversity-lms' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Title', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'When', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Platform', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'State', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Reminder', 'skillzversity-lms' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $rows as $session ) : $p = self::payload( $session ); ?>
					<tr>
						<td><strong><?php echo esc_html( $session->title ); ?></strong><?php if ( $session->join_url ) : ?><br><a href="<?php echo esc_url( $session->join_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Join link', 'skillzversity-lms' ); ?></a><?php endif; ?></td>
						<td><?php echo esc_html( $p['starts_label'] ); ?><br><span class="description"><?php esc_html_e( 'ends', 'skillzversity-lms' ); ?> <?php echo esc_html( date_i18n( get_option( 'time_format' ), strtotime( $session->ends_at ) ) ); ?></span></td>
						<td><?php echo esc_html( $p['platform_label'] ); ?></td>
						<td><?php echo esc_html( ucfirst( $p['state'] ) ); ?></td>
						<td><?php echo $session->reminder_sent ? esc_html__( 'Sent', 'skillzversity-lms' ) : esc_html__( 'Pending', 'skillzversity-lms' ); ?></td>
						<td style="white-space:nowrap;">
							<a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-live&course_id=' . $course_id . '&edit=' . $session->id ) ); ?>"><?php esc_html_e( 'Edit', 'skillzversity-lms' ); ?></a>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this session?', 'skillzversity-lms' ) ); ?>');">
								<?php wp_nonce_field( 'sv_p2_live_delete' ); ?>
								<input type="hidden" name="action" value="sv_p2_live_delete">
								<input type="hidden" name="session_id" value="<?php echo esc_attr( $session->id ); ?>">
								<input type="hidden" name="course_id" value="<?php echo esc_attr( $course_id ); ?>">
								<button type="submit" class="button button-small"><?php esc_html_e( 'Delete', 'skillzversity-lms' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $rows ) ) : ?><tr><td colspan="6"><?php esc_html_e( 'No sessions yet.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function handle_save() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_live_save' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$result = self::save( get_current_user_id(), $course_id, array(
			'title'       => isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '',
			'description' => isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '',
			'starts_at'   => isset( $_POST['starts_at'] ) ? sanitize_text_field( wp_unslash( $_POST['starts_at'] ) ) : '',
			'ends_at'     => isset( $_POST['ends_at'] ) ? sanitize_text_field( wp_unslash( $_POST['ends_at'] ) ) : '',
			'platform'    => isset( $_POST['platform'] ) ? sanitize_key( wp_unslash( $_POST['platform'] ) ) : 'other',
			'join_url'    => isset( $_POST['join_url'] ) ? esc_url_raw( wp_unslash( $_POST['join_url'] ) ) : '',
			'lesson_id'   => isset( $_POST['lesson_id'] ) ? absint( $_POST['lesson_id'] ) : 0,
		), isset( $_POST['session_id'] ) ? absint( $_POST['session_id'] ) : 0 );
		if ( is_wp_error( $result ) ) {
			SV_P2B_Core::redirect_admin( 'sv-p2-live', array( 'course_id' => $course_id, 'sv_p2_err' => rawurlencode( $result->get_error_message() ) ) );
		}
		SV_P2B_Core::redirect_admin( 'sv-p2-live', array( 'course_id' => $course_id, 'sv_p2_msg' => rawurlencode( __( 'Live session saved.', 'skillzversity-lms' ) ) ) );
	}

	public static function handle_delete() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_live_delete' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$result = self::delete( get_current_user_id(), isset( $_POST['session_id'] ) ? absint( $_POST['session_id'] ) : 0 );
		if ( is_wp_error( $result ) ) {
			SV_P2B_Core::redirect_admin( 'sv-p2-live', array( 'course_id' => $course_id, 'sv_p2_err' => rawurlencode( $result->get_error_message() ) ) );
		}
		SV_P2B_Core::redirect_admin( 'sv-p2-live', array( 'course_id' => $course_id, 'sv_p2_msg' => rawurlencode( __( 'Session deleted.', 'skillzversity-lms' ) ) ) );
	}
}
