<?php
/**
 * Shortcodes: marketplace, course landing, learning player, dashboards, certificates.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Shortcodes {

	public static function init() {
		add_shortcode( 'sv_courses', array( __CLASS__, 'courses' ) );
		add_shortcode( 'sv_course', array( __CLASS__, 'course' ) );
		add_shortcode( 'sv_enroll_button', array( __CLASS__, 'enroll_button' ) );
		add_shortcode( 'sv_learn', array( __CLASS__, 'learn' ) );
		add_shortcode( 'sv_dashboard', array( __CLASS__, 'dashboard' ) );
		add_shortcode( 'sv_instructor', array( __CLASS__, 'instructor' ) );
		add_shortcode( 'sv_certificate', array( __CLASS__, 'certificate' ) );
		add_shortcode( 'sv_instructors', array( __CLASS__, 'instructors' ) );
		add_action( 'init', array( __CLASS__, 'handle_instructor_create' ) );
		add_action( 'init', array( __CLASS__, 'register_fallback_shortcodes' ), 99 );
	}

	/**
	 * Fallbacks for shortcodes owned by optional plugins (IU-10).
	 * When sv-community-lite / sv-social-auth are inactive, pages
	 * that embed their shortcodes (Settings, Members, Activity)
	 * would otherwise print the literal "[sv_profile_edit]" text.
	 * Registered late on init and only when the real shortcode is
	 * absent, so the owning plugin always wins when active.
	 */
	public static function register_fallback_shortcodes() {
		if ( ! shortcode_exists( 'sv_profile_edit' ) ) {
			add_shortcode( 'sv_profile_edit', array( __CLASS__, 'fallback_profile_edit' ) );
		}
		if ( ! shortcode_exists( 'sv_social_accounts' ) ) {
			add_shortcode( 'sv_social_accounts', array( __CLASS__, 'fallback_social_accounts' ) );
		}
		if ( ! shortcode_exists( 'sv_members' ) ) {
			add_shortcode( 'sv_members', array( __CLASS__, 'fallback_community_unavailable' ) );
		}
		if ( ! shortcode_exists( 'sv_activity' ) ) {
			add_shortcode( 'sv_activity', array( __CLASS__, 'fallback_community_unavailable' ) );
		}
	}

	public static function fallback_profile_edit() {
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( 'Log in to edit your profile.', 'skillzversity-lms' ) . ' <a href="' . esc_url( wp_login_url( get_permalink() ) ) . '">' . esc_html__( 'Log in', 'skillzversity-lms' ) . '</a></p>';
		}
		return '<p>' . esc_html__( 'Profile editing is temporarily unavailable here. You can update your details from your account profile.', 'skillzversity-lms' ) . ' <a href="' . esc_url( admin_url( 'profile.php' ) ) . '">' . esc_html__( 'Open my profile', 'skillzversity-lms' ) . '</a></p>';
	}

	public static function fallback_social_accounts() {
		return '<p>' . esc_html__( 'Connected social accounts are temporarily unavailable.', 'skillzversity-lms' ) . '</p>';
	}

	public static function fallback_community_unavailable() {
		return '<p>' . esc_html__( 'The community area is temporarily unavailable.', 'skillzversity-lms' ) . '</p>';
	}

	private static function enqueue() {
		wp_enqueue_style( 'sv-lms' );
		wp_enqueue_script( 'sv-lms' );
		if ( wp_style_is( 'sv-player-settings', 'registered' ) ) {
			wp_enqueue_style( 'sv-player-settings' );
		}
		if ( wp_script_is( 'sv-player-settings', 'registered' ) ) {
			wp_enqueue_script( 'sv-player-settings' );
		}
	}

	private static function setting( $key, $default = null ) {
		return class_exists( 'SV_Settings' ) ? SV_Settings::get( $key, $default ) : $default;
	}

	private static function setting_bool( $key, $default = false ) {
		return class_exists( 'SV_Settings' ) ? SV_Settings::bool( $key, $default ) : (bool) $default;
	}

	/** Retake button (course_retake setting), shared by player/course/dashboard. */
	public static function retake_button( $course_id, $user_id ) {
		if ( ! self::setting_bool( 'course_retake', false ) || ! $user_id ) {
			return '';
		}
		$enrollment = SV_Enrollment::get_enrollment( $user_id, $course_id );
		if ( ! $enrollment ) {
			return '';
		}
		$finished = 'completed' === $enrollment->status || SV_Progress::is_fully_complete( $user_id, $course_id );
		if ( ! $finished ) {
			return '';
		}
		return '<button type="button" class="sv-btn sv-btn--ghost" data-sv-retake="' . esc_attr( $course_id ) . '">' . esc_html__( 'Retake course', 'skillzversity-lms' ) . '</button><span class="sv-retake-msg" role="status" aria-live="polite"></span>';
	}

	/** "Complete course" button for manual completion (auto_complete off). */
	public static function complete_course_button( $course_id, $user_id ) {
		if ( self::setting_bool( 'auto_complete', true ) || ! $user_id ) {
			return '';
		}
		$enrollment = SV_Enrollment::get_enrollment( $user_id, $course_id );
		if ( ! $enrollment || 'completed' === $enrollment->status ) {
			return '';
		}
		if ( ! SV_Progress::is_fully_complete( $user_id, $course_id ) ) {
			return '';
		}
		return '<button type="button" class="sv-btn sv-btn--primary" data-sv-complete-course="' . esc_attr( $course_id ) . '">' . esc_html__( 'Complete course', 'skillzversity-lms' ) . '</button><span class="sv-complete-course-msg" role="status" aria-live="polite"></span>';
	}

	private static function login_prompt( $redirect = '' ) {
		$url = wp_login_url( $redirect ?: get_permalink() );
		return '<div class="sv-card sv-login-prompt"><p>' . esc_html__( 'Please log in to continue.', 'skillzversity-lms' ) . '</p><a class="sv-btn sv-btn--primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Log in', 'skillzversity-lms' ) . '</a></div>';
	}

	/** Human label for raw level meta (e.g. "all_levels" -> "All levels"). */
	public static function level_label( $level ) {
		$key = strtolower( trim( (string) $level ) );
		$map = array(
			'all_levels'   => __( 'All levels', 'skillzversity-lms' ),
			'all levels'   => __( 'All levels', 'skillzversity-lms' ),
			'beginner'     => __( 'Beginner', 'skillzversity-lms' ),
			'intermediate' => __( 'Intermediate', 'skillzversity-lms' ),
			'advanced'     => __( 'Advanced', 'skillzversity-lms' ),
			'expert'       => __( 'Expert', 'skillzversity-lms' ),
		);
		if ( isset( $map[ $key ] ) ) {
			return $map[ $key ];
		}
		return ucwords( str_replace( array( '_', '-' ), ' ', $key ) );
	}

	/** Category display capped at 2 names + "+N more". */
	public static function category_summary( $terms, $max = 2 ) {
		$terms = array_values( (array) $terms );
		if ( count( $terms ) <= $max ) {
			return implode( ' · ', $terms );
		}
		$shown = array_slice( $terms, 0, $max );
		/* translators: %d: number of additional categories. */
		return implode( ' · ', $shown ) . ' · ' . sprintf( __( '+%d more', 'skillzversity-lms' ), count( $terms ) - $max );
	}

	private static function lines( $text ) {		if ( ! is_string( $text ) || trim( $text ) === '' ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', preg_split( '/\r\n|\r|\n/', $text ) ) ) );
	}

	private static function course_card( $course ) {
		$user_id    = get_current_user_id();
		$enrolled   = $user_id ? SV_Enrollment::is_enrolled( $user_id, $course->ID ) : false;
		$price_type = SV_Enrollment::price_type( $course->ID );
		$thumb      = get_the_post_thumbnail_url( $course, 'medium_large' );
		$terms      = wp_get_post_terms( $course->ID, 'sv_course_category', array( 'fields' => 'names' ) );
		$level      = get_post_meta( $course->ID, '_sv_level', true );
		$short      = get_post_meta( $course->ID, '_sv_short_desc', true ) ?: get_the_excerpt( $course );

		ob_start();
		?>
		<article class="sv-card sv-course-card" data-title="<?php echo esc_attr( strtolower( $course->post_title ) ); ?>" data-categories="<?php echo esc_attr( is_wp_error( $terms ) ? '' : implode( ',', array_map( 'strtolower', $terms ) ) ); ?>">
			<a class="sv-course-card__media" href="<?php echo esc_url( get_permalink( $course ) ); ?>">
				<?php if ( $thumb ) : ?>
					<img src="<?php echo esc_url( $thumb ); ?>" alt="<?php echo esc_attr( $course->post_title ); ?>" loading="eager">
				<?php else : ?>
					<span class="sv-course-card__placeholder" aria-hidden="true">🎓</span>
				<?php endif; ?>
				<span class="sv-badge"><?php echo $price_type === 'free' ? esc_html__( 'Free', 'skillzversity-lms' ) : esc_html( SV_WooCommerce::price_text( $course->ID ) ?: __( 'Paid', 'skillzversity-lms' ) ); ?></span>
			</a>
			<div class="sv-course-card__body">
				<?php if ( ! is_wp_error( $terms ) && $terms ) : ?>
					<p class="sv-course-card__cat"><?php echo esc_html( self::category_summary( $terms ) ); ?></p>
				<?php endif; ?>
				<h3 class="sv-course-card__title"><a href="<?php echo esc_url( get_permalink( $course ) ); ?>"><?php echo esc_html( $course->post_title ); ?></a></h3>
				<p class="sv-course-card__desc"><?php echo esc_html( wp_trim_words( $short, 18 ) ); ?></p>
				<p class="sv-course-card__meta">
					<?php echo esc_html( sprintf( __( '%d lessons', 'skillzversity-lms' ), SV_CPT::course_item_count( $course->ID ) ) ); ?>
					<?php if ( $level ) : ?> · <?php echo esc_html( self::level_label( $level ) ); ?><?php endif; ?>
					· <?php echo esc_html( sprintf( __( '%d students', 'skillzversity-lms' ), SV_Enrollment::student_count( $course->ID ) ) ); ?>
				</p>
				<?php if ( $user_id && SV_Enrollment::is_paused( $user_id, $course->ID ) ) : ?>
					<p style="margin:0 0 8px;font-weight:600;"><?php esc_html_e( 'Session ended — progress saved', 'skillzversity-lms' ); ?></p>
					<div class="sv-progress" role="progressbar" aria-valuenow="<?php echo esc_attr( SV_Progress::course_percent( $user_id, $course->ID ) ); ?>" aria-valuemin="0" aria-valuemax="100"><span style="width:<?php echo esc_attr( SV_Progress::course_percent( $user_id, $course->ID ) ); ?>%"></span></div>
					<a class="sv-btn sv-btn--primary" href="<?php echo esc_url( get_permalink( $course ) ); ?>"><?php esc_html_e( 'Continue — lifetime access', 'skillzversity-lms' ); ?></a>
				<?php elseif ( $enrolled ) : ?>
					<div class="sv-progress" role="progressbar" aria-valuenow="<?php echo esc_attr( SV_Progress::course_percent( $user_id, $course->ID ) ); ?>" aria-valuemin="0" aria-valuemax="100"><span style="width:<?php echo esc_attr( SV_Progress::course_percent( $user_id, $course->ID ) ); ?>%"></span></div>
					<a class="sv-btn sv-btn--primary" href="<?php echo esc_url( SV_LMS::learn_url( $course->ID ) ); ?>"><?php esc_html_e( 'Continue learning', 'skillzversity-lms' ); ?></a>
				<?php else : ?>
					<a class="sv-btn sv-btn--primary" href="<?php echo esc_url( get_permalink( $course ) ); ?>"><?php esc_html_e( 'View course', 'skillzversity-lms' ); ?></a>
				<?php endif; ?>
			</div>
		</article>
		<?php
		return ob_get_clean();
	}

	/** [sv_courses] marketplace grid. */
	public static function courses( $atts ) {
		self::enqueue();
		$atts = shortcode_atts( array( 'per_page' => (int) self::setting( 'courses_per_page', 12 ), 'category' => '' ), $atts, 'sv_courses' );
		$query_args = array(
			'post_type'      => 'sv_course',
			'post_status'    => 'publish',
			'posts_per_page' => (int) $atts['per_page'],
			'orderby'        => 'date',
			'order'          => 'DESC',
		);
		// Course Visibility off: listings show only courses the viewer is
		// enrolled in (admins see everything). Direct course URLs still work.
		if ( ! self::setting_bool( 'course_visibility', true ) && ! current_user_can( 'manage_options' ) ) {
			$visible_ids = class_exists( 'SV_Settings_Enforcement' ) ? SV_Settings_Enforcement::visible_course_ids( get_current_user_id() ) : array( 0 );
			$query_args['post__in'] = $visible_ids ? $visible_ids : array( 0 );
		}
		$courses = get_posts( $query_args );
		$categories = get_terms( array( 'taxonomy' => 'sv_course_category', 'hide_empty' => true ) );

		ob_start();
		?>
		<div class="sv-lms sv-marketplace">
			<?php if ( self::setting_bool( 'enable_course_search', true ) || self::setting_bool( 'enable_course_filter', true ) ) : ?>
			<div class="sv-marketplace__filters">
				<?php if ( self::setting_bool( 'enable_course_search', true ) ) : ?>
				<label class="sv-field">
					<span><?php esc_html_e( 'Search courses', 'skillzversity-lms' ); ?></span>
					<input type="search" data-sv-search placeholder="<?php esc_attr_e( 'Search by title…', 'skillzversity-lms' ); ?>">
				</label>
				<?php endif; ?>
				<?php if ( self::setting_bool( 'enable_course_filter', true ) ) : ?>
				<label class="sv-field">
					<span><?php esc_html_e( 'Category', 'skillzversity-lms' ); ?></span>
					<select data-sv-category>
						<option value=""><?php esc_html_e( 'All categories', 'skillzversity-lms' ); ?></option>
						<?php if ( ! is_wp_error( $categories ) ) : foreach ( $categories as $cat ) : ?>
							<option value="<?php echo esc_attr( strtolower( $cat->name ) ); ?>"><?php echo esc_html( $cat->name ); ?></option>
						<?php endforeach; endif; ?>
					</select>
				</label>
				<?php endif; ?>
			</div>
			<?php endif; ?>
			<div class="sv-grid" data-sv-grid>
				<?php foreach ( $courses as $course ) : ?>
					<?php echo self::course_card( $course ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php endforeach; ?>
			</div>
			<p class="sv-empty" data-sv-empty hidden><?php esc_html_e( 'No courses match your search.', 'skillzversity-lms' ); ?></p>
			<?php if ( empty( $courses ) ) : ?>
				<p class="sv-empty"><?php esc_html_e( 'No courses published yet.', 'skillzversity-lms' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/** [sv_course id=] landing page body. enroll_only=1 renders just the CTA card. */
	public static function course( $atts ) {
		self::enqueue();
		$atts = shortcode_atts( array( 'id' => get_the_ID(), 'enroll_only' => '' ), $atts, 'sv_course' );
		$course_id = (int) $atts['id'];
		$course = get_post( $course_id );
		if ( ! $course || $course->post_type !== 'sv_course' ) {
			return '<p>' . esc_html__( 'Course not found.', 'skillzversity-lms' ) . '</p>';
		}
		if ( ! empty( $atts['enroll_only'] ) ) {
			return self::render_enroll_cta( $course );
		}
		return self::render_course_landing( $course );
	}


	/** Paused-cohort notice: session ended, progress saved, pay once for lifetime access. */
	public static function paused_notice( $course ) {
		$user_id = get_current_user_id();
		$percent = $user_id ? SV_Progress::course_percent( $user_id, $course->ID ) : 0;
		$buy = SV_WooCommerce::buy_url( $course->ID );
		ob_start();
		?>
		<div class="sv-paused-notice" style="border:1px solid #f2a900;background:#fff8e6;border-radius:10px;padding:16px;margin:0 0 14px;">
			<p style="margin:0 0 6px;font-weight:700;"><?php esc_html_e( 'Your free cohort session has ended', 'skillzversity-lms' ); ?></p>
			<p style="margin:0 0 10px;"><?php echo esc_html( sprintf( __( 'Your progress is saved — you completed %d%% of this course. Enrol now to pick up exactly where you left off.', 'skillzversity-lms' ), $percent ) ); ?></p>
			<div class="sv-progress" role="progressbar" aria-valuenow="<?php echo esc_attr( $percent ); ?>" aria-valuemin="0" aria-valuemax="100"><span style="width:<?php echo esc_attr( $percent ); ?>%"></span></div>
			<?php if ( $buy ) : ?>
				<a class="sv-btn sv-btn--primary sv-btn--block" href="<?php echo esc_url( $buy ); ?>"><?php esc_html_e( 'Continue learning — pay once, lifetime access', 'skillzversity-lms' ); ?></a>
			<?php else : ?>
				<a class="sv-btn sv-btn--primary sv-btn--block" href="<?php echo esc_url( get_permalink( $course ) ); ?>"><?php esc_html_e( 'Continue learning — lifetime access', 'skillzversity-lms' ); ?></a>
			<?php endif; ?>
			<p style="margin:8px 0 0;font-size:13px;"><?php esc_html_e( 'One payment. No expiry — the course stays yours for life.', 'skillzversity-lms' ); ?></p>
		</div>
		<?php
		return ob_get_clean();
	}

	/** [sv_enroll_button course_id=] enrolment CTA (price + action). */
	public static function enroll_button( $atts ) {
		self::enqueue();
		$atts = shortcode_atts( array( 'course_id' => get_the_ID() ), $atts, 'sv_enroll_button' );
		$course = get_post( (int) $atts['course_id'] );
		if ( ! $course || $course->post_type !== 'sv_course' ) {
			return '';
		}
		return self::render_enroll_cta( $course );
	}

	/**
	 * Enrolment call-to-action block: enrolled state with progress, free
	 * enrolment (AJAX button + noscript form), or paid buy button.
	 */
	public static function render_enroll_cta( $course ) {
		$user_id    = get_current_user_id();
		$enrolled   = $user_id ? SV_Enrollment::is_enrolled( $user_id, $course->ID ) : false;
		$price_type = SV_Enrollment::price_type( $course->ID );
		ob_start();
		?>
		<div class="sv-enroll-cta">
			<?php if ( $user_id && SV_Enrollment::is_paused( $user_id, $course->ID ) ) : ?>
				<?php echo self::paused_notice( $course ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php elseif ( $enrolled ) : ?>
				<p class="sv-enrolled-note"><?php esc_html_e( 'You are enrolled in this course.', 'skillzversity-lms' ); ?></p>
				<div class="sv-progress" role="progressbar" aria-valuenow="<?php echo esc_attr( SV_Progress::course_percent( $user_id, $course->ID ) ); ?>" aria-valuemin="0" aria-valuemax="100"><span style="width:<?php echo esc_attr( SV_Progress::course_percent( $user_id, $course->ID ) ); ?>%"></span></div>
				<a class="sv-btn sv-btn--primary sv-btn--block" href="<?php echo esc_url( SV_LMS::learn_url( $course->ID ) ); ?>"><?php esc_html_e( 'Go to course', 'skillzversity-lms' ); ?></a>
				<?php echo self::complete_course_button( $course->ID, $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php echo self::retake_button( $course->ID, $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			<?php elseif ( $price_type === 'free' ) : ?>
				<?php if ( $user_id ) : ?>
					<button class="sv-btn sv-btn--primary sv-btn--block" data-sv-enroll="<?php echo esc_attr( $course->ID ); ?>"><?php esc_html_e( 'Enroll now — free', 'skillzversity-lms' ); ?></button>
					<noscript>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'sv_enroll', 'sv_enroll_nonce' ); ?>
							<input type="hidden" name="action" value="sv_enroll">
							<input type="hidden" name="course_id" value="<?php echo esc_attr( $course->ID ); ?>">
							<button type="submit" class="sv-btn sv-btn--primary sv-btn--block"><?php esc_html_e( 'Enroll now — free', 'skillzversity-lms' ); ?></button>
						</form>
					</noscript>
				<?php else : ?>
					<a class="sv-btn sv-btn--primary sv-btn--block" href="<?php echo esc_url( wp_login_url( get_permalink( $course ) ) ); ?>"><?php esc_html_e( 'Log in to enroll', 'skillzversity-lms' ); ?></a>
					<a class="sv-btn sv-btn--ghost sv-btn--block" href="<?php echo esc_url( wp_registration_url() ); ?>"><?php esc_html_e( 'Create free account', 'skillzversity-lms' ); ?></a>
				<?php endif; ?>
			<?php else : ?>
				<?php $buy = SV_WooCommerce::buy_url( $course->ID ); ?>
				<?php if ( $buy ) : ?>
					<a class="sv-btn sv-btn--primary sv-btn--block" href="<?php echo esc_url( $buy ); ?>"><?php echo ( self::setting_bool( 'paywall', false ) && ! $user_id ) ? esc_html__( 'Log in to buy', 'skillzversity-lms' ) : esc_html__( 'Buy this course', 'skillzversity-lms' ); ?></a>
				<?php else : ?>
					<p><?php esc_html_e( 'Enrollment opens soon. Please contact us.', 'skillzversity-lms' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
			<p class="sv-enroll-msg" role="status" aria-live="polite"></p>
		</div>
		<?php
		return ob_get_clean();
	}

	public static function render_course_landing( $course ) {
		self::enqueue();
		$user_id    = get_current_user_id();
		$enrolled   = $user_id ? SV_Enrollment::is_enrolled( $user_id, $course->ID ) : false;
		$price_type = SV_Enrollment::price_type( $course->ID );
		$thumb      = get_the_post_thumbnail_url( $course, 'large' );
		$what       = self::lines( get_post_meta( $course->ID, '_sv_what_you_learn', true ) );
		$reqs       = self::lines( get_post_meta( $course->ID, '_sv_requirements', true ) );
		$curriculum = SV_CPT::get_curriculum( $course->ID );
		$instructor = get_userdata( SV_CPT::instructor_id( $course->ID ) );

		ob_start();
		?>
		<div class="sv-lms sv-course-landing">
			<header class="sv-course-landing__hero">
				<div>
					<h1><?php echo esc_html( $course->post_title ); ?></h1>
					<?php $short = get_post_meta( $course->ID, '_sv_short_desc', true ); ?>
					<?php if ( $short ) : ?><p class="sv-course-landing__short"><?php echo esc_html( $short ); ?></p><?php endif; ?>
					<p class="sv-course-landing__meta">
						<?php echo esc_html( sprintf( __( '%d lessons', 'skillzversity-lms' ), SV_CPT::course_item_count( $course->ID ) ) ); ?>
						· <?php echo esc_html( sprintf( __( '%d students', 'skillzversity-lms' ), SV_Enrollment::student_count( $course->ID ) ) ); ?>
						<?php $level = get_post_meta( $course->ID, '_sv_level', true ); if ( $level ) : ?> · <?php echo esc_html( self::level_label( $level ) ); ?><?php endif; ?>
						<?php if ( $instructor && self::setting_bool( 'show_instructor_info', true ) ) : ?> · <?php echo esc_html( sprintf( __( 'Instructor: %s', 'skillzversity-lms' ), $instructor->display_name ) ); ?><?php endif; ?>
					</p>
				</div>
				<?php if ( $thumb && self::setting_bool( 'show_thumbnail', true ) ) : ?><img class="sv-course-landing__img" src="<?php echo esc_url( $thumb ); ?>" alt="<?php echo esc_attr( $course->post_title ); ?>"><?php endif; ?>
			</header>

			<aside class="sv-card sv-course-landing__cta">
				<?php if ( $user_id && SV_Enrollment::is_paused( $user_id, $course->ID ) ) : ?>
					<?php echo self::paused_notice( $course ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php elseif ( $enrolled ) : ?>
					<p><?php esc_html_e( 'You are enrolled in this course.', 'skillzversity-lms' ); ?></p>
					<div class="sv-progress" role="progressbar" aria-valuenow="<?php echo esc_attr( SV_Progress::course_percent( $user_id, $course->ID ) ); ?>" aria-valuemin="0" aria-valuemax="100"><span style="width:<?php echo esc_attr( SV_Progress::course_percent( $user_id, $course->ID ) ); ?>%"></span></div>
					<a class="sv-btn sv-btn--primary sv-btn--block" href="<?php echo esc_url( SV_LMS::learn_url( $course->ID ) ); ?>"><?php esc_html_e( 'Go to course', 'skillzversity-lms' ); ?></a>
					<?php echo self::complete_course_button( $course->ID, $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php echo self::retake_button( $course->ID, $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php elseif ( $price_type === 'free' ) : ?>
					<p class="sv-price"><?php esc_html_e( 'Free', 'skillzversity-lms' ); ?></p>
					<?php if ( $user_id ) : ?>
						<button class="sv-btn sv-btn--primary sv-btn--block" data-sv-enroll="<?php echo esc_attr( $course->ID ); ?>"><?php esc_html_e( 'Enroll now', 'skillzversity-lms' ); ?></button>
						<noscript>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<?php wp_nonce_field( 'sv_enroll', 'sv_enroll_nonce' ); ?>
								<input type="hidden" name="action" value="sv_enroll">
								<input type="hidden" name="course_id" value="<?php echo esc_attr( $course->ID ); ?>">
								<button type="submit" class="sv-btn sv-btn--primary sv-btn--block"><?php esc_html_e( 'Enroll now', 'skillzversity-lms' ); ?></button>
							</form>
						</noscript>
					<?php else : ?>
						<a class="sv-btn sv-btn--primary sv-btn--block" href="<?php echo esc_url( wp_login_url( get_permalink( $course ) ) ); ?>"><?php esc_html_e( 'Log in to enroll', 'skillzversity-lms' ); ?></a>
					<?php endif; ?>
				<?php else : ?>
					<p class="sv-price"><?php echo wp_kses_post( SV_WooCommerce::price_html( $course->ID ) ); ?></p>
					<?php $buy = SV_WooCommerce::buy_url( $course->ID ); ?>
					<?php if ( $buy ) : ?>
						<a class="sv-btn sv-btn--primary sv-btn--block" href="<?php echo esc_url( $buy ); ?>"><?php esc_html_e( 'Buy this course', 'skillzversity-lms' ); ?></a>
					<?php else : ?>
						<p><?php esc_html_e( 'Enrollment opens soon. Please contact us.', 'skillzversity-lms' ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
				<p class="sv-enroll-msg" role="status" aria-live="polite"></p>
			</aside>

			<?php if ( $what && self::setting_bool( 'content_summary', true ) ) : ?>
				<section class="sv-card"><h2><?php esc_html_e( "What you'll learn", 'skillzversity-lms' ); ?></h2><ul class="sv-checklist"><?php foreach ( $what as $line ) : ?><li><?php echo esc_html( $line ); ?></li><?php endforeach; ?></ul></section>
			<?php endif; ?>

			<section class="sv-card sv-course-landing__content"><?php echo apply_filters( 'the_content', $course->post_content ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></section>

			<?php if ( $reqs ) : ?>
				<section class="sv-card"><h2><?php esc_html_e( 'Requirements', 'skillzversity-lms' ); ?></h2><ul><?php foreach ( $reqs as $line ) : ?><li><?php echo esc_html( $line ); ?></li><?php endforeach; ?></ul></section>
			<?php endif; ?>

			<section class="sv-card">
				<h2><?php esc_html_e( 'Course curriculum', 'skillzversity-lms' ); ?></h2>
				<?php foreach ( $curriculum as $topic ) : ?>
					<div class="sv-topic">
						<h3><?php echo esc_html( $topic['title'] ); ?></h3>
						<ul>
							<?php foreach ( $topic['items'] as $item ) : ?>
								<li>
									<span><?php echo $item['type'] === 'quiz' ? '📝' : '▶'; ?> <?php echo esc_html( get_the_title( $item['id'] ) ); ?></span>
									<?php $dur = (int) get_post_meta( $item['id'], '_sv_duration', true ); if ( $dur ) : ?><span class="sv-muted"><?php echo esc_html( $dur ); ?> min</span><?php endif; ?>
								</li>
							<?php endforeach; ?>
						</ul>
					</div>
				<?php endforeach; ?>
				<?php if ( empty( $curriculum ) ) : ?><p><?php esc_html_e( 'Curriculum coming soon.', 'skillzversity-lms' ); ?></p><?php endif; ?>
			</section>
		</div>
		<?php
		return ob_get_clean();
	}

	/** [sv_learn course=] learning player. Also used by templates/learn.php. */
	public static function learn( $atts = array() ) {
		self::enqueue();
		$atts = shortcode_atts( array( 'course' => 0, 'item' => 0 ), $atts, 'sv_learn' );
		$course_id = (int) $atts['course'];
		if ( ! $course_id && get_query_var( 'sv_course_slug' ) ) {
			$found = get_page_by_path( sanitize_title( get_query_var( 'sv_course_slug' ) ), OBJECT, 'sv_course' );
			$course_id = $found ? $found->ID : 0;
		}
		return self::render_learn( $course_id, (int) $atts['item'] );
	}

	public static function render_learn( $course_id, $item_id = 0 ) {
		self::enqueue();
		$course = get_post( $course_id );
		if ( ! $course || $course->post_type !== 'sv_course' ) {
			return '<p>' . esc_html__( 'Course not found.', 'skillzversity-lms' ) . '</p>';
		}
		if ( ! is_user_logged_in() ) {
			return self::login_prompt( SV_LMS::learn_url( $course_id ) );
		}
		$user_id = get_current_user_id();
		$enrolled = SV_Enrollment::is_enrolled( $user_id, $course_id );
		$content_access = self::setting_bool( 'course_content_access', false );
		if ( ! $enrolled && ! $content_access ) {
			$price_type = SV_Enrollment::price_type( $course_id );
			ob_start();
			?>
			<div class="sv-card">
				<h2><?php echo esc_html( $course->post_title ); ?></h2>
				<?php if ( SV_Enrollment::is_paused( $user_id, $course_id ) ) : ?>
					<?php echo self::paused_notice( $course ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php else : ?>
				<p><?php esc_html_e( 'Enroll in this course to access the lessons.', 'skillzversity-lms' ); ?></p>
				<?php if ( $price_type === 'free' ) : ?>
					<button class="sv-btn sv-btn--primary" data-sv-enroll="<?php echo esc_attr( $course_id ); ?>"><?php esc_html_e( 'Enroll now', 'skillzversity-lms' ); ?></button>
				<?php else : ?>
					<a class="sv-btn sv-btn--primary" href="<?php echo esc_url( SV_WooCommerce::buy_url( $course_id ) ); ?>"><?php esc_html_e( 'Buy this course', 'skillzversity-lms' ); ?></a>
				<?php endif; ?>
				<?php endif; ?>
				<p class="sv-enroll-msg" role="status" aria-live="polite"></p>
				<p><a href="<?php echo esc_url( get_permalink( $course ) ); ?>"><?php esc_html_e( 'View course details', 'skillzversity-lms' ); ?></a></p>
			</div>
			<?php
			return ob_get_clean();
		}

		$curriculum = SV_CPT::get_curriculum( $course_id );
		$item_ids   = SV_CPT::course_item_ids( $course_id );
		$requested_item = $item_id;
		if ( ! $item_id && isset( $_GET['item'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$requested_item = absint( $_GET['item'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$item_id = $requested_item;
		}
		$locked_notice = false;
		if ( $item_id && in_array( $item_id, $item_ids, true ) && SV_Progress::is_item_locked( $user_id, $course_id, $item_id ) ) {
			// Shortcode context cannot redirect (headers sent); the /learn/
			// route redirects in SV_LMS::virtual_pages. Render the first
			// incomplete item with a notice instead.
			$locked_notice = true;
			$item_id = SV_Progress::first_incomplete_item( $user_id, $course_id );
		}
		if ( ! $item_id || ! in_array( $item_id, $item_ids, true ) ) {
			// Resume at first incomplete item, else first item.
			$item_id = SV_Progress::first_incomplete_item( $user_id, $course_id );
			if ( ! $item_id && $item_ids ) {
				$item_id = $item_ids[0];
			}
		}

		$percent   = SV_Progress::course_percent( $user_id, $course_id );
		$completed = SV_Progress::completed_item_ids( $user_id, $course_id );
		$current   = $item_id ? get_post( $item_id ) : null;
		$index     = $item_id ? array_search( $item_id, $item_ids, true ) : false;
		$prev_id   = ( $index !== false && $index > 0 ) ? $item_ids[ $index - 1 ] : 0;
		$next_id   = ( $index !== false && $index < count( $item_ids ) - 1 ) ? $item_ids[ $index + 1 ] : 0;
		$next_locked = $next_id && SV_Progress::is_item_locked( $user_id, $course_id, $next_id );
		$ai_on     = SV_AI::is_available();
		$spotlight = self::setting_bool( 'spotlight_mode', false );
		$price_type = SV_Enrollment::price_type( $course_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only notice flag set by the strict redirect.
		if ( isset( $_GET['sv_notice'] ) && 'locked' === sanitize_key( wp_unslash( $_GET['sv_notice'] ) ) ) {
			$locked_notice = true;
		}
		$video_gate = $current && 'sv_lesson' === $current->post_type && SV_Progress::video_gate_applies( $current->ID ) && ! SV_CPT::is_course_instructor( $user_id, $course_id );
		$video_pct = $current ? SV_Progress::video_percent( $user_id, $current->ID ) : 0;
		$video_required = SV_Progress::video_required_percent();

		ob_start();
		?>
		<div class="sv-lms sv-learn<?php echo $spotlight ? ' sv-spotlight' : ''; ?>" data-sv-course="<?php echo esc_attr( $course_id ); ?>" data-sv-current-item="<?php echo esc_attr( $item_id ); ?>" data-sv-video-gate="<?php echo $video_gate ? '1' : '0'; ?>" data-sv-video-pct="<?php echo esc_attr( $video_pct ); ?>" data-sv-video-required="<?php echo esc_attr( $video_required ); ?>">
			<div class="sv-learn__head">
				<h1><?php echo esc_html( $course->post_title ); ?></h1>
				<?php if ( $spotlight ) : ?>
					<a class="sv-spotlight-close" href="<?php echo esc_url( get_permalink( $course ) ); ?>" aria-label="<?php esc_attr_e( 'Close player and return to the course page', 'skillzversity-lms' ); ?>">✕ <span><?php esc_html_e( 'Back to course', 'skillzversity-lms' ); ?></span></a>
				<?php endif; ?>
				<div class="sv-progress-wrap">
					<div class="sv-progress" role="progressbar" aria-valuenow="<?php echo esc_attr( $percent ); ?>" aria-valuemin="0" aria-valuemax="100"><span data-sv-progress-bar style="width:<?php echo esc_attr( $percent ); ?>%"></span></div>
					<span data-sv-progress-text><?php echo esc_html( sprintf( __( '%d%% complete', 'skillzversity-lms' ), $percent ) ); ?></span>
				</div>
				<?php echo self::complete_course_button( $course_id, $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
				<?php echo self::retake_button( $course_id, $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</div>
			<?php if ( $locked_notice ) : ?>
				<div class="sv-notice sv-notice--locked" role="status"><?php esc_html_e( 'That lesson is locked — complete the lessons before it first. We opened your next lesson for you.', 'skillzversity-lms' ); ?></div>
			<?php endif; ?>
			<?php if ( ! $enrolled && $content_access ) : ?>
				<div class="sv-notice sv-notice--preview" role="status">
					<?php if ( 'free' === $price_type ) : ?>
						<?php esc_html_e( 'You are previewing this course. Enrol free to save your progress and earn a certificate.', 'skillzversity-lms' ); ?>
						<button class="sv-btn sv-btn--primary sv-btn--sm" data-sv-enroll="<?php echo esc_attr( $course_id ); ?>"><?php esc_html_e( 'Enroll now — free', 'skillzversity-lms' ); ?></button>
					<?php else : ?>
						<?php esc_html_e( 'You are previewing this course. Enrol to save your progress, take quizzes and earn a certificate.', 'skillzversity-lms' ); ?>
						<a class="sv-btn sv-btn--primary sv-btn--sm" href="<?php echo esc_url( SV_WooCommerce::buy_url( $course_id ) ); ?>"><?php esc_html_e( 'Buy this course', 'skillzversity-lms' ); ?></a>
					<?php endif; ?>
					<span class="sv-enroll-msg" role="status" aria-live="polite"></span>
				</div>
			<?php endif; ?>
			<div class="sv-learn__layout">
				<aside class="sv-learn__sidebar">
					<?php foreach ( $curriculum as $topic ) : ?>
						<div class="sv-topic">
							<h3><?php echo esc_html( $topic['title'] ); ?></h3>
							<ul class="sv-lesson-list">
								<?php foreach ( $topic['items'] as $item ) : ?>
									<?php $item_locked = SV_Progress::is_item_locked( $user_id, $course_id, $item['id'] ); ?>
									<li class="<?php echo $item['id'] === $item_id ? 'is-current' : ''; ?> <?php echo in_array( $item['id'], $completed, true ) ? 'is-done' : ''; ?> <?php echo $item_locked ? 'is-locked' : ''; ?>">
										<?php if ( $item_locked ) : ?>
											<span class="sv-lesson-locked" aria-disabled="true" title="<?php esc_attr_e( 'Complete the previous lessons to unlock', 'skillzversity-lms' ); ?>">
												<span aria-hidden="true">🔒</span>
												<?php echo esc_html( get_the_title( $item['id'] ) ); ?>
											</span>
										<?php else : ?>
											<a href="<?php echo esc_url( add_query_arg( 'item', $item['id'], SV_LMS::learn_url( $course_id ) ) ); ?>">
												<span aria-hidden="true"><?php echo in_array( $item['id'], $completed, true ) ? '✓' : ( $item['type'] === 'quiz' ? '📝' : '▶' ); ?></span>
												<?php echo esc_html( get_the_title( $item['id'] ) ); ?>
											</a>
										<?php endif; ?>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endforeach; ?>
				</aside>

				<main class="sv-learn__main">
					<?php if ( $current && $current->post_type === 'sv_lesson' ) : ?>
						<article class="sv-lesson">
							<h2><?php echo esc_html( $current->post_title ); ?></h2>
							<?php echo self::render_video( $current->ID ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<div class="sv-lesson__content"><?php echo apply_filters( 'the_content', $current->post_content ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
							<?php echo self::render_attachment( $current->ID ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>

							<div class="sv-lesson__ai">
								<button class="sv-btn sv-btn--ghost" data-sv-ai="summary" data-lesson="<?php echo esc_attr( $current->ID ); ?>" <?php disabled( ! $ai_on ); ?>><?php esc_html_e( 'Summarize lesson', 'skillzversity-lms' ); ?></button>
								<button class="sv-btn sv-btn--ghost" data-sv-ai="explain" data-lesson="<?php echo esc_attr( $current->ID ); ?>" <?php disabled( ! $ai_on ); ?>><?php esc_html_e( 'Explain simply', 'skillzversity-lms' ); ?></button>
								<div class="sv-ai-output" data-sv-ai-output role="status" aria-live="polite"></div>
							</div>

							<div class="sv-learn__actions">
								<?php if ( in_array( $current->ID, $completed, true ) ) : ?>
									<span class="sv-done-badge">✓ <?php esc_html_e( 'Completed', 'skillzversity-lms' ); ?></span>
								<?php else : ?>
									<button class="sv-btn sv-btn--primary" data-sv-complete="<?php echo esc_attr( $current->ID ); ?>"><?php esc_html_e( 'Mark complete', 'skillzversity-lms' ); ?></button>
								<?php endif; ?>
								<?php if ( $prev_id ) : ?><a class="sv-btn sv-btn--ghost" href="<?php echo esc_url( add_query_arg( 'item', $prev_id, SV_LMS::learn_url( $course_id ) ) ); ?>"><?php esc_html_e( '← Previous', 'skillzversity-lms' ); ?></a><?php endif; ?>
								<?php if ( $next_id && ! $next_locked ) : ?><a class="sv-btn sv-btn--ghost" href="<?php echo esc_url( add_query_arg( 'item', $next_id, SV_LMS::learn_url( $course_id ) ) ); ?>"><?php esc_html_e( 'Next →', 'skillzversity-lms' ); ?></a><?php endif; ?>
								<?php if ( $next_id && $next_locked ) : ?><span class="sv-btn sv-btn--ghost sv-btn--locked" aria-disabled="true">🔒 <?php esc_html_e( 'Next (locked)', 'skillzversity-lms' ); ?></span><?php endif; ?>
							</div>
							<?php if ( $video_gate && ! in_array( $current->ID, $completed, true ) ) : ?>
								<p class="sv-video-hint" data-sv-video-hint><?php echo esc_html( sprintf( __( 'Watch at least %1$d%% of this video to mark it complete (you are at %2$d%%).', 'skillzversity-lms' ), $video_required, (int) floor( $video_pct ) ) ); ?></p>
							<?php endif; ?>
							<div class="sv-complete-msg" role="status" aria-live="polite"></div>

							<section class="sv-tutor" aria-label="<?php esc_attr_e( 'AI help', 'skillzversity-lms' ); ?>">
								<h3><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l1.9 4.6L18.5 9l-4.6 1.9L12 15.5l-1.9-4.6L5.5 9l4.6-1.4z"/><path d="M19 15l.8 2 2 .8-2 .8-.8 2-.8-2-2-.8 2-.8z"/></svg> <?php esc_html_e( 'Get AI help with this lesson', 'skillzversity-lms' ); ?></h3>
								<p class="sv-tutor__sub"><?php esc_html_e( 'Stuck? Ask a question and get a plain-language explanation.', 'skillzversity-lms' ); ?></p>
								<?php if ( $ai_on ) : ?>
									<div class="sv-tutor__log" data-sv-tutor-log></div>
									<div class="sv-tutor__form">
										<input type="text" data-sv-tutor-input data-lesson="<?php echo esc_attr( $current->ID ); ?>" placeholder="<?php esc_attr_e( 'Ask a question about this lesson…', 'skillzversity-lms' ); ?>">
										<button class="sv-btn sv-btn--primary" data-sv-tutor-send><?php esc_html_e( 'Ask', 'skillzversity-lms' ); ?></button>
									</div>
								<?php else : ?>
									<p class="sv-muted"><?php esc_html_e( 'AI is unavailable right now.', 'skillzversity-lms' ); ?></p>
								<?php endif; ?>
							</section>
							<?php echo self::render_lesson_comments( $current->ID ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</article>
					<?php elseif ( $current && $current->post_type === 'sv_quiz' ) : ?>
						<?php echo SV_Quiz::render_form( $current->ID, $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						<div class="sv-learn__actions">
							<?php if ( $prev_id ) : ?><a class="sv-btn sv-btn--ghost" href="<?php echo esc_url( add_query_arg( 'item', $prev_id, SV_LMS::learn_url( $course_id ) ) ); ?>"><?php esc_html_e( '← Previous', 'skillzversity-lms' ); ?></a><?php endif; ?>
							<?php if ( $next_id && ! $next_locked ) : ?><a class="sv-btn sv-btn--ghost" href="<?php echo esc_url( add_query_arg( 'item', $next_id, SV_LMS::learn_url( $course_id ) ) ); ?>"><?php esc_html_e( 'Next →', 'skillzversity-lms' ); ?></a><?php endif; ?>
							<?php if ( $next_id && $next_locked ) : ?><span class="sv-btn sv-btn--ghost sv-btn--locked" aria-disabled="true">🔒 <?php esc_html_e( 'Next (locked)', 'skillzversity-lms' ); ?></span><?php endif; ?>
						</div>
					<?php else : ?>
						<p><?php esc_html_e( 'This course has no lessons yet.', 'skillzversity-lms' ); ?></p>
					<?php endif; ?>
				</main>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/** Detect a lesson's video source type for the Preferred Video Source setting. */
	public static function video_source_type( $lesson_id ) {
		$url  = (string) get_post_meta( $lesson_id, '_sv_video_url', true );
		$type = (string) get_post_meta( $lesson_id, '_sv_lesson_type', true );
		if ( 'shortcode' === $type ) {
			return 'shortcode';
		}
		if ( preg_match( '~(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{6,})~', $url ) ) {
			return 'youtube';
		}
		if ( preg_match( '~vimeo\.com/(\d+)~', $url ) ) {
			return 'vimeo';
		}
		if ( preg_match( '~\.(mp4|webm|ogg)(\?.*)?$~i', $url ) ) {
			return 'html5';
		}
		if ( 'embed' === $type ) {
			return 'embed';
		}
		return 'external';
	}

	private static function watermark_html() {
		if ( ! self::setting_bool( 'watermark_videos', false ) || ! is_user_logged_in() ) {
			return '';
		}
		$user = wp_get_current_user();
		$email = $user ? $user->user_email : '';
		if ( '' === $email ) {
			return '';
		}
		$label = esc_html( $email );
		return '<span class="sv-video-watermark" aria-hidden="true"><span>' . $label . '</span><span>' . $label . '</span><span>' . $label . '</span></span>';
	}

	private static function render_video( $lesson_id ) {
		$url  = (string) get_post_meta( $lesson_id, '_sv_video_url', true );
		$type = (string) get_post_meta( $lesson_id, '_sv_lesson_type', true );
		if ( ! $url || $type === 'text' ) {
			return '';
		}
		$source  = self::video_source_type( $lesson_id );
		$allowed = (array) self::setting( 'video_sources', array( 'html5', 'external', 'youtube', 'vimeo', 'embed', 'shortcode' ) );
		$watermark = self::watermark_html();
		$unavailable = static function () use ( $url, $allowed ) {
			$html = '<div class="sv-video"><span class="sv-video-note">' . esc_html__( 'This video source is not available in the player.', 'skillzversity-lms' );
			if ( in_array( 'external', $allowed, true ) && $url ) {
				$html .= ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open the video', 'skillzversity-lms' ) . '</a>';
			}
			return $html . '</span></div>';
		};

		// YouTube
		if ( 'youtube' === $source ) {
			preg_match( '~(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{6,})~', $url, $m );
			$video_id = $m[1] ?? '';
			if ( ! self::setting_bool( 'player_youtube', true ) ) {
				return '<div class="sv-video"><span class="sv-video-note"><a class="sv-btn sv-btn--primary" href="' . esc_url( 'https://www.youtube.com/watch?v=' . $video_id ) . '" target="_blank" rel="noopener noreferrer">▶ ' . esc_html__( 'Watch on YouTube', 'skillzversity-lms' ) . '</a></span></div>';
			}
			if ( ! in_array( 'youtube', $allowed, true ) ) {
				return $unavailable();
			}
			$api = self::setting_bool( 'video_completion_control', false ) ? '?enablejsapi=1&rel=0' : '?rel=0';
			return '<div class="sv-video"><iframe data-sv-youtube="' . esc_attr( $video_id ) . '" src="https://www.youtube-nocookie.com/embed/' . esc_attr( $video_id ) . $api . '" title="' . esc_attr__( 'Lesson video', 'skillzversity-lms' ) . '" loading="lazy" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe>' . $watermark . '</div>';
		}
		// Vimeo
		if ( 'vimeo' === $source ) {
			preg_match( '~vimeo\.com/(\d+)~', $url, $m );
			$video_id = $m[1] ?? '';
			if ( ! self::setting_bool( 'player_vimeo', true ) ) {
				return '<div class="sv-video"><span class="sv-video-note"><a class="sv-btn sv-btn--primary" href="' . esc_url( 'https://vimeo.com/' . $video_id ) . '" target="_blank" rel="noopener noreferrer">▶ ' . esc_html__( 'Watch on Vimeo', 'skillzversity-lms' ) . '</a></span></div>';
			}
			if ( ! in_array( 'vimeo', $allowed, true ) ) {
				return $unavailable();
			}
			return '<div class="sv-video"><iframe data-sv-vimeo="' . esc_attr( $video_id ) . '" src="https://player.vimeo.com/video/' . esc_attr( $video_id ) . '" title="' . esc_attr__( 'Lesson video', 'skillzversity-lms' ) . '" loading="lazy" allowfullscreen></iframe>' . $watermark . '</div>';
		}
		// Shortcode source (lesson type = shortcode; URL field holds the shortcode).
		if ( 'shortcode' === $source ) {
			if ( ! in_array( 'shortcode', $allowed, true ) ) {
				return $unavailable();
			}
			return '<div class="sv-video"><span class="sv-video-embed">' . do_shortcode( $url ) . '</span>' . $watermark . '</div>';
		}
		// Direct mp4/webm
		if ( 'html5' === $source ) {
			if ( ! in_array( 'html5', $allowed, true ) ) {
				return $unavailable();
			}
			return '<div class="sv-video"><video data-sv-html5-video controls preload="metadata" src="' . esc_url( $url ) . '"></video>' . $watermark . '</div>';
		}
		// Embedded / external iframe
		if ( ! in_array( $source, $allowed, true ) ) {
			return $unavailable();
		}
		return '<div class="sv-video"><iframe src="' . esc_url( $url ) . '" title="' . esc_attr__( 'Lesson video', 'skillzversity-lms' ) . '" loading="lazy" allowfullscreen></iframe>' . $watermark . '</div>';
	}

	/** Lesson attachment download/view link (attachment_open_mode setting). */
	private static function render_attachment( $lesson_id ) {
		$url = (string) get_post_meta( $lesson_id, '_sv_attachment_url', true );
		if ( '' === $url ) {
			return '';
		}
		$label = (string) get_post_meta( $lesson_id, '_sv_attachment_label', true );
		if ( '' === $label ) {
			$label = __( 'Lesson attachment', 'skillzversity-lms' );
		}
		$mode = (string) self::setting( 'attachment_open_mode', 'download' );
		$attrs = 'view' === $mode ? ' target="_blank" rel="noopener noreferrer"' : ' download';
		$verb = 'view' === $mode ? __( 'View', 'skillzversity-lms' ) : __( 'Download', 'skillzversity-lms' );
		return '<div class="sv-lesson-attachment"><a class="sv-btn sv-btn--ghost" href="' . esc_url( $url ) . '"' . $attrs . '>⬇ ' . esc_html( $verb . ': ' . $label ) . '</a></div>';
	}

	/** Lesson discussion (lesson_comments setting): WP comments on the lesson post. */
	private static function render_lesson_comments( $lesson_id ) {
		if ( ! self::setting_bool( 'lesson_comments', false ) ) {
			return '';
		}
		ob_start();
		?>
		<section class="sv-lesson-comments" aria-label="<?php esc_attr_e( 'Lesson discussion', 'skillzversity-lms' ); ?>">
			<h3><?php esc_html_e( 'Discussion', 'skillzversity-lms' ); ?></h3>
			<?php
			$comments = get_comments( array( 'post_id' => $lesson_id, 'status' => 'approve', 'order' => 'ASC' ) );
			if ( $comments ) {
				echo '<ol class="sv-comment-list">';
				wp_list_comments( array( 'style' => 'ol', 'short_ping' => true, 'avatar_size' => 40 ), $comments );
				echo '</ol>';
			} else {
				echo '<p class="sv-muted">' . esc_html__( 'No comments yet — start the discussion.', 'skillzversity-lms' ) . '</p>';
			}
			comment_form( array( 'title_reply' => __( 'Leave a comment', 'skillzversity-lms' ) ), $lesson_id );
			?>
		</section>
		<?php
		return ob_get_clean();
	}

	/** [sv_dashboard] student dashboard. show_header="0" suppresses the plugin greeting when the theme hero provides it. */
	public static function dashboard( $atts ) {
		self::enqueue();
		if ( ! is_user_logged_in() ) {
			return self::login_prompt();
		}
		$atts        = shortcode_atts( array( 'show_header' => '1' ), $atts, 'sv_dashboard' );
		$show_header = '0' !== (string) $atts['show_header'];
		$user_id     = get_current_user_id();
		$user        = wp_get_current_user();
		$enrollments = SV_Enrollment::my_courses( $user_id );
		$certs       = SV_Certificates::list_for_user( $user_id );
		$recommended = SV_AI::recommend( $user_id, 3 );

		$stat_enrolled   = 0;
		$stat_progress   = 0;
		$stat_completed  = 0;
		foreach ( (array) $enrollments as $row ) {
			if ( ! get_post( $row->course_id ) ) {
				continue;
			}
			$stat_enrolled++;
			$percent = (int) SV_Progress::course_percent( $user_id, $row->course_id );
			if ( 'completed' === $row->status || $percent >= 100 ) {
				$stat_completed++;
			} elseif ( $percent > 0 ) {
				$stat_progress++;
			}
		}
		$stat_certs   = is_array( $certs ) ? count( $certs ) : 0;
		// My Courses pagination (pagination_per_page setting).
		$per_page = max( 1, (int) self::setting( 'pagination_per_page', 12 ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pager param.
		$sv_page = isset( $_GET['sv_page'] ) ? max( 1, absint( $_GET['sv_page'] ) ) : 1;
		$total_pages = max( 1, (int) ceil( count( (array) $enrollments ) / $per_page ) );
		$sv_page = min( $sv_page, $total_pages );
		$paged_enrollments = array_slice( (array) $enrollments, ( $sv_page - 1 ) * $per_page, $per_page );
		$courses_url  = get_post_type_archive_link( 'sv_course' ) ? get_post_type_archive_link( 'sv_course' ) : home_url( '/courses/' );

		ob_start();
		?>
		<div class="sv-lms sv-dashboard">
			<?php if ( $show_header ) : ?>
			<div class="sv-dashboard__head">
				<h2><?php echo esc_html( sprintf( __( 'Welcome back, %s', 'skillzversity-lms' ), $user->display_name ) ); ?></h2>
				<span class="sv-dashboard__actions">
					<a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( home_url( '/settings/' ) ); ?>"><?php esc_html_e( 'Settings', 'skillzversity-lms' ); ?></a>
					<a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( wp_logout_url( home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Log out', 'skillzversity-lms' ); ?></a>
				</span>
			</div>
			<?php endif; ?>

			<div class="sv-stats" role="list" aria-label="<?php esc_attr_e( 'Your learning summary', 'skillzversity-lms' ); ?>">
				<div class="sv-stat" role="listitem">
					<span class="sv-stat__num"><?php echo esc_html( number_format_i18n( $stat_enrolled ) ); ?></span>
					<span class="sv-stat__label"><?php esc_html_e( 'Enrolled', 'skillzversity-lms' ); ?></span>
				</div>
				<div class="sv-stat" role="listitem">
					<span class="sv-stat__num"><?php echo esc_html( number_format_i18n( $stat_progress ) ); ?></span>
					<span class="sv-stat__label"><?php esc_html_e( 'In progress', 'skillzversity-lms' ); ?></span>
				</div>
				<div class="sv-stat" role="listitem">
					<span class="sv-stat__num"><?php echo esc_html( number_format_i18n( $stat_completed ) ); ?></span>
					<span class="sv-stat__label"><?php esc_html_e( 'Completed', 'skillzversity-lms' ); ?></span>
				</div>
				<div class="sv-stat" role="listitem">
					<span class="sv-stat__num"><?php echo esc_html( number_format_i18n( $stat_certs ) ); ?></span>
					<span class="sv-stat__label"><?php esc_html_e( 'Certificates', 'skillzversity-lms' ); ?></span>
				</div>
			</div>

			<h2 class="sv-dashboard__title" id="my-courses"><?php esc_html_e( 'My courses', 'skillzversity-lms' ); ?></h2>
			<?php if ( empty( $enrollments ) ) : ?>
				<div class="sv-empty-card">
					<h3><?php esc_html_e( 'You are not enrolled in any courses yet.', 'skillzversity-lms' ); ?></h3>
					<p><?php esc_html_e( 'Your next skill is one course away. Browse the catalogue and start learning today.', 'skillzversity-lms' ); ?></p>
					<a class="sv-btn sv-btn--accent" href="<?php echo esc_url( $courses_url ); ?>"><?php esc_html_e( 'Browse courses', 'skillzversity-lms' ); ?></a>
				</div>
			<?php else : ?>
				<div class="sv-grid">
					<?php foreach ( $paged_enrollments as $row ) : $course = get_post( $row->course_id ); if ( ! $course ) { continue; } ?>
						<div class="sv-dashboard-course">
							<?php echo self::course_card( $course ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<?php echo self::complete_course_button( $course->ID, $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
							<?php echo self::retake_button( $course->ID, $user_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
						</div>
					<?php endforeach; ?>
				</div>
				<?php if ( $total_pages > 1 ) : ?>
					<nav class="sv-dashboard-pager" aria-label="<?php esc_attr_e( 'My courses pages', 'skillzversity-lms' ); ?>">
						<?php if ( $sv_page > 1 ) : ?><a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( add_query_arg( 'sv_page', $sv_page - 1 ) ); ?>#my-courses"><?php esc_html_e( '← Previous', 'skillzversity-lms' ); ?></a><?php endif; ?>
						<span><?php echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'skillzversity-lms' ), $sv_page, $total_pages ) ); ?></span>
						<?php if ( $sv_page < $total_pages ) : ?><a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( add_query_arg( 'sv_page', $sv_page + 1 ) ); ?>#my-courses"><?php esc_html_e( 'Next →', 'skillzversity-lms' ); ?></a><?php endif; ?>
					</nav>
				<?php endif; ?>
			<?php endif; ?>

			<?php
			/**
			 * Extra dashboard sections (gradebook, notifications, …).
			 * Contributors append HTML to $sections for the given user.
			 */
			$sv_sections_html = apply_filters( 'sv_dashboard_sections', '', $user_id );
			if ( is_array( $sv_sections_html ) ) {
				$sv_sections_html = implode( '', array_map( 'strval', $sv_sections_html ) );
			}
			echo (string) $sv_sections_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- contributors escape their own output.
			?>

			<h2 class="sv-dashboard__title"><?php esc_html_e( 'My certificates', 'skillzversity-lms' ); ?></h2>
			<?php if ( empty( $certs ) ) : ?>
				<p><?php esc_html_e( 'Complete a course to earn your first certificate.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<ul class="sv-cert-list">
					<?php foreach ( $certs as $cert ) : ?>
						<li>
							🏆 <strong><?php echo esc_html( get_the_title( $cert->course_id ) ); ?></strong>
							<span class="sv-muted"><?php echo esc_html( $cert->cert_code ); ?> · <?php echo esc_html( date_i18n( get_option( 'date_format' ), strtotime( $cert->issued_at ) ) ); ?></span>
							<a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( SV_Certificates::url( $cert->cert_code ) ); ?>"><?php esc_html_e( 'View', 'skillzversity-lms' ); ?></a>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>

			<?php if ( $recommended ) : ?>
				<h2 class="sv-dashboard__title"><?php esc_html_e( 'Recommended for you', 'skillzversity-lms' ); ?></h2>
				<div class="sv-grid">
					<?php foreach ( $recommended as $course ) : ?>
						<?php echo self::course_card( $course ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/** [sv_instructor] instructor dashboard + create-course form; become-instructor CTA for everyone else. */
	public static function instructor( $atts ) {
		self::enqueue();
		if ( ! is_user_logged_in() ) {
			return self::login_prompt();
		}
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			$applications_open = class_exists( 'SV_Settings_Enforcement' ) ? SV_Settings_Enforcement::applications_open() : true;
			if ( ! $applications_open ) {
				return '<div class="sv-card"><p>' . esc_html__( 'Instructor applications are currently closed.', 'skillzversity-lms' ) . '</p></div>';
			}
			$cta_text = apply_filters( 'sv_become_instructor_text', (string) self::setting( 'become_instructor_text', 'Become an Instructor' ) );
			$cta_url  = apply_filters( 'sv_become_instructor_url', home_url( '/teach/' ) );
			return '<div class="sv-card sv-become-instructor"><h2>' . esc_html__( 'Teach on Skillzversity', 'skillzversity-lms' ) . '</h2><p>' . esc_html__( 'Turn your expertise into a course and earn from it.', 'skillzversity-lms' ) . '</p><a class="sv-btn sv-btn--primary" href="' . esc_url( $cta_url ) . '">' . esc_html( $cta_text ) . '</a></div>';
		}
		$marketplace_on = self::setting_bool( 'marketplace_enabled', true );
		$can_publish = self::setting_bool( 'instructor_publish_course', true ) || current_user_can( 'manage_options' );
		$review_required = self::setting_bool( 'instructor_publish_review', false ) || self::setting_bool( 'publish_review_admin', false );
		$user_id = get_current_user_id();
		$courses = get_posts( array(
			'post_type'      => 'sv_course',
			'post_status'    => array( 'publish', 'draft', 'pending' ),
			'posts_per_page' => -1,
			'meta_query'     => array( array( 'key' => '_sv_instructor_id', 'value' => $user_id ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		) );
		if ( current_user_can( 'manage_options' ) || current_user_can( 'sv_manage_all_courses' ) ) {
			$courses = get_posts( array(
				'post_type'      => 'sv_course',
				'post_status'    => array( 'publish', 'draft', 'pending' ),
				'posts_per_page' => -1,
			) );
		} elseif ( current_user_can( 'manage_options' ) ) {
			$authored = get_posts( array(
				'post_type'      => 'sv_course',
				'post_status'    => array( 'publish', 'draft', 'pending' ),
				'posts_per_page' => -1,
				'author'         => $user_id,
			) );
			$courses = array_unique( array_merge( $courses, $authored ), SORT_REGULAR );
		}

		ob_start();
		?>
		<div class="sv-lms sv-instructor">
			<h2><?php esc_html_e( 'Instructor dashboard', 'skillzversity-lms' ); ?></h2>
			<?php if ( isset( $_GET['sv_created'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<p class="sv-notice sv-notice--success"><?php esc_html_e( 'Course created as a draft. Add lessons in the course editor, then publish.', 'skillzversity-lms' ); ?></p>
			<?php endif; ?>
			<?php if ( isset( $_GET['sv_published'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<p class="sv-notice sv-notice--success"><?php esc_html_e( 'Your course is now published.', 'skillzversity-lms' ); ?></p>
			<?php endif; ?>
			<?php if ( isset( $_GET['sv_in_review'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<p class="sv-notice sv-notice--success"><?php esc_html_e( 'Your course was submitted for admin review. We will notify you once it is approved.', 'skillzversity-lms' ); ?></p>
			<?php endif; ?>
			<?php if ( isset( $_GET['sv_publish_blocked'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<p class="sv-notice sv-notice--error"><?php esc_html_e( 'Publishing is disabled by the site admin, so your course stays a draft.', 'skillzversity-lms' ); ?></p>
			<?php endif; ?>

			<div class="sv-grid">
				<?php foreach ( $courses as $course ) : ?>
					<div class="sv-card">
						<h3><?php echo esc_html( $course->post_title ); ?> <span class="sv-badge"><?php echo esc_html( $course->post_status ); ?></span></h3>
						<p>
							<?php echo esc_html( sprintf( __( '%d students', 'skillzversity-lms' ), SV_Enrollment::student_count( $course->ID ) ) ); ?> ·
							<?php echo esc_html( sprintf( __( '%d completions', 'skillzversity-lms' ), SV_Enrollment::completion_count( $course->ID ) ) ); ?> ·
							<?php echo esc_html( sprintf( __( '%d items', 'skillzversity-lms' ), SV_CPT::course_item_count( $course->ID ) ) ); ?>
						</p>
						<p>
							<a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( get_edit_post_link( $course->ID ) ); ?>"><?php esc_html_e( 'Edit course', 'skillzversity-lms' ); ?></a>
							<?php if ( $course->post_status === 'publish' ) : ?><a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( get_permalink( $course ) ); ?>"><?php esc_html_e( 'View', 'skillzversity-lms' ); ?></a><?php endif; ?>
							<?php if ( 'draft' === $course->post_status && $can_publish && $marketplace_on ) : ?>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
									<?php wp_nonce_field( 'sv_instructor_publish_' . $course->ID ); ?>
									<input type="hidden" name="action" value="sv_instructor_publish_course">
									<input type="hidden" name="course_id" value="<?php echo esc_attr( $course->ID ); ?>">
									<button type="submit" class="sv-btn sv-btn--primary sv-btn--sm"><?php echo $review_required ? esc_html__( 'Submit for review', 'skillzversity-lms' ) : esc_html__( 'Publish course', 'skillzversity-lms' ); ?></button>
								</form>
							<?php elseif ( 'draft' === $course->post_status && ! $can_publish ) : ?>
								<span class="sv-muted"><?php esc_html_e( 'Publishing is disabled by the site admin.', 'skillzversity-lms' ); ?></span>
							<?php endif; ?>
							<?php if ( 'pending' === $course->post_status ) : ?><span class="sv-muted"><?php esc_html_e( 'Awaiting admin review.', 'skillzversity-lms' ); ?></span><?php endif; ?>
						</p>
					</div>
				<?php endforeach; ?>
			</div>
			<?php if ( empty( $courses ) ) : ?><p><?php esc_html_e( 'No courses yet. Create your first one below.', 'skillzversity-lms' ); ?></p><?php endif; ?>

			<?php if ( $marketplace_on ) : ?>
			<section class="sv-card">
				<h3><?php esc_html_e( 'Create a course', 'skillzversity-lms' ); ?></h3>
				<form method="post" action="<?php echo esc_url( get_permalink() ); ?>">
					<?php wp_nonce_field( 'sv_create_course', 'sv_create_course_nonce' ); ?>
					<input type="hidden" name="sv_action" value="create_course">
					<label class="sv-field"><span><?php esc_html_e( 'Course title', 'skillzversity-lms' ); ?></span><input type="text" name="title" required></label>
					<label class="sv-field"><span><?php esc_html_e( 'Short description', 'skillzversity-lms' ); ?></span><textarea name="short_desc" rows="3"></textarea></label>
					<label class="sv-field"><span><?php esc_html_e( 'Level', 'skillzversity-lms' ); ?></span>
						<select name="level"><option value="beginner"><?php esc_html_e( 'Beginner', 'skillzversity-lms' ); ?></option><option value="intermediate"><?php esc_html_e( 'Intermediate', 'skillzversity-lms' ); ?></option><option value="advanced"><?php esc_html_e( 'Advanced', 'skillzversity-lms' ); ?></option></select>
					</label>
					<?php if ( ! class_exists( 'SV_LMS' ) || SV_LMS::can_view_financials() ) : ?>
					<label class="sv-field"><span><?php esc_html_e( 'Price type', 'skillzversity-lms' ); ?></span>
						<select name="price_type"><option value="free"><?php esc_html_e( 'Free', 'skillzversity-lms' ); ?></option><option value="paid"><?php esc_html_e( 'Paid (link a WooCommerce product later)', 'skillzversity-lms' ); ?></option></select>
					</label>
					<?php endif; ?>
					<button type="submit" class="sv-btn sv-btn--primary"><?php esc_html_e( 'Create draft course', 'skillzversity-lms' ); ?></button>
				</form>
			</section>
			<?php else : ?>
				<p class="sv-notice"><?php esc_html_e( 'The instructor marketplace is currently closed, so new courses cannot be created.', 'skillzversity-lms' ); ?></p>
			<?php endif; ?>

			<?php if ( SV_AI::is_available() ) : ?>
			<section class="sv-card">
				<h3>🤖 <?php esc_html_e( 'AI course outline', 'skillzversity-lms' ); ?></h3>
				<p class="sv-muted"><?php esc_html_e( 'Generate a topic/lesson outline to guide your course build.', 'skillzversity-lms' ); ?></p>
				<div class="sv-tutor__form">
					<input type="text" data-sv-outline-topic placeholder="<?php esc_attr_e( 'Course topic, e.g. Excel for beginners', 'skillzversity-lms' ); ?>">
					<button class="sv-btn sv-btn--primary" data-sv-outline-btn><?php esc_html_e( 'Generate outline', 'skillzversity-lms' ); ?></button>
				</div>
				<div class="sv-ai-output" data-sv-outline-output role="status" aria-live="polite"></div>
			</section>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	public static function handle_instructor_create() {
		if ( ! isset( $_POST['sv_action'] ) || $_POST['sv_action'] !== 'create_course' ) {
			return;
		}
		if ( ! isset( $_POST['sv_create_course_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['sv_create_course_nonce'] ) ), 'sv_create_course' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		if ( ! current_user_can( 'sv_manage_courses' ) ) {
			wp_die( esc_html__( 'Instructor access required.', 'skillzversity-lms' ) );
		}
		if ( ! self::setting_bool( 'marketplace_enabled', true ) ) {
			wp_die( esc_html__( 'The instructor marketplace is currently closed, so new courses cannot be created.', 'skillzversity-lms' ) );
		}
		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		if ( $title === '' ) {
			return;
		}
		$course_id = wp_insert_post( array(
			'post_type'   => 'sv_course',
			'post_status' => 'draft',
			'post_title'  => $title,
			'post_author' => get_current_user_id(),
		) );
		if ( $course_id && ! is_wp_error( $course_id ) ) {
			update_post_meta( $course_id, '_sv_instructor_id', get_current_user_id() );
			update_post_meta( $course_id, '_sv_short_desc', isset( $_POST['short_desc'] ) ? sanitize_textarea_field( wp_unslash( $_POST['short_desc'] ) ) : '' );
			update_post_meta( $course_id, '_sv_level', isset( $_POST['level'] ) ? sanitize_key( wp_unslash( $_POST['level'] ) ) : 'beginner' );
			update_post_meta( $course_id, '_sv_price_type', ( class_exists( 'SV_LMS' ) && SV_LMS::can_view_financials() && isset( $_POST['price_type'] ) && $_POST['price_type'] === 'paid' ) ? 'paid' : 'free' );
		}
		$redirect = wp_get_referer() ?: home_url( '/' );
		if ( self::setting_bool( 'redirect_my_courses', false ) && ! self::setting_bool( 'instructor_redirect_dashboard', true ) ) {
			$dashboard_page = (int) self::setting( 'dashboard_page', 0 );
			$redirect = $dashboard_page ? get_permalink( $dashboard_page ) : home_url( '/dashboard/' );
			$redirect .= '#my-courses';
		}
		wp_safe_redirect( add_query_arg( 'sv_created', '1', $redirect ) );
		exit;
	}

	/**
	 * [sv_instructors] featured instructors directory.
	 * Gated by the featured_instructors setting; featured users
	 * (user meta sv_featured_instructor) list first.
	 */
	public static function instructors( $atts ) {
		self::enqueue();
		if ( ! self::setting_bool( 'featured_instructors', true ) ) {
			return '';
		}
		$atts = shortcode_atts( array( 'limit' => 8, 'featured_only' => '' ), $atts, 'sv_instructors' );
		$limit = max( 1, min( 50, (int) $atts['limit'] ) );
		// Derive instructors from published courses (author + _sv_instructor_id
		// meta) so migrated Tutor instructors list alongside native ones.
		global $wpdb;
		$instructor_ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type = 'sv_course' AND p.post_status = 'publish' AND pm.meta_key = '_sv_instructor_id' AND pm.meta_value > 0" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- static query.
		$instructor_ids = array_merge( $instructor_ids, array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_type = 'sv_course' AND post_status = 'publish' AND post_author > 0" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- static query.
		$instructor_ids = array_values( array_unique( array_filter( $instructor_ids ) ) );
		$instructors    = $instructor_ids ? get_users( array( 'include' => $instructor_ids, 'number' => 100, 'orderby' => 'display_name', 'order' => 'ASC' ) ) : array();
		if ( empty( $instructors ) ) {
			$instructors = get_users( array( 'role__in' => array( 'sv_instructor', 'tutor_instructor' ), 'number' => 100, 'orderby' => 'display_name', 'order' => 'ASC' ) );
		}
		$course_counts = array();
		foreach ( $instructors as $u ) {
			$course_counts[ $u->ID ] = count( get_posts( array(
				'post_type'      => 'sv_course',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => array( array( 'key' => '_sv_instructor_id', 'value' => $u->ID ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			) ) );
		}
		usort( $instructors, static function ( $a, $b ) use ( $course_counts ) {
			$fa = (int) get_user_meta( $a->ID, 'sv_featured_instructor', true );
			$fb = (int) get_user_meta( $b->ID, 'sv_featured_instructor', true );
			if ( $fa !== $fb ) {
				return $fb <=> $fa;
			}
			$ca = $course_counts[ $a->ID ] ?? 0;
			$cb = $course_counts[ $b->ID ] ?? 0;
			if ( $ca !== $cb ) {
				return $cb <=> $ca;
			}
			return strcasecmp( $a->display_name, $b->display_name );
		} );
		if ( ! empty( $atts['featured_only'] ) ) {
			$featured = array_values( array_filter( $instructors, static function ( $u ) {
				return (int) get_user_meta( $u->ID, 'sv_featured_instructor', true ) > 0;
			} ) );
			if ( $featured ) {
				$instructors = $featured;
			}
		}
		$instructors = array_slice( $instructors, 0, $limit );
		if ( empty( $instructors ) ) {
			return '';
		}
		ob_start();
		?>
		<div class="sv-lms sv-instructors">
			<div class="sv-grid sv-instructors-grid">
				<?php foreach ( $instructors as $instructor ) : ?>
					<?php
					$course_count = count( get_posts( array(
						'post_type'      => 'sv_course',
						'post_status'    => 'publish',
						'posts_per_page' => -1,
						'fields'         => 'ids',
						'meta_query'     => array( array( 'key' => '_sv_instructor_id', 'value' => $instructor->ID ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					) ) );
					$bio = (string) get_user_meta( $instructor->ID, 'description', true );
					?>
					<article class="sv-card sv-instructor-card">
						<?php echo get_avatar( $instructor->ID, 96, '', $instructor->display_name, array( 'loading' => 'lazy' ) ); ?>
						<h3><?php echo esc_html( $instructor->display_name ); ?></h3>
						<?php if ( (int) get_user_meta( $instructor->ID, 'sv_featured_instructor', true ) ) : ?><span class="sv-badge"><?php esc_html_e( 'Featured', 'skillzversity-lms' ); ?></span><?php endif; ?>
						<?php if ( $bio ) : ?><p><?php echo esc_html( wp_trim_words( $bio, 24 ) ); ?></p><?php endif; ?>
						<p class="sv-muted"><?php echo esc_html( sprintf( _n( '%d course', '%d courses', $course_count, 'skillzversity-lms' ), $course_count ) ); ?></p>
					</article>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	/** [sv_certificate code=] public verification/display. */
	public static function certificate( $atts ) {
		self::enqueue();
		$atts = shortcode_atts( array( 'code' => '' ), $atts, 'sv_certificate' );
		$code = sanitize_text_field( $atts['code'] ?: (string) get_query_var( 'sv_cert_code' ) );
		return self::render_certificate( $code );
	}

	public static function render_certificate( $code ) {
		self::enqueue();
		$code = sanitize_text_field( (string) $code );
		ob_start();
		?>
		<div class="sv-lms sv-certificate-wrap">
			<form class="sv-cert-verify" method="get" action="">
				<label class="sv-field"><span><?php esc_html_e( 'Verify a certificate', 'skillzversity-lms' ); ?></span>
					<input type="text" name="cert" value="<?php echo esc_attr( $code ); ?>" placeholder="SV-XXXXXX">
				</label>
				<button type="submit" class="sv-btn sv-btn--primary"><?php esc_html_e( 'Verify', 'skillzversity-lms' ); ?></button>
			</form>
			<?php
			$lookup = $code;
			if ( isset( $_GET['cert'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$lookup = sanitize_text_field( wp_unslash( $_GET['cert'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
			if ( $lookup !== '' ) :
				$cert = SV_Certificates::get_by_code( $lookup );
				if ( ! $cert ) :
					?>
					<p class="sv-notice sv-notice--error"><?php esc_html_e( 'No certificate found with that code.', 'skillzversity-lms' ); ?></p>
					<?php
				else :
					$user   = get_userdata( $cert->user_id );
					$course = get_post( $cert->course_id );
					?>
					<div class="sv-certificate">
						<?php $sv_logo = file_exists( get_template_directory() . '/assets/img/logo-lockup-light.png' ) ? get_template_directory_uri() . '/assets/img/logo-lockup-light.png' : get_site_icon_url( 256 ); ?>
						<?php if ( $sv_logo ) : ?><img class="sv-certificate__logo" src="<?php echo esc_url( $sv_logo ); ?>" alt="<?php esc_attr_e( 'Skillzversity', 'skillzversity-lms' ); ?>" width="275" height="100" style="height:64px;width:auto"><?php endif; ?>
						<p class="sv-certificate__label"><?php esc_html_e( 'Certificate of Completion', 'skillzversity-lms' ); ?></p>
						<p class="sv-certificate__presented"><?php esc_html_e( 'This certifies that', 'skillzversity-lms' ); ?></p>
						<p class="sv-certificate__name"><?php echo esc_html( $user ? $user->display_name : '' ); ?></p>
						<p class="sv-certificate__presented"><?php esc_html_e( 'has successfully completed', 'skillzversity-lms' ); ?></p>
						<p class="sv-certificate__course"><?php echo esc_html( $course ? $course->post_title : '' ); ?></p>
						<p class="sv-certificate__meta">
							<?php echo esc_html( sprintf( __( 'Issued %s', 'skillzversity-lms' ), date_i18n( get_option( 'date_format' ), strtotime( $cert->issued_at ) ) ) ); ?>
							· <?php echo esc_html( $cert->cert_code ); ?>
						</p>
						<p class="sv-certificate__valid">✓ <?php esc_html_e( 'Verified certificate', 'skillzversity-lms' ); ?></p>
						<button class="sv-btn sv-btn--ghost" onclick="window.print()"><?php esc_html_e( 'Print / save as PDF', 'skillzversity-lms' ); ?></button>
					</div>
					<?php
				endif;
			endif;
			?>
		</div>
		<?php
		return ob_get_clean();
	}
}
