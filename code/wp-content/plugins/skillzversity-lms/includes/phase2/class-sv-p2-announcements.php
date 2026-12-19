<?php
/**
 * Phase 2B — Course announcements.
 *
 * Table: sv_announcements. Instructors/admins post from wp-admin
 * (Skillzversity LMS → Announcements) or REST; enrolled students see them
 * in the player sidebar, the [sv_announcements] shortcode and REST.
 * Optional email to enrolled students is sent in cron batches of 25.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Announcements {

	const BATCH = 25;

	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 30 );
		add_action( 'admin_post_sv_p2_announcement_create', array( __CLASS__, 'handle_create' ) );
		add_action( 'admin_post_sv_p2_announcement_delete', array( __CLASS__, 'handle_delete' ) );
		add_action( 'sv_p2_announcement_email', array( __CLASS__, 'send_email_batch' ) );
		add_shortcode( 'sv_announcements', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard_widget' ) );
	}

	// ---------------------------------------------------------------------
	// Data
	// ---------------------------------------------------------------------

	/**
	 * @return int|WP_Error announcement id
	 */
	public static function create( $author_id, $course_id, $title, $body, $pinned = false, $email_students = false ) {
		if ( ! SV_P2B_Core::can_manage_course( $author_id, $course_id ) ) {
			return SV_P2B_Core::forbidden( __( 'Only the course instructor can post announcements.', 'skillzversity-lms' ) );
		}
		$title = sanitize_text_field( $title );
		$body  = wp_kses_post( $body );
		if ( '' === $title || '' === trim( wp_strip_all_tags( $body ) ) ) {
			return new WP_Error( 'sv_p2_announcement_empty', __( 'Announcement title and message are required.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}
		global $wpdb;
		$ok = $wpdb->insert( SV_DB::table( 'announcements' ), array(
			'course_id'      => (int) $course_id,
			'author_id'      => (int) $author_id,
			'title'          => $title,
			'body'           => $body,
			'pinned'         => $pinned ? 1 : 0,
			'email_students' => $email_students ? 1 : 0,
			'email_offset'   => 0,
			'created_at'     => current_time( 'mysql' ),
		), array( '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s' ) );
		if ( false === $ok ) {
			return new WP_Error( 'sv_p2_announcement_failed', __( 'Could not save the announcement.', 'skillzversity-lms' ), array( 'status' => 500 ) );
		}
		$id = (int) $wpdb->insert_id;
		if ( $email_students ) {
			wp_schedule_single_event( time() + 10, 'sv_p2_announcement_email', array( $id ) );
		}
		do_action( 'sv_p2_announcement_created', $id, $course_id, $author_id );
		return $id;
	}

	public static function delete( $user_id, $announcement_id ) {
		global $wpdb;
		$table = SV_DB::table( 'announcements' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $announcement_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return new WP_Error( 'sv_p2_not_found', __( 'Announcement not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		if ( ! SV_P2B_Core::can_manage_course( $user_id, $row->course_id ) ) {
			return SV_P2B_Core::forbidden();
		}
		$wpdb->delete( $table, array( 'id' => (int) $announcement_id ), array( '%d' ) );
		return true;
	}

	public static function list_for_course( $course_id, $limit = 20, $offset = 0 ) {
		global $wpdb;
		$table = SV_DB::table( 'announcements' );
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE course_id = %d ORDER BY pinned DESC, created_at DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $course_id, (int) $limit, (int) $offset
		) );
	}

	public static function payload( $row ) {
		return array(
			'id'         => (int) $row->id,
			'course_id'  => (int) $row->course_id,
			'author'     => SV_P2B_Core::avatar_name( $row->author_id ),
			'title'      => $row->title,
			'body'       => $row->body,
			'pinned'     => (bool) $row->pinned,
			'created_at' => $row->created_at,
			'created_label' => date_i18n( get_option( 'date_format' ), strtotime( $row->created_at ) ),
		);
	}

	// ---------------------------------------------------------------------
	// Email (cron batches)
	// ---------------------------------------------------------------------

	public static function send_email_batch( $announcement_id ) {
		global $wpdb;
		$table = SV_DB::table( 'announcements' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $announcement_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row || ! $row->email_students ) {
			return;
		}
		$enroll_table = SV_DB::table( 'enrollments' );
		$user_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT user_id FROM {$enroll_table} WHERE course_id = %d ORDER BY user_id ASC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $row->course_id, self::BATCH, (int) $row->email_offset
		) );
		$course_title = get_the_title( $row->course_id );
		$subject = sprintf( '[%s] %s', $course_title, $row->title );
		$body    = wp_strip_all_tags( $row->body ) . "\n\n" . sprintf(
			/* translators: %s: course URL */
			__( 'Open your course: %s', 'skillzversity-lms' ),
			SV_LMS::learn_url( $row->course_id )
		);
		foreach ( (array) $user_ids as $user_id ) {
			// Announcements are marketing: honour the unsubscribe
			// opt-out (A-4) on this fallback path too.
			if ( class_exists( 'SV_P2_Notifications' ) && SV_P2_Notifications::is_marketing_opted_out( (int) $user_id ) ) {
				continue;
			}
			$user = get_userdata( $user_id );
			if ( $user && is_email( $user->user_email ) ) {
				wp_mail( $user->user_email, $subject, $body );
			}
		}
		$sent = count( (array) $user_ids );
		$wpdb->update( $table, array( 'email_offset' => (int) $row->email_offset + $sent ), array( 'id' => (int) $row->id ), array( '%d' ), array( '%d' ) );
		if ( $sent >= self::BATCH ) {
			wp_schedule_single_event( time() + 60, 'sv_p2_announcement_email', array( (int) $row->id ) );
		} else {
			$wpdb->update( $table, array( 'email_sent_at' => current_time( 'mysql' ) ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
		}
	}

	// ---------------------------------------------------------------------
	// REST
	// ---------------------------------------------------------------------

	public static function register_routes() {
		register_rest_route( 'sv-lms/v1', '/announcements', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_list' ),
				'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
				'args'                => array(
					'course_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'per_page'  => array( 'sanitize_callback' => 'absint' ),
				),
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_create' ),
				'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
				'args'                => array(
					'course_id'      => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'title'          => array( 'required' => true, 'sanitize_callback' => 'sanitize_text_field' ),
					'body'           => array( 'required' => true, 'sanitize_callback' => 'wp_kses_post' ),
					'pinned'         => array( 'sanitize_callback' => 'rest_sanitize_boolean' ),
					'email_students' => array( 'sanitize_callback' => 'rest_sanitize_boolean' ),
				),
			),
		) );
		register_rest_route( 'sv-lms/v1', '/announcements/(?P<id>\d+)', array(
			'methods'             => 'DELETE',
			'callback'            => array( __CLASS__, 'rest_delete' ),
			'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
			'args'                => array( 'id' => array( 'sanitize_callback' => 'absint' ) ),
		) );
	}

	public static function rest_list( $request ) {
		$course_id = (int) $request['course_id'];
		$user_id   = get_current_user_id();
		if ( ! SV_Enrollment::is_enrolled( $user_id, $course_id ) ) {
			return SV_P2B_Core::forbidden( __( 'You must be enrolled in this course.', 'skillzversity-lms' ) );
		}
		$limit = min( 50, max( 1, (int) ( $request['per_page'] ?: 20 ) ) );
		$items = array_map( array( __CLASS__, 'payload' ), (array) self::list_for_course( $course_id, $limit ) );
		return rest_ensure_response( array( 'announcements' => $items ) );
	}

	public static function rest_create( $request ) {
		$id = self::create(
			get_current_user_id(),
			(int) $request['course_id'],
			$request['title'],
			$request['body'],
			! empty( $request['pinned'] ),
			! empty( $request['email_students'] )
		);
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		return rest_ensure_response( array( 'id' => $id, 'message' => __( 'Announcement posted.', 'skillzversity-lms' ) ) );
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

	/** [sv_announcements course_id=""] — enrolled students / instructors only. */
	public static function shortcode( $atts ) {
		SV_P2B_Core::enqueue();
		$atts      = shortcode_atts( array( 'course_id' => 0, 'limit' => 10 ), $atts, 'sv_announcements' );
		$course_id = (int) $atts['course_id'];
		if ( ! $course_id && is_singular( 'sv_course' ) ) {
			$course_id = get_the_ID();
		}
		if ( ! $course_id ) {
			return '';
		}
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( 'Log in to see course announcements.', 'skillzversity-lms' ) . '</p>';
		}
		if ( ! SV_Enrollment::is_enrolled( get_current_user_id(), $course_id ) ) {
			return '<p>' . esc_html__( 'Enroll in this course to see announcements.', 'skillzversity-lms' ) . '</p>';
		}
		return self::render_list( $course_id, (int) $atts['limit'] );
	}

	public static function render_list( $course_id, $limit = 5 ) {
		$rows = self::list_for_course( $course_id, $limit );
		ob_start();
		?>
		<section class="sv-p2-announcements" data-sv-p2-announcements data-course="<?php echo esc_attr( $course_id ); ?>" aria-label="<?php esc_attr_e( 'Course announcements', 'skillzversity-lms' ); ?>">
			<h3><?php esc_html_e( 'Announcements', 'skillzversity-lms' ); ?></h3>
			<?php if ( empty( $rows ) ) : ?>
				<p class="sv-muted"><?php esc_html_e( 'No announcements yet.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<ul class="sv-p2-announcement-list">
					<?php foreach ( $rows as $row ) : ?>
						<li class="sv-p2-announcement<?php echo $row->pinned ? ' is-pinned' : ''; ?>">
							<p class="sv-p2-announcement__head">
								<?php if ( $row->pinned ) : ?><span aria-hidden="true">📌</span> <?php endif; ?>
								<strong><?php echo esc_html( $row->title ); ?></strong>
								<span class="sv-muted">· <?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $row->created_at ) ) ); ?></span>
							</p>
							<div class="sv-p2-announcement__body"><?php echo wp_kses_post( wpautop( $row->body ) ); ?></div>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( SV_P2B_Core::can_manage_course( get_current_user_id(), $course_id ) ) : ?>
				<p><a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-announcements&course_id=' . $course_id ) ); ?>"><?php esc_html_e( 'Post announcement', 'skillzversity-lms' ); ?></a></p>
			<?php endif; ?>
		</section>
		<?php
		return ob_get_clean();
	}

	// ---------------------------------------------------------------------
	// Admin
	// ---------------------------------------------------------------------

	public static function admin_menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Announcements', 'skillzversity-lms' ), __( 'Announcements', 'skillzversity-lms' ), 'sv_manage_courses', 'sv-p2-announcements', array( __CLASS__, 'admin_page' ) );
	}

	public static function admin_page() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$user_id   = get_current_user_id();
		$courses   = SV_P2B_Core::manageable_courses( $user_id );
		$course_id = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : ( $courses ? $courses[0]->ID : 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$rows      = $course_id ? self::list_for_course( $course_id, 50 ) : array();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Course Announcements', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2B_Core::admin_notice(); ?>
			<form method="get" style="margin:12px 0;">
				<input type="hidden" name="page" value="sv-p2-announcements">
				<label><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?>
					<select name="course_id" onchange="this.form.submit()">
						<?php foreach ( $courses as $course ) : ?>
							<option value="<?php echo esc_attr( $course->ID ); ?>" <?php selected( $course_id, $course->ID ); ?>><?php echo esc_html( $course->post_title ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
			</form>

			<h2><?php esc_html_e( 'Post an announcement', 'skillzversity-lms' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'sv_p2_announcement_create' ); ?>
				<input type="hidden" name="action" value="sv_p2_announcement_create">
				<input type="hidden" name="course_id" value="<?php echo esc_attr( $course_id ); ?>">
				<table class="form-table">
					<tr><th><label for="sv_p2_ann_title"><?php esc_html_e( 'Title', 'skillzversity-lms' ); ?></label></th>
						<td><input type="text" id="sv_p2_ann_title" name="title" class="regular-text" required></td></tr>
					<tr><th><label for="sv_p2_ann_body"><?php esc_html_e( 'Message', 'skillzversity-lms' ); ?></label></th>
						<td><textarea id="sv_p2_ann_body" name="body" rows="5" class="large-text" required></textarea></td></tr>
					<tr><th><?php esc_html_e( 'Options', 'skillzversity-lms' ); ?></th>
						<td>
							<label><input type="checkbox" name="pinned" value="1"> <?php esc_html_e( 'Pin to top', 'skillzversity-lms' ); ?></label><br>
							<label><input type="checkbox" name="email_students" value="1"> <?php esc_html_e( 'Email enrolled students (sent in batches)', 'skillzversity-lms' ); ?></label>
						</td></tr>
				</table>
				<?php submit_button( __( 'Post announcement', 'skillzversity-lms' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Recent announcements', 'skillzversity-lms' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Title', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Author', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Date', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Pinned', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Emailed', 'skillzversity-lms' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $rows as $row ) : ?>
					<tr>
						<td><strong><?php echo esc_html( $row->title ); ?></strong><br><span class="description"><?php echo esc_html( wp_trim_words( wp_strip_all_tags( $row->body ), 20 ) ); ?></span></td>
						<td><?php echo esc_html( SV_P2B_Core::avatar_name( $row->author_id ) ); ?></td>
						<td><?php echo esc_html( $row->created_at ); ?></td>
						<td><?php echo $row->pinned ? '📌' : '—'; ?></td>
						<td><?php echo $row->email_sent_at ? esc_html( $row->email_sent_at ) : ( $row->email_students ? esc_html__( 'Queued', 'skillzversity-lms' ) : '—' ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this announcement?', 'skillzversity-lms' ) ); ?>');">
								<?php wp_nonce_field( 'sv_p2_announcement_delete' ); ?>
								<input type="hidden" name="action" value="sv_p2_announcement_delete">
								<input type="hidden" name="announcement_id" value="<?php echo esc_attr( $row->id ); ?>">
								<input type="hidden" name="course_id" value="<?php echo esc_attr( $course_id ); ?>">
								<button type="submit" class="button button-small"><?php esc_html_e( 'Delete', 'skillzversity-lms' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $rows ) ) : ?><tr><td colspan="6"><?php esc_html_e( 'No announcements yet.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function handle_create() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_announcement_create' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$result = self::create(
			get_current_user_id(),
			$course_id,
			isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '',
			isset( $_POST['body'] ) ? wp_kses_post( wp_unslash( $_POST['body'] ) ) : '',
			! empty( $_POST['pinned'] ),
			! empty( $_POST['email_students'] )
		);
		if ( is_wp_error( $result ) ) {
			SV_P2B_Core::redirect_admin( 'sv-p2-announcements', array( 'course_id' => $course_id, 'sv_p2_err' => rawurlencode( $result->get_error_message() ) ) );
		}
		SV_P2B_Core::redirect_admin( 'sv-p2-announcements', array( 'course_id' => $course_id, 'sv_p2_msg' => rawurlencode( __( 'Announcement posted.', 'skillzversity-lms' ) ) ) );
	}

	public static function handle_delete() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_announcement_delete' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$result = self::delete( get_current_user_id(), isset( $_POST['announcement_id'] ) ? absint( $_POST['announcement_id'] ) : 0 );
		if ( is_wp_error( $result ) ) {
			SV_P2B_Core::redirect_admin( 'sv-p2-announcements', array( 'course_id' => $course_id, 'sv_p2_err' => rawurlencode( $result->get_error_message() ) ) );
		}
		SV_P2B_Core::redirect_admin( 'sv-p2-announcements', array( 'course_id' => $course_id, 'sv_p2_msg' => rawurlencode( __( 'Announcement deleted.', 'skillzversity-lms' ) ) ) );
	}

	// ---------------------------------------------------------------------
	// Instructor dashboard widget (counts hook for instructors)
	// ---------------------------------------------------------------------

	public static function dashboard_widget() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			return;
		}
		wp_add_dashboard_widget( 'sv_p2_instructor_counts', __( 'Skillzversity — needs your attention', 'skillzversity-lms' ), array( __CLASS__, 'render_dashboard_widget' ) );
	}

	public static function render_dashboard_widget() {
		$user_id = get_current_user_id();
		$counts  = apply_filters( 'sv_p2_instructor_counts', array(
			'ungraded_assignments' => SV_P2_Assignments::ungraded_count( $user_id ),
			'unanswered_qa'        => SV_P2_QA::unanswered_count( $user_id ),
			'pending_reviews'      => SV_P2_Reviews::pending_count( $user_id ),
		), $user_id );
		?>
		<ul>
			<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-grading' ) ); ?>"><?php echo esc_html( sprintf( __( '%d assignment(s) awaiting grading', 'skillzversity-lms' ), (int) $counts['ungraded_assignments'] ) ); ?></a></li>
			<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-qa' ) ); ?>"><?php echo esc_html( sprintf( __( '%d unanswered question(s)', 'skillzversity-lms' ), (int) $counts['unanswered_qa'] ) ); ?></a></li>
			<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-reviews' ) ); ?>"><?php echo esc_html( sprintf( __( '%d review(s) awaiting moderation', 'skillzversity-lms' ), (int) $counts['pending_reviews'] ) ); ?></a></li>
			<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=sv-p2-announcements' ) ); ?>"><?php esc_html_e( 'Post an announcement', 'skillzversity-lms' ); ?></a></li>
		</ul>
		<?php
	}
}
