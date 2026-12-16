<?php
/**
 * Phase 2B — Drip content.
 *
 * Lesson meta:
 *  _sv_p2_drip_type : '' (inherit course default) | none | days | date
 *  _sv_p2_drip_days : days after enrollment (type=days)
 *  _sv_p2_drip_date : fixed unlock datetime (type=date, site timezone)
 * Course meta:
 *  _sv_p2_drip_interval_days : default drip — curriculum item at index i
 *                              unlocks enrolled_at + i * interval days.
 *                              0 = no course-level drip.
 *
 * Instructors/admins are never locked; completed items stay unlocked.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Drip {

	public static function register() {
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_boxes' ) );
		add_action( 'save_post_sv_lesson', array( __CLASS__, 'save_lesson' ), 20, 2 );
		add_action( 'save_post_sv_quiz', array( __CLASS__, 'save_lesson' ), 20, 2 );
		add_action( 'save_post_sv_course', array( __CLASS__, 'save_course' ), 20, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	// ---------------------------------------------------------------------
	// Core logic
	// ---------------------------------------------------------------------

	/** @return int|null unlock timestamp, or null when not drip-locked. */
	public static function unlock_at( $user_id, $item_id ) {
		$item = get_post( $item_id );
		if ( ! $item || ! in_array( $item->post_type, array( 'sv_lesson', 'sv_quiz' ), true ) ) {
			return null;
		}
		$course_id = SV_CPT::item_course_id( $item_id );
		if ( ! $course_id ) {
			return null;
		}
		if ( SV_P2B_Core::can_manage_course( $user_id, $course_id ) ) {
			return null;
		}
		if ( SV_Progress::is_item_completed( $user_id, $item_id ) ) {
			return null;
		}

		$type = (string) get_post_meta( $item_id, '_sv_p2_drip_type', true );

		if ( 'none' === $type ) {
			return null;
		}
		if ( 'date' === $type ) {
			$date = (string) get_post_meta( $item_id, '_sv_p2_drip_date', true );
			if ( $date ) {
				$ts = strtotime( $date );
				if ( $ts ) {
					return $ts;
				}
			}
			return null;
		}

		$enrollment = SV_Enrollment::get_enrollment( $user_id, $course_id );
		if ( ! $enrollment ) {
			return null;
		}
		$enrolled_ts = strtotime( $enrollment->enrolled_at );

		if ( 'days' === $type ) {
			$days = max( 0, (int) get_post_meta( $item_id, '_sv_p2_drip_days', true ) );
			return $enrolled_ts + ( $days * DAY_IN_SECONDS );
		}

		// Inherit course default: interval per curriculum position.
		$interval = (int) get_post_meta( $course_id, '_sv_p2_drip_interval_days', true );
		if ( $interval > 0 ) {
			$ids   = SV_CPT::course_item_ids( $course_id );
			$index = array_search( (int) $item_id, $ids, true );
			if ( $index !== false && $index > 0 ) {
				return $enrolled_ts + ( $index * $interval * DAY_IN_SECONDS );
			}
		}
		return null;
	}

	public static function is_locked( $user_id, $item_id ) {
		$unlock = self::unlock_at( $user_id, $item_id );
		return $unlock !== null && $unlock > time();
	}

	/** @return array<int,array{locked:bool,unlock_at:?int,unlock_label:string}> keyed by item id */
	public static function course_status( $user_id, $course_id ) {
		$out = array();
		foreach ( SV_CPT::course_item_ids( $course_id ) as $item_id ) {
			$unlock = self::unlock_at( $user_id, $item_id );
			$locked = $unlock !== null && $unlock > time();
			$out[ $item_id ] = array(
				'locked'       => $locked,
				'unlock_at'    => $unlock,
				'unlock_label' => $unlock ? date_i18n( get_option( 'date_format' ), $unlock ) : '',
			);
		}
		return $out;
	}

	public static function lock_notice_html( $user_id, $item_id ) {
		$unlock = self::unlock_at( $user_id, $item_id );
		$label  = $unlock ? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $unlock ) : '';
		ob_start();
		?>
		<div class="sv-p2-locked" role="status">
			<p class="sv-p2-locked__icon" aria-hidden="true">🔒</p>
			<h3><?php esc_html_e( 'This lesson is not available yet', 'skillzversity-lms' ); ?></h3>
			<p><?php echo esc_html( sprintf( __( 'It unlocks on %s. Keep going with the earlier lessons in the meantime.', 'skillzversity-lms' ), $label ) ); ?></p>
		</div>
		<?php
		return ob_get_clean();
	}

	// ---------------------------------------------------------------------
	// REST
	// ---------------------------------------------------------------------

	public static function register_routes() {
		register_rest_route( 'sv-lms/v1', '/drip/status', array(
			'methods'             => 'GET',
			'callback'            => array( __CLASS__, 'rest_status' ),
			'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
			'args'                => array( 'course_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ) ),
		) );
	}

	public static function rest_status( $request ) {
		$course_id = (int) $request['course_id'];
		$user_id   = get_current_user_id();
		if ( ! SV_Enrollment::is_enrolled( $user_id, $course_id ) ) {
			return SV_P2B_Core::forbidden( __( 'You must be enrolled in this course.', 'skillzversity-lms' ) );
		}
		$items = array();
		foreach ( self::course_status( $user_id, $course_id ) as $item_id => $row ) {
			$items[] = array(
				'item_id'      => $item_id,
				'locked'       => $row['locked'],
				'unlock_at'    => $row['unlock_at'] ? gmdate( 'c', $row['unlock_at'] ) : null,
				'unlock_label' => $row['unlock_label'],
			);
		}
		return rest_ensure_response( array( 'items' => $items ) );
	}

	// ---------------------------------------------------------------------
	// Admin meta boxes
	// ---------------------------------------------------------------------

	public static function meta_boxes() {
		add_meta_box( 'sv_p2_drip_lesson', __( 'Drip / Unlock Schedule', 'skillzversity-lms' ), array( __CLASS__, 'lesson_box' ), array( 'sv_lesson', 'sv_quiz' ), 'side', 'default' );
		add_meta_box( 'sv_p2_drip_course', __( 'Drip Schedule (course default)', 'skillzversity-lms' ), array( __CLASS__, 'course_box' ), 'sv_course', 'side', 'default' );
	}

	public static function lesson_box( $post ) {
		wp_nonce_field( 'sv_p2_save_drip', 'sv_p2_drip_nonce' );
		$type = (string) get_post_meta( $post->ID, '_sv_p2_drip_type', true );
		$days = (int) get_post_meta( $post->ID, '_sv_p2_drip_days', true );
		$date = (string) get_post_meta( $post->ID, '_sv_p2_drip_date', true );
		?>
		<p>
			<label for="sv_p2_drip_type"><?php esc_html_e( 'Unlock rule', 'skillzversity-lms' ); ?></label><br>
			<select name="sv_p2_drip_type" id="sv_p2_drip_type" class="widefat">
				<option value="" <?php selected( $type, '' ); ?>><?php esc_html_e( 'Course default', 'skillzversity-lms' ); ?></option>
				<option value="none" <?php selected( $type, 'none' ); ?>><?php esc_html_e( 'No drip (always available)', 'skillzversity-lms' ); ?></option>
				<option value="days" <?php selected( $type, 'days' ); ?>><?php esc_html_e( 'Days after enrollment', 'skillzversity-lms' ); ?></option>
				<option value="date" <?php selected( $type, 'date' ); ?>><?php esc_html_e( 'Fixed date', 'skillzversity-lms' ); ?></option>
			</select>
		</p>
		<p>
			<label for="sv_p2_drip_days"><?php esc_html_e( 'Days after enrollment', 'skillzversity-lms' ); ?></label><br>
			<input type="number" name="sv_p2_drip_days" id="sv_p2_drip_days" value="<?php echo esc_attr( $days ); ?>" min="0" class="widefat">
		</p>
		<p>
			<label for="sv_p2_drip_date"><?php esc_html_e( 'Unlock date & time', 'skillzversity-lms' ); ?></label><br>
			<input type="datetime-local" name="sv_p2_drip_date" id="sv_p2_drip_date" value="<?php echo esc_attr( $date ? date( 'Y-m-d\TH:i', strtotime( $date ) ) : '' ); ?>" class="widefat">
		</p>
		<p class="description"><?php esc_html_e( 'Locked lessons cannot be completed until they unlock. Instructors always see everything.', 'skillzversity-lms' ); ?></p>
		<?php
	}

	public static function course_box( $post ) {
		wp_nonce_field( 'sv_p2_save_course_drip', 'sv_p2_course_drip_nonce' );
		$interval = (int) get_post_meta( $post->ID, '_sv_p2_drip_interval_days', true );
		?>
		<p>
			<label for="sv_p2_drip_interval_days"><?php esc_html_e( 'Days between lesson unlocks', 'skillzversity-lms' ); ?></label><br>
			<input type="number" name="sv_p2_drip_interval_days" id="sv_p2_drip_interval_days" value="<?php echo esc_attr( $interval ); ?>" min="0" class="widefat">
		</p>
		<p class="description"><?php esc_html_e( '0 = no course drip. Example: 2 unlocks lesson 1 on day 0, lesson 2 on day 2, lesson 3 on day 4, and so on. A lesson’s own unlock rule overrides this.', 'skillzversity-lms' ); ?></p>
		<?php
	}

	public static function save_lesson( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST['sv_p2_drip_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sv_p2_drip_nonce'] ) ), 'sv_p2_save_drip' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$type = isset( $_POST['sv_p2_drip_type'] ) ? sanitize_key( wp_unslash( $_POST['sv_p2_drip_type'] ) ) : '';
		if ( ! in_array( $type, array( '', 'none', 'days', 'date' ), true ) ) {
			$type = '';
		}
		update_post_meta( $post_id, '_sv_p2_drip_type', $type );
		update_post_meta( $post_id, '_sv_p2_drip_days', isset( $_POST['sv_p2_drip_days'] ) ? max( 0, absint( $_POST['sv_p2_drip_days'] ) ) : 0 );
		$date = isset( $_POST['sv_p2_drip_date'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_p2_drip_date'] ) ) : '';
		update_post_meta( $post_id, '_sv_p2_drip_date', $date ? date( 'Y-m-d H:i:s', strtotime( $date ) ) : '' );
	}

	public static function save_course( $post_id, $post ) {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST['sv_p2_course_drip_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sv_p2_course_drip_nonce'] ) ), 'sv_p2_save_course_drip' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		update_post_meta( $post_id, '_sv_p2_drip_interval_days', isset( $_POST['sv_p2_drip_interval_days'] ) ? max( 0, absint( $_POST['sv_p2_drip_interval_days'] ) ) : 0 );
	}
}
