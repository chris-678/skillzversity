<?php
/**
 * Phase 2 (Workstream C): Tools, Addons registry and expanded Settings.
 *
 * Provides the shared helpers other Phase 2 modules rely on:
 *  - SV_P2_Tools::addon_enabled( $key )  — feature toggles (option sv_addons)
 *  - SV_P2_Tools::format_money( $amount ) — currency display per settings
 *  - SV_P2_Tools::setting( $key, $default ) — sv_p2_* option reader
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SV_P2_Tools {

	private static $registered = false;

	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;

		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_action( 'admin_post_sv_p2_export_course', array( __CLASS__, 'handle_export_course' ) );
		add_action( 'admin_post_sv_p2_import_course', array( __CLASS__, 'handle_import_course' ) );
		add_action( 'admin_post_sv_p2_import_enrollments', array( __CLASS__, 'handle_import_enrollments' ) );
		add_action( 'admin_post_sv_p2_flush_cache', array( __CLASS__, 'handle_flush_cache' ) );
		add_action( 'admin_post_sv_p2_delete_orphans', array( __CLASS__, 'handle_delete_orphans' ) );
		add_action( 'admin_post_sv_p2_save_addons', array( __CLASS__, 'handle_save_addons' ) );
		add_action( 'admin_post_sv_p2_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_post_sv_p2_migrate_tutor_history', array( __CLASS__, 'handle_migrate_tutor_history' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
	}

	// ---------------------------------------------------------------------
	// Shared helpers
	// ---------------------------------------------------------------------

	/** Read an sv_p2_* option with a default. */
	public static function setting( $key, $default = '' ) {
		return get_option( 'sv_p2_' . $key, $default );
	}

	/**
	 * Addon registry: feature modules other workstreams build, plus notes
	 * for plugin-backed features. 'plugin' is a plugin basename fragment
	 * used for active detection when the feature ships as its own plugin.
	 */
	public static function addons_registry() {
		return array(
			'announcements' => array(
				'label'       => __( 'Announcements', 'skillzversity-lms' ),
				'description' => __( 'Course announcements with email notifications to enrolled students.', 'skillzversity-lms' ),
				'plugin'      => '',
			),
			'assignments'   => array(
				'label'       => __( 'Assignments', 'skillzversity-lms' ),
				'description' => __( 'Student assignment submissions and grading.', 'skillzversity-lms' ),
				'plugin'      => '',
			),
			'qa'            => array(
				'label'       => __( 'Q&A', 'skillzversity-lms' ),
				'description' => __( 'Course questions and answers between students and instructors.', 'skillzversity-lms' ),
				'plugin'      => '',
			),
			'reviews'       => array(
				'label'       => __( 'Reviews', 'skillzversity-lms' ),
				'description' => __( 'Student course reviews and ratings.', 'skillzversity-lms' ),
				'plugin'      => '',
			),
			'live_sessions' => array(
				'label'       => __( 'Live sessions', 'skillzversity-lms' ),
				'description' => __( 'Scheduled live classes attached to courses.', 'skillzversity-lms' ),
				'plugin'      => '',
			),
			'subscriptions' => array(
				'label'       => __( 'Subscriptions', 'skillzversity-lms' ),
				'description' => __( 'Recurring-access course subscriptions.', 'skillzversity-lms' ),
				'plugin'      => '',
			),
			'bundles'       => array(
				'label'       => __( 'Course bundles', 'skillzversity-lms' ),
				'description' => __( 'Sell multiple courses as a single bundle product.', 'skillzversity-lms' ),
				'plugin'      => '',
			),
			'social_auth'   => array(
				'label'       => __( 'Social login (Google / Facebook)', 'skillzversity-lms' ),
				'description' => __( 'Provided by the sv-social-auth plugin. Managed there; this toggle is informational.', 'skillzversity-lms' ),
				'plugin'      => 'sv-social-auth',
			),
		);
	}

	/**
	 * Whether a Phase 2 feature module is enabled. Feature classes should
	 * gate their hooks/UI on this helper. Defaults to enabled; the Addons
	 * screen (and the Settings master toggles) write option sv_addons.
	 */
	public static function addon_enabled( $key ) {
		$addons = get_option( 'sv_addons', array() );
		if ( ! is_array( $addons ) || ! array_key_exists( $key, $addons ) ) {
			return true;
		}
		return ! empty( $addons[ $key ] );
	}

	/** Format a money amount honouring the currency-position setting. */
	public static function format_money( $amount ) {
		$amount = (float) $amount;
		$symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : '$';
		$number = number_format_i18n( $amount, 2 );
		$pos    = (string) self::setting( 'currency_position', 'left' );
		switch ( $pos ) {
			case 'right':
				return $number . $symbol;
			case 'right_space':
				return $number . ' ' . $symbol;
			case 'left_space':
				return $symbol . ' ' . $number;
			case 'left':
			default:
				return $symbol . $number;
		}
	}

	/** Default instructor commission percent (settings, fallback 50). */
	public static function default_commission() {
		$value = (float) self::setting( 'commission_default', 50 );
		return max( 0, min( 100, $value ) );
	}

	/** Minimum withdrawal amount (settings, fallback 50). */
	public static function min_withdrawal() {
		return max( 0, (float) self::setting( 'min_withdrawal', 50 ) );
	}

	/** Whether a table exists (full table name). */
	public static function table_exists( $table ) {
		global $wpdb;
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $found === $table;
	}

	// ---------------------------------------------------------------------
	// Admin menu + notices
	// ---------------------------------------------------------------------

	public static function menu() {
		add_submenu_page( 'skillzversity-lms', __( 'Tools', 'skillzversity-lms' ), __( 'Tools', 'skillzversity-lms' ), 'manage_options', 'sv-p2-tools', array( __CLASS__, 'page_tools' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Addons', 'skillzversity-lms' ), __( 'Addons', 'skillzversity-lms' ), 'manage_options', 'sv-p2-addons', array( __CLASS__, 'page_addons' ) );
		add_submenu_page( 'skillzversity-lms', __( 'Settings — Phase 2', 'skillzversity-lms' ), __( 'Settings — Phase 2', 'skillzversity-lms' ), 'manage_options', 'sv-p2-settings', array( __CLASS__, 'page_settings' ) );
	}

	public static function admin_notices() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || strpos( (string) $screen->id, 'sv-p2' ) === false ) {
			return;
		}
		$notice = get_transient( 'sv_p2_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'sv_p2_notice_' . get_current_user_id() );
			$type = ! empty( $notice['error'] ) ? 'notice-error' : 'notice-success';
			printf( '<div class="notice %s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $notice['message'] ) );
		}
	}

	private static function set_notice( $message, $error = false ) {
		set_transient( 'sv_p2_notice_' . get_current_user_id(), array( 'message' => $message, 'error' => $error ), 120 );
	}

	private static function guard( $nonce_action, $nonce_field = '_wpnonce' ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		if ( ! isset( $_REQUEST[ $nonce_field ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_REQUEST[ $nonce_field ] ) ), $nonce_action ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			wp_die( esc_html__( 'Security check failed.', 'skillzversity-lms' ) );
		}
	}

	private static function back( $page ) {
		wp_safe_redirect( admin_url( 'admin.php?page=' . $page ) );
		exit;
	}

	// ---------------------------------------------------------------------
	// Tools page
	// ---------------------------------------------------------------------

	public static function page_tools() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$courses = get_posts( array(
			'post_type'      => 'sv_course',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		) );
		$orphans = self::find_orphans();
		?>
		<div class="wrap sv-p2">
			<h1><?php esc_html_e( 'Skillzversity LMS — Tools', 'skillzversity-lms' ); ?></h1>

			<h2><?php esc_html_e( 'Export a course (JSON)', 'skillzversity-lms' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sv_p2_export_course">
				<?php wp_nonce_field( 'sv_p2_export_course' ); ?>
				<select name="course_id" required>
					<option value=""><?php esc_html_e( '— Select a course —', 'skillzversity-lms' ); ?></option>
					<?php foreach ( $courses as $course ) : ?>
						<option value="<?php echo esc_attr( $course->ID ); ?>"><?php echo esc_html( $course->post_title . ' (' . $course->post_status . ')' ); ?></option>
					<?php endforeach; ?>
				</select>
				<?php submit_button( __( 'Download JSON', 'skillzversity-lms' ), 'secondary', 'submit', false ); ?>
				<p class="description"><?php esc_html_e( 'Includes the course, its full curriculum, lessons and quiz questions.', 'skillzversity-lms' ); ?></p>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Import a course (JSON)', 'skillzversity-lms' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="sv_p2_import_course">
				<?php wp_nonce_field( 'sv_p2_import_course' ); ?>
				<input type="file" name="course_json" accept=".json,application/json" required>
				<?php submit_button( __( 'Import as draft course', 'skillzversity-lms' ), 'secondary', 'submit', false ); ?>
				<p class="description"><?php esc_html_e( 'The imported course is created as a draft with new lessons and quizzes. Review it, then publish.', 'skillzversity-lms' ); ?></p>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Import enrollments (CSV)', 'skillzversity-lms' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="sv_p2_import_enrollments">
				<?php wp_nonce_field( 'sv_p2_import_enrollments' ); ?>
				<input type="file" name="enrollments_csv" accept=".csv,text/csv" required>
				<?php submit_button( __( 'Import enrollments', 'skillzversity-lms' ), 'secondary', 'submit', false ); ?>
				<p class="description"><?php esc_html_e( 'CSV columns: email,course_slug — one enrollment per row. A header row is optional. Users must already have accounts.', 'skillzversity-lms' ); ?></p>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Cache', 'skillzversity-lms' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sv_p2_flush_cache">
				<?php wp_nonce_field( 'sv_p2_flush_cache' ); ?>
				<?php submit_button( __( 'Flush LMS caches', 'skillzversity-lms' ), 'secondary', 'submit', false ); ?>
				<p class="description"><?php esc_html_e( 'Clears LMS report transients and flushes the object cache.', 'skillzversity-lms' ); ?></p>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Orphan lessons & quizzes', 'skillzversity-lms' ); ?></h2>
			<?php if ( empty( $orphans ) ) : ?>
				<p><?php esc_html_e( 'No orphan lessons or quizzes found. Every item belongs to a course curriculum.', 'skillzversity-lms' ); ?></p>
			<?php else : ?>
				<p><?php echo esc_html( sprintf( __( '%d item(s) are not part of any course curriculum (or point at a missing course). Deleting is permanent — tick the confirmation box to proceed.', 'skillzversity-lms' ), count( $orphans ) ) ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('<?php echo esc_js( __( 'Permanently delete the selected orphan items?', 'skillzversity-lms' ) ); ?>');">
					<input type="hidden" name="action" value="sv_p2_delete_orphans">
					<?php wp_nonce_field( 'sv_p2_delete_orphans' ); ?>
					<table class="widefat striped">
						<thead><tr>
							<th style="width:32px"><span class="screen-reader-text"><?php esc_html_e( 'Select', 'skillzversity-lms' ); ?></span></th>
							<th><?php esc_html_e( 'Title', 'skillzversity-lms' ); ?></th>
							<th><?php esc_html_e( 'Type', 'skillzversity-lms' ); ?></th>
							<th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th>
							<th><?php esc_html_e( 'Reason', 'skillzversity-lms' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $orphans as $orphan ) : ?>
							<tr>
								<td><input type="checkbox" name="orphan_ids[]" value="<?php echo esc_attr( $orphan['id'] ); ?>"></td>
								<td><?php echo esc_html( $orphan['title'] ); ?> <span class="description">#<?php echo esc_html( $orphan['id'] ); ?></span></td>
								<td><?php echo esc_html( $orphan['type'] ); ?></td>
								<td><?php echo esc_html( $orphan['status'] ); ?></td>
								<td><?php echo esc_html( $orphan['reason'] ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					<p><label><input type="checkbox" name="confirm_delete" value="1" required> <?php esc_html_e( 'I understand these items will be permanently deleted.', 'skillzversity-lms' ); ?></label></p>
					<?php submit_button( __( 'Delete selected orphans', 'skillzversity-lms' ), 'delete' ); ?>
				</form>
			<?php endif; ?>

			<hr>
			<h2><?php esc_html_e( 'Tutor history migration (earnings, withdrawals, quiz attempts)', 'skillzversity-lms' ); ?></h2>
			<p><?php esc_html_e( 'Imports a read-only JSON export from the live Tutor site into the SV ledger: instructor earnings become opening balances, withdraw requests keep their status, and quiz attempts are carried over so the gradebook reconciles with Tutor. Safe to re-run. CLI equivalent: wp sv p2-migrate-tutor-history --file=export.json', 'skillzversity-lms' ); ?></p>
			<?php
			global $wpdb;
			$earnings_table = SV_DB::table( 'earnings' );
			$opening_rows   = self::table_exists( $earnings_table ) ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$earnings_table} WHERE source = 'tutor_opening'" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			?>
			<p><?php echo esc_html( sprintf( __( 'Opening-balance rows currently in the ledger: %d', 'skillzversity-lms' ), $opening_rows ) ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
				<input type="hidden" name="action" value="sv_p2_migrate_tutor_history">
				<?php wp_nonce_field( 'sv_p2_migrate_tutor_history' ); ?>
				<input type="file" name="tutor_history_json" accept=".json,application/json" required>
				<?php submit_button( __( 'Run Tutor history migration', 'skillzversity-lms' ), 'secondary', 'submit', false ); ?>
			</form>

			<hr>
			<h2><?php esc_html_e( 'Live swap checklist (monetization flip)', 'skillzversity-lms' ); ?></h2>
			<p><?php esc_html_e( 'The verified sequence for moving live from Tutor native checkout to WooCommerce + Paystack. Work top to bottom; do not retire Tutor until a test order completes end to end and Chris confirms a real sale on the new path.', 'skillzversity-lms' ); ?></p>
			<?php self::render_swap_checklist(); ?>

			<hr>
			<h2><?php esc_html_e( 'System status', 'skillzversity-lms' ); ?></h2>
			<?php self::render_system_status(); ?>
		</div>
		<?php
	}

	private static function render_system_status() {
		global $wpdb;
		$theme = wp_get_theme();
		$rows  = array(
			__( 'WordPress', 'skillzversity-lms' )          => get_bloginfo( 'version' ),
			__( 'PHP', 'skillzversity-lms' )                => PHP_VERSION,
			__( 'Skillzversity LMS', 'skillzversity-lms' )  => defined( 'SV_LMS_VERSION' ) ? SV_LMS_VERSION : '—',
			__( 'WooCommerce', 'skillzversity-lms' )        => defined( 'WC_VERSION' ) ? WC_VERSION : __( 'not active', 'skillzversity-lms' ),
			__( 'Theme', 'skillzversity-lms' )              => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
			__( 'Persistent object cache', 'skillzversity-lms' ) => wp_using_ext_object_cache() ? __( 'yes (external)', 'skillzversity-lms' ) : __( 'no (per-request only)', 'skillzversity-lms' ),
			__( 'GD extension (PDF logo)', 'skillzversity-lms' ) => extension_loaded( 'gd' ) ? __( 'available', 'skillzversity-lms' ) : __( 'missing — PDF falls back to text wordmark', 'skillzversity-lms' ),
		);
		?>
		<table class="widefat striped" style="max-width:760px">
			<tbody>
			<?php foreach ( $rows as $label => $value ) : ?>
				<tr><th style="width:260px"><?php echo esc_html( $label ); ?></th><td><?php echo esc_html( $value ); ?></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<h3><?php esc_html_e( 'LMS table row counts', 'skillzversity-lms' ); ?></h3>
		<table class="widefat striped" style="max-width:760px">
			<thead><tr><th><?php esc_html_e( 'Table', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Rows', 'skillzversity-lms' ); ?></th></tr></thead>
			<tbody>
			<?php
			$tables = array( 'enrollments', 'progress', 'quiz_attempts', 'certificates', 'instructor_applications', 'earnings', 'withdrawals' );
			foreach ( $tables as $short ) :
				$table = SV_DB::table( $short );
				$count = self::table_exists( $table ) ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				?>
				<tr><td><code><?php echo esc_html( $table ); ?></code></td><td><?php echo null === $count ? esc_html__( 'table missing', 'skillzversity-lms' ) : esc_html( number_format_i18n( $count ) ); ?></td></tr>
			<?php endforeach; ?>
			<?php foreach ( array( 'sv_course', 'sv_lesson', 'sv_quiz' ) as $type ) : ?>
				<tr><td><code><?php echo esc_html( $type ); ?></code></td><td><?php echo esc_html( number_format_i18n( (int) wp_count_posts( $type )->publish ) ); ?> <?php esc_html_e( 'published', 'skillzversity-lms' ); ?></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	// ---------------------------------------------------------------------
	// Course export / import
	// ---------------------------------------------------------------------

	public static function build_course_export( $course_id ) {
		$course = get_post( $course_id );
		if ( ! $course || 'sv_course' !== $course->post_type ) {
			return null;
		}
		$categories = wp_get_post_terms( $course_id, 'sv_course_category', array( 'fields' => 'names' ) );
		$curriculum = array();
		foreach ( SV_CPT::get_curriculum( $course_id ) as $topic ) {
			$items = array();
			foreach ( $topic['items'] as $item ) {
				$post = get_post( $item['id'] );
				if ( ! $post ) {
					continue;
				}
				if ( 'quiz' === $item['type'] ) {
					$items[] = array(
						'type'         => 'quiz',
						'title'        => $post->post_title,
						'content'      => $post->post_content,
						'pass_percent' => (int) get_post_meta( $post->ID, '_sv_pass_percent', true ),
						'questions'    => SV_CPT::get_questions( $post->ID ),
					);
				} else {
					$items[] = array(
						'type'        => 'lesson',
						'title'       => $post->post_title,
						'content'     => $post->post_content,
						'lesson_type' => get_post_meta( $post->ID, '_sv_lesson_type', true ) ?: 'video',
						'video_url'   => get_post_meta( $post->ID, '_sv_video_url', true ),
						'duration'    => (int) get_post_meta( $post->ID, '_sv_duration', true ),
					);
				}
			}
			$curriculum[] = array( 'title' => $topic['title'], 'items' => $items );
		}
		return array(
			'sv_export_version' => 1,
			'exported_at'       => current_time( 'mysql' ),
			'source'            => home_url( '/' ),
			'course'            => array(
				'title'          => $course->post_title,
				'slug'           => $course->post_name,
				'content'        => $course->post_content,
				'excerpt'        => $course->post_excerpt,
				'price_type'     => get_post_meta( $course_id, '_sv_price_type', true ) ?: 'free',
				'level'          => get_post_meta( $course_id, '_sv_level', true ) ?: 'beginner',
				'short_desc'     => get_post_meta( $course_id, '_sv_short_desc', true ),
				'what_you_learn' => get_post_meta( $course_id, '_sv_what_you_learn', true ),
				'categories'     => is_wp_error( $categories ) ? array() : $categories,
			),
			'curriculum'        => $curriculum,
		);
	}

	public static function handle_export_course() {
		self::guard( 'sv_p2_export_course' );
		$course_id = isset( $_POST['course_id'] ) ? absint( $_POST['course_id'] ) : 0;
		$export    = self::build_course_export( $course_id );
		if ( ! $export ) {
			self::set_notice( __( 'Course not found.', 'skillzversity-lms' ), true );
			self::back( 'sv-p2-tools' );
		}
		$filename = 'sv-course-' . sanitize_file_name( $export['course']['slug'] ?: (string) $course_id ) . '.json';
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		echo wp_json_encode( $export, JSON_PRETTY_PRINT ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	/** Import a decoded export array. Returns new course ID or WP_Error. */
	public static function import_course_data( $data ) {
		if ( ! is_array( $data ) || empty( $data['course']['title'] ) ) {
			return new WP_Error( 'sv_p2_bad_import', __( 'Invalid course export file.', 'skillzversity-lms' ) );
		}
		$c         = $data['course'];
		$course_id = wp_insert_post( array(
			'post_type'    => 'sv_course',
			'post_status'  => 'draft',
			'post_title'   => sanitize_text_field( $c['title'] ),
			'post_content' => wp_kses_post( $c['content'] ?? '' ),
			'post_excerpt' => sanitize_textarea_field( $c['excerpt'] ?? '' ),
			'post_author'  => get_current_user_id(),
		), true );
		if ( is_wp_error( $course_id ) ) {
			return $course_id;
		}
		update_post_meta( $course_id, '_sv_price_type', ( ( $c['price_type'] ?? 'free' ) === 'paid' ) ? 'paid' : 'free' );
		update_post_meta( $course_id, '_sv_level', sanitize_key( $c['level'] ?? 'beginner' ) );
		update_post_meta( $course_id, '_sv_short_desc', sanitize_textarea_field( $c['short_desc'] ?? '' ) );
		update_post_meta( $course_id, '_sv_what_you_learn', sanitize_textarea_field( $c['what_you_learn'] ?? '' ) );
		update_post_meta( $course_id, '_sv_instructor_id', get_current_user_id() );

		if ( ! empty( $c['categories'] ) && taxonomy_exists( 'sv_course_category' ) ) {
			$term_ids = array();
			foreach ( (array) $c['categories'] as $name ) {
				$name = sanitize_text_field( $name );
				if ( '' === $name ) {
					continue;
				}
				$term = term_exists( $name, 'sv_course_category' );
				if ( ! $term ) {
					$term = wp_insert_term( $name, 'sv_course_category' );
				}
				if ( ! is_wp_error( $term ) ) {
					$term_ids[] = (int) ( is_array( $term ) ? $term['term_id'] : $term );
				}
			}
			if ( $term_ids ) {
				wp_set_post_terms( $course_id, $term_ids, 'sv_course_category' );
			}
		}

		$curriculum = array();
		foreach ( (array) ( $data['curriculum'] ?? array() ) as $topic ) {
			$items = array();
			foreach ( (array) ( $topic['items'] ?? array() ) as $item ) {
				$type    = ( ( $item['type'] ?? 'lesson' ) === 'quiz' ) ? 'quiz' : 'lesson';
				$item_id = wp_insert_post( array(
					'post_type'    => 'quiz' === $type ? 'sv_quiz' : 'sv_lesson',
					'post_status'  => 'publish',
					'post_title'   => sanitize_text_field( $item['title'] ?? '' ),
					'post_content' => wp_kses_post( $item['content'] ?? '' ),
					'post_author'  => get_current_user_id(),
				), true );
				if ( is_wp_error( $item_id ) ) {
					continue;
				}
				if ( 'quiz' === $type ) {
					$pass = absint( $item['pass_percent'] ?? 70 );
					update_post_meta( $item_id, '_sv_pass_percent', max( 1, min( 100, $pass ) ) );
					$clean = SV_CPT::sanitize_questions( is_array( $item['questions'] ?? null ) ? $item['questions'] : array() );
					update_post_meta( $item_id, '_sv_questions', wp_json_encode( $clean ) );
				} else {
					update_post_meta( $item_id, '_sv_lesson_type', ( ( $item['lesson_type'] ?? 'video' ) === 'text' ) ? 'text' : 'video' );
					update_post_meta( $item_id, '_sv_video_url', esc_url_raw( $item['video_url'] ?? '' ) );
					update_post_meta( $item_id, '_sv_duration', absint( $item['duration'] ?? 0 ) );
				}
				$items[] = array( 'type' => $type, 'id' => $item_id );
			}
			$curriculum[] = array(
				'id'    => wp_generate_uuid4(),
				'title' => sanitize_text_field( $topic['title'] ?? '' ),
				'items' => $items,
			);
		}
		SV_CPT::save_curriculum( $course_id, $curriculum );
		return $course_id;
	}

	public static function handle_import_course() {
		self::guard( 'sv_p2_import_course' );
		if ( empty( $_FILES['course_json']['tmp_name'] ) || ! is_uploaded_file( $_FILES['course_json']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			self::set_notice( __( 'No JSON file uploaded.', 'skillzversity-lms' ), true );
			self::back( 'sv-p2-tools' );
		}
		$size = isset( $_FILES['course_json']['size'] ) ? absint( $_FILES['course_json']['size'] ) : 0;
		if ( $size > 10 * MB_IN_BYTES ) {
			self::set_notice( __( 'File is larger than 10 MB.', 'skillzversity-lms' ), true );
			self::back( 'sv-p2-tools' );
		}
		$raw  = file_get_contents( $_FILES['course_json']['tmp_name'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$data = json_decode( (string) $raw, true );
		if ( ! is_array( $data ) ) {
			self::set_notice( __( 'That file is not valid JSON.', 'skillzversity-lms' ), true );
			self::back( 'sv-p2-tools' );
		}
		$result = self::import_course_data( $data );
		if ( is_wp_error( $result ) ) {
			self::set_notice( $result->get_error_message(), true );
		} else {
			self::set_notice( sprintf( __( 'Course imported as draft: "%s". Review and publish it from Courses.', 'skillzversity-lms' ), get_the_title( $result ) ) );
		}
		self::back( 'sv-p2-tools' );
	}

	// ---------------------------------------------------------------------
	// Enrollment CSV import
	// ---------------------------------------------------------------------

	public static function handle_import_enrollments() {
		self::guard( 'sv_p2_import_enrollments' );
		if ( empty( $_FILES['enrollments_csv']['tmp_name'] ) || ! is_uploaded_file( $_FILES['enrollments_csv']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			self::set_notice( __( 'No CSV file uploaded.', 'skillzversity-lms' ), true );
			self::back( 'sv-p2-tools' );
		}
		$handle = fopen( $_FILES['enrollments_csv']['tmp_name'], 'r' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput,WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			self::set_notice( __( 'Could not read the CSV file.', 'skillzversity-lms' ), true );
			self::back( 'sv-p2-tools' );
		}
		$enrolled = 0;
		$skipped  = 0;
		$first    = true;
		$course_cache = array();
		while ( false !== ( $row = fgetcsv( $handle ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fgetcsv
			if ( count( $row ) < 2 ) {
				continue;
			}
			$email = sanitize_email( trim( (string) $row[0] ) );
			$slug  = sanitize_title( trim( (string) $row[1] ) );
			if ( $first && ( 'email' === strtolower( trim( (string) $row[0] ) ) || ! is_email( $email ) ) ) {
				$first = false;
				continue; // Header row.
			}
			$first = false;
			if ( ! is_email( $email ) || '' === $slug ) {
				$skipped++;
				continue;
			}
			$user = get_user_by( 'email', $email );
			if ( ! $user ) {
				$skipped++;
				continue;
			}
			if ( ! isset( $course_cache[ $slug ] ) ) {
				$found = get_page_by_path( $slug, OBJECT, 'sv_course' );
				$course_cache[ $slug ] = $found ? $found->ID : 0;
			}
			if ( ! $course_cache[ $slug ] ) {
				$skipped++;
				continue;
			}
			$result = SV_Enrollment::enroll( $user->ID, $course_cache[ $slug ], 'csv_import' );
			if ( is_wp_error( $result ) ) {
				$skipped++;
			} else {
				$enrolled++;
			}
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		self::set_notice( sprintf( __( 'Enrollment import finished: %1$d enrolled, %2$d skipped (unknown user/course or invalid row).', 'skillzversity-lms' ), $enrolled, $skipped ) );
		self::back( 'sv-p2-tools' );
	}

	// ---------------------------------------------------------------------
	// Cache + orphans
	// ---------------------------------------------------------------------

	public static function flush_lms_caches() {
		global $wpdb;
		// Report transients (options-backed; harmless with external cache too).
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_sv_p2%' OR option_name LIKE '_transient_timeout_sv_p2%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		update_option( 'sv_p2_report_cache_version', (int) get_option( 'sv_p2_report_cache_version', 1 ) + 1, false );
		wp_cache_flush();
	}

	public static function handle_flush_cache() {
		self::guard( 'sv_p2_flush_cache' );
		self::flush_lms_caches();
		self::set_notice( __( 'LMS caches flushed.', 'skillzversity-lms' ) );
		self::back( 'sv-p2-tools' );
	}

	/**
	 * Lessons/quizzes that are not part of any course curriculum, point at a
	 * missing course, or whose course meta disagrees with the curriculum.
	 */
	public static function find_orphans() {
		$in_curriculum = array(); // item_id => course_id
		$courses = get_posts( array(
			'post_type'      => 'sv_course',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		) );
		foreach ( $courses as $course_id ) {
			foreach ( SV_CPT::course_item_ids( $course_id ) as $item_id ) {
				$in_curriculum[ $item_id ] = $course_id;
			}
		}
		$orphans = array();
		$items   = get_posts( array(
			'post_type'      => array( 'sv_lesson', 'sv_quiz' ),
			'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
			'posts_per_page' => -1,
		) );
		foreach ( $items as $item ) {
			$meta_course = (int) get_post_meta( $item->ID, '_sv_course_id', true );
			$reason      = '';
			if ( ! isset( $in_curriculum[ $item->ID ] ) ) {
				$reason = __( 'Not in any course curriculum', 'skillzversity-lms' );
			} elseif ( $meta_course && ! get_post( $meta_course ) ) {
				$reason = __( 'Course meta points at a missing course', 'skillzversity-lms' );
			} elseif ( $meta_course && $meta_course !== (int) $in_curriculum[ $item->ID ] ) {
				$reason = __( 'Course meta disagrees with curriculum', 'skillzversity-lms' );
			}
			if ( '' !== $reason ) {
				$orphans[] = array(
					'id'     => $item->ID,
					'title'  => $item->post_title ?: __( '(no title)', 'skillzversity-lms' ),
					'type'   => 'sv_quiz' === $item->post_type ? __( 'Quiz', 'skillzversity-lms' ) : __( 'Lesson', 'skillzversity-lms' ),
					'status' => $item->post_status,
					'reason' => $reason,
				);
			}
		}
		return $orphans;
	}

	public static function handle_delete_orphans() {
		self::guard( 'sv_p2_delete_orphans' );
		if ( empty( $_POST['confirm_delete'] ) ) {
			self::set_notice( __( 'Please tick the confirmation box before deleting.', 'skillzversity-lms' ), true );
			self::back( 'sv-p2-tools' );
		}
		$ids     = isset( $_POST['orphan_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['orphan_ids'] ) ) : array();
		$valid   = array();
		foreach ( self::find_orphans() as $orphan ) {
			$valid[ $orphan['id'] ] = true;
		}
		$deleted = 0;
		foreach ( $ids as $id ) {
			if ( isset( $valid[ $id ] ) && wp_delete_post( $id, true ) ) {
				$deleted++;
			}
		}
		self::set_notice( sprintf( __( 'Deleted %d orphan item(s).', 'skillzversity-lms' ), $deleted ) );
		self::back( 'sv-p2-tools' );
	}

	// ---------------------------------------------------------------------
	// Tutor history migration + live swap checklist
	// ---------------------------------------------------------------------

	public static function handle_migrate_tutor_history() {
		self::guard( 'sv_p2_migrate_tutor_history' );
		if ( empty( $_FILES['tutor_history_json']['tmp_name'] ) || ! is_uploaded_file( $_FILES['tutor_history_json']['tmp_name'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			self::set_notice( __( 'No export JSON uploaded.', 'skillzversity-lms' ), true );
			self::back( 'sv-p2-tools' );
		}
		$size = isset( $_FILES['tutor_history_json']['size'] ) ? absint( $_FILES['tutor_history_json']['size'] ) : 0;
		if ( $size > 25 * MB_IN_BYTES ) {
			self::set_notice( __( 'Export file is larger than 25 MB.', 'skillzversity-lms' ), true );
			self::back( 'sv-p2-tools' );
		}
		$raw  = file_get_contents( $_FILES['tutor_history_json']['tmp_name'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$data = json_decode( (string) $raw, true );
		if ( ! is_array( $data ) || ! isset( $data['earnings'] ) ) {
			self::set_notice( __( 'That file is not a Tutor history export.', 'skillzversity-lms' ), true );
			self::back( 'sv-p2-tools' );
		}
		$report = SV_P2_Instructors::migrate_tutor_history( $data );
		$parts  = $report['log'];
		foreach ( $report['balances'] as $uid => $balance ) {
			$user    = get_userdata( $uid );
			$parts[] = sprintf( __( '%1$s balance: %2$s', 'skillzversity-lms' ), $user ? $user->display_name : ( '#' . $uid ), self::format_money( $balance ) );
		}
		self::set_notice( implode( ' · ', $parts ) );
		self::back( 'sv-p2-tools' );
	}

	/**
	 * The monetization flip sequence for swap day (Phase 2 guardrails §5),
	 * with live state checks where this site can verify them. Manual steps
	 * are marked as such — nothing here performs the flip.
	 *
	 * @return array<int, array{step:string, detail:string, state:string, note:string}>
	 *         state: done | todo | manual
	 */
	public static function swap_checklist() {
		global $wpdb;
		$steps = array();

		// 1. Freeze + backup (sv-backup needs a test restore before trusted).
		$backup_state = 'todo';
		$backup_note  = __( 'No sv-backup restore points found yet.', 'skillzversity-lms' );
		if ( class_exists( 'Skillzversity\\Backup\\Plugin' ) ) {
			$backups = \Skillzversity\Backup\Plugin::list_backups();
			if ( $backups ) {
				$latest       = $backups[0];
				$backup_state = 'done';
				$backup_note  = sprintf( __( 'Latest restore point: %1$s (%2$s). Confirm a test restore has been run on staging before trusting it for live.', 'skillzversity-lms' ), $latest['name'], wp_date( 'Y-m-d H:i', $latest['mtime'] ) );
			}
		} elseif ( ! function_exists( 'is_plugin_active' ) || ! is_plugin_active( 'sv-backup/sv-backup.php' ) ) {
			$backup_note = __( 'sv-backup is not active on this site.', 'skillzversity-lms' );
		}
		$steps[] = array(
			'step'   => __( '1. Freeze Tutor changes; take a full backup', 'skillzversity-lms' ),
			'detail' => __( 'Stop editing courses/prices in Tutor. Run a full sv-backup (DB + files) and keep the rollback copy until the first real sale on the new path.', 'skillzversity-lms' ),
			'state'  => $backup_state,
			'note'   => $backup_note,
		);

		// 2. History migration incl. counts.
		$earnings_table = SV_DB::table( 'earnings' );
		$opening        = self::table_exists( $earnings_table ) ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$earnings_table} WHERE source = 'tutor_opening'" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$steps[] = array(
			'step'   => __( '2. Migrate Tutor history; verify counts', 'skillzversity-lms' ),
			'detail' => __( 'Re-run the course/enrollment migration plus the Tutor history migration above (earnings balances, withdraw requests, quiz attempts). Spot-check one student, one order and one instructor balance against live Tutor.', 'skillzversity-lms' ),
			'state'  => $opening > 0 ? 'done' : 'todo',
			'note'   => sprintf( __( 'Opening-balance rows in ledger: %d', 'skillzversity-lms' ), $opening ),
		);

		// 3. WooCommerce activation + cart/checkout page IDs.
		$woo_state = 'todo';
		$woo_note  = __( 'WooCommerce is not active.', 'skillzversity-lms' );
		if ( class_exists( 'WooCommerce' ) ) {
			$cart_id     = (int) wc_get_page_id( 'cart' );
			$checkout_id = (int) wc_get_page_id( 'checkout' );
			$cart_ok     = $cart_id > 0 && get_post( $cart_id ) && 'publish' === get_post( $cart_id )->post_status;
			$checkout_ok = $checkout_id > 0 && get_post( $checkout_id ) && 'publish' === get_post( $checkout_id )->post_status;
			$woo_state   = ( $cart_ok && $checkout_ok ) ? 'done' : 'todo';
			$woo_note    = sprintf( __( 'Cart page ID %1$d (%2$s) · Checkout page ID %3$d (%4$s). Stale IDs strand buyers on the homepage — re-check after activation and restore [woocommerce_cart] / [woocommerce_checkout] content if empty.', 'skillzversity-lms' ), $cart_id, $cart_ok ? 'ok' : 'BROKEN', $checkout_id, $checkout_ok ? 'ok' : 'BROKEN' );
		}
		$steps[] = array(
			'step'   => __( '3. Activate WooCommerce; re-check cart/checkout page IDs', 'skillzversity-lms' ),
			'detail' => __( 'Activate WooCommerce on live, set cart/checkout pages from the actual live pages, and confirm Buy buttons land on the cart (not the homepage).', 'skillzversity-lms' ),
			'state'  => $woo_state,
			'note'   => $woo_note,
		);

		// 4. Paystack test order end to end.
		$paystack_state = 'todo';
		$paystack_note  = __( 'Paystack gateway not detected in WooCommerce.', 'skillzversity-lms' );
		if ( class_exists( 'WooCommerce' ) && WC()->payment_gateways() ) {
			foreach ( WC()->payment_gateways()->payment_gateways() as $gateway ) {
				if ( false !== stripos( $gateway->id, 'paystack' ) ) {
					$paystack_state = 'done';
					$paystack_note  = sprintf( __( 'Paystack gateway present (%s, %s). Still run the full test order before disabling Tutor checkout.', 'skillzversity-lms' ), $gateway->id, 'yes' === $gateway->enabled ? __( 'enabled', 'skillzversity-lms' ) : __( 'disabled', 'skillzversity-lms' ) );
					break;
				}
			}
		}
		$steps[] = array(
			'step'   => __( '4. Paystack test order, end to end', 'skillzversity-lms' ),
			'detail' => __( 'Configure Paystack in WooCommerce (test mode first). Complete a test order: course → Buy → cart → checkout → paid → auto-enrolled → "Go to course". Only then disable Tutor native checkout.', 'skillzversity-lms' ),
			'state'  => $paystack_state,
			'note'   => $paystack_note,
		);

		// 5. Auto-enrollment verified.
		$steps[] = array(
			'step'   => __( '5. Verify auto-enrollment on paid orders', 'skillzversity-lms' ),
			'detail' => __( 'The test buyer must appear in Enrollments and open the course player immediately after payment (SV_WooCommerce order hooks). Enable account creation at checkout so guest buyers get student accounts.', 'skillzversity-lms' ),
			'state'  => 'manual',
			'note'   => __( 'Manual verification during the step-4 test order.', 'skillzversity-lms' ),
		);

		// 6. Wordfence WAF (Chris's call — listed, not performed here).
		$steps[] = array(
			'step'   => __( '6. Wordfence WAF optimization on live', 'skillzversity-lms' ),
			'detail' => __( 'Wordfence asks to optimize the Web Application Firewall (moves the firewall earlier via auto_prepend/.htaccess). Do it with a fresh backup and a post-change check that login, checkout and the LMS still work. Timing is Chris\'s call: now, or folded into this pre-swap list.', 'skillzversity-lms' ),
			'state'  => 'manual',
			'note'   => __( 'Pending Chris\'s decision — not performed by this checklist.', 'skillzversity-lms' ),
		);

		// 7. Retire Tutor; keep rollback.
		$tutor_active = function_exists( 'is_plugin_active' ) && is_plugin_active( 'tutor/tutor.php' );
		$steps[] = array(
			'step'   => __( '7. Retire the Tutor stack; keep the rollback backup', 'skillzversity-lms' ),
			'detail' => __( 'Only after steps 1–5 pass: deactivate Tutor + Tutor Pro + tutor-paystack. Keep the step-1 backup until Chris confirms a real sale on the WooCommerce + Paystack path.', 'skillzversity-lms' ),
			'state'  => $tutor_active ? 'todo' : 'done',
			'note'   => $tutor_active ? __( 'Tutor is still active on this site.', 'skillzversity-lms' ) : __( 'Tutor is not active on this site.', 'skillzversity-lms' ),
		);

		return $steps;
	}

	public static function render_swap_checklist() {
		$labels = array(
			'done'   => __( 'Verified', 'skillzversity-lms' ),
			'todo'   => __( 'To do', 'skillzversity-lms' ),
			'manual' => __( 'Manual step', 'skillzversity-lms' ),
		);
		?>
		<table class="widefat striped">
			<thead><tr><th style="width:300px"><?php esc_html_e( 'Step', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'What to do', 'skillzversity-lms' ); ?></th><th style="width:110px"><?php esc_html_e( 'State', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'This site now', 'skillzversity-lms' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( self::swap_checklist() as $row ) : ?>
				<tr>
					<td><strong><?php echo esc_html( $row['step'] ); ?></strong></td>
					<td><?php echo esc_html( $row['detail'] ); ?></td>
					<td><?php echo esc_html( $labels[ $row['state'] ] ?? $row['state'] ); ?></td>
					<td><?php echo esc_html( $row['note'] ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	// ---------------------------------------------------------------------
	// Addons screen
	// ---------------------------------------------------------------------

	public static function detected_sv_plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$found = array();
		foreach ( get_plugins() as $basename => $data ) {
			$slug = dirname( $basename );
			if ( strpos( $slug, 'sv-' ) === 0 || 'skillzversity-lms' === $slug ) {
				$found[ $slug ] = array(
					'name'    => $data['Name'],
					'version' => $data['Version'],
					'active'  => is_plugin_active( $basename ),
				);
			}
		}
		return $found;
	}

	public static function page_addons() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$plugins = self::detected_sv_plugins();
		?>
		<div class="wrap sv-p2">
			<h1><?php esc_html_e( 'Skillzversity LMS — Addons', 'skillzversity-lms' ); ?></h1>
			<p><?php esc_html_e( 'Feature modules check these toggles through SV_P2_Tools::addon_enabled(). Turning a module off hides its UI and stops its hooks without deleting data.', 'skillzversity-lms' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sv_p2_save_addons">
				<?php wp_nonce_field( 'sv_p2_save_addons' ); ?>
				<table class="widefat striped">
					<thead><tr>
						<th><?php esc_html_e( 'Module', 'skillzversity-lms' ); ?></th>
						<th><?php esc_html_e( 'What it does', 'skillzversity-lms' ); ?></th>
						<th><?php esc_html_e( 'Detected', 'skillzversity-lms' ); ?></th>
						<th style="width:110px"><?php esc_html_e( 'Enabled', 'skillzversity-lms' ); ?></th>
					</tr></thead>
					<tbody>
					<?php foreach ( self::addons_registry() as $key => $addon ) : ?>
						<?php
						$detected = __( 'LMS feature module', 'skillzversity-lms' );
						if ( ! empty( $addon['plugin'] ) ) {
							$detected = isset( $plugins[ $addon['plugin'] ] )
								? sprintf( '%s %s (%s)', $plugins[ $addon['plugin'] ]['name'], $plugins[ $addon['plugin'] ]['version'], $plugins[ $addon['plugin'] ]['active'] ? __( 'active', 'skillzversity-lms' ) : __( 'inactive', 'skillzversity-lms' ) )
								: __( 'plugin not found', 'skillzversity-lms' );
						}
						?>
						<tr>
							<td><strong><?php echo esc_html( $addon['label'] ); ?></strong><br><code><?php echo esc_html( $key ); ?></code></td>
							<td><?php echo esc_html( $addon['description'] ); ?></td>
							<td><?php echo esc_html( $detected ); ?></td>
							<td><label><input type="checkbox" name="sv_addons[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( self::addon_enabled( $key ) ); ?>> <?php esc_html_e( 'On', 'skillzversity-lms' ); ?></label></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<?php submit_button( __( 'Save addon toggles', 'skillzversity-lms' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Detected sv-* plugins', 'skillzversity-lms' ); ?></h2>
			<table class="widefat striped" style="max-width:760px">
				<thead><tr><th><?php esc_html_e( 'Plugin', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Version', 'skillzversity-lms' ); ?></th><th><?php esc_html_e( 'Status', 'skillzversity-lms' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $plugins as $slug => $plugin ) : ?>
					<tr><td><?php echo esc_html( $plugin['name'] ); ?> <code><?php echo esc_html( $slug ); ?></code></td><td><?php echo esc_html( $plugin['version'] ); ?></td><td><?php echo $plugin['active'] ? esc_html__( 'Active', 'skillzversity-lms' ) : esc_html__( 'Inactive', 'skillzversity-lms' ); ?></td></tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	public static function handle_save_addons() {
		self::guard( 'sv_p2_save_addons' );
		$submitted = isset( $_POST['sv_addons'] ) ? (array) wp_unslash( $_POST['sv_addons'] ) : array();
		$addons    = array();
		foreach ( array_keys( self::addons_registry() ) as $key ) {
			$addons[ $key ] = ! empty( $submitted[ $key ] ) ? 1 : 0;
		}
		update_option( 'sv_addons', $addons );
		self::set_notice( __( 'Addon toggles saved.', 'skillzversity-lms' ) );
		self::back( 'sv-p2-addons' );
	}

	// ---------------------------------------------------------------------
	// Settings expansion (own submenu: the Phase 1 settings page exposes
	// no hook to extend its form)
	// ---------------------------------------------------------------------

	public static function page_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'skillzversity-lms' ) );
		}
		$notify = array(
			'notify_enrollment'       => __( 'Enrollment confirmation', 'skillzversity-lms' ),
			'notify_completion'       => __( 'Course completion', 'skillzversity-lms' ),
			'notify_announcement'     => __( 'Course announcements', 'skillzversity-lms' ),
			'notify_assignment_graded' => __( 'Assignment graded', 'skillzversity-lms' ),
			'notify_qa_answered'      => __( 'Q&A answered', 'skillzversity-lms' ),
			'notify_withdraw'         => __( 'Withdrawal updates', 'skillzversity-lms' ),
		);
		$position = (string) self::setting( 'currency_position', 'left' );
		?>
		<div class="wrap sv-p2">
			<h1><?php esc_html_e( 'Skillzversity LMS — Settings (Phase 2)', 'skillzversity-lms' ); ?></h1>
			<p><?php esc_html_e( 'Core settings (certificate brand name, AI) live under Skillzversity LMS → Settings. Phase 2 settings are below.', 'skillzversity-lms' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="sv_p2_save_settings">
				<?php wp_nonce_field( 'sv_p2_save_settings' ); ?>
				<table class="form-table">
					<tr><th colspan="2"><h2><?php esc_html_e( 'Currency display', 'skillzversity-lms' ); ?></h2></th></tr>
					<tr>
						<th><?php esc_html_e( 'Symbol position', 'skillzversity-lms' ); ?></th>
						<td>
							<select name="sv_p2_currency_position">
								<option value="left" <?php selected( $position, 'left' ); ?>><?php esc_html_e( 'Left ($100.00)', 'skillzversity-lms' ); ?></option>
								<option value="left_space" <?php selected( $position, 'left_space' ); ?>><?php esc_html_e( 'Left with space ($ 100.00)', 'skillzversity-lms' ); ?></option>
								<option value="right" <?php selected( $position, 'right' ); ?>><?php esc_html_e( 'Right (100.00$)', 'skillzversity-lms' ); ?></option>
								<option value="right_space" <?php selected( $position, 'right_space' ); ?>><?php esc_html_e( 'Right with space (100.00 $)', 'skillzversity-lms' ); ?></option>
							</select>
							<p class="description"><?php echo esc_html( sprintf( __( 'Preview: %s', 'skillzversity-lms' ), self::format_money( 100 ) ) ); ?></p>
						</td>
					</tr>
					<tr><th colspan="2"><h2><?php esc_html_e( 'Certificates (PDF)', 'skillzversity-lms' ); ?></h2></th></tr>
					<tr><th><?php esc_html_e( 'Signatory name', 'skillzversity-lms' ); ?></th>
						<td><input type="text" name="sv_p2_cert_signatory_name" class="regular-text" value="<?php echo esc_attr( self::setting( 'cert_signatory_name', '' ) ); ?>" placeholder="<?php echo esc_attr( get_option( 'sv_certificate_brand', 'Skillzversity' ) ); ?>"></td></tr>
					<tr><th><?php esc_html_e( 'Signatory title', 'skillzversity-lms' ); ?></th>
						<td><input type="text" name="sv_p2_cert_signatory_title" class="regular-text" value="<?php echo esc_attr( self::setting( 'cert_signatory_title', '' ) ); ?>" placeholder="<?php esc_attr_e( 'Director, Skillzversity', 'skillzversity-lms' ); ?>"></td></tr>
					<tr><th><?php esc_html_e( 'Show logo on PDF', 'skillzversity-lms' ); ?></th>
						<td><label><input type="checkbox" name="sv_p2_cert_show_logo" value="1" <?php checked( (bool) self::setting( 'cert_show_logo', 1 ) ); ?>> <?php esc_html_e( 'Embed the theme logo lockup (falls back to a text wordmark)', 'skillzversity-lms' ); ?></label></td></tr>
					<tr><th colspan="2"><h2><?php esc_html_e( 'Email notifications', 'skillzversity-lms' ); ?></h2></th></tr>
					<?php foreach ( $notify as $key => $label ) : ?>
						<tr><th><?php echo esc_html( $label ); ?></th>
							<td><label><input type="checkbox" name="sv_p2_<?php echo esc_attr( $key ); ?>" value="1" <?php checked( (bool) self::setting( $key, 1 ) ); ?>> <?php esc_html_e( 'Send email', 'skillzversity-lms' ); ?></label></td></tr>
					<?php endforeach; ?>
					<tr><th colspan="2"><h2><?php esc_html_e( 'Instructors & payouts', 'skillzversity-lms' ); ?></h2></th></tr>
					<tr><th><?php esc_html_e( 'Default commission (%)', 'skillzversity-lms' ); ?></th>
						<td><input type="number" name="sv_p2_commission_default" min="0" max="100" step="0.5" value="<?php echo esc_attr( self::default_commission() ); ?>">
						<p class="description"><?php esc_html_e( 'Share of each course sale paid to the instructor. Per-instructor overrides live on the Earnings screen and user profiles.', 'skillzversity-lms' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( 'Minimum withdrawal', 'skillzversity-lms' ); ?></th>
						<td><input type="number" name="sv_p2_min_withdrawal" min="0" step="0.01" value="<?php echo esc_attr( self::min_withdrawal() ); ?>"></td></tr>
					<tr><th colspan="2"><h2><?php esc_html_e( 'Feature master toggles', 'skillzversity-lms' ); ?></h2></th></tr>
					<?php
					$masters = array(
						'qa'          => __( 'Q&A', 'skillzversity-lms' ),
						'assignments' => __( 'Assignments', 'skillzversity-lms' ),
						'reviews'     => __( 'Reviews', 'skillzversity-lms' ),
					);
					foreach ( $masters as $key => $label ) :
						?>
						<tr><th><?php echo esc_html( $label ); ?></th>
							<td><label><input type="checkbox" name="sv_p2_master_<?php echo esc_attr( $key ); ?>" value="1" <?php checked( self::addon_enabled( $key ) ); ?>> <?php esc_html_e( 'Enabled (mirrors the Addons screen)', 'skillzversity-lms' ); ?></label></td></tr>
					<?php endforeach; ?>
				</table>
				<?php submit_button( __( 'Save Phase 2 settings', 'skillzversity-lms' ) ); ?>
			</form>
		</div>
		<?php
	}

	public static function handle_save_settings() {
		self::guard( 'sv_p2_save_settings' );
		$position = isset( $_POST['sv_p2_currency_position'] ) ? sanitize_key( wp_unslash( $_POST['sv_p2_currency_position'] ) ) : 'left';
		update_option( 'sv_p2_currency_position', in_array( $position, array( 'left', 'left_space', 'right', 'right_space' ), true ) ? $position : 'left' );
		update_option( 'sv_p2_cert_signatory_name', isset( $_POST['sv_p2_cert_signatory_name'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_p2_cert_signatory_name'] ) ) : '' );
		update_option( 'sv_p2_cert_signatory_title', isset( $_POST['sv_p2_cert_signatory_title'] ) ? sanitize_text_field( wp_unslash( $_POST['sv_p2_cert_signatory_title'] ) ) : '' );
		update_option( 'sv_p2_cert_show_logo', ! empty( $_POST['sv_p2_cert_show_logo'] ) ? 1 : 0 );
		foreach ( array( 'notify_enrollment', 'notify_completion', 'notify_announcement', 'notify_assignment_graded', 'notify_qa_answered', 'notify_withdraw' ) as $key ) {
			update_option( 'sv_p2_' . $key, ! empty( $_POST[ 'sv_p2_' . $key ] ) ? 1 : 0 );
		}
		$commission = isset( $_POST['sv_p2_commission_default'] ) ? (float) $_POST['sv_p2_commission_default'] : 50;
		update_option( 'sv_p2_commission_default', max( 0, min( 100, $commission ) ) );
		$min = isset( $_POST['sv_p2_min_withdrawal'] ) ? (float) $_POST['sv_p2_min_withdrawal'] : 50;
		update_option( 'sv_p2_min_withdrawal', max( 0, $min ) );
		// Master toggles mirror the Addons registry (single source of truth).
		$addons = get_option( 'sv_addons', array() );
		if ( ! is_array( $addons ) ) {
			$addons = array();
		}
		foreach ( array( 'qa', 'assignments', 'reviews' ) as $key ) {
			$addons[ $key ] = ! empty( $_POST[ 'sv_p2_master_' . $key ] ) ? 1 : 0;
		}
		update_option( 'sv_addons', $addons );
		self::set_notice( __( 'Phase 2 settings saved.', 'skillzversity-lms' ) );
		self::back( 'sv-p2-settings' );
	}
}
