<?php
/**
 * Skillzversity LMS replica — Frontend parity (segment E).
 *
 * Prerequisites (meta _sv_prerequisites) with CTA + server-side gating via
 * the sv_lms_pre_enroll filter, intro videos, course gifting (cart flag +
 * checkout fields + recipient enrollment with source 'gift'), per-course
 * purchase options (meta _sv_purchase_option), spotlight player mode,
 * student calendar shortcode [sv_calendar], and course-page sections for
 * target audience / materials / duration.
 *
 * Speed: assets enqueue only on singular courses, the learn player and
 * pages using [sv_calendar]; prerequisite checks run only on course pages
 * and are cached per request.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_Replica_Frontend {

	/** Per-request prerequisite completion cache: "uid:cid" => bool. */
	private static $prereq_cache = array();

	public static function register() {
		// Server-side prerequisite gate (phase2 capacity check runs at 10).
		add_filter( 'sv_lms_pre_enroll', array( __CLASS__, 'pre_enroll_prereq_check' ), 20, 4 );
		// Keep the per-request completion cache honest within long requests.
		add_action( 'sv_course_completed', array( __CLASS__, 'clear_completion_cache' ), 10, 2 );
		add_action( 'sv_user_enrolled', array( __CLASS__, 'clear_completion_cache' ), 10, 2 );
		add_action( 'sv_item_completed', array( __CLASS__, 'clear_completion_cache_item' ), 10, 3 );
		// CTA gating / purchase options / gift button.
		add_filter( 'do_shortcode_tag', array( __CLASS__, 'filter_enroll_cta' ), 20, 4 );
		add_filter( 'do_shortcode_tag', array( __CLASS__, 'filter_dashboard_extras' ), 20, 4 );
		// Course page sections (prerequisites, intro video, audience…).
		add_filter( 'the_content', array( __CLASS__, 'course_page_sections' ), 20 );
		// Spotlight mode.
		add_filter( 'body_class', array( __CLASS__, 'body_classes' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		// Calendar.
		add_shortcode( 'sv_calendar', array( __CLASS__, 'calendar_shortcode' ) );
		// Gifting (extends SV_WooCommerce gift checkout).
		add_action( 'admin_post_svr_gift_free', array( __CLASS__, 'gift_free_course' ) );
		add_action( 'admin_post_nopriv_svr_gift_free', array( __CLASS__, 'gift_free_course' ) );
		if ( class_exists( 'WooCommerce' ) ) {
			add_filter( 'woocommerce_add_cart_item_data', array( __CLASS__, 'gift_cart_item_data' ), 20, 3 );
			add_filter( 'woocommerce_checkout_fields', array( __CLASS__, 'gift_checkout_fields' ), 30 );
			add_action( 'woocommerce_checkout_process', array( __CLASS__, 'gift_checkout_validate' ), 20 );
			add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'gift_save_order_meta' ), 20, 2 );
			add_action( 'woocommerce_order_status_completed', array( __CLASS__, 'gift_on_order_paid' ), 30, 1 );
			add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'gift_on_order_paid' ), 30, 1 );
			add_action( 'woocommerce_payment_complete', array( __CLASS__, 'gift_on_order_paid' ), 30, 1 );
			add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'cart_validation' ), 30, 3 );
		}
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	private static function setting( $key, $default = null ) {
		return SV_Replica_Core::settings_get( $key, $default );
	}

	private static function setting_bool( $key, $default = false ) {
		return (bool) self::setting( $key, $default );
	}

	private static function addon( $key ) {
		return SV_Replica_Core::addon_enabled( $key );
	}

	/** @return int[] prerequisite course IDs. */
	public static function prerequisites( $course_id ) {
		$raw = get_post_meta( $course_id, '_sv_prerequisites', true );
		if ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$decoded = json_decode( $raw, true );
			$raw = is_array( $decoded ) ? $decoded : array_map( 'absint', explode( ',', $raw ) );
		}
		$ids = array_values( array_filter( array_map( 'absint', (array) $raw ) ) );
		return array_values( array_diff( $ids, array( (int) $course_id ) ) );
	}

	public static function clear_completion_cache( $user_id, $course_id ) {
		unset( self::$prereq_cache[ $user_id . ':' . $course_id ] );
	}

	public static function clear_completion_cache_item( $user_id, $item_id, $course_id ) {
		unset( self::$prereq_cache[ $user_id . ':' . $course_id ] );
	}

	/** Has the user completed a course? (completed enrollment or 100% progress). */
	public static function course_completed( $user_id, $course_id ) {
		$key = $user_id . ':' . $course_id;
		if ( isset( self::$prereq_cache[ $key ] ) ) {
			return self::$prereq_cache[ $key ];
		}
		$done = false;
		if ( $user_id && $course_id ) {
			if ( SV_CPT::is_course_instructor( $user_id, $course_id ) ) {
				$done = true;
			} else {
				$enrollment = SV_Enrollment::get_enrollment( $user_id, $course_id );
				if ( $enrollment && 'completed' === (string) $enrollment->status ) {
					$done = true;
				} elseif ( class_exists( 'SV_Progress' ) && SV_Progress::course_percent( $user_id, $course_id ) >= 100 ) {
					$done = true;
				}
			}
		}
		self::$prereq_cache[ $key ] = $done;
		return $done;
	}

	/** @return array{complete:bool,missing:int[]} */
	public static function prereq_status( $user_id, $course_id ) {
		$prereqs = self::prerequisites( $course_id );
		$missing = array();
		foreach ( $prereqs as $pid ) {
			if ( ! self::course_completed( $user_id, $pid ) ) {
				$missing[] = $pid;
			}
		}
		return array( 'complete' => empty( $missing ), 'missing' => $missing, 'all' => $prereqs );
	}

	public static function purchase_option( $course_id ) {
		$raw = sanitize_key( (string) get_post_meta( $course_id, '_sv_purchase_option', true ) );
		$map = array(
			''                      => 'one-time',
			'one_time'              => 'one-time',
			'onetime'               => 'one-time',
			'one-time'              => 'one-time',
			'subscription'          => 'subscription',
			'subscription_only'     => 'subscription',
			'subscription-one-time' => 'subscription-one-time',
			'subscription_one_time' => 'subscription-one-time',
			'both'                  => 'subscription-one-time',
			'membership_only'       => 'membership-only',
			'membership-only'       => 'membership-only',
			'membership'            => 'membership-only',
			'all'                   => 'all',
		);
		return $map[ $raw ] ?? 'one-time';
	}

	/** Plans covering a course (all-access plans included). @return WP_Post[] */
	public static function plans_for_course( $course_id ) {
		if ( ! class_exists( 'SV_P2_Subscriptions' ) ) {
			return array();
		}
		$plans = get_posts( array( 'post_type' => 'sv_plan', 'post_status' => 'publish', 'posts_per_page' => 50, 'orderby' => 'title', 'order' => 'ASC' ) );
		$covering = array();
		foreach ( $plans as $plan ) {
			if ( SV_P2_Subscriptions::plan_all_access( $plan->ID ) || in_array( (int) $course_id, SV_P2_Subscriptions::plan_courses( $plan->ID ), true ) ) {
				$covering[] = $plan;
			}
		}
		return $covering;
	}

	public static function has_active_membership( $user_id, $course_id = 0 ) {
		if ( ! $user_id || ! class_exists( 'SV_P2_Subscriptions' ) ) {
			return false;
		}
		if ( $course_id ) {
			return SV_P2_Subscriptions::has_access( $user_id, $course_id );
		}
		foreach ( SV_P2_Subscriptions::get_user_subscriptions( $user_id ) as $sub ) {
			if ( 'active' === $sub->status && strtotime( $sub->expires_at ) > time() ) {
				return true;
			}
		}
		return false;
	}

	private static function pricing_url() {
		if ( class_exists( 'SV_P2_Subscriptions' ) && method_exists( 'SV_P2_Subscriptions', 'pricing_url' ) ) {
			return SV_P2_Subscriptions::pricing_url();
		}
		$page_id = (int) self::setting( 'pricing_page', 0 );
		return $page_id ? get_permalink( $page_id ) : home_url( '/membership-pricing/' );
	}

	private static function calendar_url() {
		$page_id = (int) self::setting( 'calendar_page', 0 );
		if ( $page_id && 'publish' === get_post_status( $page_id ) ) {
			return get_permalink( $page_id );
		}
		$page = get_page_by_path( 'my-calendar' );
		return $page ? get_permalink( $page ) : '';
	}

	private static function is_learn_page() {
		if ( get_query_var( 'sv_learn' ) ) {
			return true;
		}
		global $post;
		return $post && has_shortcode( (string) $post->post_content, 'sv_learn' );
	}

	private static function learn_course_id() {
		$slug = get_query_var( 'sv_course_slug' );
		if ( $slug ) {
			$course = get_page_by_path( sanitize_title( $slug ), OBJECT, 'sv_course' );
			if ( $course ) {
				return $course->ID;
			}
		}
		$cid = isset( $_GET['course_id'] ) ? absint( $_GET['course_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return $cid;
	}

	// ---------------------------------------------------------------------
	// Assets / spotlight
	// ---------------------------------------------------------------------

	public static function enqueue() {
		$needed = is_singular( 'sv_course' ) || self::is_learn_page();
		if ( ! $needed ) {
			global $post;
			$needed = $post && has_shortcode( (string) $post->post_content, 'sv_calendar' );
		}
		if ( ! $needed ) {
			return;
		}
		$ver = ( defined( 'SV_LMS_VERSION' ) ? SV_LMS_VERSION : '1.0.0' ) . '.' . SV_Replica_Core::VERSION;
		$css = SV_LMS_DIR . 'assets/css/sv-replica-frontend.css';
		$js  = SV_LMS_DIR . 'assets/js/sv-replica-frontend.js';
		if ( file_exists( $css ) ) {
			wp_enqueue_style( 'sv-replica-frontend', SV_LMS_URL . 'assets/css/sv-replica-frontend.css', array(), $ver . '.' . filemtime( $css ) );
		}
		if ( file_exists( $js ) ) {
			wp_enqueue_script( 'sv-replica-frontend', SV_LMS_URL . 'assets/js/sv-replica-frontend.js', array(), $ver . '.' . filemtime( $js ), true );
		}
	}

	public static function spotlight_on() {
		if ( ! self::is_learn_page() ) {
			return false;
		}
		$course_id = self::learn_course_id();
		if ( $course_id ) {
			$override = get_post_meta( $course_id, '_sv_spotlight', true );
			if ( '' !== $override && null !== $override ) {
				return (bool) $override;
			}
		}
		return self::setting_bool( 'spotlight_mode', false );
	}

	public static function body_classes( $classes ) {
		if ( self::spotlight_on() ) {
			$classes[] = 'sv-spotlight';
		}
		return $classes;
	}

	// ---------------------------------------------------------------------
	// Prerequisites: server-side gate
	// ---------------------------------------------------------------------

	/**
	 * sv_lms_pre_enroll gate. Paid sources (woocommerce/bundle/gift/
	 * subscription) are not blocked here — purchase is gated at the CTA and
	 * cart instead, so a paid order never takes money without access.
	 * Admins, course instructors and manual enrolment by an admin bypass.
	 */
	public static function pre_enroll_prereq_check( $pre, $user_id, $course_id, $source = 'manual' ) {
		if ( $pre instanceof WP_Error ) {
			return $pre;
		}
		$prereqs = self::prerequisites( $course_id );
		if ( ! $prereqs ) {
			return null;
		}
		if ( user_can( $user_id, 'manage_options' ) || SV_CPT::is_course_instructor( $user_id, $course_id ) ) {
			return null;
		}
		if ( 'manual' === $source && current_user_can( 'manage_options' ) ) {
			return null;
		}
		if ( in_array( $source, array( 'woocommerce', 'bundle', 'gift', 'subscription' ), true ) ) {
			return null;
		}
		$status = self::prereq_status( $user_id, $course_id );
		if ( $status['complete'] ) {
			return null;
		}
		$titles = array();
		foreach ( $status['missing'] as $pid ) {
			$titles[] = get_the_title( $pid );
		}
		return new WP_Error(
			'sv_prerequisites_incomplete',
			sprintf( __( 'Please complete the prerequisite course(s) first: %s', 'skillzversity-lms' ), implode( ', ', $titles ) )
		);
	}

	// ---------------------------------------------------------------------
	// CTA filtering: prereq gate, purchase options, gift button
	// ---------------------------------------------------------------------

	public static function filter_enroll_cta( $output, $tag, $attr = array(), $m = array() ) {
		if ( ! in_array( $tag, array( 'sv_enroll_button', 'sv_course' ), true ) ) {
			return $output;
		}
		$course_id = 0;
		if ( is_array( $attr ) ) {
			$course_id = absint( $attr['course_id'] ?? ( $attr['id'] ?? 0 ) );
		}
		if ( ! $course_id ) {
			$course_id = get_the_ID();
		}
		$course = get_post( $course_id );
		if ( ! $course || 'sv_course' !== $course->post_type ) {
			return $output;
		}
		// Full landing shortcode: only adjust when it is the enroll-only CTA.
		if ( 'sv_course' === $tag && empty( $attr['enroll_only'] ) ) {
			return $output;
		}
		$user_id = get_current_user_id();
		$enrolled = $user_id ? SV_Enrollment::is_enrolled( $user_id, $course_id ) : false;
		if ( $enrolled ) {
			return $output;
		}
		$is_staff = $user_id && ( user_can( $user_id, 'manage_options' ) || SV_CPT::is_course_instructor( $user_id, $course_id ) );

		// 1) Prerequisites gate.
		if ( ! $is_staff && self::prerequisites( $course_id ) ) {
			$status = self::prereq_status( $user_id, $course_id );
			if ( ! $status['complete'] ) {
				return self::prereq_gate_html( $status, $user_id );
			}
		}

		// 2) Purchase options.
		$option = self::purchase_option( $course_id );
		$gift = self::gift_button_html( $course );
		if ( 'subscription' === $option ) {
			return self::plan_cta_html( $course, true ) . $gift;
		}
		if ( 'membership-only' === $option ) {
			if ( self::has_active_membership( $user_id, $course_id ) ) {
				return $output; // Access filter already treats them as enrolled; keep CTA.
			}
			return self::membership_cta_html( $course ) . $gift;
		}
		if ( in_array( $option, array( 'subscription-one-time', 'all' ), true ) ) {
			$plans = self::plan_cta_html( $course, false );
			return $output . $plans . $gift;
		}
		return $output . $gift;
	}

	private static function prereq_gate_html( $status, $user_id ) {
		ob_start();
		?>
		<div class="sv-enroll-cta sv-prereq-gate">
			<p class="sv-prereq-gate__title"><?php esc_html_e( 'Complete prerequisites first', 'skillzversity-lms' ); ?></p>
			<ul class="sv-prereq-list">
				<?php foreach ( $status['all'] as $pid ) : ?>
					<?php $done = ! in_array( $pid, $status['missing'], true ); ?>
					<li class="<?php echo $done ? 'is-done' : 'is-missing'; ?>">
						<span aria-hidden="true"><?php echo $done ? '✓' : '○'; ?></span>
						<a href="<?php echo esc_url( get_permalink( $pid ) ); ?>"><?php echo esc_html( get_the_title( $pid ) ); ?></a>
						<?php if ( $done ) : ?><span class="sv-prereq-list__state"><?php esc_html_e( 'Completed', 'skillzversity-lms' ); ?></span><?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<?php if ( ! $user_id ) : ?>
				<a class="sv-btn sv-btn--primary sv-btn--block" href="<?php echo esc_url( wp_login_url( get_permalink() ) ); ?>"><?php esc_html_e( 'Log in to check your progress', 'skillzversity-lms' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function plan_cta_html( $course, $only ) {
		$plans = self::plans_for_course( $course->ID );
		ob_start();
		?>
		<div class="sv-enroll-cta sv-plan-cta">
			<p class="sv-plan-cta__title"><?php echo $only ? esc_html__( 'Available with a subscription plan', 'skillzversity-lms' ) : esc_html__( 'Or get it with a subscription plan', 'skillzversity-lms' ); ?></p>
			<?php if ( $plans ) : ?>
				<?php foreach ( $plans as $plan ) : ?>
					<?php
					$product_id = SV_P2_Subscriptions::plan_product_id( $plan->ID );
					$price = SV_P2_Subscriptions::plan_price( $plan->ID );
					$days = SV_P2_Subscriptions::plan_duration( $plan->ID );
					$url = $product_id && function_exists( 'wc_get_cart_url' ) ? add_query_arg( 'add-to-cart', $product_id, wc_get_cart_url() ) : self::pricing_url();
					?>
					<a class="sv-btn sv-btn--primary sv-btn--block" href="<?php echo esc_url( $url ); ?>">
						<?php echo esc_html( $plan->post_title ); ?> — <?php echo esc_html( function_exists( 'wc_price' ) ? html_entity_decode( wp_strip_all_tags( wc_price( function_exists( 'sv_mc_convert_base' ) ? sv_mc_convert_base( $price ) : $price ) ), ENT_QUOTES, 'UTF-8' ) : $price ); ?> / <?php echo esc_html( sprintf( __( '%d days', 'skillzversity-lms' ), $days ) ); ?>
					</a>
				<?php endforeach; ?>
			<?php else : ?>
				<a class="sv-btn sv-btn--primary sv-btn--block" href="<?php echo esc_url( self::pricing_url() ); ?>"><?php esc_html_e( 'View membership plans', 'skillzversity-lms' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	private static function membership_cta_html( $course ) {
		ob_start();
		?>
		<div class="sv-enroll-cta sv-membership-cta">
			<p><?php esc_html_e( 'This course is included with a membership plan.', 'skillzversity-lms' ); ?></p>
			<a class="sv-btn sv-btn--primary sv-btn--block" href="<?php echo esc_url( self::pricing_url() ); ?>"><?php esc_html_e( 'View membership plans', 'skillzversity-lms' ); ?></a>
			<?php echo self::plan_cta_html( $course, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		</div>
		<?php
		return ob_get_clean();
	}

	// ---------------------------------------------------------------------
	// Course page sections via the_content
	// ---------------------------------------------------------------------

	public static function course_page_sections( $content ) {
		if ( is_admin() || ! is_singular( 'sv_course' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$course_id = get_the_ID();
		$user_id = get_current_user_id();
		$before = '';
		$after = '';

		// Intro video: the theme hero already renders _sv_preview_video, so
		// only render an intro block for _sv_intro_video_url (or the preview
		// when the active theme has no single-course template rendering it).
		if ( self::addon( 'course_preview' ) ) {
			$intro = (string) get_post_meta( $course_id, '_sv_intro_video_url', true );
			$preview = (string) get_post_meta( $course_id, '_sv_preview_video', true );
			$theme_renders_preview = file_exists( get_template_directory() . '/single-sv_course.php' );
			$video = $intro;
			if ( '' === $video && '' !== $preview && ! $theme_renders_preview ) {
				$video = $preview;
			}
			if ( '' !== $video ) {
				$before .= self::video_block_html( $video, $course_id );
			}
		}

		// Prerequisites section.
		$prereqs = self::prerequisites( $course_id );
		if ( $prereqs ) {
			$status = self::prereq_status( $user_id, $course_id );
			ob_start();
			?>
			<section class="sv-course-section sv-prerequisites">
				<h2><?php esc_html_e( 'Prerequisites', 'skillzversity-lms' ); ?></h2>
				<p><?php esc_html_e( 'Complete these courses before enrolling:', 'skillzversity-lms' ); ?></p>
				<ul class="sv-prereq-list">
					<?php foreach ( $prereqs as $pid ) : ?>
						<?php $done = $user_id && ! in_array( $pid, $status['missing'], true ); ?>
						<li class="<?php echo $done ? 'is-done' : 'is-missing'; ?>">
							<span aria-hidden="true"><?php echo $done ? '✓' : '○'; ?></span>
							<a href="<?php echo esc_url( get_permalink( $pid ) ); ?>"><?php echo esc_html( get_the_title( $pid ) ); ?></a>
							<span class="sv-prereq-list__state"><?php echo $done ? esc_html__( 'Completed', 'skillzversity-lms' ) : esc_html__( 'Not completed yet', 'skillzversity-lms' ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
			<?php
			$after .= ob_get_clean();
		}

		// Target audience / materials / total duration (builder Additional card).
		$audience = self::meta_lines( $course_id, array( '_sv_target_audience', '_sv_audience' ) );
		if ( $audience ) {
			$after .= '<section class="sv-course-section sv-target-audience"><h2>' . esc_html__( 'Target Audience', 'skillzversity-lms' ) . '</h2>' . self::lines_html( $audience ) . '</section>';
		}
		$materials = self::meta_lines( $course_id, array( '_sv_materials_included', '_sv_materials' ) );
		if ( $materials ) {
			$after .= '<section class="sv-course-section sv-materials"><h2>' . esc_html__( 'Materials Included', 'skillzversity-lms' ) . '</h2>' . self::lines_html( $materials ) . '</section>';
		}
		$duration = self::total_duration_label( $course_id );
		if ( $duration ) {
			$after .= '<section class="sv-course-section sv-total-duration"><h2>' . esc_html__( 'Total Duration', 'skillzversity-lms' ) . '</h2><p>' . esc_html( $duration ) . '</p></section>';
		}
		return $before . $content . $after;
	}

	private static function meta_lines( $course_id, $keys ) {
		foreach ( $keys as $key ) {
			$raw = get_post_meta( $course_id, $key, true );
			if ( is_array( $raw ) && $raw ) {
				return array_values( array_filter( array_map( 'trim', $raw ) ) );
			}
			if ( is_string( $raw ) && '' !== trim( $raw ) ) {
				$decoded = json_decode( $raw, true );
				if ( is_array( $decoded ) ) {
					return array_values( array_filter( array_map( 'trim', $decoded ) ) );
				}
				return array_values( array_filter( array_map( 'trim', explode( "\n", $raw ) ) ) );
			}
		}
		return array();
	}

	private static function lines_html( $lines ) {
		if ( count( $lines ) === 1 ) {
			return '<p>' . esc_html( $lines[0] ) . '</p>';
		}
		$html = '<ul>';
		foreach ( $lines as $line ) {
			$html .= '<li>' . esc_html( $line ) . '</li>';
		}
		return $html . '</ul>';
	}

	private static function total_duration_label( $course_id ) {
		$hours = (int) get_post_meta( $course_id, '_sv_duration_hours', true );
		$minutes = (int) get_post_meta( $course_id, '_sv_duration_minutes', true );
		if ( $hours || $minutes ) {
			$parts = array();
			if ( $hours ) {
				$parts[] = sprintf( __( '%d hours', 'skillzversity-lms' ), $hours );
			}
			if ( $minutes ) {
				$parts[] = sprintf( __( '%d minutes', 'skillzversity-lms' ), $minutes );
			}
			return implode( ' ', $parts );
		}
		$total = get_post_meta( $course_id, '_sv_total_duration', true );
		return is_string( $total ) && '' !== trim( $total ) ? trim( $total ) : '';
	}

	private static function video_block_html( $url, $course_id ) {
		$embed = '';
		if ( preg_match( '/\.(mp4|webm|mov)(\?.*)?$/i', $url ) ) {
			$poster = get_the_post_thumbnail_url( $course_id, 'large' );
			$embed = '<video controls preload="metadata" playsinline' . ( $poster ? ' poster="' . esc_url( $poster ) . '"' : '' ) . ' src="' . esc_url( $url ) . '"></video>';
		} else {
			$embed = wp_oembed_get( $url );
			if ( ! $embed ) {
				$embed = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Watch the course intro video', 'skillzversity-lms' ) . '</a>';
			}
		}
		return '<section class="sv-course-section sv-intro-video"><h2>' . esc_html__( 'Course Intro Video', 'skillzversity-lms' ) . '</h2><div class="sv-video-embed">' . $embed . '</div></section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	// ---------------------------------------------------------------------
	// Gifting
	// ---------------------------------------------------------------------

	private static function gift_button_html( $course ) {
		if ( ! self::setting_bool( 'course_gifting', false ) ) {
			return '';
		}
		$user_id = get_current_user_id();
		if ( $user_id && SV_Enrollment::is_enrolled( $user_id, $course->ID ) ) {
			// Enrolled students can still gift; show the button below their CTA is
			// handled by returning output untouched earlier — keep it simple:
			// gifting is offered to non-enrolled visitors/buyers here.
		}
		if ( 'free' === SV_Enrollment::price_type( $course->ID ) ) {
			ob_start();
			?>
			<details class="sv-gift-box">
				<summary class="sv-btn sv-btn--ghost sv-btn--block"><?php esc_html_e( 'Gift this course', 'skillzversity-lms' ); ?></summary>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sv-gift-form">
					<?php wp_nonce_field( 'svr_gift_free', 'svr_gift_nonce' ); ?>
					<input type="hidden" name="action" value="svr_gift_free">
					<input type="hidden" name="course_id" value="<?php echo esc_attr( $course->ID ); ?>">
					<label><?php esc_html_e( 'Recipient email', 'skillzversity-lms' ); ?> <input type="email" name="gift_email" required></label>
					<label><?php esc_html_e( 'Recipient name (optional)', 'skillzversity-lms' ); ?> <input type="text" name="gift_name"></label>
					<label><?php esc_html_e( 'Message (optional)', 'skillzversity-lms' ); ?> <textarea name="gift_message" rows="3"></textarea></label>
					<button type="submit" class="sv-btn sv-btn--primary sv-btn--block"><?php esc_html_e( 'Send gift', 'skillzversity-lms' ); ?></button>
				</form>
			</details>
			<?php
			return ob_get_clean();
		}
		$product_id = SV_Enrollment::product_id( $course->ID );
		if ( ! $product_id || ! function_exists( 'wc_get_cart_url' ) ) {
			return '';
		}
		$url = add_query_arg( array( 'add-to-cart' => $product_id, 'sv_gift' => 1 ), wc_get_cart_url() );
		return '<div class="sv-gift-box"><a class="sv-btn sv-btn--ghost sv-btn--block" href="' . esc_url( $url ) . '">' . esc_html__( 'Gift this course', 'skillzversity-lms' ) . '</a></div>';
	}

	public static function gift_cart_item_data( $cart_item_data, $product_id, $variation_id ) {
		if ( ! empty( $_REQUEST['sv_gift'] ) && self::setting_bool( 'course_gifting', false ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$cart_item_data['sv_gift'] = 1;
		}
		return $cart_item_data;
	}

	private static function cart_has_gift() {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			if ( ! empty( $item['sv_gift'] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function gift_checkout_fields( $fields ) {
		if ( ! self::setting_bool( 'course_gifting', false ) ) {
			return $fields;
		}
		// Pre-check the gift box when a gift item is in the cart, and add a message field.
		if ( isset( $fields['billing']['sv_is_gift'] ) && self::cart_has_gift() ) {
			$fields['billing']['sv_is_gift']['default'] = 1;
		}
		if ( isset( $fields['billing']['sv_gift_email'] ) && self::cart_has_gift() ) {
			$fields['billing']['sv_gift_email']['required'] = true;
		}
		$fields['billing']['sv_gift_message'] = array(
			'type'     => 'textarea',
			'label'    => __( 'Gift message', 'skillzversity-lms' ),
			'required' => false,
			'priority' => 123,
		);
		return $fields;
	}

	public static function gift_checkout_validate() {
		if ( ! self::setting_bool( 'course_gifting', false ) ) {
			return;
		}
		$is_gift = ! empty( $_POST['sv_is_gift'] ) || self::cart_has_gift(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $is_gift ) {
			return;
		}
		$email = isset( $_POST['sv_gift_email'] ) ? sanitize_email( wp_unslash( $_POST['sv_gift_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! is_email( $email ) ) {
			wc_add_notice( __( 'Please add a valid recipient email for your gift.', 'skillzversity-lms' ), 'error' );
		}
	}

	public static function gift_save_order_meta( $order, $data ) {
		if ( ! self::setting_bool( 'course_gifting', false ) ) {
			return;
		}
		$is_gift = ! empty( $_POST['sv_is_gift'] ) || self::cart_has_gift(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! $is_gift ) {
			return;
		}
		$email = isset( $_POST['sv_gift_email'] ) ? sanitize_email( wp_unslash( $_POST['sv_gift_email'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! is_email( $email ) ) {
			return;
		}
		$order->update_meta_data( '_sv_gift_recipient', $email );
		$order->update_meta_data( '_sv_gift_name', isset( $_POST['sv_gift_name'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_gift_name'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$order->update_meta_data( '_sv_gift_message', isset( $_POST['sv_gift_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['sv_gift_message'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$order->update_meta_data( '_sv_is_gift', 1 );
	}

	/**
	 * On paid gift orders: enroll the recipient (incl. bundle courses) with
	 * source 'gift', send the gift email with the buyer's message, and leave
	 * a buyer confirmation note. Runs after SV_WooCommerce (10) and the
	 * Phase 2 bundle handler (20).
	 */
	public static function gift_on_order_paid( $order_id ) {
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
		if ( ! $order ) {
			return;
		}
		$email = (string) $order->get_meta( '_sv_gift_recipient' );
		if ( '' === $email || ! is_email( $email ) ) {
			return;
		}
		if ( ! in_array( $order->get_status(), array( 'completed', 'processing' ), true ) && ! $order->is_paid() ) {
			return;
		}
		$buyer_id = (int) $order->get_user_id();
		$recipient = get_user_by( 'email', $email );
		$recipient_id = $recipient ? (int) $recipient->ID : 0;
		if ( ! $recipient_id && class_exists( 'SV_WooCommerce' ) && method_exists( 'SV_WooCommerce', 'gift_recipient_user' ) ) {
			$recipient_id = (int) SV_WooCommerce::gift_recipient_user( $order, $email );
		}
		if ( ! $recipient_id ) {
			return;
		}
		$course_ids = array();
		foreach ( $order->get_items() as $item ) {
			$product_id = $item->get_product_id();
			$course_id = SV_Enrollment::course_for_product( $product_id );
			if ( $course_id ) {
				$course_ids[] = $course_id;
			}
			$bundle_id = (int) get_post_meta( $product_id, '_sv_bundle_id', true );
			if ( $bundle_id && class_exists( 'SV_P2_Commerce' ) ) {
				foreach ( SV_P2_Commerce::bundle_courses( $bundle_id ) as $bcid ) {
					$course_ids[] = $bcid;
				}
			}
			$plan_id = (int) get_post_meta( $product_id, '_sv_plan_id', true );
			if ( $plan_id && class_exists( 'SV_P2_Subscriptions' ) ) {
				SV_P2_Subscriptions::grant_subscription( $recipient_id, $plan_id, $order_id );
			}
		}
		$course_ids = array_values( array_unique( $course_ids ) );
		foreach ( $course_ids as $cid ) {
			SV_Enrollment::enroll( $recipient_id, $cid, 'gift', array( 'payment_status' => 'paid', 'enrolled_by' => $buyer_id ) );
			// SV_WooCommerce may have enrolled the recipient first (without the
			// extra fields); stamp payment_status/enrolled_by on the row.
			global $wpdb;
			$row = SV_Enrollment::get_enrollment( $recipient_id, $cid );
			if ( $row ) {
				$update = array();
				$formats = array();
				if ( SV_Enrollment::has_column( 'payment_status' ) && 'paid' !== (string) ( $row->payment_status ?? '' ) ) {
					$update['payment_status'] = 'paid';
					$formats[] = '%s';
				}
				if ( SV_Enrollment::has_column( 'enrolled_by' ) && (int) ( $row->enrolled_by ?? 0 ) !== $buyer_id ) {
					$update['enrolled_by'] = $buyer_id;
					$formats[] = '%d';
				}
				if ( $update ) {
					$wpdb->update( SV_DB::table( 'enrollments' ), $update, array( 'user_id' => $recipient_id, 'course_id' => $cid ), $formats, array( '%d', '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
			}
			// Bundle handler enrolled the buyer; a gift must not. Remove only
			// bundle-sourced buyer enrollments created by this order.
			if ( $buyer_id && $buyer_id !== $recipient_id ) {
				$buyer_row = SV_Enrollment::get_enrollment( $buyer_id, $cid );
				if ( $buyer_row && 'bundle' === (string) ( $buyer_row->source ?? '' ) && strtotime( $buyer_row->enrolled_at ) >= strtotime( $order->get_date_created()->date( 'Y-m-d H:i:s' ) ) - 300 ) {
					SV_Enrollment::unenroll( $buyer_id, $cid );
				}
			}
		}
		$order->update_meta_data( '_sv_gift_enrolled', $recipient_id );
		if ( ! $order->get_meta( '_sv_gift_email_sent' ) ) {
			self::send_gift_email( $order, $recipient_id, $course_ids );
			$order->update_meta_data( '_sv_gift_email_sent', 1 );
			$order->add_order_note( sprintf( __( 'Gift delivered: %s enrolled and emailed.', 'skillzversity-lms' ), $email ) );
		}
		$order->save();
	}

	private static function send_gift_email( $order, $recipient_id, $course_ids ) {
		$recipient = get_userdata( $recipient_id );
		if ( ! $recipient ) {
			return;
		}
		$buyer = $order->get_user_id() ? get_userdata( $order->get_user_id() ) : null;
		$buyer_name = $buyer ? $buyer->display_name : __( 'A friend', 'skillzversity-lms' );
		$message = (string) $order->get_meta( '_sv_gift_message' );
		$lines = array();
		$lines[] = sprintf( __( 'Hi %s,', 'skillzversity-lms' ), $recipient->display_name );
		$lines[] = '';
		$lines[] = sprintf( __( '%s gifted you learning on %s:', 'skillzversity-lms' ), $buyer_name, get_bloginfo( 'name' ) );
		foreach ( $course_ids as $cid ) {
			$lines[] = '• ' . get_the_title( $cid ) . ' — ' . get_permalink( $cid );
		}
		if ( '' !== trim( $message ) ) {
			$lines[] = '';
			$lines[] = __( 'Their message:', 'skillzversity-lms' );
			$lines[] = $message;
		}
		$lines[] = '';
		$lines[] = sprintf( __( 'Your course is ready in your dashboard: %s', 'skillzversity-lms' ), home_url( '/dashboard/' ) );
		$lines[] = '';
		$lines[] = __( 'Happy learning!', 'skillzversity-lms' );
		wp_mail( $recipient->user_email, sprintf( __( '%s gifted you a Skillzversity course', 'skillzversity-lms' ), $buyer_name ), implode( "\n", $lines ) );
		if ( $buyer ) {
			wp_mail(
				$buyer->user_email,
				__( 'Your gift was delivered', 'skillzversity-lms' ),
				sprintf( __( "Hi %1\$s,\n\nYour gift order #%2\$s was delivered to %3\$s and they are enrolled. Thanks for sharing the learning!\n\n— %4\$s", 'skillzversity-lms' ), $buyer->display_name, $order->get_order_number(), $recipient->user_email, get_bloginfo( 'name' ) )
			);
		}
	}

	/** Free-course gifting: enroll the recipient directly. */
	public static function gift_free_course() {
		if ( ! isset( $_POST['svr_gift_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['svr_gift_nonce'] ) ), 'svr_gift_free' ) ) {
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$course = get_post( $course_id );
		$back = $course ? get_permalink( $course ) : home_url( '/' );
		if ( ! self::setting_bool( 'course_gifting', false ) || ! $course || 'sv_course' !== $course->post_type || 'free' !== SV_Enrollment::price_type( $course_id ) ) {
			wp_safe_redirect( add_query_arg( 'sv_error', rawurlencode( __( 'Gifting is not available for this course.', 'skillzversity-lms' ) ), $back ) );
			exit;
		}
		$email = isset( $_POST['gift_email'] ) ? sanitize_email( wp_unslash( $_POST['gift_email'] ) ) : '';
		$name  = isset( $_POST['gift_name'] ) ? sanitize_text_field( wp_unslash( $_POST['gift_name'] ) ) : '';
		$message = isset( $_POST['gift_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['gift_message'] ) ) : '';
		if ( ! is_email( $email ) ) {
			wp_safe_redirect( add_query_arg( 'sv_error', rawurlencode( __( 'Please add a valid recipient email.', 'skillzversity-lms' ) ), $back ) );
			exit;
		}
		$recipient = get_user_by( 'email', $email );
		if ( $recipient ) {
			$recipient_id = (int) $recipient->ID;
		} else {
			$base = sanitize_user( current( explode( '@', $email ) ), true );
			$username = '' !== $base ? $base : 'student';
			$suffix = 1;
			while ( username_exists( $username ) ) {
				$suffix++;
				$username = $base . $suffix;
			}
			$recipient_id = wp_create_user( $username, wp_generate_password( 24, true, true ), $email );
			if ( is_wp_error( $recipient_id ) ) {
				wp_safe_redirect( add_query_arg( 'sv_error', rawurlencode( __( 'Could not create the recipient account.', 'skillzversity-lms' ) ), $back ) );
				exit;
			}
			if ( '' !== $name ) {
				wp_update_user( array( 'ID' => $recipient_id, 'display_name' => $name, 'first_name' => $name ) );
			}
			wp_new_user_notification( $recipient_id, null, 'user' );
		}
		$result = SV_Enrollment::enroll( $recipient_id, $course_id, 'gift', array( 'payment_status' => 'paid', 'enrolled_by' => get_current_user_id() ) );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( 'sv_error', rawurlencode( $result->get_error_message() ), $back ) );
			exit;
		}
		$buyer = wp_get_current_user();
		$body = sprintf( __( "Hi %1\$s,\n\n%2\$s gifted you \"%3\$s\" on %4\$s.\n%5\$s\nStart learning: %6\$s\n\nHappy learning!", 'skillzversity-lms' ),
			get_userdata( $recipient_id )->display_name,
			$buyer && $buyer->ID ? $buyer->display_name : __( 'A friend', 'skillzversity-lms' ),
			$course->post_title,
			get_bloginfo( 'name' ),
			'' !== trim( $message ) ? "\n" . $message . "\n" : '',
			get_permalink( $course )
		);
		wp_mail( $email, __( 'A Skillzversity course was gifted to you', 'skillzversity-lms' ), $body );
		wp_safe_redirect( add_query_arg( 'sv_gift_sent', 1, $back ) );
		exit;
	}

	// ---------------------------------------------------------------------
	// Cart validation: purchase options + prerequisites
	// ---------------------------------------------------------------------

	public static function cart_validation( $passed, $product_id, $quantity ) {
		if ( ! $passed ) {
			return $passed;
		}
		$course_id = SV_Enrollment::course_for_product( $product_id );
		if ( ! $course_id ) {
			return $passed;
		}
		$user_id = get_current_user_id();
		$option = self::purchase_option( $course_id );
		if ( 'subscription' === $option ) {
			wc_add_notice( __( 'This course is available with a subscription plan only. Choose a plan to get access.', 'skillzversity-lms' ), 'error' );
			return false;
		}
		if ( 'membership-only' === $option ) {
			if ( $user_id && self::has_active_membership( $user_id, $course_id ) ) {
				wc_add_notice( __( 'Your membership already includes this course — no purchase needed.', 'skillzversity-lms' ), 'error' );
			} else {
				wc_add_notice( sprintf( __( 'This course is included with a membership plan. <a href="%s">View membership plans</a>', 'skillzversity-lms' ), esc_url( self::pricing_url() ) ), 'error' );
			}
			return false;
		}
		// Prerequisites: logged-in buyers must complete them before buying.
		$is_gift = ! empty( $_REQUEST['sv_gift'] ) || self::cart_has_gift(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( $user_id && ! $is_gift && self::prerequisites( $course_id ) && ! user_can( $user_id, 'manage_options' ) ) {
			$status = self::prereq_status( $user_id, $course_id );
			if ( ! $status['complete'] ) {
				$titles = array();
				foreach ( $status['missing'] as $pid ) {
					$titles[] = get_the_title( $pid );
				}
				wc_add_notice( sprintf( __( 'Please complete the prerequisite course(s) first: %s', 'skillzversity-lms' ), implode( ', ', $titles ) ), 'error' );
				return false;
			}
		}
		return $passed;
	}

	// ---------------------------------------------------------------------
	// Calendar
	// ---------------------------------------------------------------------

	public static function filter_dashboard_extras( $output, $tag, $attr = array(), $m = array() ) {
		if ( ! in_array( $tag, array( 'sv_dashboard', 'sv_p2_dashboard_extras' ), true ) ) {
			return $output;
		}
		if ( ! self::addon( 'calendar' ) || ! is_user_logged_in() ) {
			return $output;
		}
		$url = self::calendar_url();
		if ( ! $url ) {
			return $output;
		}
		$output .= '<p class="sv-calendar-link"><a class="sv-btn sv-btn--ghost" href="' . esc_url( $url ) . '">' . esc_html__( 'My Calendar — live sessions & deadlines', 'skillzversity-lms' ) . '</a></p>';
		return $output;
	}

	/** Events for a user in a month: live sessions, assignment deadlines, drip unlocks. */
	public static function calendar_events( $user_id, $year, $month ) {
		$events = array(); // 'Y-m-d' => list of [label, url, type]
		$enrollments = SV_Enrollment::my_courses( $user_id );
		if ( ! $enrollments ) {
			return $events;
		}
		$course_ids = array();
		$enrolled_at = array();
		foreach ( $enrollments as $row ) {
			if ( in_array( (string) $row->status, array( 'active', 'completed' ), true ) ) {
				$course_ids[] = (int) $row->course_id;
				$enrolled_at[ (int) $row->course_id ] = strtotime( $row->enrolled_at );
			}
		}
		if ( ! $course_ids ) {
			return $events;
		}
		$month_start = strtotime( sprintf( '%04d-%02d-01 00:00:00', $year, $month ) );
		$month_end = strtotime( 'first day of next month', $month_start );

		// Live sessions.
		global $wpdb;
		$table = SV_DB::table( 'live_sessions' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$placeholders = implode( ',', array_fill( 0, count( $course_ids ), '%d' ) );
			$sessions = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
				"SELECT * FROM {$table} WHERE course_id IN ({$placeholders}) AND starts_at >= %s AND starts_at < %s ORDER BY starts_at ASC",
				array_merge( $course_ids, array( gmdate( 'Y-m-d H:i:s', $month_start ), gmdate( 'Y-m-d H:i:s', $month_end ) ) )
			) );
			foreach ( (array) $sessions as $s ) {
				$day = gmdate( 'Y-m-d', strtotime( $s->starts_at ) );
				$events[ $day ][] = array(
					'type'  => 'live',
					'label' => sprintf( __( 'Live: %1$s (%2$s)', 'skillzversity-lms' ), $s->title, get_the_title( $s->course_id ) ),
					'url'   => SV_LMS::learn_url( $s->course_id ),
					'time'  => date_i18n( get_option( 'time_format' ), strtotime( $s->starts_at ) ),
				);
			}
		}

		// Assignment deadlines + drip unlocks per enrolled course.
		foreach ( $course_ids as $cid ) {
			foreach ( SV_CPT::get_curriculum( $cid ) as $topic ) {
				foreach ( $topic['items'] as $item ) {
					$item_id = (int) $item['id'];
					// Assignment deadline: fixed due date, else enrolled_at + deadline days.
					$due = (string) get_post_meta( $item_id, '_sv_p2_assign_due', true );
					$due_ts = $due ? strtotime( $due ) : 0;
					if ( ! $due_ts ) {
						$days = (int) get_post_meta( $item_id, '_sv_assignment_deadline_days', true );
						if ( ! $days ) {
							$days = (int) get_post_meta( $item_id, '_sv_assign_deadline_days', true );
						}
						if ( $days && isset( $enrolled_at[ $cid ] ) ) {
							$due_ts = $enrolled_at[ $cid ] + $days * DAY_IN_SECONDS;
						}
					}
					if ( $due_ts && $due_ts >= $month_start && $due_ts < $month_end && 'assignment' === $item['type'] ) {
						$day = gmdate( 'Y-m-d', $due_ts );
						$events[ $day ][] = array(
							'type'  => 'assignment',
							'label' => sprintf( __( 'Assignment due: %1$s (%2$s)', 'skillzversity-lms' ), get_the_title( $item_id ), get_the_title( $cid ) ),
							'url'   => SV_LMS::learn_url( $cid ),
							'time'  => '',
						);
					}
					// Drip unlocks.
					if ( self::addon( 'content_drip' ) && class_exists( 'SV_P2_Drip' ) ) {
						$unlock = SV_P2_Drip::unlock_at( $user_id, $item_id );
						if ( $unlock && $unlock >= $month_start && $unlock < $month_end ) {
							$day = gmdate( 'Y-m-d', $unlock );
							$events[ $day ][] = array(
								'type'  => 'drip',
								'label' => sprintf( __( 'Unlocks: %1$s (%2$s)', 'skillzversity-lms' ), get_the_title( $item_id ), get_the_title( $cid ) ),
								'url'   => SV_LMS::learn_url( $cid ),
								'time'  => '',
							);
						}
					}
				}
			}
		}
		return $events;
	}

	public static function calendar_shortcode( $atts ) {
		if ( ! self::addon( 'calendar' ) ) {
			return '<p>' . esc_html__( 'The calendar is currently disabled.', 'skillzversity-lms' ) . '</p>';
		}
		if ( ! is_user_logged_in() ) {
			return '<p>' . esc_html__( 'Please log in to see your calendar.', 'skillzversity-lms' ) . ' <a href="' . esc_url( wp_login_url( get_permalink() ) ) . '">' . esc_html__( 'Log in', 'skillzversity-lms' ) . '</a></p>';
		}
		$month_param = isset( $_GET['sv_cal'] ) ? sanitize_text_field( wp_unslash( $_GET['sv_cal'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( preg_match( '/^(\d{4})-(\d{2})$/', $month_param, $mm ) ) {
			$year = (int) $mm[1];
			$month = max( 1, min( 12, (int) $mm[2] ) );
		} else {
			$year = (int) gmdate( 'Y' );
			$month = (int) gmdate( 'n' );
		}
		$user_id = get_current_user_id();
		$events = self::calendar_events( $user_id, $year, $month );
		$first = strtotime( sprintf( '%04d-%02d-01', $year, $month ) );
		$days_in_month = (int) gmdate( 't', $first );
		$start_weekday = (int) gmdate( 'w', $first ); // 0 = Sunday
		$prev = gmdate( 'Y-m', strtotime( '-1 month', $first ) );
		$next = gmdate( 'Y-m', strtotime( '+1 month', $first ) );
		$today = gmdate( 'Y-m-d' );

		ob_start();
		?>
		<div class="sv-calendar">
			<div class="sv-calendar__nav">
				<a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( add_query_arg( 'sv_cal', $prev ) ); ?>">&larr; <?php esc_html_e( 'Previous', 'skillzversity-lms' ); ?></a>
				<h2><?php echo esc_html( date_i18n( 'F Y', $first ) ); ?></h2>
				<a class="sv-btn sv-btn--ghost sv-btn--sm" href="<?php echo esc_url( add_query_arg( 'sv_cal', $next ) ); ?>"><?php esc_html_e( 'Next', 'skillzversity-lms' ); ?> &rarr;</a>
			</div>
			<table class="sv-calendar__grid">
				<thead><tr>
					<?php foreach ( array( 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ) as $dow ) : ?>
						<th><?php echo esc_html( $dow ); ?></th>
					<?php endforeach; ?>
				</tr></thead>
				<tbody>
				<?php
				$cell = 0;
				echo '<tr>';
				for ( $i = 0; $i < $start_weekday; $i++ ) {
					echo '<td class="is-empty"></td>';
					$cell++;
				}
				for ( $day = 1; $day <= $days_in_month; $day++ ) {
					$date = sprintf( '%04d-%02d-%02d', $year, $month, $day );
					echo '<td class="' . ( $date === $today ? 'is-today' : '' ) . '"><span class="sv-calendar__day">' . esc_html( $day ) . '</span>';
					foreach ( $events[ $date ] ?? array() as $event ) {
						echo '<a class="sv-calendar__event sv-calendar__event--' . esc_attr( $event['type'] ) . '" href="' . esc_url( $event['url'] ) . '">' . ( $event['time'] ? esc_html( $event['time'] . ' ' ) : '' ) . esc_html( $event['label'] ) . '</a>';
					}
					echo '</td>';
					$cell++;
					if ( 0 === $cell % 7 && $day < $days_in_month ) {
						echo '</tr><tr>';
					}
				}
				while ( 0 !== $cell % 7 ) {
					echo '<td class="is-empty"></td>';
					$cell++;
				}
				echo '</tr>';
				?>
				</tbody>
			</table>
			<?php if ( ! $events ) : ?>
				<p class="sv-calendar__empty"><?php esc_html_e( 'Nothing scheduled this month. Live sessions, assignment deadlines and lesson unlocks from your courses will appear here.', 'skillzversity-lms' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}
}
