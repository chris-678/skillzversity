<?php
/**
 * Phase 2B — Course reviews.
 *
 * Eligibility: the student has COMPLETED the course (enrollment status
 * 'completed' or every item complete — exact check, never a rounded %). One review per student per course,
 * editable; new/edited reviews go to 'pending' for moderation
 * (filter sv_p2_reviews_auto_approve to auto-approve).
 * Aggregate (average + count of approved reviews) is cached in a
 * transient and invalidated on any change.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Reviews {

	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ), 30 );
		add_action( 'admin_post_sv_p2_review_moderate', array( __CLASS__, 'handle_moderate' ) );
		add_shortcode( 'sv_course_reviews', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'sv_reviews_slider', array( __CLASS__, 'slider_shortcode' ) );
	}

	// ---------------------------------------------------------------------
	// Data
	// ---------------------------------------------------------------------

	public static function is_eligible( $user_id, $course_id ) {
		if ( ! $user_id || ! $course_id ) {
			return false;
		}
		if ( SV_P2B_Core::can_manage_course( $user_id, $course_id ) ) {
			return false; // Instructors don't review their own course.
		}
		$enrollment = SV_Enrollment::get_enrollment( $user_id, $course_id );
		if ( ! $enrollment ) {
			return false;
		}
		return $enrollment->status === 'completed' || SV_Progress::is_fully_complete( $user_id, $course_id );
	}

	public static function get_review( $user_id, $course_id ) {
		global $wpdb;
		$table = SV_DB::table( 'reviews' );
		return $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE user_id = %d AND course_id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $user_id, (int) $course_id
		) );
	}

	/**
	 * Create or update the student's review.
	 *
	 * @return array|WP_Error review payload
	 */
	public static function submit( $user_id, $course_id, $rating, $title = '', $body = '' ) {
		$course = get_post( $course_id );
		if ( ! $course || $course->post_type !== 'sv_course' ) {
			return new WP_Error( 'sv_p2_invalid_course', __( 'Course not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		if ( ! self::is_eligible( $user_id, $course_id ) ) {
			return SV_P2B_Core::forbidden( __( 'Complete the course to leave a review.', 'skillzversity-lms' ) );
		}
		$rating = max( 1, min( 5, (int) $rating ) );
		$title  = sanitize_text_field( (string) $title );
		$body   = sanitize_textarea_field( (string) $body );
		$status = apply_filters( 'sv_p2_reviews_auto_approve', false ) ? 'approved' : 'pending';

		global $wpdb;
		$table    = SV_DB::table( 'reviews' );
		$existing = self::get_review( $user_id, $course_id );
		$now      = current_time( 'mysql' );
		if ( $existing ) {
			$wpdb->update( $table, array(
				'rating'     => $rating,
				'title'      => $title,
				'body'       => $body,
				'status'     => $status,
				'updated_at' => $now,
			), array( 'id' => (int) $existing->id ), array( '%d', '%s', '%s', '%s', '%s' ), array( '%d' ) );
			$id = (int) $existing->id;
		} else {
			$wpdb->insert( $table, array(
				'course_id'  => (int) $course_id,
				'user_id'    => (int) $user_id,
				'rating'     => $rating,
				'title'      => $title,
				'body'       => $body,
				'status'     => $status,
				'created_at' => $now,
			), array( '%d', '%d', '%d', '%s', '%s', '%s', '%s' ) );
			$id = (int) $wpdb->insert_id;
		}
		self::invalidate( $course_id );
		do_action( 'sv_p2_review_submitted', $id, $user_id, $course_id );
		return self::payload( self::get_review( $user_id, $course_id ) );
	}

	public static function moderate( $moderator_id, $review_id, $status ) {
		global $wpdb;
		$table  = SV_DB::table( 'reviews' );
		$review = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $review_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $review ) {
			return new WP_Error( 'sv_p2_not_found', __( 'Review not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		if ( ! SV_P2B_Core::can_manage_course( $moderator_id, $review->course_id ) ) {
			return SV_P2B_Core::forbidden();
		}
		if ( ! in_array( $status, array( 'approved', 'pending', 'hidden' ), true ) ) {
			return new WP_Error( 'sv_p2_invalid_status', __( 'Invalid status.', 'skillzversity-lms' ), array( 'status' => 400 ) );
		}
		$wpdb->update( $table, array( 'status' => $status, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $review->id ), array( '%s', '%s' ), array( '%d' ) );
		self::invalidate( $review->course_id );
		do_action( 'sv_p2_review_moderated', (int) $review->id, $status );
		return true;
	}

	public static function delete( $user_id, $review_id ) {
		global $wpdb;
		$table  = SV_DB::table( 'reviews' );
		$review = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $review_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $review ) {
			return new WP_Error( 'sv_p2_not_found', __( 'Review not found.', 'skillzversity-lms' ), array( 'status' => 404 ) );
		}
		if ( (int) $review->user_id !== (int) $user_id && ! SV_P2B_Core::can_manage_course( $user_id, $review->course_id ) ) {
			return SV_P2B_Core::forbidden();
		}
		$wpdb->delete( $table, array( 'id' => (int) $review->id ), array( '%d' ) );
		self::invalidate( $review->course_id );
		return true;
	}

	public static function approved_for_course( $course_id, $limit = 10, $offset = 0 ) {
		global $wpdb;
		$table = SV_DB::table( 'reviews' );
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE course_id = %d AND status = 'approved' ORDER BY created_at DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $course_id, (int) $limit, (int) $offset
		) );
	}

	/** @return array{average:float,count:int} approved reviews only, transient-cached. */
	public static function aggregate( $course_id ) {
		$key    = 'sv_p2_review_agg_' . (int) $course_id;
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$table = SV_DB::table( 'reviews' );
		$row   = $wpdb->get_row( $wpdb->prepare(
			"SELECT AVG(rating) AS avg_rating, COUNT(*) AS cnt FROM {$table} WHERE course_id = %d AND status = 'approved'", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			(int) $course_id
		) );
		$agg = array(
			'average' => $row && $row->avg_rating !== null ? round( (float) $row->avg_rating, 1 ) : 0.0,
			'count'   => $row ? (int) $row->cnt : 0,
		);
		set_transient( $key, $agg, 12 * HOUR_IN_SECONDS );
		return $agg;
	}

	public static function invalidate( $course_id ) {
		delete_transient( 'sv_p2_review_agg_' . (int) $course_id );
	}

	public static function pending_count( $user_id ) {
		global $wpdb;
		$table = SV_DB::table( 'reviews' );
		if ( user_can( $user_id, 'manage_options' ) ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$ids = array_map( function ( $c ) { return $c->ID; }, SV_P2B_Core::manageable_courses( $user_id ) );
		if ( ! $ids ) {
			return 0;
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status = 'pending' AND course_id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function payload( $row ) {
		if ( ! $row ) {
			return null;
		}
		return array(
			'id'            => (int) $row->id,
			'course_id'     => (int) $row->course_id,
			'user_id'       => (int) $row->user_id,
			'author'        => SV_P2B_Core::avatar_name( $row->user_id ),
			'rating'        => (int) $row->rating,
			'title'         => $row->title,
			'body'          => (string) $row->body,
			'status'        => $row->status,
			'created_at'    => $row->created_at,
			'created_label' => date_i18n( get_option( 'date_format' ), strtotime( $row->created_at ) ),
		);
	}

	// ---------------------------------------------------------------------
	// REST
	// ---------------------------------------------------------------------

	public static function register_routes() {
		register_rest_route( 'sv-lms/v1', '/reviews', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_list' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'course_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'per_page'  => array( 'sanitize_callback' => 'absint' ),
				),
			),
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_submit' ),
				'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
				'args'                => array(
					'course_id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'rating'    => array( 'required' => true, 'sanitize_callback' => 'absint' ),
					'title'     => array( 'sanitize_callback' => 'sanitize_text_field' ),
					'body'      => array( 'sanitize_callback' => 'sanitize_textarea_field' ),
				),
			),
		) );
		register_rest_route( 'sv-lms/v1', '/reviews/(?P<id>\d+)/moderate', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_moderate' ),
			'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
			'args'                => array(
				'id'     => array( 'sanitize_callback' => 'absint' ),
				'status' => array( 'required' => true, 'sanitize_callback' => 'sanitize_key' ),
			),
		) );
		register_rest_route( 'sv-lms/v1', '/reviews/(?P<id>\d+)', array(
			'methods'             => 'DELETE',
			'callback'            => array( __CLASS__, 'rest_delete' ),
			'permission_callback' => array( 'SV_P2B_Core', 'require_login' ),
			'args'                => array( 'id' => array( 'sanitize_callback' => 'absint' ) ),
		) );
	}

	public static function rest_list( $request ) {
		$course_id = (int) $request['course_id'];
		$limit     = min( 50, max( 1, (int) ( $request['per_page'] ?: 10 ) ) );
		$agg       = self::aggregate( $course_id );
		$user_id   = get_current_user_id();
		return rest_ensure_response( array(
			'average'   => $agg['average'],
			'count'     => $agg['count'],
			'reviews'   => array_map( array( __CLASS__, 'payload' ), (array) self::approved_for_course( $course_id, $limit ) ),
			'can_review' => $user_id ? self::is_eligible( $user_id, $course_id ) : false,
			'my_review' => $user_id ? self::payload( self::get_review( $user_id, $course_id ) ) : null,
		) );
	}

	public static function rest_submit( $request ) {
		$result = self::submit( get_current_user_id(), (int) $request['course_id'], (int) $request['rating'], (string) ( $request['title'] ?? '' ), (string) ( $request['body'] ?? '' ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$message = $result['status'] === 'approved'
			? __( 'Thank you! Your review is live.', 'skillzversity-lms' )
			: __( 'Thank you! Your review will appear after a quick moderation check.', 'skillzversity-lms' );
		return rest_ensure_response( array( 'review' => $result, 'message' => $message ) );
	}

	public static function rest_moderate( $request ) {
		$result = self::moderate( get_current_user_id(), (int) $request['id'], sanitize_key( $request['status'] ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'moderated' => true ) );
	}

	public static function rest_delete( $request ) {
		$result = self::delete( get_current_user_id(), (int) $request['id'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return rest_ensure_response( array( 'deleted' => true ) );
	}

	// ---------------------------------------------------------------------
	// Rendering — [sv_course_reviews course_id=""]
	// ---------------------------------------------------------------------

	public static function shortcode( $atts ) {
		SV_P2B_Core::enqueue();
		$atts      = shortcode_atts( array( 'course_id' => 0, 'limit' => 10, 'heading' => '1' ), $atts, 'sv_course_reviews' );
		$course_id = (int) $atts['course_id'];
		if ( ! $course_id && is_singular( 'sv_course' ) ) {
			$course_id = get_the_ID();
		}
		if ( ! $course_id ) {
			return '';
		}
		return self::render( $course_id, (int) $atts['limit'], '0' !== (string) $atts['heading'] );
	}

	public static function render( $course_id, $limit = 10, $heading = true ) {
		$agg     = self::aggregate( $course_id );
		$reviews = self::approved_for_course( $course_id, $limit );
		$user_id = get_current_user_id();
		$mine    = $user_id ? self::get_review( $user_id, $course_id ) : null;
		$can     = $user_id ? self::is_eligible( $user_id, $course_id ) : false;
		ob_start();
		?>
		<section class="sv-p2-reviews" id="sv-p2-reviews" data-sv-p2-reviews data-course="<?php echo esc_attr( $course_id ); ?>" aria-label="<?php esc_attr_e( 'Student reviews', 'skillzversity-lms' ); ?>">
			<?php if ( $heading ) : ?><h2><?php esc_html_e( 'Student reviews', 'skillzversity-lms' ); ?></h2><?php endif; ?>
			<p class="sv-p2-reviews__summary">
				<?php echo SV_P2B_Core::stars( $agg['average'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<strong><?php echo esc_html( number_format_i18n( $agg['average'], 1 ) ); ?></strong>
				<span class="sv-muted"><?php echo esc_html( sprintf( _n( 'from %d review', 'from %d reviews', $agg['count'], 'skillzversity-lms' ), $agg['count'] ) ); ?></span>
			</p>
			<?php if ( empty( $reviews ) ) : ?>
				<p><?php esc_html_e( 'No reviews yet. Finish the course and be the first to share your experience.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<ul class="sv-p2-review-list">
					<?php foreach ( $reviews as $review ) : ?>
						<li class="sv-p2-review">
							<p class="sv-p2-review__head"><?php echo SV_P2B_Core::stars( $review->rating ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <strong><?php echo esc_html( $review->title ); ?></strong></p>
							<?php if ( $review->body ) : ?><p><?php echo esc_html( $review->body ); ?></p><?php endif; ?>
							<p class="sv-muted"><?php echo esc_html( SV_P2B_Core::avatar_name( $review->user_id ) ); ?> · <?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $review->created_at ) ) ); ?></p>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( $can ) : ?>
				<form class="sv-p2-review-form" data-sv-p2-review-form>
					<h3><?php echo $mine ? esc_html__( 'Update your review', 'skillzversity-lms' ) : esc_html__( 'Leave a review', 'skillzversity-lms' ); ?></h3>
					<?php if ( $mine && $mine->status === 'pending' ) : ?><p class="sv-muted"><?php esc_html_e( 'Your review is awaiting moderation.', 'skillzversity-lms' ); ?></p><?php endif; ?>
					<fieldset class="sv-p2-rating">
						<legend><?php esc_html_e( 'Your rating', 'skillzversity-lms' ); ?></legend>
						<?php for ( $i = 5; $i >= 1; $i-- ) : ?>
							<label><input type="radio" name="rating" value="<?php echo esc_attr( $i ); ?>" <?php checked( $mine ? (int) $mine->rating : 5, $i ); ?>> <?php echo esc_html( $i ); ?> ★</label>
						<?php endfor; ?>
					</fieldset>
					<label class="sv-field"><span><?php esc_html_e( 'Headline', 'skillzversity-lms' ); ?></span>
						<input type="text" name="title" value="<?php echo esc_attr( $mine ? $mine->title : '' ); ?>" maxlength="255">
					</label>
					<label class="sv-field"><span><?php esc_html_e( 'Your review', 'skillzversity-lms' ); ?></span>
						<textarea name="body" rows="4"><?php echo esc_textarea( $mine ? $mine->body : '' ); ?></textarea>
					</label>
					<button type="submit" class="sv-btn sv-btn--primary"><?php echo $mine ? esc_html__( 'Update review', 'skillzversity-lms' ) : esc_html__( 'Submit review', 'skillzversity-lms' ); ?></button>
					<p class="sv-p2-msg" data-sv-p2-review-msg role="status" aria-live="polite"></p>
				</form>
			<?php elseif ( $user_id && SV_Enrollment::is_enrolled( $user_id, $course_id ) ) : ?>
				<p class="sv-muted"><?php esc_html_e( 'Complete this course to leave a review.', 'skillzversity-lms' ); ?></p>
			<?php endif; ?>
		</section>
		<?php
		return ob_get_clean();
	}

	/** Compact CTA used inside the player after course completion. */
	public static function render_player_cta( $course_id, $user_id ) {
		if ( ! self::is_eligible( $user_id, $course_id ) ) {
			return '';
		}
		$mine = self::get_review( $user_id, $course_id );
		if ( $mine ) {
			return '';
		}
		ob_start();
		?>
		<section class="sv-p2-review-cta">
			<h3><?php esc_html_e( '🎉 Course complete — how was it?', 'skillzversity-lms' ); ?></h3>
			<p><?php esc_html_e( 'Your review helps other students choose with confidence.', 'skillzversity-lms' ); ?></p>
			<a class="sv-btn sv-btn--primary" href="<?php echo esc_url( get_permalink( $course_id ) ); ?>#sv-p2-reviews"><?php esc_html_e( 'Write a review', 'skillzversity-lms' ); ?></a>
		</section>
		<?php
		return ob_get_clean();
	}


	// ---------------------------------------------------------------------
	// Homepage reviews slider — [sv_reviews_slider limit="10"]
	// ---------------------------------------------------------------------

	/** Approved 4–5 star reviews with substantive text, best first. */
	public static function positive_reviews( $limit = 10 ) {
		global $wpdb;
		$table = SV_DB::table( 'reviews' );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE status = 'approved' AND rating >= 4 AND CHAR_LENGTH(TRIM(body)) >= 40 ORDER BY rating DESC, CHAR_LENGTH(body) DESC, created_at DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			max( 1, (int) $limit ) * 3
		) );
		$seen = array();
		$out  = array();
		foreach ( (array) $rows as $row ) {
			if ( isset( $seen[ (int) $row->user_id ] ) ) {
				continue; // One card per student.
			}
			$seen[ (int) $row->user_id ] = true;
			$out[] = $row;
			if ( count( $out ) >= (int) $limit ) {
				break;
			}
		}
		return $out;
	}

	/** Student's full name: first + last name meta when present, else display name. */
	public static function full_name( $user_id ) {
		$first = trim( (string) get_user_meta( (int) $user_id, 'first_name', true ) );
		$last  = trim( (string) get_user_meta( (int) $user_id, 'last_name', true ) );
		$full  = trim( $first . ' ' . $last );
		if ( '' !== $full ) {
			return $full;
		}
		$user = get_userdata( (int) $user_id );
		return $user ? $user->display_name : __( 'Skillzversity student', 'skillzversity-lms' );
	}

	public static function slider_shortcode( $atts ) {
		$atts    = shortcode_atts( array( 'limit' => 10 ), $atts, 'sv_reviews_slider' );
		$reviews = self::positive_reviews( (int) $atts['limit'] );
		if ( empty( $reviews ) ) {
			return '';
		}
		SV_P2B_Core::enqueue();
		$cards = '';
		foreach ( $reviews as $review ) {
			$course = get_the_title( (int) $review->course_id );
			$quote  = wp_trim_words( (string) $review->body, 42, '…' );
			$cards .= '<figure class="sv-reviews-slider__card">'
				. '<p class="sv-reviews-slider__stars">' . SV_P2B_Core::stars( $review->rating ) . '</p>'
				. '<blockquote>' . esc_html( $quote ) . '</blockquote>'
				. '<figcaption><strong>' . esc_html( self::full_name( $review->user_id ) ) . '</strong>'
				. ( $course ? '<span>' . esc_html( $course ) . '</span>' : '' )
				. '</figcaption></figure>';
		}
		ob_start();
		?>
		<div class="sv-reviews-slider">
			<div class="sv-reviews-slider__viewport" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Student reviews carousel', 'skillzversity-lms' ); ?>">
				<div class="sv-reviews-slider__track">
					<?php echo $cards; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?>
					<div class="sv-reviews-slider__dup" aria-hidden="true"><?php echo $cards; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above. ?></div>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	// ---------------------------------------------------------------------
	// Admin moderation
	// ---------------------------------------------------------------------

	public static function admin_menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Course Reviews', 'skillzversity-lms' ), __( 'Reviews', 'skillzversity-lms' ), 'sv_manage_courses', 'sv-p2-reviews', array( __CLASS__, 'admin_page' ) );
	}

	public static function admin_page() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		global $wpdb;
		$user_id   = get_current_user_id();
		$courses   = SV_P2B_Core::manageable_courses( $user_id );
		$course_id = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status    = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'pending'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$table     = SV_DB::table( 'reviews' );
		$where     = array( '1=1' );
		$args      = array();
		if ( ! user_can( $user_id, 'manage_options' ) ) {
			$ids = array_map( function ( $c ) { return $c->ID; }, $courses );
			$where[] = 'course_id IN (' . ( $ids ? implode( ',', array_map( 'intval', $ids ) ) : '0' ) . ')';
		}
		if ( $course_id ) {
			$where[] = 'course_id = %d';
			$args[]  = $course_id;
		}
		if ( $status ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}
		$args[] = 100;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . ' ORDER BY created_at DESC LIMIT %d', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Course Reviews', 'skillzversity-lms' ); ?></h1>
			<?php SV_P2B_Core::admin_notice(); ?>
			<form method="get" style="margin:12px 0;display:flex;gap:8px;align-items:end;">
				<input type="hidden" name="page" value="sv-p2-reviews">
				<label><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?><br>
					<select name="course_id"><option value="0"><?php esc_html_e( 'All my courses', 'skillzversity-lms' ); ?></option>
					<?php foreach ( $courses as $course ) : ?><option value="<?php echo esc_attr( $course->ID ); ?>" <?php selected( $course_id, $course->ID ); ?>><?php echo esc_html( $course->post_title ); ?></option><?php endforeach; ?>
					</select></label>
				<label><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?><br>
					<select name="status">
						<option value="pending" <?php selected( $status, 'pending' ); ?>><?php esc_html_e( 'Pending', 'skillzversity-lms' ); ?></option>
						<option value="approved" <?php selected( $status, 'approved' ); ?>><?php esc_html_e( 'Approved', 'skillzversity-lms' ); ?></option>
						<option value="hidden" <?php selected( $status, 'hidden' ); ?>><?php esc_html_e( 'Hidden', 'skillzversity-lms' ); ?></option>
						<option value="" <?php selected( $status, '' ); ?>><?php esc_html_e( 'All', 'skillzversity-lms' ); ?></option>
					</select></label>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'skillzversity-lms' ); ?></button>
			</form>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Rating', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Review', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Course', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Student', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Date', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Moderate', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( (array) $rows as $row ) : ?>
					<tr>
						<td><?php echo SV_P2B_Core::stars( $row->rating ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> (<?php echo esc_html( $row->rating ); ?>)</td>
						<td><strong><?php echo esc_html( $row->title ); ?></strong><br><?php echo esc_html( wp_trim_words( (string) $row->body, 30 ) ); ?></td>
						<td><?php echo esc_html( get_the_title( $row->course_id ) ); ?></td>
						<td><?php echo esc_html( SV_P2B_Core::avatar_name( $row->user_id ) ); ?></td>
						<td><?php echo esc_html( $row->status ); ?></td>
						<td><?php echo esc_html( $row->created_at ); ?></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:4px;">
								<?php wp_nonce_field( 'sv_p2_review_moderate' ); ?>
								<input type="hidden" name="action" value="sv_p2_review_moderate">
								<input type="hidden" name="review_id" value="<?php echo esc_attr( $row->id ); ?>">
								<input type="hidden" name="course_id" value="<?php echo esc_attr( $course_id ); ?>">
								<input type="hidden" name="status_filter" value="<?php echo esc_attr( $status ); ?>">
								<select name="status">
									<option value="approved" <?php selected( $row->status, 'approved' ); ?>><?php esc_html_e( 'Approved', 'skillzversity-lms' ); ?></option>
									<option value="pending" <?php selected( $row->status, 'pending' ); ?>><?php esc_html_e( 'Pending', 'skillzversity-lms' ); ?></option>
									<option value="hidden" <?php selected( $row->status, 'hidden' ); ?>><?php esc_html_e( 'Hidden', 'skillzversity-lms' ); ?></option>
								</select>
								<button type="submit" class="button button-small"><?php esc_html_e( 'Save', 'skillzversity-lms' ); ?></button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
				<?php if ( empty( $rows ) ) : ?><tr><td colspan="7"><?php esc_html_e( 'No reviews match this filter.', 'skillzversity-lms' ); ?></td></tr><?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function handle_moderate() {
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		check_admin_referer( 'sv_p2_review_moderate' );
		$result = self::moderate( get_current_user_id(), isset( $_POST['review_id'] ) ? absint( $_POST['review_id'] ) : 0, isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '' );
		$args = array(
			'course_id' => isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0,
			'status'    => isset( $_POST['status_filter'] ) ? sanitize_key( wp_unslash( $_POST['status_filter'] ) ) : 'pending',
		);
		if ( is_wp_error( $result ) ) {
			$args['sv_p2_err'] = rawurlencode( $result->get_error_message() );
		} else {
			$args['sv_p2_msg'] = rawurlencode( __( 'Review updated.', 'skillzversity-lms' ) );
		}
		SV_P2B_Core::redirect_admin( 'sv-p2-reviews', $args );
	}
}
