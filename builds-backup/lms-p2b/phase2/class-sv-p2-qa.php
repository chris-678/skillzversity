<?php
/**
 * Phase 2B — Per-lesson Q&A.
 *
 * Table: sv_qa (parent_id = 0 top-level question; replies point at the
 * top-level id — threads are flattened to one reply level).
 * Students ask in the player (REST), instructors answer, either side can
 * mark a thread resolved, authors delete their own posts and instructors
 * moderate. Posting is rate-limited per user (10/hour).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_QA {

	const RATE_LIMIT = 10; // posts per hour per user

	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 30 );
		add_action( 'admin_post_sv_p2_qa_delete', array( __CLASS__, 'handle_admin_delete' ) );
		add_shortcode( 'sv_p2_qa', array( __CLASS__, 'shortcode' ) );
	}

	// ---------------------------------------------------------------------
	// Data
	// ---------------------------------------------------------------------

	public static function threads( $lesson_id ) {
		global $wpdb;
		$table = SV_DB::table( 'qa' );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE lesson_id = %d ORDER BY created_at ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $lesson_id
		) );
		$threads = array();
		$replies = array();
		foreach ( (array) $rows as $row ) {
			if ( (int) $row->parent_id === 0 ) {
				$threads[ $row->id ] = array( 'question' => $row, 'replies' => array() );
			} else {
				$replies[] = $row;
			}
		}
		foreach ( $replies as $row ) {
			if ( isset( $threads[ $row->parent_id ] ) ) {
				$threads[ $row->parent_id ]['replies'][] = $row;
			}
		}
		// Newest questions first, replies chronological.
		return array_reverse( array_values( $threads ) );
	}

	public static function post_payload( $row, $course_id = 0 ) {
		$course_id = $course_id ?: (int) $row->course_id;
		return array(
			'id'            => (int) $row->id,
			'parent_id'     => (int) $row->parent_id,
			'user_id'       => (int) $row->user_id,
			'author'        => SV_P2B_Core::avatar_name( $row->user_id ),
			'is_instructor' => SV_P2B_Core::can_manage_course( $row->user_id, $course_id ),
			'body'          => (string) $row->body,
			'resolved'      => (bool) $row->resolved,
			'created_at'    => $row->created_at,
			'created_label' => date_i18n( get_option( 'date_format' ), strtotime( $row->created_at ) ),
		);
	}

	public static function thread_payloads( $lesson_id ) {
		$course_id = SV_CPT::item_course_id( $lesson_id );
		$out = array();
		foreach ( self::threads( $lesson_id ) as $thread ) {
			$out[] = array(
				'question' => self::post_payload( $thread['question'], $course_id ),
				'replies'  => array_map( function ( $row ) use ( $course_id ) {
					return SV_P2_QA::post_payload( $row, $course_id );
				}, $thread['replies'] ),
			);
		}
		return $out;
	}

	/** Unanswered = top-level, unresolved, no reply from course instructor/admin. */
	public static function unanswered_count( $user_id, $course_id = 0 ) {
		global $wpdb;
		$table = SV_DB::table( 'qa' );
		if ( $course_id ) {
			$course_ids = array( (int) $course_id );
		} elseif ( user_can( $user_id, 'manage_options' ) ) {
			$course_ids = null;
		} else {
			$course_ids = array_map( function ( $c ) { return $c->ID; }, SV_P2B_Core::manageable_courses( $user_id ) );
			if ( ! $course_ids ) {
				return 0;
			}
		}
		$sql = "SELECT q.id, q.course_id FROM {$table} q WHERE q.parent_id = 0 AND q.resolved = 0"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( null !== $course_ids ) {
			$sql .= ' AND q.course_id IN (' . implode( ',', array_map( 'intval', $course_ids ) ) . ')';
		}
		$questions = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = 0;
		foreach ( (array) $questions as $q ) {
			$replies = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$table} WHERE parent_id = %d", (int) $q->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$answered = false;
			foreach ( (array) $replies as $reply_user ) {
				if ( SV_P2B_Core::can_manage_course( (int) $reply_user, (int) $q->course_id ) ) {
					$answered = true;
					break;
				}
			}
			if ( ! $answered ) {
				$count++;
			}
		}
		return $count;
	}

	private static function rate_limited( $user_id ) {
		$key   = 'sv_p2_qa_rl_' . (int) $user_id;
		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_LIMIT ) {
			return true;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		return false;
	}

	/**
	 * @return array|WP_Error post payload
	 */
	public static function create_post( $user_id, $lesson_id, $body, $parent_id = 0 ) {
		$item = get_post( $lesson_id );
		if ( ! $item || ! in_array( $item->post_type, array( 'sv_lesson', 'sv_quiz' ), true ) ) {
			return new WP_Error( 'sv_p2_invalid_lesson', __( 'Lesson not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		if ( ! SV_Enrollment::can_access_item( $user_id, $lesson_id ) ) {
			return SV_P2B_Core::forbidden( __( 'You must be enrolled to join the discussion.', 'skillzversity-lms' ) );
		}
		$course_id = SV_CPT::item_course_id( $lesson_id );
		if ( ! SV_P2B_Core::can_manage_course( $user_id, $course_id ) ) {
			$lock = SV_P2B_Core::completion_allowed( $user_id, $lesson_id );
			if ( is_wp_error( $lock ) ) {
				return $lock;
			}
			if ( self::rate_limited( $user_id ) ) {
				return new WP_Error( 'sv_p2_rate_limited', __( 'You are posting too quickly. Please wait a bit and try again.', 'skillzversity-lms' ), array( 'status' => 429 ) );
			}
		}
		$body = sanitize_textarea_field( (string) $body );
		if ( '' === $body ) {
			return new WP_Error( 'sv_p2_empty', __( 'Write something first.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}
		global $wpdb;
		$table = SV_DB::table( 'qa' );
		if ( $parent_id ) {
			$parent = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND lesson_id = %d", (int) $parent_id, (int) $lesson_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! $parent ) {
				return new WP_Error( 'sv_p2_not_found', __( 'That question no longer exists.', 'skillzversity-lms' ), array( 'status' => 404 ) );
			}
			// Flatten: replies to replies attach to the top-level question.
			$parent_id = (int) $parent->parent_id ? (int) $parent->parent_id : (int) $parent->id;
		}
		$wpdb->insert( $table, array(
			'lesson_id'  => (int) $lesson_id,
			'course_id'  => (int) $course_id,
			'user_id'    => (int) $user_id,
			'parent_id'  => (int) $parent_id,
			'body'       => $body,
			'resolved'   => 0,
			'created_at' => current_time( 'mysql' ),
		), array( '%d', '%d', '%d', '%d', '%s', '%d', '%s' ) );
		$id = (int) $wpdb->insert_id;
		do_action( 'sv_p2_qa_posted', $id, $user_id, $lesson_id, $parent_id );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return self::post_payload( $row, $course_id );
	}

	public static function set_resolved( $user_id, $post_id, $resolved ) {
		global $wpdb;
		$table = SV_DB::table( 'qa' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return new WP_Error( 'sv_p2_not_found', __( 'Post not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		$top_id = (int) $row->parent_id ? (int) $row->parent_id : (int) $row->id;
		$top    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $top_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $top ) {
			return new WP_Error( 'sv_p2_not_found', __( 'Post not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		if ( (int) $top->user_id !== (int) $user_id && ! SV_P2B_Core::can_manage_course( $user_id, $top->course_id ) ) {
			return SV_P2B_Core::forbidden( __( 'Only the person who asked, or the instructor, can resolve this thread.', 'skillzversity-lms' ) );
		}
		$wpdb->update( $table, array( 'resolved' => $resolved ? 1 : 0, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $top_id ), array( '%d', '%s' ), array( '%d' ) );
		return array( 'id' => $top_id, 'resolved' => (bool) $resolved );
	}

	public static function delete_post( $user_id, $post_id ) {
		global $wpdb;
		$table = SV_DB::table( 'qa' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return new WP_Error( 'sv_p2_not_found', __( 'Post not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		$is_author = (int) $row->user_id === (int) $user_id;
		if ( ! $is_author && ! SV_P2B_Core::can_manage_course( $user_id, $row->course_id ) ) {
			return SV_P2B_Core::forbidden();
		}
		if ( (int) $row->parent_id === 0 ) {
			$wpdb->delete( $table, array( 'parent_id' => (int) $row->id ), array( '%d' ) );
		}
		$wpdb->delete( $table, array( 'id' => (int) $row->id ), array( '%d' ) );
		return true;
	}

	// ---------------------------------------------------------------------
	// REST
	// ---------------------------------------------------------------------

	public static function register_routes() {
		register_rest_route( 'sv-lms/v1', '/qa', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_list' ),
				'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
				'args'                => array( 'lesson_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ) ),
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_create' ),
				'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
				'args'                => array(
					'lesson_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'body'      => array( 'required' => true, 'sanitize_callback' => 'sanitize_textarea_field' ),
					'parent_id' => array( 'sanitize_callback' => 'absint' ),
				),
			),
		) );
		register_rest_route( 'sv-lms/v1', '/qa/(?P<id>\d+)/resolve', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_resolve' ),
			'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
			'args'                => array(
				'id'       => array( 'sanitize_callback' => 'absint' ),
				'resolved' => array( 'sanitize_callback' => 'rest_sanitize_boolean' ),
			),
		) );
		register_rest_route( 'sv-lms/v1', '/qa/(?P<id>\d+)', array(
			'methods'             => 'DELETE',
			'callback'            => array( __CLASS__, 'rest_delete' ),
			'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
			'args'                => array( 'id' => array( 'sanitize_callback' => 'absint' ) ),
		) );
	}

	public static function rest_list( $request ) {
		$lesson_id = (int) $request['lesson_id'];
		$user_id   = get_current_user_id();
		if ( ! SV_Enrollment::can_access_item( $user_id, $lesson_id ) ) {
			return SV_P2B_Core::forbidden();
		}
		return rest_ensure_response( array( 'threads' => self::thread_payloads( $lesson_id ) ) );
	}

	public static function rest_create( $request ) {
		$result = self::create_post( get_current_user_id(), (int) $request['lesson_id'], (string) $request['body'], (int) ( $request['parent_id'] ?? 0 ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'post' => $result ) );
	}

	public static function rest_resolve( $request ) {
		$result = self::set_resolved( get_current_user_id(), (int) $request['id'], ! empty( $request['resolved'] ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( $result );
	}

	public static function rest_delete( $request ) {
		$result = self::delete_post( get_current_user_id(), (int) $request['id'] );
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
		$atts      = shortcode_atts( array( 'lesson_id' => 0 ), $atts, 'sv_p2_qa' );
		$lesson_id = (int) $atts['lesson_id'];
		if ( ! $lesson_id ) {
			return '';
		}
		if ( ! is_user_logged_in() || ! SV_Enrollment::can_access_item( get_current_user_id(), $lesson_id ) ) {
			return '<p>' . esc_html__( 'Enroll in this course to join the discussion.', 'skillzversity-lms' ) . '</p>';
		}
		return self::render_section( $lesson_id, get_current_user_id() );
	}

	public static function render_section( $lesson_id, $user_id ) {
		$course_id   = SV_CPT::item_course_id( $lesson_id );
		$can_manage  = SV_P2B_Core::can_manage_course( $user_id, $course_id );
		$unanswered  = $can_manage ? self::unanswered_count( $user_id, $course_id ) : 0;
		ob_start();
		?>
		<section class="sv-p2-qa" data-sv-p2-qa data-lesson="<?php echo esc_attr( $lesson_id ); ?>" data-course="<?php echo esc_attr( $course_id ); ?>" data-user="<?php echo esc_attr( $user_id ); ?>" data-manage="<?php echo $can_manage ? '1' : '0'; ?>" aria-label="<?php esc_attr_e( 'Questions and answers', 'skillzversity-lms' ); ?>">
			<h3><?php esc_html_e( 'Questions & answers', 'skillzversity-lms' ); ?>
				<?php if ( $can_manage && $unanswered > 0 ) : ?>
					<span class="sv-p2-badge"><?php echo esc_html( sprintf( __( '%d unanswered', 'skillzversity-lms' ), $unanswered ) ); ?></span>
				<?php endif; ?>
			</h3>
			<div class="sv-p2-qa__threads" data-sv-p2-qa-threads>
				<p class="sv-muted"><?php esc_html_e( 'Loading questions…', 'skillzversity-lms' ); ?></p>
			</div>
			<form class="sv-p2-qa__ask" data-sv-p2-qa-ask>
				<label class="sv-field"><span><?php esc_html_e( 'Ask a question about this lesson', 'skillzversity-lms' ); ?></span>
					<textarea name="body" rows="3" placeholder="<?php esc_attr_e( 'Type your question…', 'skillzversity-lms' ); ?>"></textarea>
				</label>
				<button type="submit" class="sv-btn sv-btn--primary"><?php esc_html_e( 'Post question', 'skillzversity-lms' ); ?></button>
				<p class="sv-p2-msg" data-sv-p2-qa-msg role="status" aria-live="polite"></p>
			</form>
		</section>
		<?php
		return ob_get_clean();
	}

	// ---------------------------------------------------------------------
	// Admin moderation
	// ---------------------------------------------------------------------

	public static function admin_menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Q&A Moderation', 'skillzversity-lms' ), __( 'Q&A', 'skillzversity-lms' ), 'sv_manage_courses', 'sv-p2-qa', array( __CLASS__, 'admin_page' ) );
	}

	public static function admin_page() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$user_id   = get_current_user_id();
		$courses   = SV_P2B_Core::manageable_courses( $user_id );
		$course_id = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$only_open = isset( $_GET['open'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		global $wpdb;
		$table = SV_DB::table( 'qa' );
		$where = array( 'parent_id = 0' );
		$args  = array();
		if ( ! user_can( $user_id, 'manage_options' ) ) {
			$ids = array_map( function ( $c ) { return $c->ID; }, $courses );
			if ( ! $ids ) {
				$ids = array( 0 );
			}
			$where[] = 'course_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ')';
		}
		if ( $course_id ) {
			$where[] = 'course_id = %d';
			$args[]  = $course_id;
		}
		if ( $only_open ) {
			$where[] = 'resolved = 0';
		}
		$args[] = 100;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY created_at DESC LIMIT %d', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Q&A Moderation', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2B_Core::admin_notice(); ?>
			<p><?php echo esc_html( sprintf( __( '%d unanswered question(s) across your courses.', 'skillzversity-lms' ), self::unanswered_count( $user_id ) ) ); ?></p>
			<form method="get" style="margin:12px 0;display:flex;gap:8px;align-items:end;">
				<input type="hidden" name="page" value="sv-p2-qa">
				<label><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?><br>
					<select name="course_id"><option value="0"><?php esc_html_e( 'All my courses', 'skillzversity-lms' ); ?></option>
					<?php foreach ( $courses as $course ) : ?><option value="<?php echo esc_attr( $course->ID ); ?>" <?php selected( $course_id, $course->ID ); ?>><?php echo esc_html( $course->post_title ); ?></option><?php endforeach; ?>
					</select></label>
				<label><input type="checkbox" name="open" value="1" <?php checked( $only_open ); ?>> <?php esc_html_e( 'Unresolved only', 'skillzversity-lms' ); ?></label>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'skillzversity-lms' ); ?></button>
			</form>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Question', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Course / Lesson', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Replies', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Date', 'skillzversity-lms' ); ?></th><th></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $rows as $row ) : ?>
					<?php $reply_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE parent_id = %d", (int) $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared ?>
					<tr>
						<td><?php echo esc_html( wp_trim_words( $row->body, 25 ) ); ?></td>
						<td><?php echo esc_html( get_the_title( $row->course_id ) ); ?><br><span class="description"><?php echo esc_html( get_the_title( $row->lesson_id ) ); ?></span></td>
						<td><?php echo esc_html( SV_P2B_Core::avatar_name( $row->user_id ) ); ?></td>
						<td><?php echo esc_html( $reply_count ); ?></td>
						<td><?php echo $row->resolved ? esc_html__( 'Resolved', 'skillzversity-lms' ) : esc_html__( 'Open', 'skillzversity-lms' ); ?></td>
						<td><?php echo esc_html( $row->created_at ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Delete this thread and its replies?', 'skillzversity-lms' ) ); ?>');">
								<?php wp_nonce_field( 'sv_p2_qa_delete' ); ?>
								<input type="hidden" name="action" value="sv_p2_qa_delete">
								<input type="hidden" name="post_id" value="<?php echo esc_attr( $row->id ); ?>">
								<input type="hidden" name="course_id" value="<?php echo esc_attr( $course_id ); ?>">
								<button type="submit" class="button button-small"><?php esc_html_e( 'Delete', 'skillzversity-lms' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $rows ) ) : ?><tr><td colspan="7"><?php esc_html_e( 'No questions yet.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function handle_admin_delete() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_qa_delete' );
		$result = self::delete_post( get_current_user_id(), isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0 );
		$args = array( 'course_id' => isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0 );
		if ( is_wp_error( $result ) ) {
			$args['sv_p2_err'] = rawurlencode( $result->get_error_message() );
		} else {
			$args['sv_p2_msg'] = rawurlencode( __( 'Thread deleted.', 'skillzversity-lms' ) );
		}
		SV_P2B_Core::redirect_admin( 'sv-p2-qa', $args );
	}
}
